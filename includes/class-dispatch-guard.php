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
		if ( apply_filters( 'disable_rest_api_bypass', false, $request ) ) {
			return $result;
		}

		// Super admins always get full access (rules model 1). Single-site is_super_admin() means any admin.
		if ( is_multisite() && is_super_admin() ) {
			return $result;
		}

		$route = Route_Matcher::match( $server, $request );
		if ( ! is_wp_error( $route ) ) {
			$options         = null === $route ? null : $server->get_route_options( $route );
			$route_namespace = $options['namespace'] ?? null;

			if ( Access::is_allowed( Settings::load(), self::roles(), $route, $route_namespace ) ) {
				return $result;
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

		return rest_convert_error_to_response(
			new \WP_Error( 'rest_cannot_access', $message, array( 'status' => rest_authorization_required_code() ) )
		);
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
