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

test.describe( 'One address cannot fill the held list', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Per address post', '--post_status=publish', '--comment_status=open', '--porcelain' ) );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
	} );

	test( 'the twenty-first comment from one address gets the plain freeze message', async ( { browser } ) => {
		wp( 'option', 'update', 'axle_read_only_mode_settings', JSON.stringify( { hold: true } ), '--format=json' );
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		let last;
		for ( let i = 1; i <= 21; i++ ) {
			last = await visitor.request.post( '/wp-comments-post.php', { form: { comment: `Flood ${ i }`, comment_post_ID: String( postId ), author: 'Bot', email: 'bot@example.com' } } );
			if ( i < 21 ) {
				expect( last.status() ).toBe( 202 );
			}
		}
		expect( last.status() ).toBe( 503 );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '20' );
		await visitor.close();
	} );
} );
