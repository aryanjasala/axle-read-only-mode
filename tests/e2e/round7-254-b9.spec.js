const { test, expect, wp } = require( './utils' );

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_held' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

test.describe( 'A held comment keeps what was typed', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Typed as sent post', '--post_status=publish', '--comment_status=open', '--porcelain' ) );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
	} );

	test( 'a name with an ampersand is posted as typed', async ( { browser } ) => {
		wp( 'option', 'update', 'axle_read_only_mode_settings', JSON.stringify( { hold: true } ), '--format=json' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await visitor.request.post( '/wp-comments-post.php', { form: { comment: 'Ampersand check', comment_post_ID: String( postId ), author: 'Tom & Jerry', email: 'tj@example.com' } } );
		expect( JSON.parse( wp( 'axle-read-only-mode', 'held', 'list', '--format=json' ) )[ 0 ].author ).toBe( 'Tom & Jerry' );

		wp( 'axle-read-only-mode', 'off' );
		wp( 'axle-read-only-mode', 'held', 'replay' );
		expect( wp( 'comment', 'list', `--post_id=${ postId }`, '--field=comment_author' ) ).toMatch( /^Tom (&|&amp;) Jerry$/ );
		await visitor.close();
	} );
} );
