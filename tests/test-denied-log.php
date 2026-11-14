<?php
/**
 * Tests for the denied log (includes/class-denied-log.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Denied_Log;
use BinaryTemplar\DisableRestApi\Preferences;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Denied log tests, through core's REST server ("Denied tab details").
 */
class Test_Denied_Log extends WP_UnitTestCase {

	/**
	 * Fresh REST server, logged out, every dispatch checked, an empty log.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		wp_set_current_user( 0 );
		update_option( Settings::OPTION, Settings::defaults() );
		add_filter( 'disable_rest_api_check_internal_requests', '__return_true' );
	}

	/**
	 * Drops the REST server and the faked main request path.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( $GLOBALS['wp']->query_vars['rest_route'] );

		parent::tear_down();
	}

	/**
	 * Dispatches a GET request.
	 *
	 * @param string $path Route path.
	 * @return WP_REST_Response
	 */
	private function get( $path ) {
		return rest_do_request( new WP_REST_Request( 'GET', $path ) );
	}

	/**
	 * Sets the logging level.
	 *
	 * @param string $level Level.
	 */
	private function level( $level ) {
		update_option( Preferences::OPTION, array( 'denied_log' => $level ) );
	}

	/**
	 * The stored log.
	 *
	 * @return array
	 */
	private function log() {
		return get_option( Denied_Log::OPTION, array() );
	}

	/**
	 * A denied request is logged with its pattern, who, count and the rule that decided.
	 */
	public function test_denial_logged_with_reason() {
		$id = self::factory()->user->create();
		$this->get( '/wp/v2/users/' . $id );
		$this->get( '/wp/v2/posts' ); // Allowed: not logged.

		$log = $this->log();
		$this->assertSame( array( '~logged-out /wp/v2/users/(?P<id>[\d]+)' ), array_keys( $log ) );

		$entry = reset( $log );
		$this->assertFalse( $entry['signed_in'] );
		$this->assertSame( '/wp/v2/users/(?P<id>[\d]+)', $entry['route'] );
		$this->assertSame( 1, $entry['count'] );
		$this->assertArrayNotHasKey( 'ignored', $entry, 'Ignored keys live in their own option.' );
		$this->assertNull( $entry['inside'] );
		$this->assertSame( array( '~logged-out' => array( 'prefixes', '/wp/v2/users' ) ), $entry['reasons'] );
		$this->assertFalse( wp_load_alloptions()[ Denied_Log::OPTION ] ?? false, 'The log must not be autoloaded.' );
	}

	/**
	 * Paths that match no endpoint share one entry, decided by the default.
	 */
	public function test_unmatched_paths_share_one_entry() {
		update_option( Settings::OPTION, Settings::strict_defaults() );
		$this->get( '/acme/v1/one' );
		$this->get( '/acme/v1/two' );

		$this->level( 'vigilant' );
		$this->get( '/acme/v1/three' );

		$log = $this->log();
		$this->assertSame( array( '~logged-out ' ), array_keys( $log ) );
		$this->assertSame( 2, $log['~logged-out ']['count'], 'Normal counts the second within a minute once.' );
		$this->assertSame( array( '~logged-out' => null ), $log['~logged-out ']['reasons'] );
	}

	/**
	 * Off writes nothing.
	 */
	public function test_off_logs_nothing() {
		$this->level( 'off' );
		$this->get( '/wp/v2/users' );
		$this->assertSame( array(), $this->log() );
	}

	/**
	 * Normal writes a known entry at most once a minute; Vigilant counts every request.
	 */
	public function test_normal_throttles_vigilant_counts_all() {
		$this->get( '/wp/v2/users' );
		$this->get( '/wp/v2/users' );
		$this->assertSame( 1, $this->log()['~logged-out /wp/v2/users']['count'] );

		$log                                      = $this->log();
		$log['~logged-out /wp/v2/users']['last'] -= Denied_Log::THROTTLE;
		update_option( Denied_Log::OPTION, $log );
		$this->get( '/wp/v2/users' );
		$this->assertSame( 2, $this->log()['~logged-out /wp/v2/users']['count'] );

		$this->level( 'vigilant' );
		$this->get( '/wp/v2/users' );
		$this->get( '/wp/v2/users' );
		$this->assertSame( 4, $this->log()['~logged-out /wp/v2/users']['count'] );
	}

	/**
	 * An ignored entry stays ignored and keeps counting; an unknown key changes nothing.
	 */
	public function test_ignored_keeps_counting() {
		$this->level( 'vigilant' );
		$this->get( '/wp/v2/users' );
		$this->assertTrue( Denied_Log::set_ignored( '~logged-out /wp/v2/users', true ) );
		$this->get( '/wp/v2/users' );
		$this->assertTrue( Denied_Log::entries()['~logged-out /wp/v2/users']['ignored'] );
		$this->assertSame( 2, $this->log()['~logged-out /wp/v2/users']['count'] );

		$this->assertTrue( Denied_Log::set_ignored( '~logged-out /wp/v2/users', false ) );
		$this->assertFalse( Denied_Log::entries()['~logged-out /wp/v2/users']['ignored'] );

		$this->assertFalse( Denied_Log::set_ignored( 'made-up', true ) );
		$this->assertArrayNotHasKey( 'made-up', $this->log() );
		$this->assertArrayNotHasKey( 'made-up', get_option( Denied_Log::IGNORED ) );
	}

