<?php
/**
 * Tests for the route matcher (includes/class-route-matcher.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Route_Matcher;

/**
 * Route matcher tests. See rules model 2d.
 */
class Test_Route_Matcher extends WP_UnitTestCase {

	/**
	 * A fresh REST server with core's routes registered.
	 *
	 * @var WP_REST_Server
	 */
	private $server;

	/**
	 * Sets up a fresh REST server.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Drops the REST server so other tests start clean.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Matches a path with an ID to its regex route pattern.
	 */
	public function test_matches_route_with_id() {
		$this->assertSame( '/wp/v2/posts/(?P<id>[\d]+)', $this->match( 'GET', '/wp/v2/posts/1' ) );
	}

	/**
	 * Registration order wins, as in core: /users/me isn't taken for an ID.
	 */
	public function test_registration_order_wins() {
		$this->assertSame( '/wp/v2/users/me', $this->match( 'GET', '/wp/v2/users/me' ) );
	}

	/**
	 * A route that exists but has no handler for the method is no route.
	 */
	public function test_wrong_method_is_no_route() {
		$this->assertNull( $this->match( 'DELETE', '/wp/v2/types' ) );
	}

	/**
	 * A path no route covers is no route.
	 */
	public function test_unknown_path_is_no_route() {
		$this->assertNull( $this->match( 'GET', '/nope/v1/nothing' ) );
	}

	/**
	 * HEAD falls back to a GET-only handler, as in core.
	 */
	public function test_head_falls_back_to_get() {
		register_rest_route(
			'dra-test/v1',
			'/get-only',
			array(
				'methods'             => 'GET',
				'callback'            => '__return_true',
				'permission_callback' => '__return_true',
			)
		);

		$this->assertSame( '/dra-test/v1/get-only', $this->match( 'HEAD', '/dra-test/v1/get-only' ) );
	}

	/**
	 * Matching is case-insensitive, as in core.
	 */
	public function test_case_insensitive() {
		$this->assertSame( '/wp/v2/posts', $this->match( 'GET', '/WP/V2/POSTS' ) );
	}

	/**
	 * The matcher writes into the request it's given, so it must only see a copy.
	 */
	public function test_original_request_untouched() {
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/1' );

		Route_Matcher::match( $this->server, $request );

		$this->assertSame( array(), $request->get_url_params() );
		$this->assertSame( array(), $request->get_attributes() );
		$this->assertSame( array(), $request->get_default_params() );
	}

	/**
	 * Canary: core's matcher still exists and takes just the request.
	 */
	public function test_core_matcher_signature() {
		$method = new ReflectionMethod( 'WP_REST_Server', 'match_request_to_handler' );
		$this->assertSame( 1, $method->getNumberOfRequiredParameters() );
	}

	/**
	 * A server swapped in via wp_rest_server_class still gets its own matcher called.
	 */
	public function test_server_subclass_matcher_is_called() {
		$server = new class() extends WP_REST_Server {
			/**
			 * Returns a fixed match, the shape core returns.
			 *
			 * @param WP_REST_Request $request Request.
			 * @return array
			 */
			protected function match_request_to_handler( $request ) {
				return array( '/subclass/route', array() );
			}
		};

		$this->assertSame( '/subclass/route', Route_Matcher::match( $server, new WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
	}

	/**
	 * If core's matcher throws, we report a failure (which enforcement denies).
	 */
	public function test_throwing_matcher_is_failure() {
		$server = new class() extends WP_REST_Server {
			/**
			 * Simulates a changed core signature.
			 *
			 * @param WP_REST_Request $request Request.
			 * @throws ArgumentCountError Always.
			 */
			protected function match_request_to_handler( $request ) {
				throw new ArgumentCountError( 'changed signature' );
			}
		};

		$this->assertWPError( Route_Matcher::match( $server, new WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
	}

	/**
	 * If core's matcher returns something unexpected, we report a failure.
	 */
	public function test_unexpected_result_is_failure() {
		$server = new class() extends WP_REST_Server {
			/**
			 * Simulates a changed core return value.
			 *
			 * @param WP_REST_Request $request Request.
			 * @return string
			 */
			protected function match_request_to_handler( $request ) {
				return 'junk';
			}
		};

		$this->assertWPError( Route_Matcher::match( $server, new WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
	}

	/**
	 * Matches a request against the test server.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Route path.
	 * @return string|null|WP_Error
	 */
	private function match( $method, $path ) {
		return Route_Matcher::match( $this->server, new WP_REST_Request( $method, $path ) );
	}
}
