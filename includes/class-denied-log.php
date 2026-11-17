<?php
/**
 * Denied log: records the requests this plugin blocked.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The recently denied log behind the Denied tab ("Denied tab details"). One entry per
 * endpoint pattern and "who", capped, with how often the logging level lets it write.
 */
final class Denied_Log {

	const OPTION = 'disable_rest_api_denied_log';

	/**
	 * Keys of ignored entries, key => true. Apart from the log, which every blocked request rewrites,
	 * so a request writing its copy of the log at the same moment can't undo an Ignore.
	 */
	const IGNORED = 'disable_rest_api_denied_ignored';

	/**
	 * Most entries kept; past it one is dropped (make_room()).
	 */
	const CAP = 200;

	/**
	 * At the Normal level, seconds before a known entry is written again.
	 */
	const THROTTLE = 60;

	/**
	 * Logging levels, the default first.
	 */
	const LEVELS = array( 'normal', 'off', 'vigilant' );

	/**
	 * The "who" for logged-out visitors, and for signed-in users with no role (who get their rules).
	 * Same spelling as the Rules tab's URLs; `~` can't start a role slug.
	 */
	const LOGGED_OUT = '~logged-out';

	/**
	 * The logging level preference: 'off', 'normal' or 'vigilant'; anything unknown is Normal.
	 *
	 * @return string
	 */
	public static function level() {
		$level = Preferences::get( 'denied_log' );
		return in_array( $level, self::LEVELS, true ) ? $level : self::LEVELS[0];
	}

	/**
	 * Records one denied request.
	 *
	 * @param array       $settings        Settings the request was judged by.
	 * @param string[]    $roles           The user's role slugs; empty when logged out or role-less.
	 * @param bool        $signed_in       Whether the user is logged in.
	 * @param string|null $route           Route pattern core matched; null if none.
	 * @param string|null $route_namespace The route's namespace.
	 * @param string|null $inside          Path of the request this one ran inside, or null for a main request.
	 * @param int         $now             Unix time.
	 */
	public static function record( array $settings, array $roles, $signed_in, $route, $route_namespace, $inside, $now ) {
		$level = self::level();
		if ( 'off' === $level ) {
			return;
		}

		sort( $roles );
		$key = ( $signed_in ? 'signed-in:' . implode( ',', $roles ) : self::LOGGED_OUT ) . ' ' . $route;
		$log = self::stored();

		if ( isset( $log[ $key ] ) ) {
			if ( 'normal' === $level && $now - (int) ( $log[ $key ]['last'] ?? 0 ) < self::THROTTLE ) {
				return;
			}
			$entry = $log[ $key ];
		} else {
			$entry = array(
				'signed_in' => (bool) $signed_in,
				'roles'     => $roles,
				'route'     => $route,
				'count'     => 0,
				'first'     => $now,
			);
			$log   = self::make_room( $log );
		}

		$entry['count']   = (int) $entry['count'] + 1;
		$entry['last']    = $now;
		$entry['reasons'] = self::reasons( $settings, $roles, $route, $route_namespace );
		$entry['inside']  = $inside;
		$log[ $key ]      = $entry;

		update_option( self::OPTION, $log, false );
	}

	/**
	 * The entries, key => entry, each with whether it's `ignored`; anything malformed is left out.
	 *
	 * @return array
	 */
	public static function entries() {
		$ignored = self::ignored_keys();
		$log     = self::stored();
		foreach ( $log as $key => $entry ) {
			$log[ $key ]['ignored'] = isset( $ignored[ $key ] );
		}
		return $log;
	}

