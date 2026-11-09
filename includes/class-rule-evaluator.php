<?php
/**
 * Rule evaluator: does one role's rules allow a route.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Most specific rule wins: route, then longest prefix, then namespace, then the role's default
 * (rules model 2a–2e, 3, prefix rules, 6.4).
 */
final class Rule_Evaluator {

	/**
	 * Whether one role's rules allow a route.
	 *
	 * Only a stored `true` allows; a missing or non-boolean value denies, so odd data fails closed.
	 *
	 * @param array       $rules           One role's rules: `default`, `namespaces`, `prefixes`, `routes`.
	 * @param string|null $route           Route pattern core matched (Route_Matcher::match()); null if none.
	 * @param string|null $route_namespace The route's namespace from core's record; null or '' if none.
	 * @return bool
	 */
	public static function is_allowed( array $rules, $route, $route_namespace ) {
		$value = $rules['default'] ?? null;

		if ( null !== $route ) {
			$value = self::most_specific( $rules, $route, (string) $route_namespace ) ?? $value;
		}

		return true === $value;
	}

	/**
	 * The most specific rule covering a route, or null if none does.
	 *
	 * @param array  $rules           One role's rules.
	 * @param string $route           Route pattern.
	 * @param string $route_namespace Namespace, '' if none.
	 * @return mixed|null
	 */
	private static function most_specific( array $rules, $route, $route_namespace ) {
		if ( isset( $rules['routes'] ) && array_key_exists( $route, (array) $rules['routes'] ) ) {
			return $rules['routes'][ $route ];
		}

		// Routes with no namespace take route rules only (6.4).
		if ( '' === $route_namespace ) {
			return null;
		}

		$best = null;
		foreach ( (array) ( $rules['prefixes'] ?? array() ) as $prefix => $value ) {
			$prefix = (string) $prefix;
			$inside = 0 === strpos( $prefix, '/' . $route_namespace . '/' ); // Strictly inside the namespace, so `/` or `/wp` never span namespaces.
			$covers = $route === $prefix || 0 === strpos( $route, $prefix . '/' ); // Segment boundary.
			if ( $inside && $covers && ( null === $best || strlen( $prefix ) > strlen( $best ) ) ) {
				$best = $prefix;
			}
		}
		if ( null !== $best ) {
			return $rules['prefixes'][ $best ];
		}

		return $rules['namespaces'][ $route_namespace ] ?? null;
	}
}
