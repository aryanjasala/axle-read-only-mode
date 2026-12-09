<?php
/**
 * Tests for the wp-admin guard: which screen requests a freeze refuses.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Guards\AdminGuard;
use AryanX\Axle\ReadOnlyMode\Guards\Blocker;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class AdminGuardTest extends TestCase {

	/**
	 * What a core list table's own form sends with every search, filter or page change.
	 */
	private const LIST_FORM = array(
		'_wpnonce'         => 'a1b2c3d4e5',
		'_wp_http_referer' => '/wp-admin/edit.php',
		'action'           => '-1',
		'action2'          => '-1',
	);

	/**
	 * What the Attach dialog inside the Media list form adds to it.
	 */
	private const ATTACH_DIALOG = array(
		'affected'    => '',
		'_ajax_nonce' => 'f6e5d4c3b2',
		'ps'          => '',
	);

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'is_network_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_date' )->justReturn( '14:30' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'get_user_by' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'stopped' );
			}
		);
		$this->options['time_format'] = 'H:i';
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + 600,
			'area'   => 'all',
		);
	}

	protected function tearDown(): void {
		$_GET     = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $GLOBALS['pagenow'] );
		parent::tearDown();
	}

	/**
	 * Runs the guard on a request to an admin file.
	 *
	 * @param string $pagenow Admin file, such as edit.php.
	 * @param array  $args    Query arguments, or the posted form for a POST.
	 * @param string $method  Request method.
	 * @return bool Whether the request was stopped.
	 */
	private function stopped( string $pagenow, array $args, string $method = 'GET' ): bool {
		$GLOBALS['pagenow']        = $pagenow;
		$_GET                      = 'GET' === $method ? $args : array();
		$_REQUEST                  = $args;
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/wp-admin/' . $pagenow . ( 'GET' === $method && $args ? '?' . http_build_query( $args ) : '' );

		try {
			( new AdminGuard( new Blocker( new State(), new BlockedLog( new History() ) ) ) )->guard();
		} catch ( \RuntimeException $stopped ) {
			return true;
		}

		return false;
	}

	/**
	 * Searches, filters, sort orders and pages of core and plugin list tables.
	 *
	 * @return array<string, array{string, array}>
	 */
	public function list_views(): array {
		return array(
			'search posts'               => array( 'edit.php', array( 's' => 'migration', 'post_status' => 'all', 'post_type' => 'post', 'm' => '0', 'cat' => '0', 'paged' => '1' ) + self::LIST_FORM ),
			'filter posts by category'   => array( 'edit.php', array( 'm' => '202611', 'cat' => '3', 'filter_action' => 'Filter', 'post_status' => 'all', 'post_type' => 'post' ) + self::LIST_FORM ),
			'go to a page of posts'      => array( 'edit.php', array( 'paged' => '4', 'orderby' => 'title', 'order' => 'asc' ) + self::LIST_FORM ),
			'search with rows ticked'    => array( 'edit.php', array( 's' => 'draft', 'post' => array( '12', '13' ) ) + self::LIST_FORM ),
			'filter media'               => array( 'upload.php', array( 'mode' => 'list', 'attachment-filter' => 'post_mime_type:image', 'm' => '0', 'filter_action' => 'Filter', 's' => '' ) + self::LIST_FORM + self::ATTACH_DIALOG ),
			'media after the redirect'   => array( 'upload.php', array( 'mode' => 'list', 'attachment-filter' => 'post_mime_type:image', 'action' => '-1', 'paged' => '2', 'action2' => '-1' ) + self::ATTACH_DIALOG ),
			'search comments'            => array( 'edit-comments.php', array( 'comment_status' => 'all', 's' => 'spam words', 'pagegen_timestamp' => '2026-12-09 10:00:00', '_total' => '40', '_per_page' => '20', '_page' => '1' ) + self::LIST_FORM ),
			'search users'               => array( 'users.php', array( 's' => 'sam', 'new_role' => '', 'new_role2' => '', 'paged' => '1' ) + self::LIST_FORM ),
			'filter a plugin list'       => array( 'admin.php', array( 'page' => 'wc-orders', 'status' => 'wc-processing', '_customer_user' => '7', 'm' => '0', 'filter_action' => 'Filter' ) + self::LIST_FORM ),
			'a list with no bulk select' => array( 'admin.php', array( 'page' => 'acme-log', 's' => 'error', '_wpnonce' => 'a1b2c3d4e5', '_wp_http_referer' => '/wp-admin/admin.php?page=acme-log' ) ),
			'empty bulk select'          => array( 'edit.php', array( 's' => 'x', 'action' => '', 'action2' => '' ) + self::LIST_FORM ),
		);
	}

	/**
	 * Requests that change something, even though they are GET.
	 *
	 * @return array<string, array{string, array}>
	 */
	public function writes(): array {
		return array(
			'trash link'                    => array( 'post.php', array( 'post' => '12', 'action' => 'trash', '_wpnonce' => 'a1b2c3d4e5' ) ),
			'approve comment link'          => array( 'comment.php', array( 'c' => '4', 'action' => 'approvecomment', '_wpnonce' => 'a1b2c3d4e5' ) ),
			'undo trash link'               => array( 'edit.php', array( 'post_type' => 'post', 'doaction' => 'undo', 'action' => 'untrash', 'ids' => '12', '_wpnonce' => 'a1b2c3d4e5' ) ),
			'bulk trash through the form'   => array( 'edit.php', array_merge( self::LIST_FORM, array( 'action' => 'trash', 'post' => array( '12' ) ) ) ),
			'bulk action in the bottom bar' => array( 'edit.php', array_merge( self::LIST_FORM, array( 'action2' => 'delete', 'post' => array( '12' ) ) ) ),
			'bulk action as an array'       => array( 'edit.php', array_merge( self::LIST_FORM, array( 'action' => array( 'trash' ) ) ) ),
			'empty trash button'            => array( 'edit.php', array( 'post_status' => 'trash', 'delete_all' => 'Empty Trash' ) + self::LIST_FORM ),
			'empty spam button'             => array( 'edit-comments.php', array( 'comment_status' => 'spam', 'delete_all2' => 'Empty Spam' ) + self::LIST_FORM ),
			'change role button'            => array( 'users.php', array( 'new_role' => 'editor', 'changeit' => 'Change', 'users' => array( '3' ) ) + self::LIST_FORM ),
			'attach media'                  => array( 'upload.php', array( 'found_post_id' => '8', 'media' => array( '4' ), 'find-posts-submit' => 'Select' ) + self::LIST_FORM + self::ATTACH_DIALOG ),
			'bulk delete media'             => array( 'upload.php', array_merge( self::LIST_FORM + self::ATTACH_DIALOG, array( 'action' => 'delete', 'media' => array( '4' ) ) ) ),
			'detach media link'             => array( 'upload.php', array( 'parent_post_id' => '8', 'media' => array( '4' ), '_wpnonce' => 'a1b2c3d4e5' ) ),
			'plugin link with no action'    => array( 'admin.php', array( 'page' => 'acme', 'delete' => '7', '_wpnonce' => 'a1b2c3d4e5' ) ),
			'ajax nonce on a screen'        => array( 'admin.php', array( 'page' => 'acme', '_ajax_nonce' => 'a1b2c3d4e5' ) ),
			'ajax nonce in a list form'     => array( 'admin.php', array( 'page' => 'acme', '_ajax_nonce' => 'f6e5d4c3b2' ) + self::LIST_FORM ),
			'new post screen'               => array( 'post-new.php', array() ),
		);
	}

	/**
	 * @dataProvider list_views
	 *
	 * @param string $pagenow Admin file.
	 * @param array  $args    Query arguments.
	 */
	public function test_searching_filtering_and_paging_a_list_works_during_a_freeze_and_is_not_logged( string $pagenow, array $args ): void {
		Actions\expectDone( 'axle_read_only_mode_blocked' )->never();
		Actions\expectDone( 'axle_read_only_mode_allowed' )->never();

		$this->assertFalse( $this->stopped( $pagenow, $args ) );
		$this->assertArrayNotHasKey( BlockedLog::OPTION, $this->options, 'Neither blocked nor allowed: it only reads.' );
	}

	/**
	 * @dataProvider writes
	 *
	 * @param string $pagenow Admin file.
	 * @param array  $args    Query arguments.
	 */
	public function test_get_requests_that_change_something_are_still_refused_and_logged( string $pagenow, array $args ): void {
		Actions\expectDone( 'axle_read_only_mode_blocked' )->once();

		$this->assertTrue( $this->stopped( $pagenow, $args ) );
		$this->assertCount( 1, $this->options[ BlockedLog::OPTION ] );
		$this->assertSame( 'GET /wp-admin/' . $pagenow, $this->options[ BlockedLog::OPTION ][0]['where'] );
	}

	public function test_the_same_list_form_sent_as_a_post_is_still_refused(): void {
		$this->assertTrue( $this->stopped( 'edit.php', array( 's' => 'migration', 'post_type' => 'post' ) + self::LIST_FORM, 'POST' ) );
	}

	public function test_each_scope_lets_list_searches_through_and_refuses_what_it_covers(): void {
		$trash = array( 'post' => '12', 'action' => 'trash', '_wpnonce' => 'a1b2c3d4e5' );

		$this->options[ State::OPTION ]['area'] = 'code';
		$this->assertFalse( $this->stopped( 'users.php', array( 's' => 'sam' ) + self::LIST_FORM ), 'Users is settings and code, and a search only reads.' );
		$this->assertTrue( $this->stopped( 'users.php', array( 'new_role' => 'editor', 'changeit' => 'Change', 'users' => array( '3' ) ) + self::LIST_FORM ) );
		$this->assertFalse( $this->stopped( 'post.php', $trash ), 'A settings and code freeze lets content through.' );

		$this->options[ State::OPTION ]['area'] = 'content';
		$this->assertFalse( $this->stopped( 'edit.php', array( 's' => 'migration' ) + self::LIST_FORM ) );
		$this->assertTrue( $this->stopped( 'post.php', $trash ) );

		$this->assertCount( 2, $this->options[ BlockedLog::OPTION ], 'Only the change of role and the trash link are logged.' );
	}

	public function test_code_can_name_another_button_that_acts(): void {
		Filters\expectApplied( 'axle_read_only_mode_list_action_fields' )->andReturnUsing(
			static function ( array $fields ) {
				$fields[] = 'acme_purge';

				return $fields;
			}
		);

		$this->assertTrue( $this->stopped( 'admin.php', array( 'page' => 'acme-log', 'acme_purge' => 'Purge' ) + self::LIST_FORM ) );
		$this->assertFalse( $this->stopped( 'admin.php', array( 'page' => 'acme-log', 's' => 'error' ) + self::LIST_FORM ) );
	}

	public function test_code_has_the_last_word_on_one_request(): void {
		Filters\expectApplied( 'axle_read_only_mode_list_view' )->twice()->andReturnUsing(
			static function ( bool $view, string $pagenow ) {
				$page = 'admin.php' === $pagenow && isset( $_GET['page'] ) ? $_GET['page'] : '';

				// Refuse searches of one plugin's list, and let another plugin's own GET form through.
				return 'acme-report' === $page || ( $view && 'acme-log' !== $page );
			}
		);

		$this->assertTrue( $this->stopped( 'admin.php', array( 'page' => 'acme-log', 's' => 'error' ) + self::LIST_FORM ) );
		$this->assertFalse( $this->stopped( 'admin.php', array( 'page' => 'acme-report', 'year' => '2026', '_wpnonce' => 'a1b2c3d4e5' ) ) );
	}
}
