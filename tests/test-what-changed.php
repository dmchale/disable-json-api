<?php
/**
 * Tests for the "What changed" list after a 1.x upgrade.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Preferences;
use BinaryTemplar\DisableRestApi\Route_Catalog;
use BinaryTemplar\DisableRestApi\Rules_Tab;
use BinaryTemplar\DisableRestApi\Settings;
use BinaryTemplar\DisableRestApi\What_Changed;
use BinaryTemplar\DisableRestApi\What_Changed_Tab;

/**
 * What changed tests ("What changed" tab).
 */
class Test_What_Changed extends WP_UnitTestCase {

	/**
	 * A current endpoint list, as the settings page's refresh leaves it (Route_Catalog).
	 */
	public function set_up() {
		parent::set_up();
		Route_Catalog::capture( rest_get_server() );
	}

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

		// A later page load: a fresh REST server that hasn't listed its routes yet.
		$GLOBALS['wp_rest_server'] = null;
		$fresh                     = What_Changed::to_review();
		rest_get_server()->get_routes();
		$this->assertGreaterThan( 0, $fresh );
		$this->assertSame( What_Changed::to_review(), $fresh, 'Core\'s route options are only filled in by get_routes().' );
		$total = $fresh;

		$settings                      = Settings::load();
		$settings['migration']['kept'] = array( 'editor' => array( '/wp/v2/users' ) );
		update_option( Settings::OPTION, $settings );
		$this->assertSame( $total - 1, What_Changed::to_review() );

