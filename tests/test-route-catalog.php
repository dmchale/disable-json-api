<?php
/**
 * Tests for the endpoint list read from a REST request.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Inactive_Rules_Tab;
use BinaryTemplar\DisableRestApi\Route_Catalog;
use BinaryTemplar\DisableRestApi\Settings;
use BinaryTemplar\DisableRestApi\What_Changed;

/**
 * Route catalog tests: the endpoint list, fetched from a REST request.
 */
class Test_Route_Catalog extends WP_UnitTestCase {

	/**
	 * Logs in a user with the role.
	 *
	 * @param string $role Role slug.
	 */
	private function log_in( $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Stores a list with an endpoint the admin page can't see, as WooCommerce's Store API is there.
	 */
	private function store_with_rest_only_route() {
		Route_Catalog::capture( rest_get_server() );
		$stored = get_option( Route_Catalog::OPTION );

		$stored['routes']['/wc/store/v1/cart'] = 'wc/store/v1';
		update_option( Route_Catalog::OPTION, $stored, false );
	}

	/**
	 * The REST index with the marker stores the list for an administrator, and answers with a summary
	 * instead of the index; anyone else, another route, or no marker gets the normal answer.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_capture_on_the_index() {
		define( 'REST_REQUEST', true );
		$ask = function ( $route, $marker = true ) {
			$request = new WP_REST_Request( 'GET', $route );
			if ( $marker ) {
				$request->set_param( Route_Catalog::PARAM, '1' );
			}
			return rest_get_server()->dispatch( $request );
		};

		$this->log_in( 'editor' );
		$this->assertArrayHasKey( 'namespaces', $ask( '/' )->get_data(), 'Not an administrator: the normal index.' );
		$this->assertFalse( get_option( Route_Catalog::OPTION ) );

		$this->log_in( 'administrator' );
		$this->assertArrayHasKey( 'namespaces', $ask( '/', false )->get_data(), 'No marker: the normal index.' );
		$this->assertArrayNotHasKey( 'routes', (array) $ask( '/wp/v2/posts' )->get_data(), 'Another route: its normal answer.' );
		$this->assertFalse( get_option( Route_Catalog::OPTION ) );

		$data = $ask( '/' )->get_data();
		$this->assertSame( count( rest_get_server()->get_routes() ), $data['routes'] );
		$this->assertTrue( $data['changed'] );
		$this->assertSame( 'wp/v2', get_option( Route_Catalog::OPTION )['routes']['/wp/v2/posts'] );
		$this->assertTrue( Route_Catalog::is_complete() );
		$this->assertFalse( $ask( '/' )->get_data()['changed'], 'Same endpoints the second time.' );
	}

	/**
	 * The list stops being current when a plugin or the theme changes, or after a day.
	 */
	public function test_is_complete() {
		$this->assertFalse( Route_Catalog::is_complete(), 'Never read.' );
		Route_Catalog::capture( rest_get_server() );
		$this->assertTrue( Route_Catalog::is_complete() );

		update_option( 'active_plugins', array( 'something/new.php' ) );
		$this->assertFalse( Route_Catalog::is_complete(), 'A plugin was activated.' );
		Route_Catalog::capture( rest_get_server() );
		$this->assertTrue( Route_Catalog::is_complete() );

		$stored       = get_option( Route_Catalog::OPTION );
		$stored['at'] = time() - Route_Catalog::MAX_AGE - 1;
		update_option( Route_Catalog::OPTION, $stored, false );
		$this->assertFalse( Route_Catalog::is_complete(), 'Older than a day.' );
	}

	/**
	 * The screens see endpoints only a REST request registers, plus everything the admin page has.
	 */
	public function test_routes_merge() {
		$this->store_with_rest_only_route();
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					'admin-only/v1',
					'/thing',
					array(
						'methods'             => 'GET',
						'callback'            => '__return_null',
						'permission_callback' => '__return_true',
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null; // A new page load's server, with the admin-only route.
		$routes                    = Route_Catalog::routes();
		$this->assertSame( 'wc/store/v1', $routes['/wc/store/v1/cart'], 'From the stored list.' );
		$this->assertSame( 'admin-only/v1', $routes['/admin-only/v1/thing'], 'From this page load.' );
		$this->assertSame( 'wp/v2', Route_Catalog::route_namespace( '/wp/v2/posts' ) );
		$this->assertNull( Route_Catalog::route_namespace( '/nowhere' ) );
	}

	/**
	 * A rule for an endpoint only the stored list has isn't inactive, and nothing is called inactive
	 * while the list isn't current.
	 */
	public function test_inactive_rules_use_the_list() {
		$this->log_in( 'administrator' );
		$settings               = Settings::defaults();
		$settings['logged_out'] = array(
			'default'    => false,
			'namespaces' => array( 'wc/store/v1' => true ),
			'routes'     => array(
				'/wc/store/v1/cart' => true,
				'/gone/v1/thing'    => true,
			),
		);
		update_option( Settings::OPTION, $settings );

		$this->assertSame( array(), Inactive_Rules_Tab::rules(), 'Not current: nothing is called inactive.' );

		$this->store_with_rest_only_route();
		$keys = array_column( Inactive_Rules_Tab::rules(), 'key' );
		$this->assertSame( array( '/gone/v1/thing' ), $keys, 'The Store API rules are active.' );
	}

	/**
	 * What changed waits for a current list, then includes endpoints only a REST request registers.
	 */
	public function test_what_changed_waits_for_the_list() {
		update_option(
			Settings::OPTION_1X,
			array(
				'roles' => array(
					'none' => array(
						'default_allow' => false,
						'allow_list'    => array( '/wp/v2/posts' => true ),
					),
				),
			)
		);
		Settings::load(); // Migrates.

		$this->assertNull( What_Changed::lists() );
		$this->assertFalse( get_option( What_Changed::OPTION ), 'Not frozen from an incomplete list.' );

		$this->store_with_rest_only_route();
		$this->assertContains( '/wc/store/v1/cart', What_Changed::lists()['~logged-out'] );
	}
}
