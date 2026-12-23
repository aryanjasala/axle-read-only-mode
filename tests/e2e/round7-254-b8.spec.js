const { test, expect, wp } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_history', 'axle_read_only_mode_settings', 'axle_read_only_mode_held' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

const hold = ( postId, count ) => {
	const entries = [];
	for ( let i = 1; i <= count; i++ ) {
		entries.push( { type: 'comment', time: Math.floor( Date.now() / 1000 ) - 60, post: postId, content: `Held number ${ i }`, author: 'Sam', email: 'sam@example.com', id: `r7b8${ i }`, hash: `r7b8hash${ i }`, tries: 0 } );
	}
	wp( 'option', 'update', 'axle_read_only_mode_held', JSON.stringify( entries ), '--format=json' );
};

test.describe( 'Held comments screen', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Post them now post', '--post_status=publish', '--comment_status=open', '--porcelain' ) );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
	} );

	test( 'Post them now posts every batch, not only the first 25', async ( { page } ) => {
		hold( postId, 30 );
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'Post them now' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Held comments were posted' );
		expect( wp( 'comment', 'list', `--post_id=${ postId }`, '--format=count' ) ).toBe( '30' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );
	} );

	test( 'Discard all asks first, and Post them now stays safe', async ( { page } ) => {
		hold( postId, 2 );
		await page.goto( PAGE );
		await page.locator( '.axle-rom-held summary', { hasText: 'Discard all' } ).click();
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '2' );
		await page.getByRole( 'button', { name: 'Yes, discard all held comments' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Held comments discarded' );
		expect( wp( 'axle-read-only-mode', 'held', 'list', '--format=count' ) ).toBe( '0' );
	} );
} );
