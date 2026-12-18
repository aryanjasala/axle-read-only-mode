const { test, expect, wp, wpEval, logInAs, expectNoSeriousA11yViolations } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';
const SETTINGS = `${ PAGE }&tab=settings`;
const EDITOR = 'aro-held-editor';
const EDITOR_PASS = 'aro-held-pass';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_tally_since', 'axle_read_only_mode_tally_blocked', 'axle_read_only_mode_tally_allowed', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_held', 'axle_read_only_mode_waiting' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

test.describe( 'Comments held during a freeze, and people told when it ends', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Held comment post', '--post_status=publish', '--comment_status=open', '--post_content=Hello', '--porcelain' ) );
		try {
			wp( 'user', 'create', EDITOR, `${ EDITOR }@example.com`, '--role=editor', `--user_pass=${ EDITOR_PASS }` );
		} catch ( error ) {
			// Already there.
		}
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
		try {
			wp( 'user', 'delete', EDITOR, '--yes' );
		} catch ( error ) {
			// Already gone.
		}
	} );

	test( 'a visitor comment is refused until the setting is on, then kept and posted after the freeze', async ( { browser, page } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const form = { comment: 'Comment sent during the freeze', comment_post_ID: String( postId ), author: 'Sam', email: 'sam@example.com' };

		// Off by default: the comment is refused, as before.
		expect( ( await visitor.request.post( '/wp-comments-post.php', { form } ) ).status() ).toBe( 503 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );

		await page.goto( SETTINGS );
		await page.getByLabel( /Save comments from visitors/ ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );

		const saved = await visitor.request.post( '/wp-comments-post.php', { form } );
		expect( saved.status() ).toBe( 202 );
		expect( await saved.text() ).toContain( 'saved and will be posted' );
		// Sending it again keeps one.
		await visitor.request.post( '/wp-comments-post.php', { form } );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '1' );
		expect( wp( 'comment', 'list', `--post_id=${ postId }`, '--format=count' ) ).toBe( '0' );

		await page.goto( PAGE );
		await expect( page.locator( '.axle-rom-held h2' ) ).toHaveText( 'Comments held (1)' );
		await expect( page.locator( '.axle-rom-held' ) ).toContainText( 'Comment sent during the freeze' );
		await expectNoSeriousA11yViolations( page, { include: [ '.axle-rom-held' ] } );

		// While frozen, nothing is posted.
		expect( () => wp( 'axle-read-only-mode', 'held', 'replay' ) ).toThrow();

		wp( 'axle-read-only-mode', 'off' );
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'Post them now' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Held comments were posted' );
		expect( wp( 'comment', 'list', `--post_id=${ postId }`, '--field=comment_content' ) ).toContain( 'Comment sent during the freeze' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );
		await visitor.close();
	} );

	test( 'held comments can be discarded, and the eraser removes them by email', async ( { browser } ) => {
		wp( 'axle-read-only-mode', 'held', 'enable' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await visitor.request.post( '/wp-comments-post.php', { form: { comment: 'Erase me', comment_post_ID: String( postId ), author: 'Sam', email: 'erase-me@example.com' } } );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '1' );

		const erased = wpEval( 'echo wp_json_encode( AryanX\\Axle\\ReadOnlyMode\\Plugin::instance()->held()->erase( "erase-me@example.com" ) );' );
		expect( JSON.parse( erased ).items_removed ).toBe( true );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );

		await visitor.request.post( '/wp-comments-post.php', { form: { comment: 'Discard me', comment_post_ID: String( postId ), author: 'Sam', email: 'discard@example.com' } } );
		wp( 'axle-read-only-mode', 'held', 'discard' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );
		await visitor.close();
	} );

	test( 'a blocked editor asks to hear when the freeze ends, and the list empties at the end', async ( { browser } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30', '--reason=Database swap' );
		const { context, page } = await logInAs( browser, EDITOR, EDITOR_PASS );

		const refused = await page.request.post( '/wp-admin/post.php', { form: { action: 'editpost', post_ID: String( postId ), post_title: 'Nope' } } );
		expect( refused.status() ).toBe( 423 );
		const html = await refused.text();
		expect( html ).toContain( 'Email me when the freeze ends' );

		const href = html.match( /href="([^"]*axle_read_only_mode_wait[^"]*)"/ )[ 1 ].replace( /&(#0*38|amp);/g, '&' );
		const asked = await page.request.get( href );
		expect( asked.status() ).toBe( 200 );
		expect( await asked.text() ).toContain( 'We will email' );
		expect( wp( 'axle-read-only-mode', 'waiting' ) ).toContain( `${ EDITOR }@example.com` );

		// Without the nonce nothing is saved.
		const bare = await page.request.get( '/wp-admin/admin-post.php?action=axle_read_only_mode_wait' );
		expect( bare.status() ).toBeGreaterThanOrEqual( 400 );

		wp( 'axle-read-only-mode', 'off' );
		expect( wp( 'axle-read-only-mode', 'waiting' ) ).not.toContain( EDITOR );
		await context.close();
	} );
} );
