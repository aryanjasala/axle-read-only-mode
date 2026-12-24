<?php
/**
 * Takes held submissions to another server in a file, and adds them there.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

use AryanX\Axle\ReadOnlyMode\Integrations\ContactForm7;
use AryanX\Axle\ReadOnlyMode\Integrations\GravityForms;

defined( 'ABSPATH' ) || exit;

/**
 * A migration copies the database before most held submissions arrive, so they
 * stay on the server that is about to go. The old server writes them to a JSON
 * file and stops sending them. The new server reads the file, shows what is in
 * it, and adds what is not there yet to its own held list.
 *
 * The file holds names, email addresses and messages. A download is never written
 * to the server's disk, and everything read from a file is treated as untrusted:
 * known keys only, each value cleaned as a live submission is, never unserialized.
 */
final class Carry {

	public const FORMAT  = 'axle-read-only-mode-held';
	public const VERSION = 1;

	/**
	 * Most entries one file may carry.
	 */
	private const MAX_ENTRIES = 5000;

	/**
	 * The held list.
	 *
	 * @var Held
	 */
	private Held $held;

	/**
	 * Sets it up.
	 *
	 * @param Held $held The held list.
	 */
	public function __construct( Held $held ) {
		$this->held = $held;
	}

	/**
	 * Largest file that is read, in bytes.
	 *
	 * @return int
	 */
	public static function max_bytes(): int {
		/**
		 * Filters the largest file of held submissions that is read, in bytes. PHP's upload limits apply too.
		 *
		 * @param int $bytes Default 10 MB. At least 1024.
		 */
		return max( 1024, (int) apply_filters( 'axle_read_only_mode_carry_max_bytes', 10 * 1024 * 1024 ) );
	}

	/**
	 * Kinds of submission a file may carry.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		$types = array( 'comment', ContactForm7::TYPE, GravityForms::TYPE );

		/**
		 * Filters the kinds of submission a file may carry.
		 *
		 * A plugin that holds its own type with `hold()` adds it here and decides in
		 * `axle_read_only_mode_carry_match` whether it can be placed. A file with any other type is refused.
		 *
		 * @param string[] $types Default comment, cf7 and gravityforms.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'axle_read_only_mode_carry_types', $types ) ) );
	}

	/**
	 * The file for the other server. Marks nothing: the caller does that once the file is out.
	 *
	 * @param bool $all Also the entries an earlier file already took.
	 * @return array{json: string, ids: string[]} The file and the entries in it. No IDs when there is nothing to take.
	 */
	public function build( bool $all = false ): array {
		$types   = self::types();
		$entries = array();
		$ids     = array();

		foreach ( $all ? $this->held->all() : $this->held->sendable() as $entry ) {
			if ( ! in_array( $entry['type'] ?? '', $types, true ) ) {
				continue;
			}

			/**
			 * Filters one held submission before it goes into the file for the other server.
			 *
			 * Return anything but an array to leave it out. It is then sent from this site as usual.
			 *
			 * @param array|false $entry The submission, with what the other server needs to place it. Personal data.
			 */
			$carried = apply_filters( 'axle_read_only_mode_carry_entry', $this->describe( $entry ) );
			if ( is_array( $carried ) ) {
				$entries[] = $carried;
				$ids[]     = (string) ( $entry['id'] ?? '' );
			}
		}

		$json = self::encode( $entries );

		return array(
			'json' => $json,
			'ids'  => '' === $json ? array() : $ids,
		);
	}

	/**
	 * Entries as the text of a file.
	 *
	 * @param array[] $entries Entries.
	 * @return string An empty string when they cannot be written as JSON.
	 */
	public static function encode( array $entries ): string {
		return (string) wp_json_encode(
			array(
				'format'  => self::FORMAT,
				'version' => self::VERSION,
				'site'    => home_url(),
				'plugin'  => \AryanX\Axle\ReadOnlyMode\VERSION,
				'time'    => time(),
				'entries' => array_values( $entries ),
			)
		);
	}

