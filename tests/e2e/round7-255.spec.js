const { test, expect, wp } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_history', 'axle_read_only_mode_proof', 'axle_read_only_mode_proofs' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

const latest = () => JSON.parse( wp( 'axle-read-only-mode', 'proof', '--format=json' ) )[ 0 ];

test.describe( 'Freeze proof', () => {
	test.beforeEach( reset );
	test.afterAll( reset );

	test( 'a quiet freeze is proven clean and the screen says so', async ( { page } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		wp( 'axle-read-only-mode', 'off' );

		expect( latest().changed ).toBe( 'Nothing changed.' );

		await page.goto( PAGE );
		await expect( page.locator( '.axle-rom-history' ) ).toContainText( 'Nothing changed' );
	} );

	test( 'a post made during the freeze is listed', async ( { page } ) => {
		wp( 'axle-read-only-mode', 'on', '--minutes=30' );
		const id = wp( 'post', 'create', '--post_title=Made while frozen', '--post_status=publish', '--porcelain' );
		wp( 'axle-read-only-mode', 'off' );

		expect( latest().changed ).toContain( '1 new post or page' );

		await page.goto( PAGE );
		await expect( page.locator( '.axle-rom-history' ) ).toContainText( '1 new post or page' );
		wp( 'post', 'delete', id, '--force' );
	} );
} );
