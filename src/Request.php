<?php
/**
 * Request values that change no data.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

defined( 'ABSPATH' ) || exit;

/**
 * Reads request values that are only looked at, never acted on:
 *
 * - query arguments that choose what a screen shows (the tab, which plan to
 *   open in the form, which notice to print after our own redirect);
 * - what the guards look at to decide whether a request would write during a
 *   freeze (the action, the screen, the REST route, a nonce being present).
 *
 * Nothing here changes data, so it carries no nonce. Every handler that
 * changes data checks its own nonce first, then the capability, and does not
 * use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * A query argument as a whole number of 0 or more.
	 *
	 * @param string $key Argument name.
	 * @return int
	 */
	public static function int( string $key ): int {
		return absint( self::text( $key ) );
	}

	/**
	 * Whether a query argument is there at all, even empty.
	 *
	 * @param string $key Argument name.
	 * @return bool
	 */
	public static function has( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return isset( $_GET[ $key ] );
	}

	/**
	 * Whether a query argument is there as one value, not a list.
	 *
	 * @param string $key Argument name.
	 * @return bool
	 */
	public static function has_text( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] );
	}

	/**
	 * A value from the query or the posted form, as a key. WordPress fills
	 * $_REQUEST from both.
	 *
	 * @param string $key Field name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function field_key( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return sanitize_key( wp_unslash( $_REQUEST[ $key ] ) );
	}

	/**
	 * A value from the query or the posted form as plain text, keeping its case. For values such as order keys.
	 *
	 * @param string $key Field name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function field_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
	}

	/**
	 * Whether the query or the posted form has a field at all, even empty.
	 *
	 * @param string $key Field name.
	 * @return bool
	 */
	public static function has_field( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment.
		return isset( $_REQUEST[ $key ] );
	}

	/**
	 * A posted value that is kept, not acted on: a visitor's comment held during a freeze.
	 *
	 * Visitor forms carry no nonce. The value is only saved, run through
	 * `wp_kses_data()`, and shown escaped.
	 *
	 * @param string $key Field name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function posted( string $key ): string {
		return trim( wp_kses_data( self::posted_raw( $key ) ) );
	}

	/**
	 * A posted value as it was typed, for a field that is cleaned by the caller (a name, an address) or by core later.
	 *
	 * Never printed as it is. Held comments are saved here and shown escaped.
	 *
	 * @param string $key Field name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function posted_raw( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved for later, not acted on, see the method comment.
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Saved for later, not acted on, see the method comment. Cleaned by the caller.
		return trim( wp_unslash( $_POST[ $key ] ) );
	}

	// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__ -- Kept as core keeps them on a comment, for moderation and spam checks. Never used to allow or block anything.

	/**
	 * The address the request came from, cleaned the way core cleans it for a comment.
	 *
	 * @return string An empty string when it is missing.
	 */
	public static function client_ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) || ! is_string( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		return (string) preg_replace( '/[^0-9a-fA-F:., ]/', '', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
	}

	/**
	 * The browser's user agent, cut to the length a comment keeps.
	 *
	 * @return string An empty string when it is missing.
	 */
	public static function client_agent(): string {
		if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) || ! is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return '';
		}

		return substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 254 );
	}

	// phpcs:enable
}
