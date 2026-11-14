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
	 * Clears request data.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_GET['dra_notice'], $_GET['change'], $_POST['preset'] );
		parent::tear_down();
	}

	/**
	 * Runs a form handler as an admin with a valid nonce and returns where it redirected.
	 *
	 * @param callable $handler     Handler to run.
	 * @param string   $nonce_action Nonce action it checks.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function post_as_admin( $handler, $nonce_action ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce_action );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			$handler();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * A preset replaces the logged-out rules (custom ones included) and leaves roles alone.
	 */
	public function test_visitor_preset_saves() {
		$settings                    = Settings::defaults();
		$settings['logged_out']      = array(
			'default' => false,
			'routes'  => array( '/' => true ),
		);
		$settings['roles']['editor'] = array( 'default' => false );
		update_option( Settings::OPTION, $settings );

		$_POST['preset'] = 'users';
		$location        = $this->post_as_admin( array( Overview_Tab::class, 'handle_visitor_preset' ), Overview_Tab::VISITOR_PRESET );

		$this->assertStringContainsString( 'dra_notice=visitors-saved', $location );
		$stored = get_option( Settings::OPTION );
		$this->assertSame( Settings::defaults()['logged_out'], $stored['logged_out'] );
		$this->assertSame( $settings['roles'], $stored['roles'] );

		$_POST['preset'] = 'none';
		$this->post_as_admin( array( Overview_Tab::class, 'handle_visitor_preset' ), Overview_Tab::VISITOR_PRESET );
		$this->assertSame( array( 'default' => false ), get_option( Settings::OPTION )['logged_out'] );
	}

	/**
	 * Picking the preset already in use writes nothing and says so (6.6: a save that changes nothing).
	 */
	public function test_visitor_preset_unchanged_says_nothing_saved() {
		update_option( Settings::OPTION, Settings::defaults() );

		$_POST['preset'] = 'users';
		$location        = $this->post_as_admin( array( Overview_Tab::class, 'handle_visitor_preset' ), Overview_Tab::VISITOR_PRESET );

		$this->assertStringContainsString( 'dra_notice=nothing-saved', $location );
		$this->assertFalse( get_option( Settings::OPTION_REVISIONS ) );
	}

	/**
	 * "Keep full access" with every role already configured writes nothing and says so.
	 */
	public function test_keep_full_access_unchanged_says_nothing_saved() {
		update_option( Settings::OPTION, Settings::defaults() );
		Overview_Tab::keep_full_access();
		delete_option( Settings::OPTION_REVISIONS );

		$location = $this->post_as_admin( array( Overview_Tab::class, 'handle_keep_full_access' ), Overview_Tab::KEEP_FULL_ACCESS );

		$this->assertStringContainsString( 'dra_notice=nothing-saved', $location );
		$this->assertFalse( get_option( Settings::OPTION_REVISIONS ) );
	}

	/**
	 * An unknown preset or a missing nonce saves nothing.
	 */
	public function test_visitor_preset_refuses_bad_requests() {
		update_option( Settings::OPTION, Settings::defaults() );

		$_POST['preset'] = 'everything';
		try {
			$this->post_as_admin( array( Overview_Tab::class, 'handle_visitor_preset' ), Overview_Tab::VISITOR_PRESET );
			$this->fail( 'An unknown preset was accepted.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		}

		$_POST['preset'] = 'none';
		try {
			$this->post_as_admin( array( Overview_Tab::class, 'handle_visitor_preset' ), 'some_other_action' );
			$this->fail( 'A bad nonce was accepted.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		}
	}

	/**
	 * Change opens the form with the current preset picked, and hides while it's open.
	 */
	public function test_visitor_preset_form() {
		update_option( Settings::OPTION, Settings::defaults() );
		$this->assertStringContainsString( 'change=visitors', $this->render() );
		$this->assertStringNotContainsString( 'id="dra-visitors"', $this->render() );

		$_GET['change'] = 'visitors';
		$html           = $this->render();
		$this->assertMatchesRegularExpression( '/value="users" required\s+checked/', $html );
		$this->assertStringContainsString( 'tab=rules&#038;role=~logged-out">Rules tab</a>', $html, 'The Rules tab link opens logged-out visitors.' );
		$this->assertStringNotContainsString( 'change=visitors', $html, 'The Change link hides while the form is open.' );
	}

	/**
	 * Presets are offered only when switching loses nothing; custom rules get Manage instead.
	 */
	public function test_visitors_change_or_manage() {
		$_GET['change'] = 'visitors';

		$settings               = Settings::defaults();
		$settings['logged_out'] = array( 'default' => true ); // "Everything": no rules to lose.
		update_option( Settings::OPTION, $settings );
		$html = $this->render();
		$this->assertStringContainsString( 'id="dra-visitors"', $html );
		$this->assertStringNotContainsString( 'checked', $html, 'Neither preset matches, so none is picked.' );

		$settings['logged_out'] = array(
			'default' => false,
			'routes'  => array( '/' => true ),
		);
		update_option( Settings::OPTION, $settings );
		$html = $this->render();
		$this->assertStringNotContainsString( 'id="dra-visitors"', $html, 'Custom rules never get the presets, even when asked.' );
		$this->assertMatchesRegularExpression( '/Nothing except 1 allowed<\/span>\s*<a class="button button-small" href="[^"]*tab=rules&#038;role=~logged-out">Manage</', $html );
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
		$this->assertSame( array( 'administrator' ), array_keys( array_diff_key( wp_roles()->get_names(), $stored['roles'] ) ), 'Every role is configured now, except the one that always has full access.' );
		$this->assertSame(
			array(
				'default' => true,
				'all'     => true,
			),
			$stored['roles']['subscriber']
		);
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

		$this->assertMatchesRegularExpression( '/Logged-out visitors.*Everything except user accounts.*Administrator.*Always full access.*Editor.*Nothing at all/s', $html );
		$this->assertStringContainsString( ( count( wp_roles()->get_names() ) - 2 ) . ' roles not configured yet', $html, 'Neither the configured role nor the administrator.' );
		$this->assertStringContainsString( 'Author, Contributor', $html );
		$this->assertStringContainsString( 'tab=rules">Manage a role', $html );
		$this->assertStringContainsString( 'tab=rules&#038;role=editor">Manage', $html, 'Each configured role links to its rules.' );
		$this->assertMatchesRegularExpression( '/dashicons-unlock" aria-hidden="true"><\/span>Everything except user accounts/', $html, 'Allowed by default: open lock.' );
		$this->assertMatchesRegularExpression( '/dashicons-lock" aria-hidden="true"><\/span>Nothing at all/', $html, 'Blocked by default: closed lock.' );
		$this->assertStringContainsString( 'Confirm full access for all ' . ( count( wp_roles()->get_names() ) - 2 ) . ' roles', $html );
		$this->assertStringContainsString( "data-dra-confirm=\"Really grant full access to these user roles?\n\nThis will complete your user role configuration.\"", $html );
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
