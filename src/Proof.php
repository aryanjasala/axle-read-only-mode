<?php
/**
 * Freeze proof: what changed on the site while it was frozen.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * Takes a cheap fingerprint of the site when a freeze starts (the highest ID
 * and the row count of posts, comments, users and WooCommerce orders) and
 * compares it with the site when the freeze ends. A site frozen to clone, back
 * up or deploy can then show "nothing changed", or list what did and which part
 * of the freeze let it through.
 *
 * Only primary keys and row counts are read at the start. The end adds one
 * range count on the ID and one on the modified time of posts and orders. Meta
 * and options are never scanned, so a very large wp_postmeta costs nothing.
 * Only numbers are stored: no titles, names or content.
 */
final class Proof implements Service {

	public const CURRENT = 'axle_read_only_mode_proof';
	public const OPTION  = 'axle_read_only_mode_proofs';

	private const AREAS = array( 'posts', 'comments', 'users', 'orders' );

	/**
	 * Past freezes' results, for the allowed-through tally.
	 *
	 * @var BlockedLog
	 */
	private BlockedLog $log;

	/**
	 * Reads the fingerprint. Replaced in tests.
	 *
	 * @var callable|null
	 */
	private $reader;

	/**
	 * Sets up the service.
	 *
	 * @param BlockedLog    $log    What the freeze let through.
	 * @param callable|null $reader Reads the site: `fn( ?array $before, int $since ): array`. Default: the database.
	 */
	public function __construct( BlockedLog $log, ?callable $reader = null ) {
		$this->log    = $log;
		$this->reader = $reader;
	}

	/**
	 * Listens for the start and the end of a freeze.
	 */
	public function register(): void {
		add_action( 'axle_read_only_mode_started', array( $this, 'on_started' ), 20 );
		add_action( 'axle_read_only_mode_scheduled_started', array( $this, 'on_scheduled_started' ), 20 );
		add_action( 'axle_read_only_mode_ended', array( $this, 'on_ended' ), 5 );
	}

	/**
	 * Whether freeze proof is on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether the site is fingerprinted when a freeze starts and compared when it ends.
		 *
		 * Turn it off on a site where even a count of posts, comments and users is too slow.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'axle_read_only_mode_proof_enabled', true );
	}

	/**
	 * Takes the fingerprint when a freeze starts. A freeze set for later waits for its real start.
	 *
	 * @param mixed $state The freeze.
	 */
	public function on_started( $state ): void {
		if ( is_array( $state ) && empty( $state['announce'] ) ) {
			$this->begin( $state );
		}
	}

	/**
	 * Takes the fingerprint when a freeze set for later begins.
	 *
	 * @param mixed $state The freeze.
	 */
	public function on_scheduled_started( $state ): void {
		if ( is_array( $state ) ) {
			$this->begin( $state );
		}
	}

	/**
	 * Saves the fingerprint of the site for this freeze.
	 *
	 * @param array $state The freeze.
	 */
	private function begin( array $state ): void {
		$start = (int) ( $state['start'] ?? 0 );
		if ( $start < 1 || $start > time() + 5 || ! self::enabled() ) {
			return;
		}

		// The same freeze, carried on or extended: keep the first fingerprint.
		$current = get_option( self::CURRENT, array() );
		if ( is_array( $current ) && (int) ( $current['start'] ?? 0 ) === $start ) {
			return;
		}

		update_option(
			self::CURRENT,
			array(
				'start'  => $start,
				'taken'  => time(),
				'before' => $this->read( null, 0 ),
			),
			false
		);
	}

	/**
	 * Compares the site with the fingerprint when the freeze ends, and keeps the result.
	 *
	 * @param mixed $state The freeze that ended.
	 */
	public function on_ended( $state ): void {
		$state   = is_array( $state ) ? $state : array();
		$current = get_option( self::CURRENT, array() );
		if ( ! is_array( $current ) || empty( $current['before'] ) || (int) ( $current['start'] ?? 0 ) !== (int) ( $state['start'] ?? 0 ) ) {
			return;
		}

		delete_option( self::CURRENT );
		$result = $this->compare( (array) $current['before'], $this->read( (array) $current['before'], (int) $current['taken'] ), (int) $current['start'] );

		/**
		 * Filters how many past results freeze proof keeps. Default: the same as the history, 10.
		 *
		 * @param int $size At least 1.
		 */
		$size   = max( 1, (int) apply_filters( 'axle_read_only_mode_proof_size', (int) apply_filters( 'axle_read_only_mode_history_size', 10 ) ) );
		$proofs = array( $result );
		foreach ( self::all() as $earlier ) {
			if ( (int) $earlier['start'] !== $result['start'] ) {
				$proofs[] = $earlier;
			}
		}
		$proofs = array_slice( $proofs, 0, $size );
		update_option( self::OPTION, $proofs, false );

		/**
		 * Fires when a freeze ends and what changed during it has been worked out.
		 *
		 * @param array $result start, end, clean, changes (area => added, removed, changed), allowed (via => count) and blocked.
		 * @param array $state  The freeze that ended.
		 */
		do_action( 'axle_read_only_mode_proof_ready', $result, $state );
	}

