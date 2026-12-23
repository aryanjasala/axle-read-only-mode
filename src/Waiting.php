<?php
/**
 * Tells people whose save was refused when the freeze ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * A logged-in person who is refused during a freeze gets a link on the
 * "Site frozen" page: "Email me when it ends". They are saved by user ID,
 * and one email goes out when the site is open again.
 *
 * Saving needs a nonce and a signed-in user. The list is the person's own
 * choice, covered by the privacy exporter and eraser, and emptied once the
 * emails are sent.
 */
final class Waiting implements Service {

	public const OPTION = 'axle_read_only_mode_waiting';
	public const ACTION = 'axle_read_only_mode_wait';
	public const SITES  = 'axle_read_only_mode_waiting_sites';

	/**
	 * Saved freeze.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * Sets up the service.
	 *
	 * @param State $state Saved freeze.
	 */
	public function __construct( State $state ) {
		$this->state = $state;
	}

	/**
	 * Listens for the end of a freeze, and handles the link.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'axle_read_only_mode_ended', array( $this, 'on_ended' ), 20, 2 );
		add_action( 'axle_read_only_mode_network_ended', array( $this, 'on_network_ended' ), 20, 2 );
		add_action( self::SITES, array( $this, 'run_sites' ) );
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );
	}

	/**
	 * Whether the "Email me when it ends" link is offered to this user.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function offered( int $user_id ): bool {
		$user = $user_id ? get_userdata( $user_id ) : false;
		$on   = (bool) $user && is_email( (string) $user->user_email );

		/**
		 * Filters whether a person whose save was refused is offered "Email me when it ends".
		 *
		 * @param bool $offered Default true for a signed-in user with an email address.
		 * @param int  $user_id The user.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_waiting_offered', $on, $user_id );
	}

	/**
	 * The link that signs a user up, with the user's own nonce. Not escaped: escape it where it is printed.
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Users waiting for the freeze to end.
	 *
	 * @return int[]
	 */
	public function all(): array {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? array_values( array_unique( array_filter( array_map( 'intval', $saved ) ) ) ) : array();
	}

	/**
	 * Whether a user is waiting.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has( int $user_id ): bool {
		return in_array( $user_id, $this->all(), true );
	}

	/**
	 * Number of people waiting.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->all() );
	}

	/**
	 * Adds a user to the list.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether they are on the list now. False when it is full or they cannot be emailed.
	 */
	public function add( int $user_id ): bool {
		if ( ! self::offered( $user_id ) ) {
			return false;
		}

		$all = $this->all();
		if ( in_array( $user_id, $all, true ) ) {
			return true;
		}

		/**
		 * Filters how many people can wait for one freeze to end.
		 *
		 * @param int $limit Default 100.
		 */
		if ( count( $all ) >= max( 1, (int) apply_filters( 'axle_read_only_mode_waiting_limit', 100 ) ) ) {
			return false;
		}

		$all[] = $user_id;
		update_option( self::OPTION, $all, false );

		/**
		 * Fires when a person asks to be emailed when the freeze ends.
		 *
		 * @param int $user_id The user.
		 */
		do_action( 'axle_read_only_mode_waiting_added', $user_id );

		return true;
	}

	/**
	 * Takes a user off the list.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether they were on it.
	 */
	public function forget( $user_id ): bool {
		$user_id = (int) $user_id;
		$all     = $this->all();
		$kept    = array_values( array_diff( $all, array( $user_id ) ) );
		if ( count( $kept ) === count( $all ) ) {
			return false;
		}

		if ( $kept ) {
			update_option( self::OPTION, $kept, false );
		} else {
			delete_option( self::OPTION );
		}

		return true;
	}

	/**
	 * A user was deleted: they no longer wait.
	 *
	 * @param int $user_id User ID.
	 */
	public function on_user_deleted( $user_id ): void {
		$this->forget( (int) $user_id );
	}

	/**
	 * Handles the link on the "Site frozen" page.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );

		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'You need to be signed in to ask for an email.', 'axle-read-only-mode' ), 403 );
		}

		$user = wp_get_current_user();
		$ok   = $this->add( (int) $user->ID );

		$message = $ok
			/* translators: %s: the person's email address. */
			? sprintf( __( 'Done. We will email %s when the site is open for changes again.', 'axle-read-only-mode' ), $user->user_email )
			: __( 'Sorry, that could not be saved. Try again after the freeze ends.', 'axle-read-only-mode' );

