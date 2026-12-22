<?php
/**
 * Tests for keeping visitor comments during a freeze and posting them after.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class HeldTest extends TestCase {

	/**
	 * Comments handed to wp_new_comment().
	 *
	 * @var array[]
	 */
	private array $posted = array();

	/**
	 * What wp_new_comment() returns.
	 *
	 * @var mixed
	 */
	private $new_comment = 99;

	/**
	 * The test post's comment status.
	 *
	 * @var string
	 */
	private string $comment_status = 'open';

	/**
	 * Cron hooks scheduled by the test.
	 *
	 * @var string[]
	 */
	private array $scheduled = array();

	protected function setUp(): void {
		parent::setUp();

		$this->posted         = array();
		$this->comment_status = 'open';
		$this->new_comment = 99;
		$_POST             = array(
			'comment_post_ID' => '12',
			'author'          => 'Sam',
			'email'           => 'sam@example.com',
			'url'             => '',
			'comment'         => 'Great post',
			'comment_parent'  => '0',
		);

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_kses_data' )->returnArg();
		Functions\when( 'absint' )->alias(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return 12 === (int) $id ? new \WP_Post( array( 'ID' => 12, 'comment_status' => $this->comment_status ) ) : null;
			}
		);
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== strpos( (string) $email, '@' ) ? $email : false;
			}
		);
		$this->scheduled = array();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $time, $hook ) {
				$this->scheduled[] = $hook;
				return true;
			}
		);
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_get_comment_fields_max_lengths' )->justReturn( array( 'comment_content' => 65525, 'comment_author' => 245, 'comment_author_email' => 100, 'comment_author_url' => 200 ) );
		Functions\when( 'get_date_from_gmt' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_new_comment' )->alias(
			function ( $data ) {
				$this->posted[] = $data;
				return $this->new_comment;
			}
		);
		$this->options[ State::OPTION ]    = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + 600,
		);
		$this->options[ Settings::OPTION ] = array( 'hold' => true );
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function held(): Held {
		return new Held( new State() );
	}

	private function end_freeze(): void {
		$this->options[ State::OPTION ]['active'] = false;
	}

	public function test_a_visitor_comment_is_kept_during_the_freeze(): void {
		$held = $this->held();
		Actions\expectDone( 'axle_read_only_mode_held' )->once();

		$this->assertTrue( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertSame( 1, $held->count() );
		$this->assertSame( 'Great post', $held->all()[0]['content'] );
	}

	public function test_only_the_comment_form_is_kept(): void {
		$held = $this->held();

		$this->assertFalse( $held->capture( 'POST', '/contact/' ) );
		$this->assertFalse( $held->capture( 'GET', '/wp-comments-post.php' ) );
		$this->assertSame( 0, $held->count() );
	}

	public function test_the_filter_turns_holding_off(): void {
		Filters\expectApplied( 'axle_read_only_mode_hold_submissions' )->once()->andReturn( false );

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_nothing_is_kept_until_the_setting_is_on(): void {
		$this->options[ Settings::OPTION ] = array();

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );

		( new Settings() )->save_hold( true );
		$this->assertTrue( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_nothing_is_kept_for_a_post_that_takes_no_comments_or_does_not_exist(): void {
		$_POST['comment_post_ID'] = '999';
		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );

		$_POST['comment_post_ID'] = '12';
		$this->comment_status     = 'closed';
		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_a_comment_without_a_required_email_is_refused_not_kept(): void {
		$this->options['require_name_email'] = 1;
		$_POST['email']                      = 'not-an-email';

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_sending_the_same_comment_twice_keeps_one(): void {
		$held = $this->held();

		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->assertTrue( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertSame( 1, $held->count() );
	}

	public function test_the_list_has_a_limit(): void {
		Filters\expectApplied( 'axle_read_only_mode_held_limit' )->andReturn( 1 );
		$held = $this->held();

		$this->assertTrue( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$_POST['comment'] = 'Another';
		$this->assertFalse( $held->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_entries_older_than_the_retention_period_are_dropped(): void {
		$this->options[ Held::OPTION ] = array(
			array(
				'id'      => 'old',
				'type'    => 'comment',
				'time'    => time() - 40 * DAY_IN_SECONDS,
				'post'    => 12,
				'content' => 'Old',
			),
		);

		$this->assertSame( 0, $this->held()->count() );
	}

	public function test_replay_posts_oldest_first_once_the_site_is_open(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );

		$this->assertSame( 1, $held->replay()['left'], 'Nothing is posted while the site is frozen.' );
		$this->assertSame( array(), $this->posted );

		$this->end_freeze();
		Actions\expectDone( 'axle_read_only_mode_replayed' )->once();
		$result = $held->replay();

		$this->assertSame( 1, $result['posted'] );
		$this->assertSame( 0, $held->count() );
		$this->assertSame( 12, $this->posted[0]['comment_post_ID'] );
		$this->assertSame( 'Sam', $this->posted[0]['comment_author'] );
	}

	public function test_a_batch_leaves_the_rest_for_the_next_run(): void {
		$held = $this->held();
		foreach ( array( 'One', 'Two', 'Three' ) as $text ) {
			$_POST['comment'] = $text;
			$held->capture( 'POST', '/wp-comments-post.php' );
		}

		$this->end_freeze();
		$result = $held->replay( 2 );

		$this->assertSame( 2, $result['posted'] );
		$this->assertSame( 1, $result['left'] );
	}

	public function test_a_comment_on_a_post_that_closed_is_dropped(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();
		Functions\when( 'comments_open' )->justReturn( false );

		$result = $held->replay();

		$this->assertSame( 1, $result['dropped'] );
		$this->assertSame( 0, $held->count() );
	}

	public function test_a_failed_post_is_tried_again_and_then_dropped(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();
		$this->new_comment = new \WP_Error( 'db_insert_error', 'No' );

		$this->assertSame( 1, $held->replay()['left'] );
		$this->assertSame( 1, $held->replay()['left'] );
		$this->assertSame( 0, $held->replay()['left'] );
	}

	public function test_another_plugin_can_replay_its_own_form(): void {
		$held = $this->held();
		$held->hold(
			array(
				'type'    => 'my_form',
				'post'    => 0,
				'content' => 'x',
			)
		);
		$this->end_freeze();
		Filters\expectApplied( 'axle_read_only_mode_replay_held' )->once()->andReturn( true );

		$this->assertSame( 1, $held->replay()['posted'] );
	}

	public function test_discard_removes_one_or_all(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$id = $held->all()[0]['id'];

		Actions\expectDone( 'axle_read_only_mode_held_discarded' )->once();
		$this->assertSame( 1, $held->discard( $id ) );
		$this->assertSame( 0, $held->count() );
	}

	public function test_privacy_tools_find_and_erase_by_email(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );

		$this->assertCount( 1, $held->export( 'SAM@example.com' )['data'] );
		$this->assertCount( 0, $held->export( 'other@example.com' )['data'] );
		$this->assertTrue( $held->erase( 'sam@example.com' )['items_removed'] );
		$this->assertSame( 0, $held->count() );
	}

	public function test_a_comment_held_while_a_batch_replays_is_not_lost(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();
		// Another visitor's comment arrives in the middle of the replay.
		Functions\when( 'wp_new_comment' )->alias(
			function () {
				$this->options[ Held::OPTION ][] = array(
					'id'      => 'late',
					'type'    => 'comment',
					'time'    => time(),
					'post'    => 12,
					'content' => 'Late',
				);
				return 99;
			}
		);

		$result = $held->replay();

		$this->assertSame( 1, $result['posted'] );
		$this->assertSame( 1, $result['left'] );
		$this->assertSame( 'late', $this->options[ Held::OPTION ][0]['id'] );
	}

	public function test_a_comment_is_refused_when_the_list_is_locked(): void {
		$held                       = $this->held();
		$this->options[ Held::LOCK ] = (string) time();
		Filters\expectApplied( 'axle_read_only_mode_held_lock_tries' )->andReturn( 1 );

		$this->assertFalse( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertSame( 0, $held->count() );
	}

	public function test_a_lock_left_by_a_dead_request_is_taken_over(): void {
		$held                       = $this->held();
		$this->options[ Held::LOCK ] = (string) ( time() - 60 );

		$this->assertTrue( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertArrayNotHasKey( Held::LOCK, $this->options );
	}

	public function test_the_visitors_address_and_browser_are_kept_and_replayed(): void {
		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		$held                       = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();

		$held->replay();

		$this->assertSame( '203.0.113.9', $this->posted[0]['comment_author_IP'] );
		$this->assertSame( 'Mozilla/5.0 Test', $this->posted[0]['comment_agent'] );
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
	}

	public function test_an_entry_without_an_address_replays_with_none_not_the_replayers(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.1';

		$held->replay();

		$this->assertSame( '', $this->posted[0]['comment_author_IP'] );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_the_filter_stops_the_address_being_kept(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		Filters\expectApplied( 'axle_read_only_mode_held_keep_ip' )->andReturn( false );
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );

		$this->assertArrayNotHasKey( 'ip', $this->options[ Held::OPTION ][0] );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_the_end_of_a_freeze_schedules_one_replay(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->scheduled = array();

		$held->on_ended( array(), 'user' );

		$this->assertSame( array( Held::CRON ), $this->scheduled );
	}

	public function test_the_cron_event_does_not_share_a_name_with_a_filter(): void {
		$filters = array( 'axle_read_only_mode_replay_held', 'axle_read_only_mode_replayed', 'axle_read_only_mode_replay_batch' );

		$this->assertNotContains( Held::CRON, $filters );
	}

	public function test_a_replaced_freeze_does_not_schedule_a_replay(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->scheduled = array();

		$held->on_ended( array(), 'replaced' );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_held_comment_schedules_the_sweep(): void {
		$this->held()->capture( 'POST', '/wp-comments-post.php' );

		$this->assertSame( array( Held::SWEEP ), $this->scheduled );
	}

	public function test_expired_entries_are_deleted_not_just_hidden(): void {
		$held                      = $this->held();
		$this->options[ Held::OPTION ] = array(
			array( 'id' => 'old', 'type' => 'comment', 'time' => time() - 90 * DAY_IN_SECONDS, 'email' => 'a@example.com' ),
			array( 'id' => 'new', 'type' => 'comment', 'time' => time() - 60, 'email' => 'b@example.com' ),
		);
		Actions\expectDone( 'axle_read_only_mode_held_purged' )->once()->with( 1 );

		$this->assertSame( 1, $held->purge() );
		$this->assertCount( 1, $this->options[ Held::OPTION ] );
		$this->assertSame( 'new', $this->options[ Held::OPTION ][0]['id'] );
	}

	public function test_when_everything_expired_the_option_is_removed(): void {
		$held                      = $this->held();
		$this->options[ Held::OPTION ] = array(
			array( 'id' => 'old', 'type' => 'comment', 'time' => time() - 90 * DAY_IN_SECONDS ),
		);
		$this->end_freeze();

		$held->on_ended( array(), 'user' );

		$this->assertArrayNotHasKey( Held::OPTION, $this->options );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_sweep_replays_when_the_freeze_ended_without_the_hook(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->end_freeze();
		$this->scheduled = array();

		$held->sweep();

		$this->assertSame( array( Held::CRON ), $this->scheduled );
	}

	public function test_the_sweep_comes_back_while_the_site_is_frozen(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->scheduled = array();

		$held->sweep();

		$this->assertSame( array( Held::SWEEP ), $this->scheduled );
	}
}
