<?php
/**
 * Tests for the freeze proof: what changed while the site was frozen.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\Proof;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ProofTest extends TestCase {

	/**
	 * The site as the fake reader sees it: area => max, count, added, changed.
	 *
	 * @var array
	 */
	private array $site = array();

	/**
	 * What the reader was asked: before (or null) and since.
	 *
	 * @var array[]
	 */
	private array $asked = array();

	protected function setUp(): void {
		parent::setUp();

		$this->site  = $this->quiet_site();
		$this->asked = array();

		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( '_n_noop' )->alias(
			static fn( $one, $many ) => array(
				0 => $one,
				1 => $many,
			)
		);
		Functions\when( 'translate_nooped_plural' )->alias( static fn( $noop, $number ) => 1 === $number ? $noop[0] : $noop[1] );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	private function quiet_site(): array {
		return array(
			'posts'    => array(
				'max'     => 100,
				'count'   => 90,
				'added'   => 0,
				'changed' => 0,
			),
			'comments' => array(
				'max'     => 40,
				'count'   => 40,
				'added'   => 0,
				'changed' => 0,
			),
			'users'    => array(
				'max'     => 7,
				'count'   => 7,
				'added'   => 0,
				'changed' => 0,
			),
		);
	}

	private function proof(): Proof {
		return new Proof(
			new BlockedLog( new History() ),
			function ( ?array $before, int $since ): array {
				$this->asked[] = array( $before, $since );
				return $this->site;
			}
		);
	}

	private function freeze( int $start ): array {
		return array(
			'start'    => $start,
			'announce' => false,
		);
	}

	public function test_a_quiet_freeze_is_proven_clean(): void {
		$start = time() - 600;
		$proof = $this->proof();

		$proof->on_started( $this->freeze( $start ) );
		Actions\expectDone( 'axle_read_only_mode_proof_ready' )->once();
		$proof->on_ended( $this->freeze( $start ) );

		$result = Proof::for_freeze( $start );
		$this->assertTrue( $result['clean'] );
		$this->assertSame( 'Nothing changed.', Proof::sentence( $result ) );
		$this->assertArrayNotHasKey( Proof::CURRENT, $this->options, 'The fingerprint is dropped once compared.' );
	}

	public function test_what_changed_is_counted_by_area(): void {
		$start = time() - 600;
		$proof = $this->proof();
		$proof->on_started( $this->freeze( $start ) );

		$this->site['posts']    = array(
			'max'     => 103,
			'count'   => 91,
			'added'   => 3,
			'changed' => 2,
		);
		$this->site['comments'] = array(
			'max'     => 41,
			'count'   => 41,
			'added'   => 1,
			'changed' => 0,
		);
		$this->site['users']['count'] = 6;
		$proof->on_ended( $this->freeze( $start ) );

		$result = Proof::for_freeze( $start );
		$this->assertFalse( $result['clean'] );
		$this->assertSame(
			array(
				'added'   => 3,
				'removed' => 2,
				'changed' => 2,
			),
			$result['changes']['posts']
		);
		$this->assertSame( 1, $result['changes']['comments']['added'] );
		$this->assertSame( 1, $result['changes']['users']['removed'] );
		$this->assertSame( '3 new posts and pages, 2 posts and pages deleted, 2 posts and pages edited, 1 new comment, 1 user deleted.', Proof::sentence( $result ) );
	}

	public function test_the_end_reads_against_the_start_and_the_start_reads_nothing_extra(): void {
		$start = time() - 600;
		$proof = $this->proof();

		$proof->on_started( $this->freeze( $start ) );
		$proof->on_ended( $this->freeze( $start ) );

		$this->assertNull( $this->asked[0][0] );
		$this->assertSame( 0, $this->asked[0][1] );
		$this->assertSame( 100, $this->asked[1][0]['posts']['max'] );
		$this->assertGreaterThan( 0, $this->asked[1][1] );
	}

	public function test_a_freeze_set_for_later_is_fingerprinted_when_it_begins(): void {
		$proof = $this->proof();

		$proof->on_started(
			array(
				'start'    => time() + 3600,
				'announce' => true,
			)
		);
		$this->assertArrayNotHasKey( Proof::CURRENT, $this->options );

		$proof->on_started(
			array(
				'start'    => time() - 5,
				'announce' => true,
			)
		);
		$this->assertArrayNotHasKey( Proof::CURRENT, $this->options, 'A planned freeze waits for its own start event.' );

		$proof->on_scheduled_started(
			array(
				'start'    => time() - 5,
				'announce' => true,
			)
		);
		$this->assertArrayHasKey( Proof::CURRENT, $this->options );
	}

	public function test_carrying_a_freeze_on_keeps_the_first_fingerprint(): void {
		$start = time() - 600;
		$proof = $this->proof();

		$proof->on_started( $this->freeze( $start ) );
		$this->site['posts']['max'] = 500;
		$proof->on_started( $this->freeze( $start ) );

		$this->assertSame( 100, $this->options[ Proof::CURRENT ]['before']['posts']['max'] );
	}

	public function test_an_ended_freeze_with_no_fingerprint_leaves_no_result(): void {
		$this->proof()->on_ended( $this->freeze( time() - 600 ) );

		$this->assertArrayNotHasKey( Proof::OPTION, $this->options );
	}

	public function test_the_filter_turns_it_off(): void {
		Filters\expectApplied( 'axle_read_only_mode_proof_enabled' )->once()->andReturn( false );

		$this->proof()->on_started( $this->freeze( time() - 600 ) );

		$this->assertArrayNotHasKey( Proof::CURRENT, $this->options );
	}

	public function test_it_says_what_let_changes_through(): void {
		$start = time() - 600;
		$this->options[ BlockedLog::OPTION ] = array(
			array(
				'time'    => $start + 10,
				'allowed' => true,
				'via'     => 'settings',
			),
			array(
				'time'    => $start + 20,
				'allowed' => true,
				'via'     => 'settings',
			),
			array(
				'time'    => $start + 30,
				'allowed' => true,
				'via'     => 'payment',
			),
			array( 'time' => $start + 40 ),
		);
		$proof = $this->proof();
		$proof->on_started( $this->freeze( $start ) );
		$this->site['posts']['added'] = 1;
		$this->site['posts']['count'] = 91;
		$proof->on_ended( $this->freeze( $start ) );

		$result = Proof::for_freeze( $start );
		$this->assertSame(
			array(
				'settings' => 2,
				'payment'  => 1,
			),
			$result['allowed']
		);
		$this->assertSame( 'Let through by: the allow-list (2), shoppers already paying (1).', Proof::allowed_sentence( $result ) );
	}

	public function test_a_change_with_nothing_let_through_says_it_came_around_the_freeze(): void {
		$start = time() - 600;
		$proof = $this->proof();
		$proof->on_started( $this->freeze( $start ) );
		$this->site['users']['added'] = 1;
		$this->site['users']['count'] = 8;
		$proof->on_ended( $this->freeze( $start ) );

		$this->assertStringContainsString( 'around it', Proof::allowed_sentence( Proof::for_freeze( $start ) ) );
	}

	public function test_only_the_last_results_are_kept(): void {
		Filters\expectApplied( 'axle_read_only_mode_proof_size' )->andReturn( 2 );
		$proof = $this->proof();

		$now = time();
		foreach ( array( 3000, 2000, 1000 ) as $ago ) {
			$proof->on_started( $this->freeze( $now - $ago ) );
			$proof->on_ended( $this->freeze( $now - $ago ) );
		}

		$this->assertCount( 2, Proof::all() );
		$this->assertNull( Proof::for_freeze( $now - 3000 ) );
	}
}
