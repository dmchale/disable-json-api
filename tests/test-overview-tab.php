<?php
/**
 * Tests for the Overview tab.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Overview_Tab;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Overview: the "who can reach your REST API" box.
 */
class Test_Overview_Tab extends WP_UnitTestCase {

	/**
	 * Loads the admin classes (the plugin only loads them in wp-admin).
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/class-admin.php';
		require_once dirname( __DIR__ ) . '/includes/admin/class-overview-tab.php';
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_GET['dra_notice'] );
		parent::tear_down();
	}

	/**
	 * "Keep full access" stores every unconfigured role as allow-everything and leaves the rest alone.
	 */
	public function test_keep_full_access() {
		$settings                    = Settings::defaults();
		$settings['roles']['editor'] = array( 'default' => false );
		update_option( Settings::OPTION, $settings );

		Overview_Tab::keep_full_access();

		$stored = get_option( Settings::OPTION );
		$this->assertSame( $settings['logged_out'], $stored['logged_out'] );
		$this->assertSame( array( 'default' => false ), $stored['roles']['editor'] );
		$this->assertSame( array(), array_diff_key( wp_roles()->get_names(), $stored['roles'] ), 'Every role is configured now.' );
		$this->assertSame( array( 'default' => true ), $stored['roles']['subscriber'] );
	}

	/**
	 * A malformed roles list is left alone: it denies every role, and full access would loosen that.
	 */
	public function test_keep_full_access_leaves_malformed_roles() {
		$settings          = Settings::defaults();
		$settings['roles'] = 'broken';
		update_option( Settings::OPTION, $settings );

		Overview_Tab::keep_full_access();

		$this->assertSame( 'broken', get_option( Settings::OPTION )['roles'] );
	}

	/**
	 * The form handler needs a valid nonce and an admin, then saves and redirects back.
	 */
	public function test_keep_full_access_handler_checks_nonce_and_capability() {
		update_option( Settings::OPTION, Settings::defaults() );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertRefused( null );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertRefused( wp_create_nonce( Overview_Tab::KEEP_FULL_ACCESS ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Overview_Tab::KEEP_FULL_ACCESS );
		try {
			Overview_Tab::handle_keep_full_access();
			$this->fail( 'Expected a redirect.' );
		} catch ( WPDieException $e ) {
			$this->fail( 'Admin with a valid nonce was refused.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'page=disable_rest_api_settings&dra_notice=full-access-kept', $e->getMessage() );
		}
		$this->assertArrayHasKey( 'subscriber', get_option( Settings::OPTION )['roles'] );
	}

	/**
	 * Asserts the handler refuses the request with this nonce and saves nothing.
	 *
	 * @param string|null $nonce Nonce to send, or null for none.
	 */
	private function assertRefused( $nonce ) {
		$_REQUEST['_wpnonce'] = $nonce;
		try {
			Overview_Tab::handle_keep_full_access();
			$this->fail( 'Expected the request to be refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), get_option( Settings::OPTION )['roles'] );
		}
	}

	/**
	 * The redirect's key picks one of the tab's fixed messages; an unknown key shows none.
	 */
	public function test_notice_by_key() {
		$_GET['dra_notice'] = 'full-access-kept';
		$this->assertStringContainsString( 'Saved. Those roles keep full access.', $this->render() );

		$_GET['dra_notice'] = 'made-up';
		$this->assertStringNotContainsString( 'notice', $this->render() );
	}

	/**
	 * Prints the tab and returns its HTML.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		Overview_Tab::render();
		return ob_get_clean();
	}

	/**
	 * Each row's text is picked from the stored rules; the count is rules against the default.
	 */
	public function test_reach_texts() {
		$this->assertSame( 'Everything except user accounts', Overview_Tab::reach( Settings::defaults()['logged_out'] )['text'] );
		$this->assertSame(
			'Nothing at all',
			Overview_Tab::reach(
				array(
					'default'  => 1, // Only true allows.
					'prefixes' => array( '/wp/v2/users' => false ),
				)
			)['text']
		);
		$this->assertSame( 'Everything', Overview_Tab::reach( array( 'default' => true ) )['text'] );
		$this->assertSame( 'Nothing at all', Overview_Tab::reach( array( 'default' => false ) )['text'] );
		$this->assertSame( 'Nothing at all', Overview_Tab::reach( 'broken' )['text'] );
		$this->assertSame(
			'Everything except 2 blocked',
			Overview_Tab::reach(
				array(
					'default'    => true,
					'namespaces' => array( 'wp/v2' => true ), // On hold: matches the default, not counted.
					'prefixes'   => array( '/wp/v2/users' => false ),
					'routes'     => array( '/' => false ),
				)
			)['text']
		);
		$this->assertSame(
			'Nothing except 1 allowed',
			Overview_Tab::reach(
				array(
					'default'    => false,
					'namespaces' => array( 'wp/v2' => true ),
				)
			)['text']
		);
	}

	/**
	 * Overview lists logged-out visitors and managed roles, and counts the unmanaged ones.
	 */
	public function test_overview_rows() {
		$settings                    = Settings::defaults();
		$settings['roles']['editor'] = array( 'default' => false );
		update_option( Settings::OPTION, $settings );

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/Logged-out visitors.*Everything except user accounts.*Editor.*Nothing at all/s', $html );
		$this->assertStringContainsString( ( count( wp_roles()->get_names() ) - 1 ) . ' roles not configured yet', $html );
		$this->assertStringContainsString( 'Administrator, Author', $html );
		$this->assertStringContainsString( 'tab=rules">Manage a role', $html );
		$this->assertStringContainsString( 'Keep full access for all ' . ( count( wp_roles()->get_names() ) - 1 ) . ' roles', $html );
		$this->assertSame( 1, substr_count( $html, 'is-warn' ), 'Only the unconfigured roles need action.' );
	}

	/**
	 * Logged-out visitors reaching everything is flagged; a role choosing that is not.
	 */
	public function test_visitors_reaching_everything_warns() {
		update_option(
			Settings::OPTION,
			array(
				'schema'     => Settings::SCHEMA,
				'logged_out' => array( 'default' => true ),
				'roles'      => array_fill_keys( array_keys( wp_roles()->get_names() ), array( 'default' => true ) ),
			)
		);

		$this->assertSame( 1, substr_count( $this->render(), 'is-warn' ), 'Every role is configured, so only the visitors row needs action.' );
	}
}