	/**
	 * A held entry with what another server needs to find its post, author and form.
	 *
	 * @param array $entry Held entry.
	 * @return array
	 */
	private function describe( array $entry ): array {
		unset( $entry['hash'], $entry['tries'], $entry['carried'], $entry['from'], $entry['kept_from'] );

		$post = empty( $entry['post'] ) ? null : get_post( (int) $entry['post'] );
		if ( $post ) {
			$entry['post_slug'] = (string) $post->post_name;
			$entry['post_type'] = (string) $post->post_type;
		}

		$user = empty( $entry['user'] ) ? false : get_userdata( (int) $entry['user'] );
		if ( $user ) {
			$entry['user_login'] = (string) $user->user_login;
		}

		$parent = empty( $entry['parent'] ) ? null : get_comment( (int) $entry['parent'] );
		if ( is_object( $parent ) ) {
			$entry['parent_date'] = (string) $parent->comment_date_gmt;
		}

		if ( ContactForm7::TYPE === ( $entry['type'] ?? '' ) ) {
			$entry['fields'] = (array) ContactForm7::field_names( (int) ( $entry['form'] ?? 0 ) );
		} elseif ( GravityForms::TYPE === ( $entry['type'] ?? '' ) ) {
			$form            = GravityForms::form( (int) ( $entry['form'] ?? 0 ) );
			$entry['fields'] = $form ? GravityForms::field_names( $form ) : array();
		}

		return $entry;
	}

