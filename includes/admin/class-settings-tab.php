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
 * The Settings tab ("Settings tab details"): "Settings that couldn't be used" (6.6) at
 * the top while that backup exists, Preferences, and History.
 */
final class Settings_Tab {

	/**
	 * History rows per page.
	 */
	const HISTORY_PER_PAGE = 10;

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
	 * The admin-post action, and its nonce action, that restores a version from History.
	 */
	const RESTORE = 'disable_rest_api_restore';

	/**
	 * The admin-post action, and its nonce action, of Start over's "Reset to defaults".
	 */
	const RESET = 'disable_rest_api_reset';

	/**
	 * The admin-post action, and its nonce action, that downloads the settings as a file.
	 */
	const EXPORT = 'disable_rest_api_export';

	/**
	 * The admin-post action, and its nonce action, that uploads a settings file to review.
	 */
	const IMPORT_UPLOAD = 'disable_rest_api_import_upload';

	/**
	 * The admin-post action, and its nonce action, that imports (or cancels) the reviewed file.
	 */
	const IMPORT = 'disable_rest_api_import';

	/**
	 * Largest settings file accepted, in bytes: far above any real site's rules.
	 */
	const IMPORT_MAX_BYTES = 5 * MB_IN_BYTES;

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::EXPORT, array( self::class, 'handle_export' ) );
		add_action( 'admin_post_' . self::IMPORT_UPLOAD, array( self::class, 'handle_import_upload' ) );
		add_action( 'admin_post_' . self::IMPORT, array( self::class, 'handle_import' ) );
		add_action( 'admin_post_' . self::DOWNLOAD_UNUSABLE, array( self::class, 'handle_download_unusable' ) );
		add_action( 'admin_post_' . self::DELETE_UNUSABLE, array( self::class, 'handle_delete_unusable' ) );
		add_action( 'admin_post_' . self::PREFERENCES, array( self::class, 'handle_preferences' ) );
		add_action( 'admin_post_' . self::RESTORE, array( self::class, 'handle_restore' ) );
		add_action( 'admin_post_' . self::RESET, array( self::class, 'handle_reset' ) );
	}

	/**
	 * The settings "Reset to defaults" stores: the fresh-install rules, keeping how the site started
	 * (the migration record, which 7.8's re-import check needs, and the install date). Rules only;
	 * preferences, telemetry and the denied log are separate options and don't change.
	 *
	 * @return array
	 */
	public static function reset_settings() {
		return Settings::defaults() + array_intersect_key( Settings::load(), array_flip( array( 'migration', 'installed' ) ) );
	}

	/**
	 * The export file ("Settings tab details": Export filename): its name and its JSON. The file carries the plugin
	 * version, the schema and when it was exported, which import reads, never the name. Rules only:
	 * the migration record and install date belong to this site, so they stay out.
	 *
	 * @param int $now Unix time.
	 * @return array array( filename, contents ).
	 */
	public static function export_file( $now ) {
		// The first three numbers of the version, x.y.z, e.g. 200 for 2.0.0 (and for 2.0-alpha).
		preg_match_all( '/\d+/', VERSION, $parts );
		$digits = implode( '', array_pad( array_slice( $parts[0], 0, 3 ), 3, '0' ) );

		return array(
			'disable-rest-api_' . $digits . '_' . $now . '.json',
			wp_json_encode(
				array(
					'plugin'         => 'disable-json-api',
					'plugin_version' => VERSION,
					'schema'         => Settings::SCHEMA,
					'exported_at'    => $now,
					'settings'       => array_diff_key( Settings::load(), array_flip( array( 'migration', 'installed' ) ) ),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			),
		);
	}

	/**
	 * Handles Export settings: sends export_file() as a download.
	 */
	public static function handle_export() {
		check_admin_referer( self::EXPORT );
		self::check_capability();
		list( $name, $contents ) = self::export_file( time() );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, never HTML.
		exit;
	}

	/**
	 * Reads an export file: its rules cleaned up (import_rules()) with where it came from, or the key of
	 * the message saying why it can't be imported.
	 *
	 * @param string $json The file's contents.
	 * @return array|string array( 'plugin_version', 'exported_at', 'settings' ), or a message key.
	 */
	public static function read_import( $json ) {
		$file = json_decode( $json, true );
		if ( ! is_array( $file ) || 'disable-json-api' !== ( $file['plugin'] ?? null ) || ! is_array( $file['settings'] ?? null ) ) {
			return 'import-invalid';
		}
		$schema = $file['settings']['schema'] ?? null;
		if ( is_int( $schema ) && $schema > Settings::SCHEMA ) {
			return 'import-newer';
		}
		$settings = self::import_rules( $file['settings'] );
		if ( ! $settings ) {
			return 'import-invalid';
		}
		return array(
			'plugin_version' => is_string( $file['plugin_version'] ?? null ) ? $file['plugin_version'] : '',
			'exported_at'    => is_int( $file['exported_at'] ?? null ) ? $file['exported_at'] : null,
			'settings'       => $settings,
		);
	}

	/**
	 * An imported file's rules with only what the plugin stores (6.1-6.3): a schema, the logged-out
	 * rules and each role's, every entry keeping only true/false defaults and text-keyed true/false
	 * rules. Null when they can't be used. A tampered file can't add anything else, and whatever is
	 * dropped fails closed, as everywhere (6.7).
	 *
	 * @param array $raw The file's settings.
	 * @return array|null
	 */
	private static function import_rules( array $raw ) {
		// Without logged-out rules everyone would be blocked (lockdown); refuse rather than import that.
		if ( ! is_int( $raw['schema'] ?? null ) || ! is_array( $raw['logged_out'] ?? null ) ) {
			return null;
		}
		$entry = function ( array $rules ) {
			$clean = array();
			foreach ( array( 'default', 'all' ) as $key ) {
				if ( is_bool( $rules[ $key ] ?? null ) ) {
					$clean[ $key ] = $rules[ $key ];
				}
			}
			foreach ( array( 'namespaces', 'prefixes', 'routes' ) as $level ) {
				foreach ( is_array( $rules[ $level ] ?? null ) ? $rules[ $level ] : array() as $key => $value ) {
					if ( is_string( $key ) && '' !== $key && is_bool( $value ) ) {
						$clean[ $level ][ $key ] = $value;
					}
				}
			}
			return $clean;
		};

		$settings = array(
			'schema'     => $raw['schema'],
			'logged_out' => $entry( $raw['logged_out'] ),
			'roles'      => array(),
		);
		foreach ( is_array( $raw['roles'] ?? null ) ? $raw['roles'] : array() as $slug => $rules ) {
			if ( is_string( $slug ) && sanitize_key( $slug ) === $slug && '' !== $slug && is_array( $rules ) ) {
				$settings['roles'][ $slug ] = $entry( $rules );
			}
		}
		return Settings::usable( $settings ) ? $settings : null;
	}

	/**
	 * A plugin version fit to show back in a message: plain version text such as 2.3.0 or 2.0-alpha,
	 * otherwise ''. It travels in the URL, so nothing else gets through.
	 *
	 * @param mixed $version The file's plugin_version, or the URL's import_version.
	 * @return string
	 */
	public static function import_version( $version ) {
		return is_string( $version ) && preg_match( '/^[0-9][0-9A-Za-z.+-]{0,19}$/', $version ) ? $version : '';
	}

	/**
	 * Where the reviewed import waits for the current admin, between upload and confirm.
	 *
	 * @return string Transient name.
	 */
	private static function import_key() {
		return 'disable_rest_api_import_' . get_current_user_id();
	}

	/**
	 * Handles the Import upload: reads and checks the file, then holds it for this admin for 10 minutes
	 * and goes back to the tab with its confirm panel open.
	 */
	public static function handle_import_upload() {
		check_admin_referer( self::IMPORT_UPLOAD );
		self::check_capability();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- an upload: checked with is_uploaded_file() and read as data only.
		$upload = isset( $_FILES['import_file'] ) && is_array( $_FILES['import_file'] ) ? $_FILES['import_file'] : array();
		if ( UPLOAD_ERR_OK !== ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $upload['tmp_name'] ?? '' ) ) {
			Admin::redirect( 'import-no-file', 'settings', array(), 'dra-backup' );
		}
		$read = (int) $upload['size'] > self::IMPORT_MAX_BYTES ? 'import-invalid' : self::read_import( (string) file_get_contents( $upload['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local uploaded file.
		if ( is_string( $read ) ) {
			$version = 'import-newer' === $read ? self::import_version( json_decode( (string) file_get_contents( $upload['tmp_name'] ), true )['plugin_version'] ?? '' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local uploaded file.
			Admin::redirect( $read, 'settings', '' === $version ? array() : array( 'import_version' => $version ), 'dra-backup' );
		}
		set_transient( self::import_key(), $read + array( 'name' => sanitize_file_name( (string) ( $upload['name'] ?? '' ) ) ), 10 * MINUTE_IN_SECONDS );
		Admin::redirect( '', 'settings', array( 'import' => 'review' ), 'dra-quick-import' );
	}

	/**
	 * Handles the import confirm panel: Import stores the reviewed rules, keeping this site's migration
	 * record and install date, then goes to Overview; Cancel just forgets the file.
	 */
	public static function handle_import() {
		check_admin_referer( self::IMPORT );
		self::check_capability();
		$review = get_transient( self::import_key() );
		delete_transient( self::import_key() );
		if ( ! empty( $_POST['cancel'] ) ) {
			Admin::redirect( '', 'settings', array(), 'dra-backup' );
		}
		if ( ! is_array( $review ) || ! is_array( $review['settings'] ?? null ) ) {
			Admin::redirect( 'import-expired', 'settings', array(), 'dra-backup' );
		}
		if ( Settings::save( self::import_settings( $review['settings'] ), 'import' ) ) {
			Admin::redirect( 'imported' );
		}
		Admin::redirect( 'no-changes', 'settings' );
	}

	/**
	 * What an import stores: the file's rules, plus this site's own migration record and install date.
	 *
	 * @param array $rules import_rules().
	 * @return array
	 */
	private static function import_settings( array $rules ) {
		return $rules + array_intersect_key( Settings::load(), array_flip( array( 'migration', 'installed' ) ) );
	}

	/**
	 * Handles "Reset to defaults": a save like any other, so the settings it replaces stay in History.
	 * Then goes to Overview, which sums up who can reach what now.
	 */
	public static function handle_reset() {
		check_admin_referer( self::RESET );
		self::check_capability();
		if ( Settings::save( self::reset_settings(), 'reset' ) ) {
			Admin::redirect( 'reset-done' );
		}
		Admin::redirect( 'no-changes', 'settings' );
	}

	/**
	 * Handles Restore: stores a kept version as the new current one, the current settings going into
	 * History first like any save. Restoring a version identical to the current settings writes nothing.
	 */
	public static function handle_restore() {
		check_admin_referer( self::RESTORE );
		self::check_capability();
		$n      = isset( $_POST['version'] ) ? absint( $_POST['version'] ) : 0;
		$target = $n ? Settings::version( $n ) : null;
		// Gone since the page loaded (dropped off at the cap), unreadable, or lockdown.
		if ( ! self::restorable( $target ) ) {
			Admin::redirect( 'restore-unavailable', 'settings' );
		}
		// Then Overview, which sums up who can reach what now, as after a reset.
		if ( Settings::save( $target, 'restore', $n ) ) {
			Admin::redirect( 'restored' );
		}
		Admin::redirect( 'no-changes', 'settings' );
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
		$ask = ! empty( $_POST['ask_ignore'] ); // An unticked checkbox isn't posted.
		if ( ! $changes && Preferences::ask_before_ignoring() === $ask ) {
			Admin::redirect( 'no-changes', 'settings' );
		}
		if ( $changes ) {
			Preferences::set( $changes );
		}
		// Off means nothing blocked is kept, so the log already recorded goes too (Ignored flags included).
		if ( 'off' === ( $changes['denied_log'] ?? '' ) ) {
			Denied_Log::clear();
		}
		if ( Preferences::ask_before_ignoring() !== $ask ) {
			Preferences::set_for_user( array( 'ask_ignore' => $ask ) );
		}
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
		// Only fills in a message; import_version() lets plain version text through and nothing else.
		$newer = self::import_version( isset( $_GET['import_version'] ) ? wp_unslash( $_GET['import_version'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return array(
			'unusable-deleted'    => array( __( 'Deleted the settings that couldn\'t be used.', 'disable-json-api' ), 'success' ),
			'unusable-gone'       => array( __( 'There are no settings that couldn\'t be used to download.', 'disable-json-api' ), 'info' ),
			'preferences-saved'   => array( __( 'Settings saved.', 'disable-json-api' ), 'success' ),
			'no-changes'          => array( __( 'No changes to save.', 'disable-json-api' ), 'info' ),
			'import-no-file'      => array( __( 'Choose a settings file to import.', 'disable-json-api' ), 'error' ),
			'import-invalid'      => array( __( 'That file can\'t be imported: it isn\'t a Disable REST API settings export, or it\'s damaged.', 'disable-json-api' ), 'error' ),
			'import-newer'        => array(
				'' === $newer
					? __( 'This file is from a newer version of Disable REST API. Update the plugin, then import it again.', 'disable-json-api' )
					/* translators: %s: plugin version the file was exported from, e.g. 2.3.0 */
					: sprintf( __( 'This file is from a newer version of Disable REST API (%s). Update the plugin, then import it again.', 'disable-json-api' ), $newer ),
				'error',
			),
			'import-expired'      => array( __( 'That upload has expired. Choose the file again.', 'disable-json-api' ), 'error' ),
			'restore-unavailable' => array( __( 'That version can\'t be restored: it\'s no longer kept, or it can\'t be read.', 'disable-json-api' ), 'error' ),
			'revisions-invalid'   => array( __( 'Nothing was saved: Settings history must be a whole number from 1 to 50.', 'disable-json-api' ), 'error' ),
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
		self::render_history();
		self::render_backup();
		self::render_start_over();
	}

	/**
	 * Prints Preferences: site settings that restoring a revision never rolls back.
	 */
	private static function render_preferences() {
		$level  = Denied_Log::level();
		$levels = array(
			'off'      => array( __( 'Off', 'disable-json-api' ), __( 'Nothing is recorded, and the Denied tab is hidden. Turning it off clears the current log.', 'disable-json-api' ) ),
			'normal'   => array( __( 'Normal', 'disable-json-api' ), __( 'Repeat blocks are counted at most once a minute per entry.', 'disable-json-api' ) ),
			'vigilant' => array( __( 'Vigilant', 'disable-json-api' ), __( 'Every blocked request is counted: use with caution', 'disable-json-api' ), __( 'Vigilant mode writes to the database on every block, which can slow a busy site or one hit by lots of bots.', 'disable-json-api' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Preferences', 'disable-json-api' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-dra-guard>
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
				<?php // Labelled "Just for you" so it isn't mistaken for a site setting. ?>
				<div class="dra-row">
					<span class="dra-who"><?php esc_html_e( 'Just for you', 'disable-json-api' ); ?></span>
					<div>
						<label><input type="checkbox" name="ask_ignore" value="1" aria-describedby="dra-ask-ignore-d"<?php checked( Preferences::ask_before_ignoring() ); ?>> <?php esc_html_e( 'Ask before ignoring an entry on the Denied tab', 'disable-json-api' ); ?></label>
						<p class="dra-desc" id="dra-ask-ignore-d"><?php esc_html_e( 'This only affects your own account.', 'disable-json-api' ); ?></p>
					</div>
				</div>
			</div>
			<p class="dra-line">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'disable-json-api' ); ?></button>
				<?php // Filled by admin.js while the form has unsaved changes; a live region, so it's announced. ?>
				<span class="dra-caution" role="status" data-dra-unsaved-note="<?php esc_attr_e( 'You have unsaved changes', 'disable-json-api' ); ?>"></span>
			</p>
		</form>
		<?php
	}

	/**
	 * History's rows, newest first ("Settings tab details"): one per numbered version,
	 * from the one in use down to the oldest kept, each with how it was made and what that changed.
	 *
	 * @return array[] Each array( 'n' => version number, 'at' => time or null, 'by' => text, 'changes' => lines of text ).
	 */
	public static function history_rows() {
		$versions = array( Settings::current_version() + array( 'settings' => Settings::load() ) );
		foreach ( Settings::revisions() as $revision ) {
			// The version this save made isn't kept when it couldn't be used later (6.6): show it, unreadable.
			if ( end( $versions )['n'] > $revision['n'] + 1 ) {
				$versions[] = array(
					'n'      => $revision['n'] + 1,
					'at'     => $revision['at'],
					'user'   => (int) ( $revision['user'] ?? 0 ),
					'source' => (string) ( $revision['source'] ?? '' ),
				);
			}
			$versions[] = array(
				'n'        => $revision['n'],
				'at'       => $revision['made']['at'] ?? null,
				'user'     => (int) ( $revision['made']['user'] ?? 0 ),
				'source'   => (string) ( $revision['made']['source'] ?? '' ),
				'restored' => $revision['made']['restored'] ?? null,
				'settings' => $revision['settings'],
			);
		}

		$unusable = Settings::unusable();
		$rows     = array();
		foreach ( $versions as $i => $version ) {
			$before = $versions[ $i + 1 ] ?? null;
			$before = $before && $before['n'] === $version['n'] - 1 ? $before : null;
			if ( ! array_key_exists( 'settings', $version ) ) {
				$changes = array( __( 'These settings couldn\'t be used later, so they weren\'t kept', 'disable-json-api' ) );
			} elseif ( 'automatic' === $version['source'] ) {
				$changes = array(
					$unusable && (int) $unusable['at'] === $version['at']
						? self::automatic_change( $unusable )
						: __( 'Went back to an earlier version, because the saved settings couldn\'t be used', 'disable-json-api' ),
				);
			} elseif ( 'migration' === $version['source'] ) {
				$changes = array( __( 'Carried over from version 1.x of the plugin', 'disable-json-api' ) );
			} elseif ( 'install' === $version['source'] ) {
				$changes = array( __( 'Starting settings', 'disable-json-api' ) );
			} else {
				$changes = $before
					? self::changes( $before['settings'] ?? null, $version['settings'] )
					: array( __( 'What changed isn\'t shown: the version before this one is no longer kept', 'disable-json-api' ) );
				$source  = self::source_label( $version['source'] );
				if ( '' !== $source ) {
					$changes[ count( $changes ) - 1 ] .= ' ' . $source;
				}
				if ( is_int( $version['restored'] ?? null ) ) {
					/* translators: %s: version number */
					array_unshift( $changes, sprintf( __( 'Restored version %s', 'disable-json-api' ), number_format_i18n( $version['restored'] ) ) );
				}
			}
			$rows[] = array(
				'n'          => $version['n'],
				'at'         => $version['at'],
				'by'         => self::made_by( $version ),
				'changes'    => $changes,
				'restorable' => $i > 0 && self::restorable( $version['settings'] ?? null ),
				'same'       => $i > 0 && ( $version['settings'] ?? null ) === $versions[0]['settings'],
			);
		}
		return $rows;
	}

	/**
	 * Whether a version can be restored: it can be read, and it isn't lockdown, which would block everyone.
	 *
	 * @param mixed $settings The version's settings.
	 * @return bool
	 */
	private static function restorable( $settings ) {
		return Settings::usable( $settings ) && ! Settings::is_lockdown( $settings );
	}

	/**
	 * Who made a version: "Automatic" for the restore, nobody for the start, otherwise the user.
	 *
	 * @param array $version A version, as history_rows() builds it.
	 * @return string
	 */
	private static function made_by( array $version ) {
		if ( 'automatic' === $version['source'] ) {
			return __( 'Automatic', 'disable-json-api' );
		}
		if ( ! $version['user'] ) {
			return '';
		}
		$user = get_userdata( $version['user'] );
		return $user ? $user->display_name : __( 'A deleted user', 'disable-json-api' );
	}

	/**
	 * What a save changed, one fixed text per change, with the people it changed for in front. Changes
	 * that read the same for several roles share one line, e.g. "Editor, Subscriber: default is now …".
	 *
	 * @param mixed $before Settings before the save.
	 * @param mixed $after  Settings after it.
	 * @return string[]
	 */
	public static function changes( $before, $after ) {
		if ( ! Settings::usable( $before ) || ! Settings::usable( $after ) ) {
			return array( __( 'One of these versions can\'t be read, so what changed can\'t be shown', 'disable-json-api' ) );
		}

		$names   = array_map( 'translate_user_role', wp_roles()->get_names() );
		$modes   = Rules_Tab::modes();
		$who     = array( 'logged_out' => __( 'Logged-out visitors', 'disable-json-api' ) );
		$entries = array(
			// No logged-out rules (lockdown) blocks everything, so it reads as "Block all except what I allow".
			'logged_out' => array( $before['logged_out'] ?? array( 'default' => false ), $after['logged_out'] ?? array( 'default' => false ) ),
		);
		$roles_b = is_array( $before['roles'] ?? null ) ? $before['roles'] : array();
		$roles_a = is_array( $after['roles'] ?? null ) ? $after['roles'] : array();
		foreach ( array_keys( $roles_b + $roles_a ) as $slug ) {
			$who[ 'role:' . $slug ]     = $names[ $slug ] ?? $slug;
			$entries[ 'role:' . $slug ] = array( $roles_b[ $slug ] ?? null, $roles_a[ $slug ] ?? null );
		}

		$lines = array(); // Change text => who it's for.
		foreach ( $entries as $key => list( $b, $a ) ) {
			if ( $b === $a ) {
				continue;
			}
			if ( null === $a ) {
				$lines[ __( 'no longer configured (full access)', 'disable-json-api' ) ][] = $who[ $key ];
				continue;
			}
			if ( null === $b || Rules_Tab::mode( $b ) !== Rules_Tab::mode( $a ) ) {
				/* translators: %s: a default, e.g. "Block all except what I allow" */
				$lines[ sprintf( __( 'default is now "%s"', 'disable-json-api' ), $modes[ Rules_Tab::mode( $a ) ] ) ][] = $who[ $key ];
			}
			$count = self::rules_changed( is_array( $b ) ? $b : array(), is_array( $a ) ? $a : array() );
			if ( $count ) {
				/* translators: %s: number of rules */
				$lines[ sprintf( _n( '%s rule changed', '%s rules changed', $count, 'disable-json-api' ), number_format_i18n( $count ) ) ][] = $who[ $key ];
			}
		}

		$out = array();
		foreach ( $lines as $change => $whos ) {
			/* translators: 1: who it changed for, e.g. "Editor, Subscriber", 2: what changed */
			$out[] = sprintf( __( '%1$s: %2$s', 'disable-json-api' ), implode( ', ', $whos ), $change );
		}
		return $out ? $out : array( __( 'No change to who can reach what', 'disable-json-api' ) );
	}

	/**
	 * How many group, family and endpoint rules differ between two rule sets: added, removed or flipped.
	 *
	 * @param array $before One role's rules before.
	 * @param array $after  The same role's rules after.
	 * @return int
	 */
	private static function rules_changed( array $before, array $after ) {
		$count = 0;
		foreach ( array( 'namespaces', 'prefixes', 'routes' ) as $level ) {
			$b = is_array( $before[ $level ] ?? null ) ? $before[ $level ] : array();
			$a = is_array( $after[ $level ] ?? null ) ? $after[ $level ] : array();
			foreach ( array_keys( $b + $a ) as $key ) {
				$count += ( $b[ $key ] ?? null ) !== ( $a[ $key ] ?? null ) ? 1 : 0;
			}
		}
		return $count;
	}

	/**
	 * Where a save was made, shown after what it changed; nothing for the Rules tab, the usual place.
	 *
	 * @param string $source Settings::save()'s source key.
	 * @return string
	 */
	private static function source_label( $source ) {
		$labels = array(
			'overview'       => __( '(from Overview)', 'disable-json-api' ),
			'denied'         => __( '(from Denied)', 'disable-json-api' ),
			'changed'        => __( '(from What changed)', 'disable-json-api' ),
			'inactive'       => __( '(from Inactive rules)', 'disable-json-api' ),
			'lockdown-reset' => __( '(from the lockdown notice)', 'disable-json-api' ),
			'reset'          => __( '(from Start over)', 'disable-json-api' ),
			'import'         => __( '(from Import)', 'disable-json-api' ),
		);
		return $labels[ $source ] ?? '';
	}

	/**
	 * The "Automatic" row's text: what replaced the settings that couldn't be used (6.6).
	 *
	 * @param array $unusable Settings::unusable().
	 * @return string
	 */
	private static function automatic_change( array $unusable ) {
		switch ( $unusable['in_use'] ) {
			case 'revision':
				return sprintf(
					/* translators: %s: date and time */
					__( 'Went back to the settings in use until %s, because the saved settings couldn\'t be used', 'disable-json-api' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $unusable['revision_at'] )
				);
			case '1x':
				return __( 'Carried your version 1 settings over again, because the saved settings couldn\'t be used', 'disable-json-api' );
			case 'strict':
				return __( 'Blocked everything for logged-out visitors, because the saved settings couldn\'t be used', 'disable-json-api' );
			case 'lockdown':
				return __( 'Locked down the REST API, because neither the saved settings nor anything in History could be used', 'disable-json-api' );
			default:
				return __( 'Went back to the default settings, because the saved settings couldn\'t be used', 'disable-json-api' );
		}
	}

	/**
	 * Prints a version's restore panel, opened under its row like Quick Edit: what restoring would
	 * change compared with now, then Cancel and Restore (a nonce'd POST) bottom right, under the
	 * link that opened it. Works without JavaScript.
	 *
	 * @param array  $row      The version's History row.
	 * @param string $page_url History's page, for Cancel.
	 */
	private static function render_restore( array $row, $page_url ) {
		$current = Settings::load();
		?>
		<section class="dra-restore" aria-labelledby="dra-restore-h-<?php echo esc_attr( $row['n'] ); ?>">
			<h3 id="dra-restore-h-<?php echo esc_attr( $row['n'] ); ?>" tabindex="-1">
				<?php
				echo esc_html(
					null === $row['at']
						/* translators: %s: version number */
						? sprintf( __( 'Restore version %s?', 'disable-json-api' ), number_format_i18n( $row['n'] ) )
						/* translators: 1: version number, 2: date and time */
						: sprintf( __( 'Restore version %1$s, from %2$s?', 'disable-json-api' ), number_format_i18n( $row['n'] ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row['at'] ) )
				);
				?>
			</h3>
			<p><?php esc_html_e( 'Compared with your current settings, this will change:', 'disable-json-api' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( self::changes( $current, Settings::version( $row['n'] ) ) as $line ) : ?>
					<li><?php echo esc_html( $line ); ?></li>
				<?php endforeach; ?>
			</ul>
			<div class="dra-quick-foot">
				<p class="dra-desc"><?php esc_html_e( 'Your current settings are kept in History first, so you can undo this.', 'disable-json-api' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dra-buttons">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::RESTORE ); ?>">
					<input type="hidden" name="version" value="<?php echo esc_attr( $row['n'] ); ?>">
					<?php // The nonce by hand: wp_nonce_field() would repeat its id when every row has a form. ?>
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::RESTORE ) ); ?>">
					<a class="button" href="<?php echo esc_url( $page_url . '#dra-history' ); ?>" data-dra-quick-close><?php esc_html_e( 'Cancel', 'disable-json-api' ); ?></a>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Restore', 'disable-json-api' ); ?></button>
				</form>
			</div>
		</section>
		<?php
	}

	/**
	 * Prints History: 10 rows per page, newest first. Each kept version that differs from now has a
	 * Restore link that opens its panel in place (Close while open), one at a time.
	 */
	private static function render_history() {
		$rows = self::history_rows();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the page shown.
		$paged    = isset( $_GET['history_page'] ) ? absint( $_GET['history_page'] ) : 1;
		$pages    = max( 1, (int) ceil( count( $rows ) / self::HISTORY_PER_PAGE ) );
		$paged    = min( $pages, max( 1, $paged ) );
		$first    = ( $paged - 1 ) * self::HISTORY_PER_PAGE;
		$shown    = array_slice( $rows, $first, self::HISTORY_PER_PAGE );
		$format   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$page_url = 1 === $paged ? Admin::url( 'settings' ) : add_query_arg( 'history_page', $paged, Admin::url( 'settings' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which panel is open without JavaScript; restoring is a nonce'd POST.
		$restore = isset( $_GET['restore'] ) ? absint( $_GET['restore'] ) : 0;
		?>
		<h2 id="dra-history"><?php esc_html_e( 'History', 'disable-json-api' ); ?></h2>
		<p class="dra-desc"><?php esc_html_e( 'Recent saved versions of your rules, newest first.', 'disable-json-api' ); ?></p>
		<div class="dra-scroll">
		<table class="widefat dra-history">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Version', 'disable-json-api' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Saved', 'disable-json-api' ); ?></th>
					<th scope="col"><?php esc_html_e( 'By', 'disable-json-api' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What changed', 'disable-json-api' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'disable-json-api' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $shown as $i => $row ) : ?>
					<?php
					$quick = $row['restorable'] && ! $row['same'];
					$open  = $quick && $row['n'] === $restore;
					// Stripes set here: hidden panel rows would throw off :nth-child.
					$class = trim( ( $i % 2 ? 'dra-alt' : '' ) . ( $open ? ' is-open' : '' ) );
					?>
					<tr<?php echo $class ? ' class="' . esc_attr( $class ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped. ?>>
						<td><?php echo esc_html( number_format_i18n( $row['n'] ) ); ?></td>
						<td><?php echo null === $row['at'] ? '' : esc_html( wp_date( $format, $row['at'] ) ); ?></td>
						<td><?php echo esc_html( $row['by'] ); ?></td>
						<td><?php echo implode( '<br>', array_map( 'esc_html', $row['changes'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each line escaped. ?></td>
						<td>
							<?php if ( 0 === $first + $i ) : ?>
								<span class="dra-current"><?php esc_html_e( 'Current', 'disable-json-api' ); ?></span>
							<?php elseif ( $row['same'] ) : ?>
								<span class="dra-desc"><?php esc_html_e( 'Same as now', 'disable-json-api' ); ?></span>
							<?php elseif ( $quick ) : ?>
								<a href="<?php echo esc_url( $open ? $page_url . '#dra-history' : add_query_arg( 'restore', $row['n'], $page_url ) . '#dra-quick-' . $row['n'] ); ?>" data-dra-quick="dra-quick-<?php echo esc_attr( $row['n'] ); ?>" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="dra-quick-<?php echo esc_attr( $row['n'] ); ?>">
									<span class="dra-quick-label" data-dra-open="<?php esc_attr_e( 'Restore', 'disable-json-api' ); ?>" data-dra-close="<?php esc_attr_e( 'Close', 'disable-json-api' ); ?>"><?php echo $open ? esc_html__( 'Close', 'disable-json-api' ) : esc_html__( 'Restore', 'disable-json-api' ); ?></span><span class="screen-reader-text">
										<?php
										/* translators: %s: version number */
										echo esc_html( sprintf( __( 'version %s', 'disable-json-api' ), number_format_i18n( $row['n'] ) ) );
										?>
									</span>
								</a>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $quick ) : ?>
						<tr class="dra-quick" id="dra-quick-<?php echo esc_attr( $row['n'] ); ?>"<?php echo $open ? '' : ' hidden'; ?>>
							<?php // The panel starts under "Saved" and runs to the end, so its buttons sit under the link. ?>
							<td class="dra-quick-gutter"></td>
							<td colspan="4"><?php self::render_restore( $row, $page_url ); ?></td>
						</tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
		Admin::render_pager(
			count( $rows ),
			self::HISTORY_PER_PAGE,
			$paged,
			__( 'History pages', 'disable-json-api' ),
			function ( $page ) {
				return add_query_arg( 'history_page', $page, Admin::url( 'settings' ) ) . '#dra-history';
			}
		);
	}

	/**
	 * Prints Backup and transfer: Export, and Import, whose confirm panel opens under it once a file
	 * has been uploaded and checked.
	 */
	private static function render_backup() {
		$example = self::export_file( time() )[0];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the panel; importing is a nonce'd POST.
		$review = isset( $_GET['import'] ) ? get_transient( self::import_key() ) : false;
		?>
		<h2 id="dra-backup"><?php esc_html_e( 'Backup and transfer', 'disable-json-api' ); ?></h2>
		<div class="dra-box">
			<div class="dra-row">
				<span class="dra-who"><?php esc_html_e( 'Export', 'disable-json-api' ); ?></span>
				<div>
					<p class="dra-line-30"><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', self::EXPORT, admin_url( 'admin-post.php' ) ), self::EXPORT ) ); ?>"><?php esc_html_e( 'Export settings', 'disable-json-api' ); ?></a></p>
					<p class="dra-desc">
						<?php
						printf(
							/* translators: %s: example filename */
							esc_html__( 'Downloads your rules as a file, for example %s. Keep it as a backup, or import it on another site.', 'disable-json-api' ),
							'<code>' . esc_html( $example ) . '</code>'
						);
						?>
					</p>
				</div>
			</div>
			<div class="dra-row">
				<label class="dra-who" for="dra-import-file"><?php esc_html_e( 'Import', 'disable-json-api' ); ?></label>
				<div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="dra-line">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::IMPORT_UPLOAD ); ?>">
						<?php // The nonce by hand: wp_nonce_field()'s id is already used by the Preferences form. ?>
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::IMPORT_UPLOAD ) ); ?>">
						<input type="file" id="dra-import-file" name="import_file" accept=".json,application/json" required aria-describedby="dra-import-d">
						<button type="submit" class="button"><?php esc_html_e( 'Import…', 'disable-json-api' ); ?></button>
					</form>
					<p class="dra-desc" id="dra-import-d"><?php esc_html_e( 'Replaces your rules after you confirm. Your current settings are kept in History first.', 'disable-json-api' ); ?><br><?php esc_html_e( 'Files from older versions are upgraded; files from newer versions can\'t be imported.', 'disable-json-api' ); ?></p>
					<?php
					if ( is_array( $review ) && is_array( $review['settings'] ?? null ) ) {
						self::render_import( $review );
					}
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the import confirm panel, open under the Import row: the file, where it came from, and
	 * what importing would change, then Cancel and Import bottom right.
	 *
	 * @param array $review The checked file, as held between upload and confirm.
	 */
	private static function render_import( array $review ) {
		$current = Settings::load();
		$after   = self::import_settings( $review['settings'] );
		$same    = $current === $after;
		?>
		<div class="dra-quick" id="dra-quick-import">
			<section class="dra-restore" aria-labelledby="dra-import-h">
				<h3 id="dra-import-h"><?php esc_html_e( 'Import these settings?', 'disable-json-api' ); ?></h3>
				<p>
					<code><?php echo esc_html( $review['name'] ); ?></code><br>
					<span class="dra-desc">
						<?php
						echo esc_html(
							null === $review['exported_at']
								/* translators: %s: plugin version */
								? sprintf( __( 'Exported from version %s', 'disable-json-api' ), $review['plugin_version'] )
								/* translators: 1: plugin version, 2: date and time */
								: sprintf( __( 'Exported from version %1$s on %2$s', 'disable-json-api' ), $review['plugin_version'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $review['exported_at'] ) )
						);
						?>
					</span>
				</p>
				<?php if ( $same ) : ?>
					<p><?php esc_html_e( 'These are the same as your current settings, so there\'s nothing to import.', 'disable-json-api' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'It replaces all of your rules. Compared with your current settings, this will change:', 'disable-json-api' ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( self::changes( $current, $after ) as $line ) : ?>
							<li><?php echo esc_html( $line ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<div class="dra-quick-foot">
					<p class="dra-desc"><?php echo $same ? '' : esc_html__( 'Your current settings are kept in History first, so you can undo this.', 'disable-json-api' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dra-buttons">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::IMPORT ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::IMPORT ) ); ?>">
						<?php // A real submit, so the held file is forgotten (not just the panel hidden). ?>
						<button type="submit" name="cancel" value="1" class="button"><?php echo $same ? esc_html__( 'Close', 'disable-json-api' ) : esc_html__( 'Cancel', 'disable-json-api' ); ?></button>
						<?php if ( ! $same ) : ?>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Import', 'disable-json-api' ); ?></button>
						<?php endif; ?>
					</form>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Prints Start over: "Reset to defaults…" opens a confirm panel under it, Quick Edit style, listing
	 * what would change. Nothing to offer when the rules already are the defaults.
	 */
	private static function render_start_over() {
		$current = Settings::load();
		$reset   = self::reset_settings();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only opens the panel without JavaScript; resetting is a nonce'd POST.
		$open = isset( $_GET['reset'] ) && $current !== $reset;
		$url  = Admin::url( 'settings' );
		?>
		<h2 id="dra-start-over"><?php esc_html_e( 'Start over', 'disable-json-api' ); ?></h2>
		<div class="dra-box">
			<div class="dra-row">
				<span class="dra-who"><?php esc_html_e( 'Reset to defaults', 'disable-json-api' ); ?></span>
				<div>
					<p class="dra-desc"><?php esc_html_e( 'Puts every rule back the way a fresh install starts: logged-out visitors can reach everything except user accounts, and no role is configured. Your current settings are kept in History, so this can be undone.', 'disable-json-api' ); ?></p>
					<?php if ( $current === $reset ) : ?>
						<p><?php esc_html_e( 'Your rules already are the defaults.', 'disable-json-api' ); ?></p>
					<?php else : ?>
						<p>
							<a class="button dra-button-delete" href="<?php echo esc_url( $open ? $url . '#dra-start-over' : add_query_arg( 'reset', '1', $url ) . '#dra-quick-reset' ); ?>" data-dra-quick="dra-quick-reset" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="dra-quick-reset">
								<span class="dra-quick-label" data-dra-open="<?php esc_attr_e( 'Reset to defaults…', 'disable-json-api' ); ?>" data-dra-close="<?php esc_attr_e( 'Close', 'disable-json-api' ); ?>"><?php echo $open ? esc_html__( 'Close', 'disable-json-api' ) : esc_html__( 'Reset to defaults…', 'disable-json-api' ); ?></span>
							</a>
						</p>
						<div class="dra-quick" id="dra-quick-reset"<?php echo $open ? '' : ' hidden'; ?>>
							<section class="dra-restore" aria-labelledby="dra-reset-h">
								<h3 id="dra-reset-h" tabindex="-1"><?php esc_html_e( 'Reset all rules to the defaults?', 'disable-json-api' ); ?></h3>
								<p><?php esc_html_e( 'Compared with your current settings, this will change:', 'disable-json-api' ); ?></p>
								<ul class="ul-disc">
									<?php foreach ( self::changes( $current, $reset ) as $line ) : ?>
										<li><?php echo esc_html( $line ); ?></li>
									<?php endforeach; ?>
								</ul>
								<p><?php esc_html_e( 'Your preferences, usage-data setting and denied log don\'t change.', 'disable-json-api' ); ?></p>
								<div class="dra-quick-foot">
									<p class="dra-desc"><?php esc_html_e( 'Your current settings are kept in History first, so you can undo this.', 'disable-json-api' ); ?></p>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dra-buttons">
										<input type="hidden" name="action" value="<?php echo esc_attr( self::RESET ); ?>">
										<?php // The nonce by hand: wp_nonce_field()'s id is already used by the Preferences form. ?>
										<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::RESET ) ); ?>">
										<a class="button" href="<?php echo esc_url( $url . '#dra-start-over' ); ?>" data-dra-quick-close><?php esc_html_e( 'Cancel', 'disable-json-api' ); ?></a>
										<button type="submit" class="button button-primary dra-button-danger"><?php esc_html_e( 'Reset to defaults', 'disable-json-api' ); ?></button>
									</form>
								</div>
							</section>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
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