		$frozen                                   = get_option( What_Changed::OPTION );
		$frozen['lists'][ Rules_Tab::VISITORS ][] = '/no-longer/v1/here';
		update_option( What_Changed::OPTION, $frozen );
		$this->assertSame( $total - 1, What_Changed::to_review(), 'Gone endpoints are left out.' );
	}

	/**
	 * Prints the settings page on a tab.
	 *
	 * @param string $tab  Tab slug.
	 * @param array  $args More query args.
	 * @return string
	 */
	private function page( $tab, array $args = array() ) {
		$_GET             = array( 'tab' => $tab ) + $args;
		$GLOBALS['title'] = 'Disable REST API Settings'; // Set by wp-admin before a page renders.
		ob_start();
		Admin::render();
		return ob_get_clean();
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * The tab: only while something is left to review, after Rules, with the count; one box per role
	 * with changes, logged-out visitors first; filters with counts; a quiet line for the rest.
	 */
	public function test_tab() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'What changed', $this->page( 'overview' ), 'Not on a site that wasn\'t migrated.' );

		$old                    = self::old();
		$old['roles']['author'] = array(
			'default_allow' => false,
			'allow_list'    => array_fill_keys( array_keys( rest_get_server()->get_routes() ), false ),
		);
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, $old );
		Settings::load();
		$left = What_Changed::to_review();

		$html = $this->page( 'changed' );
		$this->assertMatchesRegularExpression( '/tab=rules"[^>]*>Rules<\/a>\s*<a [^>]*tab=changed"[^>]*class="nav-tab nav-tab-active dra-tab-extra"/', $html, 'After Rules, and current.' );
		$this->assertStringContainsString( '<span class="dra-count" aria-hidden="true">' . $left . '</span>', $html );
		$this->assertLessThan( strpos( $html, 'id="dra-changed-editor"' ), strpos( $html, 'id="dra-changed-logged-out"' ), 'Logged-out visitors first.' );
		$this->assertStringContainsString( 'endpoints that were open in 1.x are now blocked', $html );
		$this->assertStringContainsString( '0 of ', $html );
		$this->assertStringContainsString( 'To review <span class="count">(', $html );
		$this->assertStringContainsString( '<b>Author</b>: nothing changed.', $html, 'Every endpoint was in its snapshot.' );
		$this->assertStringContainsString( 'Blocked since upgrading', $html );
		update_option( Preferences::OPTION, array( 'denied_log' => 'off' ) );
		$this->assertStringNotContainsString( 'Blocked since upgrading', $this->page( 'changed' ), 'Nothing is counted while the log is off.' );
		delete_option( Preferences::OPTION );
		$this->assertStringNotContainsString( 'Administrator', substr( $html, strpos( $html, 'dra-quiet' ) ), 'Settings managers always have full access.' );

		// A filter and page belong to one box only.
		$settings                      = Settings::load();
		$settings['migration']['kept'] = array( 'editor' => array( '/wp/v2/users' ) );
		update_option( Settings::OPTION, $settings );
		$html = $this->page(
			'changed',
			array(
				'who'  => 'editor',
				'view' => 'kept',
			)
		);
		preg_match( '/id="dra-changed-editor".*?<\/section>/s', $html, $editor );
		$this->assertStringContainsString( '<span class="dra-path">/wp/v2/users</span>', $editor[0] );
		$this->assertSame( 1, substr_count( $editor[0], 'class="dra-path"' ), 'Only the kept one.' );
		preg_match( '/id="dra-changed-logged-out".*?<\/section>/s', $html, $visitors );
		$this->assertMatchesRegularExpression( '/class="current" aria-current="page">To review/', $visitors[0], 'The other box keeps its own filter.' );

		// Nothing left: no tab, and asking for it shows Overview.
		$settings['migration']['kept'] = array_map(
			function ( $entries ) {
				return array_keys( $entries );
			},
			What_Changed::entries()
		);
		update_option( Settings::OPTION, $settings );
		$this->assertSame( 0, What_Changed::to_review() );
		$html = $this->page( 'changed' );
		$this->assertStringNotContainsString( 'tab=changed', $html );
		$this->assertStringContainsString( 'Who can reach your REST API', $html );
	}

	/**
	 * Sets up a migrated site with the test 1.x option, as an admin.
	 */
	private function migrated() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, self::old() );
		Settings::load();
		What_Changed::lists();
	}

	/**
	 * Runs the action handler and returns where it redirected.
	 *
	 * @param array $fields Request fields besides the nonce.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function act( array $fields ) {
		$_REQUEST = $fields + array( '_wpnonce' => wp_create_nonce( What_Changed_Tab::ACT ) );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			What_Changed_Tab::handle();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Allow again adds an endpoint rule; Keep blocked stores it beside the migration info; Undo takes
	 * either back. Each is one History version, labelled as from What changed.
	 */
	public function test_row_actions() {
		$this->migrated();
		$route = '/wp/v2/font-families';

		$to = $this->act(
			array(
				'who'   => Rules_Tab::VISITORS,
				'do'    => 'allow',
				'route' => $route,
			)
		);
		$this->assertStringContainsString( 'dra_notice=changed-allowed', $to );
		$this->assertStringContainsString( '#dra-changed-logged-out', $to );
		$this->assertTrue( Settings::load()['logged_out']['routes'][ $route ] );
		$this->assertSame( 'changed', Settings::revisions()[0]['source'] );
		$this->assertSame( 'allowed', What_Changed::entries()[ Rules_Tab::VISITORS ][ $route ][1] );

		$this->act(
			array(
				'who'   => Rules_Tab::VISITORS,
				'do'    => 'undo',
				'route' => $route,
			)
		);
		$this->assertArrayNotHasKey( $route, Settings::load()['logged_out']['routes'] ?? array() );
		$this->assertSame( 'review', What_Changed::entries()[ Rules_Tab::VISITORS ][ $route ][1] );

		$this->act(
			array(
				'who'   => 'editor',
				'do'    => 'keep',
				'route' => '/wp/v2/users',
			)
		);
		$this->assertSame( array( 'editor' => array( '/wp/v2/users' ) ), Settings::load()['migration']['kept'] );
		$this->assertArrayNotHasKey( 'routes', Settings::load()['roles']['editor'], 'Keeping changes no rule.' );
		$this->act(
			array(
				'who'   => 'editor',
				'do'    => 'undo',
				'route' => '/wp/v2/users',
			)
		);
		$this->assertArrayNotHasKey( 'kept', Settings::load()['migration'] );
		$this->assertSame( 4, count( Settings::revisions() ) );
	}

	/**
	 * The bulk actions handle everything still to review for one role, as one version each, and leave
	 * what was already handled alone. When nothing is left, it's Overview with a message.
	 */
	public function test_bulk_and_done() {
		$this->migrated();
		$this->act(
			array(
				'who'   => 'editor',
				'do'    => 'keep',
				'route' => '/wp/v2/users',
			)
		);
		$before = count( Settings::revisions() );

		$this->act(
			array(
				'who' => 'editor',
				'do'  => 'allow_all',
			)
		);
		$rules = Settings::load()['roles']['editor']['routes'];
		$this->assertArrayNotHasKey( '/wp/v2/users', $rules, 'Already kept, so not allowed.' );
		$this->assertTrue( $rules['/wp/v2/posts'] );
		$this->assertSame( $before + 1, count( Settings::revisions() ), 'One version for the whole batch.' );

		$to = $this->act(
			array(
				'who' => Rules_Tab::VISITORS,
				'do'  => 'keep_rest',
			)
		);
		$this->assertSame( 0, What_Changed::to_review() );
		$this->assertStringContainsString( 'dra_notice=changed-done', $to );
		$this->assertStringNotContainsString( 'tab=', $to, 'Overview, since the tab is gone.' );
	}

	/**
	 * Only admins with a valid nonce, and only endpoints on that role's list.
	 */
	public function test_refused() {
		$this->migrated();
		$before = Settings::load();
		try {
			$this->act(
				array(
					'who'   => Rules_Tab::VISITORS,
					'do'    => 'allow',
					'route' => '/wp/v2/posts', // In the 1.x snapshot, so not on the list.
				)
			);
			$this->fail( 'An endpoint off the list was allowed.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( $before, Settings::load() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		$this->act(
			array(
				'who'   => Rules_Tab::VISITORS,
				'do'    => 'allow',
				'route' => '/wp/v2/font-families',
			)
		);
	}

	/**
	 * The tab's buttons: Allow again and Keep blocked on rows to review, Undo on handled ones (only when
	 * there's an endpoint rule to take back), bulk actions while anything is left, and the message's Undo.
	 */
	public function test_buttons() {
		$this->migrated();
		$html = $this->page( 'changed' );
		$this->assertStringContainsString( '>Allow again</button>', $html );
		$this->assertStringContainsString( '>Keep blocked</button>', $html );
		$this->assertMatchesRegularExpression( '/>Allow all \d+ again<\/button>/', $html );
		$this->assertStringContainsString( '>Keep the rest blocked</button>', $html );

		$settings                             = Settings::load();
		$settings['logged_out']['namespaces'] = array( 'wc' => true ); // A group rule from the Rules tab: nothing to undo here.
		$settings['logged_out']['routes']     = array( '/wp/v2/font-families' => true );
		update_option( Settings::OPTION, $settings );
		$html = $this->page(
			'changed',
			array(
				'who'        => Rules_Tab::VISITORS,
				'view'       => 'allowed',
				'route'      => '/wp/v2/font-families',
				'dra_notice' => 'changed-allowed',
			)
		);
		preg_match( '/id="dra-changed-logged-out".*?<\/section>/s', $html, $box );
		$this->assertSame( 1, substr_count( $box[0], '>Undo</button>' ) );
		$this->assertMatchesRegularExpression( '/Allowed again\. <a href="[^"]*do=undo[^"]*">Undo<\/a>/', $html );
	}
}
