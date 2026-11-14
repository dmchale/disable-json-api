<?php
/**
 * Tests for the settings loader (includes/class-settings.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Access;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Settings loader tests (rules model 1, 6.6, 6.7, 7.9, 7.10).
 */
class Test_Settings extends WP_UnitTestCase {

	/**
	 * Writes a raw option value straight to the database, bypassing serialization.
	 *
	 * @param string $raw Raw option_value.
	 */
	private function store_raw( $raw ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the only way to store a value that doesn't unserialize.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Settings::OPTION,
				'option_value' => $raw,
				'autoload'     => 'off',
			)
		);
		wp_cache_delete( Settings::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * No 2.0 option and no 1.x option (fresh install): the fresh defaults, stored and autoloaded.
	 */
	public function test_fresh_install_stores_defaults() {
		$stored = Settings::load();
		$this->assertEqualsWithDelta( time(), $stored['installed'], 5, 'Records the install date, for version 1 in History.' );
		unset( $stored['installed'] );
		$this->assertSame( Settings::defaults(), $stored );
		$this->assertSame( Settings::load(), get_option( Settings::OPTION ) );
		$this->assertArrayHasKey( Settings::OPTION, wp_load_alloptions(), 'Must be autoloaded.' );
	}

	/**
	 * The fresh defaults block only the user endpoints for logged-out visitors, and leave every
	 * role unmanaged (rules model 1, fresh-install default).
	 *
	 * @dataProvider default_access
	 *
	 * @param array  $roles   The user's roles.
	 * @param string $route   Matched route.
	 * @param bool   $allowed Expected result.
	 */
	public function test_defaults_block_only_user_endpoints( $roles, $route, $allowed ) {
		$this->assertSame( $allowed, Access::is_allowed( Settings::defaults(), $roles, $route, 'wp/v2' ) );
	}

	/**
	 * Access under the fresh defaults.
	 *
	 * @return array
	 */
	public function default_access() {
		return array(
			'logged out, users list'        => array( array(), '/wp/v2/users', false ),
			'logged out, one user'          => array( array(), '/wp/v2/users/(?P<id>[\d]+)', false ),
			'logged out, users/me'          => array( array(), '/wp/v2/users/me', false ),
			'logged out, posts'             => array( array(), '/wp/v2/posts', true ),
			'logged out, usersettings-like' => array( array(), '/wp/v2/usersettings', true ),
			'subscriber, users list'        => array( array( 'subscriber' ), '/wp/v2/users', true ),
		);
	}

	/**
	 * The strict defaults deny logged-out visitors everything and leave every role unmanaged (7.9, 7.10).
	 */
	public function test_strict_defaults_deny_logged_out_everything() {
		$this->assertFalse( Access::is_allowed( Settings::strict_defaults(), array(), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertTrue( Access::is_allowed( Settings::strict_defaults(), array( 'subscriber' ), '/wp/v2/posts', 'wp/v2' ) );
	}

	/**
	 * A 1.6+ option is migrated and stored on the first load, and the 1.x option is left untouched.
	 */
	public function test_1x_option_migrated_and_stored() {
		$old = array(
			'version'       => '1.7',
			'default_allow' => true,
			'roles'         => array(
				'none' => array(
					'default_allow' => false,
					'allow_list'    => array(
						'/wp/v2/posts' => true,
						'/wp/v2/users' => false,
					),
				),
			),
		);
		add_option( Settings::OPTION_1X, $old, '', false );
		$raw_before = $this->raw( Settings::OPTION_1X );

		$settings = Settings::load();

		$this->assertSame( array( 'at', 'hash' ), array_keys( $settings['migration'] ) );
		$this->assertSame(
			array(
				'default' => false,
				'routes'  => array( '/wp/v2/posts' => true ),
			),
			$settings['logged_out']
		);
		$this->assertSame( array(), $settings['roles'] );
		$this->assertSame( $settings, get_option( Settings::OPTION ) );
		$this->assertSame( $raw_before, $this->raw( Settings::OPTION_1X ), 'The 1.x option must not change.' );
	}

	/**
	 * Once stored, the 1.x option isn't migrated again, even if it changes (7.8).
	 */
	public function test_migrates_once() {
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'editor' => array( 'default_allow' => true ) ) ) );
		$first = Settings::load();

		update_option( Settings::OPTION_1X, array( 'roles' => array( 'author' => array( 'default_allow' => true ) ) ) );
		$this->assertSame( $first, Settings::load() );
	}

	/**
	 * An unusable 1.x option, or only the pre-1.6 whitelist: the strict defaults, stored, since the
	 * users-only fresh defaults would loosen these sites (7.9, 7.10).
	 *
	 * @dataProvider unusable_1x
	 *
	 * @param string $option 1.x option name.
	 * @param mixed  $value  Its value.
	 */
	public function test_unusable_1x_stores_strict_defaults( $option, $value ) {
		add_option( $option, $value );
		$stored = Settings::load();
		$this->assertArrayHasKey( 'installed', $stored );
		unset( $stored['installed'] );
		$this->assertSame( Settings::strict_defaults(), $stored );
		$this->assertSame( Settings::load(), get_option( Settings::OPTION ) );
	}

	/**
	 * Unusable 1.x data.
	 *
	 * @return array
	 */
	public function unusable_1x() {
		return array(
			'1.x option without roles' => array( Settings::OPTION_1X, array( 'default_allow' => true ) ),
			'1.x option a string'      => array( Settings::OPTION_1X, 'garbage' ),
			'pre-1.6 whitelist only'   => array( Settings::OPTION_PRE_16, array( '/wp/v2/posts' ) ),
			'pre-1.6 whitelist empty'  => array( Settings::OPTION_PRE_16, array() ),
		);
	}

	/**
	 * A real role called `none` keeps the logged-out rules (7.11).
	 */
	public function test_real_none_role_detected() {
		add_role( 'none', 'None' );
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );

		$this->assertSame(
			array(
				'default' => true,
				'all'     => true,
			),
			Settings::load()['roles']['none']
		);
		remove_role( 'none' );
	}

	/**
	 * The raw stored value of an option, straight from the database.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function raw( $option ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- comparing the exact stored bytes.
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}

	/**
	 * Valid stored settings are used as stored.
	 */
	public function test_valid_used_as_stored() {
		$stored = array(
			'schema'     => 1,
			'logged_out' => array(
				'default' => false,
				'routes'  => array( '/wp/v2/posts' => true ),
			),
			'roles'      => array( 'editor' => array( 'default' => false ) ),
		);
		update_option( Settings::OPTION, $stored );

		$this->assertSame( $stored, Settings::load() );
	}

	/**
	 * A row that doesn't unserialize is corrupt, not missing: it falls back like a first run (6.6),
	 * here to the fresh defaults since there's nothing else.
	 */
	public function test_unserialize_failure_falls_back() {
		$this->store_raw( 'a:2:{i:0;}' );
		$this->assertSame( Settings::defaults(), Settings::load() );
	}

	/**
	 * Corrupt shapes fall back: not an array, no schema, a non-integer schema.
	 *
	 * @dataProvider corrupt_values
	 *
	 * @param mixed $value Stored value.
	 */
	public function test_corrupt_falls_back( $value ) {
		update_option( Settings::OPTION, $value );
		$this->assertSame( Settings::defaults(), Settings::load() );
	}

	/**
	 * Corrupt stored values.
	 *
	 * @return array
	 */
	public function corrupt_values() {
		$roles = array( 'roles' => array() );
		return array(
			'string'        => array( 'garbage' ),
			'empty string'  => array( '' ),
			'no schema'     => array( $roles ),
			'string schema' => array( array( 'schema' => '1' ) + $roles ),
			'null schema'   => array( array( 'schema' => null ) + $roles ),
		);
	}

	/**
	 * Settings from a newer schema can't be interpreted safely: they fall back like corrupt ones.
	 */
	public function test_future_schema_falls_back() {
		update_option(
			Settings::OPTION,
			array(
				'schema'     => Settings::SCHEMA + 1,
				'logged_out' => array( 'default' => true ),
				'roles'      => array(),
			)
		);
		$this->assertSame( Settings::defaults(), Settings::load() );
	}

	/**
	 * Unusable settings are moved, byte for byte, to a non-autoloaded backup, and the fallback is
	 * stored in their place: here the 1.x option, migrated again (6.6, fallback step 2).
	 *
	 * @dataProvider unusable_raw
	 *
	 * @param string $raw    Raw stored option_value.
	 * @param string $reason Expected reason in the backup's record.
	 */
	public function test_unusable_set_aside_and_1x_migrated_again( $raw, $reason ) {
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );
		$this->store_raw( $raw );

		$settings = Settings::load();

		$this->assertSame(
			array(
				'default' => true,
				'all'     => true,
			),
			$settings['logged_out']
		);
		$this->assertArrayHasKey( 'migration', $settings );
		$backup = Settings::unusable();
		$this->assertSame( $raw, $backup['raw'] );
		$this->assertSame( $reason, $backup['reason'] );
		$this->assertSame( '1x', $backup['in_use'] );
		$this->assertNull( $backup['revision_at'] );
		$this->assertEqualsWithDelta( time(), $backup['at'], 5 );
		$this->assertArrayNotHasKey( Settings::OPTION_UNUSABLE, wp_load_alloptions(), 'Must not be autoloaded.' );
		$this->assertSame( $settings, get_option( Settings::OPTION ) );

		wp_cache_flush();
		$this->assertSame( $settings, Settings::load(), 'Must use the stored result, not fall back again.' );
	}

	/**
	 * Unusable settings with no 1.x option fall back to the fresh defaults, stored (fallback step 3),
	 * or to the strict defaults when only the pre-1.6 whitelist exists (7.9).
	 */
	public function test_unusable_without_1x_stores_defaults() {
		$this->store_raw( 'a:2:{i:0;}' );
		$this->assertSame( Settings::defaults(), Settings::load() );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		$this->assertSame( 'defaults', Settings::unusable()['in_use'] );

		delete_option( Settings::OPTION_UNUSABLE );
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_PRE_16, array( '/wp/v2/posts' ) );
		$this->store_raw( 'a:2:{i:0;}' );
		$this->assertSame( Settings::strict_defaults(), Settings::load() );
		$this->assertSame( 'strict', Settings::unusable()['in_use'] );
	}

	/**
	 * Raw unusable values: one that doesn't unserialize, a corrupt shape, a newer schema.
	 *
	 * @return array
	 */
	public function unusable_raw() {
		return array(
			'does not unserialize' => array( 'a:2:{i:0;}', 'damaged' ),
			'string'               => array( serialize( 'garbage' ), 'damaged' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- building a raw stored value.
			'newer schema'         => array( serialize( array( 'schema' => Settings::SCHEMA + 1 ) ), 'newer' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- building a raw stored value.
		);
	}

	/**
	 * A newer unusable value replaces an earlier backup and takes the normal path (6.6).
	 */
	public function test_newer_unusable_replaces_backup() {
		add_option( Settings::OPTION_UNUSABLE, 'earlier', '', false );
		$this->store_raw( 'a:2:{i:0;}' );

		$this->assertSame( Settings::defaults(), Settings::load() );

		$this->assertSame( 'a:2:{i:0;}', Settings::unusable()['raw'] );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
	}

	/**
	 * If the backup can't be written, the fallback is used for this request only and the unusable
	 * value stays where it is, so nothing is destroyed (6.6).
	 */
	public function test_failed_backup_falls_back_without_storing() {
		$refuse = static function ( $value, $old_value ) {
			return $old_value; // update_option() then writes nothing.
		};
		add_filter( 'pre_update_option_' . Settings::OPTION_UNUSABLE, $refuse, 10, 2 );
		$this->store_raw( 'a:2:{i:0;}' );

		$this->assertSame( Settings::defaults(), Settings::load() );

		remove_filter( 'pre_update_option_' . Settings::OPTION_UNUSABLE, $refuse, 10 );
		$this->assertFalse( get_option( Settings::OPTION_UNUSABLE ) );
		$this->assertSame( 'a:2:{i:0;}', $this->raw( Settings::OPTION ) );
	}

	/**
	 * Unusable settings are restored from the newest revision this code can read, skipping newer-schema
	 * ones, and the restored settings are stored (6.6, fallback step 1).
	 */
	public function test_unusable_restored_from_latest_usable_revision() {
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );
		$future = array( 'schema' => Settings::SCHEMA + 1 );
		$older  = Settings::strict_defaults();
		$oldest = Settings::defaults();
		add_option(
			Settings::OPTION_REVISIONS,
			array(
				array(
					'at'       => 3,
					'user'     => 1,
					'settings' => $future,
				),
				array(
					'at'       => 2,
					'user'     => 1,
					'settings' => $older,
				),
				array(
					'at'       => 1,
					'user'     => 1,
					'settings' => $oldest,
				),
			)
		);
		$this->store_raw( 'a:2:{i:0;}' );

		$this->assertSame( $older, Settings::load() );
		$this->assertSame( $older, get_option( Settings::OPTION ) );
		$backup = Settings::unusable();
		$this->assertSame( 'a:2:{i:0;}', $backup['raw'] );
		$this->assertSame( 'damaged', $backup['reason'] );
		$this->assertSame( 'revision', $backup['in_use'] );
		$this->assertSame( 2, $backup['revision_at'] );
	}

	/**
	 * History has entries (or is itself unreadable) but none can be used: lockdown, stored, even when a
	 * 1.x option exists (6.6, fallback step 4). Lockdown denies logged-out visitors and every role.
	 *
	 * @dataProvider unusable_history
	 *
	 * @param mixed $history Stored revisions.
	 */
	public function test_no_usable_revision_locks_down( $history ) {
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );
		add_option( Settings::OPTION_REVISIONS, $history );
		$this->store_raw( 'a:2:{i:0;}' );

		$settings = Settings::load();
		$this->assertSame( Settings::lockdown(), $settings );
		$this->assertTrue( Settings::is_lockdown( $settings ) );
		$this->assertSame( Settings::lockdown(), get_option( Settings::OPTION ) );
		$this->assertSame( 'lockdown', Settings::unusable()['in_use'] );

		$this->assertFalse( Access::is_allowed( $settings, array(), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Access::is_allowed( $settings, array( 'subscriber' ), '/wp/v2/posts', 'wp/v2' ) );
	}

	/**
	 * Histories with entries, none usable.
	 *
	 * @return array
	 */
	public function unusable_history() {
		return array(
			'unreadable revision' => array(
				array(
					array(
						'at'       => 1,
						'user'     => 1,
						'settings' => 'garbage',
					),
				),
			),
			'history not a list'  => array( 'garbage' ),
		);
	}

	/**
	 * An empty History isn't "entries none of which can be used": the earlier steps apply.
	 */
	public function test_empty_history_does_not_lock_down() {
		add_option( Settings::OPTION_REVISIONS, array() );
		$this->store_raw( 'a:2:{i:0;}' );
		$this->assertSame( Settings::defaults(), Settings::load() );
	}

	/**
	 * Only the lockdown shape counts as lockdown.
	 */
	public function test_is_lockdown() {
		$this->assertTrue( Settings::is_lockdown( Settings::lockdown() ) );
		$this->assertFalse( Settings::is_lockdown( Settings::defaults() ) );
		$this->assertFalse( Settings::is_lockdown( Settings::strict_defaults() ) );
	}

	/**
	 * A save keeps what it replaced as the newest revision, with when and who, and the revisions aren't
	 * autoloaded (6.6).
	 */
	public function test_save_keeps_previous_as_revision() {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$before = Settings::load();
		$after  = Settings::strict_defaults();

		$this->assertTrue( Settings::save( $after, 'rules' ) );

		$this->assertSame( $after, get_option( Settings::OPTION ) );
		$revisions = get_option( Settings::OPTION_REVISIONS );
		$this->assertCount( 1, $revisions );
		$this->assertSame( $before, $revisions[0]['settings'] );
		$this->assertSame( $user, $revisions[0]['user'] );
		$this->assertSame( 'rules', $revisions[0]['source'] );
		$this->assertSame( 1, $revisions[0]['n'], 'The replaced settings were version 1.' );
		$this->assertSame( 'install', $revisions[0]['made']['source'] );
		$this->assertSame( 2, Settings::current_version()['n'] );
		$this->assertEqualsWithDelta( time(), $revisions[0]['at'], 5 );
		$this->assertArrayNotHasKey( Settings::OPTION_REVISIONS, wp_load_alloptions() );
	}

	/**
	 * A save that changes nothing writes nothing, not even a revision (6.6).
	 */
	public function test_unchanged_save_writes_nothing() {
		$this->assertFalse( Settings::save( Settings::load(), 'rules' ) );
		$this->assertFalse( get_option( Settings::OPTION_REVISIONS ) );
	}

	/**
	 * Only the newest revisions are kept, as many as the preference says.
	 */
	public function test_save_trims_to_revisions_kept() {
		update_option( 'disable_rest_api_preferences', array( 'revisions' => 2 ) );
		Settings::save( Settings::strict_defaults(), 'rules' );
		Settings::save( Settings::defaults(), 'rules' );
		Settings::save( Settings::strict_defaults(), 'rules' );

		$revisions = get_option( Settings::OPTION_REVISIONS );
		$this->assertCount( 2, $revisions );
		$this->assertSame( Settings::defaults(), $revisions[0]['settings'] );
		$this->assertSame( Settings::strict_defaults(), $revisions[1]['settings'] );
	}

	/**
	 * A valid preference wins; anything else falls back to WP_POST_REVISIONS, which is unlimited in the
	 * test suite, so 50 (6.6).
	 *
	 * @dataProvider revisions_preferences
	 *
	 * @param mixed $preference Stored preference.
	 * @param int   $kept       Expected count.
	 */
	public function test_revisions_to_keep( $preference, $kept ) {
		update_option( 'disable_rest_api_preferences', array( 'revisions' => $preference ) );
		$this->assertSame( $kept, Settings::revisions_to_keep() );
	}

	/**
	 * Preferences and the count they give.
	 *
	 * @return array
	 */
	public function revisions_preferences() {
		return array(
			'one'          => array( 1, 1 ),
			'fifty'        => array( 50, 50 ),
			'unset'        => array( null, 50 ),
			'zero'         => array( 0, 50 ),
			'over the cap' => array( 51, 50 ),
			'string'       => array( '5', 50 ),
		);
	}
}
