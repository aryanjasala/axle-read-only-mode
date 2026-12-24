<?php
/**
 * Rejects REST API writes.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Guards;

use AryanX\Axle\ReadOnlyMode\Scopes;
use AryanX\Axle\ReadOnlyMode\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Answers 423 Locked to every REST request that changes data.
 */
final class RestGuard implements Service {

	/**
	 * REST routes that use POST without saving anything: block previews, and
	 * FacetWP's product and post filters, which post on every click.
	 */
	private const READ_ONLY_ROUTES = array( '/wp/v2/block-renderer/', '/facetwp/v1/refresh' );

	/**
	 * Stops requests.
	 *
	 * @var Blocker
	 */
	private Blocker $blocker;

	/**
	 * Whether the batch route is running the requests inside it.
	 *
	 * @var bool
	 */
	private bool $in_batch = false;

	/**
	 * Sets up the guard.
	 *
	 * @param Blocker $blocker Stops requests.
	 */
	public function __construct( Blocker $blocker ) {
		$this->blocker = $blocker;
	}

	/**
	 * Runs before any REST handler.
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'guard' ), 0, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after' ), 10, 3 );
	}

	/**
	 * Replaces write requests with an error.
	 *
	 * The batch route takes what this filter returns as a response, and stops
	 * with a fatal error on a WP_Error, so inside a batch the refusal is turned
	 * into the response a single request would get.
	 *
	 * @param mixed            $result  Response to use instead, or null.
	 * @param \WP_REST_Server  $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function guard( $result, $server, $request ) {
		$checked = $this->check( $result, $request );

		return $this->in_batch && is_wp_error( $checked ) ? rest_convert_error_to_response( $checked ) : $checked;
	}

	/**
	 * Notes the end of a batch.
	 *
	 * @param mixed            $response Response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function after( $response, $handler, $request ) {
		if ( $this->in_batch && self::is_batch( (string) $request->get_route() ) ) {
			$this->in_batch = false;
		}

		return $response;
	}

	/**
	 * Whether a route is the batch route, which core matches in any case.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	private static function is_batch( string $route ): bool {
		return 0 === strcasecmp( $route, '/batch/v1' );
	}

	/**
	 * Checks a request against the freeze.
	 *
	 * @param mixed            $result  Response to use instead, or null.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	private function check( $result, $request ) {
		$state = $this->blocker->state();

		if ( null !== $result || $state->can_bypass() || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $result;
		}

		if ( ! is_user_logged_in() && ! $state->get( 'visitors' ) ) {
			return $result;
		}

		/**
		 * Filters the REST routes that only read, even when called with POST.
		 *
		 * @param string[] $routes Route prefixes. Default /wp/v2/block-renderer/ and /facetwp/v1/refresh.
		 */
		foreach ( (array) apply_filters( 'axle_read_only_mode_read_only_routes', self::READ_ONLY_ROUTES ) as $route ) {
			if ( 0 === strpos( $request->get_route(), $route ) ) {
				return $result;
			}
		}

		if ( $this->only_saves_preferences( $request ) ) {
			return $result;
		}

		if ( $this->is_ability_route( $request->get_route() ) ) {
			return $result;
		}

		if ( self::is_batch( (string) $request->get_route() ) ) {
			// Code can let the batch route through any freeze, so this is noted for each of them.
			$this->in_batch = true;

			// In a freeze of one area, each request in the batch is checked for its own area instead.
			if ( ! $state->freezes( Scopes::CONTENT ) || ! $state->freezes( Scopes::CODE ) ) {
				return $result;
			}
		}

		// A freeze that does not cover this route's area leaves it alone, and does not log it.
		$area = Scopes::rest_area( $request->get_route(), $request->get_method() );
		if ( ! $state->freezes( $area ) ) {
			return $result;
		}

		if ( $this->blocker->let_payment_finish( 'REST ' . $request->get_method() . ' ' . $request->get_route(), 'rest', $area, $request ) ) {
			return $result;
		}

		$by_settings = $state->allow_list()->matches_route( $request->get_route() );

		/**
		 * Filters whether a REST request gets through a freeze anyway.
		 *
		 * Runs after the allow-list on the settings screen, so `$allow` is
		 * already true for a route that list lets through, and code can return
		 * false to stop it.
		 *
		 * @param bool             $allow   Whether to let the request through. Default: whether the allow-list lets it through.
		 * @param \WP_REST_Request $request The request.
		 */
		if ( apply_filters( 'axle_read_only_mode_allow_rest_request', $by_settings, $request ) ) {
			$this->blocker->record_allowed( 'REST ' . $request->get_method() . ' ' . $request->get_route(), 'rest', $by_settings ? 'settings' : 'code', $area );

			return $result;
		}

		$this->blocker->record( 'REST ' . $request->get_method() . ' ' . $request->get_route(), 'rest', $area );

		// A form entry is kept and sent when the freeze ends, so the visitor's form is told it went.
		$kept = $this->blocker->kept_rest_form( $request );
		if ( null !== $kept ) {
			return new \WP_REST_Response( $kept, 200 );
		}

		return new \WP_Error( 'axle_read_only_mode', is_user_logged_in() ? $state->message() : $state->visitor_message(), array( 'status' => 423 ) );
	}

	/**
	 * Whether a request runs abilities, which are checked one by one instead.
	 *
	 * On WordPress 7.1 and later every ability run gets through here, because
	 * Abilities refuses each one that writes, wherever it is called from. Older
	 * versions have no way to tell, so an ability run that is not a read stays
	 * blocked. Axle Read-Only Mode's own abilities only read, and reads are
	 * never blocked.
	 *
	 * @param string $route REST route.
	 * @return bool
	 */
	private function is_ability_route( string $route ): bool {
		if ( ! class_exists( 'WP_Filter_Sentinel' ) ) {
			return false;
		}

		/**
		 * Filters the REST routes that run abilities, which a freeze checks per ability.
		 *
		 * @param string[] $routes Route prefixes. Default the Abilities API and the MCP adapter.
		 */
		foreach ( (array) apply_filters( 'axle_read_only_mode_ability_routes', array( '/wp-abilities/v1/', '/mcp/' ) ) as $prefix ) {
			if ( 0 === strpos( $route, (string) $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the request only saves the user's editor preferences.
	 *
	 * The block editor stores its UI preferences (panels, welcome guide, view
	 * options) in the persisted_preferences user meta through /wp/v2/users/me.
	 * That is personal screen state, like closed meta boxes, so it is allowed.
	 * Any other field on that endpoint, such as the email or password, is not.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function only_saves_preferences( $request ): bool {
		if ( '/wp/v2/users/me' !== $request->get_route() ) {
			return false;
		}

		$params = $request->get_json_params();
		if ( ! $params ) {
			$params = $request->get_body_params();
		}

		return array( 'meta' ) === array_keys( $params )
			&& is_array( $params['meta'] )
			&& array( 'persisted_preferences' ) === array_keys( $params['meta'] );
	}
}
