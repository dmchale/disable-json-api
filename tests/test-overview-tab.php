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
