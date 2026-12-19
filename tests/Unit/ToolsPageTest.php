<?php
/**
 * Tests for what the Tools screen does with its form, buttons and admin bar links.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;
use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Checks;
use AryanX\Axle\ReadOnlyMode\Freezer;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ToolsPageTest extends TestCase {

	/**
	 * Where the last redirect went.
	 *
	 * @var string
	 */
	private string $redirect = '';

	/**
	 * The referring page the browser sent.
	 *
	 * @var string|false
	 */
	private $referer = false;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ) );
		Functions\when( 'wp_get_referer' )->alias( fn() => $this->referer );
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( $url ) {
				$this->redirect = $url;
				throw new \RuntimeException( 'redirected' );
			}
		);
		// No checks to run: the real ones need a database.
		Filters\expectApplied( 'axle_read_only_mode_checks' )->andReturn( array() );
		$_REQUEST = array();
		$_POST    = array();
	}

	protected function tearDown(): void {
		$_REQUEST = array();
		$_POST    = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	private function page(): ToolsPage {
		$history = new History();
		$log     = new BlockedLog( $history );
		$state   = new State();

		return new ToolsPage( $state, new Freezer( $state, $log, $history ), $log, $history, new Settings(), new Checks() );
	}

	/**
	 * Sends a request to the handler and returns where it went.
	 *
	 * @param string $method GET (a link) or POST (a form).
	 * @param array  $fields Fields of the request.
	 * @return string
	 */
	private function send( string $method, array $fields ): string {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_REQUEST                  = $fields;
		$_POST                     = 'POST' === $method ? $fields : array();

		try {
			$this->page()->handle_action();
		} catch ( \RuntimeException $e ) {
			return $this->redirect;
		}

		$this->fail( 'The handler must redirect.' );
	}

	public function test_at_with_no_time_freezes_nothing_and_says_why(): void {
		$url = $this->send(
			'POST',
			array(
				'task'    => 'freeze',
				'when'    => 'later',
				'start'   => '',
				'minutes' => '60',
			)
		);

		$this->assertArrayNotHasKey( State::OPTION, $this->options, 'The site is not frozen now.' );
		$this->assertStringContainsString( 'axle_rom_error=start_past', $url );
	}

	public function test_at_with_a_time_that_has_passed_freezes_nothing(): void {
		$url = $this->send(
			'POST',
			array(
				'task'    => 'freeze',
				'when'    => 'later',
				'start'   => gmdate( 'Y-m-d\TH:i', time() - HOUR_IN_SECONDS ),
				'minutes' => '30',
			)
		);

		$this->assertArrayNotHasKey( State::OPTION, $this->options );
		$this->assertStringContainsString( 'axle_rom_error=start_past', $url );
	}

	public function test_at_with_a_time_ahead_schedules_the_freeze(): void {
		$url = $this->send(
			'POST',
			array(
				'task'    => 'freeze',
				'when'    => 'later',
				'start'   => gmdate( 'Y-m-d\TH:i', time() + 2 * HOUR_IN_SECONDS ),
				'minutes' => '30',
			)
		);

		$this->assertTrue( ( new State() )->is_scheduled() );
		$this->assertStringContainsString( 'axle_rom_done=scheduled', $url );
	}

	public function test_a_quick_freeze_does_not_replace_a_scheduled_freeze(): void {
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() + HOUR_IN_SECONDS,
			'end'    => time() + 2 * HOUR_IN_SECONDS,
			'reason' => 'Night deploy',
		);

		$url = $this->send( 'GET', array( 'task' => 'quick_freeze' ) );

		$this->assertSame( 'Night deploy', $this->options[ State::OPTION ]['reason'] );
		$this->assertStringContainsString( 'axle_rom_error=already_scheduled', $url );
	}

	public function test_an_old_freeze_form_does_not_replace_a_running_freeze(): void {
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + HOUR_IN_SECONDS,
			'reason' => 'Migration',
		);

		$url = $this->send(
			'POST',
			array(
				'task'    => 'freeze',
				'when'    => 'now',
				'minutes' => '30',
			)
		);

		$this->assertSame( 'Migration', $this->options[ State::OPTION ]['reason'] );
		$this->assertStringContainsString( 'axle_rom_error=already_frozen', $url );
	}

	public function test_unfreeze_from_the_admin_bar_returns_to_the_page_it_was_clicked_on(): void {
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + HOUR_IN_SECONDS,
		);
		$this->referer                  = 'https://example.test/wp-admin/post.php?post=12&action=edit';

		$this->assertSame( $this->referer, $this->send( 'GET', array( 'task' => 'unfreeze' ) ) );
		$this->assertFalse( ( new State() )->is_frozen() );
	}

	public function test_undo_on_this_screen_comes_back_to_it_with_its_notice(): void {
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + HOUR_IN_SECONDS,
		);
		$this->referer                  = 'https://example.test/wp-admin/tools.php?page=axle-read-only-mode&axle_rom_done=frozen';

		$url = $this->send( 'GET', array( 'task' => 'unfreeze' ) );

		$this->assertStringContainsString( 'page=axle-read-only-mode', $url );
		$this->assertStringContainsString( 'axle_rom_done=unfrozen', $url );
	}

	public function test_the_quick_freeze_comes_to_this_screen_to_say_who_it_interrupted(): void {
		$this->referer = 'https://example.test/sample-page/';

		$url = $this->send( 'GET', array( 'task' => 'quick_freeze' ) );

		$this->assertStringContainsString( 'page=axle-read-only-mode', $url );
		$this->assertStringContainsString( 'axle_rom_done=frozen', $url );
	}
}
