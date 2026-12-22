<?php
/**
 * Tests for the checks a held comment passes, as a live one does.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Functions;

final class HeldChecksTest extends TestCase {

	/**
	 * Comments handed to wp_new_comment().
	 *
	 * @var array[]
	 */
	private array $posted = array();

	/**
	 * The user posting.
	 *
	 * @var int
	 */
	private int $user = 0;

	/**
	 * Comments the site knows: ID => comment_post_ID and comment_approved.
	 *
	 * @var array<int, array>
	 */
	private array $comments = array();

	protected function setUp(): void {
		parent::setUp();

		$this->posted   = array();
		$this->user     = 0;
		$this->comments = array(
			5 => array(
				'comment_post_ID'  => 12,
				'comment_approved' => '1',
			),
			6 => array(
				'comment_post_ID'  => 12,
				'comment_approved' => '0',
			),
			7 => array(
				'comment_post_ID'  => 13,
				'comment_approved' => '1',
			),
		);
		$_POST          = array(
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
			static function ( $id ) {
				return 12 === (int) $id ? new \WP_Post(
					array(
						'ID'             => 12,
						'comment_status' => 'open',
					)
				) : null;
			}
		);
		Functions\when( 'get_comment' )->alias(
			function ( $id ) {
				return isset( $this->comments[ (int) $id ] ) ? (object) $this->comments[ (int) $id ] : null;
			}
		);
		Functions\when( 'wp_get_comment_fields_max_lengths' )->justReturn(
			array(
				'comment_content'      => 65525,
				'comment_author'       => 245,
				'comment_author_email' => 100,
				'comment_author_url'   => 200,
			)
		);
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->alias(
			function () {
				return $this->user;
			}
		);
		Functions\when( 'wp_get_current_user' )->alias(
			function () {
				return (object) array(
					'display_name' => 'Pat',
					'user_email'   => 'pat@example.com',
					'user_url'     => '',
				);
			}
		);
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== strpos( (string) $email, '@' ) ? $email : false;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'get_date_from_gmt' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_new_comment' )->alias(
			function ( $data ) {
				$this->posted[] = $data;
				return 99;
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

	public function test_a_guest_is_not_kept_on_a_site_that_asks_people_to_sign_in(): void {
		$this->options['comment_registration'] = '1';

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertArrayNotHasKey( Held::OPTION, $this->options );
	}

	public function test_a_signed_in_person_is_kept_on_that_site(): void {
		$this->options['comment_registration'] = '1';
		$this->user                            = 4;

		$this->assertTrue( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_a_guest_comment_is_dropped_at_replay_when_the_site_now_asks_for_sign_in(): void {
		$held = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->options['comment_registration'] = '1';
		$this->end_freeze();

		$result = $held->replay();

		$this->assertSame( 1, $result['dropped'] );
		$this->assertSame( array(), $this->posted );
	}

	public function test_a_reply_to_an_approved_comment_on_the_same_post_is_kept(): void {
		$_POST['comment_parent'] = '5';

		$this->assertTrue( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_a_reply_to_an_unapproved_missing_or_foreign_comment_is_not_kept(): void {
		foreach ( array( '6', '7', '99' ) as $parent ) {
			$_POST['comment_parent'] = $parent;

			$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ), "Parent {$parent}" );
		}
	}

	public function test_a_reply_whose_parent_went_away_is_dropped_at_replay(): void {
		$_POST['comment_parent'] = '5';
		$held                    = $this->held();
		$held->capture( 'POST', '/wp-comments-post.php' );
		unset( $this->comments[5] );
		$this->end_freeze();

		$result = $held->replay();

		$this->assertSame( 1, $result['dropped'] );
		$this->assertSame( array(), $this->posted );
	}

	public function test_a_comment_longer_than_the_column_is_not_kept(): void {
		$_POST['comment'] = str_repeat( 'a', 65526 );

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_a_comment_at_the_limit_is_kept(): void {
		$_POST['comment'] = str_repeat( 'a', 65525 );

		$this->assertTrue( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_a_name_longer_than_the_column_is_not_kept(): void {
		$_POST['author'] = str_repeat( 'n', 246 );

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}

	public function test_the_filter_sets_the_longest_comment(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_read_only_mode_held_max_length' )->andReturnUsing(
			static function ( $max, $field ) {
				return 'comment_content' === $field ? 10 : $max;
			}
		);
		$_POST['comment'] = 'this is longer than ten';

		$this->assertFalse( $this->held()->capture( 'POST', '/wp-comments-post.php' ) );
	}
}
