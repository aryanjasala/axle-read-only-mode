<?php
/**
 * Tests for running held comments and waiting lists on every site after a network freeze.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\NetworkEnd;
use AryanX\Axle\ReadOnlyMode\State;
use AryanX\Axle\ReadOnlyMode\Waiting;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class NetworkEndTest extends TestCase {

	/**
	 * Events queued: hook and arguments.
	 *
	 * @var array[]
	 */
	private array $queued = array();

	/**
	 * Sites switched into, in order.
	 *
	 * @var int[]
	 */
	private array $visited = array();

	protected function setUp(): void {
		parent::setUp();

		$this->queued  = array();
		$this->visited = array();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $time, $hook, $args = array() ) {
				$this->queued[] = array( $hook, $args );
				return true;
			}
		);
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->visited[] = $id;
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		Functions\when( 'get_sites' )->alias(
			static function ( $args ) {
				return array_slice( array( 1, 2, 3 ), $args['offset'], $args['number'] );
			}
		);
	}

	public function test_the_end_of_a_network_freeze_queues_the_walk_once_for_held_and_waiting(): void {
		( new Held( new State() ) )->on_network_ended( array(), 'user' );
		( new Waiting( new State() ) )->on_network_ended( array(), 'user' );

		$this->assertSame(
			array(
				array( Held::SITES, array( 0 ) ),
				array( Waiting::SITES, array( 0 ) ),
			),
			$this->queued
		);
	}

	public function test_a_replaced_network_freeze_queues_nothing(): void {
		( new Held( new State() ) )->on_network_ended( array(), 'replaced' );

		$this->assertSame( array(), $this->queued );
	}

	public function test_every_site_in_the_batch_is_visited_and_the_next_batch_is_queued(): void {
		Filters\expectApplied( 'axle_read_only_mode_network_end_batch' )->andReturn( 2 );
		$calls = 0;

		NetworkEnd::walk(
			'hook',
			0,
			function () use ( &$calls ) {
				++$calls;
			}
		);

		$this->assertSame( array( 1, 2 ), $this->visited );
		$this->assertSame( 2, $calls );
		$this->assertSame( array( array( 'hook', array( 2 ) ) ), $this->queued );
	}

	public function test_the_last_batch_queues_nothing(): void {
		Filters\expectApplied( 'axle_read_only_mode_network_end_batch' )->andReturn( 2 );

		NetworkEnd::walk( 'hook', 2, static function () {} );

		$this->assertSame( array( 3 ), $this->visited );
		$this->assertSame( array(), $this->queued );
	}

	public function test_a_site_with_held_comments_schedules_its_own_replay(): void {
		$this->options[ State::OPTION ] = array( 'active' => false );
		$this->options[ Held::OPTION ]  = array(
			array(
				'id'   => 'a',
				'type' => 'comment',
				'time' => time(),
			),
		);

		( new Held( new State() ) )->run_sites( 0 );
		$this->assertSame( array( 1, 2, 3 ), $this->visited );
		$this->assertContains( array( Held::CRON, array() ), $this->queued );
	}
}
