<?php
/**
 * How many requests a freeze blocked and let through.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * The log keeps a few rows per freeze. This keeps the real numbers: one
 * whole number for what was blocked and one for what was let through.
 *
 * The numbers belong to one freeze, named by the same `since` value the log
 * is read with: 0 for the site's own freeze (both start again when it starts),
 * or the start of the network freeze that covers the site.
 *
 * Without a persistent object cache, each request adds one in a single
 * UPDATE, so requests that arrive together never lose a count. With one, the
 * counting happens in the cache and the options get the total at most once a
 * minute, and whoever reads adds what is still waiting in the cache.
 */
final class Tally {

	public const SINCE   = 'axle_read_only_mode_tally_since';
	public const BLOCKED = 'axle_read_only_mode_tally_blocked';
	public const ALLOWED = 'axle_read_only_mode_tally_allowed';

	/**
	 * Object cache group. Global, with the site ID in each key, so the network
	 * screen can read what another site still has waiting.
	 */
	private const GROUP = 'axle_read_only_mode_tally';

	/**
	 * Option that holds each kind of count.
	 */
	private const OPTIONS = array(
		'blocked' => self::BLOCKED,
		'allowed' => self::ALLOWED,
	);

	/**
	 * Adds one request.
	 *
	 * @param string $kind  blocked or allowed.
	 * @param int    $since The freeze it belongs to: 0 for the site's own, or the network freeze's start.
	 */
	public function add( string $kind, int $since = 0 ): void {
		if ( ! isset( self::OPTIONS[ $kind ] ) ) {
			return;
		}

		if ( $this->since() !== $since ) {
			$this->reset( $since );
		}

		if ( ! wp_using_ext_object_cache() ) {
			$this->write( $kind, 1 );
			return;
		}

		wp_cache_add_global_groups( self::GROUP );
		$key = self::key( $kind );
		wp_cache_add( $key, 0, self::GROUP );
		wp_cache_incr( $key, 1, self::GROUP );

		// One request a minute moves the cached count into the option.
		if ( time() - (int) wp_cache_get( self::key( 'flushed' ), self::GROUP ) >= self::flush_seconds() ) {
			$this->flush();
		}
	}

	/**
	 * The count of one kind, for a freeze.
	 *
	 * @param string $kind    blocked or allowed.
	 * @param int    $since   The freeze: 0 for the site's own, or the network freeze's start.
	 * @param int    $site_id Site to read, 0 for the current one.
	 * @return int|null Null when nothing was counted for that freeze, for example a log written before counts existed.
	 */
	public function get( string $kind, int $since = 0, int $site_id = 0 ): ?int {
		if ( ! isset( self::OPTIONS[ $kind ] ) ) {
			return null;
		}

		$other = $site_id && is_multisite() && get_current_blog_id() !== $site_id;
		$saved = $other ? get_blog_option( $site_id, self::SINCE, null ) : get_option( self::SINCE, null );
		if ( null === $saved || (int) $saved !== $since ) {
			return null;
		}

		$count = (int) ( $other ? get_blog_option( $site_id, self::OPTIONS[ $kind ], 0 ) : get_option( self::OPTIONS[ $kind ], 0 ) );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add_global_groups( self::GROUP );
			$count += (int) wp_cache_get( self::key( $kind, $site_id ), self::GROUP );
		}

		return $count;
	}

	/**
	 * Starts again from nothing, for a new freeze.
	 */
	public function clear(): void {
		delete_option( self::SINCE );
		$this->forget_cached();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Moves what the cache counted into the options.
	 */
	public function flush(): void {
		if ( ! wp_using_ext_object_cache() ) {
			return;
		}

		wp_cache_add_global_groups( self::GROUP );

		// Only one request moves the counts at a time, so none is written twice.
		if ( ! wp_cache_add( self::key( 'flushing' ), 1, self::GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		foreach ( array_keys( self::OPTIONS ) as $kind ) {
			$waiting = (int) wp_cache_get( self::key( $kind ), self::GROUP );
			if ( $waiting > 0 ) {
				wp_cache_decr( self::key( $kind ), $waiting, self::GROUP );
				$this->write( $kind, $waiting );
			}
		}

		wp_cache_set( self::key( 'flushed' ), time(), self::GROUP );
		wp_cache_delete( self::key( 'flushing' ), self::GROUP );
	}

	/**
	 * Seconds between two writes of the cached counts.
	 *
	 * @return int
	 */
	public static function flush_seconds(): int {
		/**
		 * Filters how often counts kept in a persistent object cache are written to the database.
		 *
		 * Only used with a persistent object cache. Without one, each blocked or
		 * allowed request adds one to the count in the database straight away.
		 *
		 * @param int $seconds Default 60. At least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_read_only_mode_tally_flush_seconds', MINUTE_IN_SECONDS ) );
	}

	/**
	 * The freeze the saved counts belong to, or -1 when none is saved.
	 *
	 * @return int
	 */
	private function since(): int {
		$saved = get_option( self::SINCE, null );

		return null === $saved ? -1 : (int) $saved;
	}

	/**
	 * Starts the counts of a freeze at zero.
	 *
	 * @param int $since The freeze.
	 */
	private function reset( int $since ): void {
		$this->forget_cached();
		update_option( self::SINCE, $since, false );
		foreach ( self::OPTIONS as $option ) {
			update_option( $option, 0, false );
		}
	}

	/**
	 * Adds to a saved count in one query.
	 *
	 * @param string $kind  blocked or allowed.
	 * @param int    $count How many to add.
	 */
	private function write( string $kind, int $count ): void {
		global $wpdb;

		$option = self::OPTIONS[ $kind ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One atomic increment, so requests that arrive together all count. The option cache is cleared below.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $count, $option ) );
		if ( ! $changed ) {
			update_option( $option, (int) get_option( $option, 0 ) + $count, false );
			return;
		}

		wp_cache_delete( $option, 'options' );
	}

	/**
	 * Drops what the cache counted but did not write yet.
	 */
	private function forget_cached(): void {
		if ( ! wp_using_ext_object_cache() ) {
			return;
		}

		wp_cache_add_global_groups( self::GROUP );
		foreach ( array_keys( self::OPTIONS ) as $kind ) {
			wp_cache_delete( self::key( $kind ), self::GROUP );
		}
	}

	/**
	 * Cache key for one site.
	 *
	 * @param string $name    blocked, allowed, flushed or flushing.
	 * @param int    $site_id Site, 0 for the current one.
	 * @return string
	 */
	private static function key( string $name, int $site_id = 0 ): string {
		return ( $site_id ? $site_id : get_current_blog_id() ) . ':' . $name;
	}
}