	/**
	 * The log as stored, without the ignored flags; anything malformed is left out.
	 *
	 * @return array
	 */
	private static function stored() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? array_filter( $log, 'is_array' ) : array();
	}

	/**
	 * The ignored keys, key => true.
	 *
	 * @return array
	 */
	private static function ignored_keys() {
		$keys = get_option( self::IGNORED, array() );
		return is_array( $keys ) ? $keys : array();
	}

	/**
	 * The entries the current rules would still block, each with its reasons worked out again from
	 * those rules. An entry allowed since it was logged is left out but kept, so it comes back with
	 * its history if it's blocked again. Call only after the REST routes are registered.
	 *
	 * @param array $settings Current settings.
	 * @return array Key => entry.
	 */
	public static function still_blocked( array $settings ) {
		$server = rest_get_server();
		$server->get_routes(); // Core fills in get_route_options() only while listing the routes.
		$out = array();
		foreach ( self::entries() as $key => $entry ) {
			$route   = isset( $entry['route'] ) && is_string( $entry['route'] ) ? $entry['route'] : null;
			$options = null === $route ? null : $server->get_route_options( $route );
			// An endpoint that's gone has no namespace now; its rules are judged without one.
			$route_namespace = is_array( $options ) && isset( $options['namespace'] ) ? (string) $options['namespace'] : null;
			$roles           = ! empty( $entry['signed_in'] ) && is_array( $entry['roles'] ?? null ) ? $entry['roles'] : array();
			if ( Access::is_allowed( $settings, $roles, $route, $route_namespace ) ) {
				continue;
			}
			$entry['reasons'] = self::reasons( $settings, $roles, $route, $route_namespace );
			$out[ $key ]      = $entry;
		}
		return $out;
	}

	/**
	 * Marks one entry ignored, or not. It stays in the log and keeps counting either way, and an
	 * ignored entry the cap drops is still ignored if it's logged again.
	 *
	 * @param string $key     Entry key.
	 * @param bool   $ignored Whether to ignore it.
	 * @return bool False when there's no such entry (e.g. dropped by the cap since the page loaded).
	 */
	public static function set_ignored( $key, $ignored ) {
		if ( ! isset( self::stored()[ $key ] ) ) {
			return false;
		}
		$keys = self::ignored_keys();
		if ( $ignored ) {
			$keys[ $key ] = true;
		} else {
			unset( $keys[ $key ] );
		}
		update_option( self::IGNORED, $keys, false );
		return true;
	}

	/**
	 * Deletes every entry and forgets which were ignored.
	 */
	public static function clear() {
		delete_option( self::OPTION );
		delete_option( self::IGNORED );
	}

	/**
	 * Leaves room for one more entry under the cap. Logged-out entries go first, the one seen least
	 * recently first: a blocked signed-in user is more likely real breakage, so bots probing every
	 * endpoint can't push those out.
	 *
	 * @param array $log Log entries.
	 * @return array
	 */
	private static function make_room( array $log ) {
		$excess = count( $log ) - self::CAP + 1;
		if ( $excess <= 0 ) {
			return $log;
		}

		$rank = array_map(
			function ( $entry ) {
				return array( ! empty( $entry['signed_in'] ), (int) ( $entry['last'] ?? 0 ) );
			},
			$log
		);
		asort( $rank );

		return array_diff_key( $log, array_slice( $rank, 0, $excess, true ) );
	}

	/**
	 * Why each of the user's rule sets denied the route: role (or LOGGED_OUT) => the deciding rule as
	 * array( level, key ), or null when the role's default decided.
	 *
	 * @param array       $settings        Settings.
	 * @param string[]    $roles           Role slugs; empty means the logged-out rules.
	 * @param string|null $route           Route pattern.
	 * @param string|null $route_namespace Namespace.
	 * @return array
	 */
	private static function reasons( array $settings, array $roles, $route, $route_namespace ) {
		$sets = $roles ? array_intersect_key( (array) ( $settings['roles'] ?? array() ), array_flip( $roles ) ) : array( self::LOGGED_OUT => $settings['logged_out'] ?? null );

		$reasons = array();
		foreach ( $sets as $who => $rules ) {
			$reasons[ $who ] = is_array( $rules ) ? Rule_Evaluator::decided_by( $rules, $route, $route_namespace ) : null;
		}
		return $reasons;
	}
}
