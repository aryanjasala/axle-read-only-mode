<?php
/**
 * Keeps Contact Form 7 entries sent during a freeze and sends them on when it ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Integrations;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Form 7 posts to its own REST route. A freeze answers that with 423,
 * so the entry is lost and the visitor sees an error. With "Form entries" on,
 * the fields are saved in the held list instead and the visitor sees the form
 * as sent. When the freeze ends the entry goes through the form's own submit
 * path, so its mail, saved entries and other add-ons run as for a live one.
 *
 * Files are never kept: a form with an upload is refused as before.
 */
final class ContactForm7 implements Service {

	public const TYPE = 'cf7';

	/**
	 * Keeps and replays entries.
	 *
	 * @var Held
	 */
	private Held $held;

	/**
	 * Sets up the adapter.
	 *
	 * @param Held $held The held list.
	 */
	public function __construct( Held $held ) {
		$this->held = $held;
	}

	/**
	 * Adds the capture and replay filters.
	 */
	public function register(): void {
		add_filter( 'axle_read_only_mode_capture_rest', array( $this, 'capture' ), 10, 2 );
		add_filter( 'axle_read_only_mode_replay_held', array( $this, 'replay' ), 10, 2 );
	}

	/**
	 * Whether Contact Form 7 is active and can submit a form.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return defined( 'WPCF7_VERSION' ) && function_exists( 'wpcf7_contact_form' );
	}

	/**
	 * The form a REST route submits, 0 for any other route.
	 *
	 * @param string $route REST route.
	 * @return int
	 */
	public static function form_id( string $route ): int {
		return 1 === preg_match( '#^/contact-form-7/v1/contact-forms/(\d+)/feedback/?$#', $route, $found ) ? (int) $found[1] : 0;
	}

