<?php
/**
 * Tests for uninstall.php.
 *
 * @package Disable_REST_API
 */

/**
 * Uninstall tests (rules model 7.9 and multisite Level 1).
 */
class Test_Uninstall extends WP_UnitTestCase {

	/**
	 * Every option uninstall must delete: the 2.0 rules, their unusable backup, preferences, the
	 * denied log and its ignored keys, and both 1.x options.
	 */
	const OPTIONS = array( 'disable_rest_api_rules', 'disable_rest_api_rules_unusable', 'disable_rest_api_rules_revisions', 'disable_rest_api_preferences', 'disable_rest_api_denied_log', 'disable_rest_api_denied_ignored', 'disable_rest_api_telemetry', 'disable_rest_api_changed', 'disable_rest_api_options', 'DRA_route_whitelist' );

	/**
	 * Stores every option on the current site.
	 */
	private function store_options() {
		foreach ( self::OPTIONS as $option ) {
			update_option( $option, array( 'x' => 1 ) );
		}
		wp_schedule_event( time() + 60, 'weekly', 'disable_rest_api_telemetry_send' );
		// Imports two admins uploaded but hadn't confirmed yet.
		set_transient( 'disable_rest_api_import_1', array( 'x' => 1 ), 600 );
		set_transient( 'disable_rest_api_import_42', array( 'x' => 1 ), 600 );
	}

	/**
	 * Asserts none of the options, nor any held import, exist on the current site.
	 */
	private function assertOptionsGone() {
		foreach ( self::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option ), "$option should be deleted on site " . get_current_blog_id() );
		}
		$this->assertFalse( wp_next_scheduled( 'disable_rest_api_telemetry_send' ), 'The weekly telemetry send should be unscheduled.' );
		$this->assertFalse( get_transient( 'disable_rest_api_import_1' ), 'Held imports should be deleted.' );
		$this->assertFalse( get_transient( 'disable_rest_api_import_42' ), 'Held imports should be deleted.' );
	}

	/**
	 * Deletes the options on this site and, on multisite, on every other site of the network.
	 */
	public function test_deletes_options_on_every_site() {
		$this->store_options();
		update_option( 'unrelated_option', 'kept' );
		set_transient( 'unrelated_transient', 'kept', 600 );
		$user = self::factory()->user->create();
		update_user_meta( $user, 'disable_rest_api_dismissed_notices', array( 'x' => '1' ) );
		update_user_meta( $user, 'disable_rest_api_user_preferences', array( 'ask_ignore' => false ) );

		$other = is_multisite() ? self::factory()->blog->create() : null;
		if ( $other ) {
			switch_to_blog( $other );
			$this->store_options();
			restore_current_blog();
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'disable-json-api/disable-json-api.php' );
		}
		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertOptionsGone();
		$this->assertSame( 'kept', get_option( 'unrelated_option' ) );
		$this->assertSame( 'kept', get_transient( 'unrelated_transient' ) );
		$this->assertSame( '', get_user_meta( $user, 'disable_rest_api_dismissed_notices', true ), 'Notice dismissals should be deleted.' );
		$this->assertSame( '', get_user_meta( $user, 'disable_rest_api_user_preferences', true ), 'Admins\' own preferences should be deleted.' );

		if ( $other ) {
			switch_to_blog( $other );
			$this->assertOptionsGone();
			restore_current_blog();
		}
	}
}
