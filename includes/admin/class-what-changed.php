<?php
/**
 * What changed: the endpoints 1.x let through that 2.0 blocks, after an upgrade.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The fail-closed report ("What changed" tab). For each role 1.x managed (default deny),
 * the site's endpoints minus that role's 1.x snapshot are what 1.x let through and 2.0 blocks. The
 * list is frozen the first time it's worked out; each entry's state is then read from the settings:
 * allowed again (the rules allow it now, wherever that was done), kept blocked (stored beside the
 * migration info), or still to review.
 */
final class What_Changed {

	/**
	 * The frozen list: array( 'at' => time, 'lists' => who => route patterns ). Not autoloaded, and
	 * not part of the settings, so restoring an older version can't unfreeze it.
	 */
	const OPTION = 'disable_rest_api_changed';

	/**
	 * Works the list out from the 1.x option. Pure: the caller supplies the routes and roles.
	 *
	 * @param mixed    $old    The `disable_rest_api_options` value.
	 * @param array    $routes Route pattern => namespace, the site's endpoints now.
	 * @param string[] $roles  Role slugs that exist on the site.
	 * @return array Who (Rules_Tab::VISITORS or a role slug) => route patterns, in core's order; only
	 *               roles with something listed.
	 */
	public static function build( $old, array $routes, array $roles ) {
		if ( ! is_array( $old ) || ! is_array( $old['roles'] ?? null ) ) {
			return array();
		}
		// Endpoints with no group have no setting (6.4), so they can't be allowed again.
		$routes = array_filter( $routes, 'strlen' );

		$lists = array();
		foreach ( $old['roles'] as $slug => $entry ) {
			$slug = (string) $slug;
			$who  = 'none' === $slug ? Rules_Tab::VISITORS : $slug;
			// "Allow everything" lost nothing; a role that's gone affects nobody.
			if ( ( is_array( $entry ) && true === ( $entry['default_allow'] ?? null ) ) || ( Rules_Tab::VISITORS !== $who && ! in_array( $slug, $roles, true ) ) ) {
				continue;
			}
			// Every route that existed at the last 1.x save is a key, allowed or not (1.x stored them esc_html()-encoded, 6.3).
			$snapshot = array();
			foreach ( is_array( $entry['allow_list'] ?? null ) ? $entry['allow_list'] : array() as $key => $allowed ) {
				$snapshot[ htmlspecialchars_decode( (string) $key, ENT_QUOTES ) ] = true;
			}
			$changed = array_values( array_map( 'strval', array_keys( array_diff_key( $routes, $snapshot ) ) ) );
			if ( $changed ) {
				$lists[ $who ] = $changed;
			}
		}
		return $lists;
	}

	/**
	 * The frozen list, worked out and stored on the first call after a 1.x migration. Needs the REST
	 * routes, so only call it on our settings page. Nothing for a site that wasn't migrated.
	 *
	 * @return array Who => route patterns.
	 */
	public static function lists() {
		if ( ! isset( Settings::load()['migration'] ) ) {
			return array();
		}
		$frozen = get_option( self::OPTION );
		if ( is_array( $frozen['lists'] ?? null ) ) {
			return $frozen['lists'];
		}

		$server = rest_get_server();
		$routes = array();
		foreach ( array_keys( $server->get_routes() ) as $route ) {
			$routes[ (string) $route ] = (string) ( $server->get_route_options( $route )['namespace'] ?? '' );
		}
		// Roles that can change these settings always have full access, so nothing changed for them.
		$lists = self::build( get_option( Settings::OPTION_1X ), $routes, array_diff( array_keys( wp_roles()->get_names() ), Admin::locked_roles() ) );
		add_option(
			self::OPTION,
			array(
				'at'    => time(),
				'lists' => $lists,
			),
			'',
			false
		);
		return $lists;
	}

	/**
	 * The endpoints kept blocked, from the settings: who => route patterns.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public static function kept( array $settings ) {
		$kept = $settings['migration']['kept'] ?? array();
		return is_array( $kept ) ? array_filter( $kept, 'is_array' ) : array();
	}

	/**
	 * One entry's state: 'allowed' when the current rules allow it, else 'kept' when it was kept
	 * blocked, else 'review'.
	 *
	 * @param array  $settings        Settings.
	 * @param string $who             Rules_Tab::VISITORS or a role slug.
	 * @param string $route           Route pattern.
	 * @param string $route_namespace Its namespace.
	 * @return string
	 */
	public static function state( array $settings, $who, $route, $route_namespace ) {
		if ( Access::is_allowed( $settings, Rules_Tab::VISITORS === $who ? array() : array( $who ), $route, $route_namespace ) ) {
			return 'allowed';
		}
		return in_array( $route, self::kept( $settings )[ $who ] ?? array(), true ) ? 'kept' : 'review';
	}

	/**
	 * The frozen list with each entry's state, leaving out endpoints the site no longer has.
	 *
	 * @return array Who => route pattern => array( namespace, state ).
	 */
	public static function entries() {
		$lists = self::lists();
		if ( ! $lists ) {
			return array(); // Without loading the REST server, for every site that wasn't migrated.
		}
		$settings = Settings::load();
		$server   = rest_get_server();
		$server->get_routes(); // Core fills in get_route_options() only while listing the routes.
		$out = array();
		foreach ( $lists as $who => $routes ) {
			foreach ( (array) $routes as $route ) {
				$options = $server->get_route_options( $route );
				if ( empty( $options['namespace'] ) ) {
					continue; // Gone since the list was frozen.
				}
				$out[ $who ][ $route ] = array( $options['namespace'], self::state( $settings, (string) $who, $route, $options['namespace'] ) );
			}
		}
		return $out;
	}

	/**
	 * How many entries are still to review; the tab shows while there are any.
	 *
	 * @return int
	 */
	public static function to_review() {
		$count = 0;
		foreach ( self::entries() as $entries ) {
			foreach ( $entries as list( , $state ) ) {
				$count += 'review' === $state ? 1 : 0;
			}
		}
		return $count;
	}
}
