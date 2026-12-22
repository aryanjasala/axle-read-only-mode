<?php
/**
 * Lets shoppers who are already paying finish when a freeze starts.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * A freeze that starts while a customer is on the bank's 3-D Secure page, or
 * while the payment provider is about to call back, would leave that order at
 * Pending payment all night. For the first minutes of a freeze (10 by
 * default), a request that finishes paying for a WooCommerce order made
 * before the freeze gets through: the shopper coming back from the payment
 * page, and the provider's webhook. New checkouts still wait.
 *
 * A request is matched to its order by the order key in the address (order-pay,
 * order-received and most providers' return and callback addresses), or by one
 * adapter per provider whose webhook carries its own payment ID: Stripe,
 * WooPayments, PayPal Payments and PayPal Standard. Other providers can add
 * theirs with the `axle_read_only_mode_paying_order` filter. The provider's
 * own handler still checks the request: this only decides whether the freeze
 * stands in its way.
 *
 * Orders are found through the WooCommerce order API, so it works with the
 * order tables (HPOS) and with orders stored as posts.
 */
final class PaymentGrace {

	public const OPTION = 'axle_read_only_mode_payment_grace';

	/**
	 * Order statuses that are still waiting for the payment to finish.
	 */
	private const STATUSES = array( 'pending', 'failed', 'on-hold' );

	/**
	 * WooCommerce's options for the order-pay and order-received endpoints, with their defaults.
	 */
	private const ENDPOINTS = array(
		'woocommerce_checkout_pay_endpoint'            => 'order-pay',
		'woocommerce_checkout_order_received_endpoint' => 'order-received',
	);

	/**
	 * The freeze in force.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * Sets up the grace window.
	 *
	 * @param State $state The freeze in force on this site.
	 */
	public function __construct( State $state ) {
		$this->state = $state;
	}

	/**
	 * Minutes after a freeze starts during which payments already under way can finish.
	 *
	 * @return int 0 to 60.
	 */
	public static function minutes(): int {
		/**
		 * Filters how long, after a freeze starts, shoppers who were already paying can finish.
		 *
		 * A hard limit: after it, every payment callback waits for the end of the
		 * freeze, as before. Return 0 to turn the grace window off.
		 *
		 * @param int $minutes Default 10. Clamped to 0 to 60.
		 */
		return min( 60, max( 0, (int) apply_filters( 'axle_read_only_mode_payment_grace_minutes', 10 ) ) );
	}

	/**
	 * Order statuses that count as still paying.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		/**
		 * Filters the order statuses that count as a payment still under way.
		 *
		 * @param string[] $statuses Without the wc- prefix. Default pending, failed (the shopper can try again) and on-hold.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_paying_statuses', self::STATUSES ) ) );
	}

	/**
	 * Most orders listed on the status card per freeze.
	 *
	 * @return int
	 */
	public static function list_limit(): int {
		/**
		 * Filters how many orders that came through during the grace window are listed on the status card.
		 *
		 * @param int $limit Default 50.
		 */
		return max( 1, (int) apply_filters( 'axle_read_only_mode_payment_grace_listed', 50 ) );
	}

	/**
	 * Whether WooCommerce is there to have orders at all.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'wc_get_order' ) && self::minutes() > 0;
	}

	/**
	 * Start of the freeze in force, 0 when there is none the window can belong to.
	 *
	 * The AXLE_READ_ONLY_MODE constant has no start time, so it gets no window.
	 *
	 * @return int
	 */
	public function freeze_start(): int {
		if ( ! in_array( $this->state->source(), array( 'site', 'network' ), true ) ) {
			return 0;
		}

		return (int) $this->state->get( 'start' );
	}

	/**
	 * When the grace window of the freeze in force ends.
	 *
	 * @return int Unix time, 0 when there is no window: no WooCommerce, turned off, or a freeze that does not cover content.
	 */
	public function until(): int {
		$start = $this->freeze_start();
		if ( ! $start || ! self::available() || ! $this->state->freezes( Scopes::CONTENT ) ) {
			return 0;
		}

		return $start + self::minutes() * MINUTE_IN_SECONDS;
	}

