const { test, expect, wp } = require( './utils' );

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_tally_since', 'axle_read_only_mode_tally_blocked', 'axle_read_only_mode_tally_allowed', 'axle_read_only_mode_history', 'axle_read_only_mode_settings' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

// Core list tables put their bulk nonce in the search and filter form, and send it with every search.
const expectListView = async ( page, url ) => {
	await expect( page ).toHaveURL( url );
	expect( page.url(), 'WordPress handled the search and dropped the nonce, so the freeze let it through.' ).not.toContain( '_wpnonce' );
	await expect( page.locator( '#the-list' ) ).toBeVisible();
};

test.describe( 'Lists during a freeze', () => {
	let postId;
	let mediaId;
	let fillerIds = [];

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Findable freeze post', '--post_status=publish', '--porcelain' ) );
		fillerIds = wp( 'post', 'generate', '--count=5', '--post_status=publish', '--post_title=Filler', '--format=ids' ).split( /\s+/ );
		mediaId = Number( wp( 'post', 'create', '--post_type=attachment', '--post_mime_type=image/png', '--post_status=inherit', '--post_title=Freeze photo', '--porcelain' ) );
		wp( 'user', 'meta', 'update', 'admin', 'wp_media_library_mode', 'list' );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), String( mediaId ), ...fillerIds, '--force' );
		for ( const key of [ 'wp_media_library_mode', 'edit_post_per_page' ] ) {
			try {
				wp( 'user', 'meta', 'delete', 'admin', key );
			} catch ( error ) {
				// Not set.
			}
		}
	} );

	test( 'searching, filtering and paging Posts, Media and Users works and is not logged; trashing stays refused', async ( { page } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30', '--reason=Moving servers' );

		// Posts: search, filter by category, then a smaller page size from Screen Options and page 2.
		await page.goto( '/wp-admin/edit.php' );
		await page.locator( '#post-search-input' ).fill( 'Findable' );
		await page.locator( '#search-submit' ).click();
		await expectListView( page, /[?&]s=Findable/ );
		await expect( page.locator( '#the-list' ) ).toContainText( 'Findable freeze post' );

		await page.goto( '/wp-admin/edit.php' );
		await page.locator( '#cat' ).selectOption( { label: 'Uncategorized' } );
		await page.locator( '#post-query-submit' ).click();
		await expectListView( page, /[?&]cat=1/ );

		await page.locator( '#show-settings-link' ).click();
		await page.locator( '#edit_post_per_page' ).fill( '5' );
		await page.locator( '#screen-options-apply' ).click();
		await expect( page.locator( '#the-list tr' ) ).toHaveCount( 5 );
		await page.locator( '#current-page-selector' ).fill( '2' );
		await page.locator( '#current-page-selector' ).press( 'Enter' );
		await expectListView( page, /[?&]paged=2/ );

		// Media, list view: filter by type.
		await page.goto( '/wp-admin/upload.php' );
		await page.locator( '#attachment-filter' ).selectOption( 'post_mime_type:image' );
		await page.locator( '#post-query-submit' ).click();
		await expectListView( page, /[?&]attachment-filter=post_mime_type(%3A|:)image/ );
		await expect( page.locator( '#the-list' ) ).toContainText( 'Freeze photo' );

		// Users: search, then filter by role.
		await page.goto( '/wp-admin/users.php' );
		await page.locator( '#user-search-input' ).fill( 'admin' );
		await page.locator( '#search-submit' ).click();
		await expectListView( page, /[?&]s=admin/ );
		await page.locator( '.subsubsub a', { hasText: 'Administrator' } ).click();
		await expectListView( page, /[?&]role=administrator/ );

		expect( wp( 'axle-read-only-mode', 'log', '--format=count' ), 'Nothing above is a blocked attempt.' ).toBe( '0' );

		// Trashing a post through its row link is still refused, and that is the one entry in the log.
		await page.goto( '/wp-admin/edit.php?s=Findable' );
		const trash = await page.locator( `#post-${ postId } a.submitdelete` ).getAttribute( 'href' );
		const refused = await page.goto( trash );
		expect( refused.status() ).toBe( 423 );
		await expect( page.locator( 'body' ) ).toContainText( 'This site is frozen for maintenance' );
		expect( wp( 'post', 'get', String( postId ), '--field=post_status' ) ).toBe( 'publish' );

		const log = JSON.parse( wp( 'axle-read-only-mode', 'log', '--format=json' ) );
		expect( log ).toHaveLength( 1 );
		expect( log[ 0 ] ).toMatchObject( { result: 'blocked', source: 'admin', where: 'GET /wp-admin/post.php' } );
	} );
} );
