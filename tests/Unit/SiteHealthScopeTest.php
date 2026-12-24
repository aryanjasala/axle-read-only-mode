<?php
/**
 * Tests for what Site Health says is frozen.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Health\SiteHealth;
use AryanX\Axle\ReadOnlyMode\Network;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Functions;

/**
 * Covers the frozen parts named for each scope.
 */
final class SiteHealthScopeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_date' )->justReturn( '6 Nov 2026 10:00' );
		Functions\when( 'human_time_diff' )->justReturn( '2 hours' );
		Functions\when( 'get_current_blog_id' )->justReturn( 2 );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'network_admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/network/' . $path );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'esc_url' )->returnArg();
		$this->options['date_format'] = 'j M Y';
		$this->options['time_format'] = 'H:i';
	}

	private function health( bool $network = false ): SiteHealth {
		$net = $network ? new Network() : null;

		return new SiteHealth( new State( null, $net ? $net->state : null ), $net, new Settings() );
	}

	/**
	 * Each scope and the sentence it gets.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function scopes(): array {
		return array(
			'all'     => array( 'all', 'Content, settings, plugins, themes and updates are frozen.' ),
			'content' => array( 'content', 'Content is frozen.' ),
			'code'    => array( 'code', 'Settings, plugins, themes and updates are frozen.' ),
		);
	}

	/**
	 * @dataProvider scopes
	 */
	public function test_the_description_names_what_the_scope_freezes( string $area, string $sentence ): void {
		foreach ( array( 3600, 0 ) as $length ) {
			$this->options[ State::OPTION ] = array(
				'active' => true,
				'area'   => $area,
				'start'  => time() - 600,
				'end'    => $length ? time() + $length : 0,
			);

			$this->assertStringContainsString( $sentence, $this->health()->evaluate()['description'] );
		}
	}
}
