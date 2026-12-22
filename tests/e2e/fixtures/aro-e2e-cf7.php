<?php
/**
 * Plugin Name: Axle Read-Only Mode e2e Contact Form 7 probe
 * Description: Records the last entry a Contact Form 7 form was about to mail, and sends nothing.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

add_filter( 'wpcf7_skip_mail', '__return_true' );
add_action(
	'wpcf7_before_send_mail',
	static function () {
		$submission = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
		update_option( 'aro_e2e_cf7_last', $submission ? $submission->get_posted_data() : array(), false );
	}
);
