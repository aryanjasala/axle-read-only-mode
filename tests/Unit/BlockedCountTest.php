<?php
/**
 * Tests for what the blocked list counts, and for read-only requests that never reach it.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\AllowList;
use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Freezer;
use AryanX\Axle\ReadOnlyMode\Guards\AdminGuard;
use AryanX\Axle\ReadOnlyMode\Guards\Blocker;
use AryanX\Axle\ReadOnlyMode\Guards\FrontEndGuard;
use AryanX\Axle\ReadOnlyMode\Guards\RestGuard;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use AryanX\Axle\ReadOnlyMode\Tally;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class BlockedCountTest extends TestCase {

	/**
	 * What the object cache holds, for the tests that pretend there is a persistent one.
	 *
	 * @var array<string, mixed>
	 */
	private $cache = array();

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'wp_date' )->justReturn( '14:30' );
		$this->options['time_format'] = 'H:i';
		$GLOBALS['pagenow'] = 'index.php';
		$this->options[ State::OPTION ] = array(
			'active'   => true,
			'start'    => time() - 60,
			'end'      => time() + 3600,
			'visitors' => true,
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET['wc-ajax'], $_REQUEST['action'] );
		parent::tearDown();
	}

	private function log(): BlockedLog {
		return new BlockedLog( new History() );
	}

	private function blocker(): Blocker {
		return new Blocker( new State( null, null, new AllowList( new Settings() ) ), $this->log() );
	}

	/**
	 * Makes wp_die stop the request the way it does in WordPress.
	 */
	private function die_stops(): void {
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'stopped' );
			}
		);
		Functions\when( 'esc_html' )->returnArg();
	}

	/**
	 * Pretends a persistent object cache, kept in $this->cache.
	 */
	private function object_cache(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add_global_groups' )->justReturn( null );
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group ) => $this->cache[ $group . ':' . $key ] ?? false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group ) {
				$this->cache[ $group . ':' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value, $group ) {
				if ( array_key_exists( $group . ':' . $key, $this->cache ) ) {
					return false;
				}
				$this->cache[ $group . ':' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_incr' )->alias(
			function ( $key, $by, $group ) {
				$this->cache[ $group . ':' . $key ] = (int) ( $this->cache[ $group . ':' . $key ] ?? 0 ) + $by;
				return $this->cache[ $group . ':' . $key ];
			}
		);
		Functions\when( 'wp_cache_decr' )->alias(
			function ( $key, $by, $group ) {
				$this->cache[ $group . ':' . $key ] = (int) ( $this->cache[ $group . ':' . $key ] ?? 0 ) - $by;
				return $this->cache[ $group . ':' . $key ];
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group ) {
				unset( $this->cache[ $group . ':' . $key ] );
				return true;
			}
		);
	}

	public function test_attempts_blocked_counts_every_attempt_not_the_rows_the_log_keeps(): void {
		$log = $this->log();

		// A store frozen for an hour refuses 300 checkouts.
		for ( $i = 0; $i < 300; $i++ ) {
			$log->add( 'POST /checkout/', 'front-end' );
		}

		$this->assertCount( 10, $this->options[ BlockedLog::OPTION ], 'The log still keeps only the first few visitors.' );
		$this->assertSame( 300, $log->count() );
	}

	public function test_the_history_row_of_a_freeze_has_the_real_count(): void {
		$history = new History();
		$log     = new BlockedLog( $history );
		for ( $i = 0; $i < 120; $i++ ) {
			$log->add( 'POST /wp-comments-post.php', 'front-end' );
		}

		( new Freezer( new State(), $log, $history ) )->unfreeze( 'user' );

		$this->assertSame( 120, $this->options[ History::OPTION ][0]['blocked'] );
	}

	public function test_a_new_freeze_starts_its_count_at_zero(): void {
		$log = $this->log();
		$log->add( 'POST /checkout/', 'front-end' );
		$log->add_allowed( 'POST /?wc-api=x', 'front-end', 'settings' );

		$log->clear();

		$this->assertSame( 0, $log->count() );
		$this->assertSame( 0, $log->count_allowed() );
		$this->assertArrayNotHasKey( Tally::BLOCKED, $this->options );
	}

	public function test_a_log_written_before_counts_existed_still_counts_its_rows(): void {
		$this->options[ BlockedLog::OPTION ] = array(
			array(
				'time'   => time(),
				'where'  => 'POST /a',
				'source' => 'front-end',
			),
			array(
				'time'   => time(),
				'where'  => 'POST /b',
				'source' => 'front-end',
			),
		);

		$this->assertSame( 2, $this->log()->count() );
	}

	public function test_counts_belong_to_the_freeze_they_were_made_in(): void {
		$network_start = time() - 120;
		$tally         = new Tally();
		$tally->add( 'blocked', 0 );
		$tally->add( 'blocked', 0 );

		$tally->add( 'blocked', $network_start );

		$this->assertSame( 1, $tally->get( 'blocked', $network_start ), 'A network freeze counts from its own start.' );
		$this->assertNull( $tally->get( 'blocked', 0 ), 'The earlier count is not mixed in.' );
	}

	public function test_with_a_persistent_object_cache_counts_reach_the_database_at_most_once_a_minute(): void {
		$this->object_cache();
		$tally = new Tally();

		for ( $i = 0; $i < 50; $i++ ) {
			$tally->add( 'blocked' );
		}

		$this->assertSame( 50, $tally->get( 'blocked' ), 'Readers add what is still in the cache.' );
		$this->assertSame( 1, (int) $this->options[ Tally::BLOCKED ], 'Only the first request of the minute wrote.' );

		// A minute later the next request moves the rest.
		$this->cache['axle_read_only_mode_tally:1:flushed'] = time() - 61;
		$tally->add( 'blocked' );

		$this->assertSame( 51, (int) $this->options[ Tally::BLOCKED ] );
		$this->assertSame( 51, $tally->get( 'blocked' ) );
	}

	public function test_the_flush_interval_goes_through_a_filter(): void {
		$this->assertSame( 60, Tally::flush_seconds() );

		Filters\expectApplied( 'axle_read_only_mode_tally_flush_seconds' )->once()->andReturn( 0 );
		$this->assertSame( 1, Tally::flush_seconds() );
	}

	public function test_the_mini_cart_and_variation_lookups_are_not_blocked_or_logged(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$guard                     = new FrontEndGuard( $this->blocker() );

		foreach ( array( 'get_refreshed_fragments', 'get_variation' ) as $endpoint ) {
			$_SERVER['REQUEST_URI'] = '/?wc-ajax=' . $endpoint;
			$_GET['wc-ajax']        = $endpoint;
			$guard->guard();
		}

		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options );
		$this->assertSame( 0, $this->log()->count() );
	}

	public function test_a_checkout_through_wc_ajax_is_still_blocked(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/?wc-ajax=checkout';
		$_GET['wc-ajax']           = 'checkout';
		Functions\when( 'wp_send_json' )->alias(
			static function () {
				throw new \RuntimeException( 'stopped' );
			}
		);
		$this->die_stops();

		try {
			( new FrontEndGuard( $this->blocker() ) )->guard();
			$this->fail( 'A checkout must be stopped.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 1, $this->log()->count() );
		}
	}

	public function test_code_can_mark_a_front_end_post_as_read_only(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/shop/?filter=red';
		Filters\expectApplied( 'axle_read_only_mode_read_only_request' )->once()->with( false, '/shop/?filter=red' )->andReturn( true );

		( new FrontEndGuard( $this->blocker() ) )->guard();

		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options );
	}

	public function test_product_filter_requests_through_rest_are_not_blocked_or_logged(): void {
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$request->shouldReceive( 'get_route' )->andReturn( '/facetwp/v1/refresh' );

		$this->assertNull( ( new RestGuard( $this->blocker() ) )->guard( null, null, $request ) );
		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options );
	}

	public function test_live_search_and_filters_through_admin_ajax_are_not_blocked_or_logged(): void {
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		$guard = new AdminGuard( $this->blocker() );

		foreach ( array( 'searchwp_live_search', 'relevanssi_live_search', 'ajaxsearchlite_search', 'jet_smart_filters', 'woof_draw_products' ) as $action ) {
			$_REQUEST['action'] = $action;
			Actions\expectDone( 'axle_read_only_mode_blocked' )->never();
			$guard->guard();
		}

		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options );
	}
}
