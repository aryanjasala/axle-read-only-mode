<?php
/**
 * Blocks changes made through wp-admin and admin-ajax.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Guards;

use AryanX\Axle\ReadOnlyMode\Admin\NetworkPage;
use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;
use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Scopes;
use AryanX\Axle\ReadOnlyMode\Service;
use AryanX\Axle\ReadOnlyMode\Waiting;

defined( 'ABSPATH' ) || exit;

/**
 * In wp-admin every change is a POST or a link carrying a nonce, so those
 * are blocked while reading screens and opening the editor still work.
 * A list table's own search and filter form also carries a nonce, but only
 * asks for another view, so it passes.
 * Admin-ajax is blocked unless the action is known to be read-only.
 */
final class AdminGuard implements Service {

	/**
	 * Admin-ajax actions that only read data, or only save personal screen
	 * preferences, and keep working during a freeze. Not logged.
	 */
	public const READ_ONLY_AJAX = array(
		'heartbeat',
		'wp-remove-post-lock',
		'rest-nonce',
		'query-attachments',
		'get-attachment',
		'wp-link-ajax',
		'ajax-tag-search',
		'menu-quick-search',
		'menu-get-metabox',
		'fetch-list',
		'get-revision-diffs',
		'get-community-events',
		'dashboard-widgets',
		'closed-postboxes',
		'hidden-columns',
		'meta-box-order',
		'logged-in',
		'parse-embed',
		'parse-media-shortcode',
		'query-themes',
		'wp-compression-test',
		'health-check-site-status-result',
		'health-check-get-sizes',
		'axle_read_only_mode_check',
		// Live search and product filters that visitors use on the front end.
		'searchwp_live_search',
		'relevanssi_live_search',
		'ajaxsearchlite_search',
		'jet_smart_filters',
		'woof_draw_products',
	);

	/**
	 * Admin screens that change something just by opening them.
	 */
	private const WRITING_SCREENS = array( 'post-new.php', 'upgrade.php' );

	/**
	 * Fields that make a list table's GET form change something instead of
	 * showing another view: Empty Trash and Empty Spam, Change role,
	 * attaching and detaching media, and Bulk edit.
	 */
	private const LIST_ACTION_FIELDS = array( 'delete_all', 'delete_all2', 'changeit', 'changeit2', 'found_post_id', 'parent_post_id', 'bulk_edit' );

	/**
	 * Stops requests.
	 *
	 * @var Blocker
	 */
	private Blocker $blocker;

	/**
	 * Sets up the guard.
	 *
	 * @param Blocker $blocker Stops requests.
	 */
	public function __construct( Blocker $blocker ) {
		$this->blocker = $blocker;
	}

	/**
	 * Runs before any admin screen or ajax handler.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'guard' ), 0 );
	}

	/**
	 * Blocks the request if it would change something.
	 */
	public function guard(): void {
		if ( $this->blocker->state()->can_bypass() ) {
			return;
		}

		// Nothing is processed: the request is only looked at, to decide whether to block it.
		$action = Request::field_key( 'action' );

		if ( wp_doing_ajax() ) {
			$this->guard_ajax( $action );
			return;
		}

		global $pagenow;

		// Visitors posting forms through admin-post.php follow the "visitor submissions" setting.
		if ( ! is_user_logged_in() && ! $this->blocker->state()->get( 'visitors' ) ) {
			return;
		}

		// The freeze's own controls must keep working, or nobody could unfreeze.
		if ( 'admin-post.php' === $pagenow && ToolsPage::ACTION === $action ) {
			return;
		}
		// So must the preview of held submissions from another server, which writes nothing.
		if ( 'tools.php' === $pagenow && ToolsPage::ACTION === $action && ToolsPage::is_carry_preview() ) {
			return;
		}
		// Asking to be emailed when the freeze ends changes nothing but that person's own wait.
		if ( 'admin-post.php' === $pagenow && Waiting::ACTION === $action ) {
			return;
		}
		if ( 'edit.php' === $pagenow && is_network_admin() && NetworkPage::ACTION === $action ) {
			return;
		}

		if ( $this->writes( (string) $pagenow ) ) {
			$area = Scopes::admin_area(
				(string) $pagenow,
				$action,
				Request::field_key( 'page' ),
				is_network_admin(),
				'POST' === Blocker::method() && Request::has_field( 'option_page' )
			);

			// A freeze that does not cover this area leaves the request alone, and does not log it.
			if ( $this->blocker->state()->freezes( $area ) ) {
				$this->blocker->stop( Blocker::method() . ' ' . Blocker::uri(), 'admin', $area );
			}
		}
	}

	/**
	 * Whether a wp-admin request would change something: a POST, a link or
	 * form carrying a nonce, or a screen that writes when opened.
	 *
	 * @param string $pagenow Admin file, such as edit.php.
	 * @return bool
	 */
	private function writes( string $pagenow ): bool {
		if ( 'POST' === Blocker::method() || in_array( $pagenow, $this->writing_screens(), true ) ) {
			return true;
		}

		return ( Request::has( '_wpnonce' ) || Request::has( '_ajax_nonce' ) ) && ! $this->is_list_view( $pagenow );
	}

