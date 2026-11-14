<?php
/**
 * Settings: reads the rules option.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads `disable_rest_api_rules` (rules model 6, 6.6, 6.7). Broken settings fall back to
 * the last configuration the admin chose, never to whatever happens to be left.
 */
final class Settings {

	const OPTION = 'disable_rest_api_rules';

	/**
	 * Newest settings schema this code understands.
	 */
	const SCHEMA = 1;

	/**
	 * The 1.x option, only ever read (rollback safety).
	 */
	const OPTION_1X = 'disable_rest_api_options';

	/**
	 * Where corrupt or newer-schema settings are set aside, never autoloaded (6.6).
	 */
	const OPTION_UNUSABLE = 'disable_rest_api_rules_unusable';

	/**
	 * The pre-1.6 option, never migrated: its presence only selects the strict defaults (7.9).
	 */
	const OPTION_PRE_16 = 'DRA_route_whitelist';

	/**
	 * Settings revisions, newest first, never autoloaded (6.6).
	 */
	const OPTION_REVISIONS = 'disable_rest_api_rules_revisions';

	/**
	 * Most revisions ever kept (6.6).
	 */
	const MAX_REVISIONS = 50;

	/**
	 * Stores new settings, first keeping the settings they replace as a revision (6.6). A save that
	 * changes nothing writes nothing, not even a revision.
	 *
	 * Each revision is array( 'at' => time of this save, 'user' => who made it, 'source' => where it was
	 * made, 'restored' => the version number a restore brought back, 'settings' => what it replaced,
	 * 'n' => that version's number, 'made' => how that version was made, as current_version() gives
	 * it ); the settings carry their own `schema`.
	 *
	 * @param array    $settings The new settings.
	 * @param string   $source   Where the save was made, a fixed key, e.g. 'rules', 'overview' or 'restore'.
	 * @param int|null $restored For a restore, the number of the version it brings back.
	 * @return bool False when nothing changed.
	 */
	public static function save( array $settings, $source, $restored = null ) {
		$previous = self::load();
		if ( $previous === $settings ) {
			return false;
		}

		$made      = self::current_version();
		$revisions = get_option( self::OPTION_REVISIONS, array() );
		$revisions = is_array( $revisions ) ? $revisions : array();
		array_unshift(
			$revisions,
			array(
				'at'       => time(),
				'user'     => get_current_user_id(),
				'source'   => $source,
				'restored' => $restored,
				'settings' => $previous,
				'n'        => $made['n'],
				'made'     => array_diff_key( $made, array( 'n' => 0 ) ),
			)
		);
		update_option( self::OPTION_REVISIONS, array_slice( $revisions, 0, self::revisions_to_keep() ), false );
		update_option( self::OPTION, $settings, true );

		return true;
	}

	/**
	 * How many revisions to keep: the admin's preference when it's a whole number from 1 to 50, otherwise
	 * WordPress's WP_POST_REVISIONS, with unlimited meaning 50 and "off" still keeping 1 (6.6).
	 *
	 * @return int
	 */
	public static function revisions_to_keep() {
		$preference = Preferences::get( 'revisions' );
		if ( is_int( $preference ) && $preference >= 1 && $preference <= self::MAX_REVISIONS ) {
			return $preference;
		}

		$wp = defined( 'WP_POST_REVISIONS' ) ? WP_POST_REVISIONS : true;
		if ( true === $wp || ( is_int( $wp ) && $wp < 0 ) ) {
			return self::MAX_REVISIONS;
		}

		return max( 1, min( self::MAX_REVISIONS, (int) $wp ) );
	}

	/**
	 * The settings to enforce.
	 *
	 * @return array
	 */
	public static function load() {
		// get_option() returns false both for a missing row and for one that doesn't unserialize,
		// so a sentinel default tells "missing" (normal) apart from "corrupt" (6.6).
		$missing = new \stdClass();
		$stored  = get_option( self::OPTION, $missing );

		if ( $stored === $missing ) {
			return self::first_run( $missing );
		}

		if ( ! self::usable( $stored ) ) {
			return self::set_aside( $stored, $missing );
		}

		return $stored;
	}

