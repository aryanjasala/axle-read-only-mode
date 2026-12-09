const { test, expect, wp, wpEval, expectNoSeriousA11yViolations } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';
const FIXTURE = 'aro-e2e-gateway.php';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_tally_since', 'axle_read_only_mode_tally_blocked', 'axle_read_only_mode_tally_allowed', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_payment_grace' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

// An unpaid order, as a checkout leaves it while the shopper is on the payment page. `created` moves its creation time, in seconds from now.
const pendingOrder = ( meta = {}, created = 0 ) =>
	JSON.parse(
		wpEval( `
			$order = wc_create_order();
			$order->set_billing_email( 'sam@example.com' );
			$order->set_total( 25 );
			foreach ( json_decode( '${ JSON.stringify( meta ) }', true ) as $key => $value ) { $order->update_meta_data( $key, $value ); }
			$order->set_date_created( time() + ( ${ created } ) );
			$order->save();
			echo wp_json_encode( array( 'id' => $order->get_id(), 'key' => $order->get_order_key() ) );
		` )
	);

const status = ( id ) => wpEval( `echo wc_get_order( ${ id } )->get_status();` );
const paid = ( id ) => 'yes' === wpEval( `echo wc_get_order( ${ id } )->is_paid() ? 'yes' : 'no';` );

test.describe( 'Shoppers who are already paying can finish', () => {
	// WooCommerce needs a recent WordPress, so this runs on the latest leg, and locally.
	test.skip( !! process.env.WP_LEG && 'latest' !== process.env.WP_LEG, 'WooCommerce runs on the latest WordPress leg.' );

	test.beforeAll( () => {
		test.setTimeout( 240_000 );
		// With WooCommerce active, every WP-CLI command needs about 128 MB, the CLI image's whole limit.
		wp( 'config', 'set', 'WP_MEMORY_LIMIT', '256M' );
		try {
			wp( 'plugin', 'is-installed', 'woocommerce' );
		} catch ( error ) {
			wp( 'plugin', 'install', 'woocommerce' );
		}
		wp( 'plugin', 'activate', 'woocommerce' );
		// No setup wizard on the next admin screen.
		wp( 'transient', 'delete', '_wc_activation_redirect' );
		// Orders in WooCommerce's own tables (HPOS), as new stores have them. WP-CLI activation can leave the switch for later.
		try {
			wp( 'wc', 'hpos', 'enable' );
		} catch ( error ) {
			// Already on.
		}
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . '/axle-read-only-mode/tests/e2e/fixtures/${ FIXTURE }', WPMU_PLUGIN_DIR . '/${ FIXTURE }' );` );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/${ FIXTURE }' );` );
		wp( 'plugin', 'deactivate', 'woocommerce' );
		wp( 'config', 'delete', 'WP_MEMORY_LIMIT' );
	} );

	test( 'orders already in payment finish, new checkouts wait, and the status card lists them', async ( { browser, page } ) => {
		// New stores keep orders in their own tables (HPOS).
		expect( wpEval( "echo Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'posts';" ) ).toBe( 'hpos' );

		const onCard = pendingOrder( {}, -60 );
		const byWebhook = pendingOrder( { _stripe_intent_id: 'pi_e2e_grace' }, -60 );
		wp( 'axle-read-only-mode', 'on', '--minutes=30', '--reason=Moving servers' );
		const late = pendingOrder( {}, 5 );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shopper = visitor.request;

		// The shopper comes back from the bank's page.
		const back = await shopper.post( `/?wc-api=aro_e2e_gateway&key=${ onCard.key }` );
		expect( back.status() ).toBe( 200 );
		expect( await back.text() ).toBe( 'paid' );
		expect( paid( onCard.id ) ).toBe( true );

		// The provider's webhook for another order already in payment.
		const webhook = await shopper.post( '/?wc-api=wc_stripe', { data: { type: 'payment_intent.succeeded', data: { object: { id: 'pi_e2e_grace', object: 'payment_intent' } } } } );
		expect( webhook.status() ).toBe( 200 );
		expect( paid( byWebhook.id ) ).toBe( true );

		// An order that began after the freeze, and a new checkout, wait.
		expect( ( await shopper.post( `/?wc-api=aro_e2e_gateway&key=${ late.key }` ) ).status() ).toBe( 503 );
		expect( status( late.id ) ).toBe( 'pending' );
		expect( ( await ( await shopper.post( '/?wc-ajax=checkout', { form: { billing_email: 'new@example.com' } } ) ).json() ).result ).toBe( 'failure' );
		await visitor.close();

		await page.goto( PAGE );
		const card = page.locator( '.axle-rom-grace' );
		await expect( card ).toContainText( 'Orders already in payment when the freeze started can still finish. The window closes in' );
		await expect( card.locator( 'li' ) ).toHaveCount( 2 );
		await expect( card.locator( 'li' ).first() ).toContainText( `Order #${ onCard.id }` );
		await expect( card.locator( 'li' ).first() ).toContainText( 'Paid' );
		await expect( page.locator( '.axle-rom-blocked' ) ).toContainText( 'Allowed: already paying' );
		await expectNoSeriousA11yViolations( page, { name: 'Tools > Read-Only Mode, frozen while shoppers were paying', include: [ '.axle-rom-status' ] } );

		const log = JSON.parse( wp( 'axle-read-only-mode', 'log', '--format=json' ) );
		expect( log.filter( ( entry ) => 'allowed' === entry.result ) ).toHaveLength( 2 );
		expect( wp( 'axle-read-only-mode', 'status' ) ).toMatch( /Payments under way:\s+can finish until .*, 2 order\(s\) came through/ );
	} );

	test( 'after the grace window every payment waits for the end of the freeze', async ( { browser } ) => {
		const order = pendingOrder( {}, -20 * 60 );
		wp( 'axle-read-only-mode', 'on', '--minutes=60' );
		// Eleven minutes pass.
		wpEval( '$s = get_option( "axle_read_only_mode_state" ); $s["start"] = time() - 11 * MINUTE_IN_SECONDS; update_option( "axle_read_only_mode_state", $s );' );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		expect( ( await visitor.request.post( `/?wc-api=aro_e2e_gateway&key=${ order.key }` ) ).status() ).toBe( 503 );
		await visitor.close();
		expect( status( order.id ) ).toBe( 'pending' );
	} );
} );
