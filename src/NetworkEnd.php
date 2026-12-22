<?php
/**
 * Runs a job on every site of the network after a network freeze ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * The end of a network freeze fires once, in one site's request. Held comments
 * and the "Email me" lists live in each site's own options, so every site needs
 * its turn. The work runs from WP-Cron, a batch of sites at a time, so the
 * person who ended the freeze is not kept waiting on a large network.
 */
final class NetworkEnd {

	/**
	 * Queues the walk over the sites, from the first one.
	 *
	 * @param string $hook Cron hook the caller listens on. It receives the offset.
	 */
	public static function schedule( string $hook ): void {
		if ( is_multisite() && ! wp_next_scheduled( $hook, array( 0 ) ) ) {
			wp_schedule_single_event( time() + 10, $hook, array( 0 ) );
		}
	}

	/**
	 * Runs a callback in each site of one batch and queues the next batch.
	 *
	 * @param string   $hook   Cron hook the caller listens on.
	 * @param int      $offset First site of this batch.
	 * @param callable $each   Runs with the site switched in.
	 */
	public static function walk( string $hook, int $offset, callable $each ): void {
		if ( ! is_multisite() ) {
			return;
		}

		/**
		 * Filters how many sites are visited in one run after a network freeze ends.
		 *
		 * @param int $batch Default 25. At least 1.
		 */
		$batch = max( 1, (int) apply_filters( 'axle_read_only_mode_network_end_batch', 25 ) );
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => $batch,
				'offset' => max( 0, $offset ),
			)
		);

		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			$each();
			restore_current_blog();
		}

		if ( count( $sites ) >= $batch ) {
			wp_schedule_single_event( time() + 5, $hook, array( max( 0, $offset ) + $batch ) );
		}
	}
}