	/**
	 * Whether a stored value is settings this code can read: an array with a schema no newer than ours (6.6).
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function usable( $value ) {
		return is_array( $value ) && isset( $value['schema'] ) && is_int( $value['schema'] ) && $value['schema'] <= self::SCHEMA;
	}

	/**
	 * The kept revisions, newest first, leaving out any entry too broken to show. Entries saved before
	 * versions were numbered get numbers by position and no 'made'.
	 *
	 * @return array[]
	 */
	public static function revisions() {
		$revisions = get_option( self::OPTION_REVISIONS, array() );
		$revisions = array_values(
			array_filter(
				is_array( $revisions ) ? $revisions : array(),
				function ( $revision ) {
					return is_array( $revision ) && is_int( $revision['at'] ?? null ) && array_key_exists( 'settings', $revision );
				}
			)
		);
		foreach ( $revisions as $i => &$revision ) {
			$revision['n'] = is_int( $revision['n'] ?? null ) ? $revision['n'] : count( $revisions ) - $i;
			if ( ! is_array( $revision['made'] ?? null ) ) {
				$revision['made'] = 1 === $revision['n'] ? self::origin( $revision['settings'] ) : array();
			}
		}
		return $revisions;
	}

	/**
	 * How version 1 was made, from the settings themselves: carried over from 1.x, or installed.
	 *
	 * @param mixed $settings Version 1's settings.
	 * @return array array( 'at' => time or null, 'user' => 0, 'source' => 'migration' or 'install' ).
	 */
	private static function origin( $settings ) {
		$migrated = is_int( $settings['migration']['at'] ?? null );
		return array(
			'at'     => $migrated ? $settings['migration']['at'] : ( is_int( $settings['installed'] ?? null ) ? $settings['installed'] : null ),
			'user'   => 0,
			'source' => $migrated ? 'migration' : 'install',
		);
	}

	/**
	 * The settings in use as a numbered version, and how they were made: array( 'n', 'at' => time or
	 * null, 'user', 'source' ). Version 1 is how the site started ('migration' from 1.x or 'install');
	 * each save makes the next number, and so does the automatic restore ('automatic', 6.6).
	 *
	 * @return array
	 */
	public static function current_version() {
		$settings  = self::load();
		$revisions = self::revisions();
		$unusable  = self::unusable();
		$latest    = $revisions[0] ?? null;

		// A save in the same second as the automatic restore came after it.
		if ( $unusable && ( ! $latest || $unusable['at'] > $latest['at'] ) ) {
			return array(
				'n'      => $latest ? $latest['n'] + 2 : 1, // The latest save's version is the one that couldn't be used.
				'at'     => (int) $unusable['at'],
				'user'   => 0,
				'source' => 'automatic',
			);
		}
		if ( $latest ) {
			return array(
				'n'        => $latest['n'] + 1,
				'at'       => $latest['at'],
				'user'     => (int) ( $latest['user'] ?? 0 ),
				'source'   => (string) ( $latest['source'] ?? '' ),
				'restored' => is_int( $latest['restored'] ?? null ) ? $latest['restored'] : null,
			);
		}
		return array( 'n' => 1 ) + self::origin( $settings );
	}

	/**
	 * One version's settings, by number: the current one or a kept one. Null when it isn't kept (too
	 * old, or it couldn't be used).
	 *
	 * @param int $n Version number.
	 * @return mixed
	 */
	public static function version( $n ) {
		if ( self::current_version()['n'] === $n ) {
			return self::load();
		}
		foreach ( self::revisions() as $revision ) {
			if ( $revision['n'] === $n ) {
				return $revision['settings'];
			}
		}
		return null;
	}

	/**
	 * The newest revision whose settings this code can read (fallback step 1, 6.6).
	 *
	 * @return array|null The whole revision, or null when there's none.
	 */
	private static function latest_usable_revision() {
		$revisions = get_option( self::OPTION_REVISIONS, array() );
		foreach ( is_array( $revisions ) ? $revisions : array() as $revision ) {
			if ( self::usable( $revision['settings'] ?? null ) ) {
				return $revision;
			}
		}
		return null;
	}