	/**
	 * Whether payments already under way can still finish.
	 *
	 * @return bool
	 */
	public function open(): bool {
		return time() < $this->until();
	}

	/**
	 * Whether a front-end request may be a payment, so the freeze should wait for WooCommerce before it decides.
	 *
	 * The front-end guard runs at the very start of `init`, and WooCommerce can
	 * only read orders once it has registered its order types, a moment later.
	 * It answers payment callbacks after that (`?wc-api=` on `parse_request`,
	 * order-pay on `wp_loaded`), so waiting changes nothing else.
	 *
	 * @return bool
	 */
	public function waits_for_woocommerce(): bool {
		if ( did_action( 'woocommerce_after_register_post_type' ) || ! $this->open() ) {
			return false;
		}

		return '' !== Request::text( 'wc-api' ) || self::is_order_endpoint();
	}

	/**
	 * The order a request the freeze would refuse is paying for, when it may finish.
	 *
	 * @param string                $source  front-end or ajax, or rest with $request.
	 * @param \WP_REST_Request|null $request The REST request.
	 * @return int Order ID, or 0 when the request has to wait like any other.
	 */
	public function paying_order( string $source, $request = null ): int {
		if ( ! $this->open() ) {
			return 0;
		}

		$order_id = 'rest' === $source ? self::order_from_rest( $request ) : self::order_from_request( $source );

		/**
		 * Filters which WooCommerce order a request refused by a freeze is paying for.
		 *
		 * For a payment provider this plugin does not know. Return the order ID
		 * when the request finishes paying for it, or 0. The order must still be
		 * waiting for payment and be older than the freeze, and the grace window
		 * must still be open, whatever this returns.
		 *
		 * @param int                   $order_id The order found, 0 for none.
		 * @param string                $source   front-end, ajax or rest.
		 * @param \WP_REST_Request|null $request  The REST request, for rest.
		 */
		$order_id = (int) apply_filters( 'axle_read_only_mode_paying_order', $order_id, $source, $request );
		if ( $order_id <= 0 ) {
			return 0;
		}

		return $this->still_paying( $order_id ) ? $order_id : 0;
	}

	/**
	 * Whether an order was made before the freeze and is still waiting for its payment.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function still_paying( int $order_id ): bool {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_date_created' ) ) {
			return false;
		}

		// A checkout that began after the freeze started is a new checkout: it waits.
		$created = $order->get_date_created();
		if ( ! is_object( $created ) || $created->getTimestamp() > $this->freeze_start() ) {
			return false;
		}

		return (bool) $order->has_status( self::statuses() );
	}

	/**
	 * Keeps the order on the status card's list.
	 *
	 * @param int $order_id Order ID.
	 */
	public function remember( int $order_id ): void {
		$start = $this->freeze_start();
		$saved = $this->saved();
		if ( $saved['start'] !== $start ) {
			$saved = array(
				'start'  => $start,
				'orders' => array(),
			);
		}

		// One write per order, and a short list.
		if ( isset( $saved['orders'][ $order_id ] ) || count( $saved['orders'] ) >= self::list_limit() ) {
			return;
		}

		$saved['orders'][ $order_id ] = time();
		update_option( self::OPTION, $saved, false );

		/**
		 * Fires when a payment already under way gets through a freeze, the first time for each order.
		 *
		 * @param int $order_id The order.
		 * @param int $start    Start of the freeze.
		 */
		do_action( 'axle_read_only_mode_payment_let_through', $order_id, $start );
	}

	/**
	 * Orders whose payment came through during the grace window of the freeze in force.
	 *
	 * @return array<int, int> Order ID => when the first request for it came through.
	 */
	public function orders(): array {
		$saved = $this->saved();

		return $saved['start'] && $saved['start'] === $this->freeze_start() ? $saved['orders'] : array();
	}

