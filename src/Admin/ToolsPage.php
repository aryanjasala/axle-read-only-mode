<?php
/**
 * Tools > Read-Only Mode.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Admin;

use AryanX\Axle\ReadOnlyMode\AllowList;
use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Carry;
use AryanX\Axle\ReadOnlyMode\Checks;
use AryanX\Axle\ReadOnlyMode\Freezer;
use AryanX\Axle\ReadOnlyMode\Green;
use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Guards\Blocker;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\Proof;
use AryanX\Axle\ReadOnlyMode\PaymentGrace;
use AryanX\Axle\ReadOnlyMode\Planner;
use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Scopes;
use AryanX\Axle\ReadOnlyMode\Service;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use AryanX\Axle\ReadOnlyMode\Waiting;
use const AryanX\Axle\ReadOnlyMode\PLUGIN_FILE;
use const AryanX\Axle\ReadOnlyMode\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Freeze form, live status with countdown, blocked attempts and history.
 */
final class ToolsPage implements Service {

	public const SLUG   = 'axle-read-only-mode';
	public const ACTION = 'axle_read_only_mode';

	/**
	 * The admin-ajax action that refreshes the "Before you freeze" card.
	 */
	public const CHECK_ACTION = 'axle_read_only_mode_check';

	/**
	 * User meta that remembers the "Get started" card was dismissed.
	 */
	public const DISMISSED_META = 'axle_read_only_mode_dismissed_start';

	/**
	 * Saved freeze.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * Starts, extends and ends freezes.
	 *
	 * @var Freezer
	 */
	private Freezer $freezer;

	/**
	 * Blocked attempts.
	 *
	 * @var BlockedLog
	 */
	private BlockedLog $log;

	/**
	 * Past freezes.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * This site's settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The "Before you freeze" checks.
	 *
	 * @var Checks
	 */
	private Checks $checks;

	/**
	 * Planned freezes.
	 *
	 * @var Planner|null
	 */
	private ?Planner $planner;

	/**
	 * Freeze until green.
	 *
	 * @var Green|null
	 */
	private ?Green $green;

	/**
	 * Lets shoppers who are already paying finish.
	 *
	 * @var PaymentGrace|null
	 */
	private ?PaymentGrace $grace;

	/**
	 * Comments kept during a freeze.
	 *
	 * @var Held|null
	 */
	private ?Held $held;

	/**
	 * People waiting to hear that a freeze ended.
	 *
	 * @var Waiting|null
	 */
	private ?Waiting $waiting;

	/**
	 * Sets up the screen.
	 *
	 * @param State             $state    Saved freeze.
	 * @param Freezer           $freezer  Starts, extends and ends freezes.
	 * @param BlockedLog        $log      Blocked attempts.
	 * @param History           $history  Past freezes.
	 * @param Settings          $settings This site's settings.
	 * @param Checks            $checks   The "Before you freeze" checks.
	 * @param Planner|null      $planner  Planned freezes.
	 * @param Green|null        $green    Freeze until green.
	 * @param PaymentGrace|null $grace    Lets shoppers who are already paying finish.
	 * @param Held|null         $held     Comments kept during a freeze.
	 * @param Waiting|null      $waiting  People waiting to hear that a freeze ended.
	 */
	public function __construct( State $state, Freezer $freezer, BlockedLog $log, History $history, Settings $settings, Checks $checks, ?Planner $planner = null, ?Green $green = null, ?PaymentGrace $grace = null, ?Held $held = null, ?Waiting $waiting = null ) {
		$this->held     = $held;
		$this->waiting  = $waiting;
		$this->grace    = $grace;
		$this->green    = $green;
		$this->planner  = $planner;
		$this->checks   = $checks;
		$this->state    = $state;
		$this->freezer  = $freezer;
		$this->log      = $log;
		$this->history  = $history;
		$this->settings = $settings;
	}

	/**
	 * Adds the menu entry and the action handler.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
		add_action( 'wp_ajax_' . self::CHECK_ACTION, array( $this, 'ajax_check' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds a link to the screen in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		if ( ! current_user_can( self::capability() ) ) {
			return (array) $links;
		}

		return array_merge( array( '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Read-only mode', 'axle-read-only-mode' ) . '</a>' ), (array) $links );
	}

	/**
	 * Answers the screen's request for fresh checks, as the card's HTML.
	 */
	public function ajax_check(): void {
		check_ajax_referer( self::CHECK_ACTION );

		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( null, 403 );
		}

		// What the freeze being set up would be: see Checks::context().
		$result = $this->checks->run(
			array(
				'minutes'  => isset( $_GET['minutes'] ) ? absint( $_GET['minutes'] ) : Freezer::default_duration(),
				'start'    => isset( $_GET['start'] ) ? self::parse_start( sanitize_text_field( wp_unslash( $_GET['start'] ) ) ) : 0,
				'scope'    => isset( $_GET['freeze_scope'] ) ? sanitize_key( wp_unslash( $_GET['freeze_scope'] ) ) : Scopes::default_scope(),
				'cron'     => ! empty( $_GET['cron'] ),
				'visitors' => ! empty( $_GET['visitors'] ),
			)
		);

