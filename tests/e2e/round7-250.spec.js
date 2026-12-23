const { test, expect, wp } = require( './utils' );

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_settings', 'axle_read_only_mode_held' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

test.describe( 'Held comments pass the checks a live comment does', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Held checks post', '--post_status=publish', '--comment_status=open', '--post_content=Hello', '--porcelain' ) );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'option', 'update', 'comment_registration', '0' );
		wp( 'post', 'delete', String( postId ), '--force' );
	} );

	test( 'a guest is not kept when the site asks people to sign in, and a reply to nothing is not kept', async ( { browser } ) => {
		wp( 'axle-read-only-mode', 'held', 'enable' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const form = { comment: 'Sent during the freeze', comment_post_ID: String( postId ), author: 'Sam', email: 'sam@example.com' };

		expect( ( await visitor.request.post( '/wp-comments-post.php', { form: { ...form, comment_parent: '999999' } } ) ).status() ).toBe( 503 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );

		wp( 'option', 'update', 'comment_registration', '1' );
		expect( ( await visitor.request.post( '/wp-comments-post.php', { form } ) ).status() ).toBe( 503 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );

		wp( 'option', 'update', 'comment_registration', '0' );
		expect( ( await visitor.request.post( '/wp-comments-post.php', { form } ) ).status() ).toBe( 202 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '1' );
		await visitor.close();
	} );
} );