	/**
	 * Reads the text of a file from another server. Untrusted: a file that is not exactly ours is refused whole.
	 *
	 * @param string $text The file's content.
	 * @return array[]|\WP_Error The cleaned entries, or why the file is refused.
	 */
	public function read( string $text ) {
		if ( strlen( $text ) > self::max_bytes() ) {
			return new \WP_Error( 'axle_read_only_mode_carry_size', __( 'The file is too big. Nothing was added.', 'axle-read-only-mode' ) );
		}

		$file    = json_decode( $text, true, 8 );
		$invalid = new \WP_Error( 'axle_read_only_mode_carry_file', __( 'This is not a file of held submissions from Axle Read-Only Mode, or it is damaged. Nothing was added.', 'axle-read-only-mode' ) );
		if ( ! is_array( $file ) || self::FORMAT !== ( $file['format'] ?? '' ) || ! is_int( $file['version'] ?? null ) || $file['version'] < 1 ) {
			return $invalid;
		}

		if ( $file['version'] > self::VERSION ) {
			return new \WP_Error( 'axle_read_only_mode_carry_newer', __( 'This file comes from a newer version of the plugin. Update the plugin on this site, then add it. Nothing was added.', 'axle-read-only-mode' ) );
		}

		$entries = $file['entries'] ?? null;
		if ( ! is_array( $entries ) || count( $entries ) > self::MAX_ENTRIES ) {
			return $invalid;
		}

		$types   = self::types();
		$cleaned = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['type'] ?? null ) ) {
				return $invalid;
			}

			if ( ! in_array( $entry['type'], $types, true ) ) {
				return new \WP_Error( 'axle_read_only_mode_carry_type', __( 'The file holds a kind of submission this site does not know. Update the plugin on this site, or activate the plugin that made it. Nothing was added.', 'axle-read-only-mode' ) );
			}

			$cleaned[] = self::clean( $entry );
		}

		return $cleaned;
	}

	/**
	 * One entry of a file: known keys only, each cleaned as a live submission is.
	 *
	 * @param array $raw The entry as decoded.
	 * @return array The entry. With `bad` set when a value cannot be used.
	 */
	private static function clean( array $raw ): array {
		$bad   = false;
		$text  = static function ( string $key, int $max ) use ( $raw, &$bad ): string {
			$value = $raw[ $key ] ?? '';
			if ( ! is_string( $value ) || strlen( $value ) > $max ) {
				$bad = true;
				return '';
			}

			return $value;
		};
		$whole = static function ( string $key ) use ( $raw, &$bad ): int {
			$value = $raw[ $key ] ?? 0;
			if ( ! is_int( $value ) || $value < 0 ) {
				$bad = true;
				return 0;
			}

			return $value;
		};

		$id    = $text( 'id', 64 );
		$entry = array(
			'type'       => (string) $raw['type'],
			'id'         => preg_match( '/^[a-f0-9]{13,40}$/', $id ) ? $id : '',
			'time'       => $whole( 'time' ),
			'post'       => $whole( 'post' ),
			'user'       => $whole( 'user' ),
			'author'     => sanitize_text_field( $text( 'author', 1000 ) ),
			'email'      => sanitize_email( $text( 'email', 320 ) ),
			'ip'         => (string) preg_replace( '/[^0-9a-fA-F:., ]/', '', $text( 'ip', 100 ) ),
			'agent'      => substr( sanitize_text_field( $text( 'agent', 1000 ) ), 0, 254 ),
			'user_login' => $text( 'user_login', 60 ),
			'post_slug'  => $text( 'post_slug', 200 ),
			'post_type'  => sanitize_key( $text( 'post_type', 20 ) ),
		);

		// Clocks differ between servers, so a little ahead is fine. No time at all is not.
		if ( $entry['time'] < 1 || $entry['time'] > time() + WEEK_IN_SECONDS ) {
			$bad           = true;
			$entry['time'] = 0;
		}

		if ( 'comment' === $entry['type'] ) {
			$content = $text( 'content', 100000 );
			// A file cannot prove who wrote it, so its HTML is always filtered, whatever it says about its author.
			$entry['content']     = trim( wp_kses_data( $content ) );
			$entry['url']         = esc_url_raw( $text( 'url', 2000 ) );
			$entry['parent']      = $whole( 'parent' );
			$entry['parent_date'] = $text( 'parent_date', 19 );

			$lengths = array(
				'comment_content'      => $entry['content'],
				'comment_author'       => $entry['author'],
				'comment_author_email' => $entry['email'],
				'comment_author_url'   => $entry['url'],
			);
			foreach ( $lengths as $field => $value ) {
				$bad = Held::too_long( $field, $value ) || $bad;
			}
			$bad = $bad || '' === $entry['content'];
		} else {
			$form            = ContactForm7::TYPE === $entry['type'] || GravityForms::TYPE === $entry['type'];
			$data            = is_array( $raw['data'] ?? null ) ? $raw['data'] : array();
			$entry['form']   = $whole( 'form' );
			$entry['data']   = (array) ( GravityForms::TYPE === $entry['type'] ? GravityForms::fields( $data ) : ContactForm7::fields( $data ) );
			$entry['fields'] = array_values( array_filter( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array(), 'is_string' ) );
			sort( $entry['fields'] );
			$bad = $bad || ( $form && ! $entry['data'] );

			if ( GravityForms::TYPE === $entry['type'] ) {
				$entry['content'] = GravityForms::summary( $entry['data'] );
				$entry['email']   = GravityForms::email( $entry['data'] );
			} elseif ( ContactForm7::TYPE === $entry['type'] ) {
				$entry['content'] = ContactForm7::summary( $entry['data'] );
				$entry['email']   = ContactForm7::email( $entry['data'] );
				$entry['author']  = ContactForm7::author( $entry['data'] );
				// The form named in the fields must be the one the entry says.
				$bad = $bad || ( isset( $entry['data']['_wpcf7'] ) && (string) $entry['form'] !== $entry['data']['_wpcf7'] );
			} else {
				$entry['content'] = sanitize_textarea_field( $text( 'content', 100000 ) );
			}
		}

		if ( $bad ) {
			$entry['bad'] = true;
		}

		return $entry;
	}

	/**
	 * Whether whoever is adding the file may do what one of its entries asks for. WP-CLI runs as the server's owner.
	 *
	 * @param string $capability Capability.
	 * @return bool
	 */
	private static function trusted( string $capability ): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( $capability );
	}

	/**
	 * A hash of what a submission says and when it was sent, the same on every server.
	 *
	 * @param array $entry Submission.
	 * @return string
	 */
	public static function key( array $entry ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					(string) ( $entry['type'] ?? '' ),
					(int) ( $entry['time'] ?? 0 ),
					(string) ( $entry['email'] ?? '' ),
					(string) ( $entry['content'] ?? '' ),
					$entry['data'] ?? array(),
					(int) ( $entry['form'] ?? 0 ),
				)
			)
		);
	}

	/**
	 * What adding the entries would do. Writes nothing.
	 *
	 * @param array[] $entries     Entries from read().
	 * @param bool    $include_old Also the ones older than the retention period.
	 * @return array[] Per entry: `status` (add, here, cannot, old or full), `reason` for cannot, `entry` as read, `key` its hash, `hold` what to keep, `unmark` the ID of a copy already on the list.
	 */
	public function plan( array $entries, bool $include_old = false ): array {
		$listed     = array();
		$remembered = $this->held->remembered();
		$all        = $this->held->all();
		foreach ( $all as $held ) {
			foreach ( array( $held['id'] ?? '', $held['from'] ?? '', self::key( $held ) ) as $name ) {
				if ( '' !== (string) $name ) {
					$listed[ (string) $name ] = $held;
				}
			}
		}

		$oldest = time() - Held::retention_days() * DAY_IN_SECONDS;
		$room   = Held::limit() - count( $all );
		$seen   = array();
		$rows   = array();

		foreach ( $entries as $entry ) {
			$key = self::key( $entry );
			$row = array(
				'status' => 'here',
				'reason' => '',
				'entry'  => $entry,
				'key'    => $key,
				'hold'   => array(),
				'unmark' => '',
			);

			$id     = (string) $entry['id'];
			$copy   = $listed[ $key ] ?? ( '' === $id ? null : ( $listed[ $id ] ?? null ) );
			$before = isset( $seen[ $key ] ) || isset( $remembered[ $key ] ) || ( '' !== $id && isset( $remembered[ $id ] ) );

			$seen[ $key ] = true;

			if ( ! empty( $entry['bad'] ) ) {
				$row['status'] = 'cannot';
				$row['reason'] = __( 'The file has a value for it that cannot be used.', 'axle-read-only-mode' );
			} elseif ( $copy && ! empty( $copy['carried'] ) ) {
				// The database was copied after a download, so the copy came over marked. It is sent from here.
				$row['status'] = 'add';
				$row['unmark'] = (string) $copy['id'];
			} elseif ( ! $before && ! $copy ) {
				$match = $this->match( $entry );
				if ( ! $match['ok'] ) {
					$row['status'] = 'cannot';
					$row['reason'] = $match['reason'];
				} elseif ( ! self::posted( $entry, $match['post'] ) ) {
					$row['hold'] = self::kept( $match['entry'], $match['post'], $key, $oldest );
					if ( $entry['time'] < $oldest && ! $include_old ) {
						$row['status'] = 'old';
					} elseif ( $room < 1 ) {
						$row['status'] = 'full';
					} else {
						$row['status'] = 'add';
						--$room;
					}
				}
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Whether this entry is already a comment here.
	 *
	 * @param array $entry   Entry.
	 * @param int   $post_id The post on this site.
	 * @return bool
	 */
	private static function posted( array $entry, int $post_id ): bool {
		if ( 'comment' !== $entry['type'] ) {
			return false;
		}

		$time  = gmdate( 'Y-m-d H:i:s', $entry['time'] );
		$found = get_comments(
			array(
				'post_id'    => $post_id,
				'status'     => array( 'approve', 'hold', 'spam', 'trash' ),
				'date_query' => array(
					array(
						'column'    => 'comment_date_gmt',
						'after'     => $time,
						'before'    => $time,
						'inclusive' => true,
					),
				),
			)
		);

		foreach ( (array) $found as $comment ) {
			if ( is_object( $comment ) && $comment->comment_author_email === $entry['email'] && trim( (string) $comment->comment_content ) === $entry['content'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where an entry goes on this site.
	 *
	 * @param array $entry Entry.
	 * @return array{ok: bool, post: int, reason: string, entry: array}
	 */
	private function match( array $entry ): array {
		$post = self::find_post( $entry );

		// The author is who the file says only when this site has the same account, and whoever adds it could approve their comments anyway.
		$user = $entry['user'] && self::trusted( 'moderate_comments' ) ? get_userdata( $entry['user'] ) : false;
		if ( ! $user || $user->user_login !== $entry['user_login'] ) {
			$entry['user'] = 0;
		} elseif ( 'comment' === $entry['type'] ) {
			// A signed-in comment carries the account's own name and address, not whatever the file says.
			$entry['author'] = (string) $user->display_name;
			$entry['email']  = (string) $user->user_email;
			$entry['url']    = (string) $user->user_url;
		}

		if ( 'comment' === $entry['type'] ) {
			$reason = self::comment_problem( $entry, $post );
		} elseif ( ContactForm7::TYPE === $entry['type'] ) {
			$names  = ContactForm7::field_names( $entry['form'] );
			$reason = '';
			if ( ! ContactForm7::available() ) {
				$reason = __( 'Contact Form 7 is not active on this site.', 'axle-read-only-mode' );
			} elseif ( null === $names ) {
				/* translators: %d: form ID. */
				$reason = sprintf( __( 'Form %d is not on this site.', 'axle-read-only-mode' ), $entry['form'] );
			} elseif ( ! self::same_fields( $entry, $names ) ) {
				/* translators: %d: form ID. */
				$reason = sprintf( __( 'Form %d has other fields on this site.', 'axle-read-only-mode' ), $entry['form'] );
			}
			if ( isset( $entry['data']['_wpcf7_container_post'] ) ) {
				$entry['data']['_wpcf7_container_post'] = (string) $post;
			}
		} elseif ( GravityForms::TYPE === $entry['type'] ) {
			$form   = GravityForms::form( $entry['form'] );
			$reason = '';
			if ( ! GravityForms::available() ) {
				$reason = __( 'Gravity Forms is not active on this site.', 'axle-read-only-mode' );
			} elseif ( ! $form ) {
				/* translators: %d: form ID. */
				$reason = sprintf( __( 'Form %d is not on this site, or cannot take a saved entry.', 'axle-read-only-mode' ), $entry['form'] );
			} elseif ( ! self::same_fields( $entry, GravityForms::field_names( $form ) ) ) {
				/* translators: %d: form ID. */
				$reason = sprintf( __( 'Form %d has other fields on this site.', 'axle-read-only-mode' ), $entry['form'] );
			} else {
				$entry['author'] = sanitize_text_field( (string) ( $form['title'] ?? '' ) );
			}
		} else {
			$reason = '';
		}

		$match = array(
			'ok'     => '' === $reason,
			'post'   => $post,
			'reason' => $reason,
		);

		/**
		 * Filters where a submission from another server goes on this site.
		 *
		 * @param array|null $match `ok` (bool), `post` (post ID here, 0 for none) and `reason` (shown when not ok).
		 * @param array $entry The cleaned submission. Personal data.
		 */
		$filtered = apply_filters( 'axle_read_only_mode_carry_match', $match, $entry );
		$match    = is_array( $filtered ) ? array_merge( $match, $filtered ) : $match;

		return array(
			'ok'     => (bool) $match['ok'],
			'post'   => max( 0, (int) $match['post'] ),
			'reason' => (string) $match['reason'],
			'entry'  => $entry,
		);
	}

	/**
	 * Why a comment cannot be posted here.
	 *
	 * @param array $entry Entry, its author already matched.
	 * @param int   $post  The post on this site, 0 when not found.
	 * @return string Empty when it can.
	 */
	private static function comment_problem( array $entry, int $post ): string {
		$found = $post ? get_post( $post ) : null;
		if ( ! $found ) {
			return __( 'The post it was written on is not on this site.', 'axle-read-only-mode' );
		}

		if ( 'open' !== $found->comment_status ) {
			return __( 'The post takes no comments on this site.', 'axle-read-only-mode' );
		}

		if ( ! $entry['user'] && get_option( 'comment_registration' ) ) {
			return __( 'This site asks people to sign in to comment.', 'axle-read-only-mode' );
		}

		if ( ! $entry['user'] && get_option( 'require_name_email' ) && ( '' === $entry['author'] || ! is_email( $entry['email'] ) ) ) {
			return __( 'This site asks for a name and an email address, and it has none.', 'axle-read-only-mode' );
		}

		if ( $entry['parent'] ) {
			$parent = get_comment( $entry['parent'] );
			// The same number can be another comment here, so the time must match too.
			if ( ! is_object( $parent ) || '0' === (string) $parent->comment_approved || (int) $parent->comment_post_ID !== $post || ( $entry['parent_date'] && (string) $parent->comment_date_gmt !== $entry['parent_date'] ) ) {
				return __( 'The comment it replies to is not on this site.', 'axle-read-only-mode' );
			}
		}

		return '';
	}

	/**
	 * The published post an entry was sent from: the same ID and slug, or else the only one with that slug and type.
	 *
	 * @param array $entry Entry.
	 * @return int 0 when there is none, or more than one.
	 */
	private static function find_post( array $entry ): int {
		if ( '' === $entry['post_slug'] || '' === $entry['post_type'] ) {
			return 0;
		}

		$post = $entry['post'] ? get_post( $entry['post'] ) : null;
		if ( $post && $post->post_name === $entry['post_slug'] && $post->post_type === $entry['post_type'] && 'publish' === $post->post_status ) {
			return (int) $post->ID;
		}

		$found = get_posts(
			array(
				'name'             => $entry['post_slug'],
				'post_type'        => $entry['post_type'],
				'post_status'      => 'publish',
				'numberposts'      => 2,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);

		return 1 === count( $found ) ? (int) $found[0] : 0;
	}

	/**
	 * Whether a form here has the fields the entry's form had.
	 *
	 * @param array    $entry Entry.
	 * @param string[] $names Field names of the form here.
	 * @return bool
	 */
	private static function same_fields( array $entry, array $names ): bool {
		if ( $entry['fields'] ) {
			return $entry['fields'] === $names;
		}

		// The old server could not read its form: every field the visitor sent must exist here.
		foreach ( array_keys( $entry['data'] ) as $name ) {
			if ( '_' !== substr( (string) $name, 0, 1 ) && ! in_array( (string) $name, $names, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The entry as it goes on this site's held list.
	 *
	 * @param array  $entry  Matched entry.
	 * @param int    $post   Post on this site.
	 * @param string $key    Its hash.
	 * @param int    $oldest Entries sent before this are past the retention period.
	 * @return array
	 */
	private static function kept( array $entry, int $post, string $key, int $oldest ): array {
		unset( $entry['id'], $entry['user_login'], $entry['post_slug'], $entry['post_type'], $entry['parent_date'], $entry['fields'], $entry['bad'] );
		/** This filter is documented in src/Held.php */
		if ( ! apply_filters( 'axle_read_only_mode_held_keep_ip', true ) ) {
			unset( $entry['ip'], $entry['agent'] );
		}

		$entry['post'] = $post;
		$entry['from'] = $key;
		// The time it was sent stays. Retention counts from today for one that would otherwise be deleted at once.
		if ( $entry['time'] < $oldest ) {
			$entry['kept_from'] = time();
		}

		return $entry;
	}

	/**
	 * Puts the entries to add on the held list.
	 *
	 * @param array[] $rows Rows from plan().
	 * @return array{added: int, here: int, cannot: int, old: int, full: int}
	 */
	public function add( array $rows ): array {
		$result = array(
			'added'  => 0,
			'here'   => 0,
			'cannot' => 0,
			'old'    => 0,
			'full'   => 0,
		);
		$done   = array();

		foreach ( $rows as $row ) {
			if ( 'add' !== $row['status'] ) {
				++$result[ $row['status'] ];
				continue;
			}

			$kept = '' === $row['unmark'] ? $this->held->hold( $row['hold'], false ) : (bool) $this->held->mark_carried( array( $row['unmark'] ), false );
			if ( ! $kept ) {
				++$result['full'];
				continue;
			}

			++$result['added'];
			$done[] = $row['key'];
			$done[] = (string) $row['entry']['id'];
		}

		$this->held->remember( $done );

		/**
		 * Fires after submissions from another server were added to the held list.
		 *
		 * @param array $result added, here, cannot, old and full.
		 */
		do_action( 'axle_read_only_mode_held_added', $result );

		return $result;
	}
}
