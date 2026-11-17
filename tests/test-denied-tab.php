<?php
/**
 * Tests for the Denied tab (includes/admin/class-denied-tab.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Denied_Log;
use BinaryTemplar\DisableRestApi\Denied_Tab;
use BinaryTemplar\DisableRestApi\Preferences;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Denied tab: listing the log ("Denied tab details").
 */
class Test_Denied_Tab extends WP_UnitTestCase {

	/**
	 * Rules that block everything for logged-out visitors and subscribers, so the sample entries are all still blocked.
	 */
	public function set_up() {
		parent::set_up();
		$settings                        = Settings::strict_defaults();
		$settings['roles']['subscriber'] = array( 'default' => false );
		update_option( Settings::OPTION, $settings );
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		$_GET = array();
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	/**
	 * Clear log needs a valid nonce and an admin, then deletes every entry and redirects back with a message.
	 */
	public function test_clear_log() {
		update_option( Denied_Log::OPTION, array( 'a' => self::entry( '/wp/v2/users' ) ) );
		update_option( Denied_Log::IGNORED, array( 'a' => true ) );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		$refused = function ( $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce;
			try {
				Denied_Tab::handle_clear();
				$this->fail( 'Expected the request to be refused.' );
			} catch ( WPDieException $e ) {
				$this->assertNotEmpty( Denied_Log::entries() );
			}
		};

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$refused( null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$refused( wp_create_nonce( Denied_Tab::CLEAR ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Denied_Tab::CLEAR );
		try {
			Denied_Tab::handle_clear();
			$this->fail( 'Expected a redirect.' );
		} catch ( WPDieException $e ) {
			$this->fail( 'Admin with a valid nonce was refused.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'tab=denied', $e->getMessage() );
			$this->assertStringContainsString( 'dra_notice=log-cleared', $e->getMessage() );
		}
		$this->assertFalse( get_option( Denied_Log::OPTION ) );
		$this->assertFalse( get_option( Denied_Log::IGNORED ), 'Clearing forgets the ignored keys too.' );
		$this->assertStringContainsString( 'Cleared the denied log.', $this->render( array( 'dra_notice' => 'log-cleared' ) ) );
	}

	/**
	 * The Clear log button only shows when there's something to clear, and its confirmation counts ignored entries too.
	 */
	public function test_clear_log_button() {
		$this->assertStringNotContainsString( 'Clear log', $this->render() );

		update_option(
			Denied_Log::OPTION,
			array(
				'a' => self::entry( '/wp/v2/users' ),
				'b' => self::entry( '/wp/v2/posts' ),
			)
		);
		update_option( Denied_Log::IGNORED, array( 'b' => true ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Clear log', $html );
		$this->assertStringContainsString( 'value="' . Denied_Tab::CLEAR . '"', $html );
		$this->assertStringContainsString( 'This permanently deletes all 2 entries.', $html );
	}

	/**
	 * Runs the Ignore handler as an admin with a valid nonce and returns where it redirected.
	 *
	 * @param string $key    Entry key.
	 * @param string $ignore '1' to ignore, '0' to stop ignoring.
	 * @return string
	 */
	private function post_ignore( $key, $ignore ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Denied_Tab::IGNORE );
		$_POST['entry']       = $key;
		$_POST['ignore']      = $ignore;
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Denied_Tab::handle_ignore();
		} catch ( WPDieException $e ) {
			$this->fail( 'Admin with a valid nonce was refused.' );
		} catch ( Exception $e ) {
			return $e->getMessage();
		} finally {
			unset( $_POST['entry'], $_POST['ignore'] );
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Ignore moves an entry to Ignored; Stop ignoring brings it back. Each says so and lands on the list it came from.
	 */
	public function test_ignore_and_stop_ignoring() {
		update_option(
			Denied_Log::OPTION,
			array(
				'~logged-out /wp/v2/users' => self::entry( '/wp/v2/users' ),
				'~logged-out /wp/v2/posts' => self::entry( '/wp/v2/posts' ),
			)
		);

		$html = $this->render();
		$this->assertStringContainsString( 'value="' . Denied_Tab::IGNORE . '"', $html );
		$this->assertStringContainsString( 'Ignore /wp/v2/users for logged-out visitors?', $html );
		$this->assertMatchesRegularExpression( '/All <span class="count">\(2\)/', $html );

		$location = $this->post_ignore( '~logged-out /wp/v2/users', '1' );
		$this->assertStringContainsString( 'dra_notice=ignored', $location );
		$this->assertStringNotContainsString( 'view=', $location );
		$this->assertTrue( Denied_Log::entries()['~logged-out /wp/v2/users']['ignored'] );

		$html = $this->render();
		$this->assertStringNotContainsString( '/wp/v2/users<', $html );
		$this->assertMatchesRegularExpression( '/Ignored <span class="count">\(1\)/', $html );

		$html = $this->render( array( 'view' => 'ignored' ) );
		$this->assertStringContainsString( '/wp/v2/users', $html );
		$this->assertStringNotContainsString( '/wp/v2/posts', $html );
		$this->assertStringContainsString( 'Stop ignoring', $html );
		$this->assertStringContainsString( 'No ignored entries for signed-in users.', $html );
		$this->assertStringContainsString( 'visitors_orderby=times&#038;visitors_order=desc&#038;view=ignored', $html, 'Sort links keep the view.' );

		$location = $this->post_ignore( '~logged-out /wp/v2/users', '0' );
		$this->assertStringContainsString( 'dra_notice=unignored', $location );
		$this->assertStringContainsString( 'view=ignored', $location );
		$this->assertFalse( Denied_Log::entries()['~logged-out /wp/v2/users']['ignored'] );

		$this->assertStringNotContainsString( 'dra_notice=ignored', $this->post_ignore( 'gone', '1' ) );
	}

	/**
	 * An entry the rules allow now isn't listed or counted, but stays in the log; one still blocked
	 * shows what blocks it now, not what blocked it then.
	 */
	public function test_entries_allowed_since_are_left_out() {
		$settings                         = get_option( Settings::OPTION );
		$settings['logged_out']['routes'] = array(
			'/wp/v2/media' => true,
			'/wp/v2/posts' => false,
		);
		update_option( Settings::OPTION, $settings );
		update_option(
			Denied_Log::OPTION,
			array(
				'~logged-out /wp/v2/media'  => self::entry( '/wp/v2/media' ),
				'signed-in: /wp/v2/media'   => self::entry( '/wp/v2/media', 1, 1000, array( '~logged-out' => null ), array() ), // No role: the logged-out rules.
				'~logged-out /wp/v2/posts'  => self::entry( '/wp/v2/posts' ),
				'signed-in:editor /wp/v2/x' => self::entry( '/wp/v2/x', 1, 1000, array( 'editor' => null ), array( 'editor' ) ), // Editor is unmanaged: full access.
			)
		);

		$html = $this->render();
		$this->assertStringNotContainsString( '/wp/v2/media', $html );
		$this->assertStringNotContainsString( '/wp/v2/x', $html );
		$this->assertStringContainsString( 'Your endpoint rule', $html, 'Reason worked out from the current rules.' );
		$this->assertMatchesRegularExpression( '/All <span class="count">\(1\)/', $html );
		$this->assertStringContainsString( 'This permanently deletes all 4 entries.', $html, 'Clear log still deletes everything stored.' );
		$this->assertCount( 4, Denied_Log::entries() );
	}

	/**
	 * An admin who turned off "Ask before ignoring" gets no confirmation on Ignore; others still do.
	 */
	public function test_ignore_without_asking() {
		update_option( Denied_Log::OPTION, array( '~logged-out /wp/v2/users' => self::entry( '/wp/v2/users' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'Ignore /wp/v2/users for logged-out visitors?', $this->render() );

		Preferences::set_for_user( array( 'ask_ignore' => false ) );
		$html = $this->render();
		$this->assertStringContainsString( 'value="' . Denied_Tab::IGNORE . '"', $html );
		$this->assertStringNotContainsString( 'Ignore /wp/v2/users for logged-out visitors?', $html );
	}

	/**
	 * Ignore needs a valid nonce and an admin.
	 */
	public function test_ignore_refused() {
		update_option( Denied_Log::OPTION, array( 'a' => self::entry( '/wp/v2/users' ) ) );
		$_POST['entry']  = 'a';
		$_POST['ignore'] = '1';
		// An admin without a nonce, then an editor with a valid one.
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$_REQUEST['_wpnonce'] = 'editor' === $role ? wp_create_nonce( Denied_Tab::IGNORE ) : null;
			try {
				Denied_Tab::handle_ignore();
				$this->fail( 'Expected the request to be refused.' );
			} catch ( WPDieException $e ) {
				$this->assertFalse( Denied_Log::entries()['a']['ignored'] );
			}
		}
		unset( $_POST['entry'], $_POST['ignore'] );
	}

	/**
	 * A log entry.
	 *
	 * @param string|null $route   Route pattern.
	 * @param int         $count   Times.
	 * @param int         $last    Last seen.
	 * @param array       $reasons Role => deciding rule or null.
	 * @param array|null  $roles   Signed-in roles, or null for logged out.
	 * @return array
	 */
	private static function entry( $route, $count = 1, $last = 1000, array $reasons = array( '~logged-out' => null ), $roles = null ) {
		return array(
			'signed_in' => null !== $roles,
			'roles'     => (array) $roles,
			'route'     => $route,
			'count'     => $count,
			'first'     => $last,
			'last'      => $last,
			'reasons'   => $reasons,
			'inside'    => null,
		);
	}

	/**
	 * Renders the tab.
	 *
	 * @param array $get Query args.
	 * @return string
	 */
	private function render( array $get = array() ) {
		$_GET = $get;
		ob_start();
		Denied_Tab::render();
		return ob_get_clean();
	}

	/**
	 * Signed-in users come first; ignored entries aren't listed; each list sorts by Times by default.
	 */
	public function test_sections_and_default_sort() {
		update_option(
			Denied_Log::OPTION,
			array(
				'a' => self::entry( '/wp/v2/posts', 5 ),
				'b' => self::entry( '/wp/v2/pages', 50 ),
				'c' => self::entry( '/wp/v2/comments', 9 ) + array(),
				'd' => self::entry( '/wp/v2/users/me', 2, 1000, array( 'subscriber' => null ), array( 'subscriber' ) ),
				'e' => self::entry( '/wp/v2/media', 99 ),
				'f' => self::entry( '/wp/v2/tags', 1, 1000, array( '~logged-out' => null ), array() ),
			)
		);
		update_option( Denied_Log::IGNORED, array( 'e' => true ) );

		$html = $this->render();
		$this->assertLessThan( strpos( $html, 'Logged-out visitors' ), strpos( $html, '/wp/v2/users/me' ) );
		$this->assertLessThan( strpos( $html, '/wp/v2/comments' ), strpos( $html, '/wp/v2/pages' ) );
		$this->assertLessThan( strpos( $html, '/wp/v2/posts' ), strpos( $html, '/wp/v2/comments' ) );
		$this->assertStringNotContainsString( '/wp/v2/media', $html );
		$this->assertStringContainsString( 'Subscriber', $html );
		$this->assertLessThan( strpos( $html, 'Logged-out visitors' ), strpos( $html, 'Signed in, no role (gets the logged-out rules)' ), 'Signed in with no role is listed with signed-in users.' );
		$this->assertSame( 1, substr_count( $html, '>View logged-out rules</a>' ), 'Only the no-role entry links to "logged-out rules".' );
	}

	/**
	 * Each list sorts on its own, and its heading links keep the other list's sort.
	 */
	public function test_lists_sort_separately() {
		update_option(
			Denied_Log::OPTION,
			array(
				'a' => self::entry( '/wp/v2/posts', 5 ),
				'b' => self::entry( '/wp/v2/pages', 50 ),
				'c' => self::entry( '/wp/v2/users/me', 2, 1000, array( 'subscriber' => null ), array( 'subscriber' ) ),
				'd' => self::entry( '/wp/v2/media', 9, 1000, array( 'subscriber' => null ), array( 'subscriber' ) ),
			)
		);

		$html = $this->render(
			array(
				'signed_orderby' => 'endpoint',
				'signed_order'   => 'asc',
			)
		);
		$this->assertLessThan( strpos( $html, '/wp/v2/users/me' ), strpos( $html, '/wp/v2/media' ), 'Signed-in list by endpoint.' );
		$this->assertLessThan( strpos( $html, '/wp/v2/posts' ), strpos( $html, '/wp/v2/pages' ), 'Logged-out list still by Times.' );
		$this->assertStringContainsString( 'signed_orderby=endpoint&#038;signed_order=asc&#038;visitors_orderby=last', $html, 'A logged-out heading keeps the signed-in sort.' );
	}

	/**
	 * Sorting by endpoint or last seen, either way.
	 */
	public function test_sorted() {
		$entries = array(
			'a' => self::entry( '/b', 5, 300 ),
			'b' => self::entry( '/a', 1, 200 ),
			'c' => self::entry( '/c', 9, 100 ),
		);
		$this->assertSame( array( 'b', 'a', 'c' ), array_keys( Denied_Tab::sorted( $entries, 'endpoint', 'asc' ) ) );
		$this->assertSame( array( 'c', 'b', 'a' ), array_keys( Denied_Tab::sorted( $entries, 'last', 'asc' ) ) );
		$this->assertSame( array( 'c', 'a', 'b' ), array_keys( Denied_Tab::sorted( $entries, 'times', 'desc' ) ) );
	}

	/**
	 * Logged-out entries are paged 10 at a time; signed-in ones are always all shown.
	 */
	public function test_logged_out_paged() {
		$log = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$log[ "v$i" ] = self::entry( "/acme/v1/item$i", 100 - $i );
		}
		for ( $i = 1; $i <= 12; $i++ ) {
			$log[ "s$i" ] = self::entry( "/acme/v1/signed$i", 1, 1000, array( 'subscriber' => null ), array( 'subscriber' ) );
		}
		update_option( Denied_Log::OPTION, $log );

		$html = $this->render();
		$this->assertStringContainsString( '/acme/v1/item10<', $html );
		$this->assertStringNotContainsString( '/acme/v1/item11', $html );
		$this->assertStringContainsString( '/acme/v1/signed12', $html );
		$this->assertStringContainsString( '1–10 of 12', $html );

		$html = $this->render( array( 'paged' => '2' ) );
		$this->assertStringContainsString( '/acme/v1/item12', $html );
		$this->assertStringNotContainsString( '/acme/v1/item10<', $html );
		$this->assertStringContainsString( '/acme/v1/signed1<', $html );

		$this->assertStringContainsString( '/acme/v1/item12', $this->render( array( 'paged' => '99' ) ), 'Past the end shows the last page.' );
	}

	/**
	 * Why each entry was blocked: the admin's rule by name, or the role's default.
	 */
	public function test_blocked_by() {
		$names = array(
			'subscriber' => 'Subscriber',
			'customer'   => 'Customer',
		);

		$this->assertSame( '<span class="dra-reason is-default">Default</span>', Denied_Tab::blocked_by( self::entry( '/' ), $names ) );
		$this->assertSame( '<span class="dra-reason">Your Users rule</span>', Denied_Tab::blocked_by( self::entry( '/', 1, 1, array( '~logged-out' => array( 'prefixes', '/wp/v2/users' ) ) ), $names ) );
		$this->assertSame( '<span class="dra-reason">Your WordPress core rule</span>', Denied_Tab::blocked_by( self::entry( '/', 1, 1, array( '~logged-out' => array( 'namespaces', 'wp/v2' ) ) ), $names ) );
		$this->assertSame( '<span class="dra-reason">Your endpoint rule</span>', Denied_Tab::blocked_by( self::entry( '/', 1, 1, array( '~logged-out' => array( 'routes', '/wp/v2/posts' ) ) ), $names ) );
		$this->assertSame( '<span class="dra-reason is-default">Customer&#039;s default</span>', Denied_Tab::blocked_by( self::entry( '/', 1, 1, array( 'customer' => null ) ), $names ) );
		$this->assertSame(
			'<span class="dra-reason is-default">Customer&#039;s default</span><br><span class="dra-reason">Subscriber: Your Users rule</span>',
			Denied_Tab::blocked_by(
				self::entry(
					'/',
					1,
					1,
					array(
						'customer'   => null,
						'subscriber' => array( 'prefixes', '/wp/v2/users' ),
					)
				),
				$names
			)
		);
		$this->assertSame( '&mdash;', Denied_Tab::blocked_by( self::entry( '/', 1, 1, array() ), $names ) );
	}

	/**
	 * "View in Rules" opens the role and group, only for endpoints the site still has; paths that
	 * match no endpoint and sub-requests are labelled.
	 */
	public function test_endpoint_cell() {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$inside           = self::entry( '/wp/v2/users', 3, 1000, array( 'subscriber' => null ), array( 'subscriber' ) );
		$inside['inside'] = '/wp/v2/posts';
		update_option(
			Denied_Log::OPTION,
			array(
				'a' => $inside,
				'b' => self::entry( null ),
				'c' => self::entry( '/gone/v1/thing' ),
			)
		);

		$html           = $this->render();
		$wp_rest_server = null;

		$this->assertStringContainsString( 'tab=rules&#038;role=subscriber&#038;group=wp%2Fv2&#038;endpoint=%2Fwp%2Fv2%2Fusers#dra-target">View in Rules', $html );
		$this->assertSame( 1, substr_count( $html, 'View in Rules' ) );
		$this->assertStringContainsString( 'Blocked inside <code>/wp/v2/posts</code>', $html );
		$this->assertStringContainsString( 'Paths that match no endpoint', $html );
	}

	/**
	 * An empty log says nothing has been blocked; the logging level shows with a link to change it.
	 */
	public function test_level_and_empty() {
		$html = $this->render();
		$this->assertStringContainsString( 'No signed-in users have been blocked.', $html );
		$this->assertStringContainsString( 'No logged-out visitors have been blocked.', $html );
		$this->assertStringContainsString( 'counted at most once a minute', $html );
		$this->assertStringContainsString( 'tab=settings#dra-denied-log">Change</a>', $html );

		update_option( Preferences::OPTION, array( 'denied_log' => 'vigilant' ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Every blocked request is counted. <a', $html );
		$this->assertStringNotContainsString( 'once a minute', $html );
	}

	/**
	 * With logging off there's no Denied tab, and asking for it shows Overview.
	 */
	public function test_off_hides_tab() {
		$this->assertArrayHasKey( 'denied', Admin::tabs() );
		update_option( Preferences::OPTION, array( 'denied_log' => 'off' ) );
		$this->assertArrayNotHasKey( 'denied', Admin::tabs() );
		$_GET['tab'] = 'denied';
		$this->assertSame( 'overview', Admin::current_tab() );
		unset( $_GET['tab'] );
	}
}
