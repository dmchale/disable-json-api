<?php
/**
 * Preferences: the plugin's site-wide preferences option.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `disable_rest_api_preferences` ("Naming"): kept apart from the rules so restoring a
 * revision never rolls them back, and autoloaded since it holds a few small values that a denied
 * request needs. The Settings tab edits them; each value's owner validates what it reads.
 */
final class Preferences {

	const OPTION = 'disable_rest_api_preferences';

	/**
	 * User meta for each admin's own preferences ("Just for you" on the Settings tab).
	 */
	const USER_META = 'disable_rest_api_user_preferences';

	/**
	 * Whether the current admin wants a confirmation before ignoring a Denied entry. On unless they
	 * turned it off.
	 *
	 * @return bool
	 */
	public static function ask_before_ignoring() {
		$mine = get_user_meta( get_current_user_id(), self::USER_META, true );
		return false !== ( is_array( $mine ) ? ( $mine['ask_ignore'] ?? true ) : true );
	}

	/**
	 * Stores the current admin's own preferences, keeping the others.
	 *
	 * @param array $values Key => value, already validated.
	 */
	public static function set_for_user( array $values ) {
		$mine = get_user_meta( get_current_user_id(), self::USER_META, true );
		update_user_meta( get_current_user_id(), self::USER_META, $values + ( is_array( $mine ) ? $mine : array() ) );
	}

	/**
	 * One stored preference, unvalidated.
	 *
	 * @param string $key Preference key.
	 * @return mixed The stored value, or null when unset (or the option is broken).
	 */
	public static function get( $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Stores these preferences, keeping the others.
	 *
	 * @param array $values Key => value, already validated.
	 */
	public static function set( array $values ) {
		update_option( self::OPTION, $values + self::all(), true );
	}

	/**
	 * Every stored preference; an empty array when the option is missing or broken.
	 *
	 * @return array
	 */
	private static function all() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
