<?php
/**
 * Tests for taking held submissions to another server.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Admin\CarryView;
use AryanX\Axle\ReadOnlyMode\Carry;
use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

defined( 'AryanX\\Axle\\ReadOnlyMode\\VERSION' ) || define( 'AryanX\\Axle\\ReadOnlyMode\\VERSION', '0.0.0' );

final class CarryTest extends TestCase {

	/**
	 * Posts of the site, by ID.
	 *
	 * @var array<int, \WP_Post>
	 */
	private array $posts = array();

	/**
	 * Comments on the site, by ID.
	 *
	 * @var array<int, object>
	 */
	private array $comments = array();

	/**
	 * Accounts, ID to login.
	 *
	 * @var array<int, string>
	 */
	private array $users = array();

	/**
	 * Capabilities the current user lacks.
	 *
	 * @var string[]
	 */
	private array $lacks = array();

	/**
	 * Comments handed to wp_new_comment().
	 *
	 * @var array[]
	 */
	private array $posted = array();

	protected function setUp(): void {
		parent::setUp();

		$this->posts    = array( 12 => $this->post( 12, 'hello' ) );
		$this->comments = array();
		$this->users    = array( 1 => 'admin' );
		$this->lacks    = array();
		$this->posted   = array();

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'home_url' )->justReturn( 'https://old.example' );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return $this->posts[ (int) $id ] ?? null;
			}
		);
		Functions\when( 'get_posts' )->alias(
			function ( $args ) {
				$found = array();
				foreach ( $this->posts as $post ) {
					if ( $post->post_name === $args['name'] && $post->post_type === $args['post_type'] && 'publish' === $post->post_status ) {
						$found[] = $post->ID;
					}
				}
				return array_slice( $found, 0, $args['numberposts'] );
			}
		);
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) {
				return isset( $this->users[ (int) $id ] ) ? (object) array(
					'user_login'   => $this->users[ (int) $id ],
					'display_name' => 'The Admin',
					'user_email'   => 'admin@example.com',
					'user_url'     => '',
				) : false;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return ! in_array( $cap, $this->lacks, true );
			}
		);
		Functions\when( 'get_comment' )->alias(
			function ( $id ) {
				return $this->comments[ (int) $id ] ?? null;
			}
		);
		Functions\when( 'get_comments' )->alias(
			function ( $args ) {
				$at = $args['date_query'][0]['after'];
				return array_values(
					array_filter(
						$this->comments,
						static function ( $comment ) use ( $args, $at ): bool {
							return (int) $comment->comment_post_ID === $args['post_id'] && $comment->comment_date_gmt === $at;
						}
					)
				);
			}
		);
		foreach ( array( 'sanitize_text_field', 'sanitize_textarea_field' ) as $name ) {
			Functions\when( $name )->alias(
				static function ( $text ) {
					return trim( wp_strip_tags_stub( (string) $text ) );
				}
			);
		}
		Functions\when( 'wp_kses_data' )->alias(
			static function ( $text ) {
				return preg_replace( '#<script\b.*?</script>#is', '', (string) $text );
			}
		);
		Functions\when( 'sanitize_email' )->alias(
			static function ( $email ) {
				return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
			}
		);
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_get_comment_fields_max_lengths' )->justReturn( array( 'comment_content' => 65525, 'comment_author' => 245, 'comment_author_email' => 100, 'comment_author_url' => 200 ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'get_date_from_gmt' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_new_comment' )->alias(
			function ( $data ) {
				$this->posted[] = $data;
				return 100 + count( $this->posted );
			}
		);
	}

	private function post( int $id, string $slug, string $status = 'publish', string $comments = 'open' ): \WP_Post {
		return new \WP_Post( array( 'ID' => $id, 'post_name' => $slug, 'post_type' => 'post', 'post_status' => $status, 'comment_status' => $comments ) );
	}

	private function held(): Held {
		return new Held( new State() );
	}

	private function carry(): Carry {
		return new Carry( $this->held() );
	}

	private function keep( string $content, array $more = array() ): void {
		$this->assertTrue( $this->held()->hold( array_merge( array( 'post' => 12, 'user' => 0, 'author' => 'Sam', 'email' => 'sam@example.com', 'url' => '', 'parent' => 0, 'content' => $content, 'time' => time() - 100 ), $more ) ) );
	}

	/**
	 * A file as the old server writes it, then an empty new server.
	 */
	private function moved(): string {
		$json          = $this->carry()->build()['json'];
		$this->options = array();

		return $json;
	}

	private function plan( string $json, bool $old = false ): array {
		return $this->carry()->plan( $this->carry()->read( $json ), $old );
	}

	private function statuses( array $rows ): array {
		return array_column( $rows, 'status' );
	}

	public function test_carried_entries_are_not_sent_here(): void {
		$this->keep( 'First' );
		$this->keep( 'Second' );
		$held = $this->held();
		Actions\expectDone( 'axle_read_only_mode_held_carried' )->once();

		$held->mark_carried( array( $held->all()[0]['id'] ) );
		$result = $held->replay();

		$this->assertSame( array( 'Second' ), array_column( $this->posted, 'comment_content' ) );
		$this->assertSame( 0, $result['left'] );
		$this->assertSame( array( 'First' ), array_column( $held->all(), 'content' ) );
	}

	public function test_send_them_here_after_all_removes_the_mark(): void {
		$this->keep( 'First' );
		$held = $this->held();
		$ids  = array_column( $held->all(), 'id' );
		$held->mark_carried( $ids );

		$this->assertSame( $ids, $held->mark_carried( $ids, false ) );
		$held->replay();

		$this->assertCount( 1, $this->posted );
	}

	public function test_a_second_file_holds_only_what_was_not_taken_and_all_again_holds_everything(): void {
		$this->keep( 'First' );
		$first = $this->carry()->build();
		$this->held()->mark_carried( $first['ids'] );
		$this->keep( 'Second' );

		$next = json_decode( $this->carry()->build()['json'], true );
		$all  = json_decode( $this->carry()->build( true )['json'], true );

		$this->assertSame( array( 'Second' ), array_column( $next['entries'], 'content' ) );
		$this->assertSame( array( 'First', 'Second' ), array_column( $all['entries'], 'content' ) );
		$this->assertSame( 'hello', $next['entries'][0]['post_slug'] );
		$this->assertArrayNotHasKey( 'hash', $next['entries'][0] );
		$this->assertArrayNotHasKey( 'carried', $all['entries'][0] );
	}

	public function test_an_entry_is_filtered_out_of_the_file(): void {
		$this->keep( 'First' );
		Filters\expectApplied( 'axle_read_only_mode_carry_entry' )->once()->andReturn( false );

		$this->assertSame( array(), $this->carry()->build()['ids'] );
	}

	public function test_the_file_is_added_once_also_after_it_was_sent(): void {
		$this->keep( 'First' );
		$json = $this->moved();
		Actions\expectDone( 'axle_read_only_mode_held_added' )->twice();

		$this->assertSame( array( 'add' ), $this->statuses( $this->plan( $json ) ) );
		$this->assertSame( array(), $this->held()->all(), 'A preview writes nothing.' );
		$this->assertSame( 1, $this->carry()->add( $this->plan( $json ) )['added'] );
		$this->assertSame( array( 'here' ), $this->statuses( $this->plan( $json ) ) );

		$this->held()->replay();
		$this->assertSame( array(), $this->held()->all() );
		$this->assertSame( 0, $this->carry()->add( $this->plan( $json ) )['added'] );
		$this->assertCount( 1, $this->posted );

		// Only hashes and times are remembered.
		foreach ( $this->options[ Held::ADDED ] as $key => $time ) {
			$this->assertMatchesRegularExpression( '/^[a-f0-9]+$/', (string) $key );
			$this->assertIsInt( $time );
		}
	}

	public function test_what_a_copied_database_already_sent_is_not_added_again(): void {
		$this->keep( 'Copied' );
		$json = $this->carry()->build()['json'];

		// The new server has the same list, and sends it before the file arrives.
		$this->held()->replay();

		$this->assertSame( array( 'here' ), $this->statuses( $this->plan( $json ) ) );
	}

	public function test_a_copy_that_came_over_marked_is_sent_from_the_new_server(): void {
		$this->keep( 'Copied after the download' );
		$file = $this->carry()->build();
		$this->held()->mark_carried( $file['ids'] );

		$result = $this->carry()->add( $this->plan( $file['json'] ) );

		$this->assertSame( 1, $result['added'] );
		$this->assertArrayNotHasKey( 'carried', $this->held()->all()[0] );
		$this->assertCount( 1, $this->held()->all() );
	}

	public function test_a_comment_already_on_the_post_is_not_added(): void {
		$this->keep( 'Already a comment', array( 'time' => 1000000 + time() - 1000100 ) );
		$time = $this->held()->all()[0]['time'];
		$json = $this->moved();

		$this->comments[5] = (object) array( 'comment_post_ID' => 12, 'comment_date_gmt' => gmdate( 'Y-m-d H:i:s', $time ), 'comment_author_email' => 'sam@example.com', 'comment_content' => 'Already a comment', 'comment_approved' => '1' );

		$this->assertSame( array( 'here' ), $this->statuses( $this->plan( $json ) ) );
	}

	public function test_a_post_with_another_id_is_found_by_slug_and_type(): void {
		$this->keep( 'Hi' );
		$json        = $this->moved();
		$this->posts = array( 40 => $this->post( 40, 'hello' ) );

		$rows = $this->plan( $json );

		$this->assertSame( 'add', $rows[0]['status'] );
		$this->assertSame( 40, $rows[0]['hold']['post'] );
	}

	/**
	 * @dataProvider unplaceable_posts
	 */
	public function test_a_comment_without_its_post_cannot_be_placed( array $posts ): void {
		$this->keep( 'Hi' );
		$json        = $this->moved();
		$this->posts = array();
		foreach ( $posts as $post ) {
			$this->posts[ $post[0] ] = $this->post( ...$post );
		}

		$rows = $this->plan( $json );

		$this->assertSame( 'cannot', $rows[0]['status'] );
		$this->assertNotSame( '', $rows[0]['reason'] );
		$this->assertSame( 0, $this->carry()->add( $rows )['added'] );
	}

	public static function unplaceable_posts(): array {
		return array(
			'gone'                     => array( array() ),
			'same ID, another slug'    => array( array( array( 12, 'other' ) ) ),
			'a draft'                  => array( array( array( 12, 'hello', 'draft' ) ) ),
			'two posts with that slug' => array( array( array( 40, 'hello' ), array( 41, 'hello' ) ) ),
			'closed to comments'       => array( array( array( 12, 'hello', 'publish', 'closed' ) ) ),
		);
	}

	public function test_a_reply_needs_the_same_parent_comment(): void {
		$this->comments[7] = (object) array( 'comment_post_ID' => 12, 'comment_approved' => '1', 'comment_date_gmt' => '2026-12-01 10:00:00' );
		$this->keep( 'A reply', array( 'parent' => 7 ) );
		$json = $this->moved();

		$this->assertSame( array( 'add' ), $this->statuses( $this->plan( $json ) ) );

		// Another comment took that number on the new server.
		$this->comments[7]->comment_date_gmt = '2026-12-02 10:00:00';
		$this->assertSame( array( 'cannot' ), $this->statuses( $this->plan( $json ) ) );
	}

	public function test_an_account_that_does_not_match_makes_the_comment_a_guest_comment(): void {
		$this->keep( 'Signed in', array( 'user' => 1 ) );
		$json = $this->moved();

		$hold = $this->plan( $json )[0]['hold'];
		$this->assertSame( 1, $hold['user'] );
		$this->assertSame( 'The Admin', $hold['author'], 'The account speaks for itself, not the file.' );
		$this->assertSame( 'admin@example.com', $hold['email'] );

		$this->users = array( 1 => 'someone-else' );
		$rows        = $this->plan( $json );
		$this->assertSame( 0, $rows[0]['hold']['user'] );
		$this->assertSame( 'sam@example.com', $rows[0]['hold']['email'] );
	}

	public function test_a_file_cannot_speak_for_an_account_to_someone_who_cannot_moderate(): void {
		$this->keep( 'Signed in', array( 'user' => 1 ) );
		$json        = $this->moved();
		$this->lacks = array( 'moderate_comments' );

		$this->assertSame( 0, $this->plan( $json )[0]['hold']['user'] );
	}

	/**
	 * In its own process: other tests define a stand-in for Gravity Forms.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_form_plugin_means_it_cannot_be_placed_and_names_it(): void {
		$this->options[ Held::OPTION ] = array(
			array( 'type' => 'gravityforms', 'id' => 'aaaaaaaaaaaaaaaa', 'time' => time() - 5, 'form' => 3, 'data' => array( 'input_1' => 'Hi' ) ),
		);
		$json = $this->moved();

		$rows = $this->plan( $json );

		$this->assertSame( 'cannot', $rows[0]['status'] );
		$this->assertStringContainsString( 'Gravity Forms', $rows[0]['reason'] );
	}

	public function test_a_form_entry_needs_the_same_form_with_the_same_fields(): void {
		defined( 'WPCF7_VERSION' ) || define( 'WPCF7_VERSION', '5.9' );
		$names = array( 'your-name', 'your-email' );
		Functions\when( 'wpcf7_contact_form' )->alias(
			static function ( $id ) use ( &$names ) {
				if ( 3 !== (int) $id ) {
					return null;
				}

				return new class( $names ) {
					private array $names;

					public function __construct( array $names ) {
						$this->names = $names;
					}

					public function scan_form_tags(): array {
						return array_map(
							static function ( $name ) {
								return (object) array( 'name' => $name );
							},
							$this->names
						);
					}
				};
			}
		);
		$entry = array( 'type' => 'cf7', 'time' => time() - 5, 'form' => 3, 'fields' => array( 'your-email', 'your-name' ), 'data' => array( '_wpcf7' => '3', 'your-name' => 'Sam', 'your-email' => 'sam@example.com' ) );

		$rows = $this->plan( Carry::encode( array( $entry ) ) );
		$this->assertSame( array( 'add' ), $this->statuses( $rows ) );
		$this->assertSame( 'sam@example.com', $rows[0]['hold']['email'], 'Read from the fields, not from the file.' );

		$other = array_merge( $entry, array( 'form' => 9, 'data' => array( 'your-name' => 'Sam' ) ) );
		$this->assertSame( array( 'cannot' ), $this->statuses( $this->plan( Carry::encode( array( $other ) ) ) ) );

		$lied = array_merge( $entry, array( 'data' => array( '_wpcf7' => '8', 'your-name' => 'Sam' ) ) );
		$this->assertSame( array( 'cannot' ), $this->statuses( $this->plan( Carry::encode( array( $lied ) ) ) ) );

		$names[] = 'your-phone';
		$this->assertSame( array( 'cannot' ), $this->statuses( $this->plan( Carry::encode( array( $entry ) ) ) ) );
	}

	public function test_old_entries_are_added_only_after_a_tick_and_keep_their_time(): void {
		$time = time() - 40 * DAY_IN_SECONDS;
		$json = Carry::encode( array( array( 'type' => 'comment', 'time' => $time, 'post' => 12, 'post_slug' => 'hello', 'post_type' => 'post', 'author' => 'Sam', 'email' => 'sam@example.com', 'content' => 'Old' ) ) );

		$this->assertSame( array( 'old' ), $this->statuses( $this->plan( $json ) ) );
		$this->assertSame( 0, $this->carry()->add( $this->plan( $json ) )['added'] );

		$this->assertSame( 1, $this->carry()->add( $this->plan( $json, true ) )['added'] );
		$this->assertSame( $time, $this->held()->all()[0]['time'], 'Still listed, with the time it was sent.' );
	}

	public function test_added_entries_skip_the_per_address_limit_and_stop_at_the_list_limit(): void {
		Filters\expectApplied( 'axle_read_only_mode_held_per_ip_limit' )->andReturn( 1 );
		$this->keep( 'One', array( 'ip' => '10.0.0.1' ) );
		$this->options[ Held::OPTION ][] = array_merge( $this->options[ Held::OPTION ][0], array( 'content' => 'Two', 'hash' => 'x', 'id' => 'bbbbbbbbbbbbbbbb' ) );
		$json                            = $this->moved();

		$this->assertSame( 2, $this->carry()->add( $this->plan( $json ) )['added'] );

		$this->options = array();
		Filters\expectApplied( 'axle_read_only_mode_held_limit' )->andReturn( 1 );
		$this->assertSame( array( 'add', 'full' ), $this->statuses( $this->plan( $json ) ) );
	}

	/**
	 * @dataProvider refused_files
	 */
	public function test_a_file_that_is_not_ours_is_refused_whole( string $text, string $code ): void {
		$read = $this->carry()->read( $text );

		$this->assertInstanceOf( \WP_Error::class, $read );
		$this->assertSame( $code, $read->get_error_code() );
	}

	public static function refused_files(): array {
		$file = static function ( array $more ): string {
			return json_encode( array_merge( array( 'format' => Carry::FORMAT, 'version' => 1, 'entries' => array() ), $more ) );
		};

		return array(
			'not JSON'          => array( 'hello', 'axle_read_only_mode_carry_file' ),
			'serialized PHP'    => array( 'O:8:"stdClass":0:{}', 'axle_read_only_mode_carry_file' ),
			'another format'    => array( '{"format":"x","version":1,"entries":[]}', 'axle_read_only_mode_carry_file' ),
			'a newer version'   => array( $file( array( 'version' => 2 ) ), 'axle_read_only_mode_carry_newer' ),
			'entries not list'  => array( $file( array( 'entries' => 'all' ) ), 'axle_read_only_mode_carry_file' ),
			'an entry not list' => array( $file( array( 'entries' => array( 'x' ) ) ), 'axle_read_only_mode_carry_file' ),
			'an unknown type'   => array( $file( array( 'entries' => array( array( 'type' => 'order' ) ) ) ), 'axle_read_only_mode_carry_type' ),
			'too deep'          => array( $file( array( 'entries' => array( array( 'type' => 'cf7', 'data' => array( array( array( array( array( array( 1 ) ) ) ) ) ) ) ) ) ), 'axle_read_only_mode_carry_file' ),
		);
	}

	public function test_a_file_over_the_size_limit_is_refused(): void {
		Filters\expectApplied( 'axle_read_only_mode_carry_max_bytes' )->andReturn( 1024 );

		$this->assertSame( 'axle_read_only_mode_carry_size', $this->carry()->read( str_repeat( 'a', 1025 ) )->get_error_code() );
	}

	public function test_a_hostile_entry_keeps_known_keys_only_and_bad_values_are_not_added(): void {
		$good = array( 'type' => 'comment', 'time' => time() - 5, 'post' => 12, 'post_slug' => 'hello', 'post_type' => 'post', 'author' => '<b>Sam</b>', 'email' => 'sam@example.com', 'content' => 'Hi<script>alert(1)</script>' );
		$this->lacks = array( 'unfiltered_html' );
		$rows        = $this->plan(
			Carry::encode(
				array(
					array_merge( $good, array( 'comment_approved' => 1, 'carried' => 1, 'tries' => 99, 'unfiltered' => true ) ),
					array_merge( $good, array( 'content' => array( 'x' ) ) ),
					array_merge( $good, array( 'content' => str_repeat( 'a', 70000 ) ) ),
					array_merge( $good, array( 'author' => str_repeat( 'a', 5000 ) ) ),
					array_merge( $good, array( 'post' => '12' ) ),
					array_merge( $good, array( 'time' => time() + 30 * DAY_IN_SECONDS ) ),
				)
			)
		);

		$this->assertSame( array( 'add', 'cannot', 'cannot', 'cannot', 'cannot', 'cannot' ), $this->statuses( $rows ) );
		$this->assertSame( 'Hi', $rows[0]['hold']['content'] );
		$this->assertSame( 'Sam', $rows[0]['hold']['author'] );
		foreach ( array( 'comment_approved', 'carried', 'tries', 'unfiltered' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $rows[0]['hold'] );
		}
	}

	public function test_html_in_a_file_is_filtered_even_when_it_claims_an_administrator(): void {
		$rows = $this->plan( Carry::encode( array( array( 'type' => 'comment', 'time' => time() - 5, 'post' => 12, 'post_slug' => 'hello', 'post_type' => 'post', 'user' => 1, 'user_login' => 'admin', 'unfiltered' => true, 'content' => 'Hi<script>alert(1)</script>' ) ) ) );

		$this->assertSame( 'Hi', $rows[0]['hold']['content'] );
		$this->assertArrayNotHasKey( 'unfiltered', $rows[0]['hold'] );
	}

	public function test_the_preview_shows_every_field_and_tag(): void {
		$this->assertSame( array( '<a href="x">link</a>' ), CarryView::text_lines( array( 'content' => '<a href="x">link</a>' ) ) );
		$this->assertSame( array( 'name: <b>Sam</b>' ), CarryView::text_lines( array( 'data' => array( '_wpcf7' => '3', 'name' => '<b>Sam</b>' ) ) ) );
	}

	public function test_the_match_filter_has_the_last_word(): void {
		$this->keep( 'Hi' );
		$json = $this->moved();
		Filters\expectApplied( 'axle_read_only_mode_carry_match' )->once()->andReturn(
			array(
				'ok'     => false,
				'reason' => 'Not this one.',
			)
		);

		$this->assertSame( 'Not this one.', $this->plan( $json )[0]['reason'] );
	}
}

/**
 * Strips tags, as sanitize_text_field() does.
 *
 * @param string $text Text.
 * @return string
 */
function wp_strip_tags_stub( string $text ): string {
	return strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test stub.
}
