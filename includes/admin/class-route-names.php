<?php
/**
 * Route names: how groups, families and endpoints are shown on the tabs.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The words the tabs use for routes (Rules tab details and raw route patterns): a
 * group is a namespace, a family a prefix, and an endpoint's placeholders are chips.
 */
final class Route_Names {

	/**
	 * Group key for routes with no namespace: core trims slashes off namespaces, so none is `/`.
	 */
	const NO_GROUP = '/';

	/**
	 * A group's display name: friendly for core's namespaces, the namespace itself otherwise.
	 *
	 * @param string $group Namespace, or NO_GROUP.
	 * @return string
	 */
	public static function group_name( $group ) {
		$names = array(
			'wp/v2'              => __( 'WordPress core', 'disable-json-api' ),
			'oembed/1.0'         => __( 'oEmbed', 'disable-json-api' ),
			'wp-site-health/v1'  => __( 'Site Health', 'disable-json-api' ),
			'wp-block-editor/v1' => __( 'Block editor', 'disable-json-api' ),
			'wp-abilities/v1'    => __( 'Abilities', 'disable-json-api' ),
			self::NO_GROUP       => __( 'Not in a group', 'disable-json-api' ),
		);
		return $names[ $group ] ?? $group;
	}

	/**
	 * A family's display name from its last segment: `/wp/v2/menu-items` is "Menu items". Core segments
	 * that don't read well that way get a name of their own.
	 *
	 * @param string $prefix Prefix.
	 * @return string
	 */
	public static function prefix_name( $prefix ) {
		$names = array(
			'/wp/v2/wp_pattern_category' => __( 'Pattern categories', 'disable-json-api' ),
		);
		return $names[ $prefix ] ?? ucfirst( strtr( substr( $prefix, strrpos( $prefix, '/' ) + 1 ), '-_', '  ' ) );
	}

	/**
	 * A route split into literal text and its top-level regex groups, each group as array( name, pattern ).
	 *
	 * @param string $route Route pattern.
	 * @return array
	 */
	public static function route_parts( $route ) {
		$parts = array();
		$depth = 0;
		$from  = 0;
		$len   = strlen( $route );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '\\' === $route[ $i ] ) {
				++$i;
			} elseif ( '(' === $route[ $i ] && 0 === $depth++ ) {
				$parts[] = (string) substr( $route, $from, $i - $from );
				$from    = $i;
			} elseif ( ')' === $route[ $i ] && $depth > 0 && 0 === --$depth ) {
				$pattern = substr( $route, $from, $i - $from + 1 );
				$parts[] = array( preg_match( '/^\(\?P?<(\w+)>/', $pattern, $m ) ? $m[1] : '…', $pattern );
				$from    = $i + 1;
			}
		}
		$parts[] = (string) substr( $route, $from );
		return array_values(
			array_filter(
				$parts,
				function ( $part ) {
					return '' !== $part;
				}
			)
		);
	}

	/**
	 * A route's friendly name as text, `/wp/v2/users/[id]`, or as HTML with each placeholder a chip
	 * revealing its pattern.
	 *
	 * @param string $route Route pattern.
	 * @param bool   $html  Whether to return escaped HTML.
	 * @return string
	 */
	public static function route_name( $route, $html = false ) {
		$out = '';
		foreach ( self::route_parts( $route ) as $part ) {
			if ( is_string( $part ) ) {
				$out .= $html ? esc_html( $part ) : $part;
			} else {
				$out .= $html ? Admin::chip( '[' . $part[0] . ']', $part[1] ) : '[' . $part[0] . ']';
			}
		}
		return $out;
	}
}
