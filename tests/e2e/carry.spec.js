/**
 * Taking held submissions to another server: hold, download, start from an
 * empty list as the new server does, add the file, and add it again.
 */
const fs = require( 'fs' );
const { test, expect, wp, expectNoSeriousA11yViolations } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';
const OPTIONS = [ 'state', 'log', 'history', 'settings', 'held', 'held_imported' ];

const reset = () => {
	for ( const name of OPTIONS ) {
		try {
			wp( 'option', 'delete', `axle_read_only_mode_${ name }` );
		} catch ( error ) {
			// Not set.
		}
	}
};

const held = () => wp( 'axle-read-only-mode', 'held', 'list', '--format=count' );

test.describe( 'Held submissions taken to another server', () => {
	let postId;

	const comments = () => wp( 'comment', 'list', `--post_id=${ postId }`, '--status=all', '--field=comment_content' );

	const send = async ( browser, content ) => {
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const response = await visitor.request.post( '/wp-comments-post.php', { form: { comment: content, comment_post_ID: String( postId ), author: 'Sam', email: 'sam@example.com' } } );
		expect( response.status() ).toBe( 202 );
		await visitor.close();
	};

	const download = async ( page, name ) => {
		const [ file ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'button', { name } ).click() ] );

		return fs.readFileSync( await file.path(), 'utf8' );
	};

	const check = async ( page, text ) => {
		await page.goto( PAGE );
		await page.getByText( 'Add submissions from the old server' ).click();
		await page.getByLabel( 'File you downloaded from the old server' ).setInputFiles( { name: 'held.json', mimeType: 'application/json', buffer: Buffer.from( text ) } );
		await page.getByRole( 'button', { name: 'Check the file' } ).click();
	};

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Moving day', '--post_name=moving-day', '--post_status=publish', '--comment_status=open', '--post_content=Hello', '--porcelain' ) );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
	} );

	test( 'downloaded on the old server, previewed and added once on the new one', async ( { browser, page } ) => {
		wp( 'axle-read-only-mode', 'held', 'enable' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		await send( browser, 'Sent to the old server' );

		// The download works during the freeze, and the entry is marked.
		await page.goto( PAGE );
		const text = await download( page, 'Download for the new server' );
		expect( JSON.parse( text ).entries.map( ( entry ) => entry.content ) ).toEqual( [ 'Sent to the old server' ] );
		await send( browser, 'Sent after the download' );
		await page.goto( PAGE );
		await expect( page.locator( '.axle-rom-held' ) ).toContainText( '1 more since you downloaded.' );
		await expectNoSeriousA11yViolations( page, { include: [ '.axle-rom-held' ] } );
		const next = await download( page, 'Download the new ones' );
		expect( JSON.parse( next ).entries.map( ( entry ) => entry.content ) ).toEqual( [ 'Sent after the download' ] );

		// The old server's freeze ends and sends neither.
		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'held', 'replay' );
		expect( comments() ).toBe( '' );

		// The new server: the database was copied before either arrived, and it is still frozen.
		reset();
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		await check( page, text );
		await expect( page.locator( '.axle-rom-preview' ) ).toContainText( 'To add: 1. Already here: 0.' );
		await expect( page.locator( '.axle-rom-preview' ) ).toContainText( 'Sent to the old server' );
		expect( held() ).toBe( '0' );
		await expectNoSeriousA11yViolations( page, { include: [ '.axle-rom-preview' ] } );

		await page.getByRole( 'button', { name: 'Add 1 submission' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( '1 submission added. They are sent when the freeze ends.' );
		expect( held() ).toBe( '1' );

		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'held', 'replay' );
		expect( comments() ).toBe( 'Sent to the old server' );

		// The same file again adds nothing.
		await check( page, text );
		await expect( page.locator( '.axle-rom-preview' ) ).toContainText( 'To add: 0. Already here: 1.' );
		await expect( page.getByRole( 'button', { name: /^Add \d+ submission/ } ) ).toHaveCount( 0 );
		expect( held() ).toBe( '0' );
		expect( comments() ).toBe( 'Sent to the old server' );
	} );

	test( 'a changed file shows what it holds, and a damaged one is refused', async ( { browser, page } ) => {
		wp( 'axle-read-only-mode', 'held', 'enable' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		await send( browser, 'Original words' );
		await page.goto( PAGE );
		const file = JSON.parse( await download( page, 'Download for the new server' ) );
		reset();
		const before = comments();

		const [ entry ] = file.entries;
		const claim = { ...entry, id: '', time: entry.time + 1, user: 1, user_login: 'admin', unfiltered: true, content: 'Changed <script>window.aroRan = 1;</script><b>words</b>' };
		const lost = { ...entry, id: '', time: entry.time + 2, post_slug: 'not-here', content: 'No post for this' };
		await check( page, JSON.stringify( { ...file, entries: [ claim, lost ] } ) );

		const preview = page.locator( '.axle-rom-preview' );
		await expect( preview ).toContainText( 'To add: 1. Already here: 0. Cannot be placed: 1.' );
		await expect( preview ).toContainText( '<b>words</b>' );
		await expect( preview ).toContainText( 'Signed in as admin' );
		// The form carries the whole file in a hidden field, so only the list is checked.
		await expect( preview.locator( '.axle-rom-preview-list' ) ).not.toContainText( '<script>' );
		expect( await page.evaluate( () => window.aroRan ) ).toBeUndefined();

		const left = JSON.parse( await download( page, 'Download the ones that cannot be placed' ) );
		expect( left.entries.map( ( one ) => one.content ) ).toEqual( [ 'No post for this' ] );

		await check( page, JSON.stringify( { ...file, version: 2 } ) );
		await expect( page.locator( '.notice-error' ) ).toContainText( 'newer version of the plugin' );
		await check( page, 'O:8:"stdClass":0:{}' );
		await expect( page.locator( '.notice-error' ) ).toContainText( 'Nothing was added.' );
		expect( held() ).toBe( '0' );
		expect( comments() ).toBe( before );
	} );

	test( 'WP-CLI exports outside WordPress only, and imports once', async ( { browser } ) => {
		wp( 'axle-read-only-mode', 'held', 'enable' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		await send( browser, 'From the command line' );
		const file = `/tmp/aro-held-${ Date.now() }.json`;

		expect( () => wp( 'axle-read-only-mode', 'held', 'export', '/var/www/html/held.json' ) ).toThrow();
		expect( wp( 'axle-read-only-mode', 'held', 'export', file ) ).toContain( 'Exported 1.' );
		reset();

		expect( wp( 'axle-read-only-mode', 'held', 'import', file, '--dry-run' ) ).toContain( '1 would be added' );
		expect( held() ).toBe( '0' );
		expect( wp( 'axle-read-only-mode', 'held', 'import', file ) ).toContain( 'Added 1, sent 1 now.' );
		expect( wp( 'axle-read-only-mode', 'held', 'import', file ) ).toContain( 'Added 0' );
		expect( comments() ).toContain( 'From the command line' );
	} );
} );
