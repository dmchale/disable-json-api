<?php
/**
 * Tests for the Admin class.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Settings page shell: menu entry, Plugins screen link, tabs.
 */
class Test_Admin extends WP_UnitTestCase {

	/**
	 * Loads the class (the plugin only loads it in wp-admin) and the menu functions.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/class-admin.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	/**
	 * Clears the requested tab.
	 */
	public function tear_down() {
		unset( $_GET['tab'], $GLOBALS['title'] );
		parent::tear_down();
	}

	/**
	 * Admins get the page under Settings at the 1.x slug; editors don't.
	 */
	public function test_page_only_for_admins() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// The hook suffix's prefix depends on the admin menu, which tests don't build.
		$this->assertStringEndsWith( '_page_disable_rest_api_settings', Admin::add_page() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Admin::add_page() );
	}

	/**
	 * The stylesheet loads on this page only.
	 */
	public function test_stylesheet_only_on_this_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$hook = Admin::add_page();

		Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_style_is( 'disable-rest-api-admin' ) );
		Admin::enqueue( $hook );
		$this->assertTrue( wp_style_is( 'disable-rest-api-admin' ) );
	}

	/**
	 * The VERSION constant matches the plugin header, so a release can't ship stale cached assets.
	 */
	public function test_version_constant_matches_header() {
		$header = get_file_data( dirname( __DIR__ ) . '/disable-json-api.php', array( 'Version' => 'Version' ) );
		$this->assertSame( $header['Version'], BinaryTemplar\DisableRestApi\VERSION );
	}

	/**
	 * The Settings link comes first in the plugin's row.
	 */
	public function test_settings_link_first() {
		$links = Admin::action_links( array( 'deactivate' => 'x' ) );
		$this->assertStringContainsString( 'options-general.php?page=disable_rest_api_settings', $links[0] );
		$this->assertSame( 'x', $links['deactivate'] );
	}

	/**
	 * A known tab is selected; a missing or unknown one falls back to Overview.
	 */
	public function test_current_tab() {
		$this->assertSame( 'overview', Admin::current_tab() );
		$_GET['tab'] = 'denied';
		$this->assertSame( 'denied', Admin::current_tab() );
		$_GET['tab'] = 'nope';
		$this->assertSame( 'overview', Admin::current_tab() );
	}

	/**
	 * The page shows all five tabs in order and marks the current one.
	 */
	public function test_render_marks_current_tab() {
		$_GET['tab']      = 'rules';
		$GLOBALS['title'] = 'Disable REST API Settings'; // Set by wp-admin before a page renders.
		ob_start();
		Admin::render();
		$html = ob_get_clean();

		$this->assertSame( 5, substr_count( $html, '<a ' ) );
		$this->assertMatchesRegularExpression( '/Overview.*Rules.*Denied.*Telemetry.*Settings/s', $html );
		$this->assertMatchesRegularExpression( '/tab=rules" class="nav-tab nav-tab-active" aria-current="page"/', $html );
	}

	/**
	 * Each row's text is picked from the stored rules; the count is rules against the default.
	 */
	public function test_reach_texts() {
		$this->assertSame( 'Everything except user accounts', Admin::reach( Settings::defaults()['logged_out'] )['text'] );
		$this->assertSame(
			'Nothing at all',
			Admin::reach(
				array(
					'default'  => 1, // Only true allows.
					'prefixes' => array( '/wp/v2/users' => false ),
				)
			)['text']
		);
		$this->assertSame( 'Everything', Admin::reach( array( 'default' => true ) )['text'] );
		$this->assertSame( 'Nothing at all', Admin::reach( array( 'default' => false ) )['text'] );
		$this->assertSame( 'Nothing at all', Admin::reach( 'broken' )['text'] );
		$this->assertSame(
			'Everything except 2 blocked',
			Admin::reach(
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
			Admin::reach(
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
		$GLOBALS['title'] = 'Disable REST API Settings';

		ob_start();
		Admin::render();
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/Logged-out visitors.*Everything except user accounts.*Editor.*Nothing at all/s', $html );
		$this->assertStringContainsString( ( count( wp_roles()->get_names() ) - 1 ) . ' roles not configured yet', $html );
		$this->assertStringContainsString( 'Administrator, Author', $html );
		$this->assertStringContainsString( 'tab=rules">Manage a role', $html );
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
		$GLOBALS['title'] = 'Disable REST API Settings';

		ob_start();
		Admin::render();
		$html = ob_get_clean();

		$this->assertSame( 1, substr_count( $html, 'is-warn' ), 'Every role is configured, so only the visitors row needs action.' );
	}
}
