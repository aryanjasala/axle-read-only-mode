// Regenerates .wordpress-org/screenshot-N.png (readme.txt "== Screenshots ==" and README.md).
// Run on demand: npm run screenshots
const { test, expect, wp, wpEval, openEditor, EDITOR_NOTICE } = require( './utils' );
const { prepareSite, shot } = require( './utils/media' );

test.describe.serial( 'Screenshots', () => {
	test.use( { viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 } );
	let postId;

	test.beforeAll( () => {
		prepareSite( 'Kitchen Notes' );
		postId = wp(
			'post',
			'create',
			'--post_title=Spring menu',
			'--post_status=publish',
			'--post_content=<!-- wp:paragraph --><p>Our spring menu starts on Monday, with three new dishes and a lemon tart.</p><!-- /wp:paragraph -->',
			'--porcelain'
		);
		// One finished freeze for the history table.
		wpEval( `AryanX\\Axle\\ReadOnlyMode\\Plugin::instance()->freezer()->freeze( array( 'start' => time() - 9000, 'minutes' => 45, 'reason' => 'PHP 8.3 upgrade' ) );` );
		wpEval( `AryanX\\Axle\\ReadOnlyMode\\Plugin::instance()->freezer()->expire_if_needed();` );
		wp( 'axle-read-only-mode', 'on', '--minutes=90', '--reason=Moving to the new server', '--visitor-message=We are moving to a new server and will be back within the hour. Please try again soon.' );
	} );

	test.afterAll( () => {
		wp( 'axle-read-only-mode', 'off' );
		for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_tally_since', 'axle_read_only_mode_tally_blocked', 'axle_read_only_mode_tally_allowed', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_plans' ] ) {
			wp( 'option', 'delete', option );
		}
		wp( 'post', 'delete', postId, '--force' );
	} );

	test( '1: the block editor during a freeze', async ( { page } ) => {
		await openEditor( page, postId );
		await expect( page.locator( EDITOR_NOTICE ).filter( { hasText: 'frozen for maintenance' } ) ).toBeVisible();
		await shot( page, 1 );
	} );

	test( '3: what visitors see when they send a form', async ( { browser } ) => {
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] }, viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 } );
		const page = await visitor.newPage();
		const response = await page.request.post( '/wp-comments-post.php', { form: { comment: 'Looks great!', comment_post_ID: postId, author: 'Sam', email: 'sam@example.com' } } );
		expect( response.status() ).toBe( 503 );
		await page.setContent( await response.text() );
		await shot( page, 3 );
		await visitor.close();
	} );

	test( '2: Tools > Read-Only Mode with the countdown and blocked attempts', async ( { page, rest } ) => {
		await rest( 'POST', `/wp/v2/posts/${ postId }`, { title: 'Spring menu (updated)' } );
		await page.goto( '/wp-admin/tools.php?page=axle-read-only-mode' );
		await expect( page.locator( '.axle-rom-blocked tbody tr' ).first() ).toBeVisible();
		await page.waitForTimeout( 1200 );
		await shot( page, 2 );
	} );

	test( '4: Tools > Read-Only Mode > Settings with the allow-list and the email choices', async ( { page } ) => {
		wp( 'axle-read-only-mode', 'allow', 'rest', '/wc/v3/webhooks' );
		wp( 'axle-read-only-mode', 'allow', 'rest', '/wp/v2/comments' );
		wp( 'axle-read-only-mode', 'allow', 'path', '?wc-api=' );
		wp( 'axle-read-only-mode', 'allow', 'path', '/checkout/order-pay' );
		wp( 'axle-read-only-mode', 'allow', 'ajax', 'subscribe_form' );
		wp( 'axle-read-only-mode', 'allow', 'user', 'admin' );
		wp( 'axle-read-only-mode', 'notify', '--enable', '--to=ops@example.com', '--events=started,ended,expired' );
		await page.goto( '/wp-admin/tools.php?page=axle-read-only-mode&tab=settings' );
		await expect( page.locator( '.axle-rom-matches' ).first() ).toBeVisible();
		await shot( page, 4, { fullPage: true } );
	} );

	test( '5: a freeze that ends when the smoke test passes', async ( { page } ) => {
		// Axle Smoke Test is a separate plugin. A stand-in listens to its hook so the option is on.
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . '/axle-read-only-mode/tests/e2e/fixtures/aro-e2e-smoketest.php', WPMU_PLUGIN_DIR . '/aro-e2e-smoketest.php' );` );
		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'on', '--until-green', '--reason=Release night' );
		await page.goto( '/wp-admin/tools.php?page=axle-read-only-mode' );
		await expect( page.locator( '.axle-rom-status.is-green-waiting' ) ).toBeVisible();
		await shot( page, 5 );
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/aro-e2e-smoketest.php' ); delete_option( 'aro_e2e_asks' );` );
	} );

	test( '6: Tools > Read-Only Mode > Planned, a weekly freeze with a heads-up', async ( { page } ) => {
		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'plan', `--start=${ wpEval( "echo wp_date( 'Y-m-d 02:00', time() + 2 * DAY_IN_SECONDS );" ) }`, '--minutes=45', '--scope=content', '--days=mon,thu', '--reason=Release night' );
		await page.goto( '/wp-admin/tools.php?page=axle-read-only-mode&tab=plans' );
		await expect( page.locator( '.axle-rom-plans tbody tr' ).first() ).toBeVisible();
		await shot( page, 6 );
	} );

	test( '7: the check before you freeze', async ( { page } ) => {
		await page.goto( '/wp-admin/tools.php?page=axle-read-only-mode' );
		await expect( page.locator( '.axle-rom-before .axle-rom-check' ).first() ).toBeVisible();
		await shot( page, 7, { fullPage: true } );
	} );
} );