		ob_start();
		self::render_check_items( $result );

		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'editing' => $result['editing'],
				'confirm' => self::confirm_message( $result['editing'] ),
				'summary' => self::check_summary( $result ),
			)
		);
	}

	/**
	 * Turns the start field's value into a time in the site's time zone.
	 *
	 * @param string $value A datetime-local value, or an empty string.
	 * @return int Unix time, 0 when empty or not a date.
	 */
	public static function parse_start( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}

		try {
			return ( new \DateTimeImmutable( $value, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * The words the freeze confirm step shows when people are editing.
	 *
	 * @param int $editing Other people with a post open.
	 * @return string Empty when nobody is.
	 */
	public static function confirm_message( int $editing ): string {
		$sentence = Checks::editing_sentence( $editing );

		return '' === $sentence ? '' : $sentence . ' ' . __( 'You can unfreeze at any time. Freeze anyway?', 'axle-read-only-mode' );
	}

	/**
	 * One line for screen readers: how many items need a look.
	 *
	 * @param array $result Result of Checks::run().
	 * @return string
	 */
	private static function check_summary( array $result ): string {
		return $result['attention']
			? sprintf(
				/* translators: %d: number of checks. */
				_n( '%d check needs a look before you freeze.', '%d checks need a look before you freeze.', $result['attention'], 'axle-read-only-mode' ),
				$result['attention']
			)
			: __( 'Nothing would be interrupted.', 'axle-read-only-mode' );
	}

	/**
	 * URL that runs a freeze action from a link (admin bar, notices).
	 *
	 * @param string $task    unfreeze, extend or quick_freeze.
	 * @param int    $minutes Minutes, for extend and quick_freeze.
	 * @return string
	 */
	public static function action_url( string $task, int $minutes = 0 ): string {
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action'  => self::ACTION,
						'task'    => $task,
						'minutes' => $minutes,
					)
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Capability needed to freeze and unfreeze.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to freeze and unfreeze the site.
		 *
		 * @param string $capability Default manage_options.
		 */
		return (string) apply_filters( 'axle_read_only_mode_capability', 'manage_options' );
	}

	/**
	 * Registers Tools > Read-Only Mode.
	 */
	public function add_page(): void {
		$hook = add_management_page(
			__( 'Read-Only Mode', 'axle-read-only-mode' ),
			__( 'Read-Only Mode', 'axle-read-only-mode' ),
			self::capability(),
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue_assets' ) );
			add_action( "load-{$hook}", array( $this, 'add_help' ) );
			add_action( "load-{$hook}", array( $this, 'load_carry_preview' ) );
		}
	}

	/**
	 * The uploaded file to preview, or why it could not be read. Null on every other request.
	 *
	 * @var string|\WP_Error|null
	 */
	private $carry_file;

	/**
	 * Whether this request is the file upload that previews held submissions from another server.
	 *
	 * It is a POST to the screen itself, which shows the preview without storing the file, so the
	 * freeze lets it through: only with this plugin's nonce, from someone who may unfreeze anyway.
	 *
	 * @return bool
	 */
	public static function is_carry_preview(): bool {
		if ( 'POST' !== Blocker::method() || self::SLUG !== Request::key( 'page' ) || ! current_user_can( self::capability() ) ) {
			return false;
		}

		$task  = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		return 'carry_preview' === $task && false !== wp_verify_nonce( $nonce, self::ACTION );
	}

	/**
	 * Takes the uploaded file before the screen prints.
	 */
	public function load_carry_preview(): void {
		if ( ! $this->held || ! isset( $_POST['task'] ) || 'carry_preview' !== sanitize_key( wp_unslash( $_POST['task'] ) ) ) {
			return;
		}

		check_admin_referer( self::ACTION );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to freeze this site.', 'axle-read-only-mode' ), 403 );
		}

		nocache_headers();
		$this->carry_file = CarryView::uploaded();
	}

	/**
	 * Adds the Help tabs: an overview, and one tab for each job the screen does.
	 */
	public function add_help(): void {
		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'Read-only mode stops anything from being saved while you migrate or deploy. Visitors can still read the site. Pick what to freeze, how long it lasts and who can keep working, then start it now or plan it for later.', 'axle-read-only-mode' ) . '</p>',
				),
				array(
					'id'      => 'freeze',
					'title'   => __( 'Freezing the site', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'The card called Before you freeze lists who has a post open, posts due to publish and scheduled tasks that the freeze would interrupt. It only informs you. Every freeze can have an end time, so a deploy that fails cannot leave the site frozen. You can freeze everything, only content, or only settings and code.', 'axle-read-only-mode' ) . '</p>',
				),
				array(
					'id'      => 'planned',
					'title'   => __( 'Planned freezes', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'On the Planned tab you choose a start time, a length and a scope. The freeze starts by itself, even when WP-Cron is slow. From a few minutes before, everyone who is writing sees a countdown. A planned freeze can repeat every week on the days you choose. The check before freezing runs again at the start, and its findings go in the start email.', 'axle-read-only-mode' ) . '</p>',
				),
				array(
					'id'      => 'editing',
					'title'   => __( 'While you write', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'If a freeze starts while you are in the block editor, your changes wait in your browser. When the freeze ends they are saved for you, unless someone else changed the post meanwhile. Then you see both versions and choose. In the classic editor the form stays as it is.', 'axle-read-only-mode' ) . '</p>',
				),
				array(
					'id'      => 'cli',
					'title'   => __( 'From a deploy script', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'WP-CLI is never blocked, so scripts can freeze, import and unfreeze:', 'axle-read-only-mode' ) . '</p><ul>'
						. implode(
							'',
							array_map(
								static function ( string $command ): string {
									return '<li><code>' . esc_html( $command ) . '</code></li>';
								},
								self::cli_commands()
							)
						) . '</ul>',
				),
				array(
					'id'      => 'green',
					'title'   => __( 'Until the smoke test passes', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'With Axle Smoke Test active, a freeze can end when the smoke test passes instead of at a time. The freeze asks Smoke Test for a run when it starts and ends on the first green result. A run that is not green keeps the site frozen and tells you why, and Smoke Test can roll an update back while the freeze is on. A hard limit, two hours by default, ends the freeze with a warning so a stuck run cannot hold the site forever.', 'axle-read-only-mode' ) . '</p>',
				),
				array(
					'id'      => 'allow',
					'title'   => __( 'What keeps working', 'axle-read-only-mode' ),
					'content' => '<p>' . esc_html__( 'On the Settings tab, the allow-list names requests, ajax actions, paths and users that keep working during a freeze, such as a payment webhook. With WooCommerce, payments that began before a freeze can finish during its first minutes without it. Emails tell you when a freeze starts, ends or is extended.', 'axle-read-only-mode' ) . '</p>',
				),
			)
		);
	}

	/**
	 * The deploy-script commands shown in the Help tab.
	 *
	 * @return string[]
	 */
	public static function cli_commands(): array {
		return array(
			'wp axle-read-only-mode check --minutes=30',
			'wp axle-read-only-mode on --minutes=30 --reason="Moving servers"',
			'wp axle-read-only-mode on --minutes=30 --scope=content',
			'wp axle-read-only-mode on --until-green --reason="Release night"',
			'wp axle-read-only-mode off',
		);
	}

	/**
	 * Shared styles, screen styles, and the countdown and copy script.
	 */
	public function enqueue_assets(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-read-only-mode-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		wp_enqueue_script( 'axle-read-only-mode-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-a11y' ), VERSION, true );
		wp_add_inline_script(
			'axle-read-only-mode-admin',
			'window.axleReadOnlyModeCheck = ' . wp_json_encode(
				array(
					'url'     => admin_url( 'admin-ajax.php' ),
					'action'  => self::CHECK_ACTION,
					'nonce'   => wp_create_nonce( self::CHECK_ACTION ),
					'failed'  => __( 'The checks could not be loaded. You can still freeze the site.', 'axle-read-only-mode' ),
					'loading' => __( 'Checking what a freeze would interrupt.', 'axle-read-only-mode' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		$frozen    = $this->state->is_frozen();
		$network   = $this->state->network_applies();
		$scheduled = ! $frozen && $this->state->is_scheduled();

		if ( $network ) {
			$badge = array(
				'warning',
				Scopes::ALL === $this->state->scope()
					? __( 'Frozen by the network', 'axle-read-only-mode' )
					/* translators: %s: what is frozen, e.g. "Content frozen". */
					: sprintf( __( '%s by the network', 'axle-read-only-mode' ), Scopes::status( $this->state->scope() ) ),
			);
		} elseif ( $frozen ) {
			$badge = array( 'warning', Scopes::status( $this->state->scope() ) );
		} elseif ( $scheduled ) {
			$badge = array( 'info', __( 'Freeze scheduled', 'axle-read-only-mode' ) );
		} else {
			$badge = array( 'neutral', __( 'Not frozen', 'axle-read-only-mode' ) );
		}
		?>
		<div class="wrap axle-ui axle-rom-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Read-Only Mode', 'axle-read-only-mode' ); ?></h1>
			<span class="axle-status"><?php self::badge( $badge[0], $badge[1] ); ?></span>
			<hr class="wp-header-end">
			<?php self::render_tabs( self::page_url(), self::current_tab() ); ?>

			<?php
			if ( 'settings' === self::current_tab() ) {
				$this->render_settings_tab();
			} elseif ( 'plans' === self::current_tab() && $this->planner ) {
				$this->render_plans_tab();
			} else {
				$this->render_freeze_tab();
			}

			AxleUi::footer();
			?>
		</div>
		<?php
	}

	/**
	 * Prints the planned freezes tab.
	 */
	private function render_plans_tab(): void {
		$this->render_notices();

		if ( $this->planner ) {
			PlansView::render(
				$this->planner,
				admin_url( 'admin-post.php' ),
				self::ACTION,
				self::page_url( 'plans' ),
				__( 'Plan a freeze ahead. It starts by itself, and everyone who is writing gets a countdown before it does.', 'axle-read-only-mode' )
			);
		}
	}

	/**
	 * Prints the "Get started" card until its steps are done or it is dismissed.
	 */
	private function render_get_started(): void {
		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return;
		}

		$notify = $this->settings->notify();
		$steps  = array(
			array(
				'title' => __( 'Choose what keeps working', 'axle-read-only-mode' ),
				'text'  => __( 'Add a payment webhook, a login callback or a user to the allow-list, so a freeze does not break them.', 'axle-read-only-mode' ),
				'done'  => array_sum( ( new AllowList( $this->settings ) )->counts() ) > 0,
				'url'   => self::page_url( 'settings' ),
				'label' => __( 'Open settings', 'axle-read-only-mode' ),
			),
			array(
				'title' => __( 'Get an email when a freeze starts or ends', 'axle-read-only-mode' ),
				'text'  => __( 'Useful when a freeze starts at night and you are not watching.', 'axle-read-only-mode' ),
				'done'  => ! empty( $notify['enabled'] ),
				'url'   => self::page_url( 'settings' ),
				'label' => __( 'Turn on emails', 'axle-read-only-mode' ),
			),
			array(
				'title' => __( 'Plan your first freeze', 'axle-read-only-mode' ),
				'text'  => __( 'Pick a start time. Everyone who is writing gets a countdown first.', 'axle-read-only-mode' ),
				'done'  => (bool) $this->history->all() || ( $this->planner && (bool) $this->planner->all() ),
				'url'   => self::page_url( 'plans' ),
				'label' => __( 'Plan a freeze', 'axle-read-only-mode' ),
			),
		);

		if ( ! in_array( false, wp_list_pluck( $steps, 'done' ), true ) ) {
			return;
		}
		?>
		<section class="axle-card axle-card--dismissible axle-rom-start" aria-labelledby="axle-rom-start-title">
			<h2 class="axle-card__title" id="axle-rom-start-title"><?php esc_html_e( 'Get started', 'axle-read-only-mode' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="task" value="dismiss_start">
				<?php AxleUi::dismiss_button(); ?>
			</form>
			<ol class="axle-steps">
				<?php foreach ( $steps as $step ) : ?>
					<li class="axle-step">
						<div class="axle-step__body">
							<strong class="axle-step__title"><?php echo esc_html( $step['title'] ); ?></strong>
							<p><?php echo esc_html( $step['text'] ); ?></p>
						</div>
						<?php if ( $step['done'] ) : ?>
							<?php self::badge( 'good', __( 'Done', 'axle-read-only-mode' ) ); ?>
						<?php else : ?>
							<a class="button" href="<?php echo esc_url( $step['url'] ); ?>"><?php echo esc_html( $step['label'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
		<?php
	}

	/**
	 * Prints the settings tab.
	 */
	private function render_settings_tab(): void {
		?>
		<p class="axle-intro"><?php esc_html_e( 'Choose what keeps working while the site is frozen.', 'axle-read-only-mode' ); ?></p>
		<?php
		$this->render_notices();
		SettingsView::render( $this->settings, admin_url( 'admin-post.php' ), self::ACTION );
	}

	/**
	 * Prints the freeze tab: status or form, what was blocked, history.
	 */
	private function render_freeze_tab(): void {
		?>
		<p class="axle-intro"><?php esc_html_e( 'Freeze the site before you migrate it or deploy a database. Visitors can still read it. Until the freeze ends, the content, settings and code it covers cannot be changed. Logins, the plugin\'s own log, people and requests you let through, and WP-CLI can still write.', 'axle-read-only-mode' ); ?></p>

		<?php
		$this->render_notices();
		$this->render_green_timeout_notice();

		if ( is_wp_error( $this->carry_file ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $this->carry_file->get_error_message() ) );
		} elseif ( null !== $this->carry_file && $this->held ) {
			CarryView::preview( $this->held, $this->carry_file );
		}

		if ( $this->state->forced_by_constant() ) {
			printf( '<div class="notice notice-warning inline is-dismissible"><p>%s</p></div>', esc_html__( 'The site is frozen by the AXLE_READ_ONLY_MODE constant in wp-config.php. Remove it to unfreeze.', 'axle-read-only-mode' ) );
		} else {
			if ( $this->state->network_applies() ) {
				$this->render_network();
			}

			if ( $this->state->is_running() ) {
				$this->render_status();
			} elseif ( $this->state->is_scheduled() ) {
				$this->render_scheduled();
			} else {
				$this->render_get_started();
				$this->render_form();
			}
		}

		$this->render_stats();
		$this->render_held();
		$this->render_blocked();
		?>

		<?php
		$this->render_history();
	}

	/**
	 * Warns for a day after a freeze ended at its hard limit without a green smoke test.
	 */
	private function render_green_timeout_notice(): void {
		$latest = $this->history->all()[0] ?? array();
		if ( 'green_timeout' !== ( $latest['ended_by'] ?? '' ) || time() - (int) ( $latest['end'] ?? 0 ) > DAY_IN_SECONDS || $this->state->is_frozen() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'The last freeze ended at its hard limit without a green smoke test. Saving works again. Check the site before you trust it.', 'axle-read-only-mode' ),
			esc_url( Green::smoke_test_url( (int) ( $latest['run'] ?? 0 ) ) ),
			esc_html__( 'See the smoke test', 'axle-read-only-mode' )
		);
	}

	/**
	 * The screen's address.
	 *
	 * @param string $tab Tab to open, empty for the first.
	 * @return string
	 */
	public static function page_url( string $tab = '' ): string {
		return admin_url( 'tools.php?page=' . self::SLUG . ( '' !== $tab ? '&tab=' . $tab : '' ) );
	}

	/**
	 * The tab being shown: freeze or settings.
	 *
	 * @return string
	 */
	public static function current_tab(): string {
		$tab = Request::key( 'tab' );

		return in_array( $tab, array( 'settings', 'plans' ), true ) ? $tab : 'freeze';
	}

	/**
	 * Prints the tabs shared by the site and network screens.
	 *
	 * @param string $url Screen address without a tab.
	 * @param string $current freeze, plans or settings.
	 */
	public static function render_tabs( string $url, string $current ): void {
		$tabs = array(
			'freeze'   => __( 'Freeze', 'axle-read-only-mode' ),
			'plans'    => __( 'Planned', 'axle-read-only-mode' ),
			'settings' => __( 'Settings', 'axle-read-only-mode' ),
		);
		?>
		<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Read-Only Mode sections', 'axle-read-only-mode' ); ?>">
			<?php foreach ( $tabs as $tab => $label ) : ?>
				<?php if ( $tab === $current ) : ?>
					<a class="nav-tab nav-tab-active" href="<?php echo esc_url( 'freeze' === $tab ? $url : add_query_arg( 'tab', $tab, $url ) ); ?>" aria-current="page"><?php echo esc_html( $label ); ?></a>
				<?php else : ?>
					<a class="nav-tab" href="<?php echo esc_url( 'freeze' === $tab ? $url : add_query_arg( 'tab', $tab, $url ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endif; ?>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Prints a state badge in one of the five Axle tones.
	 *
	 * @param string $tone  good, warning, error, info or neutral.
	 * @param string $label Words for the badge. Colour never carries the meaning alone.
	 */
	public static function badge( string $tone, string $label ): void {
		printf( '<span class="axle-badge axle-badge--%1$s">%2$s</span>', esc_attr( $tone ), esc_html( $label ) );
	}

	/**
	 * A relative time with the exact time in the title.
	 *
	 * @param int    $timestamp Unix time.
	 * @param string $format    Not used. Kept for callers that pass one: the exact time is always in the title.
	 * @return string HTML. Print it through wp_kses() with Html::allowed().
	 */
	public static function time_tag( int $timestamp, string $format = '' ): string {
		return AxleUi::relative_time( $timestamp );
	}

	/**
	 * Prints the numbers at the top: what was blocked.
	 */
	private function render_stats(): void {
		$since   = $this->state->log_since();
		$blocked = $this->log->count( $since );
		$allowed = $this->log->count_allowed( $since );
		if ( ! $blocked && ! $allowed && ! $this->state->is_frozen() ) {
			return;
		}
		?>
		<div class="axle-stats">
			<div class="axle-stat <?php echo esc_attr( $blocked ? 'axle-stat--error' : 'axle-stat--good' ); ?>">
				<span class="axle-stat__value"><?php echo esc_html( number_format_i18n( $blocked ) ); ?></span>
				<span class="axle-stat__label"><?php esc_html_e( 'attempts blocked', 'axle-read-only-mode' ); ?></span>
			</div>
			<div class="axle-stat <?php echo esc_attr( $allowed ? 'axle-stat--good' : '' ); ?>">
				<span class="axle-stat__value"><?php echo esc_html( number_format_i18n( $allowed ) ); ?></span>
				<span class="axle-stat__label"><?php esc_html_e( 'requests allowed through', 'axle-read-only-mode' ); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the network freeze that covers this site.
	 */
	private function render_network(): void {
		$state = $this->state->all();
		?>
		<section class="axle-card axle-rom-network">
			<div class="axle-card__head">
				<h2 class="axle-card__title"><?php esc_html_e( 'The network froze this site', 'axle-read-only-mode' ); ?></h2>
				<?php if ( $state['end'] ) : ?>
					<span class="axle-badge axle-badge--info axle-rom-countdown" role="timer" data-axle-rom-end="<?php echo esc_attr( (string) $state['end'] ); ?>" data-axle-rom-now="<?php echo esc_attr( (string) time() ); ?>" data-axle-rom-label="<?php /* translators: %s: time left, e.g. 1:23:45. */ esc_attr_e( 'Ends in %s', 'axle-read-only-mode' ); ?>">
						<?php
						/* translators: %s: time left, e.g. "2 hours". */
						echo esc_html( sprintf( __( 'Ends in %s', 'axle-read-only-mode' ), human_time_diff( time(), (int) $state['end'] ) ) );
						?>
					</span>
				<?php endif; ?>
			</div>
			<?php if ( '' !== $state['reason'] ) : ?>
				<p class="axle-rom-reason"><?php echo esc_html( $state['reason'] ); ?></p>
			<?php endif; ?>
			<p>
				<?php
				/* translators: %s: scope of the freeze, e.g. "Content only". */
				echo esc_html( sprintf( __( 'Scope: %s', 'axle-read-only-mode' ), Scopes::label( $this->state->scope() ) ) );
				?>
			</p>
			<p><?php esc_html_e( 'A network freeze applies on every site it covers. It cannot be lifted from a site, and it overrides anything set here.', 'axle-read-only-mode' ); ?></p>
			<?php if ( $this->grace && $this->grace->until() ) : ?>
				<dl class="axle-facts"><?php $this->render_grace(); ?></dl>
			<?php endif; ?>
			<?php if ( current_user_can( NetworkPage::capability() ) ) : ?>
				<div class="axle-actions"><a class="button" href="<?php echo esc_url( NetworkPage::page_url() ); ?>"><?php esc_html_e( 'Manage in Network Admin', 'axle-read-only-mode' ); ?></a></div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints the live status of the current freeze.
	 */
	private function render_status(): void {
		$state  = $this->state->own();
		$by     = get_userdata( (int) $state['by'] );
		$exempt = array_filter( array_map( 'get_userdata', array_map( 'intval', $state['exempt'] ) ) );
		$green  = $this->state->green_status();
		$run    = (array) $state['green_run'];
		?>
		<section class="<?php echo esc_attr( 'axle-card axle-rom-status' . ( '' !== $green ? ' is-green-' . $green : '' ) ); ?>">
			<div class="axle-card__head">
				<h2 class="axle-card__title"><?php esc_html_e( 'The site is frozen', 'axle-read-only-mode' ); ?></h2>
				<?php if ( 'waiting' === $green ) : ?>
					<?php self::badge( 'info', __( 'Waiting for the smoke test', 'axle-read-only-mode' ) ); ?>
				<?php elseif ( 'failed' === $green ) : ?>
					<?php
					self::badge(
						'error',
						'amber' === ( $run['verdict'] ?? '' )
							? __( 'Smoke test amber', 'axle-read-only-mode' )
							: __( 'Smoke test red', 'axle-read-only-mode' )
					);
					?>
				<?php elseif ( $state['end'] ) : ?>
					<span class="axle-badge axle-badge--info axle-rom-countdown" role="timer" data-axle-rom-end="<?php echo esc_attr( (string) $state['end'] ); ?>" data-axle-rom-now="<?php echo esc_attr( (string) time() ); ?>" data-axle-rom-label="<?php /* translators: %s: time left, e.g. 1:23:45. */ esc_attr_e( 'Ends in %s', 'axle-read-only-mode' ); ?>">
						<?php
						/* translators: %s: time left, e.g. "2 hours". */
						echo esc_html( sprintf( __( 'Ends in %s', 'axle-read-only-mode' ), human_time_diff( time(), (int) $state['end'] ) ) );
						?>
					</span>
				<?php endif; ?>
			</div>

			<?php if ( '' !== $state['reason'] ) : ?>
				<p class="axle-rom-reason"><?php echo esc_html( $state['reason'] ); ?></p>
			<?php endif; ?>

			<?php if ( 'waiting' === $green ) : ?>
				<p class="axle-rom-green" role="status">
					<?php esc_html_e( 'The freeze ends by itself when the smoke test passes.', 'axle-read-only-mode' ); ?>
					<a href="<?php echo esc_url( Green::smoke_test_url() ); ?>"><?php esc_html_e( 'See the smoke test run', 'axle-read-only-mode' ); ?></a>
				</p>
			<?php elseif ( 'failed' === $green ) : ?>
				<p class="axle-rom-green" role="status">
					<?php
					printf(
						/* translators: 1: smoke test verdict, red or amber, 2: run number. */
						esc_html__( 'The last smoke test was %1$s (run %2$d), so the site stays frozen.', 'axle-read-only-mode' ),
						esc_html( (string) ( $run['verdict'] ?? 'red' ) ),
						(int) ( $run['id'] ?? 0 )
					);
					?>
					<a href="<?php echo esc_url( Green::smoke_test_url( (int) ( $run['id'] ?? 0 ) ) ); ?>"><?php esc_html_e( 'See what failed', 'axle-read-only-mode' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'Smoke Test can roll the update back while the freeze is on. Fix it or roll it back, then run the smoke test again.', 'axle-read-only-mode' ); ?></p>
			<?php endif; ?>

			<dl class="axle-facts">
				<dt><?php esc_html_e( 'Started', 'axle-read-only-mode' ); ?></dt>
				<dd>
					<?php
					printf(
						/* translators: 1: start time, such as "5 minutes ago", 2: user name. */
						esc_html__( '%1$s by %2$s', 'axle-read-only-mode' ),
						wp_kses( AxleUi::relative_time( (int) $state['start'] ), Html::allowed() ),
						esc_html( $by ? $by->display_name : __( 'WP-CLI', 'axle-read-only-mode' ) )
					);
					?>
				</dd>
				<dt><?php esc_html_e( 'Ends', 'axle-read-only-mode' ); ?></dt>
				<dd>
					<?php
					if ( '' !== $green ) {
						printf(
							/* translators: %s: the hard limit, such as "in 2 hours". */
							esc_html__( 'When the smoke test passes, and at the latest %s', 'axle-read-only-mode' ),
							wp_kses( AxleUi::relative_time( (int) $state['green_deadline'] ), Html::allowed() )
						);
					} else {
						echo wp_kses( AxleUi::relative_time( (int) $state['end'], __( 'No end time: lasts until you unfreeze', 'axle-read-only-mode' ) ), Html::allowed() );
					}
					?>
				</dd>
				<dt><?php esc_html_e( 'Scope', 'axle-read-only-mode' ); ?></dt>
				<dd><?php echo esc_html( Scopes::label( $this->state->scope() ) ); ?></dd>
				<dt><?php esc_html_e( 'Visitor submissions', 'axle-read-only-mode' ); ?></dt>
				<dd><?php echo esc_html( self::visitors_label( (bool) $state['visitors'], $this->state->scope() ) ); ?></dd>
				<dt><?php esc_html_e( 'Scheduled tasks', 'axle-read-only-mode' ); ?></dt>
				<dd><?php echo esc_html( self::cron_label( (bool) $state['cron'], $this->state->scope() ) ); ?></dd>
				<?php if ( $exempt ) : ?>
					<dt><?php esc_html_e( 'Can still edit', 'axle-read-only-mode' ); ?></dt>
					<dd><?php echo esc_html( implode( ', ', wp_list_pluck( $exempt, 'display_name' ) ) ); ?></dd>
				<?php endif; ?>
				<?php $this->render_grace(); ?>
			</dl>

			<div class="axle-actions">
				<?php
				$this->render_button( 'unfreeze', __( 'Unfreeze now', 'axle-read-only-mode' ), 'primary' );
				if ( '' !== $green ) {
					$this->render_button( 'green_retest', __( 'Run the smoke test again', 'axle-read-only-mode' ), 'secondary' );
				}
				if ( $state['end'] || '' !== $green ) {
					foreach ( Freezer::extend_steps() as $step ) {
						/* translators: %s: length, e.g. "30 minutes". */
						$this->render_button( 'extend', sprintf( __( 'Add %s', 'axle-read-only-mode' ), self::duration_label( $step ) ), 'secondary', array( 'minutes' => $step ) );
					}
				}
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * Prints the facts about shoppers who were already paying: until when they
	 * can finish, and the orders that came through.
	 */
	private function render_grace(): void {
		$until = $this->grace ? $this->grace->until() : 0;
		if ( ! $this->grace || ! $until ) {
			return;
		}

		$orders = $this->grace->listed();
		?>
		<dt><?php esc_html_e( 'Shoppers already paying', 'axle-read-only-mode' ); ?></dt>
		<dd class="axle-rom-grace">
			<?php
			if ( $this->grace->open() ) {
				printf(
					/* translators: %s: when the grace window ends, such as "in 8 minutes". */
					esc_html__( 'Orders already in payment when the freeze started can still finish. The window closes %s. New checkouts wait.', 'axle-read-only-mode' ),
					wp_kses( AxleUi::relative_time( $until ), Html::allowed() )
				);
			} else {
				printf(
					/* translators: %s: when the grace window ended, such as "5 minutes ago". */
					esc_html__( 'The window for orders already in payment when the freeze started closed %s. Every checkout waits now.', 'axle-read-only-mode' ),
					wp_kses( AxleUi::relative_time( $until ), Html::allowed() )
				);
			}
			?>
			<?php if ( $orders ) : ?>
				<ul class="axle-rom-grace__orders">
					<?php foreach ( $orders as $order ) : ?>
						<li>
							<a href="<?php echo esc_url( $order['url'] ); ?>">
								<?php
								/* translators: %s: order number. */
								echo esc_html( sprintf( __( 'Order #%s', 'axle-read-only-mode' ), $order['number'] ) );
								?>
							</a>
							<?php
							if ( $order['paid'] ) {
								self::badge( 'good', __( 'Paid', 'axle-read-only-mode' ) );
							} else {
								self::badge( 'warning', __( 'Not paid yet', 'axle-read-only-mode' ) );
							}
							?>
							<span class="axle-muted"><?php echo esc_html( $order['status'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php elseif ( $this->grace->open() ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'No payment has come through yet.', 'axle-read-only-mode' ); ?></p>
			<?php else : ?>
				<p class="axle-muted"><?php esc_html_e( 'No payment came through in that time.', 'axle-read-only-mode' ); ?></p>
			<?php endif; ?>
		</dd>
		<?php
	}

	/**
	 * Prints a freeze that has not started yet.
	 */
	private function render_scheduled(): void {
		$state = $this->state->own();
		?>
		<section class="axle-card axle-rom-status is-scheduled">
			<div class="axle-card__head">
				<h2 class="axle-card__title">
					<?php
					esc_html_e( 'Freeze scheduled', 'axle-read-only-mode' );
					?>
				</h2>
				<?php self::badge( 'info', __( 'Scheduled', 'axle-read-only-mode' ) ); ?>
			</div>
			<?php if ( '' !== $state['reason'] ) : ?>
				<p class="axle-rom-reason"><?php echo esc_html( $state['reason'] ); ?></p>
			<?php endif; ?>
			<p>
				<?php
				printf(
					/* translators: %s: when the freeze starts, such as "in 2 hours". */
					esc_html__( 'Starts %s.', 'axle-read-only-mode' ),
					wp_kses( AxleUi::relative_time( (int) $state['start'] ), Html::allowed() )
				);
				echo ' ';
				/* translators: %s: scope of the freeze, e.g. "Content only". */
				echo esc_html( sprintf( __( 'Scope: %s', 'axle-read-only-mode' ), Scopes::label( (string) $state['area'] ) ) );
				if ( ! empty( $state['until_green'] ) ) {
					echo ' ' . esc_html__( 'It ends when the smoke test passes.', 'axle-read-only-mode' );
				}
				?>
			</p>
			<div class="axle-actions"><?php $this->render_button( 'unfreeze', __( 'Cancel scheduled freeze', 'axle-read-only-mode' ), 'secondary' ); ?></div>
		</section>
		<?php
	}

	/**
	 * What a freeze does to visitor submissions, for its scope.
	 *
	 * @param bool   $paused Whether the freeze pauses visitor submissions.
	 * @param string $scope  all, content or code.
	 * @return string
	 */
	public static function visitors_label( bool $paused, string $scope ): string {
		if ( ! Scopes::covers( $scope, Scopes::CONTENT ) ) {
			return __( 'Still open: they are content, which this freeze leaves alone', 'axle-read-only-mode' );
		}

		return $paused ? __( 'Paused', 'axle-read-only-mode' ) : __( 'Still open', 'axle-read-only-mode' );
	}

	/**
	 * What a freeze does to scheduled tasks, for its scope.
	 *
	 * @param bool   $paused Whether the freeze holds scheduled tasks.
	 * @param string $scope  all, content or code.
	 * @return string
	 */
	public static function cron_label( bool $paused, string $scope ): string {
		if ( ! $paused ) {
			return __( 'Still running', 'axle-read-only-mode' );
		}
		if ( Scopes::CONTENT === $scope ) {
			return __( 'Paused, except update checks and site checks', 'axle-read-only-mode' );
		}
		if ( Scopes::CODE === $scope ) {
			return __( 'Only update checks and site checks are paused', 'axle-read-only-mode' );
		}

		return __( 'Paused', 'axle-read-only-mode' );
	}

	/**
	 * Prints the "Before you freeze" card.
	 */
	private function render_checks(): void {
		$result = $this->checks->run(
			array(
				'minutes' => Freezer::default_duration(),
				'scope'   => Scopes::default_scope(),
			)
		);
		?>
		<section class="axle-card axle-rom-before" data-axle-rom-confirm="<?php echo esc_attr( self::confirm_message( $result['editing'] ) ); ?>">
			<div class="axle-card__head">
				<h2 class="axle-card__title"><?php esc_html_e( 'Before you freeze', 'axle-read-only-mode' ); ?></h2>
				<span class="spinner axle-rom-before__spinner"></span>
			</div>
			<p class="axle-muted"><?php esc_html_e( 'What a freeze with the choices below would interrupt right now. This only informs you: it never stops a freeze. It updates when you change the length, start or scope.', 'axle-read-only-mode' ); ?></p>
			<div class="axle-rom-before__body" aria-live="polite">
				<?php self::render_check_items( $result ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Prints the items of a checks result.
	 *
	 * @param array $result Result of Checks::run().
	 */
	public static function render_check_items( array $result ): void {
		?>
		<ul class="axle-rom-checks">
			<?php foreach ( $result['items'] as $item ) : ?>
				<li class="axle-rom-check axle-rom-check--<?php echo esc_attr( $item['id'] ); ?>">
					<?php self::badge( $item['tone'], $item['word'] ); ?>
					<div class="axle-rom-check__text">
						<strong><?php echo esc_html( $item['title'] ); ?></strong>
						<?php if ( '' !== $item['detail'] ) : ?>
							<span class="axle-muted"><?php echo esc_html( $item['detail'] ); ?></span>
						<?php endif; ?>
						<?php if ( $item['rows'] ) : ?>
							<ul class="axle-rom-check__rows">
								<?php foreach ( $item['rows'] as $row ) : ?>
									<li><?php echo esc_html( $row ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * Prints the form that starts a freeze.
	 */
	private function render_form(): void {
		$this->render_checks();
		Forms::freeze( admin_url( 'admin-post.php' ), self::ACTION, __( 'Freeze the site', 'axle-read-only-mode' ), $this->state->visitor_message(), null, Green::available() );
	}

	/**
	 * Prints what was blocked during the current or last freeze.
	 */
	private function render_blocked(): void {
		$entries = $this->log->all( $this->state->log_since() );
		if ( ! $entries && ! $this->state->is_frozen() ) {
			return;
		}

		?>
		<section class="axle-card axle-rom-blocked">
			<div class="axle-card__head">
				<h2 class="axle-card__title">
					<?php
					$title = $this->state->is_frozen()
						/* translators: %d: number of blocked attempts. */
						? __( 'Blocked during this freeze (%d)', 'axle-read-only-mode' )
						/* translators: %d: number of blocked attempts. */
						: __( 'Blocked during the last freeze (%d)', 'axle-read-only-mode' );
					echo esc_html( sprintf( $title, $this->log->count( $this->state->log_since() ) ) );
					?>
				</h2>
				<?php self::badge( 'neutral', Scopes::label( $this->state->scope() ) ); ?>
			</div>
			<?php if ( ! $entries ) : ?>
				<div class="axle-empty"><p><?php esc_html_e( 'Nothing yet. Attempts to save, upload, comment or submit a form will be listed here, so you know what to redo on the new server.', 'axle-read-only-mode' ); ?></p></div>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Blocked requests', 'axle-read-only-mode' ); ?>">
				<?php // Core's list-table markup: at 782 px and below each row folds to its time, with a toggle for the rest. ?>
				<table class="wp-list-table widefat striped table-view-list axle-rom-blocked-list">
					<thead>
						<tr>
							<th scope="col" class="column-primary"><?php esc_html_e( 'When', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Who', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Where', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Affects', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Result', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Request', 'axle-read-only-mode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<tr>
								<td class="column-primary"><?php echo wp_kses( self::time_tag( (int) $entry['time'] ), Html::allowed() ); ?><?php AxleUi::toggle_row(); ?></td>
								<td data-colname="<?php esc_attr_e( 'Who', 'axle-read-only-mode' ); ?>"><?php echo esc_html( '' !== BlockedLog::who( $entry ) ? BlockedLog::who( $entry ) : __( 'Visitor', 'axle-read-only-mode' ) ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Where', 'axle-read-only-mode' ); ?>"><?php echo esc_html( self::source_label( (string) $entry['source'] ) ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Affects', 'axle-read-only-mode' ); ?>"><?php echo esc_html( isset( $entry['area'] ) ? Scopes::area_label( (string) $entry['area'] ) : '-' ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Result', 'axle-read-only-mode' ); ?>"><?php self::result_badge( $entry ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Request', 'axle-read-only-mode' ); ?>"><code class="axle-code"><?php echo esc_html( $entry['where'] ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints the comments kept during the freeze, and the people waiting to hear it ended.
	 */
	private function render_held(): void {
		$entries = $this->held ? $this->held->all() : array();
		$waiting = $this->waiting ? $this->waiting->count() : 0;
		if ( ! $this->held && ! $waiting ) {
			return;
		}
		$sendable = $this->held ? $this->held->sendable() : array();

		?>
		<section class="axle-card axle-rom-held">
			<div class="axle-card__head">
				<h2 class="axle-card__title">
					<?php
					/* translators: %d: number of comments. */
					echo esc_html( $entries || $waiting ? sprintf( __( 'Comments held (%d)', 'axle-read-only-mode' ), count( $entries ) ) : __( 'Held submissions', 'axle-read-only-mode' ) );
					?>
				</h2>
			</div>
			<?php if ( $waiting ) : ?>
				<p class="axle-muted">
					<?php
					/* translators: %d: number of people. */
					echo esc_html( sprintf( _n( '%d person asked to be emailed when the freeze ends.', '%d people asked to be emailed when the freeze ends.', $waiting, 'axle-read-only-mode' ), $waiting ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $entries ) : ?>
				<p><?php esc_html_e( 'Visitors who commented during the freeze were told it is saved. They are posted as normal comments, with your moderation and spam checks, shortly after the freeze ends.', 'axle-read-only-mode' ); ?></p>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Held comments', 'axle-read-only-mode' ); ?>">
				<table class="wp-list-table widefat striped table-view-list axle-rom-held-list">
					<thead>
						<tr>
							<th scope="col" class="column-primary"><?php esc_html_e( 'When', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'From', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'On', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Comment', 'axle-read-only-mode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<?php $post = get_post( (int) ( $entry['post'] ?? 0 ) ); ?>
							<tr>
								<td class="column-primary">
									<?php echo wp_kses( self::time_tag( (int) $entry['time'] ), Html::allowed() ); ?>
									<?php if ( ! empty( $entry['carried'] ) ) : ?>
										<br><?php self::badge( 'neutral', __( 'In your download', 'axle-read-only-mode' ) ); ?>
									<?php endif; ?>
									<?php AxleUi::toggle_row(); ?>
								</td>
								<td data-colname="<?php esc_attr_e( 'From', 'axle-read-only-mode' ); ?>"><?php echo esc_html( (string) ( $entry['author'] ?? '' ) ); ?></td>
								<td data-colname="<?php esc_attr_e( 'On', 'axle-read-only-mode' ); ?>"><?php echo esc_html( $post ? get_the_title( $post ) : '-' ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Comment', 'axle-read-only-mode' ); ?>"><?php echo esc_html( wp_trim_words( (string) ( $entry['content'] ?? '' ), 20 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<div class="axle-actions">
					<?php if ( $sendable && ! $this->state->is_frozen() ) : ?>
						<?php $this->render_button( 'replay_held', __( 'Post them now', 'axle-read-only-mode' ), 'primary' ); ?>
					<?php endif; ?>
					<details class="axle-rom-cancel">
						<summary class="button"><?php esc_html_e( 'Discard all', 'axle-read-only-mode' ); ?></summary>
						<div class="axle-confirm axle-confirm--danger" role="group" aria-labelledby="axle-rom-discard-held">
							<p id="axle-rom-discard-held"><?php esc_html_e( 'This deletes every held comment. Visitors were told theirs was saved, and it cannot be brought back.', 'axle-read-only-mode' ); ?></p>
							<div class="axle-actions">
								<?php $this->render_button( 'discard_held', __( 'Yes, discard all held comments', 'axle-read-only-mode' ), 'secondary' ); ?>
							</div>
						</div>
					</details>
				</div>
			<?php endif; ?>
			<?php
			if ( $this->held ) {
				CarryView::download_controls( $entries );
				CarryView::upload_form();
			}
			?>
		</section>
		<?php
	}

	/**
	 * Words for where a request came from.
	 *
	 * @param string $source admin, ajax, rest, front-end or ability.
	 * @return string
	 */
	public static function source_label( string $source ): string {
		$sources = array(
			'admin'     => __( 'Dashboard', 'axle-read-only-mode' ),
			'ajax'      => __( 'Dashboard (ajax)', 'axle-read-only-mode' ),
			'rest'      => __( 'REST API / editor', 'axle-read-only-mode' ),
			'front-end' => __( 'Front end', 'axle-read-only-mode' ),
			'ability'   => __( 'Ability', 'axle-read-only-mode' ),
		);

		return $sources[ $source ] ?? $source;
	}

	/**
	 * Prints whether a logged request was blocked or allowed through.
	 *
	 * @param array $entry Log entry.
	 */
	public static function result_badge( array $entry ): void {
		if ( empty( $entry['allowed'] ) ) {
			self::badge( 'error', __( 'Blocked', 'axle-read-only-mode' ) );
			return;
		}

		$labels = array(
			'code'    => __( 'Allowed by code', 'axle-read-only-mode' ),
			'payment' => __( 'Allowed: already paying', 'axle-read-only-mode' ),
		);

		self::badge( 'good', $labels[ $entry['via'] ?? '' ] ?? __( 'Allowed', 'axle-read-only-mode' ) );
	}

	/**
	 * Prints recent freezes.
	 */
	private function render_history(): void {
		$entries = $this->history->all();
		$ended   = array(
			'user'          => __( 'Unfrozen', 'axle-read-only-mode' ),
			'cli'           => __( 'Unfrozen by WP-CLI', 'axle-read-only-mode' ),
			'replaced'      => __( 'Replaced by a scheduled freeze', 'axle-read-only-mode' ),
			'expired'       => __( 'Ended on time', 'axle-read-only-mode' ),
			'ability'       => __( 'Unfrozen by an AI agent or app', 'axle-read-only-mode' ),
			'green'         => __( 'Smoke test passed', 'axle-read-only-mode' ),
			'green_timeout' => __( 'Hard limit, no green run', 'axle-read-only-mode' ),
		);
		?>
		<section class="axle-card axle-rom-history">
			<h2 class="axle-card__title"><?php esc_html_e( 'Recent freezes', 'axle-read-only-mode' ); ?></h2>
			<?php if ( ! $entries ) : ?>
				<div class="axle-empty">
					<p><?php esc_html_e( 'No freezes yet. Each freeze is listed here once it ends, with how many attempts it blocked.', 'axle-read-only-mode' ); ?></p>
					<a class="button" href="<?php echo esc_url( self::page_url( 'plans' ) ); ?>"><?php esc_html_e( 'Plan a freeze', 'axle-read-only-mode' ); ?></a>
				</div>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Recent freezes', 'axle-read-only-mode' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Started', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Length', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Scope', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Reason', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Ended', 'axle-read-only-mode' ); ?></th>
							<th scope="col" class="num"><?php esc_html_e( 'Blocked', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What changed', 'axle-read-only-mode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<?php
							$by    = get_userdata( (int) $entry['by'] );
							$proof = Proof::for_freeze( (int) $entry['start'] );
							?>
							<tr>
								<td>
									<?php echo wp_kses( AxleUi::relative_time( (int) $entry['start'] ), Html::allowed() ); ?><br>
									<span class="axle-muted"><?php echo esc_html( $by ? $by->display_name : ( BlockedLog::ERASED === (int) $entry['by'] ? __( '(removed)', 'axle-read-only-mode' ) : __( 'WP-CLI', 'axle-read-only-mode' ) ) ); ?></span>
								</td>
								<td><?php echo esc_html( human_time_diff( (int) $entry['start'], (int) $entry['end'] ) ); ?></td>
								<td><?php echo esc_html( Scopes::label( (string) ( $entry['scope'] ?? Scopes::ALL ) ) ); ?></td>
								<td><?php echo esc_html( '' !== $entry['reason'] ? $entry['reason'] : '-' ); ?></td>
								<td><?php echo esc_html( $ended[ $entry['ended_by'] ] ?? $entry['ended_by'] ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( (int) $entry['blocked'] ) ); ?></td>
								<td>
									<?php if ( $proof ) : ?>
										<?php self::badge( $proof['clean'] ? 'good' : 'warning', $proof['clean'] ? __( 'Nothing changed', 'axle-read-only-mode' ) : __( 'Changed', 'axle-read-only-mode' ) ); ?>
										<?php if ( ! $proof['clean'] ) : ?>
											<br><?php echo esc_html( Proof::sentence( $proof ) ); ?>
										<?php endif; ?>
										<?php if ( '' !== Proof::allowed_sentence( $proof ) ) : ?>
											<br><span class="axle-muted"><?php echo esc_html( Proof::allowed_sentence( $proof ) ); ?></span>
										<?php endif; ?>
									<?php else : ?>
										<span class="axle-muted">-</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints a one-button form that runs a task.
	 *
	 * @param string $task   Task name.
	 * @param string $label  Button text.
	 * @param string $style  primary or secondary.
	 * @param array  $fields Extra hidden fields.
	 */
	private function render_button( string $task, string $label, string $style, array $fields = array() ): void {
		Forms::button( admin_url( 'admin-post.php' ), self::ACTION, $task, $label, $style, $fields );
	}

	/**
	 * Prints the result of the last action.
	 */
	private function render_notices(): void {
		$done = Request::key( 'axle_rom_done' );

		if ( 'unfrozen' === $done && $this->held ) {
			$this->render_carry_reminder();
		}
		
		$messages = array(
			'frozen'           => __( 'The site is frozen.', 'axle-read-only-mode' ),
			'scheduled'        => __( 'Freeze scheduled.', 'axle-read-only-mode' ),
			'unfrozen'         => __( 'The site is unfrozen.', 'axle-read-only-mode' ),
			'extended'         => __( 'Freeze extended.', 'axle-read-only-mode' ),
			'retested'         => __( 'Asked Axle Smoke Test for another run. The freeze ends when one passes.', 'axle-read-only-mode' ),
			'saved'            => __( 'Settings saved.', 'axle-read-only-mode' ),
			'added'            => __( 'Entry added to the allow-list.', 'axle-read-only-mode' ),
			'replayed'         => __( 'Held comments were posted. They follow your comment moderation settings.', 'axle-read-only-mode' ),
			'discarded'        => __( 'Held comments discarded.', 'axle-read-only-mode' ),
			'nothing_replayed' => __( 'Nothing was posted. The site may still be frozen, or the posts no longer take comments.', 'axle-read-only-mode' ),
			'carry_none'       => __( 'There is nothing new to download.', 'axle-read-only-mode' ),
			'carry_send_here'  => __( 'They will be sent from this site.', 'axle-read-only-mode' ),
		);

		$editing  = Request::int( 'axle_rom_editing' );
		$error    = Request::key( 'axle_rom_error' );
		$plan_say = PlansView::messages();

		$errors = array(
			'carry_busy'        => __( 'The held list was busy. Nothing changed. Try again.', 'axle-read-only-mode' ),
			'no_smoke_test'     => __( 'Axle Smoke Test is not active, so the freeze could not wait for it. Activate Smoke Test, or choose an end time.', 'axle-read-only-mode' ),
			'start_past'        => __( 'Nothing was frozen. Choose a start time in the future, or choose Now.', 'axle-read-only-mode' ),
			'already_frozen'    => __( 'Nothing changed: the site is already frozen. Add time or unfreeze it below.', 'axle-read-only-mode' ),
			'already_scheduled' => __( 'Nothing changed: a freeze is already scheduled. Cancel it below first to freeze now or at another time.', 'axle-read-only-mode' ),
		);
		if ( isset( $errors[ $error ] ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $errors[ $error ] ) );
		}
		if ( isset( $plan_say['error'][ $error ] ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $plan_say['error'][ $error ] ) );
		}
		if ( isset( $plan_say['done'][ $done ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $plan_say['done'][ $done ] ) );
			return;
		}

		if ( 'frozen' === $done && $editing ) {
			// The one-click freeze in the admin bar does not ask first, so it says afterwards who it interrupted, and how to take it back.
			printf( '<div class="notice notice-warning is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>', esc_html( $messages['frozen'] . ' ' . Checks::editing_sentence( $editing ) ), esc_url( self::action_url( 'unfreeze' ) ), esc_html__( 'Undo', 'axle-read-only-mode' ) );
		} elseif ( 'frozen' === $done ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>', esc_html( $messages['frozen'] ), esc_url( self::action_url( 'unfreeze' ) ), esc_html__( 'Undo', 'axle-read-only-mode' ) );
		} elseif ( 'carry_added' === $done ) {
			$this->render_added_notice();
		} elseif ( 'replayed_some' === $done ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: number of comments posted, 2: number still held. */
						__( '%1$d held comments were posted, %2$d are still held. Press Post them now again to post more.', 'axle-read-only-mode' ),
						Request::int( 'axle_rom_posted' ),
						Request::int( 'axle_rom_left' )
					)
				)
			);
		} elseif ( isset( $messages[ $done ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $messages[ $done ] ) );
		} elseif ( 'saved_with_errors' === $done ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'Settings saved, except the lines listed below.', 'axle-read-only-mode' ) );
		} elseif ( 'add_failed' === $done ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'That entry could not be added.', 'axle-read-only-mode' ) );
		}
	}

	/**
	 * After a freeze ends: what was taken to the new server stays here, the rest is sent from here.
	 */
	private function render_carry_reminder(): void {
		$all     = $this->held ? count( $this->held->all() ) : 0;
		$sending = $this->held ? count( $this->held->sendable() ) : 0;
		$carried = $all - $sending;
		if ( ! $all ) {
			return;
		}

		$words = array();
		if ( $carried ) {
			/* translators: %d: number of submissions. */
			$words[] = sprintf( _n( '%d held submission is in a file you downloaded and is not sent from this site. Add the file on the new site.', '%d held submissions are in a file you downloaded and are not sent from this site. Add the file on the new site.', $carried, 'axle-read-only-mode' ), $carried );
		}
		if ( $sending ) {
			/* translators: %d: number of submissions. */
			$words[] = sprintf( _n( '%d held submission will be sent from this site.', '%d held submissions will be sent from this site.', $sending, 'axle-read-only-mode' ), $sending );
		}

		printf( '<div class="notice notice-info is-dismissible"><p>%s</p></div>', esc_html( implode( ' ', $words ) ) );
	}

	/**
	 * What came of adding a file.
	 */
	private function render_added_notice(): void {
		$added = Request::int( 'axle_rom_added' );
		/* translators: %d: number of submissions. */
		$words = array( sprintf( _n( '%d submission added.', '%d submissions added.', $added, 'axle-read-only-mode' ), $added ) );
		if ( $added && $this->state->is_frozen() ) {
			$words[] = __( 'They are sent when the freeze ends.', 'axle-read-only-mode' );
		}
		if ( Request::int( 'axle_rom_posted' ) ) {
			/* translators: %d: number of submissions. */
			$words[] = sprintf( __( '%d sent now.', 'axle-read-only-mode' ), Request::int( 'axle_rom_posted' ) );
		}
		if ( Request::int( 'axle_rom_left' ) && ! $this->state->is_frozen() ) {
			/* translators: %d: number of submissions. */
			$words[] = sprintf( __( '%d still waiting.', 'axle-read-only-mode' ), Request::int( 'axle_rom_left' ) );
		}

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', $added ? 'success' : 'warning', esc_html( implode( ' ', $words ) ) );
	}

	/**
	 * Human length of a freeze.
	 *
	 * @param int $minutes Minutes, 0 for no end.
	 * @return string
	 */
	public static function duration_label( int $minutes ): string {
		if ( ! $minutes ) {
			return __( 'Until I unfreeze it', 'axle-read-only-mode' );
		}

		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		/* translators: %d: minutes. */
		$minutes_label = sprintf( _n( '%d minute', '%d minutes', $rest, 'axle-read-only-mode' ), $rest );

		if ( ! $hours ) {
			return $minutes_label;
		}

		/* translators: %d: hours. */
		$hours_label = sprintf( _n( '%d hour', '%d hours', $hours, 'axle-read-only-mode' ), $hours );

		/* translators: 1: hours, e.g. "1 hour", 2: minutes, e.g. "30 minutes". */
		return $rest ? sprintf( __( '%1$s %2$s', 'axle-read-only-mode' ), $hours_label, $minutes_label ) : $hours_label;
	}

	/**
	 * Handles the freeze form, buttons and admin bar links.
	 */
	public function handle_action(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to freeze this site.', 'axle-read-only-mode' ), 403 );
		}

		$task    = isset( $_REQUEST['task'] ) ? sanitize_key( wp_unslash( $_REQUEST['task'] ) ) : '';
		$minutes = isset( $_REQUEST['minutes'] ) ? absint( $_REQUEST['minutes'] ) : 0;
		$done    = '';
		$tab     = '';
		$error   = '';
		$editing = 0;
		$posted  = 0;
		$left    = 0;
		$added   = 0;

		switch ( $task ) {
			case 'carry_download':
				if ( $this->held ) {
					$file = ( new Carry( $this->held ) )->build( ! empty( $_POST['carry_all'] ) );
					if ( ! $file['ids'] ) {
						$done = 'carry_none';
					} elseif ( null === $this->held->mark_carried( $file['ids'] ) ) {
						$error = 'carry_busy';
					} else {
						CarryView::send( $file['json'], 'held-submissions' );
					}
				}
				break;

			case 'carry_send_here':
				if ( $this->held ) {
					$ids = array_map( 'strval', array_column( $this->held->all(), 'id' ) );
					if ( null === $this->held->mark_carried( $ids, false ) ) {
						$error = 'carry_busy';
					} else {
						$done = 'carry_send_here';
					}
				}
				break;

			case 'carry_add':
			case 'carry_unplaced':
				if ( $this->held ) {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A file's text, read by Carry::read(), which cleans every value.
					$text    = isset( $_POST['carry_file_text'] ) && is_string( $_POST['carry_file_text'] ) ? wp_unslash( $_POST['carry_file_text'] ) : '';
					$carry   = new Carry( $this->held );
					$entries = $carry->read( $text );
					if ( is_wp_error( $entries ) ) {
						wp_die( esc_html( $entries->get_error_message() ), '', array( 'back_link' => true ) );
					}

					$rows = $carry->plan( $entries, ! empty( $_POST['carry_old'] ) );
					if ( 'carry_unplaced' === $task ) {
						$raw      = (array) ( json_decode( $text, true, 8 )['entries'] ?? array() );
						$unplaced = array();
						foreach ( $rows as $index => $row ) {
							if ( 'cannot' === $row['status'] ) {
								$unplaced[] = $raw[ $index ];
							}
						}
						CarryView::send( Carry::encode( $unplaced ), 'held-submissions-not-placed' );
					}

					$added = $carry->add( $rows )['added'];
					$done  = 'carry_added';
					if ( $added && ! $this->state->is_frozen() ) {
						$result = self::replay_held_batches( $this->held );
						$posted = $result['posted'];
						$left   = $result['left'];
					}
				}
				break;

			case 'save_settings':
			case 'add_allow':
				$done = SettingsView::handle( $this->settings, self::ACTION );
				$tab  = 'settings';
				break;

			case 'plan_save':
			case 'plan_cancel':
				$tab = 'plans';
				if ( $this->planner ) {
					$result = PlansView::handle( $this->planner, $task, self::ACTION );
					$done   = $result['done'];
					$error  = $result['error'];
				}
				break;

			case 'replay_held':
				if ( $this->held && ! $this->state->is_frozen() ) {
					$result = self::replay_held_batches( $this->held );
					$done   = $result['posted'] ? ( $result['left'] ? 'replayed_some' : 'replayed' ) : 'nothing_replayed';
					$posted = $result['posted'];
					$left   = $result['left'];
				}
				break;

			case 'discard_held':
				if ( $this->held ) {
					$this->held->discard( isset( $_POST['held_id'] ) ? sanitize_key( wp_unslash( $_POST['held_id'] ) ) : '' );
					$done = 'discarded';
				}
				break;

			case 'dismiss_start':
				update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );
				$done = '';
				break;

			case 'unfreeze':
				$this->freezer->unfreeze( 'user' );
				$done = 'unfrozen';
				break;

			case 'green_retest':
				if ( $this->green && $this->green->request_run() ) {
					$done = 'retested';
				} else {
					$error = 'no_smoke_test';
				}
				break;

			case 'extend':
				$done = $this->freezer->extend( $minutes ? $minutes : Freezer::extend_steps()[0] ) ? 'extended' : '';
				break;

			case 'quick_freeze':
				// A link or form from before this freeze was set must not replace it.
				$error = $this->busy();
				if ( '' !== $error ) {
					break;
				}

				// One click, no question: counted before the freeze starts, and said in the notice after.
				$editing = count( $this->checks->editors( get_current_user_id() ) );
				$this->freezer->freeze( array( 'minutes' => $minutes ? $minutes : Freezer::default_duration() ) );
				$done = 'frozen';
				break;

			case 'freeze':
				$error = $this->busy();
				if ( '' !== $error ) {
					break;
				}

				$until_green = ! empty( $_POST['until_green'] );
				if ( $until_green && ! Green::available() ) {
					$error = 'no_smoke_test';
					break;
				}

				$start = 0;
				if ( isset( $_POST['when'] ) && 'later' === sanitize_key( wp_unslash( $_POST['when'] ) ) ) {
					$start = isset( $_POST['start'] ) ? self::parse_start( sanitize_text_field( wp_unslash( $_POST['start'] ) ) ) : 0;

					// "At" with no time, or a time that has passed, would freeze the site now. Plans refuse that too.
					if ( $start <= time() ) {
						$error = 'start_past';
						break;
					}
				}

				$this->freezer->freeze(
					array(
						'start'           => $start,
						'minutes'         => isset( $_POST['minutes'] ) ? absint( $_POST['minutes'] ) : Freezer::default_duration(),
						'reason'          => isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '',
						'visitor_message' => isset( $_POST['visitor_message'] ) ? sanitize_text_field( wp_unslash( $_POST['visitor_message'] ) ) : '',
						'visitors'        => ! empty( $_POST['visitors'] ),
						'cron'            => ! empty( $_POST['cron'] ),
						'exempt'          => ! empty( $_POST['exempt_me'] ) ? array( get_current_user_id() ) : array(),
						'area'            => isset( $_POST['freeze_scope'] ) ? sanitize_key( wp_unslash( $_POST['freeze_scope'] ) ) : Scopes::default_scope(),
						'until_green'     => $until_green,
					)
				);
				$done = $start > time() ? 'scheduled' : 'frozen';
				break;
		}

		$back = '' === $error ? self::back_to( $task ) : '';
		wp_safe_redirect(
			'' !== $back ? $back : add_query_arg(
				array_filter(
					array(
						'axle_rom_done'    => $done,
						'axle_rom_error'   => $error,
						'axle_rom_editing' => $editing,
						'axle_rom_posted'  => $posted,
						'axle_rom_left'    => $left,
						'axle_rom_added'   => $added,
					)
				),
				self::page_url( $tab )
			)
		);
		exit;
	}

	/**
	 * Posts held comments batch after batch until none are left or the time is up.
	 *
	 * @param Held $held The held comments.
	 * @return array{posted:int,left:int}
	 */
	public static function replay_held_batches( Held $held ): array {
		/**
		 * Filters how many seconds "Post them now" keeps posting batches before it stops and says how many are left.
		 *
		 * @param int $seconds Default 20. At least 1.
		 */
		$budget = max( 1, (int) apply_filters( 'axle_read_only_mode_replay_now_seconds', 20 ) );
		$end    = microtime( true ) + $budget;
		$posted = 0;
		$left   = 0;

		do {
			$result  = $held->replay();
			$posted += (int) $result['posted'];
			$left    = (int) $result['left'];
			$moved   = $result['posted'] || $result['dropped'];
		} while ( $left > 0 && $moved && microtime( true ) < $end );

		return array(
			'posted' => $posted,
			'left'   => $left,
		);
	}

	/**
	 * Why a new freeze cannot start from the screen or the admin bar: one is already running or scheduled.
	 *
	 * The form and the quick freeze only show when neither is, so this catches
	 * a page or a link from before. WP-CLI `on --replace` can still carry a
	 * running freeze on.
	 *
	 * @return string An error code, or an empty string when a freeze can start.
	 */
	private function busy(): string {
		if ( $this->state->is_running() ) {
			return 'already_frozen';
		}

		return $this->state->is_scheduled() ? 'already_scheduled' : '';
	}

	/**
	 * Where an admin bar link returns to: the page it was clicked on.
	 *
	 * "Unfreeze now" and "Add 30 minutes" in the admin bar keep you where you
	 * were working. The quick freeze comes to this screen, because its notice
	 * says who it interrupted and offers Undo. Buttons on this screen post, and
	 * links on it (Undo) come back to it, so both get their notice here.
	 *
	 * @param string $task The task that ran.
	 * @return string The address to return to, or an empty string for this screen.
	 */
	private static function back_to( string $task ): string {
		if ( 'GET' !== Blocker::method() || ! in_array( $task, array( 'unfreeze', 'extend' ), true ) ) {
			return '';
		}

		$referer = wp_get_referer();
		if ( ! $referer || false !== strpos( $referer, 'page=' . self::SLUG ) ) {
			return '';
		}

		return $referer;
	}
}
