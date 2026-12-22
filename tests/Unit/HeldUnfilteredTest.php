<?php
/**
 * Tests for keeping a comment as typed when its author may post HTML, and for names with an ampersand.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Functions;

final class HeldUnfilteredTest extends TestCase {

	/**
	 * Whether the person posting may post HTML.
	 *
	 * @var bool
	 */
	private bool $may = false;

	/**
	 * Whether core's proof for it checks out.
	 *
	 * @var bool
	 */
	private bool $proof = true;

	protected function setUp(): void {
		parent::setUp();

		$this->may   = false;
		$this->proof = true;
		$_POST       = array(
			'comment_post_ID'             => '12',
			'author'                      => 'Tom & Jerry',
			'email'                       => 'tj@example.com',
			'url'                         => '',
			'comment'                     => 'Try <code>wp cache flush</code>',
			'comment_parent'              => '0',
			'_wp_unfiltered_html_comment' => 'abc',
		);

		Functions\when( 'wp_unslash' )->returnArg();
		// Stands in for core's filter: strips every tag and encodes the ampersand.
		Functions\when( 'wp_kses_data' )->alias( static fn( $text ) => str_replace( '&', '&amp;', strip_tags( $text ) ) );
		Functions\when( 'absint' )->alias( static fn( $n ) => abs( (int) $n ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_post' )->alias( static fn( $id ) => 12 === (int) $id ? new \WP_Post( array( 'ID' => 12, 'comment_status' => 'open' ) ) : null ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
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
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->may ? 4 : 0 );
		Functions\when( 'current_user_can' )->alias( fn() => $this->may );
		Functions\when( 'user_can' )->alias( fn() => $this->may );
		Functions\when( 'wp_verify_nonce' )->alias( fn() => $this->proof );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'display_name' => 'Pat', 'user_email' => 'pat@example.com', 'user_url' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== strpos( (string) $email, '@' ) ? $email : false );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'get_date_from_gmt' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );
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

	public function test_a_name_with_an_ampersand_is_kept_as_typed(): void {
		$held = new Held( new State() );

		$this->assertTrue( $held->capture( 'POST', '/wp-comments-post.php' ) );
		$this->assertSame( 'Tom & Jerry', $held->all()[0]['author'] );
	}

	public function test_a_guest_comment_is_filtered_when_kept(): void {
		$held = new Held( new State() );
		$held->capture( 'POST', '/wp-comments-post.php' );

		$entry = $held->all()[0];
		$this->assertSame( 'Try wp cache flush', $entry['content'] );
		$this->assertArrayNotHasKey( 'unfiltered', $entry );
	}

	public function test_someone_who_may_post_html_keeps_it_when_core_proof_checks_out(): void {
		$this->may = true;
		$held      = new Held( new State() );
		$held->capture( 'POST', '/wp-comments-post.php' );

		$entry = $held->all()[0];
		$this->assertSame( 'Try <code>wp cache flush</code>', $entry['content'] );
		$this->assertTrue( $entry['unfiltered'] );
	}

	public function test_without_core_proof_the_comment_is_filtered(): void {
		$this->may   = true;
		$this->proof = false;
		$held        = new Held( new State() );
		$held->capture( 'POST', '/wp-comments-post.php' );

		$this->assertSame( 'Try wp cache flush', $held->all()[0]['content'] );
	}

	public function test_replay_lets_html_through_for_that_author_only(): void {
		$this->may = true;
		$held      = new Held( new State() );
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->options[ State::OPTION ]['active'] = false;

		$calls = array();
		Functions\when( 'kses_remove_filters' )->alias(
			function () use ( &$calls ) {
				$calls[] = 'remove';
			}
		);
		Functions\when( 'kses_init' )->alias(
			function () use ( &$calls ) {
				$calls[] = 'init';
			}
		);
		Functions\when( 'wp_new_comment' )->alias(
			function () use ( &$calls ) {
				$calls[] = 'post';
				return 99;
			}
		);

		$held->replay();

		$this->assertSame( array( 'remove', 'post', 'init' ), $calls );
	}

	public function test_replay_filters_when_the_author_no_longer_may_post_html(): void {
		$this->may = true;
		$held      = new Held( new State() );
		$held->capture( 'POST', '/wp-comments-post.php' );
		$this->options[ State::OPTION ]['active'] = false;
		$this->may                                = false;

		Functions\expect( 'kses_remove_filters' )->never();
		Functions\when( 'wp_new_comment' )->justReturn( 99 );

		$held->replay();
		$this->assertSame( 0, $held->count() );
	}
}
