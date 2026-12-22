<?php
/**
 * Constants PHPStan needs to know about. Each one is optional and set in
 * wp-config.php, so the code only reads it behind defined().
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

defined( 'AXLE_READ_ONLY_MODE' ) || define( 'AXLE_READ_ONLY_MODE', false );
defined( 'AXLE_READ_ONLY_MODE_REASON' ) || define( 'AXLE_READ_ONLY_MODE_REASON', '' );

if ( ! function_exists( 'wpcf7_contact_form' ) ) {
	/**
	 * Contact Form 7's own function, which is not installed when PHPStan runs.
	 *
	 * @param int $id Form ID.
	 * @return object|null
	 */
	function wpcf7_contact_form( $id ) {
		unset( $id );

		return null;
	}
}
