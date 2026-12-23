<?php
/**
 * Stops a request and records it.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Guards;

use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\PaymentGrace;
use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Scopes;
use AryanX\Axle\ReadOnlyMode\State;
use AryanX\Axle\ReadOnlyMode\Waiting;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by every guard: logs the attempt and ends the request with the
 * right message and status code.
 */
final class Blocker {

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
	 * Lets payments already under way finish.
	 *
	 * @var PaymentGrace|null
	 */
	private ?PaymentGrace $grace;

	/**
	 * Keeps comments sent during the freeze.
	 *
	 * @var Held|null
	 */
	private ?Held $held;

	/**
	 * Sets up the blocker.
	 *
	 * @param State             $state Saved freeze.
	 * @param BlockedLog        $log   Blocked attempts.
	 * @param PaymentGrace|null $grace Lets payments already under way finish.
	 * @param Held|null         $held  Keeps comments sent during the freeze.
	 */
	public function __construct( State $state, BlockedLog $log, ?PaymentGrace $grace = null, ?Held $held = null ) {
		$this->state = $state;
		$this->log   = $log;
		$this->grace = $grace;
		$this->held  = $held;
	}

	/**
	 * Whether a front-end request may be a payment that WooCommerce is not ready to look up yet.
	 *
	 * @return bool
	 */
	public function waits_for_woocommerce(): bool {
		return $this->grace && $this->grace->waits_for_woocommerce();
	}

	/**
	 * Lets a request through when it finishes paying for an order made before the freeze, during the grace window.
	 *
	 * @param string                $where   What would be blocked.
	 * @param string                $source  front-end, ajax or rest.
	 * @param string                $area    What the request would change.
	 * @param \WP_REST_Request|null $request The REST request.
	 * @return bool Whether it was let through.
	 */
	public function let_payment_finish( string $where, string $source, string $area, $request = null ): bool {
		if ( ! $this->grace ) {
			return false;
		}

		$order_id = $this->grace->paying_order( $source, $request );
		if ( ! $order_id ) {
			return false;
		}

		$this->grace->remember( $order_id );
		$this->record_allowed( $where, $source, 'payment', $area );

		return true;
	}

	/**
	 * Keeps the form entry a refused REST request carries, when forms are kept during a freeze.
	 *
	 * @param \WP_REST_Request $request The refused request.
	 * @return array|null What the form's own script is told, or null to refuse as usual.
	 */
	public function kept_rest_form( $request ): ?array {
		return $this->held ? $this->held->capture_rest( $request ) : null;
	}

	/**
	 * Saved freeze.
	 *
	 * @return State
	 */
	public function state(): State {
		return $this->state;
	}

	/**
	 * Records an attempt without stopping anything. For REST, which returns its own error.
	 *
	 * @param string $where  What was attempted.
	 * @param string $source admin, ajax, rest or front-end.
	 * @param string $area   What the request would have changed: content or code.
	 */
	public function record( string $where, string $source, string $area = Scopes::CONTENT ): void {
		/**
		 * Fires for every request a freeze blocks, including ones the log leaves out.
		 *
		 * For sending blocked attempts to an outside log or an alert channel.
		 *
		 * @param string $where   What was blocked, e.g. "REST POST /wp/v2/posts/12".
		 * @param string $source  admin, ajax, rest or front-end.
		 * @param int    $user_id User, or 0 for a visitor.
		 * @param string $area    What the request would have changed: content or code.
		 */
		do_action( 'axle_read_only_mode_blocked', $where, $source, get_current_user_id(), $area );

		$this->log->add( $where, $source, $this->state->log_since(), $area );
	}

	/**
	 * Records a request that was let through anyway, without stopping anything.
	 *
	 * @param string $where What was let through, e.g. "POST /?wc-api=wc_stripe".
	 * @param string $source admin, ajax, rest or front-end.
	 * @param string $via    settings (the allow-list), code (a filter) or payment (a payment already under way when the freeze started).
	 * @param string $area   What the request would have changed: content or code.
	 */
	public function record_allowed( string $where, string $source, string $via, string $area = Scopes::CONTENT ): void {
		/**
		 * Fires for every request the allow-list or a filter lets through a freeze.
		 *
		 * Fires for every one, including those the log leaves out once it has
		 * its few examples. For an outside log or a counter.
		 *
		 * @param string $where   What was let through, e.g. "POST /?wc-api=wc_stripe".
		 * @param string $source  admin, ajax, rest or front-end.
		 * @param int    $user_id User, or 0 for a visitor.
		 * @param string $via     settings (the allow-list) or code (a filter).
		 * @param string $area    What the request would have changed: content or code.
		 */
		do_action( 'axle_read_only_mode_allowed', $where, $source, get_current_user_id(), $via, $area );

		$this->log->add_allowed( $where, $source, $via, $this->state->log_since(), $area );
	}

