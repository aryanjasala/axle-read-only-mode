<?php
/**
 * Tests for letting shoppers who are already paying finish when a freeze starts.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\AllowList;
use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Guards\Blocker;
use AryanX\Axle\ReadOnlyMode\Guards\RestGuard;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\PaymentGrace;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class PaymentGraceTest extends TestCase {

	/**
	 * Start of the freeze in the tests.
	 *
	 * @var int
	 */
	private int $start = 0;

	/**
	 * Orders the fake WooCommerce knows: ID => created, status, key, meta.
	 *
	 * @var array<int, array>
	 */
	private array $orders = array();

	protected function setUp(): void {
		parent::setUp();

		$this->start  = time() - 120;
		$this->orders = array(
			// Paying with a card when the freeze started.
			41 => array(
				'created' => $this->start - 90,
				'status'  => 'pending',
				'key'     => 'wc_order_Ab12Cd',
				'meta'    => array(
					'_stripe_intent_id' => 'pi_stripe41',
					'_intent_id'        => 'pi_wcpay41',
					'_ppcp_paypal_order_id' => '5O190127TN364715T',
				),
			),
			// Began after the freeze started: a new checkout.
			42 => array(
				'created' => $this->start + 30,
				'status'  => 'pending',
				'key'     => 'wc_order_New42',
				'meta'    => array(),
			),
			// Already paid.
			43 => array(
				'created' => $this->start - 600,
				'status'  => 'processing',
				'key'     => 'wc_order_Paid43',
				'meta'    => array(),
			),
		);

		$this->options[ State::OPTION ] = array(
			'active'   => true,
			'start'    => $this->start,
			'end'      => time() + 3600,
			'visitors' => true,
		);

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.test' );
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => $this->order( (int) $id ) );
		Functions\when( 'wc_get_order_id_by_order_key' )->alias(
			function ( $key ) {
				foreach ( $this->orders as $id => $order ) {
					if ( $order['key'] === $key ) {
						return $id;
					}
				}
				return 0;
			}
		);
		Functions\when( 'wc_get_orders' )->alias(
			function ( $args ) {
				$wanted = $args['meta_query'][0];
				foreach ( $this->orders as $id => $order ) {
					if ( ( $order['meta'][ $wanted['key'] ] ?? '' ) === $wanted['value'] && in_array( $order['status'], $args['status'], true ) ) {
						return array( $id );
					}
				}
				return array();
			}
		);
	}

	protected function tearDown(): void {
		$_GET     = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	/**
	 * A stand-in for WC_Order.
	 *
	 * @param int $id Order ID.
	 * @return object|false
	 */
	private function order( int $id ) {
		if ( ! isset( $this->orders[ $id ] ) ) {
			return false;
		}

		$data = $this->orders[ $id ];

		return new class( $id, $data ) {
			private int $id;
			private array $data;

			public function __construct( int $id, array $data ) {
				$this->id   = $id;
				$this->data = $data;
			}

			public function get_date_created() {
				return new \DateTimeImmutable( '@' . $this->data['created'] );
			}

			public function has_status( $statuses ) {
				return in_array( $this->data['status'], (array) $statuses, true );
			}

			public function get_meta( $key ) {
				return $this->data['meta'][ $key ] ?? '';
			}

			public function get_order_number() {
				return (string) $this->id;
			}

			public function get_edit_order_url() {
				return 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id;
			}

			public function get_status() {
				return $this->data['status'];
			}

			public function is_paid() {
				return in_array( $this->data['status'], array( 'processing', 'completed' ), true );
			}
		};
	}

	private function grace(): PaymentGrace {
		return new PaymentGrace( new State() );
	}

	/**
	 * A front-end POST to an address.
	 *
	 * @param string $uri   Path and query.
	 * @param array  $query Query arguments.
	 * @param array  $form  Posted fields.
	 */
	private function post( string $uri, array $query = array(), array $form = array() ): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = $uri;
		$_GET                      = $query;
		$_REQUEST                  = $query + $form;
	}

	private function rest( string $route, array $body ): \WP_REST_Request {
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_json_params' )->andReturn( $body );
		$request->shouldReceive( 'get_body_params' )->andReturn( array() );

		return $request;
	}

	public function test_the_window_is_ten_minutes_by_default_and_never_more_than_an_hour(): void {
		$this->assertSame( 10, PaymentGrace::minutes() );
		$this->assertSame( $this->start + 600, $this->grace()->until() );

		Filters\expectApplied( 'axle_read_only_mode_payment_grace_minutes' )->once()->andReturn( 500 );
		$this->assertSame( 60, PaymentGrace::minutes() );
	}

	public function test_the_return_from_the_payment_page_of_an_order_made_before_the_freeze_gets_through(): void {
		$this->post( '/checkout/order-received/41/?key=wc_order_Ab12Cd', array( 'key' => 'wc_order_Ab12Cd' ) );

		$this->assertSame( 41, $this->grace()->paying_order( 'front-end' ) );
	}

	public function test_a_provider_callback_with_the_order_key_gets_through(): void {
		$this->post( '/?wc-api=mollie_return&order_id=41&key=wc_order_Ab12Cd', array( 'wc-api' => 'mollie_return', 'key' => 'wc_order_Ab12Cd' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( 41, $this->grace()->paying_order( 'front-end' ) );
	}

	public function test_a_new_checkout_waits(): void {
		$this->post( '/checkout/order-pay/42/?pay_for_order=true&key=wc_order_New42', array( 'pay_for_order' => 'true', 'key' => 'wc_order_New42' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'Began after the freeze.' );

		$this->post( '/?wc-ajax=checkout', array( 'wc-ajax' => 'checkout' ), array( 'billing_email' => 'sam@example.test' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'No order yet.' );
	}

	public function test_a_paid_order_and_an_order_key_on_any_other_page_wait(): void {
		$this->post( '/checkout/order-received/43/?key=wc_order_Paid43', array( 'key' => 'wc_order_Paid43' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'Nothing left to pay.' );

		$this->post( '/wp-comments-post.php?key=wc_order_Ab12Cd', array( 'key' => 'wc_order_Ab12Cd' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'Only payment addresses count.' );
	}

	public function test_paypal_standard_names_its_order_and_key(): void {
		$this->post( '/?wc-api=WC_Gateway_Paypal', array( 'wc-api' => 'WC_Gateway_Paypal' ), array( 'custom' => '{"order_id":41,"order_key":"wc_order_Ab12Cd"}' ) );
		$this->assertSame( 41, $this->grace()->paying_order( 'front-end' ) );

		$this->post( '/?wc-api=WC_Gateway_Paypal', array( 'wc-api' => 'WC_Gateway_Paypal' ), array( 'custom' => '{"order_id":43,"order_key":"wc_order_Ab12Cd"}' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'The key must belong to the order it names.' );
	}

	public function test_woopayments_webhook_and_its_check_after_the_bank(): void {
		$event = array(
			'type' => 'payment_intent.succeeded',
			'data' => array(
				'object' => array(
					'id'     => 'pi_wcpay41',
					'object' => 'payment_intent',
				),
			),
		);
		$this->assertSame( 41, $this->grace()->paying_order( 'rest', $this->rest( '/wc/v3/payments/webhook', $event ) ) );

		$_REQUEST = array(
			'action'    => 'update_order_status',
			'order_id'  => '41',
			'intent_id' => 'pi_wcpay41',
		);
		$this->assertSame( 41, $this->grace()->paying_order( 'ajax' ) );

		$_REQUEST['intent_id'] = 'pi_someone_else';
		$this->assertSame( 0, $this->grace()->paying_order( 'ajax' ), 'The payment must be the one the order is waiting for.' );
	}

	public function test_paypal_payments_webhook_names_the_order_in_custom_id_and_the_paypal_order(): void {
		$event = array(
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource'   => array(
				'custom_id'          => '41',
				'supplementary_data' => array( 'related_ids' => array( 'order_id' => '5O190127TN364715T' ) ),
			),
		);
		$this->assertSame( 41, $this->grace()->paying_order( 'rest', $this->rest( '/paypal/v1/incoming', $event ) ) );

		$event = array(
			'resource' => array(
				'id'             => '5O190127TN364715T',
				'purchase_units' => array( array( 'custom_id' => 'pcp_customer_7' ), array( 'custom_id' => '41' ) ),
			),
		);
		$this->assertSame( 41, $this->grace()->paying_order( 'rest', $this->rest( '/paypal/v1/incoming', $event ) ) );
	}

	public function test_paypal_payments_webhook_with_only_a_custom_id_is_not_let_through(): void {
		$event = array( 'resource' => array( 'custom_id' => '41' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'rest', $this->rest( '/paypal/v1/incoming', $event ) ) );

		$event = array(
			'resource' => array(
				'custom_id' => '41',
				'id'        => 'someone-elses-order',
			),
		);
		$this->assertSame( 0, $this->grace()->paying_order( 'rest', $this->rest( '/paypal/v1/incoming', $event ) ) );
	}

	public function test_nothing_gets_through_after_the_window(): void {
		$this->options[ State::OPTION ]['start'] = time() - 11 * MINUTE_IN_SECONDS;
		$this->orders[41]['created']             = time() - 20 * MINUTE_IN_SECONDS;
		$this->post( '/checkout/order-received/41/?key=wc_order_Ab12Cd', array( 'key' => 'wc_order_Ab12Cd' ) );

		$this->assertFalse( $this->grace()->open() );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ) );
	}

	public function test_a_freeze_that_leaves_content_alone_has_no_window(): void {
		$this->options[ State::OPTION ]['area'] = 'code';

		$this->assertSame( 0, $this->grace()->until() );
	}

	public function test_code_can_name_the_order_for_another_provider_but_not_bend_the_rules(): void {
		$this->post( '/?my-gateway=callback' );
		Filters\expectApplied( 'axle_read_only_mode_paying_order' )->twice()->andReturn( 41, 42 );

		$this->assertSame( 41, $this->grace()->paying_order( 'front-end' ) );
		$this->assertSame( 0, $this->grace()->paying_order( 'front-end' ), 'An order made after the freeze still waits.' );
	}

	public function test_a_payment_let_through_is_logged_as_allowed_and_listed_once(): void {
		$this->post( '/checkout/order-received/41/?key=wc_order_Ab12Cd', array( 'key' => 'wc_order_Ab12Cd' ) );
		$state   = new State( null, null, new AllowList( new Settings() ) );
		$blocker = new Blocker( $state, new BlockedLog( new History() ), new PaymentGrace( $state ) );
		Actions\expectDone( 'axle_read_only_mode_payment_let_through' )->once()->with( 41, $this->start );

		$blocker->stop( 'POST /checkout/order-received/41/', 'front-end' );
		$blocker->stop( 'POST /checkout/order-received/41/', 'front-end' );

		$entry = $this->options[ BlockedLog::OPTION ][0];
		$this->assertTrue( $entry['allowed'] );
		$this->assertSame( 'payment', $entry['via'] );
		$this->assertSame( array( 41 ), array_keys( $this->grace()->orders() ) );
		$this->assertSame(
			array(
				array(
					'number' => '41',
					'url'    => 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=41',
					'paid'   => false,
					'status' => 'pending',
				),
			),
			$this->grace()->listed()
		);
	}

	public function test_a_webhook_through_rest_gets_through_the_rest_guard(): void {
		$state   = new State( null, null, new AllowList( new Settings() ) );
		$guard   = new RestGuard( new Blocker( $state, new BlockedLog( new History() ), new PaymentGrace( $state ) ) );
		$request = $this->rest(
			'/paypal/v1/incoming',
			array(
				'resource' => array(
					'custom_id' => '41',
					'id'        => '5O190127TN364715T',
				),
			)
		);

		$this->assertNull( $guard->guard( null, null, $request ) );
		$this->assertSame( 'payment', $this->options[ BlockedLog::OPTION ][0]['via'] );
	}

	public function test_the_front_end_guard_waits_for_woocommerce_to_read_orders_before_it_decides(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'did_action' )->justReturn( 0 );
		$GLOBALS['pagenow'] = 'index.php';
		$this->post( '/?wc-api=mollie_return&key=wc_order_Ab12Cd', array( 'wc-api' => 'mollie_return', 'key' => 'wc_order_Ab12Cd' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$state   = new State( null, null, new AllowList( new Settings() ) );
		$guard   = new \AryanX\Axle\ReadOnlyMode\Guards\FrontEndGuard( new Blocker( $state, new BlockedLog( new History() ), new PaymentGrace( $state ) ) );
		$decide  = null;
		Actions\expectAdded( 'woocommerce_after_register_post_type' )->once()->whenHappen(
			function ( $callback ) use ( &$decide ) {
				$decide = $callback;
			}
		);

		$guard->guard();
		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options, 'Nothing decided yet: WooCommerce cannot read orders this early.' );

		$decide();
		$this->assertSame( 'payment', $this->options[ BlockedLog::OPTION ][0]['via'] );
	}

	public function test_the_list_starts_again_with_each_freeze(): void {
		$this->options[ PaymentGrace::OPTION ] = array(
			'start'  => $this->start - DAY_IN_SECONDS,
			'orders' => array( 7 => time() - DAY_IN_SECONDS ),
		);

		$this->assertSame( array(), $this->grace()->orders() );
	}
}
