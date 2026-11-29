<?php
/**
 * Migration: translates 1.6+ settings into 2.0 settings.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A pure translation of `disable_rest_api_options`. It reads no WordPress state and writes nothing; the caller supplies the role check and the time.
 */
final class Migration {

	/**
	 * Translates the 1.6+ option literally, never inferring namespace or prefix rules.
	 *
	 * @param mixed $old          The `disable_rest_api_options` value.
	 * @param bool  $none_is_role Whether a real role with the slug `none` exists.
	 * @param int   $now          Timestamp to record.
	 * @return array|null 2.0 settings, or null when the value isn't a usable 1.6+ option.
	 */
	public static function from_1x( $old, $none_is_role, $now ) {
		if ( ! is_array( $old ) || ! isset( $old['roles'] ) || ! is_array( $old['roles'] ) ) {
			return null;
		}

		// 1.x's global default_allow is ignored: unmanaged roles already get full access.
		$logged_out = self::role( $old['roles']['none'] ?? null );
		$roles      = array();
		foreach ( $old['roles'] as $slug => $entry ) {
			if ( 'none' !== $slug ) {
				$roles[ $slug ] = self::role( $entry ); // Stale roles migrate too.
			}
		}
		if ( $none_is_role ) {
			$roles['none'] = $logged_out;
		}

		return array(
			'schema'     => Settings::SCHEMA,
			'migration'  => array(
				'at'   => $now,
				'hash' => self::hash( $old ),
			),
			'logged_out' => $logged_out,
			'roles'      => $roles,
		);
	}

	/**
	 * Fingerprint of the 1.x option, to notice it changing after the migration.
	 *
	 * @param mixed $old The `disable_rest_api_options` value.
	 * @return string
	 */
	public static function hash( $old ) {
		return md5( serialize( $old ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a fingerprint, same as WordPress stores it.
	}

	/**
	 * Translates one 1.x role entry. Like 1.x, only a strict `true` allows. A missing or broken
	 * entry, including one with no allow_list, becomes managed with nothing allowed.
	 *
	 * @param mixed $entry 1.x role entry.
	 * @return array
	 */
	private static function role( $entry ) {
		if ( is_array( $entry ) && true === ( $entry['default_allow'] ?? null ) ) {
			// "Allow everything": 1.x ignored this role's allow_list.
			return array(
				'default' => true,
				'all'     => true,
			);
		}

		$routes = array();
		if ( is_array( $entry ) && isset( $entry['allow_list'] ) && is_array( $entry['allow_list'] ) ) {
			foreach ( $entry['allow_list'] as $key => $allowed ) {
				if ( true === $allowed ) {
					// 1.x stored keys esc_html()-encoded, which encodes quotes too.
					$routes[ htmlspecialchars_decode( (string) $key, ENT_QUOTES ) ] = true;
				}
			}
		}

		return $routes ? array(
			'default' => false,
			'routes'  => $routes,
		) : array( 'default' => false );
	}
}
