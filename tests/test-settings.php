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
	 * No option (fresh install): the fresh defaults.
	 */
	public function test_missing_gives_defaults() {
		$this->assertSame( Settings::defaults(), Settings::load() );
		$this->assertFalse( get_option( Settings::OPTION ), 'Loading must not write the option.' );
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
}
