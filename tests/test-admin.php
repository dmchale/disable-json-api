<?php
/**
 * Tests for the Admin class.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;

/**
 * Settings page frame: menu entry, Plugins screen link, stylesheet, tabs.
 */
class Test_Admin extends WP_UnitTestCase {

	/**
	 * Loads the admin classes (the plugin only loads them in wp-admin) and the menu functions.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/class-admin.php';
		require_once dirname( __DIR__ ) . '/includes/admin/class-overview-tab.php';
		require_once dirname( __DIR__ ) . '/includes/admin/class-rules-tab.php';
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
	 * The stylesheet and script load on this page only.
	 */
	public function test_stylesheet_only_on_this_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$hook = Admin::add_page();

		Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_style_is( 'disable-rest-api-admin' ) );
		$this->assertFalse( wp_script_is( 'disable-rest-api-admin' ) );
		Admin::enqueue( $hook );
		$this->assertTrue( wp_style_is( 'disable-rest-api-admin' ) );
		$this->assertTrue( wp_script_is( 'disable-rest-api-admin' ) );
	}

	/**
	 * The VERSION constant matches the plugin header, so a release can't ship stale cached assets.
	 */
	public function test_version_constant_matches_header() {
		$header = get_file_data( dirname( __DIR__ ) . '/disable-json-api.php', array( 'Version' => 'Version' ) );
		$this->assertSame( $header['Version'], BinaryTemplar\DisableRestApi\VERSION );
	}

	/**
	 * WordPress drops the message key from the address bar once the page loads.
	 */
	public function test_notice_key_is_removable() {
		$this->assertContains( 'dra_notice', Admin::removable_query_args( array( 'updated' ) ) );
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
	 * With no tab asked for, the page shows the Overview tab's content.
	 */
	public function test_render_defaults_to_overview() {
		$GLOBALS['title'] = 'Disable REST API Settings';
		ob_start();
		Admin::render();
		$this->assertStringContainsString( 'Who can reach your REST API', ob_get_clean() );
	}
}
