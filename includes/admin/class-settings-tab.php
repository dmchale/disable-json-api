<?php
/**
 * Admin: the Settings tab.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Settings tab ("Settings tab details"). So far only "Settings that couldn't be used"
 * (6.6), shown at the top while that backup exists, with Download and Delete.
 */
final class Settings_Tab {

	/**
	 * The admin-post action, and its nonce action, that downloads the unusable settings.
	 */
	const DOWNLOAD_UNUSABLE = 'disable_rest_api_download_unusable';

	/**
	 * The admin-post action, and its nonce action, that deletes the unusable settings.
	 */
	const DELETE_UNUSABLE = 'disable_rest_api_delete_unusable';

	/**
	 * The admin-post action, and its nonce action, of the Preferences form.
	 */
	const PREFERENCES = 'disable_rest_api_preferences';

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::DOWNLOAD_UNUSABLE, array( self::class, 'handle_download_unusable' ) );
		add_action( 'admin_post_' . self::DELETE_UNUSABLE, array( self::class, 'handle_delete_unusable' ) );
		add_action( 'admin_post_' . self::PREFERENCES, array( self::class, 'handle_preferences' ) );
	}

	/**
	 * Handles the Preferences form. An invalid revisions count refuses the whole save (6.6: refused,
	 * never clamped), and a save that changes nothing writes nothing.
	 */
	public static function handle_preferences() {
		check_admin_referer( self::PREFERENCES );
		self::check_capability();
		$revisions = filter_var(
			isset( $_POST['revisions'] ) && is_string( $_POST['revisions'] ) ? wp_unslash( $_POST['revisions'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as a whole number right here.
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => Settings::MAX_REVISIONS,
				),
			)
		);
		if ( false === $revisions ) {
			Admin::redirect( 'revisions-invalid', 'settings' );
		}
		$level = isset( $_POST['denied_log'] ) ? sanitize_key( wp_unslash( $_POST['denied_log'] ) ) : '';

		$changes = array();
		// Stored only when changed, so an untouched field keeps following WordPress's revision setting.
		if ( Settings::revisions_to_keep() !== $revisions ) {
			$changes['revisions'] = $revisions;
		}
		if ( in_array( $level, Denied_Log::LEVELS, true ) && Denied_Log::level() !== $level ) {
			$changes['denied_log'] = $level;
		}
		if ( ! $changes ) {
			Admin::redirect( 'no-changes', 'settings' );
		}
		Preferences::set( $changes );
		Admin::redirect( 'preferences-saved', 'settings' );
	}

	/**
	 * Refuses the request unless the user can change these settings. Each handler checks its nonce
	 * itself first, where PHPCS can see it.
	 */
	private static function check_capability() {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
	}

	/**
	 * Handles Download: sends the stored bytes exactly as they were set aside, as a file.
	 */
	public static function handle_download_unusable() {
		check_admin_referer( self::DOWNLOAD_UNUSABLE );
		self::check_capability();
		$unusable = Settings::unusable();
		if ( ! $unusable ) {
			Admin::redirect( 'unusable-gone', 'settings' );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Disposition: attachment; filename="disable-rest-api_unusable_' . (int) $unusable['at'] . '.txt"' );
		echo $unusable['raw']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain-text download of the stored bytes, never HTML.
		exit;
	}

	/**
	 * Handles Delete: removes the backup, and with it the record the restore notice reads (6.6).
	 */
	public static function handle_delete_unusable() {
		check_admin_referer( self::DELETE_UNUSABLE );
		self::check_capability();
		delete_option( Settings::OPTION_UNUSABLE );
		Admin::redirect( 'unusable-deleted', 'settings' );
	}

	/**
	 * Messages a form handler can ask for after redirecting back (Admin::notice()).
	 *
	 * @return array Key => array( text, type ).
	 */
	public static function notices() {
		return array(
			'unusable-deleted'  => array( __( 'Deleted the settings that couldn\'t be used.', 'disable-json-api' ), 'success' ),
			'unusable-gone'     => array( __( 'There are no settings that couldn\'t be used to download.', 'disable-json-api' ), 'info' ),
			'preferences-saved' => array( __( 'Settings saved.', 'disable-json-api' ), 'success' ),
			'no-changes'        => array( __( 'No changes to save.', 'disable-json-api' ), 'info' ),
			'revisions-invalid' => array( __( 'Nothing was saved: Settings history must be a whole number from 1 to 50.', 'disable-json-api' ), 'error' ),
		);
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );
		$unusable = Settings::unusable();
		if ( $unusable ) {
			self::render_unusable( $unusable );
		}
		self::render_preferences();
		?>
		<p><?php esc_html_e( 'The rest of this tab is not built yet.', 'disable-json-api' ); ?></p>
		<?php
	}

	/**
	 * Prints Preferences: site settings that restoring a revision never rolls back.
	 */
	private static function render_preferences() {
		$level  = Denied_Log::level();
		$levels = array(
			'off'      => array( __( 'Off', 'disable-json-api' ), __( 'Nothing is recorded, and the Denied tab stays empty.', 'disable-json-api' ) ),
			'normal'   => array( __( 'Normal', 'disable-json-api' ), __( 'Repeat blocks are counted at most once a minute per entry.', 'disable-json-api' ) ),
			'vigilant' => array( __( 'Vigilant', 'disable-json-api' ), __( 'Every blocked request is counted: use with caution', 'disable-json-api' ), __( 'Vigilant mode writes to the database on every block, which can slow a busy site or one hit by lots of bots.', 'disable-json-api' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Preferences', 'disable-json-api' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::PREFERENCES ); ?>">
			<?php wp_nonce_field( self::PREFERENCES ); ?>
			<div class="dra-box">
				<div class="dra-row">
					<label class="dra-who" for="dra-revisions"><?php esc_html_e( 'Settings history', 'disable-json-api' ); ?></label>
					<div>
						<?php
						printf(
							/* translators: %s: number field */
							esc_html__( 'Keep the last %s saved versions (1 to 50)', 'disable-json-api' ),
							'<input type="number" id="dra-revisions" name="revisions" class="small-text" min="1" max="' . esc_attr( Settings::MAX_REVISIONS ) . '" step="1" required value="' . esc_attr( Settings::revisions_to_keep() ) . '">'
						);
						?>
					</div>
				</div>
				<div class="dra-row" id="dra-denied-log">
					<span class="dra-who" id="dra-denied-log-h"><?php esc_html_e( 'Denied log', 'disable-json-api' ); ?></span>
					<div role="radiogroup" aria-labelledby="dra-denied-log-h">
						<?php foreach ( $levels as $value => $label ) : ?>
							<p class="dra-radio">
								<label><input type="radio" name="denied_log" value="<?php echo esc_attr( $value ); ?>" aria-describedby="dra-log-<?php echo esc_attr( $value ); ?>"<?php checked( $level, $value ); ?>> <strong><?php echo esc_html( $label[0] ); ?></strong><?php echo Denied_Log::LEVELS[0] === $value ? ' <span class="dra-tag">' . esc_html__( 'Default', 'disable-json-api' ) . '</span>' : ''; ?></label>
								<span class="dra-desc" id="dra-log-<?php echo esc_attr( $value ); ?>"><?php if ( isset( $label[2] ) ) : // A choice with a real downside: the caution first, then why. ?>
											<span class="dra-caution"><?php echo esc_html( $label[1] ); ?><span class="dashicons dashicons-warning" aria-hidden="true"></span></span><br><?php echo esc_html( $label[2] ); ?>
										<?php else : ?>
											<?php echo esc_html( $label[1] ); ?>
										<?php endif; ?>
									</span>
							</p>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'disable-json-api' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Prints "Settings that couldn't be used": what happened, when, what's in use instead, Download and Delete.
	 *
	 * @param array $unusable Settings::unusable().
	 */
	private static function render_unusable( array $unusable ) {
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$in_use  = array(
			'revision' => sprintf(
				/* translators: %s: date and time */
				__( 'The settings that were in use until %s, from History', 'disable-json-api' ),
				wp_date( $format, (int) $unusable['revision_at'] )
			),
			'1x'       => __( 'Your version 1 settings, carried over again', 'disable-json-api' ),
			'strict'   => __( 'Logged-out visitors blocked from everything, and full access for roles', 'disable-json-api' ),
			'defaults' => __( 'The default settings', 'disable-json-api' ),
		);
		$confirm = __( 'Delete the settings that couldn\'t be used?', 'disable-json-api' ) . "\n\n"
			. __( 'They can\'t be brought back after this, so download them first if you might need them. The notice about them goes away too. The settings in use now don\'t change.', 'disable-json-api' );
		?>
		<section class="dra-box dra-unusable" id="unusable" aria-labelledby="dra-unusable-h">
			<h2 id="dra-unusable-h"><?php esc_html_e( 'Settings that couldn\'t be used', 'disable-json-api' ); ?></h2>
			<dl class="dra-facts">
				<dt><?php esc_html_e( 'What happened', 'disable-json-api' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						'newer' === $unusable['reason']
							? __( 'They were saved by a newer version of this plugin, in a format this version can\'t read.', 'disable-json-api' )
							: __( 'The saved settings are damaged and couldn\'t be read.', 'disable-json-api' )
					);
					?>
				</dd>
				<dt><?php esc_html_e( 'Set aside', 'disable-json-api' ); ?></dt>
				<dd><?php echo esc_html( wp_date( $format, (int) $unusable['at'] ) ); ?></dd>
				<?php if ( isset( $in_use[ $unusable['in_use'] ] ) ) : ?>
					<dt><?php esc_html_e( 'Instead using', 'disable-json-api' ); ?></dt>
					<dd><?php echo esc_html( $in_use[ $unusable['in_use'] ] ); ?></dd>
				<?php endif; ?>
			</dl>
			<div class="dra-actions">
				<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', self::DOWNLOAD_UNUSABLE, admin_url( 'admin-post.php' ) ), self::DOWNLOAD_UNUSABLE ) ); ?>"><?php esc_html_e( 'Download', 'disable-json-api' ); ?></a>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-dra-confirm="<?php echo esc_attr( $confirm ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_UNUSABLE ); ?>">
					<?php wp_nonce_field( self::DELETE_UNUSABLE ); ?>
					<button type="submit" class="button dra-button-delete"><?php esc_html_e( 'Delete…', 'disable-json-api' ); ?></button>
				</form>
			</div>
			<?php if ( 'lockdown' === $unusable['in_use'] ) : ?>
				<p class="dra-desc"><?php esc_html_e( 'They\'re kept so nothing is lost. If you contact support, attach the downloaded file.', 'disable-json-api' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
