<?php
/**
 * Tests for the "What changed" list after a 1.x upgrade.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Rules_Tab;
use BinaryTemplar\DisableRestApi\Settings;
use BinaryTemplar\DisableRestApi\What_Changed;

/**
 * What changed tests ("What changed" tab).
 */
class Test_What_Changed extends WP_UnitTestCase {

	/**
	 * A 1.x option: logged-out visitors managed with posts allowed and users denied at the last save,
	 * editors managed with an empty snapshot, administrators allowed everything.
	 *
	 * @return array
	 */
	private static function old() {
		return array(
			'roles' => array(
				'none'          => array(
					'default_allow' => false,
					'allow_list'    => array(
						'/wp/v2/posts'                     => true,
						'/wp/v2/users'                     => false,
						'/wp/v2/posts/(?P&lt;id&gt;[\d]+)' => false,
					),
				),
				'editor'        => array(
					'default_allow' => false,
					'allow_list'    => array(),
				),
				'administrator' => array( 'default_allow' => true ),
				'gone'          => array(
					'default_allow' => false,
					'allow_list'    => array(),
				),
			),
		);
	}

	/**
	 * Each managed role gets the endpoints its snapshot doesn't have; "allow everything" roles, roles
	 * that are gone and endpoints with no group get nothing.
	 */
	public function test_build() {
		$routes = array(
			'/'                          => '',
			'/batch/v1'                  => '',
			'/wp/v2/posts'               => 'wp/v2',
			'/wp/v2/posts/(?P<id>[\d]+)' => 'wp/v2',
			'/wp/v2/users'               => 'wp/v2',
			'/wp/v2/font-families'       => 'wp/v2',
			'/wc/store/v1/cart'          => 'wc/store/v1',
		);
		$this->assertSame(
			array(
				Rules_Tab::VISITORS => array( '/wp/v2/font-families', '/wc/store/v1/cart' ),
				'editor'            => array( '/wp/v2/posts', '/wp/v2/posts/(?P<id>[\d]+)', '/wp/v2/users', '/wp/v2/font-families', '/wc/store/v1/cart' ),
			),
			What_Changed::build( self::old(), $routes, array( 'editor', 'administrator' ) )
		);
		$this->assertSame( array(), What_Changed::build( 'damaged', $routes, array() ) );
	}

	/**
	 * The list is frozen the first time it's worked out: endpoints added later never join it, and a
	 * site that wasn't migrated has none.
	 */
	public function test_frozen() {
		$this->assertSame( array(), What_Changed::lists(), 'A fresh install has nothing.' );
		$this->assertFalse( get_option( What_Changed::OPTION ) );

		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, self::old() );
		Settings::load(); // Migrates.
		$lists = What_Changed::lists();
		$this->assertContains( '/wp/v2/font-families', $lists[ Rules_Tab::VISITORS ] );
		$this->assertArrayNotHasKey( 'administrator', $lists );
		$this->assertArrayNotHasKey( 'gone', $lists );

		// A plugin installed after the upgrade.
		rest_get_server()->register_route(
			'later/v1',
			'/later/v1/thing',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => '__return_true',
					'permission_callback' => '__return_true',
				),
			)
		);
		$this->assertSame( $lists, What_Changed::lists() );
		$this->assertNotContains( '/later/v1/thing', What_Changed::lists()[ Rules_Tab::VISITORS ] );
		$this->assertFalse( wp_load_alloptions()[ What_Changed::OPTION ] ?? false, 'Not autoloaded.' );
	}

	/**
	 * Allowed again is read live from the rules; kept blocked comes from the settings; the rest is to review.
	 */
	public function test_states() {
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, self::old() );
		$settings = Settings::load();
		$this->assertSame( 'review', What_Changed::state( $settings, Rules_Tab::VISITORS, '/wp/v2/font-families', 'wp/v2' ) );

		$settings['logged_out']['namespaces'] = array( 'wp/v2' => true ); // Allowed from the Rules tab, say.
		$this->assertSame( 'allowed', What_Changed::state( $settings, Rules_Tab::VISITORS, '/wp/v2/font-families', 'wp/v2' ) );

		$settings['migration']['kept'] = array( 'editor' => array( '/wp/v2/users' ) );
		$this->assertSame( 'kept', What_Changed::state( $settings, 'editor', '/wp/v2/users', 'wp/v2' ) );
		$this->assertSame( 'review', What_Changed::state( $settings, 'editor', '/wp/v2/posts', 'wp/v2' ) );

		$settings['roles']['editor']['routes'] = array( '/wp/v2/users' => true );
		$this->assertSame( 'allowed', What_Changed::state( $settings, 'editor', '/wp/v2/users', 'wp/v2' ), 'Allowed wins over kept.' );
	}

	/**
	 * The count to review drops as entries are allowed or kept; endpoints gone since the freeze don't count.
	 */
	public function test_to_review() {
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, self::old() );
		Settings::load();
		$entries = What_Changed::entries();
		$total   = What_Changed::to_review();
		$this->assertGreaterThan( 0, $total );
		$this->assertSame( array_sum( array_map( 'count', $entries ) ), $total );

		$settings                      = Settings::load();
		$settings['migration']['kept'] = array( 'editor' => array( '/wp/v2/users' ) );
		update_option( Settings::OPTION, $settings );
		$this->assertSame( $total - 1, What_Changed::to_review() );

		$frozen                                   = get_option( What_Changed::OPTION );
		$frozen['lists'][ Rules_Tab::VISITORS ][] = '/no-longer/v1/here';
		update_option( What_Changed::OPTION, $frozen );
		$this->assertSame( $total - 1, What_Changed::to_review(), 'Gone endpoints are left out.' );
	}
}
