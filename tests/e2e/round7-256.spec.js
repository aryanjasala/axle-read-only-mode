const { test, expect, wp, wpEval } = require( './utils' );

const FIXTURE = 'aro-e2e-cf7.php';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_held', 'aro_e2e_cf7_last' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

test.describe( 'Contact Form 7 entries kept during a freeze', () => {
	// Contact Form 7 needs a recent WordPress, so this runs on the latest leg, and locally.
	test.skip( !! process.env.WP_LEG && 'latest' !== process.env.WP_LEG, 'Contact Form 7 runs on the latest WordPress leg.' );

	let formId;

	test.beforeAll( () => {
		test.setTimeout( 240_000 );
		try {
			wp( 'plugin', 'is-installed', 'contact-form-7' );
		} catch ( error ) {
			wp( 'plugin', 'install', 'contact-form-7' );
		}
		wp( 'plugin', 'activate', 'contact-form-7' );
		formId = Number( wpEval( '$form = WPCF7_ContactForm::get_template(); $form->set_title( "Round 7" ); $form->save(); echo $form->id();' ) );
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . '/axle-read-only-mode/tests/e2e/fixtures/${ FIXTURE }', WPMU_PLUGIN_DIR . '/${ FIXTURE }' );` );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/${ FIXTURE }' ); wp_delete_post( ${ formId }, true );` );
		wp( 'plugin', 'deactivate', 'contact-form-7' );
	} );

	const send = ( visitor ) =>
		visitor.request.post( `/index.php?rest_route=${ encodeURIComponent( `/contact-form-7/v1/contact-forms/${ formId }/feedback` ) }`, {
			multipart: {
				_wpcf7: String( formId ),
				_wpcf7_unit_tag: `wpcf7-f${ formId }-p1-o1`,
				_wpcf7_container_post: '0',
				'your-name': 'Sam',
				'your-email': 'sam@example.com',
				'your-subject': 'Hello',
				'your-message': 'Sent during the freeze',
			},
		} );

	test( 'refused as before until the setting is on, then kept and sent after the freeze', async ( { browser } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );

		expect( ( await send( visitor ) ).status() ).toBe( 423 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );

		wp( 'axle-read-only-mode', 'held', 'enable-forms' );
		const kept = await send( visitor );
		expect( kept.status() ).toBe( 200 );
		const body = await kept.json();
		expect( body.status ).toBe( 'mail_sent' );
		expect( body.message ).toContain( 'saved' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '1' );
		expect( wpEval( 'echo get_option( "aro_e2e_cf7_last" ) ? "sent" : "waiting";' ) ).toBe( 'waiting' );

		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'held', 'replay' );
		expect( wpEval( 'echo wp_json_encode( get_option( "aro_e2e_cf7_last" ) );' ) ).toContain( 'Sent during the freeze' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );
		await visitor.close();
	} );
} );
