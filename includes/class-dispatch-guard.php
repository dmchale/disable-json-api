<?php
/**
 * Dispatch guard: enforces the rules on every REST dispatch.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks `rest_pre_dispatch`, which fires for top-level requests, `_embed` sub-requests, nested
 * dispatches and each batch sub-request (spec 2 and 3, internal dispatch policy).
 */
final class Dispatch_Guard {

	/**
	 * Last in line, so we judge whatever earlier filters returned (enforcement runs late).
	 */
	const PRIORITY = PHP_INT_MAX;

	/**
	 * Adds the hook.
	 */
	public static function register() {
		add_filter( 'rest_pre_dispatch', array( self::class, 'check' ), self::PRIORITY, 3 );
	}

	/**
	 * Denies the dispatch unless the current user may reach the route.
	 *
	 * @param mixed            $result  Result from earlier filters; null to let core dispatch.
	 * @param \WP_REST_Server  $server  REST server.
	 * @param \WP_REST_Request $request Request being dispatched.
	 * @return mixed The unchanged result, or an error response that denies the request.
	 */
	public static function check( $result, $server, $request ) {
		// Already failing (an error, or an error response like ours): pass it through untouched.
		if ( is_wp_error( $result ) || ( $result instanceof \WP_HTTP_Response && $result->is_error() ) ) {
			return $result;
		}

		/**
		 * Whether to also check dispatches outside a REST HTTP request, e.g. `rest_do_request()`
		 * while rendering a page. Off by default: that's the site talking to itself.
		 *
		 * @param bool             $check   Whether to check this internal dispatch.
		 * @param \WP_REST_Request $request Request being dispatched.
		 */
		if ( ! wp_is_serving_rest_request() && ! apply_filters( 'disable_rest_api_check_internal_requests', false, $request ) ) {
			return $result;
		}

		/**
		 * Whether to skip the plugin entirely for this dispatch. Fires once per checked dispatch,
		 * so `_embed`, batch and nested sub-requests each get their own call.
		 *
		 * @param bool             $bypass  Whether to let this dispatch through unchecked.
		 * @param \WP_REST_Request $request Request being dispatched.
		 */
		if ( apply_filters( 'disable_rest_api_bypass', self::legacy_bypass(), $request ) ) {
			return $result;
		}

		// Super admins, and anyone who can change these settings (Admin::CAPABILITY), always get full access (rules model 1).
		if ( is_super_admin() || current_user_can( 'manage_options' ) ) {
			return $result;
		}

		// A failed matcher is our problem, not an endpoint, so it's denied without being logged.
		$route = Route_Matcher::match( $server, $request );
		if ( ! is_wp_error( $route ) ) {
			$options         = null === $route ? null : $server->get_route_options( $route );
			$route_namespace = $options['namespace'] ?? null;
			$settings        = Settings::load();
			$roles           = self::roles();

			if ( Access::is_allowed( $settings, $roles, $route, $route_namespace ) ) {
				return $result;
			}

			// Not the API index: bots hit it constantly, and it has no rule to offer (6.4).
			if ( '/' !== $route ) {
				Denied_Log::record( $settings, $roles, is_user_logged_in(), $route, $route_namespace, self::inside( $request ), time() );
			}
		}

		// Returned as a response, not a WP_Error: core's batch path hands a pre-dispatch WP_Error
		// straight to rest_post_dispatch, where WP 7.0+'s _wp_connectors_rest_settings_dispatch()
		// requires a WP_REST_Response and throws a TypeError. Top-level output is identical.
		/**
		 * The denial message. Only the text changes: the code and status stay the same.
		 *
		 * @param string           $message Message, already translated.
		 * @param \WP_REST_Request $request Request being denied.
		 */
		$message = apply_filters(
			'disable_rest_api_error_message',
			__( 'DRA: You don\'t have access to this REST API endpoint.', 'disable-json-api' ),
			$request
		);

		$error = new \WP_Error( 'rest_cannot_access', $message, array( 'status' => rest_authorization_required_code() ) );

		/**
		 * Fires when the plugin denies a dispatch, including the ones the Denied log leaves out.
		 * For security plugins and logging: nothing else runs after us on `rest_pre_dispatch`.
		 *
		 * @param \WP_REST_Request $request Request being denied.
		 * @param \WP_Error        $error   The denial sent back.
		 */
		do_action( 'disable_rest_api_denied', $request, $error );

		return rest_convert_error_to_response( $error );
	}

	/**
	 * Whether the deprecation notice for `dra_allow_rest_api` has fired this request.
	 *
	 * @var bool
	 */
	private static $legacy_bypass_noted = false;

	/**
	 * The 1.x bypass filter, kept as a deprecated alias of `disable_rest_api_bypass` until 3.0.
	 * Called with no arguments, as in 1.x (back-compat filter surface).
	 *
	 * @return bool
	 */
	private static function legacy_bypass() {
		if ( ! has_filter( 'dra_allow_rest_api' ) ) {
			return false;
		}

		// Once per request, not per dispatch: core's apply_filters_deprecated() would repeat it for every sub-request.
		if ( ! self::$legacy_bypass_noted ) {
			self::$legacy_bypass_noted = true;
			// No PHP error inside a REST response, where a displayed one would break the JSON. Core does the
			// same for deprecated functions and arguments, but not hooks. `deprecated_hook_run` still fires
			// for debugging tools, and our settings page shows a notice (Notices::render_legacy_bypass()).
			$mute = function () {
				return false;
			};
			if ( wp_is_serving_rest_request() ) {
				add_filter( 'deprecated_hook_trigger_error', $mute );
			}
			_deprecated_hook( 'dra_allow_rest_api', '2.0', 'disable_rest_api_bypass', esc_html__( 'It will be removed in version 3.0.', 'disable-json-api' ) );
			remove_filter( 'deprecated_hook_trigger_error', $mute );
		}

		return (bool) apply_filters( 'dra_allow_rest_api', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 1.x name, kept for back-compat.
	}

	/**
	 * The path of the REST HTTP request this dispatch runs inside (`_embed`, batch item, nested
	 * `rest_do_request()`), or null when it is that request, or there isn't one.
	 *
	 * Shortcut: compares paths, so a sub-request to the very same path counts as the main request.
	 * Rare enough not to matter; track the main request object if it ever does.
	 *
	 * @param \WP_REST_Request $request Request being dispatched.
	 * @return string|null
	 */
	private static function inside( $request ) {
		$main = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
		if ( ! is_string( $main ) ) {
			return null;
		}
		$main = untrailingslashit( $main ) ? untrailingslashit( $main ) : '/'; // As rest_api_loaded() does.
		return $main === $request->get_route() ? null : substr( $main, 0, 200 );
	}

	/**
	 * The current user's role slugs on this site; empty when logged out or role-less.
	 *
	 * @return string[]
	 */
	private static function roles() {
		return array_values( (array) wp_get_current_user()->roles );
	}
}