	/**
	 * Saved results, newest first.
	 *
	 * @return array[]
	 */
	public static function all(): array {
		$proofs = get_option( self::OPTION, array() );

		return is_array( $proofs ) ? array_values( array_filter( $proofs, 'is_array' ) ) : array();
	}

	/**
	 * The result for one freeze.
	 *
	 * @param int $start Start of the freeze.
	 * @return array|null Null when there is none.
	 */
	public static function for_freeze( int $start ): ?array {
		foreach ( self::all() as $result ) {
			if ( (int) ( $result['start'] ?? 0 ) === $start ) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * Works out what changed between two fingerprints.
	 *
	 * @param array $before Fingerprint at the start.
	 * @param array $after  Fingerprint at the end, with `added` and `changed` counted against the start.
	 * @param int   $start  Start of the freeze.
	 * @return array
	 */
	public function compare( array $before, array $after, int $start ): array {
		$changes = array();
		foreach ( self::AREAS as $area ) {
			if ( ! isset( $before[ $area ], $after[ $area ] ) ) {
				continue;
			}

			$added   = max( 0, (int) ( $after[ $area ]['added'] ?? 0 ) );
			$removed = max( 0, (int) $before[ $area ]['count'] + $added - (int) $after[ $area ]['count'] );
			$changed = max( 0, (int) ( $after[ $area ]['changed'] ?? 0 ) );
			if ( $added || $removed || $changed ) {
				$changes[ $area ] = array(
					'added'   => $added,
					'removed' => $removed,
					'changed' => $changed,
				);
			}
		}

		$allowed = array();
		foreach ( $this->log->all( $start ) as $entry ) {
			if ( ! empty( $entry['allowed'] ) ) {
				$via             = (string) ( $entry['via'] ?? 'settings' );
				$allowed[ $via ] = ( $allowed[ $via ] ?? 0 ) + 1;
			}
		}

		return array(
			'start'   => $start,
			'end'     => time(),
			'clean'   => ! $changes,
			'changes' => $changes,
			'allowed' => $allowed,
			'blocked' => $this->log->count( $start ),
		);
	}

	/**
	 * One sentence for what changed.
	 *
	 * @param array $result A saved result.
	 * @return string
	 */
	public static function sentence( array $result ): string {
		if ( ! empty( $result['clean'] ) ) {
			return __( 'Nothing changed.', 'axle-read-only-mode' );
		}

		$labels = array(
			'posts'    => array(
				/* translators: %d: number of posts. */
				'added'   => _n_noop( '%d new post or page', '%d new posts and pages', 'axle-read-only-mode' ),
				/* translators: %d: number of posts. */
				'removed' => _n_noop( '%d post or page deleted', '%d posts and pages deleted', 'axle-read-only-mode' ),
				/* translators: %d: number of posts. */
				'changed' => _n_noop( '%d post or page edited', '%d posts and pages edited', 'axle-read-only-mode' ),
			),
			'comments' => array(
				/* translators: %d: number of comments. */
				'added'   => _n_noop( '%d new comment', '%d new comments', 'axle-read-only-mode' ),
				/* translators: %d: number of comments. */
				'removed' => _n_noop( '%d comment deleted', '%d comments deleted', 'axle-read-only-mode' ),
			),
			'users'    => array(
				/* translators: %d: number of users. */
				'added'   => _n_noop( '%d new user', '%d new users', 'axle-read-only-mode' ),
				/* translators: %d: number of users. */
				'removed' => _n_noop( '%d user deleted', '%d users deleted', 'axle-read-only-mode' ),
			),
			'orders'   => array(
				/* translators: %d: number of orders. */
				'added'   => _n_noop( '%d new order', '%d new orders', 'axle-read-only-mode' ),
				/* translators: %d: number of orders. */
				'removed' => _n_noop( '%d order deleted', '%d orders deleted', 'axle-read-only-mode' ),
				/* translators: %d: number of orders. */
				'changed' => _n_noop( '%d order updated', '%d orders updated', 'axle-read-only-mode' ),
			),
		);

		$parts = array();
		foreach ( (array) ( $result['changes'] ?? array() ) as $area => $counts ) {
			foreach ( (array) $counts as $kind => $number ) {
				if ( (int) $number > 0 && isset( $labels[ $area ][ $kind ] ) ) {
					$parts[] = sprintf( translate_nooped_plural( $labels[ $area ][ $kind ], (int) $number, 'axle-read-only-mode' ), (int) $number );
				}
			}
		}

		return implode( ', ', $parts ) . '.';
	}

	/**
	 * One sentence for what let changes through.
	 *
	 * @param array $result A saved result.
	 * @return string
	 */
	public static function allowed_sentence( array $result ): string {
		$allowed = (array) ( $result['allowed'] ?? array() );
		if ( ! $allowed ) {
			return empty( $result['clean'] ) ? __( 'Nothing was let through by the freeze, so these came from code that writes around it, or from someone it left out.', 'axle-read-only-mode' ) : '';
		}

		$labels = array(
			'settings' => __( 'the allow-list', 'axle-read-only-mode' ),
			'code'     => __( 'code', 'axle-read-only-mode' ),
			'payment'  => __( 'shoppers already paying', 'axle-read-only-mode' ),
		);
		$parts  = array();
		foreach ( $allowed as $via => $number ) {
			$parts[] = sprintf( '%1$s (%2$d)', $labels[ $via ] ?? (string) $via, (int) $number );
		}

		/* translators: %s: where requests were let through, such as "the allow-list (3), shoppers already paying (1)". */
		return sprintf( __( 'Let through by: %s.', 'axle-read-only-mode' ), implode( ', ', $parts ) );
	}

	/**
	 * Reads the fingerprint.
	 *
	 * @param array|null $before Fingerprint at the start, null when taking it.
	 * @param int        $since  Time the first fingerprint was taken, 0 when taking it.
	 * @return array area => max, count and, against a start, added and changed.
	 */
	private function read( ?array $before, int $since ): array {
		if ( null !== $this->reader ) {
			return (array) call_user_func( $this->reader, $before, $since );
		}

		return self::read_database( $before, $since );
	}

	/**
	 * Reads the database with indexed lookups and row counts.
	 *
	 * @param array|null $before Fingerprint at the start, null when taking it.
	 * @param int        $since  Time the first fingerprint was taken, 0 when taking it.
	 * @return array
	 */
	private static function read_database( ?array $before, int $since ): array {
		global $wpdb;

		/**
		 * Filters whether the end of a freeze counts the posts and orders edited during it.
		 *
		 * That is one scan of the modified time. Turn it off on a site with millions of posts.
		 *
		 * @param bool $scan Default true.
		 */
		$scan  = (bool) apply_filters( 'axle_read_only_mode_proof_scan_modified', true );
		$since = gmdate( 'Y-m-d H:i:s', $since );

		/**
		 * Filters the comment types freeze proof ignores: logs other plugins write all the time.
		 *
		 * @param string[] $types Default action_log, order_note and webhook_delivery.
		 */
		$ignored = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_proof_ignored_comment_types', array( 'action_log', 'order_note', 'webhook_delivery' ) ) ) ) );
		$marks   = implode( ', ', array_fill( 0, count( $ignored ), '%s' ) );

		$posts_where    = "post_status <> 'auto-draft' AND post_type <> 'revision'";
		$comments_where = $wpdb->prepare( "comment_type NOT IN ( {$marks} )", $ignored ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The placeholders are built from the count of the list.

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Table names and fixed conditions only, counts and IDs, read twice per freeze.
		$tables = array(
			'posts'    => array( $wpdb->posts, 'ID', $posts_where, 'post_modified_gmt' ),
			'comments' => array( $wpdb->comments, 'comment_ID', $comments_where, '' ),
			'users'    => array( $wpdb->users, 'ID', '1=1', '' ),
		);

		$orders = $wpdb->prefix . 'wc_orders';
		if ( $orders === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders ) ) ) ) {
			$tables['orders'] = array( $orders, 'id', "type = 'shop_order'", 'date_updated_gmt' );
		}

		$fingerprint = array();
		foreach ( $tables as $area => $table ) {
			list( $name, $key, $where, $modified ) = $table;

			$row = $wpdb->get_row( "SELECT MAX( {$key} ) AS top, COUNT(*) AS total FROM {$name} WHERE {$where}", ARRAY_A );
			$top = (int) ( $row['top'] ?? 0 );

			$fingerprint[ $area ] = array(
				'max'   => $top,
				'count' => (int) ( $row['total'] ?? 0 ),
			);

			if ( null === $before || ! isset( $before[ $area ] ) ) {
				continue;
			}

			$was                           = (int) $before[ $area ]['max'];
			$fingerprint[ $area ]['added'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$name} WHERE {$key} > %d AND {$where}", $was ) );
			if ( $scan && '' !== $modified ) {
				$fingerprint[ $area ]['changed'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$name} WHERE {$key} <= %d AND {$modified} >= %s AND {$where}", $was, $since ) );
			}
		}
		// phpcs:enable

		return $fingerprint;
	}
}
