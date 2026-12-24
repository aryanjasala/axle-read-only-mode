<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

use AryanX\Axle\ReadOnlyMode\Admin\AdminBar;
use AryanX\Axle\ReadOnlyMode\Admin\FamilyLine;
use AryanX\Axle\ReadOnlyMode\Admin\NetworkPage;
use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;
use AryanX\Axle\ReadOnlyMode\Cli\Command;
use AryanX\Axle\ReadOnlyMode\Editor\EditorLock;
use AryanX\Axle\ReadOnlyMode\Guards\AdminGuard;
use AryanX\Axle\ReadOnlyMode\Guards\Blocker;
use AryanX\Axle\ReadOnlyMode\Guards\FrontEndGuard;
use AryanX\Axle\ReadOnlyMode\Guards\RestGuard;
use AryanX\Axle\ReadOnlyMode\Guards\SideEffects;
use AryanX\Axle\ReadOnlyMode\Health\SiteHealth;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 *
 * The screen, admin bar and editor script load everywhere. The guards only
 * load while the site is frozen.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Saved freeze.
	 *
	 * @var State
	 */
	private State $state;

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
	 * Starts, extends and ends freezes.
	 *
	 * @var Freezer
	 */
	private Freezer $freezer;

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
	 * This site's planned freezes.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Freeze until green: the link to Axle Smoke Test.
	 *
	 * @var Green
	 */
	private Green $green;

	/**
	 * Lets shoppers who are already paying finish when a freeze starts.
	 *
	 * @var PaymentGrace
	 */
	private PaymentGrace $grace;

	/**
	 * Comments kept during a freeze.
	 *
	 * @var Held
	 */
	private Held $held;

	/**
	 * People waiting to hear that a freeze ended.
	 *
	 * @var Waiting
	 */
	private Waiting $waiting;

	/**
	 * The network's freeze, history and log. Null on a single site.
	 *
	 * @var Network|null
	 */
	private ?Network $network;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->network  = is_multisite() ? new Network() : null;
		$this->settings = new Settings();
		$this->state    = new State( null, $this->network ? $this->network->state : null, new AllowList( $this->settings ) );
		$this->history  = new History();
		$this->log      = new BlockedLog( $this->history, $this->network ? $this->network->history : null );
		$this->freezer  = new Freezer( $this->state, $this->log, $this->history );
		$this->green    = new Green( $this->state, $this->freezer );
		$this->checks   = new Checks();
		$this->planner  = Planner::for_site( $this->freezer, $this->state );
		$this->grace    = new PaymentGrace( $this->state );
		$this->held     = new Held( $this->state, $this->settings );
		$this->waiting  = new Waiting( $this->state );
	}

	/**
	 * Comments kept during a freeze, for other plugins.
	 *
	 * @return Held
	 */
	public function held(): Held {
		return $this->held;
	}

	/**
	 * People who asked to hear when a freeze ends, for other plugins.
	 *
	 * @return Waiting
	 */
	public function waiting(): Waiting {
		return $this->waiting;
	}

	/**
	 * This site's planned freezes, for other plugins.
	 *
	 * @return Planner
	 */
	public function planner(): Planner {
		return $this->planner;
	}

	/**
	 * The "Before you freeze" checks, for other plugins.
	 *
	 * @return Checks
	 */
	public function checks(): Checks {
		return $this->checks;
	}

	/**
	 * Freeze controls, for other plugins and deploy tooling.
	 *
	 * @return Freezer
	 */
	public function freezer(): Freezer {
		return $this->freezer;
	}

	/**
	 * Saved freeze, for other plugins.
	 *
	 * @return State
	 */
	public function state(): State {
		return $this->state;
	}

	/**
	 * This site's settings, for other plugins.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Freeze until green, for other plugins.
	 *
	 * @return Green
	 */
	public function green(): Green {
		return $this->green;
	}

	/**
	 * The network's freeze controls, on a multisite network.
	 *
	 * @return Network|null
	 */
	public function network(): ?Network {
		return $this->network;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		// Listening comes first: expiring and starting a freeze fire the actions the emails hang on.
		$notifiers = array( new Notifier( $this->state, $this->settings, $this->history ) );
		if ( $this->network ) {
			$notifiers[] = new Notifier( $this->network->state, $this->network->settings, $this->network->history );
		}
		foreach ( $notifiers as $notifier ) {
			$notifier->register();
		}

		// Freeze until green listens too: a planned freeze asks for its smoke test when it starts.
		$this->green->register();

		// A plan starts on the first request after its time, with no help from WP-Cron.
		$this->freezer->expire_if_needed();
		$this->freezer->end_green_wait_if_needed();
		$this->planner->tick();
		$this->freezer->announce_scheduled_start();
		if ( $this->network ) {
			$this->network->freezer->expire_if_needed();
			$this->network->planner->tick();
			$this->network->freezer->announce_scheduled_start();
		}

		$heads_up = new HeadsUp(
			array_filter(
				array(
					array(
						'state'   => $this->state,
						'planner' => $this->planner,
					),
					$this->network ? array(
						'state'   => $this->network->state,
						'planner' => $this->network->planner,
					) : null,
				)
			)
		);

		$services = array(
			$this->log,
			$this->planner,
			$this->held,
			$this->waiting,
			new ToolsPage( $this->state, $this->freezer, $this->log, $this->history, $this->settings, $this->checks, $this->planner, $this->green, $this->grace, $this->held, $this->waiting ),
			new Integrations\ContactForm7( $this->held ),
			new Integrations\GravityForms( $this->held ),
			new Proof( $this->log ),
			new AdminBar( $this->state ),
			new EditorLock( $this->state, $heads_up ),
			$heads_up,
			new Abilities( $this->state, $this->log, $this->planner ),
			new SiteHealth( $this->state, $this->network, $this->settings, $this->planner ),
			new FamilyLine(),
		);

		if ( $this->network ) {
			$services[] = $this->network->planner;
			$services[] = new NetworkPage( $this->network );
		}

		if ( $this->state->is_frozen() ) {
			$blocker  = new Blocker( $this->state, $this->log, $this->grace, $this->held );
			$services = array_merge(
				$services,
				array(
					new AdminGuard( $blocker ),
					new RestGuard( $blocker ),
					new FrontEndGuard( $blocker ),
					new SideEffects( $this->state ),
				)
			);
		}

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-read-only-mode', new Command( $this->state, $this->freezer, $this->log, $this->network, $this->settings, new SiteHealth( $this->state, $this->network, $this->settings, $this->planner ), $this->checks, $this->planner, $this->green, $this->grace, $this->held, $this->waiting ) );
		}
	}
}
