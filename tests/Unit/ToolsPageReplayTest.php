<?php
/**
 * Tests for "Post them now": every held batch, not just the first.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;
use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ToolsPageReplayTest extends TestCase {

	/**
	 * Comments handed to wp_new_comment().
	 *
	 * @var int
	 */
	private int $posted = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->posted = 0;
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_date_from_gmt' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new \WP_Post( array( 'ID' => (int) $id, 'comment_status' => 'open' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		Functions\when( 'wp_new_comment' )->alias(
			function () {
				++$this->posted;
				return 99;
			}
		);

		$this->options[ State::OPTION ] = array( 'active' => false );
	}

	private function hold_many( int $count ): Held {
		$held = new Held( new State() );
		$all  = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$all[] = array(
				'type'    => 'comment',
				'time'    => time() - 60,
				'post'    => 12,
				'content' => 'Comment ' . $i,
				'author'  => 'Sam',
				'email'   => 'sam@example.com',
				'id'      => 'id' . $i,
				'hash'    => 'hash' . $i,
				'tries'   => 0,
			);
		}
		$this->options[ Held::OPTION ] = $all;

		return $held;
	}

	public function test_every_batch_is_posted_not_only_the_first(): void {
		$held = $this->hold_many( 60 );

		$result = ToolsPage::replay_held_batches( $held );

		$this->assertSame( 60, $result['posted'] );
		$this->assertSame( 0, $result['left'] );
		$this->assertSame( 60, $this->posted );
	}

	public function test_it_stops_at_the_time_budget_and_says_how_many_are_left(): void {
		$held = $this->hold_many( 60 );
		// A budget of one second cannot be met by a batch that never ends: a zero budget is raised to one, so force it with a batch of one and a sleeping poster.
		Filters\expectApplied( 'axle_read_only_mode_replay_batch' )->andReturn( 1 );
		Functions\when( 'wp_new_comment' )->alias(
			function () {
				++$this->posted;
				usleep( 400000 );
				return 99;
			}
		);

		$result = ToolsPage::replay_held_batches( $held );

		$this->assertGreaterThan( 0, $result['left'] );
		$this->assertSame( 60, $result['posted'] + $result['left'] );
	}
}
