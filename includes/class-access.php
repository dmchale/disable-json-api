<?php
/**
 * Access: combines a user's roles into one decision.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Most permissive role wins (multi-role precedence, rules model 1, 6.2, 6.6).
 * Multisite super admins aren't handled here; the dispatch hook lets them through first.
 */
final class Access {

	/**
	 * Whether a user with these roles may reach a route.
	 *
	 * @param array       $settings        Settings (`logged_out`, `roles`).
	 * @param string[]    $roles           The user's role slugs on this site; empty when logged out or
	 *                                     logged in with no role, which both use the `logged_out` rules.
	 * @param string|null $route           Route pattern core matched; null if none.
	 * @param string|null $route_namespace The route's namespace from core's record; null or '' if none.
	 * @return bool
	 */
	public static function is_allowed( array $settings, array $roles, $route, $route_namespace ) {
		// Only a wrapper: each request inside a batch is judged on its own (spec 3, 6.4).
		if ( '/batch/v1' === $route ) {
			return true;
		}

		if ( empty( $roles ) ) {
			return self::role_allows( $settings['logged_out'] ?? null, $route, $route_namespace );
		}

		// A missing or broken roles list would make every role look unmanaged, so deny instead.
		if ( ! isset( $settings['roles'] ) || ! is_array( $settings['roles'] ) ) {
			return false;
		}

		foreach ( $roles as $role ) {
			if ( ! array_key_exists( $role, $settings['roles'] ) ) {
				return true; // Unmanaged role: full access.
			}
			if ( self::role_allows( $settings['roles'][ $role ], $route, $route_namespace ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one rules entry allows a route; a malformed entry denies.
	 *
	 * @param mixed       $rules           One role's rules.
	 * @param string|null $route           Route pattern.
	 * @param string|null $route_namespace Namespace.
	 * @return bool
	 */
	private static function role_allows( $rules, $route, $route_namespace ) {
		return is_array( $rules ) && Rule_Evaluator::is_allowed( $rules, $route, $route_namespace );
	}
}
