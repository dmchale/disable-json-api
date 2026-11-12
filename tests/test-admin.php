<?php
/**
 * Tests for the Admin class.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;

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
}