	/**
	 * A blocked request that read the log just before an Ignore, and writes its copy back just
	 * after, doesn't undo the Ignore.
	 */
	public function test_ignore_survives_a_concurrent_log_write() {
		$this->level( 'vigilant' );
		$this->get( '/wp/v2/users' );
		$copy = $this->log();

		Denied_Log::set_ignored( '~logged-out /wp/v2/users', true );
		update_option( Denied_Log::OPTION, $copy );

		$this->assertTrue( Denied_Log::entries()['~logged-out /wp/v2/users']['ignored'] );
	}

	/**
	 * An unknown level is Normal.
	 */
	public function test_unknown_level_is_normal() {
		$this->level( 'loud' );
		$this->assertSame( 'normal', Denied_Log::level() );
		update_option( Preferences::OPTION, 'garbage' );
		$this->assertSame( 'normal', Denied_Log::level() );
	}

	/**
	 * A signed-in user is logged under their sorted roles, with each managed role's reason.
	 */
	public function test_signed_in_roles() {
		$settings          = Settings::defaults();
		$settings['roles'] = array(
			'subscriber'  => array( 'default' => false ),
			'contributor' => array(
				'default'  => true,
				'prefixes' => array( '/wp/v2/users' => false ),
			),
		);
		update_option( Settings::OPTION, $settings );

		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_role( 'contributor' );
		wp_set_current_user( $user->ID );
		$this->get( '/wp/v2/users' );

		$entry = $this->log()['signed-in:contributor,subscriber /wp/v2/users'];
		$this->assertTrue( $entry['signed_in'] );
		$this->assertSame( array( 'contributor', 'subscriber' ), $entry['roles'] );
		$this->assertSame(
			array(
				'subscriber'  => null,
				'contributor' => array( 'prefixes', '/wp/v2/users' ),
			),
			$entry['reasons']
		);
	}

	/**
	 * A signed-in user with no role gets the logged-out rules, but is logged as signed in.
	 */
	public function test_roleless_user() {
		$user = self::factory()->user->create_and_get();
		$user->set_role( '' );
		wp_set_current_user( $user->ID );
		$this->get( '/wp/v2/users' );

		$entry = $this->log()['signed-in: /wp/v2/users'];
		$this->assertTrue( $entry['signed_in'] );
		$this->assertSame( array( '~logged-out' => array( 'prefixes', '/wp/v2/users' ) ), $entry['reasons'] );
	}

	/**
	 * A sub-request notes the request it ran inside.
	 */
	public function test_sub_request_notes_main_request() {
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts/';
		$this->get( '/wp/v2/users' );
		$this->assertSame( '/wp/v2/posts', $this->log()['~logged-out /wp/v2/users']['inside'] );

		$this->level( 'vigilant' );
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users';
		$this->get( '/wp/v2/users' );
		$this->assertNull( $this->log()['~logged-out /wp/v2/users']['inside'] );
	}

	/**
	 * Past the cap, a new entry drops the one seen least recently, ignored or not. An ignored one
	 * stays ignored, so it comes back ignored if it's logged again.
	 */
	public function test_cap_drops_least_recent() {
		$log = array();
		for ( $i = 0; $i < Denied_Log::CAP; $i++ ) {
			$log[ "~logged-out /r$i" ] = array(
				'last'  => 1000 + $i,
				'count' => 1,
			);
		}
		update_option( Denied_Log::OPTION, $log );
		Denied_Log::set_ignored( '~logged-out /r0', true );

		$this->get( '/wp/v2/users' );

		$log = $this->log();
		$this->assertCount( Denied_Log::CAP, $log );
		$this->assertArrayNotHasKey( '~logged-out /r0', $log );
		$this->assertArrayHasKey( '~logged-out /r1', $log );
		$this->assertArrayHasKey( '~logged-out /wp/v2/users', $log );
		$this->assertArrayHasKey( '~logged-out /r0', get_option( Denied_Log::IGNORED ) );
	}

	/**
	 * Past the cap, logged-out entries make room before signed-in ones, even newer ones.
	 */
	public function test_cap_keeps_signed_in_entries() {
		$log = array(
			'signed-in:subscriber /old' => array(
				'signed_in' => true,
				'last'      => 1,
				'count'     => 1,
			),
		);
		for ( $i = 1; $i < Denied_Log::CAP; $i++ ) {
			$log[ "~logged-out /r$i" ] = array(
				'last'  => 1000 + $i,
				'count' => 1,
			);
		}
		update_option( Denied_Log::OPTION, $log );

		$this->get( '/wp/v2/users' );

		$log = $this->log();
		$this->assertCount( Denied_Log::CAP, $log );
		$this->assertArrayHasKey( 'signed-in:subscriber /old', $log );
		$this->assertArrayNotHasKey( '~logged-out /r1', $log );
		$this->assertArrayHasKey( '~logged-out /wp/v2/users', $log );
	}

	/**
	 * A broken log is started over rather than breaking the denial.
	 */
	public function test_broken_log_replaced() {
		update_option( Denied_Log::OPTION, 'garbage' );
		$this->assertSame( 401, $this->get( '/wp/v2/users' )->get_status() );
		$this->assertSame( array( '~logged-out /wp/v2/users' ), array_keys( $this->log() ) );
	}
}
