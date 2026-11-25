<?php
/**
 * Route catalog: the site's endpoints as a real REST request sees them.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Some plugins register endpoints only during REST requests: WooCommerce starts its Store API only
 * outside wp-admin and loads some namespaces only when a request asks for them. An admin page asking
 * the REST server for its routes misses those, which is what kept 1.x's settings page blind to them.
 *
 * So the settings page has the admin's browser ask the REST index (`/wp-json/`) once, with our marker
 * parameter. The index is how clients discover a site's endpoints, so plugins load everything for it.
 * Last on `rest_pre_dispatch`, after any lazy loading, we store the route list there and answer with a
 * short summary instead of the index. Admin screens read the stored list, merged with what the admin
 * page sees itself ("Endpoint list from a REST request").
 */
final class Route_Catalog {

	/**
	 * Array( 'at' => time, 'fingerprint' => string, 'routes' => route pattern => namespace ).
	 * Not autoloaded: only our admin screens read it.
	 */
	const OPTION = 'disable_rest_api_routes';

	/**
	 * The query parameter that asks the REST index to store the list.
	 */
	const PARAM = 'disable_rest_api_routes';

	/**
	 * After this long the list is refreshed even if nothing it depends on changed, for plugins whose
	 * endpoints follow their own settings.
	 */
	const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * The merged list for this page load: array( REST server it was read from, routes ).
	 *
	 * @var array|null
	 */
	private static $routes = null;

	/**
	 * Adds the hook. Same priority as Dispatch_Guard, added after it, so the guard has already let the
	 * request through (an administrator always gets through).
	 */
	public static function register() {
		add_filter( 'rest_pre_dispatch', array( self::class, 'maybe_capture' ), Dispatch_Guard::PRIORITY, 3 );
	}

	/**
	 * Stores the route list when an administrator's browser asks the REST index for it.
	 *
	 * @param mixed            $result  Result from earlier filters.
	 * @param \WP_REST_Server  $server  REST server.
	 * @param \WP_REST_Request $request Request being dispatched.
	 * @return mixed The unchanged result, or a short summary in place of the index.
	 */
	public static function maybe_capture( $result, $server, $request ) {
		if ( null !== $result || '/' !== $request->get_route() || null === $request->get_param( self::PARAM ) || ! wp_is_serving_rest_request() ) {
			return $result;
		}
		// The same people who can change the settings, who are never blocked (Dispatch_Guard).
		if ( ! is_super_admin() && ! current_user_can( 'manage_options' ) ) {
			return $result;
		}
		$before = get_option( self::OPTION );
		$routes = self::capture( $server );
		return new \WP_REST_Response(
			array(
				'routes'  => count( $routes ),
				'changed' => ! is_array( $before['routes'] ?? null ) || array_keys( $before['routes'] ) !== array_keys( $routes ),
			)
		);
	}

	/**
	 * Stores the server's routes as the catalog.
	 *
	 * @param \WP_REST_Server $server REST server.
	 * @return array Route pattern => namespace.
	 */
	public static function capture( \WP_REST_Server $server ) {
		$routes = self::read( $server );
		update_option(
			self::OPTION,
			array(
				'at'          => time(),
				'fingerprint' => self::fingerprint(),
				'routes'      => $routes,
			),
			false
		);
		self::$routes = null;
		return $routes;
	}

	/**
	 * What the list depends on: active plugins (network-activated too), theme, WordPress and this plugin.
	 *
	 * @return string
	 */
	public static function fingerprint() {
		return md5(
			(string) wp_json_encode(
				array(
					(array) get_option( 'active_plugins', array() ),
					is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
					get_stylesheet(),
					get_template(),
					get_bloginfo( 'version' ),
					VERSION,
				)
			)
		);
	}

	/**
	 * Whether the stored list is current: captured since anything it depends on last changed, and
	 * within MAX_AGE. Only then is it complete enough to say an endpoint doesn't exist.
	 *
	 * @return bool
	 */
	public static function is_complete() {
		$stored = get_option( self::OPTION );
		return is_array( $stored['routes'] ?? null )
			&& self::fingerprint() === ( $stored['fingerprint'] ?? null )
			&& (int) ( $stored['at'] ?? 0 ) > time() - self::MAX_AGE;
	}

	/**
	 * The site's endpoints: the stored list (even an outdated one) plus whatever this page load
	 * registered itself, since some endpoints exist only in wp-admin. Loads the REST server.
	 *
	 * @return array Route pattern => namespace ('' for routes without one, like `/`).
	 */
	public static function routes() {
		$server = rest_get_server();
		// Per server object: a page load has one; the tests replace it between tests.
		if ( null === self::$routes || self::$routes[0] !== $server ) {
			$stored       = get_option( self::OPTION );
			self::$routes = array( $server, self::read( $server ) + ( is_array( $stored['routes'] ?? null ) ? array_map( 'strval', $stored['routes'] ) : array() ) );
		}
		return self::$routes[1];
	}

	/**
	 * A route's namespace, or null when the site doesn't have the route.
	 *
	 * @param string|null $route Route pattern.
	 * @return string|null
	 */
	public static function route_namespace( $route ) {
		return null === $route ? null : ( self::routes()[ $route ] ?? null );
	}

	/**
	 * Loads js/routes.js, which asks the REST index to store the list: on its own while the list isn't
	 * current, and when the Rules tab's Refresh button is pressed.
	 *
	 * @param bool $reload Whether the page reloads after an automatic refresh, to show the full list.
	 */
	public static function enqueue_refresh( $reload ) {
		$handle = 'disable-rest-api-routes';
		if ( wp_script_is( $handle ) ) {
			return; // Our settings page asked first, and it reloads; the upgrade notice there doesn't change that.
		}
		wp_enqueue_script( $handle, plugins_url( 'js/routes.js', __DIR__ ), array(), VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			$handle,
			'window.draRoutes = ' . wp_json_encode(
				array(
					'url'    => add_query_arg( self::PARAM, '1', rest_url( '/' ) ),
					'nonce'  => wp_create_nonce( 'wp_rest' ),
					'auto'   => ! self::is_complete(),
					'reload' => $reload,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * When the stored list was captured, or null if it never was.
	 *
	 * @return int|null
	 */
	public static function captured_at() {
		$at = get_option( self::OPTION )['at'] ?? null;
		return null === $at ? null : (int) $at;
	}

	/**
	 * Route pattern => namespace, from the server.
	 *
	 * @param \WP_REST_Server $server REST server.
	 * @return array
	 */
	private static function read( \WP_REST_Server $server ) {
		$routes = array();
		foreach ( array_keys( $server->get_routes() ) as $route ) { // Also fills in get_route_options().
			$routes[ (string) $route ] = (string) ( $server->get_route_options( $route )['namespace'] ?? '' );
		}
		return $routes;
	}
}
