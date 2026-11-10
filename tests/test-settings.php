<?php
/**
 * Tests for the settings loader (includes/class-settings.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Access;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Settings loader tests (rules model 6.6, 6.7).
 */
class Test_Settings extends WP_UnitTestCase {

	/**
	 * Asserts the settings deny everyone, logged out and logged in with any role.
	 *
	 * @param array $settings Settings.
	 */
	private function assertLockdown( array $settings ) {
		$this->assertFalse( Access::is_allowed( $settings, array(), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Access::is_allowed( $settings, array( 'administrator' ), '/wp/v2/posts', 'wp/v2' ) );
	}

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
		$this->assertSame( Settings::defaults(), Settings::load() );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		$this->assertArrayHasKey( Settings::OPTION, wp_load_alloptions(), 'Must be autoloaded.' );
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
	 * An unusable 1.x option, or only the pre-1.6 whitelist: fresh defaults, stored (7.9, 7.10).
	 *
	 * @dataProvider unusable_1x
	 *
	 * @param string $option 1.x option name.
	 * @param mixed  $value  Its value.
	 */
	public function test_unusable_1x_stores_defaults( $option, $value ) {
		add_option( $option, $value );
		$this->assertSame( Settings::defaults(), Settings::load() );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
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
			'pre-1.6 whitelist only'   => array( 'DRA_route_whitelist', array( '/wp/v2/posts' ) ),
		);
	}

	/**
	 * A real role called `none` keeps the logged-out rules (7.11).
	 */
	public function test_real_none_role_detected() {
		add_role( 'none', 'None' );
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );

		$this->assertSame( array( 'default' => true ), Settings::load()['roles']['none'] );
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
	 * A row that doesn't unserialize is corrupt, not missing: lockdown.
	 */
	public function test_unserialize_failure_locks_down() {
		$this->store_raw( 'a:2:{i:0;}' );
		$this->assertLockdown( Settings::load() );
	}

	/**
	 * Corrupt shapes lock down: not an array, no schema, a non-integer schema.
	 *
	 * @dataProvider corrupt_values
	 *
	 * @param mixed $value Stored value.
	 */
	public function test_corrupt_locks_down( $value ) {
		update_option( Settings::OPTION, $value );
		$this->assertLockdown( Settings::load() );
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
	 * Settings from a newer schema can't be interpreted safely: lockdown.
	 */
	public function test_future_schema_locks_down() {
		update_option(
			Settings::OPTION,
			array(
				'schema'     => Settings::SCHEMA + 1,
				'logged_out' => array( 'default' => true ),
				'roles'      => array(),
			)
		);
		$this->assertLockdown( Settings::load() );
	}

	/**
	 * Unusable settings are moved, byte for byte, to a non-autoloaded backup, and lockdown is stored
	 * in their place, so later loads stay locked down instead of migrating 1.x again (6.6).
	 *
	 * @dataProvider unusable_raw
	 *
	 * @param string $raw Raw stored option_value.
	 */
	public function test_unusable_set_aside_and_lockdown_stored( $raw ) {
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );
		$this->store_raw( $raw );

		$this->assertLockdown( Settings::load() );

		$this->assertSame( $raw, get_option( Settings::OPTION_UNUSABLE ) );
		$this->assertArrayNotHasKey( Settings::OPTION_UNUSABLE, wp_load_alloptions(), 'Must not be autoloaded.' );
		$this->assertSame( array( 'schema' => Settings::SCHEMA ), get_option( Settings::OPTION ) );

		wp_cache_flush();
		$this->assertSame( array( 'schema' => Settings::SCHEMA ), Settings::load(), 'Must stay locked down, not migrate again.' );
	}

	/**
	 * Raw unusable values: one that doesn't unserialize, a corrupt shape, a newer schema.
	 *
	 * @return array
	 */
	public function unusable_raw() {
		return array(
			'does not unserialize' => array( 'a:2:{i:0;}' ),
			'string'               => array( serialize( 'garbage' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- building a raw stored value.
			'newer schema'         => array( serialize( array( 'schema' => Settings::SCHEMA + 1 ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- building a raw stored value.
		);
	}

	/**
	 * An earlier backup is never overwritten: the new unusable value stays where it is, still locked down.
	 */
	public function test_existing_backup_kept() {
		add_option( Settings::OPTION_UNUSABLE, 'earlier', '', false );
		$this->store_raw( 'a:2:{i:0;}' );

		$this->assertLockdown( Settings::load() );

		$this->assertSame( 'earlier', get_option( Settings::OPTION_UNUSABLE ) );
		$this->assertSame( 'a:2:{i:0;}', $this->raw( Settings::OPTION ) );
	}
}
