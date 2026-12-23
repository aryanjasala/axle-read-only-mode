<?php
/**
 * Tests for the share of the held list one address may take.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class HeldPerAddressTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + 600,
		);
	}

	private function entry( int $n, string $ip, int $user = 0 ): array {
		return array(
			'type'    => 'comment',
			'post'    => 12,
			'content' => 'Comment ' . $n,
			'email'   => 'x@example.com',
			'ip'      => $ip,
			'user'    => $user,
		);
	}

	public function test_one_address_cannot_fill_the_list(): void {
		Filters\expectApplied( 'axle_read_only_mode_held_per_ip_limit' )->andReturn( 3 );
		$held = new Held( new State() );

		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( $held->hold( $this->entry( $i, '203.0.113.9' ) ) );
		}
		$this->assertFalse( $held->hold( $this->entry( 4, '203.0.113.9' ) ) );
		$this->assertTrue( $held->hold( $this->entry( 5, '203.0.113.10' ) ), 'Another address still has room.' );
		$this->assertSame( 4, $held->count() );
	}

	public function test_signed_in_people_and_entries_without_an_address_are_not_counted(): void {
		Filters\expectApplied( 'axle_read_only_mode_held_per_ip_limit' )->andReturn( 1 );
		$held = new Held( new State() );

		$this->assertTrue( $held->hold( $this->entry( 1, '203.0.113.9', 4 ) ) );
		$this->assertTrue( $held->hold( $this->entry( 2, '203.0.113.9', 4 ) ) );
		$this->assertTrue( $held->hold( $this->entry( 3, '' ) ) );
		$this->assertTrue( $held->hold( $this->entry( 4, '' ) ) );
		$this->assertSame( 4, $held->count() );
	}

	public function test_the_default_is_twenty(): void {
		$held = new Held( new State() );

		for ( $i = 1; $i <= 20; $i++ ) {
			$this->assertTrue( $held->hold( $this->entry( $i, '203.0.113.9' ) ) );
		}
		$this->assertFalse( $held->hold( $this->entry( 21, '203.0.113.9' ) ) );
	}
}