	/**
	 * The orders on the status card, as they are now.
	 *
	 * @return array[] Each: number, url (to edit the order), paid (whether it is paid now) and status (its status label).
	 */
	public function listed(): array {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$listed = array();
		foreach ( array_keys( $this->orders() ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_number' ) ) {
				continue;
			}

			$status   = (string) $order->get_status();
			$listed[] = array(
				'number' => (string) $order->get_order_number(),
				'url'    => (string) $order->get_edit_order_url(),
				'paid'   => (bool) $order->is_paid(),
				'status' => function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $status ) : $status,
			);
		}

		return $listed;
	}

	/**
	 * The saved list.
	 *
	 * @return array{start: int, orders: array<int, int>}
	 */
	private function saved(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		return array(
			'start'  => (int) ( $saved['start'] ?? 0 ),
			'orders' => array_map( 'intval', is_array( $saved['orders'] ?? null ) ? $saved['orders'] : array() ),
		);
	}

	/**
	 * Finds the order a front-end or admin-ajax request is paying for.
	 *
	 * @param string $source front-end or ajax.
	 * @return int Order ID, 0 when none.
	 */
	private static function order_from_request( string $source ): int {
		if ( 'ajax' === $source ) {
			// WooPayments, after the bank's check: the order and the payment it must match.
			if ( 'update_order_status' !== Request::field_key( 'action' ) ) {
				return 0;
			}

			$order_id = absint( Request::field_text( 'order_id' ) );
			$intent   = Request::field_text( 'intent_id' );

			return $order_id && '' !== $intent && self::meta_matches( $order_id, '_intent_id', $intent ) ? $order_id : 0;
		}

		$api = strtolower( Request::text( 'wc-api' ) );

		// PayPal Standard's payment notification names its order in `custom`.
		if ( 'wc_gateway_paypal' === $api ) {
			$custom = json_decode( Request::field_text( 'custom' ), true );
			if ( is_array( $custom ) && ! empty( $custom['order_id'] ) && ! empty( $custom['order_key'] ) ) {
				return self::order_by_key( (string) $custom['order_key'], (int) $custom['order_id'] );
			}
		}

		// Stripe's webhook names the payment, which its plugin keeps on the order.
		if ( 'wc_stripe' === $api ) {
			$intent = self::intent_id( self::json_body() );

			return '' !== $intent ? self::order_by_meta( '_stripe_intent_id', $intent ) : 0;
		}

		if ( '' === $api && ! self::is_order_endpoint() ) {
			return 0;
		}

		// Order-pay, order-received, and most providers' return and callback addresses carry the order key.
		foreach ( array( 'key', 'order_key' ) as $field ) {
			$key = Request::field_text( $field );
			if ( '' !== $key ) {
				return self::order_by_key( $key );
			}
		}

		return 0;
	}

	/**
	 * Finds the order a REST request is paying for: a provider's webhook.
	 *
	 * @param \WP_REST_Request|null $request The request.
	 * @return int Order ID, 0 when none.
	 */
	private static function order_from_rest( $request ): int {
		if ( ! $request instanceof \WP_REST_Request ) {
			return 0;
		}

		$body = (array) $request->get_json_params();

		// WooPayments.
		if ( '/wc/v3/payments/webhook' === $request->get_route() ) {
			$intent = self::intent_id( $body );

			return '' !== $intent ? self::order_by_meta( '_intent_id', $intent ) : 0;
		}

		// PayPal Payments puts the order ID in custom_id, on the payment or on each purchase unit.
		// The ID alone is not proof: the body must also carry the PayPal order the shop saved on that order.
		if ( '/paypal/v1/incoming' === $request->get_route() ) {
			$resource = is_array( $body['resource'] ?? null ) ? $body['resource'] : array();
			$ids      = array( $resource['custom_id'] ?? '' );
			foreach ( (array) ( $resource['purchase_units'] ?? array() ) as $unit ) {
				$ids[] = is_array( $unit ) ? ( $unit['custom_id'] ?? '' ) : '';
			}
			$paypal = self::paypal_order_ids( $resource );
			foreach ( $ids as $id ) {
				if ( is_scalar( $id ) && ctype_digit( (string) $id ) ) {
					foreach ( $paypal as $paypal_id ) {
						if ( self::meta_matches( (int) $id, '_ppcp_paypal_order_id', $paypal_id ) ) {
							return (int) $id;
						}
					}
				}
			}
		}

		return 0;
	}

	/**
	 * The PayPal order IDs a webhook resource names: its own ID and the related order.
	 *
	 * @param array $payload The webhook's resource.
	 * @return string[]
	 */
	private static function paypal_order_ids( array $payload ): array {
		$related = $payload['supplementary_data']['related_ids']['order_id'] ?? '';
		$found   = array();
		foreach ( array( $payload['id'] ?? '', $related ) as $id ) {
			if ( is_string( $id ) && '' !== $id ) {
				$found[] = $id;
			}
		}

		return $found;
	}

	/**
	 * Whether the address is WooCommerce's order-pay or order-received page.
	 *
	 * @return bool
	 */
	private static function is_order_endpoint(): bool {
		if ( Request::has( 'pay_for_order' ) ) {
			return true;
		}

		$path = (string) wp_parse_url( Guards\Blocker::uri(), PHP_URL_PATH );
		foreach ( self::ENDPOINTS as $option => $default ) {
			$endpoint = (string) get_option( $option, $default );
			if ( '' !== $endpoint && ( Request::has( $endpoint ) || false !== strpos( $path, '/' . $endpoint . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The payment ID in a Stripe-shaped event: the payment intent, or a charge's intent.
	 *
	 * @param array $event Event body.
	 * @return string
	 */
	private static function intent_id( array $event ): string {
		$object = is_array( $event['data']['object'] ?? null ) ? $event['data']['object'] : array();
		$intent = 'payment_intent' === ( $object['object'] ?? '' ) ? ( $object['id'] ?? '' ) : ( $object['payment_intent'] ?? '' );

		return is_string( $intent ) && 0 === strpos( $intent, 'pi_' ) ? $intent : '';
	}

	/**
	 * The posted JSON body.
	 *
	 * @return array
	 */
	private static function json_body(): array {
		// phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile -- The request's own body, not a remote file.
		$body = json_decode( (string) file_get_contents( 'php://input' ), true );

		return is_array( $body ) ? $body : array();
	}

	/**
	 * An order by its key, optionally checked against the ID it claims.
	 *
	 * @param string $key      Order key.
	 * @param int    $expected Order ID the request names, 0 for any.
	 * @return int
	 */
	private static function order_by_key( string $key, int $expected = 0 ): int {
		if ( 0 !== strpos( $key, 'wc_order_' ) || ! function_exists( 'wc_get_order_id_by_order_key' ) ) {
			return 0;
		}

		$order_id = (int) wc_get_order_id_by_order_key( $key );

		return $order_id && ( ! $expected || $expected === $order_id ) ? $order_id : 0;
	}

	/**
	 * The newest order with a meta value, such as the provider's payment ID.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @return int
	 */
	private static function order_by_meta( string $key, string $value ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}

		$ids = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => self::statuses(),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One exact match on the provider's payment ID, only during the first minutes of a freeze and only for its callbacks.
				'meta_query' => array(
					array(
						'key'   => $key,
						'value' => $value,
					),
				),
			)
		);

		return is_array( $ids ) && $ids ? (int) reset( $ids ) : 0;
	}

	/**
	 * Whether an order's meta value is the one a request names.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $key      Meta key.
	 * @param string $value    Value the request gives.
	 * @return bool
	 */
	private static function meta_matches( int $order_id, string $key, string $value ): bool {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		$order = wc_get_order( $order_id );

		return is_object( $order ) && method_exists( $order, 'get_meta' ) && hash_equals( (string) $order->get_meta( $key, true ), $value );
	}
}
