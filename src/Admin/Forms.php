<?php
/**
 * Forms the site screen and the network screen share.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Admin;

use AryanX\Axle\ReadOnlyMode\Freezer;
use AryanX\Axle\ReadOnlyMode\Green;
use AryanX\Axle\ReadOnlyMode\Scopes;

defined( 'ABSPATH' ) || exit;

/**
 * The freeze form and one-button forms, for either admin-post.php (a site) or
 * network admin's edit.php (the network).
 */
final class Forms {

	/**
	 * Prints the form that starts a freeze.
	 *
	 * @param string        $post_url            Where the form posts.
	 * @param string        $action              Action name, also the nonce action.
	 * @param string        $title               Heading and button text.
	 * @param string        $visitor_placeholder Placeholder of the visitor message field.
	 * @param callable|null $extra_rows          Prints extra table rows, such as which sites.
	 * @param bool|null     $green_available     Show the "Until the smoke test passes" option: true when Smoke Test is active, false to show it greyed out. Null leaves it out (the network freeze).
	 */
	public static function freeze( string $post_url, string $action, string $title, string $visitor_placeholder, ?callable $extra_rows = null, ?bool $green_available = null ): void {
		?>
		<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="axle-card axle-rom-form">
			<h2 class="axle-card__title"><?php echo esc_html( $title ); ?></h2>
			<?php wp_nonce_field( $action ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="task" value="freeze">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="axle-rom-reason"><?php esc_html_e( 'Reason', 'axle-read-only-mode' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="axle-rom-reason" name="reason" placeholder="<?php esc_attr_e( 'Moving to the new server', 'axle-read-only-mode' ); ?>">
						<p class="description"><?php esc_html_e( 'Shown to logged-in users who try to save something.', 'axle-read-only-mode' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="axle-rom-visitor-message"><?php esc_html_e( 'Message for visitors', 'axle-read-only-mode' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="axle-rom-visitor-message" name="visitor_message" placeholder="<?php echo esc_attr( $visitor_placeholder ); ?>">
						<p class="description"><?php esc_html_e( 'Shown when a visitor sends a comment, form or order. Leave empty for the default.', 'axle-read-only-mode' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Freeze', 'axle-read-only-mode' ); ?></th>
					<td>
						<fieldset class="axle-rom-scopes">
							<legend class="screen-reader-text"><?php esc_html_e( 'What to freeze', 'axle-read-only-mode' ); ?></legend>
							<?php foreach ( Scopes::all() as $slug => $scope ) : ?>
								<div class="axle-choice axle-rom-scope">
									<label>
										<input type="radio" name="freeze_scope" value="<?php echo esc_attr( $slug ); ?>" aria-describedby="<?php echo esc_attr( 'axle-rom-scope-' . $slug . '-description' ); ?>" <?php checked( Scopes::default_scope(), $slug ); ?>>
										<strong><?php echo esc_html( $scope['label'] ); ?></strong>
									</label>
									<p class="description" id="<?php echo esc_attr( 'axle-rom-scope-' . $slug . '-description' ); ?>"><?php echo esc_html( $scope['description'] ); ?></p>
								</div>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Start', 'axle-read-only-mode' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Start', 'axle-read-only-mode' ); ?></legend>
							<label><input type="radio" name="when" value="now" checked> <?php esc_html_e( 'Now', 'axle-read-only-mode' ); ?></label><br>
							<label><input type="radio" name="when" value="later"> <?php esc_html_e( 'At', 'axle-read-only-mode' ); ?></label>
							<label class="screen-reader-text" for="axle-rom-start"><?php esc_html_e( 'Start time', 'axle-read-only-mode' ); ?></label>
							<input type="datetime-local" id="axle-rom-start" name="start" min="<?php echo esc_attr( wp_date( 'Y-m-d\TH:i' ) ); ?>">
							<p class="description">
								<?php
								/* translators: %s: site time zone. */
								echo esc_html( sprintf( __( 'Site time zone: %s', 'axle-read-only-mode' ), wp_timezone_string() ) );
								?>
							</p>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="axle-rom-minutes"><?php esc_html_e( 'End after', 'axle-read-only-mode' ); ?></label></th>
					<td>
						<select id="axle-rom-minutes" name="minutes">
							<?php foreach ( Freezer::durations() as $minutes ) : ?>
								<option value="<?php echo esc_attr( (string) $minutes ); ?>" <?php selected( Freezer::default_duration(), $minutes ); ?>><?php echo esc_html( ToolsPage::duration_label( $minutes ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'With an end time, a failed deploy cannot leave the site frozen.', 'axle-read-only-mode' ); ?></p>
					</td>
				</tr>
				<?php if ( null !== $green_available ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Or end when', 'axle-read-only-mode' ); ?></th>
						<td>
							<label><input type="checkbox" name="until_green" value="1" id="axle-rom-until-green" aria-describedby="axle-rom-until-green-help" <?php disabled( ! $green_available ); ?>> <?php esc_html_e( 'The smoke test passes', 'axle-read-only-mode' ); ?></label>
							<p class="description" id="axle-rom-until-green-help">
								<?php
								if ( $green_available ) {
									/* translators: %s: length, e.g. "2 hours". */
									echo esc_html( sprintf( __( 'Asks Axle Smoke Test for a run now and ends the freeze on the first green result. A run that is not green keeps the site frozen, and Smoke Test can roll an update back meanwhile. It ends after %s whatever happens. This replaces the end time above.', 'axle-read-only-mode' ), ToolsPage::duration_label( Green::max_minutes() ) ) );
								} else {
									esc_html_e( 'Needs Axle Smoke Test. Activate it to end a freeze when your pages pass their checks.', 'axle-read-only-mode' );
								}
								?>
							</p>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Also pause', 'axle-read-only-mode' ); ?></th>
					<td>
						<label><input type="checkbox" name="visitors" value="1" checked> <?php esc_html_e( 'Visitor submissions: comments, contact forms, checkouts and sign-ups', 'axle-read-only-mode' ); ?></label><br>
						<label><input type="checkbox" name="cron" value="1" checked> <?php esc_html_e( 'Scheduled tasks (they run when the freeze ends)', 'axle-read-only-mode' ); ?></label>
						<p class="description"><?php esc_html_e( 'Visitor submissions are content, so they stay open when you freeze settings and code only. Content only holds every scheduled task except update checks. Settings and code only holds just those.', 'axle-read-only-mode' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Exempt', 'axle-read-only-mode' ); ?></th>
					<td><label><input type="checkbox" name="exempt_me" value="1"> <?php esc_html_e( 'Let me keep editing', 'axle-read-only-mode' ); ?></label></td>
				</tr>
				<?php
				if ( $extra_rows ) {
					$extra_rows();
				}
				?>
			</table>
			<div class="axle-confirm" id="axle-rom-freeze-confirm" role="group" aria-labelledby="axle-rom-freeze-confirm-text" hidden>
				<p id="axle-rom-freeze-confirm-text"></p>
				<div class="axle-actions">
					<button type="button" class="button button-primary" data-axle-rom-confirm-yes><?php esc_html_e( 'Freeze anyway', 'axle-read-only-mode' ); ?></button>
					<button type="button" class="button" data-axle-rom-confirm-no><?php esc_html_e( 'Go back', 'axle-read-only-mode' ); ?></button>
				</div>
			</div>
			<?php submit_button( $title ); ?>
		</form>
		<?php
	}

	/**
	 * Prints a one-button form that runs a task.
	 *
	 * @param string $post_url Where the form posts.
	 * @param string $action   Action name, also the nonce action.
	 * @param string $task     Task name.
	 * @param string $label    Button text.
	 * @param string $style    primary or secondary.
	 * @param array  $fields   Extra hidden fields.
	 */
	public static function button( string $post_url, string $action, string $task, string $label, string $style, array $fields = array() ): void {
		?>
		<form method="post" action="<?php echo esc_url( $post_url ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="task" value="<?php echo esc_attr( $task ); ?>">
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<button type="submit" class="button button-<?php echo esc_attr( $style ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
