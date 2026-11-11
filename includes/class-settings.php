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
 * Loads `disable_rest_api_rules` (rules model 6, 6.6, 6.7). Broken settings fall back to
 * the last configuration the admin chose, never to whatever happens to be left.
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
	 * The pre-1.6 option, never migrated: its presence only selects the strict defaults (7.9).
	 */
	const OPTION_PRE_16 = 'DRA_route_whitelist';

	/**
	 * The settings to enforce.
	 *
	 * Shortcut: there are no revisions yet, so unusable settings skip fallback steps 1 (restore the
	 * latest usable revision) and 4 (lockdown when none is usable), and no notice is shown. Add them
	 * when revisions land (6.6).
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
			return self::set_aside( $missing );
		}

		return $stored;
	}

	/**
	 * Moves the unusable stored value, byte for byte, to its backup (replacing an older one) and stores
	 * the fallback in its place, so the next load uses that instead of treating the site as new (6.6).
	 * If the backup can't be written, the fallback is used for this request only and the value stays
	 * where it is: nothing is destroyed.
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function set_aside( $missing ) {
		global $wpdb;

		// get_option() can't return a value that doesn't unserialize, so read the stored bytes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the raw row, once, only when the settings are unusable.
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$settings = self::from_scratch( $missing );

		if ( null !== $raw ) {
			update_option( self::OPTION_UNUSABLE, $raw, false );
			// update_option() also returns false when the backup already held this value, so check what's stored.
			if ( get_option( self::OPTION_UNUSABLE ) === $raw ) {
				update_option( self::OPTION, $settings, true );
			}
		}

		return $settings;
	}

	/**
	 * Stores the settings a site starts from, so the first run happens once (7.6).
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function first_run( $missing ) {
		$settings = self::from_scratch( $missing );

		// A failed write (DB error, read-only replica) still enforces this result; the next load retries.
		add_option( self::OPTION, $settings, '', true );

		return $settings;
	}

	/**
	 * The settings a site starts from with no usable 2.0 settings: the 1.x option migrated, the strict
	 * defaults when 1.x data exists but can't be migrated, otherwise the fresh defaults (7.6, 7.9, 7.10).
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function from_scratch( $missing ) {
		$old = get_option( self::OPTION_1X, $missing );
		if ( $old !== $missing ) {
			return Migration::from_1x( $old, wp_roles()->is_role( 'none' ), time() ) ?? self::strict_defaults();
		}

		return get_option( self::OPTION_PRE_16, $missing ) === $missing ? self::defaults() : self::strict_defaults();
	}

	/**
	 * Fresh-install settings: logged-out users can reach everything except the user endpoints, and
	 * every role is unmanaged (rules model 1, fresh-install default).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'schema'     => self::SCHEMA,
			'logged_out' => array(
				'default'  => true,
				'prefixes' => array( '/wp/v2/users' => false ),
			),
			'roles'      => array(),
		);
	}

	/**
	 * Settings for 1.x data that can't be migrated: logged-out users denied everything, as 1.x did,
	 * and every role unmanaged (7.9, 7.10).
	 *
	 * @return array
	 */
	public static function strict_defaults() {
		return array(
			'schema'     => self::SCHEMA,
			'logged_out' => array( 'default' => false ),
			'roles'      => array(),
		);
	}
}
