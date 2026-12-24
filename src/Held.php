<?php
/**
 * Keeps comments sent during a freeze and posts them when it ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * A visitor who comments while the site is frozen is told it is saved, and
 * the comment is posted as a normal comment (moderation, spam checks and
 * notifications run as usual) once the freeze is over.
 *
 * Comments are the built-in kind. Other plugins can hold their own forms
 * with `hold()` and replay them with the `axle_read_only_mode_replay_held`
 * filter.
 *
 * Personal data: the name, email, address and text of the comment are kept
 * until they are replayed or discarded, and never longer than the
 * retention period. The privacy tools export and erase them by email address.
 */
final class Held implements Service {

	public const OPTION = 'axle_read_only_mode_held';
	public const CRON   = 'axle_read_only_mode_replay_cron';
	public const LOCK   = 'axle_read_only_mode_held_lock';
	public const SWEEP  = 'axle_read_only_mode_held_sweep';
	public const SITES  = 'axle_read_only_mode_held_sites';
	public const ADDED  = 'axle_read_only_mode_held_imported';

	/**
	 * Saved freeze.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * This site's settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the service.
	 *
	 * @param State         $state    Saved freeze.
	 * @param Settings|null $settings This site's settings. Default: the saved ones.
	 */
	public function __construct( State $state, ?Settings $settings = null ) {
		$this->state    = $state;
		$this->settings = $settings ?? new Settings();
	}

