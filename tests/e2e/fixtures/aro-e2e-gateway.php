<?php
/**
 * Plugin Name: Axle Read-Only Mode e2e payment provider
 * Description: Two stand-in payment callbacks for the grace window tests: one that comes back with the order key, and a Stripe-shaped webhook. Copied into mu-plugins by the payment grace spec.
 *
 * @package ReadOnlyMode
 */

// phpcs:ignoreFile

// The shopper comes back from the payment page with the order key, as most providers send them.
add_action(
	'woocommerce_api_aro_e2e_gateway',
	static function () {
		$order = wc_get_order( wc_get_order_id_by_order_key( sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) ) ) );
		if ( ! $order ) {
			wp_die( 'no order', '', array( 'response' => 404 ) );
		}
		$order->payment_complete( 'aro-e2e-' . $order->get_id() );
		echo 'paid';
		exit;
	}
);

// Stripe's webhook names the payment intent, which its plugin keeps on the order.
add_action(
	'woocommerce_api_wc_stripe',
	static function () {
		$event  = json_decode( (string) file_get_contents( 'php://input' ), true );
		$intent = $event['data']['object']['id'] ?? '';
		$ids    = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'meta_query' => array( array( 'key' => '_stripe_intent_id', 'value' => $intent ) ),
			)
		);
		if ( ! $ids ) {
			wp_die( 'no order', '', array( 'response' => 404 ) );
		}
		wc_get_order( $ids[0] )->payment_complete( $intent );
		echo 'paid';
		exit;
	}
);
