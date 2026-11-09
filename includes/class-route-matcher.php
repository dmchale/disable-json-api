<?php
/**
 * Route matcher: which route WordPress will run for a request.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks core's own matcher, so the route we judge is the route WordPress runs (rules model 2d).
 */
final class Route_Matcher {

	/**
	 * The route pattern that core matches for a request.
	 *
	 * Calls the protected WP_REST_Server::match_request_to_handler() through a bound closure, on a
	 * clone of the request, because the matcher writes URL params, attributes and defaults into
	 * the request it's given.
	 *
	 * @param \WP_REST_Server  $server  REST server (a subclass is fine).
	 * @param \WP_REST_Request $request Request to match. Not modified.
	 * @return string|null|\WP_Error Route pattern; null if no route matches; WP_Error if core's
	 *                               matcher failed or changed, which callers must treat as deny.
	 */
	public static function match( \WP_REST_Server $server, \WP_REST_Request $request ) {
		$matcher = function ( $request ) {
			return $this->match_request_to_handler( $request );
		};

		try {
			// A missing or renamed method throws Error, a changed signature ArgumentCountError.
			$result = \Closure::bind( $matcher, $server, \WP_REST_Server::class )( clone $request );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		if ( is_wp_error( $result ) && 'rest_no_route' === $result->get_error_code() ) {
			return null;
		}

		if ( is_array( $result ) && isset( $result[0] ) && is_string( $result[0] ) ) {
			return $result[0];
		}

		return self::failure();
	}

	/**
	 * The error for a matcher that failed or changed.
	 *
	 * @return \WP_Error
	 */
	private static function failure() {
		return new \WP_Error(
			'disable_rest_api_matcher_failed',
			__( 'Could not determine which REST route this request matches.', 'disable-json-api' )
		);
	}
}