	/**
	 * Hooks: replay after a freeze, privacy tools.
	 */
	public function register(): void {
		add_action( 'axle_read_only_mode_ended', array( $this, 'on_ended' ), 30, 2 );
		add_action( 'axle_read_only_mode_network_ended', array( $this, 'on_network_ended' ), 30, 2 );
		add_action( self::SITES, array( $this, 'run_sites' ) );
		add_action( self::CRON, array( $this, 'run' ) );
		add_action( self::SWEEP, array( $this, 'sweep' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );
	}

	/**
	 * Whether visitor comments are kept during a freeze.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		/**
		 * Filters whether comments sent during a freeze are kept and posted when it ends.
		 *
		 * @param bool $enabled Default: the "Keep them" setting, off until someone turns it on.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_hold_submissions', $this->settings->hold() );
	}

	/**
	 * Whether form entries (Contact Form 7, Gravity Forms) sent during a freeze are kept and sent when it ends.
	 *
	 * @return bool
	 */
	public function forms_enabled(): bool {
		/**
		 * Filters whether form entries sent during a freeze are kept and sent when it ends.
		 *
		 * @param bool $enabled Default: the "Form entries" setting, off until someone turns it on.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_hold_forms', $this->settings->forms() );
	}

	/**
	 * Keeps the form entry a refused REST request carries, if an adapter knows its form.
	 *
	 * @param \WP_REST_Request $request The refused request.
	 * @return array|null What the form's own script should be told, or null to refuse as usual.
	 */
	public function capture_rest( $request ): ?array {
		if ( ! $this->forms_enabled() ) {
			return null;
		}

		/**
		 * Filters the answer for a form entry kept from a refused REST request.
		 *
		 * An adapter for a form plugin calls `hold()` with the entry and returns what the plugin's
		 * script expects as the answer. Return null to refuse the request as usual.
		 *
		 * @param array|null       $response The answer, null until an adapter keeps the entry.
		 * @param \WP_REST_Request $request  The refused request.
		 */
		$response = apply_filters( 'axle_read_only_mode_capture_rest', null, $request );

		return is_array( $response ) ? $response : null;
	}

	/**
	 * Keeps the form entry a refused front-end post carries, if an adapter knows its form.
	 *
	 * @return string|null What to tell the visitor, or null to refuse as usual.
	 */
	public function capture_post(): ?string {
		if ( ! $this->forms_enabled() ) {
			return null;
		}

		/**
		 * Filters the message for a form entry kept from a refused front-end post.
		 *
		 * An adapter for a form plugin reads the post, calls `hold()` and returns what the
		 * visitor should be told. Return null to refuse the request as usual.
		 *
		 * @param string|null $message The message, null until an adapter keeps the entry.
		 */
		$message = apply_filters( 'axle_read_only_mode_capture_post', null );

		return is_string( $message ) ? $message : null;
	}

	/**
	 * Held submissions, newest last. Entries past the retention period are dropped.
	 *
	 * @return array[]
	 */
	public function all(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? array_values( array_filter( $saved, 'is_array' ) ) : array();

		$oldest = time() - self::retention_days() * DAY_IN_SECONDS;
		$fresh  = array_values(
			array_filter(
				$saved,
				static function ( array $entry ) use ( $oldest ): bool {
					// An old entry someone chose to add from another server counts from the day it was added.
					return (int) ( $entry['kept_from'] ?? $entry['time'] ?? 0 ) >= $oldest;
				}
			)
		);

		return $fresh;
	}

	/**
	 * Days a held submission is kept when nobody replays it.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		/**
		 * Filters how many days a held submission is kept when nobody replays it.
		 *
		 * @param int $days Default 30. At least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_read_only_mode_held_retention_days', 30 ) );
	}

	/**
	 * Most submissions the list holds.
	 *
	 * @return int
	 */
	public static function limit(): int {
		/**
		 * Filters how many submissions are kept during one freeze.
		 *
		 * @param int $limit Default 200.
		 */
		return max( 1, (int) apply_filters( 'axle_read_only_mode_held_limit', 200 ) );
	}

	/**
	 * Submissions this site is going to send: all but the ones taken to another server.
	 *
	 * @return array[]
	 */
	public function sendable(): array {
		return array_values(
			array_filter(
				$this->all(),
				static function ( array $entry ): bool {
					return empty( $entry['carried'] );
				}
			)
		);
	}

	/**
	 * Marks submissions as taken to another server, so this one does not send them, or removes the mark.
	 *
	 * @param string[] $ids     Entry IDs.
	 * @param bool     $carried True to mark, false to send them here after all.
	 * @return string[]|null The IDs that changed, or null when the list could not be locked.
	 */
	public function mark_carried( array $ids, bool $carried = true ): ?array {
		$changed = array();
		$locked  = $this->change(
			static function ( array $all ) use ( $ids, $carried, &$changed ): ?array {
				foreach ( $all as $index => $entry ) {
					$id = (string) ( $entry['id'] ?? '' );
					if ( ! in_array( $id, $ids, true ) || ( ! $carried && empty( $entry['carried'] ) ) ) {
						continue;
					}

					if ( $carried ) {
						$all[ $index ]['carried'] = time();
					} else {
						unset( $all[ $index ]['carried'] );
					}
					$changed[] = $id;
				}

				return $changed ? $all : null;
			}
		);

		if ( ! $locked ) {
			return null;
		}

		if ( $changed && $carried ) {
			/**
			 * Fires when held submissions are marked as taken to another server.
			 *
			 * @param string[] $ids Entry IDs.
			 */
			do_action( 'axle_read_only_mode_held_carried', $changed );
		}

		if ( $changed && ! $carried && ! $this->state->is_frozen() ) {
			$this->schedule( 30 );
		}

		return $changed;
	}

	/**
	 * Submissions already added or sent here: hashes of them and when, nothing else.
	 *
	 * @return array<string, int>
	 */
	public function remembered(): array {
		$saved = get_option( self::ADDED, array() );

		/**
		 * Filters how many days the plugin remembers which submissions were added or sent here, so the same file is not added twice.
		 *
		 * @param int $days Default 90. At least 1.
		 */
		$oldest = time() - max( 1, (int) apply_filters( 'axle_read_only_mode_carry_remember_days', 90 ) ) * DAY_IN_SECONDS;

		return array_filter(
			is_array( $saved ) ? $saved : array(),
			static function ( $time ) use ( $oldest ): bool {
				return (int) $time >= $oldest;
			}
		);
	}

	/**
	 * Remembers submissions as added or sent here.
	 *
	 * @param string[] $keys Entry IDs or content hashes.
	 */
	public function remember( array $keys ): void {
		$keys = array_filter( array_map( 'strval', $keys ) );
		if ( ! $keys || ! self::lock() ) {
			return;
		}

		try {
			$remembered = $this->remembered();
			foreach ( $keys as $key ) {
				$remembered[ $key ] = time();
			}
			update_option( self::ADDED, $remembered, false );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Saves the list, or removes the option when it is empty.
	 *
	 * @param array[] $entries Entries to keep.
	 */
	private static function save( array $entries ): void {
		if ( $entries ) {
			update_option( self::OPTION, array_values( $entries ), false );
			return;
		}

		delete_option( self::OPTION );
	}

	/**
	 * Changes the saved list while holding a short lock, so two requests at the same moment cannot overwrite each other.
	 *
	 * @param callable $change Receives the current entries and returns the entries to keep, or null to change nothing.
	 * @return bool False when the lock could not be taken. The list is left as it was.
	 */
	private function change( callable $change ): bool {
		if ( ! self::lock() ) {
			return false;
		}

		try {
			$kept = $change( $this->all() );
			if ( is_array( $kept ) ) {
				self::save( $kept );
			}
		} finally {
			self::unlock();
		}

		return true;
	}

	/**
	 * Takes the lock on the list. An old lock left by a request that died is taken over.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		/**
		 * Filters how many 50 ms waits a request makes for the list's lock before it gives up.
		 *
		 * @param int $tries Default 40 (two seconds). At least 1.
		 */
		$tries = max( 1, (int) apply_filters( 'axle_read_only_mode_held_lock_tries', 40 ) );

		global $wpdb;

		for ( $try = 0; $try < $tries; $try++ ) {
			// add_option() is not atomic: two requests can both pass its check. INSERT IGNORE lets only one create the row, as core does for its own locks.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A lock row, never cached.
			if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK, (string) time() ) ) ) {
				return true;
			}

			// A lock older than ten seconds belongs to a request that never finished. Only that row is removed, so a lock taken a moment later stays.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A lock row, never cached.
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
			if ( null !== $since && time() - (int) $since > 10 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A lock row, never cached.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, (string) $since ) );
				continue;
			}

