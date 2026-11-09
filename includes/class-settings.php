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
	 * The settings to enforce.
	 *
	 * Shortcut: a missing option gets fresh defaults in memory only, with no 1.x migration and
	 * nothing written; corrupt or newer-schema settings go straight to lockdown, with no restore
	 * from a revision and no notice. Upgrade when the migration and revisions land (6.6, 7).
	 *
	 * @return array
	 */
	public static function load() {
		// get_option() returns false both for a missing row and for one that doesn't unserialize,
		// so a sentinel default tells "missing" (normal) apart from "corrupt" (6.6).
		$missing = new \stdClass();
		$stored  = get_option( self::OPTION, $missing );

		if ( $stored === $missing ) {
			return self::defaults();
		}

		if ( ! is_array( $stored ) || ! isset( $stored['schema'] ) || ! is_int( $stored['schema'] ) || $stored['schema'] > self::SCHEMA ) {
			return self::lockdown();
		}

		return $stored;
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
