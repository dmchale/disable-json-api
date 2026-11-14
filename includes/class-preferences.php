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