	/**
	 * Moves the unusable stored value to its backup (replacing an older one), with a record of what
	 * happened, and stores the fallback in its place, so the next load uses that instead of treating the
	 * site as new (6.6). If the backup can't be written, the fallback is used for this request only and
	 * the value stays where it is: nothing is destroyed.
	 *
	 * The backup is array( 'raw' => the stored bytes, 'at' => when, 'reason' => 'damaged' or 'newer',
	 * 'in_use' => 'revision', '1x', 'defaults', 'strict' or 'lockdown', 'revision_at' => that revision's
	 * time or null ).
	 *
	 * @param mixed  $stored  What get_option() returned.
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function set_aside( $stored, $missing ) {
		global $wpdb;

		// get_option() can't return a value that doesn't unserialize, so read the stored bytes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the raw row, once, only when the settings are unusable.
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$revision = self::latest_usable_revision();
		$in_use   = 'revision';
		if ( $revision ) {
			$settings = $revision['settings'];
		} elseif ( array() !== get_option( self::OPTION_REVISIONS, array() ) ) {
			// Step 4: History has entries (or is itself unreadable) but none can be used.
			$in_use   = 'lockdown';
			$settings = self::lockdown();
		} else {
			$settings = self::from_scratch( $missing, $in_use );
		}

		if ( null !== $raw ) {
			$backup = array(
				'raw'         => $raw,
				'at'          => time(),
				'reason'      => is_array( $stored ) && is_int( $stored['schema'] ?? null ) && $stored['schema'] > self::SCHEMA ? 'newer' : 'damaged',
				'in_use'      => $in_use,
				'revision_at' => $revision['at'] ?? null,
			);
			update_option( self::OPTION_UNUSABLE, $backup, false );
			// update_option() also returns false when the backup already held this value, so check what's stored.
			if ( get_option( self::OPTION_UNUSABLE ) === $backup ) {
				update_option( self::OPTION, $settings, true );
			}
		}

		return $settings;
	}

	/**
	 * The record of the last settings that couldn't be used (set_aside()), or null when there's none.
	 *
	 * @return array|null
	 */
	public static function unusable() {
		$backup = get_option( self::OPTION_UNUSABLE, null );
		return is_array( $backup ) && isset( $backup['raw'], $backup['at'], $backup['reason'], $backup['in_use'] ) ? $backup : null;
	}

	/**
	 * Stores the settings a site starts from, so the first run happens once (7.6).
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @return array
	 */
	private static function first_run( $missing ) {
		$settings = self::from_scratch( $missing, $source );
		if ( '1x' !== $source ) {
			$settings['installed'] = time(); // Version 1's date in History; a migration has its own.
		}

		// A failed write (DB error, read-only replica) still enforces this result; the next load retries.
		add_option( self::OPTION, $settings, '', true );

		return $settings;
	}

	/**
	 * The settings a site starts from with no usable 2.0 settings: the 1.x option migrated, the strict
	 * defaults when 1.x data exists but can't be migrated, otherwise the fresh defaults (7.6, 7.9, 7.10).
	 *
	 * @param object $missing Sentinel get_option() returns for a missing row.
	 * @param string $source  Set to which it was: '1x', 'strict' or 'defaults'.
	 * @return array
	 */
	private static function from_scratch( $missing, &$source = '' ) {
		$old = get_option( self::OPTION_1X, $missing );
		if ( $old !== $missing ) {
			$migrated = Migration::from_1x( $old, wp_roles()->is_role( 'none' ), time() );
			$source   = null === $migrated ? 'strict' : '1x';
			return $migrated ?? self::strict_defaults();
		}

		$source = get_option( self::OPTION_PRE_16, $missing ) === $missing ? 'defaults' : 'strict';
		return 'defaults' === $source ? self::defaults() : self::strict_defaults();
	}

	/**
	 * Lockdown (6.6 step 4): no logged-out rules and no roles, which denies everyone (6.7) except users
	 * who can change these settings.
	 *
	 * @return array
	 */
	public static function lockdown() {
		return array( 'schema' => self::SCHEMA );
	}

	/**
	 * Whether these settings are the lockdown shape. Detected by shape, with no flag (6.6), so lockdown
	 * ends as soon as anything else is stored.
	 *
	 * @param array $settings Settings::load().
	 * @return bool
	 */
	public static function is_lockdown( array $settings ) {
		return ! isset( $settings['logged_out'] ) && ! isset( $settings['roles'] );
	}

	/**
	 * Fresh-install settings: logged-out users can reach everything except the user endpoints, and
	 * every role is unmanaged (rules model 1, fresh-install default).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'schema'     => self::SCHEMA,
			'logged_out' => array(
				'default'  => true,
				'prefixes' => array( '/wp/v2/users' => false ),
			),
			'roles'      => array(),
		);
	}

	/**
	 * Settings for 1.x data that can't be migrated: logged-out users denied everything, as 1.x did,
	 * and every role unmanaged (7.9, 7.10).
	 *
	 * @return array
	 */
	public static function strict_defaults() {
		return array(
			'schema'     => self::SCHEMA,
			'logged_out' => array( 'default' => false ),
			'roles'      => array(),
		);
	}
}