	/**
	 * Whether a GET request carrying a nonce is a list table asking for
	 * another view: a search, a filter, a sort order or a page.
	 *
	 * List tables print their bulk nonce inside that form, so it arrives with
	 * `_wpnonce` and `_wp_http_referer`, and with the bulk action menus left
	 * at "Bulk actions". Links that change something carry the nonce without
	 * the referer field. Forms that change something choose a bulk action or
	 * press a button such as Empty Trash.
	 *
	 * The Media list form also holds the Attach dialog, whose post search
	 * sends `_ajax_nonce` with `ps` and `affected`. WordPress removes only
	 * `_wpnonce` and `_wp_http_referer` when it redirects after a search, so
	 * those three stay in the address of every Media list view that follows.
	 *
	 * @param string $pagenow Admin file, such as edit.php.
	 * @return bool
	 */
	private function is_list_view( string $pagenow ): bool {
		$view = 'GET' === Blocker::method()
			&& ( ! Request::has( '_wpnonce' ) || Request::has( '_wp_http_referer' ) )
			&& ( ! Request::has( '_ajax_nonce' ) || ( Request::has( 'ps' ) && Request::has( 'affected' ) ) )
			&& self::no_bulk_action( 'action' )
			&& self::no_bulk_action( 'action2' )
			&& array() === array_filter( $this->list_action_fields(), array( Request::class, 'has' ) );

		/**
		 * Filters whether a GET request carrying a nonce only asks a list for another view, so a freeze lets it through.
		 *
		 * Such requests are not logged. Return false to refuse one, or true for
		 * a plugin's own read-only GET form that a freeze refuses.
		 *
		 * @param bool   $view    Whether it is a list table's own search, filter, sort or page form, with no bulk action chosen and no button that acts.
		 * @param string $pagenow Admin file, such as edit.php.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_list_view', $view, $pagenow );
	}

	/**
	 * Whether a bulk action menu was left at "Bulk actions" (-1), left empty, or is not there.
	 *
	 * @param string $key action or action2.
	 * @return bool
	 */
	private static function no_bulk_action( string $key ): bool {
		return ! Request::has( $key ) || ( Request::has_text( $key ) && in_array( Request::text( $key ), array( '', '-1' ), true ) );
	}

	/**
	 * Fields that make a list table's GET form change something.
	 *
	 * @return string[]
	 */
	private function list_action_fields(): array {
		/**
		 * Filters the fields that make a list table's GET form change something, so a freeze refuses it.
		 *
		 * @param string[] $fields Field names. Default the Empty Trash and Empty Spam buttons (delete_all, delete_all2), Change role (changeit, changeit2), attaching and detaching media (found_post_id, parent_post_id) and Bulk edit (bulk_edit).
		 */
		return array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_list_action_fields', self::LIST_ACTION_FIELDS ) );
	}

	/**
	 * Admin screens that are blocked even when only opened, because opening them writes.
	 *
	 * @return string[]
	 */
	private function writing_screens(): array {
		/**
		 * Filters the admin screens blocked during a freeze even when only opened.
		 *
		 * @param string[] $screens File names. Default post-new.php (it saves an auto-draft) and upgrade.php.
		 */
		return array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_writing_screens', self::WRITING_SCREENS ) );
	}

	/**
	 * Allows read-only ajax actions and blocks the rest.
	 *
	 * @param string $action Ajax action.
	 */
	private function guard_ajax( string $action ): void {
		if ( ! is_user_logged_in() && ! $this->blocker->state()->get( 'visitors' ) ) {
			return;
		}

		$area = Scopes::ajax_area( $action );
		if ( ! $this->blocker->state()->freezes( $area ) ) {
			return;
		}

		$custom = $this->blocker->state()->allow_list()->ajax_actions();

		/**
		 * Filters the admin-ajax actions that keep working during a freeze.
		 *
		 * Includes the actions on the allow-list in the settings, so code can
		 * add to the list or take one off it.
		 *
		 * @param string[] $actions Read-only ajax actions, and the ones on the allow-list.
		 */
		$allowed = (array) apply_filters( 'axle_read_only_mode_allowed_ajax_actions', array_merge( self::READ_ONLY_AJAX, $custom ) );

		if ( in_array( $action, $allowed, true ) ) {
			if ( 'heartbeat' === $action ) {
				// Heartbeat stays on so editors learn about the freeze, but must not autosave.
				remove_filter( 'heartbeat_received', 'heartbeat_autosave', 500 );
			}

			// The read-only list is not an exception, so it is not logged.
			if ( ! in_array( $action, self::READ_ONLY_AJAX, true ) ) {
				$this->blocker->record_allowed( 'admin-ajax ' . $action, 'ajax', in_array( $action, $custom, true ) ? 'settings' : 'code', $area );
			}
			return;
		}

		$this->blocker->stop( 'admin-ajax ' . $action, 'ajax', $area );
	}
}