			usleep( 50000 );
		}

		return false;
	}

	/**
	 * Releases the lock on the list.
	 */
	private static function unlock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A lock row, never cached.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
	}

	/**
	 * Number of held submissions.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->all() );
	}

	/**
	 * Words for a visitor whose comment was kept.
	 *
	 * @return string
	 */
	public function message(): string {
		/**
		 * Filters what a visitor reads when their comment was kept for later.
		 *
		 * @param string $message Default says it is saved and will be posted when the site is back.
		 */
		return (string) apply_filters( 'axle_read_only_mode_held_message', __( 'Thanks. Your comment is saved and will be posted when the site is back, usually within a few minutes.', 'axle-read-only-mode' ) );
	}

	/**
	 * Keeps the comment being posted, if this request is one that can be kept.
	 *
	 * @param string $method Request method.
	 * @param string $uri    Requested path and query.
	 * @return bool Whether it was kept.
	 */
	public function capture( string $method, string $uri ): bool {
		if ( 'POST' !== $method || 'wp-comments-post.php' !== basename( (string) wp_parse_url( $uri, PHP_URL_PATH ) ) || ! $this->enabled() ) {
			return false;
		}

		$post_id = absint( Request::posted( 'comment_post_ID' ) );
		$post    = $post_id ? get_post( $post_id ) : null;
		// Nothing is kept for a post the person could not see or comment on, so a freeze never hides that from them. A freeze closes comments for everyone, so the post's own setting is read, not comments_open().
		if ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) || 'open' !== $post->comment_status ) {
			return false;
		}

		$user_id = get_current_user_id();
		// Someone who may post HTML, and who sent core's own proof for it, keeps it: replay filters it for no one else but them.
		$unfiltered = $user_id && current_user_can( 'unfiltered_html' ) && wp_verify_nonce( Request::posted_raw( '_wp_unfiltered_html_comment' ), 'unfiltered-html-comment' );
		$content    = $unfiltered ? Request::posted_raw( 'comment' ) : Request::posted( 'comment' );
		if ( '' === $content ) {
			return false;
		}

		// A site that asks people to sign in refuses a comment from a guest, so it is not kept to be posted as one later.
		if ( ! $user_id && get_option( 'comment_registration' ) ) {
			return false;
		}

		$parent = absint( Request::posted( 'comment_parent' ) );
		if ( ! self::parent_fits( $parent, $post_id ) || self::too_long( 'comment_content', $content ) ) {
			return false;
		}

		$entry = array(
			'type'    => 'comment',
			'time'    => time(),
			'post'    => $post_id,
			'user'    => $user_id,
			'content' => $content,
			'parent'  => $parent,
		);
		if ( $unfiltered ) {
			$entry['unfiltered'] = true;
		}

		/**
		 * Filters whether the visitor's IP address and browser are kept with a held comment, so the posted comment shows them and spam checks judge them.
		 *
		 * @param bool $keep Default true.
		 */
		if ( apply_filters( 'axle_read_only_mode_held_keep_ip', true ) ) {
			$entry['ip']    = Request::client_ip();
			$entry['agent'] = Request::client_agent();
		}

		if ( $user_id ) {
			$user = wp_get_current_user();

			$entry['author'] = (string) $user->display_name;
			$entry['email']  = (string) $user->user_email;
			$entry['url']    = (string) $user->user_url;
		} else {
			$entry['author'] = sanitize_text_field( Request::posted_raw( 'author' ) );
			$entry['email']  = sanitize_email( Request::posted_raw( 'email' ) );
			$entry['url']    = esc_url_raw( Request::posted_raw( 'url' ) );

			// The site asks for a name and a valid email: do not keep one that would be refused later.
			if ( get_option( 'require_name_email' ) && ( '' === $entry['author'] || ! is_email( $entry['email'] ) ) ) {
				return false;
			}

			if ( self::too_long( 'comment_author', $entry['author'] ) || self::too_long( 'comment_author_email', $entry['email'] ) || self::too_long( 'comment_author_url', $entry['url'] ) ) {
				return false;
			}
		}

		return $this->hold( $entry );
	}

	/**
	 * Whether a reply's parent is one core would accept: it exists, is approved and belongs to the same post.
	 *
	 * @param int $reply_to The parent comment, 0 for none.
	 * @param int $post_id  The post being commented on.
	 * @return bool
	 */
	private static function parent_fits( int $reply_to, int $post_id ): bool {
		if ( $reply_to < 1 ) {
			return true;
		}

		$comment = get_comment( $reply_to );

		return is_object( $comment ) && '0' !== (string) $comment->comment_approved && (int) $comment->comment_post_ID === $post_id;
	}

	/**
	 * Whether a value is longer than the column that would store it, which core refuses.
	 *
	 * @param string $field Comment field, such as comment_content.
	 * @param string $value The value.
	 * @return bool
	 */
	public static function too_long( string $field, string $value ): bool {
		$limits = wp_get_comment_fields_max_lengths();

		/**
		 * Filters the longest value a held comment may carry for one field. A longer one is refused, as core refuses it.
		 *
		 * @param int    $max   Default: the length of the database column.
		 * @param string $field comment_content, comment_author, comment_author_email or comment_author_url.
		 */
		$max = (int) apply_filters( 'axle_read_only_mode_held_max_length', (int) ( $limits[ $field ] ?? 0 ), $field );

		return $max > 0 && strlen( $value ) > $max;
	}

	/**
	 * Keeps one submission to replay later.
	 *
	 * @param array $entry       type, post, content, and for a comment author, email, url, parent and user. Other plugins add their own keys.
	 * @param bool  $per_address Whether the per-address limit applies. False for entries an administrator adds from a file.
	 * @return bool Whether it was kept. False when the list is full.
	 */
	public function hold( array $entry, bool $per_address = true ): bool {
		$entry = array_merge(
			array(
				'type'  => 'comment',
				'time'  => time(),
				'tries' => 0,
			),
			$entry
		);

		$hash = md5( wp_json_encode( array( $entry['type'], $entry['post'] ?? 0, $entry['email'] ?? '', $entry['content'] ?? '', $entry['data'] ?? '' ) ) );

		$limit = self::limit();

		/**
		 * Filters how many submissions one address may keep during one freeze, so one bot cannot fill the list.
		 *
		 * Signed-in people and entries without an address are not counted.
		 *
		 * @param int $per_ip Default 20. At least 1.
		 */
		$per_ip = max( 1, (int) apply_filters( 'axle_read_only_mode_held_per_ip_limit', 20 ) );
		$from   = $per_address && empty( $entry['user'] ) ? (string) ( $entry['ip'] ?? '' ) : '';

		$entry['hash'] = $hash;
		$entry['id']   = substr( $hash, 0, 12 ) . dechex( $entry['time'] );
		$kept          = false;
		$added         = false;

		$locked = $this->change(
			static function ( array $all ) use ( $entry, $hash, $limit, $per_ip, $from, &$kept, &$added ): ?array {
				// Pressing the button twice keeps one.
				foreach ( $all as $held ) {
					if ( ( $held['hash'] ?? '' ) === $hash ) {
						$kept = true;

						return null;
					}
				}

				if ( count( $all ) >= $limit ) {
					return null;
				}

				if ( '' !== $from ) {
					$mine = 0;
					foreach ( $all as $held ) {
						if ( empty( $held['user'] ) && ( $held['ip'] ?? '' ) === $from ) {
							++$mine;
						}
					}
					if ( $mine >= $per_ip ) {
						return null;
					}
				}

				$all[] = $entry;
				$kept  = true;
				$added = true;

				return $all;
			}
		);

		if ( ! $locked || ! $kept ) {
			return false;
		}

		if ( ! $added ) {
			return true;
		}

		$this->schedule_sweep();

		/**
		 * Fires when a submission is kept to be posted when the freeze ends.
		 *
		 * @param array $entry The submission: id, type, time, post, author, email, content and more. Personal data.
		 */
		do_action( 'axle_read_only_mode_held', $entry );

		return true;
	}

	/**
	 * Removes held submissions without posting them.
	 *
	 * @param string $id One entry's ID, or empty for all.
	 * @return int Entries removed.
	 */
	public function discard( string $id = '' ): int {
		$gone = 0;
		$this->change(
			static function ( array $all ) use ( $id, &$gone ): ?array {
				$kept = '' === $id ? array() : array_values(
					array_filter(
						$all,
						static function ( array $entry ) use ( $id ): bool {
							return ( $entry['id'] ?? '' ) !== $id;
						}
					)
				);
				$gone = count( $all ) - count( $kept );

				return $gone ? $kept : null;
			}
		);

		if ( $gone ) {
			/**
			 * Fires when held submissions are discarded without being posted.
			 *
			 * @param int    $gone Entries removed.
			 * @param string $id   The entry, or empty for all.
			 */
			do_action( 'axle_read_only_mode_held_discarded', $gone, $id );
		}

		return $gone;
	}

	/**
	 * A freeze ended: replay shortly, from WP-Cron, so the person who unfroze is not kept waiting.
	 *
	 * @param array  $freeze   The freeze that ended.
	 * @param string $ended_by How it ended.
	 */
	public function on_ended( $freeze = array(), $ended_by = 'user' ): void {
		unset( $freeze );
		if ( 'replaced' === $ended_by ) {
			return;
		}

		$this->purge();
		if ( ! $this->sendable() ) {
			return;
		}

		$this->schedule( 30 );
	}

	/**
	 * A network freeze ended: every site gets its turn, from WP-Cron.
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
	 * WP-Cron event after a network freeze: a batch of sites schedules the replay of its own held comments.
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
	 * Deletes held submissions that are past the retention period.
	 *
	 * Reading the list hides them, this removes them, so a name, email address and text are not kept for good.
	 *
	 * @return int Entries deleted.
	 */
	public function purge(): int {
		$saved = get_option( self::OPTION, array() );
		$total = is_array( $saved ) ? count( $saved ) : 0;
		if ( ! $total || $total === $this->count() ) {
			return 0;
		}

		$gone = 0;
		$this->change(
			static function ( array $all ) use ( $total, &$gone ): array {
				$gone = $total - count( $all );

				return $all;
			}
		);

		if ( $gone > 0 ) {
			/**
			 * Fires when held submissions past the retention period are deleted.
			 *
			 * @param int $gone Entries deleted.
			 */
			do_action( 'axle_read_only_mode_held_purged', $gone );
		}

		return max( 0, $gone );
	}

	/**
	 * WP-Cron event, while submissions are held: delete the old ones, post the rest if the site is open, and come back.
	 *
	 * This also covers a freeze that ended without the end hook, such as removing the AXLE_READ_ONLY_MODE constant.
	 */
	public function sweep(): void {
		$this->purge();
		if ( ! $this->count() ) {
			return;
		}

		if ( $this->state->is_frozen() || ! $this->sendable() ) {
			$this->schedule_sweep();

			return;
		}

		$this->schedule( 30 );
	}

	/**
	 * Schedules the next sweep, if none is waiting.
	 */
	private function schedule_sweep(): void {
		/**
		 * Filters how many seconds pass between sweeps of the held list.
		 *
		 * @param int $seconds Default 86400 (a day). At least 60.
		 */
		$seconds = max( 60, (int) apply_filters( 'axle_read_only_mode_held_sweep_interval', DAY_IN_SECONDS ) );
		if ( ! wp_next_scheduled( self::SWEEP ) ) {
			wp_schedule_single_event( time() + $seconds, self::SWEEP );
		}
	}

	/**
	 * Schedules a replay.
	 *
	 * @param int $delay Seconds from now.
	 */
	private function schedule( int $delay ): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON );
		}
	}

	/**
	 * WP-Cron event: replay a batch, and come back for the rest.
	 */
	public function run(): void {
		if ( $this->state->is_frozen() ) {
			// Still frozen. The next end schedules it again.
			return;
		}

		if ( $this->replay()['left'] ) {
			$this->schedule( 60 );
		}
	}

	/**
	 * Posts held submissions, oldest first.
	 *
	 * @param int $batch How many to try. 0 for the default.
	 * @return array{posted: int, failed: int, dropped: int, left: int}
	 */
	public function replay( int $batch = 0 ): array {
		$result = array(
			'posted'  => 0,
			'failed'  => 0,
			'dropped' => 0,
			'left'    => 0,
		);

		if ( $this->state->is_frozen() ) {
			$result['left'] = count( $this->sendable() );

			return $result;
		}

		/**
		 * Filters how many held submissions are posted in one run.
		 *
		 * @param int $batch Default 25.
		 */
		$batch   = $batch > 0 ? $batch : max( 1, (int) apply_filters( 'axle_read_only_mode_replay_batch', 25 ) );
		$all     = $this->sendable();
		$handled = array();
		$sent    = array();

		foreach ( $all as $index => $entry ) {
			if ( $index >= $batch ) {
				break;
			}

			$done = $this->replay_one( $entry );
			if ( true === $done ) {
				++$result['posted'];
				$sent[]                                     = (string) ( $entry['id'] ?? '' );
				$sent[]                                     = (string) ( $entry['from'] ?? '' );
				$handled[ (string) ( $entry['id'] ?? '' ) ] = null;
			} elseif ( false === $done ) {
				++$result['dropped'];
				$handled[ (string) ( $entry['id'] ?? '' ) ] = null;
			} else {
				// A temporary failure: keep it, but give up after three tries.
				$entry['tries'] = (int) ( $entry['tries'] ?? 0 ) + 1;
				if ( $entry['tries'] < 3 ) {
					$handled[ (string) ( $entry['id'] ?? '' ) ] = $entry;
				} else {
					++$result['dropped'];
					$handled[ (string) ( $entry['id'] ?? '' ) ] = null;
				}
				++$result['failed'];
			}
		}

		// Comments held while this batch ran are in the saved list, not in $all: only the entries handled here are removed or updated.
		$left = count( $all ) - min( $batch, count( $all ) );
		$this->change(
			static function ( array $current ) use ( $handled, &$left ): array {
				$keep = array();
				foreach ( $current as $entry ) {
					$id = (string) ( $entry['id'] ?? '' );
					if ( ! array_key_exists( $id, $handled ) ) {
						$keep[] = $entry;
					} elseif ( null !== $handled[ $id ] ) {
						// Only the count of tries changes: a mark set while this batch ran stays.
						$keep[] = array_merge( $entry, array( 'tries' => $handled[ $id ]['tries'] ) );
					}
				}
				$left = count(
					array_filter(
						$keep,
						static function ( array $entry ): bool {
							return empty( $entry['carried'] );
						}
					)
				);

				return $keep;
			}
		);
		$result['left'] = $left;

		// A copy of this list on another server must not be added here again after it was sent.
		$this->remember( $sent );

		/**
		 * Fires after a run of held submissions was posted.
		 *
		 * @param array $result posted, failed, dropped and left.
		 */
		do_action( 'axle_read_only_mode_replayed', $result );

		return $result;
	}

	/**
	 * Posts one held submission.
	 *
	 * @param array $entry The submission.
	 * @return bool|null True when posted, false when it can never be posted (drop it), null for a temporary failure.
	 */
	private function replay_one( array $entry ): ?bool {
		/**
		 * Filters how a held submission is replayed. For forms other than comments.
		 *
		 * Return null to leave it to the built-in comment replay (or drop an
		 * unknown type), true when posted, false when it can never be posted,
		 * or a WP_Error for a failure worth another try.
		 *
		 * @param bool|\WP_Error|null $done  Default null.
		 * @param array               $entry The submission.
		 */
		$done = apply_filters( 'axle_read_only_mode_replay_held', null, $entry );
		if ( null !== $done ) {
			return is_wp_error( $done ) ? null : (bool) $done;
		}

		if ( 'comment' !== ( $entry['type'] ?? '' ) ) {
			return false;
		}

		$post_id = (int) ( $entry['post'] ?? 0 );
		$post    = $post_id ? get_post( $post_id ) : null;
		// The post may have been unpublished or closed to comments while the site was frozen.
		if ( ! $post || 'publish' !== $post->post_status || ! comments_open( $post_id ) ) {
			return false;
		}

		// The site's rules may have changed while it was frozen.
		if ( ! (int) ( $entry['user'] ?? 0 ) && get_option( 'comment_registration' ) ) {
			return false;
		}

		$parent = (int) ( $entry['parent'] ?? 0 );
		if ( ! self::parent_fits( $parent, $post_id ) ) {
			return false;
		}

		$gmt  = gmdate( 'Y-m-d H:i:s', (int) $entry['time'] );
		$data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => (string) ( $entry['author'] ?? '' ),
			'comment_author_email' => (string) ( $entry['email'] ?? '' ),
			'comment_author_url'   => (string) ( $entry['url'] ?? '' ),
			'comment_content'      => (string) ( $entry['content'] ?? '' ),
			'comment_parent'       => $parent,
			'comment_type'         => 'comment',
			'user_id'              => (int) ( $entry['user'] ?? 0 ),
			// Empty, not the replayer's, when it was not kept: core would otherwise fill in the address that ran the cron.
			'comment_author_IP'    => (string) ( $entry['ip'] ?? '' ),
			'comment_agent'        => (string) ( $entry['agent'] ?? '' ),
			'comment_date_gmt'     => $gmt,
			'comment_date'         => get_date_from_gmt( $gmt ),
		);

		// Many comments from one place would trip the flood check, which only guards against live floods.
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );
		// A comment its author could post with HTML, as core takes it from them.
		$unfiltered = ! empty( $entry['unfiltered'] ) && (int) ( $entry['user'] ?? 0 ) && user_can( (int) $entry['user'], 'unfiltered_html' );
		if ( $unfiltered ) {
			kses_remove_filters();
		}
		$id = wp_new_comment( wp_slash( $data ), true );
		if ( $unfiltered ) {
			kses_init();
		}
		remove_filter( 'wp_is_comment_flood', '__return_false', 99 );

		if ( is_wp_error( $id ) ) {
			// A duplicate or a refusal by the site's rules will not change on a retry.
			return in_array( $id->get_error_code(), array( 'comment_duplicate', 'comment_flood' ), true ) ? false : null;
		}

		/**
		 * Fires after a held comment was posted.
		 *
		 * @param int   $comment_id The new comment.
		 * @param array $entry      The held submission.
		 */
		do_action( 'axle_read_only_mode_replayed_comment', (int) $id, $entry );

		return true;
	}

	/**
	 * Adds held submissions to Tools > Export Personal Data.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ): array {
		$exporters['axle-read-only-mode-held'] = array(
			'exporter_friendly_name' => __( 'Axle Read-Only Mode: submissions held during a freeze', 'axle-read-only-mode' ),
			'callback'               => array( $this, 'export' ),
		);

		return (array) $exporters;
	}

	/**
	 * Adds held submissions to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ): array {
		$erasers['axle-read-only-mode-held'] = array(
			'eraser_friendly_name' => __( 'Axle Read-Only Mode: submissions held during a freeze', 'axle-read-only-mode' ),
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
		$data = array();
		foreach ( $this->all() as $entry ) {
			if ( ! self::is_from( $entry, (string) $email ) ) {
				continue;
			}

			$data[] = array(
				'group_id'    => 'axle-read-only-mode-held',
				'group_label' => __( 'Comments held during a freeze', 'axle-read-only-mode' ),
				'item_id'     => 'axle-read-only-mode-held-' . ( $entry['id'] ?? '' ),
				'data'        => array(
					array(
						'name'  => __( 'Date', 'axle-read-only-mode' ),
						'value' => gmdate( 'Y-m-d H:i:s', (int) $entry['time'] ),
					),
					array(
						'name'  => __( 'Name', 'axle-read-only-mode' ),
						'value' => (string) ( $entry['author'] ?? '' ),
					),
					array(
						'name'  => __( 'Comment', 'axle-read-only-mode' ),
						'value' => (string) ( $entry['content'] ?? '' ),
					),
					array(
						'name'  => __( 'Form fields', 'axle-read-only-mode' ),
						'value' => self::field_text( $entry ),
					),
					array(
						'name'  => __( 'IP address', 'axle-read-only-mode' ),
						'value' => (string) ( $entry['ip'] ?? '' ),
					),
					array(
						'name'  => __( 'Browser', 'axle-read-only-mode' ),
						'value' => (string) ( $entry['agent'] ?? '' ),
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
	 * Personal data eraser: removes the held submissions from this email address.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email ): array {
		$removed = false;
		$this->change(
			static function ( array $all ) use ( $email, &$removed ): ?array {
				$kept    = array_values(
					array_filter(
						$all,
						static function ( array $entry ) use ( $email ): bool {
							return ! self::is_from( $entry, (string) $email );
						}
					)
				);
				$removed = count( $kept ) !== count( $all );

				return $removed ? $kept : null;
			}
		);

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Whether a held submission came from an email address.
	 *
	 * @param array  $entry The submission.
	 * @param string $email Email address.
	 * @return bool
	 */
	private static function is_from( array $entry, string $email ): bool {
		if ( '' === $email ) {
			return false;
		}

		if ( 0 === strcasecmp( (string) ( $entry['email'] ?? '' ), $email ) ) {
			return true;
		}

		// A form entry can carry the address in any field.
		foreach ( (array) ( $entry['data'] ?? array() ) as $value ) {
			if ( is_string( $value ) && 0 === strcasecmp( trim( $value ), $email ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What was typed in a form entry, as lines of name and value, for the export. Empty for a comment.
	 *
	 * @param array $entry The submission.
	 * @return string
	 */
	private static function field_text( array $entry ): string {
		$lines = array();
		foreach ( (array) ( $entry['data'] ?? array() ) as $name => $value ) {
			if ( '_' !== substr( (string) $name, 0, 1 ) ) {
				$lines[] = $name . ': ' . ( is_array( $value ) ? implode( ', ', $value ) : (string) $value );
			}
		}

		return implode( "\n", $lines );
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
			'<p>' . esc_html__( 'A comment sent while the site is frozen is kept with its text, name, email address, website, IP address and browser until the freeze ends. It is then posted as a normal comment and the saved copy is removed. A comment that is never posted is removed after 30 days.', 'axle-read-only-mode' ) . '</p>'
			. '<p>' . esc_html__( 'When a site moves to another server, an administrator can download what is held as a file, with the same details, and add it on the new server. The site does not keep a copy of that file.', 'axle-read-only-mode' ) . '</p>'
			. '<p>' . esc_html__( 'When "Form entries" is on, a Contact Form 7 or Gravity Forms entry sent while the site is frozen is kept with every field the visitor typed, their IP address and browser, until the freeze ends. It is then sent through the form as normal and the saved copy is removed. An entry that is never sent is removed after 30 days.', 'axle-read-only-mode' ) . '</p>'
		);
	}
}