		wp_die(
			esc_html( $message ),
			esc_html__( 'Site frozen', 'axle-read-only-mode' ),
			array(
				'response'  => $ok ? 200 : 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * A freeze ended: email everyone waiting, if the site is open now.
	 *
	 * @param array  $freeze   The freeze that ended.
	 * @param string $ended_by How it ended.
	 */
	public function on_ended( $freeze = array(), $ended_by = 'user' ): void {
		// A freeze set for later took its place, or the network still freezes this site: the wait goes on.
		if ( 'replaced' === $ended_by || $this->state->is_frozen() ) {
			return;
		}

		$this->notify( (array) $freeze );
	}

	/**
	 * A network freeze ended: every site emails its own waiting list, from WP-Cron.
	 *
	 * @param array  $freeze   The freeze that ended.
	 * @param string $ended_by How it ended.
	 */
	public function on_network_ended( $freeze = array(), $ended_by = 'user' ): void {
		unset( $freeze );
		if ( 'replaced' !== $ended_by ) {
			NetworkEnd::schedule( self::SITES );
		}
	}

	/**
	 * WP-Cron event after a network freeze: a batch of sites emails the people waiting on each.
	 *
	 * @param int $offset First site of the batch.
	 */
	public function run_sites( $offset = 0 ): void {
		NetworkEnd::walk(
			self::SITES,
			(int) $offset,
			function (): void {
				$this->on_ended( array(), 'network' );
			}
		);
	}

	/**
	 * Emails the people who are waiting, then empties the list.
	 *
	 * @param array $freeze The freeze that ended.
	 * @return int Emails sent.
	 */
	public function notify( array $freeze = array() ): int {
		$waiting = $this->all();
		if ( ! $waiting ) {
			return 0;
		}

		delete_option( self::OPTION );

		$sent = 0;
		$name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		foreach ( $waiting as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user || ! is_email( (string) $user->user_email ) ) {
				continue;
			}

			/* translators: %s: site name. */
			$subject = sprintf( __( '%s is open for changes again', 'axle-read-only-mode' ), $name );
			$lines   = array(
				/* translators: %s: person's name. */
				sprintf( __( 'Hello %s,', 'axle-read-only-mode' ), $user->display_name ),
				'',
				/* translators: %s: site name. */
				sprintf( __( 'You asked to hear when the freeze on %s ends. It has, so you can save your changes now.', 'axle-read-only-mode' ), $name ),
				'',
				admin_url(),
			);

			/**
			 * Filters the subject of the email sent when a freeze ends to someone who asked.
			 *
			 * @param string $subject Subject.
			 * @param int    $user_id The user.
			 * @param array  $freeze  The freeze that ended.
			 */
			$subject = (string) apply_filters( 'axle_read_only_mode_waiting_subject', $subject, $user_id, $freeze );

			/**
			 * Filters the body of the email sent when a freeze ends to someone who asked. Plain text.
			 *
			 * @param string $body    Body.
			 * @param int    $user_id The user.
			 * @param array  $freeze  The freeze that ended.
			 */
			$body = (string) apply_filters( 'axle_read_only_mode_waiting_body', implode( "\n", $lines ), $user_id, $freeze );

			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One message to each person who asked for it, at most 100 per freeze.
			if ( wp_mail( $user->user_email, $subject, $body ) ) {
				++$sent;
			}
		}

		/**
		 * Fires after the people who waited for a freeze to end were emailed.
		 *
		 * @param int[] $users The users who were waiting.
		 * @param int   $sent  Emails sent.
		 */
		do_action( 'axle_read_only_mode_waiting_notified', $waiting, $sent );

		return $sent;
	}

	/**
	 * Adds the list to Tools > Export Personal Data.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ): array {
		$exporters['axle-read-only-mode-waiting'] = array(
			'exporter_friendly_name' => __( 'Axle Read-Only Mode: waiting for a freeze to end', 'axle-read-only-mode' ),
			'callback'               => array( $this, 'export' ),
		);

		return (array) $exporters;
	}

	/**
	 * Adds the list to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ): array {
		$erasers['axle-read-only-mode-waiting'] = array(
			'eraser_friendly_name' => __( 'Axle Read-Only Mode: waiting for a freeze to end', 'axle-read-only-mode' ),
			'callback'             => array( $this, 'erase' ),
		);

		return (array) $erasers;
	}

	/**
	 * Personal data exporter.
	 *
	 * @param string $email Email address.
	 * @return array{data: array, done: bool}
	 */
	public function export( $email ): array {
		$user = get_user_by( 'email', (string) $email );
		$data = array();
		if ( $user && $this->has( (int) $user->ID ) ) {
			$data[] = array(
				'group_id'    => 'axle-read-only-mode-waiting',
				'group_label' => __( 'Waiting for a freeze to end', 'axle-read-only-mode' ),
				'item_id'     => 'axle-read-only-mode-waiting-' . $user->ID,
				'data'        => array(
					array(
						'name'  => __( 'Asked to be emailed when the freeze ends', 'axle-read-only-mode' ),
						'value' => __( 'Yes', 'axle-read-only-mode' ),
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Personal data eraser.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email ): array {
		$user = get_user_by( 'email', (string) $email );

		return array(
			'items_removed'  => $user ? $this->forget( (int) $user->ID ) : false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested text for Settings > Privacy.
	 */
	public function privacy_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			__( 'Axle Read-Only Mode', 'axle-read-only-mode' ),
			'<p>' . esc_html__( 'A signed-in person whose change was refused during a freeze can ask to be emailed when it ends. Their user ID is kept until the freeze ends, then the email goes to the address on their account and the ID is removed.', 'axle-read-only-mode' ) . '</p>'
		);
	}
}