	/**
	 * Records the attempt and ends the request.
	 *
	 * Visitors get the friendly visitor message and a 503 with Retry-After,
	 * which search engines treat as temporary. Logged-in users get the
	 * freeze message with 423 Locked.
	 *
	 * @param string $where  What was attempted.
	 * @param string $source admin, ajax, rest or front-end.
	 * @param string $area   What the request would have changed: content or code.
	 */
	public function stop( string $where, string $source, string $area = Scopes::CONTENT ): void {
		// A shopper or a payment provider finishing a payment that began before the freeze.
		if ( 'admin' !== $source && $this->let_payment_finish( $where, $source, $area ) ) {
			return;
		}

		// Admin-ajax actions have their own list, checked by AdminGuard before this runs.
		$by_settings = 'ajax' !== $source && $this->state->allow_list()->matches_uri( self::uri() );

		/**
		 * Filters whether a request gets through a freeze anyway.
		 *
		 * For callbacks that must not wait, such as single sign-on. Payment
		 * providers retry webhooks that get a 503, so those can usually wait.
		 * Runs after the allow-list on the settings screen, so `$allow` is
		 * already true for a request that list lets through, and code can
		 * return false to stop it.
		 *
		 * @param bool   $allow  Whether to let the request through. Default: whether the allow-list lets it through.
		 * @param string $where  What would be blocked, e.g. "POST /checkout/".
		 * @param string $source admin, ajax or front-end.
		 */
		if ( apply_filters( 'axle_read_only_mode_allow_request', $by_settings, $where, $source ) ) {
			$this->record_allowed( $where, $source, $by_settings ? 'settings' : 'code', $area );
			return;
		}

		$this->record( $where, $source, $area );

		$visitor   = ! is_user_logged_in();
		$remaining = $this->state->remaining();
		if ( $remaining && ! headers_sent() ) {
			header( 'Retry-After: ' . max( 60, $remaining ) );
		}

		// The classic WooCommerce checkout reads a JSON answer in its own shape. A bare 503 shows "Service Unavailable" instead of the message.
		$woo = self::woo_checkout_response( $this->state->visitor_message() );
		if ( null !== $woo ) {
			wp_send_json( $woo, 200 );
		}

		// A comment is kept and posted when the freeze ends, so the visitor is told it is saved, not refused.
		if ( $this->held && 'front-end' === $source && $this->held->capture( self::method(), self::uri() ) ) {
			wp_die(
				esc_html( $this->held->message() ),
				esc_html__( 'Comment saved', 'axle-read-only-mode' ),
				array(
					'response'  => 202,
					'back_link' => true,
				)
			);
		}

		$form_answer = $this->held && 'front-end' === $source ? $this->held->capture_post() : null;
		if ( null !== $form_answer ) {
			wp_die(
				esc_html( $form_answer ),
				esc_html__( 'Form saved', 'axle-read-only-mode' ),
				array(
					'response'  => 202,
					'back_link' => true,
				)
			);
		}

		$message = '<p>' . esc_html( $visitor ? $this->state->visitor_message() : $this->state->message() ) . '</p>';
		if ( ! $visitor && in_array( $source, array( 'admin', 'front-end' ), true ) && Waiting::offered( get_current_user_id() ) ) {
			// Someone who was refused can ask to hear when it is over.
			$message .= '<p><a href="' . esc_url( Waiting::url() ) . '">' . esc_html__( 'Email me when the freeze ends', 'axle-read-only-mode' ) . '</a></p>';
		}

		wp_die(
			wp_kses(
				$message,
				array(
					'p' => array(),
					'a' => array( 'href' => array() ),
				)
			),
			esc_html( $visitor ? __( 'Back soon', 'axle-read-only-mode' ) : __( 'Site frozen', 'axle-read-only-mode' ) ),
			array(
				'response'  => $visitor ? 503 : 423,
				'back_link' => true,
			)
		);
	}

	/**
	 * Whether this is the classic WooCommerce checkout posting through `?wc-ajax=checkout`.
	 *
	 * @return bool
	 */
	public static function is_woo_checkout_ajax(): bool {
		return 'POST' === self::method() && 'checkout' === Request::key( 'wc-ajax' );
	}

	/**
	 * What the classic WooCommerce checkout script expects when an order cannot be placed.
	 *
	 * Its script shows `messages` above the form when `result` is `failure`.
	 *
	 * @param string $message What to tell the shopper.
	 * @return array|null Null when the request is not that checkout.
	 */
	public static function woo_checkout_response( string $message ): ?array {
		if ( ! self::is_woo_checkout_ajax() ) {
			return null;
		}

		return array(
			'result'   => 'failure',
			'messages' => '<ul class="woocommerce-error" role="alert"><li>' . esc_html( $message ) . '</li></ul>',
			'refresh'  => false,
			'reload'   => false,
		);
	}

	/**
	 * Request method, upper case.
	 *
	 * @return string
	 */
	public static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Requested path and query, for the log.
	 *
	 * @return string
	 */
	public static function uri(): string {
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}
}
