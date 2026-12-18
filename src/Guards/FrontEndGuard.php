<?php
/**
 * Rejects front-end form posts.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Guards;

use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Scopes;
use AryanX\Axle\ReadOnlyMode\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Stops comments, checkouts, contact forms and every other front-end POST.
 *
 * Logins stay open so someone can sign in and unfreeze. REST requests are
 * left to RestGuard.
 */
final class FrontEndGuard implements Service {

	/**
	 * WooCommerce `?wc-ajax=` endpoints that are sent as POST but only read:
	 * the mini cart refreshing on every page, and a product variation's price
	 * and stock when a shopper picks a size or colour.
	 */
	public const READ_ONLY_WC_AJAX = array( 'get_refreshed_fragments', 'get_variation' );

	/**
	 * Stops requests.
	 *
	 * @var Blocker
	 */
	private Blocker $blocker;

	/**
	 * Sets up the guard.
	 *
	 * @param Blocker $blocker Stops requests.
	 */
	public function __construct( Blocker $blocker ) {
		$this->blocker = $blocker;
	}

	/**
	 * Runs as early as possible on front-end requests.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'guard' ), 0 );
	}

	/**
	 * Blocks the request if it posts something.
	 */
	public function guard(): void {
		$state = $this->blocker->state();

		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || $state->can_bypass() ) {
			return;
		}

		if ( 'POST' !== Blocker::method() || 'wp-login.php' === $GLOBALS['pagenow'] || $this->is_rest_request() ) {
			return;
		}

		// Read-only requests are not attempts to change anything, so they are not logged either.
		if ( self::reads_only() ) {
			return;
		}

		// Submissions from the front end are content. A settings and code freeze leaves them open.
		$area = Scopes::front_end_area( Blocker::uri() );
		if ( ! $state->freezes( $area ) ) {
			return;
		}

		if ( ! is_user_logged_in() && ! $state->get( 'visitors' ) ) {
			return;
		}

		$stop = function () use ( $area ): void {
			$this->blocker->stop( 'POST ' . Blocker::uri(), 'front-end', $area );
		};

		// A payment callback is decided once WooCommerce can read orders, later in init and before it answers the callback.
		if ( $this->blocker->waits_for_woocommerce() ) {
			add_action( 'woocommerce_after_register_post_type', $stop, 0 );
			return;
		}

		$stop();
	}

	/**
	 * Whether a front-end POST only reads, such as the WooCommerce mini cart refreshing.
	 *
	 * @return bool
	 */
	public static function reads_only(): bool {
		$endpoint = Request::key( 'wc-ajax' );

		/**
		 * Filters the WooCommerce `?wc-ajax=` endpoints that keep working during a freeze because they only read.
		 *
		 * They are sent as POST, so a freeze would refuse them and fill the
		 * blocked list with requests that changed nothing.
		 *
		 * @param string[] $endpoints Default get_refreshed_fragments (the mini cart) and get_variation (a variation's price and stock).
		 */
		$read_only = '' !== $endpoint && in_array( $endpoint, array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_read_only_wc_ajax', self::READ_ONLY_WC_AJAX ) ), true );

		/**
		 * Filters whether a front-end POST only reads, so a freeze lets it through without logging it.
		 *
		 * For a theme or plugin that sends POST to load something, such as a
		 * product filter or a live search that posts to the page itself.
		 *
		 * @param bool   $read_only Whether it only reads. Default: whether it is one of the read-only `?wc-ajax=` endpoints.
		 * @param string $uri       The requested path and query.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_read_only_request', $read_only, Blocker::uri() );
	}

	/**
	 * Whether the request targets the REST API, checked before WordPress parses it.
	 *
	 * @return bool
	 */
	private function is_rest_request(): bool {
		return Request::has( 'rest_route' ) || false !== strpos( Blocker::uri(), '/' . rest_get_url_prefix() . '/' );
	}
}