	/**
	 * Keeps a submission of the form and answers as the form's own script expects.
	 *
	 * @param mixed $response What an earlier filter answered, or null.
	 * @param mixed $request  The refused request, a WP_REST_Request.
	 * @return array|null The answer to send, or null to refuse as usual.
	 */
	public function capture( $response, $request ): ?array {
		$form_id = null === $response && $request instanceof \WP_REST_Request && 'POST' === $request->get_method() ? self::form_id( $request->get_route() ) : 0;
		if ( ! $form_id || ! self::available() || ! $this->held->forms_enabled() || (array) $request->get_file_params() ) {
			return is_array( $response ) ? $response : null;
		}

		$form = wpcf7_contact_form( $form_id );
		if ( ! is_object( $form ) ) {
			return null;
		}

		$fields = self::fields( (array) $request->get_body_params() );
		if ( null === $fields ) {
			return null;
		}

		$user_id = get_current_user_id();
		$entry   = array(
			'type'    => self::TYPE,
			'time'    => time(),
			'form'    => $form_id,
			'post'    => absint( $fields['_wpcf7_container_post'] ?? 0 ),
			'user'    => $user_id,
			'author'  => self::author( $fields ),
			'email'   => self::email( $fields ),
			'content' => self::summary( $fields ),
			'data'    => $fields,
		);

		/** This filter is documented in src/Held.php */
		if ( apply_filters( 'axle_read_only_mode_held_keep_ip', true ) ) {
			$entry['ip']    = Request::client_ip();
			$entry['agent'] = Request::client_agent();
		}

		if ( ! $this->held->hold( $entry ) ) {
			return null;
		}

		return array(
			'contact_form_id'  => $form_id,
			'status'           => 'mail_sent',
			'message'          => $this->held->message(),
			'posted_data_hash' => '',
			'into'             => '#' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $fields['_wpcf7_unit_tag'] ?? '' ) ),
			'invalid_fields'   => array(),
		);
	}

	/**
	 * Sends a kept entry through its form.
	 *
	 * @param bool|\WP_Error|null $done  What an earlier filter decided, or null.
	 * @param mixed               $entry The held submission.
	 * @return bool|\WP_Error|null True when sent, false when it can never be sent, a WP_Error to try again, null for another type.
	 */
	public function replay( $done, $entry ) {
		if ( null !== $done || ! is_array( $entry ) || self::TYPE !== ( $entry['type'] ?? '' ) ) {
			return $done;
		}

		if ( ! self::available() ) {
			return new \WP_Error( 'axle_read_only_mode_cf7_missing', 'Contact Form 7 is not active.' );
		}

		$form = wpcf7_contact_form( (int) ( $entry['form'] ?? 0 ) );
		if ( ! is_object( $form ) || ! method_exists( $form, 'submit' ) ) {
			return false;
		}

		// The form reads the request it is given, as the REST route leaves it: slashed, from a visitor.
		$saved = array( $_POST, $_FILES, $_SERVER ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Put back below, nothing is read from it.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A held visitor entry, replayed as a visitor's own request.
		$_POST                     = wp_slash( (array) ( $entry['data'] ?? array() ) );
		$_FILES                    = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Put back after the form ran: its spam checks judge the visitor's address, not the cron's.
		$_SERVER['REMOTE_ADDR'] = (string) ( $entry['ip'] ?? '' );
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__ -- As above, for the browser.
		$_SERVER['HTTP_USER_AGENT'] = (string) ( $entry['agent'] ?? '' );

		// Whoever presses "Post held" or runs it with --user is not the sender. Left signed in, the form would fill
		// its user mail tags with them, and a form for subscribers only would take the entry for spam.
		$replayer = get_current_user_id();
		if ( $replayer ) {
			wp_set_current_user( 0 );
		}

		try {
			$result = $form->submit();
		} finally {
			list( $_POST, $_FILES, $_SERVER ) = $saved; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $replayer ) {
				wp_set_current_user( $replayer );
			}
		}

		$status = is_array( $result ) ? (string) ( $result['status'] ?? '' ) : '';

		/**
		 * Fires after a held Contact Form 7 entry was sent through its form.
		 *
		 * @param string $status The form's answer: mail_sent, mail_failed, spam, validation_failed and so on.
		 * @param array  $entry  The held entry. Personal data.
		 */
		do_action( 'axle_read_only_mode_cf7_replayed', $status, $entry );

		if ( 'mail_sent' === $status ) {
			return true;
		}

		// A mail that failed to go may work on another try. A refusal by the form's own checks will not change.
		return 'mail_failed' === $status ? new \WP_Error( 'axle_read_only_mode_cf7_mail', 'The form could not send its mail.' ) : false;
	}

	/**
	 * The names of the fields a form has, to tell whether it is the same form on another server.
	 *
	 * @param int $form_id Form.
	 * @return string[]|null Sorted names, or null when there is no such form.
	 */
	public static function field_names( int $form_id ): ?array {
		$form = self::available() ? wpcf7_contact_form( $form_id ) : null;
		if ( ! is_object( $form ) || ! method_exists( $form, 'scan_form_tags' ) ) {
			return null;
		}

		$names = array();
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			$name = is_object( $tag ) ? (string) ( $tag->name ?? '' ) : (string) ( $tag['name'] ?? '' );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		$names = array_values( array_unique( $names ) );
		sort( $names );

		return $names;
	}

	/**
	 * The posted fields worth keeping: text and lists of text, within a size limit.
	 *
	 * @param array $posted Body parameters of the request.
	 * @return array<string, string|string[]>|null Null when nothing usable or too big.
	 */
	public static function fields( array $posted ): ?array {
		/**
		 * Filters the most characters a kept Contact Form 7 entry may hold in all its fields.
		 *
		 * @param int $max Default 20000. A bigger entry is refused as before.
		 */
		$max   = max( 1000, (int) apply_filters( 'axle_read_only_mode_held_form_max_length', 20000 ) );
		$size  = 0;
		$kept  = array();
		$typed = false;

		foreach ( $posted as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || strlen( $name ) > 100 || ( ! is_string( $value ) && ! is_array( $value ) ) ) {
				continue;
			}

			$value = is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : $value;
			$size += strlen( $name ) + strlen( is_array( $value ) ? implode( '', $value ) : $value );
			if ( $size > $max ) {
				return null;
			}

			$kept[ $name ] = $value;
			$typed         = $typed || ( '_' !== $name[0] && '' !== trim( is_array( $value ) ? implode( '', $value ) : $value ) );
		}

		return $typed ? $kept : null;
	}

	/**
	 * A name for the held list: the form's usual name field, or the form's name.
	 *
	 * @param array $fields Kept fields.
	 * @return string
	 */
	public static function author( array $fields ): string {
		foreach ( array( 'your-name', 'name', 'first-name' ) as $key ) {
			if ( isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) && '' !== trim( $fields[ $key ] ) ) {
				return sanitize_text_field( $fields[ $key ] );
			}
		}

		return __( 'Contact form', 'axle-read-only-mode' );
	}

	/**
	 * The first valid email address in the fields, so the privacy tools can find the entry.
	 *
	 * @param array $fields Kept fields.
	 * @return string
	 */
	public static function email( array $fields ): string {
		foreach ( $fields as $name => $value ) {
			if ( '_' !== $name[0] && is_string( $value ) && is_email( trim( $value ) ) ) {
				return sanitize_email( trim( $value ) );
			}
		}

		return '';
	}

	/**
	 * A short line of what was typed, for the held list.
	 *
	 * @param array $fields Kept fields.
	 * @return string
	 */
	public static function summary( array $fields ): string {
		$parts = array();
		foreach ( $fields as $name => $value ) {
			if ( '_' !== $name[0] ) {
				$parts[] = is_array( $value ) ? implode( ', ', $value ) : $value;
			}
		}

		return sanitize_text_field( implode( ' / ', array_filter( $parts, static fn( $part ) => '' !== $part ) ) );
	}
}
