<?php
/**
 * Removes Axle Read-Only Mode's state, settings, log and history, on every site and for the network.
 *
 * @package ReadOnlyMode
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes every Axle Read-Only Mode option from the current site: the freeze,
 * the settings, the log, the history, held comments, the people waiting for the end, and the one-time markers and the email
 * rate limit marks that carry the freeze's start time in their names.
 */
function axle_read_only_mode_uninstall_site(): void {
	global $wpdb;

	foreach ( array( 'state', 'log', 'history', 'settings', 'plans', 'start_findings', 'held', 'held_imported', 'waiting' ) as $name ) {
		delete_option( 'axle_read_only_mode_' . $name );
	}

	// The one event that checks the hard limit of a freeze that waits for the smoke test.
	wp_clear_scheduled_hook( 'axle_read_only_mode_green_deadline' );
	wp_clear_scheduled_hook( 'axle_read_only_mode_replay_cron' );
	wp_clear_scheduled_hook( 'axle_read_only_mode_held_sweep' );
	// The walk over the sites after a network freeze carries an offset, so every queued run is removed.
	wp_unschedule_hook( 'axle_read_only_mode_held_sites' );
	wp_unschedule_hook( 'axle_read_only_mode_waiting_sites' );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	foreach ( array( 'axle_read_only_mode_', '_transient_axle_read_only_mode_', '_transient_timeout_axle_read_only_mode_' ) as $prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	}
	// phpcs:enable
}

/**
 * Removes the network's freeze, settings and history, and every network-wide marker.
 */
function axle_read_only_mode_uninstall_network(): void {
	global $wpdb;

	foreach ( array( 'network_state', 'network_history', 'network_settings', 'network_plans' ) as $name ) {
		delete_site_option( 'axle_read_only_mode_' . $name );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	foreach ( array( 'axle_read_only_mode_', '_site_transient_axle_read_only_mode_', '_site_transient_timeout_axle_read_only_mode_' ) as $prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	}
	// phpcs:enable
}

// Who dismissed the "Get started" card. User meta is shared across a network.
delete_metadata( 'user', 0, 'axle_read_only_mode_dismissed_start', '', true );

if ( is_multisite() ) {
	$axle_read_only_mode_offset = 0;
	do {
		$axle_read_only_mode_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $axle_read_only_mode_offset,
			)
		);

		foreach ( $axle_read_only_mode_sites as $axle_read_only_mode_site ) {
			switch_to_blog( $axle_read_only_mode_site );
			axle_read_only_mode_uninstall_site();
			restore_current_blog();
		}

		$axle_read_only_mode_offset += 100;
	} while ( $axle_read_only_mode_sites );

	axle_read_only_mode_uninstall_network();
} else {
	axle_read_only_mode_uninstall_site();
}
