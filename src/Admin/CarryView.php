<?php
/**
 * Moving held submissions to another server, on Tools > Read-Only Mode.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Admin;

use AryanX\Axle\ReadOnlyMode\Carry;
use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Integrations\ContactForm7;
use AryanX\Axle\ReadOnlyMode\Integrations\GravityForms;

defined( 'ABSPATH' ) || exit;

/**
 * The buttons and the preview for taking held submissions to a new server. The
 * caller checks the nonce and the capability before any of the handlers here.
 */
final class CarryView {

	/**
	 * Prints what the old server sees: how far the download got, and the buttons.
	 *
	 * @param array[] $entries The held list.
	 */
	public static function download_controls( array $entries ): void {
		if ( ! $entries ) {
			return;
		}

		$carried = count(
			array_filter(
				$entries,
				static function ( array $entry ): bool {
					return ! empty( $entry['carried'] );
				}
			)
		);
		$new     = count( $entries ) - $carried;
		?>
		<h3 class="axle-rom-carry__title"><?php esc_html_e( 'Moving to a new server?', 'axle-read-only-mode' ); ?></h3>
		<?php if ( $carried ) : ?>
			<p class="axle-rom-carry__status">
				<?php
				/* translators: %d: number of submissions. */
				echo esc_html( sprintf( _n( '%d is in a file you downloaded and will not be sent from this site.', '%d are in a file you downloaded and will not be sent from this site.', $carried, 'axle-read-only-mode' ), $carried ) );
				if ( $new ) {
					/* translators: %d: number of submissions. */
					echo ' ' . esc_html( sprintf( _n( '%d more since you downloaded.', '%d more since you downloaded.', $new, 'axle-read-only-mode' ), $new ) );
				}
				?>
			</p>
		<?php else : ?>
			<p><?php esc_html_e( 'Download what is held and add it on the new site. What you download is not sent from this site, so nobody gets it twice.', 'axle-read-only-mode' ); ?></p>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'The file holds names, email addresses and messages. Keep it private, and delete it once you have added it.', 'axle-read-only-mode' ); ?></p>
		<div class="axle-actions">
			<?php
			if ( ! $carried ) {
				self::button( 'carry_download', __( 'Download for the new server', 'axle-read-only-mode' ) );
			} else {
				if ( $new ) {
					self::button( 'carry_download', __( 'Download the new ones', 'axle-read-only-mode' ) );
				}
				self::button( 'carry_download', __( 'Download all again', 'axle-read-only-mode' ), array( 'carry_all' => '1' ) );
				self::button( 'carry_send_here', __( 'Send them here after all', 'axle-read-only-mode' ) );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Prints what the new server sees: the file picker.
	 */
	public static function upload_form(): void {
		?>
		<details class="axle-rom-carry">
			<summary class="button"><?php esc_html_e( 'Add submissions from the old server', 'axle-read-only-mode' ); ?></summary>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( ToolsPage::page_url() ); ?>">
				<?php wp_nonce_field( ToolsPage::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( ToolsPage::ACTION ); ?>">
				<input type="hidden" name="task" value="carry_preview">
				<p>
					<label for="axle-rom-carry-file"><?php esc_html_e( 'File you downloaded from the old server', 'axle-read-only-mode' ); ?></label><br>
					<input type="file" id="axle-rom-carry-file" name="carry_file" accept=".json,application/json" required>
				</p>
				<p class="description"><?php esc_html_e( 'You see what is in it before anything is added.', 'axle-read-only-mode' ); ?></p>
				<button type="submit" class="button"><?php esc_html_e( 'Check the file', 'axle-read-only-mode' ); ?></button>
			</form>
		</details>
		<?php
	}

	/**
	 * Reads the uploaded file from its temporary path. It is not moved or kept.
	 *
	 * @return string|\WP_Error The text, or why it could not be read.
	 */
	public static function uploaded() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The caller checked the nonce. Only the temporary path, error and size are used.
		$file = isset( $_FILES['carry_file'] ) && is_array( $_FILES['carry_file'] ) ? $_FILES['carry_file'] : array();
		$path = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$code = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

		if ( UPLOAD_ERR_INI_SIZE === $code || UPLOAD_ERR_FORM_SIZE === $code || (int) ( $file['size'] ?? 0 ) > Carry::max_bytes() ) {
			return new \WP_Error( 'axle_read_only_mode_carry_size', __( 'The file is too big. Nothing was added.', 'axle-read-only-mode' ) );
		}

		if ( UPLOAD_ERR_OK !== $code || '' === $path || ! is_uploaded_file( $path ) ) {
			return new \WP_Error( 'axle_read_only_mode_carry_upload', __( 'The file did not upload. Choose it and try again.', 'axle-read-only-mode' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- PHP's own temporary upload, not a remote address.
		return (string) file_get_contents( $path );
	}

	/**
	 * Prints what adding a file would do. Nothing is written.
	 *
	 * The file travels back with the form, so the site never stores it.
	 *
	 * @param Held   $held The held list.
	 * @param string $text The file's content.
	 */
	public static function preview( Held $held, string $text ): void {
		$carry   = new Carry( $held );
		$entries = $carry->read( $text );
		if ( is_wp_error( $entries ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $entries->get_error_message() ) );
			return;
		}

		$rows   = $carry->plan( $entries );
		$counts = array_merge(
			array(
				'add'    => 0,
				'here'   => 0,
				'cannot' => 0,
				'old'    => 0,
				'full'   => 0,
			),
			array_count_values( array_column( $rows, 'status' ) )
		);
		$forms  = count(
			array_filter(
				$entries,
				static function ( array $entry ): bool {
					return 'comment' !== $entry['type'];
				}
			)
		);
		?>
		<section class="axle-card axle-rom-preview" aria-labelledby="axle-rom-preview-title">
			<h2 class="axle-card__title" id="axle-rom-preview-title"><?php esc_html_e( 'What is in the file', 'axle-read-only-mode' ); ?></h2>
			<p>
				<?php
				/* translators: %d: number of comments. */
				$comments = sprintf( _n( '%d comment', '%d comments', count( $entries ) - $forms, 'axle-read-only-mode' ), count( $entries ) - $forms );
				/* translators: %d: number of form entries. */
				$form_entries = sprintf( _n( '%d form entry', '%d form entries', $forms, 'axle-read-only-mode' ), $forms );
				/* translators: 1: e.g. "3 comments", 2: e.g. "2 form entries", 3: number to add, 4: number already here, 5: number that cannot be placed. */
				echo esc_html( sprintf( __( '%1$s and %2$s. To add: %3$d. Already here: %4$d. Cannot be placed: %5$d.', 'axle-read-only-mode' ), $comments, $form_entries, $counts['add'], $counts['here'], $counts['cannot'] ) );
				?>
			</p>
			<?php if ( $counts['full'] ) : ?>
				<p>
					<?php
					/* translators: %d: number of submissions. */
					echo esc_html( sprintf( __( 'The held list is full, so %d do not fit now. Add the file again after the others are sent.', 'axle-read-only-mode' ), $counts['full'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $rows ) : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Submissions in the file', 'axle-read-only-mode' ); ?>">
				<table class="wp-list-table widefat striped table-view-list axle-rom-preview-list">
					<thead>
						<tr>
							<th scope="col" class="column-primary"><?php esc_html_e( 'From', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Sent', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What', 'axle-read-only-mode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'On this site', 'axle-read-only-mode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td class="column-primary">
									<strong><?php echo esc_html( (string) ( $row['hold']['author'] ?? $row['entry']['author'] ) ); ?></strong>
									<br><?php echo esc_html( (string) ( $row['hold']['email'] ?? $row['entry']['email'] ) ); ?>
									<?php foreach ( self::about_sender( $row ) as $line ) : ?>
										<br><?php echo esc_html( $line ); ?>
									<?php endforeach; ?>
									<?php AxleUi::toggle_row(); ?>
								</td>
								<td data-colname="<?php esc_attr_e( 'Sent', 'axle-read-only-mode' ); ?>"><?php echo wp_kses( ToolsPage::time_tag( (int) $row['entry']['time'] ), Html::allowed() ); ?></td>
								<td data-colname="<?php esc_attr_e( 'What', 'axle-read-only-mode' ); ?>">
									<em><?php echo esc_html( self::type_label( (string) $row['entry']['type'] ) ); ?></em>
									<?php foreach ( self::text_lines( $row['entry'] ) as $line ) : ?>
										<br><?php echo esc_html( $line ); ?>
									<?php endforeach; ?>
								</td>
								<td data-colname="<?php esc_attr_e( 'On this site', 'axle-read-only-mode' ); ?>"><?php echo esc_html( self::status_label( $row ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( ToolsPage::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( ToolsPage::ACTION ); ?>">
				<textarea name="carry_file_text" hidden><?php echo esc_textarea( $text ); ?></textarea>
				<?php if ( $counts['old'] ) : ?>
					<p>
						<label>
							<input type="checkbox" name="carry_old" value="1">
							<?php
							/* translators: 1: number of submissions, 2: number of days. */
							echo esc_html( sprintf( __( 'Also add the %1$d sent more than %2$d days ago', 'axle-read-only-mode' ), $counts['old'], Held::retention_days() ) );
							?>
						</label>
					</p>
				<?php endif; ?>
				<div class="axle-actions">
					<?php if ( $counts['add'] ) : ?>
						<button type="submit" class="button button-primary" name="task" value="carry_add">
							<?php
							/* translators: %d: number of submissions. */
							echo esc_html( sprintf( _n( 'Add %d submission', 'Add %d submissions', $counts['add'], 'axle-read-only-mode' ), $counts['add'] ) );
							?>
						</button>
					<?php elseif ( $counts['old'] ) : ?>
						<button type="submit" class="button button-primary" name="task" value="carry_add"><?php esc_html_e( 'Add submissions', 'axle-read-only-mode' ); ?></button>
					<?php endif; ?>
					<?php if ( $counts['cannot'] ) : ?>
						<button type="submit" class="button" name="task" value="carry_unplaced"><?php esc_html_e( 'Download the ones that cannot be placed', 'axle-read-only-mode' ); ?></button>
					<?php endif; ?>
					<a href="<?php echo esc_url( ToolsPage::page_url() ); ?>"><?php esc_html_e( 'Cancel', 'axle-read-only-mode' ); ?></a>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Sends a file to the browser. Never written to disk, never cached.
	 *
	 * @param string $json The file's content.
	 * @param string $name Name before the date.
	 */
	public static function send( string $json, string $name ): void {
		nocache_headers();
		header( 'Cache-Control: no-store, max-age=0' );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name . '-' . gmdate( 'Y-m-d-His' ) . '.json' ) . '"' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- To the response, not to disk.
		file_put_contents( 'php://output', $json );
		exit;
	}

	/**
	 * A one-button form for a task.
	 *
	 * @param string $task   Task.
	 * @param string $label  Button text.
	 * @param array  $fields Extra fields.
	 */
	private static function button( string $task, string $label, array $fields = array() ): void {
		Forms::button( admin_url( 'admin-post.php' ), ToolsPage::ACTION, $task, $label, 'secondary', $fields );
	}

	/**
	 * The web address a comment links its name to, and the account it will be posted as.
	 *
	 * @param array $row Row from Carry::plan().
	 * @return string[]
	 */
	private static function about_sender( array $row ): array {
		$lines = array();
		$url   = (string) ( $row['hold']['url'] ?? $row['entry']['url'] ?? '' );
		if ( '' !== $url ) {
			$lines[] = $url;
		}

		$user = empty( $row['hold']['user'] ) ? false : get_userdata( (int) $row['hold']['user'] );
		if ( $user ) {
			/* translators: %s: user name. */
			$lines[] = sprintf( __( 'Signed in as %s', 'axle-read-only-mode' ), $user->user_login );
		}

		return $lines;
	}

	/**
	 * The whole text as it will arrive, tags and all: nothing is cut or hidden before someone adds it.
	 *
	 * @param array $entry Entry from Carry::read().
	 * @return string[]
	 */
	public static function text_lines( array $entry ): array {
		if ( empty( $entry['data'] ) ) {
			return array( (string) ( $entry['content'] ?? '' ) );
		}

		$lines = array();
		foreach ( (array) $entry['data'] as $name => $value ) {
			if ( '_' !== substr( (string) $name, 0, 1 ) ) {
				$lines[] = $name . ': ' . ( is_array( $value ) ? implode( ', ', $value ) : (string) $value );
			}
		}

		return $lines;
	}

	/**
	 * Words for a kind of submission.
	 *
	 * @param string $type Entry type.
	 * @return string
	 */
	private static function type_label( string $type ): string {
		$labels = array(
			'comment'          => __( 'Comment', 'axle-read-only-mode' ),
			ContactForm7::TYPE => 'Contact Form 7',
			GravityForms::TYPE => 'Gravity Forms',
		);

		return $labels[ $type ] ?? $type;
	}

	/**
	 * Words for what happens to one entry.
	 *
	 * @param array $row Row from Carry::plan().
	 * @return string
	 */
	public static function status_label( array $row ): string {
		switch ( $row['status'] ) {
			case 'add':
				return __( 'Will be added', 'axle-read-only-mode' );
			case 'here':
				return __( 'Already here', 'axle-read-only-mode' );
			case 'old':
				return __( 'Older than the retention period', 'axle-read-only-mode' );
			case 'full':
				return __( 'The held list is full', 'axle-read-only-mode' );
		}

		/* translators: %s: why. */
		return sprintf( __( 'Cannot be placed. %s', 'axle-read-only-mode' ), (string) $row['reason'] );
	}
}
