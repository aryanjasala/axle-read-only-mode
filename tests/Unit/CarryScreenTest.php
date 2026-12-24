<?php
/**
 * Tests that the freeze lets the preview upload through, and nothing that imitates it.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;
use Brain\Monkey\Functions;

final class CarryScreenTest extends TestCase {

	/**
	 * Whether the current user may freeze.
	 *
	 * @var bool
	 */
	private bool $can = true;

	protected function setUp(): void {
		parent::setUp();

		$this->can = true;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET      = array( 'page' => ToolsPage::SLUG );
		$_POST     = array(
			'task'     => 'carry_preview',
			'_wpnonce' => 'good',
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'current_user_can' )->alias(
			function () {
				return $this->can;
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'good' === $nonce && ToolsPage::ACTION === $action ? 1 : false;
			}
		);
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	public function test_the_upload_with_our_nonce_from_someone_who_may_freeze(): void {
		$this->assertTrue( ToolsPage::is_carry_preview() );
	}

	public function test_anything_else_is_not_it(): void {
		$_POST['_wpnonce'] = 'bad';
		$this->assertFalse( ToolsPage::is_carry_preview() );

		$_POST['_wpnonce'] = 'good';
		$_POST['task']     = 'save';
		$this->assertFalse( ToolsPage::is_carry_preview() );

		$_POST['task'] = 'carry_preview';
		$_GET['page']  = 'another';
		$this->assertFalse( ToolsPage::is_carry_preview() );

		$_GET['page'] = ToolsPage::SLUG;
		$this->can    = false;
		$this->assertFalse( ToolsPage::is_carry_preview() );
	}
}
