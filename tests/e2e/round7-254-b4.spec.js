const { test, expect, wp } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-read-only-mode';
const USER = 'axle-rom-focus-editor';

const reset = () => {
	for ( const option of [ 'axle_read_only_mode_state', 'axle_read_only_mode_log', 'axle_read_only_mode_history', 'axle_read_only_mode_settings' ] ) {
		try {
			wp( 'option', 'delete', option );
		} catch ( error ) {
			// Not set.
		}
	}
};

test.describe( 'The freeze confirmation', () => {
	let postId;

	test.beforeAll( () => {
		postId = Number( wp( 'post', 'create', '--post_title=Focus test post', '--post_status=publish', '--porcelain' ) );
		const editorId = Number( wp( 'user', 'create', USER, `${ USER }@example.com`, '--role=editor', '--porcelain' ) );
		wp( 'post', 'meta', 'update', String( postId ), '_edit_lock', `${ Math.floor( Date.now() / 1000 ) - 20 }:${ editorId }` );
	} );

	test.beforeEach( reset );

	test.afterAll( () => {
		reset();
		wp( 'post', 'delete', String( postId ), '--force' );
		wp( 'user', 'delete', USER, '--yes' );
	} );

	test( 'puts focus on the safe button, so Enter does not freeze the site', async ( { page } ) => {
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'Freeze the site' } ).click();
		const confirm = page.locator( '#axle-rom-freeze-confirm' );
		await expect( confirm ).toBeVisible();
		await expect( confirm.getByRole( 'button', { name: 'Go back' } ) ).toBeFocused();

		await page.keyboard.press( 'Enter' );
		await expect( confirm ).toBeHidden();
		expect( wp( 'axle-read-only-mode', 'status' ) ).toBe( 'Not frozen.' );
	} );
} );
