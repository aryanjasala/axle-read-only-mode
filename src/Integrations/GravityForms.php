<?php
/**
 * Keeps Gravity Forms entries sent during a freeze and sends them on when it ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Integrations;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Request;
use AryanX\Axle\ReadOnlyMode\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A Gravity Forms form without AJAX posts to its own page, which a freeze refuses.
 * With "Form entries" on, the typed inputs are saved in the held list instead. When
 * the freeze ends they go through `GFAPI::submit_form()`, the documented API that
 * validates, saves the entry, runs feeds and sends notifications like a live send:
 * https://docs.gravityforms.com/submitting-forms-with-the-gfapi/
 *
 * Only forms made of plain fields are kept. A form with a password, payment, upload,
 * captcha, post or page field is refused as before.
 */
final class GravityForms implements Service {

	public const TYPE = 'gravityforms';

	/**
	 * Field types whose values are safe to keep and can be submitted again.
	 */
	private const FIELD_TYPES = array( 'text', 'textarea', 'select', 'multiselect', 'number', 'checkbox', 'radio', 'hidden', 'html', 'section', 'name', 'date', 'time', 'phone', 'address', 'website', 'email', 'consent', 'list', 'multi_choice', 'image_choice' );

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
		add_filter( 'axle_read_only_mode_capture_post', array( $this, 'capture' ) );
		add_filter( 'axle_read_only_mode_replay_held', array( $this, 'replay' ), 10, 2 );
	}

	/**
	 * Whether Gravity Forms is active and can submit a form.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return is_callable( array( '\GFAPI', 'submit_form' ) );
	}

	/**
	 * Keeps the entry a refused front-end post carries.
	 *
	 * @param mixed $answer What an earlier filter answered, or null.
	 * @return string|null What to tell the visitor, or null to refuse as usual.
	 */
	public function capture( $answer ): ?string {
		if ( null !== $answer ) {
			return is_string( $answer ) ? $answer : null;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- A visitor's form post; Gravity Forms has no nonce for guests, and its own checks run on replay.
		$form_id = isset( $_POST['gform_submit'] ) ? absint( wp_unslash( $_POST['gform_submit'] ) ) : 0;
		// An AJAX form expects its own frame as the answer, and "Save and continue" is not a send.
		if ( ! $form_id || isset( $_POST['gform_ajax'] ) || ! empty( $_POST['gform_save'] ) || self::has_upload() || ! self::available() || ! $this->held->forms_enabled() ) {
			return null;
		}

		$fields = self::fields( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Kept as typed, as a comment is; every output escapes it.
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		// Called by name: Gravity Forms is a paid plugin, so its class is not there to analyse.
		$form = call_user_func( array( '\GFAPI', 'get_form' ), $form_id );
		if ( null === $fields || ! self::keeps( $form ) ) {
			return null;
		}

		$entry = array(
			'type'    => self::TYPE,
			'time'    => time(),
			'form'    => $form_id,
			'post'    => 0,
			'user'    => get_current_user_id(),
			'author'  => sanitize_text_field( (string) ( $form['title'] ?? '' ) ),
			'email'   => self::email( $fields ),
			'content' => self::summary( $fields ),
			'data'    => $fields,
		);

		/** This filter is documented in src/Held.php */
		if ( apply_filters( 'axle_read_only_mode_held_keep_ip', true ) ) {
			$entry['ip']    = Request::client_ip();
			$entry['agent'] = Request::client_agent();
		}

		return $this->held->hold( $entry ) ? $this->held->message() : null;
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
			return new \WP_Error( 'axle_read_only_mode_gf_missing', 'Gravity Forms is not active.' );
		}

		// submit() reads the request as a web post leaves it: slashed, from the visitor.
		$saved = array( $_POST, $_FILES, $_SERVER ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Put back below.
		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Put back after the form ran: its spam checks judge the visitor's address, not the cron's.
		$_SERVER['REMOTE_ADDR'] = (string) ( $entry['ip'] ?? '' );
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__ -- As above, for the browser.
		$_SERVER['HTTP_USER_AGENT'] = (string) ( $entry['agent'] ?? '' );

		try {
			$result = call_user_func( array( '\GFAPI', 'submit_form' ), (int) ( $entry['form'] ?? 0 ), wp_slash( (array) ( $entry['data'] ?? array() ) ) );
		} finally {
			list( $_POST, $_FILES, $_SERVER ) = $saved; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$sent = ! empty( $result['is_valid'] ) && empty( $result['is_spam'] );

		/**
		 * Fires after a held Gravity Forms entry was sent through its form.
		 *
		 * @param bool  $sent  Whether the form accepted it. False for spam or failed validation.
		 * @param array $entry The held entry. Personal data.
		 */
		do_action( 'axle_read_only_mode_gravityforms_replayed', $sent, $entry );

		return $sent;
	}

	/**
	 * A form of this site, when it is one whose entries may be kept.
	 *
	 * @param int $form_id Form.
	 * @return array|null
	 */
	public static function form( int $form_id ): ?array {
		if ( ! self::available() ) {
			return null;
		}

		$form = call_user_func( array( '\\GFAPI', 'get_form' ), $form_id );

		return self::keeps( $form ) ? $form : null;
	}

	/**
	 * The names of the inputs a form posts, to tell whether it is the same form on another server.
	 *
	 * @param array $form The form.
	 * @return string[] Sorted names.
	 */
	public static function field_names( array $form ): array {
		$names = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			$field  = is_object( $field ) ? get_object_vars( $field ) : (array) $field;
			$inputs = empty( $field['inputs'] ) || ! is_array( $field['inputs'] ) ? array( $field ) : $field['inputs'];
			foreach ( $inputs as $input ) {
				$names[] = 'input_' . str_replace( '.', '_', (string) ( $input['id'] ?? '' ) );
			}
		}
		$names = array_values( array_unique( $names ) );
		sort( $names );

		return $names;
	}

	/**
	 * Whether every field of a form may be kept.
	 *
	 * @param mixed $form The form, as GFAPI::get_form() returns it.
	 * @return bool
	 */
	public static function keeps( $form ): bool {
		if ( ! is_array( $form ) || empty( $form['fields'] ) || empty( $form['is_active'] ) || ! empty( $form['is_trash'] ) ) {
			return false;
		}

		foreach ( (array) $form['fields'] as $field ) {
			$type = is_object( $field ) ? (string) ( $field->type ?? '' ) : (string) ( $field['type'] ?? '' );
			if ( ! in_array( $type, self::FIELD_TYPES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the post carries a file, which is never kept.
	 *
	 * @return bool
	 */
	private static function has_upload(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only looks whether a file was chosen.
		foreach ( $_FILES as $file ) {
			if ( array() !== array_filter( (array) ( $file['name'] ?? array() ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The inputs the visitor typed, within the size limit.
	 *
	 * @param array $posted The unslashed post.
	 * @return array<string, string|string[]>|null Null when nothing was typed or too much.
	 */
	public static function fields( array $posted ): ?array {
		/** This filter is documented in src/Integrations/ContactForm7.php */
		$max   = max( 1000, (int) apply_filters( 'axle_read_only_mode_held_form_max_length', 20000 ) );
		$size  = 0;
		$kept  = array();
		$typed = false;

		foreach ( $posted as $name => $value ) {
			$name = (string) $name;
			if ( 1 !== preg_match( '/^input_\d+(_\d+)?$/', $name ) || ( ! is_string( $value ) && ! is_array( $value ) ) ) {
				continue;
			}

			$value = is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : $value;
			$text  = is_array( $value ) ? implode( '', $value ) : $value;
			$size += strlen( $name ) + strlen( $text );
			if ( $size > $max ) {
				return null;
			}

			$kept[ $name ] = $value;
			$typed         = $typed || '' !== trim( $text );
		}

		return $typed ? $kept : null;
	}

	/**
	 * The first valid email address, so the privacy tools can find the entry.
	 *
	 * @param array $fields Kept inputs.
	 * @return string
	 */
	public static function email( array $fields ): string {
		foreach ( $fields as $value ) {
			if ( is_string( $value ) && is_email( trim( $value ) ) ) {
				return sanitize_email( trim( $value ) );
			}
		}

		return '';
	}

	/**
	 * A short line of what was typed, for the held list.
	 *
	 * @param array $fields Kept inputs.
	 * @return string
	 */
	public static function summary( array $fields ): string {
		$parts = array();
		foreach ( $fields as $value ) {
			$parts[] = is_array( $value ) ? implode( ', ', $value ) : $value;
		}

		return sanitize_text_field( implode( ' / ', array_filter( $parts, static fn( $part ) => '' !== $part ) ) );
	}
}
