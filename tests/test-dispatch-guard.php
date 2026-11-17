<?php
/**
 * Tests for the dispatch guard (includes/class-dispatch-guard.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Denied_Log;
use BinaryTemplar\DisableRestApi\Dispatch_Guard;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Dispatch guard tests, through core's REST server with the strict default settings unless a test
 * stores its own (logged-out users denied everything, every role unmanaged). See spec 2 and 3,
 * internal dispatch policy, denial response, rules model 1 and 2e.
 *
 * Tests never define REST_REQUEST, so every dispatch here is "internal"; the opt-in filter
 * stands in for a real REST HTTP request.
 */
class Test_Dispatch_Guard extends WP_UnitTestCase {

	/**
	 * Sets up a fresh REST server, logged out.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		wp_set_current_user( 0 );
		update_option( Settings::OPTION, Settings::strict_defaults() );

		// Each test is a new "request" for the once-per-request deprecation notice.
		\Closure::bind(
			function () {
				self::$legacy_bypass_noted = false;
			},
			null,
			Dispatch_Guard::class
		)();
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
	 * Checks every dispatch, as inside a REST HTTP request.
	 */
	private function check_all() {
		add_filter( 'disable_rest_api_check_internal_requests', '__return_true' );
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
	 * Asserts the response is our denial with the given status.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param int              $status   Expected HTTP status.
	 */
	private function assertDenied( $response, $status ) {
		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( 'rest_cannot_access', $response->get_data()['code'] );
		$this->assertSame( 'DRA: You don\'t have access to this REST API endpoint.', $response->get_data()['message'] );
	}

	/**
	 * Hooked late, so earlier filters' results are judged.
	 */
	public function test_hooked_late() {
		$this->assertSame( PHP_INT_MAX, has_filter( 'rest_pre_dispatch', array( Dispatch_Guard::class, 'check' ) ) );
	}

	/**
	 * Outside a REST HTTP request (e.g. rendering a page), dispatches aren't checked by default.
	 */
	public function test_internal_dispatch_exempt_by_default() {
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * Logged-out users are denied with 401.
	 */
	public function test_logged_out_denied_401() {
		$this->check_all();
		$this->assertDenied( $this->get( '/wp/v2/posts' ), 401 );
	}

	/**
	 * Every denial fires the action with the request and the error, including the unlogged index;
	 * an allowed dispatch doesn't.
	 */
	public function test_denied_action() {
		$this->check_all();
		$settings               = Settings::load();
		$settings['logged_out'] = array(
			'default' => false,
			'routes'  => array( '/wp/v2/posts' => true ),
		);
		update_option( Settings::OPTION, $settings );
		$seen = array();
		add_action(
			'disable_rest_api_denied',
			function ( $request, $error ) use ( &$seen ) {
				$seen[] = array( $request->get_route(), $error->get_error_code(), $error->get_error_data()['status'] );
			},
			10,
			2
		);

		$this->get( '/wp/v2/posts' );
		$this->get( '/wp/v2/users' );
		$this->get( '/' );
		$this->assertSame(
			array(
				array( '/wp/v2/users', 'rest_cannot_access', 401 ),
				array( '/', 'rest_cannot_access', 401 ),
			),
			$seen
		);
	}

	/**
	 * On a fresh install, logged-out users are denied the user endpoints and nothing else
	 * (rules model 1, fresh-install default).
	 */
	public function test_fresh_install_denies_only_user_endpoints() {
		$this->check_all();
		delete_option( Settings::OPTION );

		$this->assertDenied( $this->get( '/wp/v2/users' ), 401 );
		$this->assertDenied( $this->get( '/wp/v2/users/' . self::factory()->user->create() ), 401 );
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * A path that matches no route gets the same denial, not a 404 (2e).
	 */
	public function test_no_route_denied_not_404() {
		$this->check_all();
		$this->assertDenied( $this->get( '/acme-payroll/v1/employees' ), 401 );
	}

	/**
	 * The API index follows the role's default, ignoring a stored rule, and its denials aren't logged (6.4).
	 */
	public function test_index_follows_default_and_isnt_logged() {
		$this->check_all();
		$settings               = Settings::load();
		$settings['logged_out'] = array(
			'default' => false,
			'routes'  => array( '/' => true ),
		);
		update_option( Settings::OPTION, $settings );

		$this->assertDenied( $this->get( '/' ), 401 );
		$this->assertSame( array(), get_option( Denied_Log::OPTION, array() ) );
		$this->assertDenied( $this->get( '/wp/v2/posts' ), 401 );
		$this->assertCount( 1, get_option( Denied_Log::OPTION, array() ), 'Other denials are still logged.' );
	}

	/**
	 * A role nobody manages has full access.
	 */
	public function test_unmanaged_role_allowed() {
		$this->check_all();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * Stored settings are enforced: a managed role is denied what it doesn't allow.
	 */
	public function test_stored_settings_enforced() {
		update_option(
			Settings::OPTION,
			array(
				'schema'     => 1,
				'logged_out' => array( 'default' => false ),
				'roles'      => array(
					'subscriber' => array(
						'default' => false,
						'routes'  => array( '/wp/v2/posts' => true ),
					),
				),
			)
		);
		$this->check_all();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
		$this->assertDenied( $this->get( '/wp/v2/pages' ), 403 );
	}

	/**
	 * 1.x settings are migrated on the first request and enforced.
	 */
	public function test_1x_settings_migrated_and_enforced() {
		delete_option( Settings::OPTION );
		add_option(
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
		$this->check_all();
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
		$this->assertDenied( $this->get( '/wp/v2/pages' ), 401 );
	}

	/**
	 * A logged-in user with no role gets the logged-out rules, denied with 403.
	 */
	public function test_roleless_user_denied_403() {
		$this->check_all();
		wp_set_current_user( self::factory()->user->create( array( 'role' => '' ) ) );
		$this->assertDenied( $this->get( '/wp/v2/posts' ), 403 );
	}

	/**
	 * Multisite super admins always get full access, even with no role on the site.
	 */
	public function test_super_admin_allowed() {
		$this->skipWithoutMultisite();
		$this->check_all();

		$user_id = self::factory()->user->create( array( 'role' => '' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * Anyone who can change the settings always gets full access, whatever the administrator role's rules say.
	 */
	public function test_settings_managers_allowed() {
		$this->check_all();
		$settings                           = Settings::defaults();
		$settings['roles']['administrator'] = array( 'default' => false );
		$settings['roles']['editor']        = array( 'default' => false );
		update_option( Settings::OPTION, $settings );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertDenied( $this->get( '/wp/v2/posts' ), 403 );
		wp_get_current_user()->add_cap( 'manage_options' );
		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * The bypass filter lets a dispatch through unchecked.
	 */
	public function test_bypass_allows() {
		$this->check_all();
		add_filter( 'disable_rest_api_bypass', '__return_true' );

		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * The bypass filter gets the request, so it can bypass one route only.
	 */
	public function test_bypass_per_route() {
		$this->check_all();
		add_filter(
			'disable_rest_api_bypass',
			function ( $bypass, $request ) {
				return '/wp/v2/posts' === $request->get_route();
			},
			10,
			2
		);

		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
		$this->assertDenied( $this->get( '/wp/v2/pages' ), 401 );
	}

	/**
	 * Bypass can't turn an earlier filter's error into a success.
	 */
	public function test_bypass_keeps_earlier_error() {
		$this->check_all();
		add_filter( 'disable_rest_api_bypass', '__return_true' );
		add_filter(
			'rest_pre_dispatch',
			function () {
				return new WP_Error( 'other_plugin', 'Nope.', array( 'status' => 418 ) );
			}
		);

		$this->assertSame( 418, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * The 1.x bypass filter still works, with a deprecation notice.
	 */
	public function test_legacy_bypass_allows() {
		$this->setExpectedDeprecated( 'dra_allow_rest_api' );
		$this->check_all();
		add_filter( 'dra_allow_rest_api', '__return_true' );

		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
	}

	/**
	 * The new bypass filter gets the 1.x result and has the final say.
	 */
	public function test_new_bypass_overrides_legacy() {
		$this->setExpectedDeprecated( 'dra_allow_rest_api' );
		$this->check_all();
		add_filter( 'dra_allow_rest_api', '__return_true' );
		add_filter( 'disable_rest_api_bypass', '__return_false' );

		$this->assertDenied( $this->get( '/wp/v2/posts' ), 401 );
	}

	/**
	 * Inside a real REST request the deprecation still fires for debugging tools, but raises no PHP
	 * error that could be printed into the JSON. In its own process, since REST_REQUEST can't be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_legacy_bypass_no_php_error_in_rest_response() {
		$this->setExpectedDeprecated( 'dra_allow_rest_api' );
		define( 'REST_REQUEST', true );
		remove_filter( 'deprecated_hook_trigger_error', '__return_false' ); // The test case's own mute, which would hide ours.
		add_filter( 'dra_allow_rest_api', '__return_true' );
		$raised = null;
		add_action(
			'deprecated_hook_run',
			function () use ( &$raised ) {
				$raised = apply_filters( 'deprecated_hook_trigger_error', true );
			}
		);

		$this->assertSame( 200, $this->get( '/wp/v2/posts' )->get_status() );
		$this->assertFalse( $raised );
		$this->assertFalse( has_filter( 'deprecated_hook_trigger_error' ), 'Muted only while it fires.' );
	}

	/**
	 * The deprecation notice fires once per request, not once per dispatch.
	 */
	public function test_legacy_bypass_notice_once_per_request() {
		$this->setExpectedDeprecated( 'dra_allow_rest_api' );
		$this->check_all();
		add_filter( 'dra_allow_rest_api', '__return_false' );

		$notices = 0;
		add_action(
			'deprecated_hook_run',
			function () use ( &$notices ) {
				++$notices;
			}
		);

		$this->get( '/wp/v2/posts' );
		$this->get( '/wp/v2/pages' );
		$this->assertSame( 1, $notices );
	}

	/**
	 * The message filter changes only the text, and gets the request so it can vary per route.
	 */
	public function test_error_message_filtered() {
		$this->check_all();
		add_filter(
			'disable_rest_api_error_message',
			function ( $message, $request ) {
				return 'Custom for ' . $request->get_route();
			},
			10,
			2
		);

		$response = $this->get( '/wp/v2/posts' );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_cannot_access', $response->get_data()['code'] );
		$this->assertSame( 'Custom for /wp/v2/posts', $response->get_data()['message'] );
	}

	/**
	 * An earlier filter serving the request itself is still denied.
	 */
	public function test_earlier_response_still_denied() {
		$this->check_all();
		add_filter(
			'rest_pre_dispatch',
			function () {
				return new WP_REST_Response( 'served elsewhere' );
			}
		);

		$this->assertDenied( $this->get( '/wp/v2/posts' ), 401 );
	}

	/**
	 * An earlier filter's error passes through unchanged.
	 */
	public function test_earlier_error_passes_through() {
		$this->check_all();
		add_filter(
			'rest_pre_dispatch',
			function () {
				return new WP_Error( 'other_plugin', 'Nope.', array( 'status' => 418 ) );
			}
		);

		$response = $this->get( '/wp/v2/posts' );
		$this->assertSame( 418, $response->get_status() );
		$this->assertSame( 'other_plugin', $response->get_data()['code'] );
	}

	/**
	 * An earlier filter's error response passes through unchanged too.
	 */
	public function test_earlier_error_response_passes_through() {
		$this->check_all();
		add_filter(
			'rest_pre_dispatch',
			function () {
				return new WP_REST_Response( array( 'code' => 'other_plugin' ), 418 );
			}
		);

		$response = $this->get( '/wp/v2/posts' );
		$this->assertSame( 418, $response->get_status() );
		$this->assertSame( 'other_plugin', $response->get_data()['code'] );
	}

	/**
	 * `_embed` sub-requests are checked: the 1.x author leak (spec 3).
	 */
	public function test_embed_checked() {
		self::factory()->post->create( array( 'post_author' => self::factory()->user->create() ) );

		// Leave the outer posts request unchecked, so only the embedded users request is judged.
		add_filter(
			'disable_rest_api_check_internal_requests',
			function ( $check, $request ) {
				return 0 === strpos( $request->get_route(), '/wp/v2/users' );
			},
			10,
			2
		);

		$response = $this->get( '/wp/v2/posts' );
		$this->assertSame( 200, $response->get_status() );

		$data   = rest_get_server()->response_to_data( $response, true );
		$author = $data[0]['_embedded']['author'][0];
		$this->assertSame( 'rest_cannot_access', $author['code'] );
		$this->assertArrayNotHasKey( 'name', $author );
	}

	/**
	 * The batch endpoint itself always passes, with no rule for it, and each sub-request is checked (spec 3, 6.4).
	 */
	public function test_batch_sub_requests_checked() {
		$this->check_all();

		$request = new WP_REST_Request( 'POST', '/batch/v1' );
		$request->set_body_params(
			array(
				'requests' => array(
					array(
						'method' => 'POST',
						'path'   => '/wp/v2/posts',
						'body'   => array( 'title' => 'Hi' ),
					),
				),
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 207, $response->get_status() );

		$sub = $response->get_data()['responses'][0];
		$this->assertSame( 401, $sub['status'] );
		$this->assertSame( 'rest_cannot_access', $sub['body']['code'] );
	}

	/**
	 * If core's matcher fails, the request is denied (2d safeguard).
	 */
	public function test_matcher_failure_denied() {
		$this->check_all();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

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

		$this->assertDenied( Dispatch_Guard::check( null, $server, new WP_REST_Request( 'GET', '/wp/v2/posts' ) ), 403 );
	}
}
