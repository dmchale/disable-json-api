<?php
/**
 * Settings: reads the rules option.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads `disable_rest_api_rules` (rules model 6, 6.6, 6.7). Broken settings never fail open.
 */
final class Settings {

	const OPTION = 'disable_rest_api_rules';

	/**
	 * Newest settings schema this code understands.
	 */
	const SCHEMA = 1;

	/**
	 * The 1.x option, only ever read (rollback safety).
	 */
	const OPTION_1X = 'disable_rest_api_options';

	/**
	 * Where corrupt or newer-schema settings are set aside, never autoloaded (6.6).
	 */
	const OPTION_UNUSABLE = 'disable_rest_api_rules_unusable';

	/**
	 * The settings to enforce.
	 *
	 * Shortcut: corrupt or newer-schema settings go straight to lockdown, with no restore from a
	 * revision and no notice. Upgrade when revisions land (6.6).
	 *
	 * @return array
	 */
	public static function load() {
		// get_option() returns false both for a missing row and for one that doesn't unserialize,
		// so a sentinel default tells "missing" (normal) apart from "corrupt" (6.6).
		$missing = new \stdClass();
		$stored  = get_option( self::OPTION, $missing );

		if ( $stored === $missing ) {
			return self::first_run( $missing );
		}

		if ( ! is_array( $stored ) || ! isset( $stored['schema'] ) || ! is_int( $stored['schema'] ) || $stored['schema'] > self::SCHEMA ) {
			return self::set_aside();
		}

		return $stored;
	}

	/**
	 * Moves the unusable stored value, byte for byte, to its backup and stores lockdown in its place,
	 * so the next load stays locked down instead of treating the site as new (6.6). Leaves the value
	 * where it is if an earlier backup exists or the backup write fails: nothing is ever destroyed,
	 * and loading it locks down again anyway.
	 *
	 * @return array Lockdown settings.
	 */
	private static function set_aside() {
		global $wpdb;

		// get_option() can't return a value that doesn't unserialize, so read the stored bytes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the raw row, once, only when the settings are unusable.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		if ( null !== $raw && add_option( self::OPTION_UNUSABLE, $raw, '', false ) ) {
			update_option( self::OPTION, self::lockdown(), true );
		}

		return self::lockdown();
	}

	/**
	 * Migrates the 1.x option, or uses fresh defaults when there's none or it's unusable, and
	 * stores the result so the first run happens once (7.6, 7.9, 7.10).
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function first_run( $missing ) {
		$old      = get_option( self::OPTION_1X, $missing );
		$settings = $old === $missing ? null : Migration::from_1x( $old, wp_roles()->is_role( 'none' ), time() );
		$settings = $settings ?? self::defaults();

		// A failed write (DB error, read-only replica) still enforces this result; the next load retries.
		add_option( self::OPTION, $settings, '', true );

		return $settings;
	}

	/**
	 * Fresh-install settings: logged-out users denied everything, every role unmanaged (rules model 1).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'schema'     => self::SCHEMA,
			'logged_out' => array( 'default' => false ),
			'roles'      => array(),
		);
	}

	/**
	 * Denies everyone: Access treats a missing `logged_out` entry and a missing `roles` list as deny (6.7).
	 * Multisite super admins still pass, since the dispatch hook lets them through first.
	 *
	 * @return array
	 */
	private static function lockdown() {
		return array( 'schema' => self::SCHEMA );
	}
}
