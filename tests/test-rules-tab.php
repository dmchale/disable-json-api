<?php
/**
 * Tests for the Rules tab.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Overview_Tab;
use BinaryTemplar\DisableRestApi\Route_Catalog;
use BinaryTemplar\DisableRestApi\Route_Names;
use BinaryTemplar\DisableRestApi\Rules_Tab;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Rules: picking a role and saving its default.
 */
class Test_Rules_Tab extends WP_UnitTestCase {

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_GET['role'], $_GET['group'], $_GET['dra_notice'], $_POST['role'], $_POST['default'] );
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * A rule's form key, as Rules_Tab::field() makes it.
	 *
	 * @param string $key Route or prefix.
	 * @return string
	 */
	private static function field( $key ) {
		return substr( md5( $key ), 0, 12 );
	}

	/**
	 * Saves a default as an admin with a valid nonce and returns where it redirected.
	 *
	 * @param string $role         Role slug, or Rules_Tab::VISITORS.
	 * @param string $mode         Default to save.
	 * @param string $nonce_action Nonce action to sign with.
	 * @param array  $post         More posted fields, e.g. a group's rules.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function save( $role, $mode, $nonce_action = Rules_Tab::SAVE, array $post = array() ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce_action );
		$_POST                = $post + array(
			'role'         => $role,
			'default'      => $mode,
			'dra_complete' => '1',
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Rules_Tab::handle_save();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Prints the tab.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		Rules_Tab::render();
		return ob_get_clean();
	}

	/**
	 * Each default is stored as decided, rules are kept through every switch, and the redirect keeps the role.
	 */
	public function test_save_each_default_keeps_rules() {
		$settings                    = Settings::defaults();
		$settings['roles']['editor'] = array(
			'default'    => false,
			'namespaces' => array( 'wp/v2' => true ),
		);
		update_option( Settings::OPTION, $settings );

		$location = $this->save( 'editor', 'all' );
		$this->assertStringContainsString( 'tab=rules', $location );
		$this->assertStringContainsString( 'role=editor', $location );
		$this->assertStringContainsString( 'dra_notice=rules-saved', $location );
		$this->assertSame(
			array(
				'default'    => true,
				'namespaces' => array( 'wp/v2' => true ),
				'all'        => true,
			),
			get_option( Settings::OPTION )['roles']['editor']
		);

		$this->save( 'editor', 'allow' );
		$this->assertSame(
			array(
				'default'    => true,
				'namespaces' => array( 'wp/v2' => true ),
			),
			get_option( Settings::OPTION )['roles']['editor']
		);

		$this->save( 'editor', 'deny' );
		$this->assertSame( $settings['roles']['editor'], get_option( Settings::OPTION )['roles']['editor'] );
		$this->assertSame( $settings['logged_out'], get_option( Settings::OPTION )['logged_out'] );
	}

	/**
	 * Saving the default that's already stored writes nothing and says so, keeping the role.
	 */
	public function test_unchanged_save_says_nothing_saved() {
		update_option( Settings::OPTION, Settings::defaults() );
		$this->save( 'subscriber', 'deny' );
		delete_option( Settings::OPTION_REVISIONS );

		$location = $this->save( 'subscriber', 'deny' );

		$this->assertStringContainsString( 'dra_notice=nothing-saved', $location );
		$this->assertStringContainsString( 'role=subscriber', $location );
		$this->assertFalse( get_option( Settings::OPTION_REVISIONS ) );
	}

	/**
	 * VISITORS saves logged-out visitors, and an unmanaged role is configured only when it's the one picked.
	 */
	public function test_save_logged_out_and_unmanaged() {
		update_option( Settings::OPTION, Settings::defaults() );

		$location = $this->save( Rules_Tab::VISITORS, 'deny' );
		$this->assertMatchesRegularExpression( '/[?&]role=~logged-out(&|$)/', $location, 'Readable, not percent-encoded.' );
		$stored = get_option( Settings::OPTION );
		$this->assertSame(
			array(
				'default'  => false,
				'prefixes' => array( '/wp/v2/users' => false ),
			),
			$stored['logged_out']
		);
		$this->assertSame( array(), $stored['roles'] );

		$this->save( 'subscriber', 'deny' );
		$this->assertSame( array( 'subscriber' => array( 'default' => false ) ), get_option( Settings::OPTION )['roles'] );
	}

	/**
	 * Nobody chosen, unknown or locked roles, unknown defaults, a bad nonce and a malformed roles list save nothing.
	 */
	public function test_refuses_bad_requests() {
		update_option( Settings::OPTION, Settings::defaults() );
		$bad = array(
			array( '', 'deny', Rules_Tab::SAVE ),
			array( 'no_such_role', 'deny', Rules_Tab::SAVE ),
			array( 'administrator', 'deny', Rules_Tab::SAVE ),
			array( 'editor', 'everything', Rules_Tab::SAVE ),
			array( 'editor', 'deny', 'some_other_action' ),
		);
		foreach ( $bad as list( $role, $mode, $nonce ) ) {
			try {
				$this->save( $role, $mode, $nonce );
				$this->fail( "Accepted $role / $mode / $nonce." );
			} catch ( WPDieException $e ) {
				$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
			}
		}

		$settings          = Settings::defaults();
		$settings['roles'] = 'broken';
		update_option( Settings::OPTION, $settings );
		try {
			$this->save( 'editor', 'all' );
			$this->fail( 'Saved into a malformed roles list.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( $settings, get_option( Settings::OPTION ) );
		}
	}

	/**
	 * With nobody chosen (or an unknown slug), only the chooser shows.
	 */
	public function test_chooser_first() {
		update_option( Settings::OPTION, Settings::defaults() );

		foreach ( array( null, 'no_such_role' ) as $role ) {
			if ( null !== $role ) {
				$_GET['role'] = $role;
			}
			$html = $this->render();
			$this->assertStringContainsString( 'Choose which role to edit…', $html );
			$this->assertStringNotContainsString( 'Default behavior', $html );
			$this->assertStringNotContainsString( 'dra-role-h', $html, 'No role heading until someone is chosen.' );
			$this->assertStringNotContainsString( 'dra-rules', $html, 'No save form until someone is chosen.' );
		}
	}

	/**
	 * Overview's Manage link opens that role, with its default picked and the dropdown labelled by state.
	 */
	public function test_shows_the_requested_role() {
		$settings                    = Settings::defaults();
		$settings['roles']['editor'] = array( 'default' => false );
		update_option( Settings::OPTION, $settings );

		$_GET['role'] = 'editor';
		$html         = $this->render();
		$this->assertStringContainsString( '<h2 id="dra-role-h">Editor</h2>', $html, 'A heading from the server names the loaded role.' );
		$this->assertMatchesRegularExpression( '/<option value="editor"\s+selected=\'selected\'>Editor</', $html, 'A configured role has no suffix.' );
		$this->assertStringContainsString( '>Subscriber (full access, not managed)<', $html );
		$this->assertStringContainsString( '>Administrator (always full access)<', $html );
		$this->assertStringNotContainsString( 'Choose which role to edit', $html, 'No empty entry once someone is chosen.' );
		$this->assertMatchesRegularExpression( '/value="deny" required\s+checked/', $html );
		$this->assertStringContainsString( '<input type="hidden" name="role" value="editor">', $html );
		$this->assertStringContainsString( 'want this role to reach.', $html );
		$this->assertStringNotContainsString( 'dra-unmanaged', $html );
		$this->assertStringNotContainsString( 'Recommended', $html, 'A managed role keeps its choice untagged.' );

		$_GET['role'] = 'subscriber';
		$html         = $this->render();
		$this->assertStringNotContainsString( 'checked', $html, 'An unconfigured role has no default picked.' );
		$this->assertStringContainsString( 'Subscriber isn&#039;t managed yet.', $html );
		$this->assertMatchesRegularExpression( '/<label for="dra-d-allow">Allow all except what I block\s*<span class="dra-tag">Recommended<\/span>\s*<\/label>/', $html, 'Tagged inside its own label, so it plainly belongs to that choice.' );
		$this->assertStringNotContainsString( 'anyone who registers', $html );

		update_option( 'users_can_register', 1 );
		update_site_option( 'registration', 'user' ); // Multisite reads users_can_register from the network setting.
		update_option( 'default_role', 'subscriber' );
		$this->assertStringContainsString( 'anyone who registers', $this->render(), 'Only for the role new sign-ups get.' );
		$_GET['role'] = 'contributor';
		$this->assertStringNotContainsString( 'anyone who registers', $this->render() );

		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$this->assertStringContainsString( '<input type="hidden" name="role" value="~logged-out">', $html );
		$this->assertMatchesRegularExpression( '/value="allow" required\s+checked/', $html );
		$this->assertStringNotContainsString( 'dra-unmanaged', $html );
	}

	/**
	 * A role that can change these settings shows as always full access, with nothing to edit or save.
	 */
	public function test_locked_role() {
		update_option( Settings::OPTION, Settings::defaults() );

		$_GET['role'] = 'administrator';
		$html         = $this->render();
		$this->assertStringContainsString( '<h2 id="dra-role-h">Administrator</h2>', $html );
		$this->assertStringContainsString( 'Always full access', $html );
		$this->assertMatchesRegularExpression( '/can manage your <span class="dra-w"><button type="button" class="dra-chip" aria-expanded="false" aria-describedby="(dra-chip-\d+)">site&#039;s settings<\/button><code class="dra-pop" role="tooltip" id="\1">current_user_can\( &#039;manage_options&#039; \)<\/code><\/span>, so they&#039;re never blocked\./', $html, 'The capability sits behind the chip.' );
		$this->assertStringNotContainsString( 'name="default"', $html );
		$this->assertStringNotContainsString( 'dra-rules', $html );
	}

	/**
	 * "Allow everything" shows the nothing-blocked panel with a count of the rules on hold, and Overview agrees.
	 */
	public function test_allow_everything_panel() {
		$settings               = Settings::defaults();
		$settings['logged_out'] = array(
			'default'  => true,
			'all'      => true,
			'prefixes' => array( '/wp/v2/users' => false ),
		);
		update_option( Settings::OPTION, $settings );

		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$this->assertMatchesRegularExpression( '/value="all" required\s+checked/', $html );
		$this->assertStringContainsString( 'Logged-out visitors can reach every endpoint', $html );
		$this->assertStringContainsString( 'Your 1 rule for Logged-out visitors is kept', $html );
		$this->assertStringContainsString( 'Nothing is blocked for logged-out visitors. <strong>Not recommended for public sites.</strong>', $html );
		$this->assertSame( 1, substr_count( $html, '>Save changes</button>' ), 'The save bar is the only Save.' );
		$this->assertSame( 'Everything', Overview_Tab::reach( $settings['logged_out'] )['text'] );
	}

	/**
	 * A save sets and clears endpoint, family and group rules in any group, and leaves everything else alone:
	 * rules that weren't posted (JavaScript sends only changes), inactive rules, unknown keys and bad values.
	 */
	public function test_save_group_rules() {
		$settings               = Settings::defaults();
		$settings['logged_out'] = array(
			'default'  => true,
			'prefixes' => array( '/wp/v2/users' => false ),
			'routes'   => array(
				'/oembed/1.0/embed' => false,
				'/oembed/1.0/proxy' => false,
				'/gone/v1/thing'    => true,
			),
		);
		update_option( Settings::OPTION, $settings );

		$location = $this->save(
			Rules_Tab::VISITORS,
			'allow',
			Rules_Tab::SAVE,
			array(
				'group'          => 'oembed/1.0',
				'dra_namespaces' => array( self::field( 'wp/v2' ) => 'block' ),
				'dra_prefixes'   => array(
					self::field( '/wp/v2/users' ) => 'default',
					self::field( '/wp/v2/posts' ) => 'allow',
				),
				'dra_routes'     => array(
					self::field( '/wp/v2/users/me' )   => 'allow',
					self::field( '/wp/v2/comments' )   => 'nonsense',
					self::field( '/oembed/1.0/embed' ) => 'default',
					self::field( '/elsewhere' )        => 'block',
				),
			)
		);
		$this->assertStringContainsString( 'group=oembed%2F1.0', $location, 'Back to the group that was shown.' );
		$this->assertSame(
			array(
				'default'    => true,
				'prefixes'   => array( '/wp/v2/posts' => true ),
				'routes'     => array(
					'/oembed/1.0/proxy' => false,
					'/gone/v1/thing'    => true,
					'/wp/v2/users/me'   => true,
				),
				'namespaces' => array( 'wp/v2' => false ),
			),
			get_option( Settings::OPTION )['logged_out']
		);
	}

	/**
	 * A group rule on hold shows as "Default" and survives a save that leaves it there; an active one is cleared.
	 */
	public function test_group_rule_on_hold() {
		$settings                    = Settings::defaults();
		$settings['roles']['editor'] = array(
			'default'    => true,
			'namespaces' => array( 'wp/v2' => true ),
		);
		update_option( Settings::OPTION, $settings );

		$_GET['role'] = 'editor';
		$html         = $this->render();
		$this->assertMatchesRegularExpression( '/name="dra_namespaces\[' . self::field( 'wp/v2' ) . '\]" value="default"\s+checked/', $html );
		$this->assertStringContainsString( 'Your rule allowing all of WordPress core is on hold', $html );

		$post = array( 'dra_namespaces' => array( self::field( 'wp/v2' ) => 'default' ) );
		$this->save( 'editor', 'deny', Rules_Tab::SAVE, $post );
		$this->assertSame( array( 'wp/v2' => true ), get_option( Settings::OPTION )['roles']['editor']['namespaces'], 'Kept, and active again under the new default.' );

		$this->save( 'editor', 'deny', Rules_Tab::SAVE, $post );
		$this->assertArrayNotHasKey( 'namespaces', get_option( Settings::OPTION )['roles']['editor'], 'An active rule set back to Default is cleared.' );
	}

	/**
	 * A post cut short by max_input_vars (no end-of-form marker) saves nothing; an unknown group just isn't shown again.
	 */
	public function test_refuses_cut_short_post() {
		update_option( Settings::OPTION, Settings::defaults() );
		try {
			$this->save( Rules_Tab::VISITORS, 'deny', Rules_Tab::SAVE, array( 'dra_complete' => null ) );
			$this->fail( 'Saved a post without its last field.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'max_input_vars', $e->getMessage() );
			$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		}

		$location = $this->save( Rules_Tab::VISITORS, 'deny', Rules_Tab::SAVE, array( 'group' => 'gone/v1' ) );
		$this->assertStringNotContainsString( 'group=', $location );
	}

	/**
	 * "Refresh the list" has an empty status line beside it, for js/routes.js to say a refresh failed.
	 */
	public function test_refresh_status_line() {
		update_option( Settings::OPTION, Settings::defaults() );
		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$this->assertMatchesRegularExpression( '/data-dra-routes-refresh>[^<]*<\/button>\s*<span class="dra-routes-refresh-failed" role="status" data-dra-routes-failed="[^"]+"><\/span>/', $html );
	}

	/**
	 * Another plugin strips every endpoint (rest_endpoints): the tab still prints, with no groups.
	 */
	public function test_no_endpoints() {
		update_option( Settings::OPTION, Settings::defaults() );
		delete_option( Route_Catalog::OPTION );
		add_filter( 'rest_endpoints', '__return_empty_array', PHP_INT_MAX );
		$GLOBALS['wp_rest_server'] = null; // A new server, read through the filter.
		$_GET['role']              = Rules_Tab::VISITORS;
		$_GET['endpoint']          = '/wp/v2/posts';

		$html = $this->render();
		$this->assertStringContainsString( 'class="dra-panes"', $html );
		$this->assertStringNotContainsString( 'id="dra-target"', $html );

		remove_filter( 'rest_endpoints', '__return_empty_array', PHP_INT_MAX );
		$GLOBALS['wp_rest_server'] = null;
		unset( $_GET['endpoint'] );
	}

	/**
	 * A link to one endpoint (Denied tab's "View in Rules") opens its family and highlights its row.
	 */
	public function test_link_to_endpoint() {
		update_option( Settings::OPTION, Settings::defaults() );
		$posts        = '/<details class="dra-fam" open>\s*<summary>\s*<span class="dra-famname">Posts<\/span>/';
		$_GET['role'] = Rules_Tab::VISITORS;

		$html = $this->render();
		$this->assertDoesNotMatchRegularExpression( $posts, $html, 'Closed unless linked to.' );
		$this->assertStringNotContainsString( 'id="dra-target"', $html );

		$_GET['endpoint'] = wp_slash( '/wp/v2/posts/(?P<id>[\d]+)' );
		$html             = $this->render();
		$this->assertMatchesRegularExpression( $posts, $html );
		$this->assertSame( 1, substr_count( $html, 'id="dra-target"' ) );
		$this->assertMatchesRegularExpression( '/<div class="dra-ep is-target" id="dra-target">\s*<span class="dra-path">\/wp\/v2\/posts\/<span class="dra-w">/', $html );

		$_GET['endpoint'] = '/acme/v1/nope';
		$this->assertStringNotContainsString( 'id="dra-target"', $this->render(), 'Unknown endpoints are ignored.' );
		unset( $_GET['endpoint'] );
	}

	/**
	 * In a group, families come first A–Z by the name shown, then "Other endpoints", then the single
	 * endpoints A–Z by path.
	 */
	public function test_group_order() {
		update_option( Settings::OPTION, Settings::defaults() );
		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$core         = substr( $html, strpos( $html, 'data-dra-group="WordPress core"' ) );
		$core         = substr( $core, 0, strpos( $core, '</section>' ) );

		preg_match_all( '/<span class="dra-famname">([^<]+)<\/span>/', $core, $families );
		$sorted = $families[1];
		natcasesort( $sorted );
		$this->assertSame( array_values( $sorted ), $families[1], 'Families A–Z.' );
		$this->assertContains( 'Pattern categories', $families[1] );

		$head = strpos( $core, 'Other endpoints</h3>' );
		$this->assertNotFalse( $head );
		$this->assertGreaterThan( strrpos( $core, 'dra-famname' ), $head, 'Single endpoints after every family.' );

		preg_match_all( '/<div class="dra-ep[^"]*"[^>]*>\s*<span class="dra-path">([^<]+)</', substr( $core, $head ), $loose );
		$this->assertContains( '/wp/v2/search', $loose[1] );
		$sorted = $loose[1];
		natcasesort( $sorted );
		$this->assertSame( array_values( $sorted ), $loose[1], 'Single endpoints A–Z.' );
	}

	/**
	 * The group list, the picked group with families and loose endpoints, chips, and statuses with reasons.
	 */
	public function test_shows_groups_and_rules() {
		update_option( Settings::OPTION, Settings::defaults() );

		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$this->assertMatchesRegularExpression( '/aria-current="page">\s*<span class="dra-gname">WordPress core /', $html, 'The biggest group is picked first.' );
		$this->assertStringContainsString( 'wp/v2 · ', $html );
		$this->assertStringContainsString( ' · 1 exception<', $html );
		$this->assertStringContainsString( '<span class="dra-famname">Users</span>', $html );
		$this->assertMatchesRegularExpression( '/name="dra_prefixes\[' . self::field( '/wp/v2/users' ) . '\]" value="block"\s+checked/', $html );
		$this->assertStringContainsString( 'Blocked <span>· from Users</span>', $html );
		$this->assertStringContainsString( 'Allowed <span>· default</span>', $html );
		$this->assertStringContainsString( '<span class="dra-path">/wp/v2/search</span>', $html, 'A single endpoint is a plain row.' );
		$this->assertStringNotContainsString( '<span class="dra-famname">Search</span>', $html );
		$this->assertMatchesRegularExpression( '/\/wp\/v2\/users\/<span class="dra-w"><button [^>]+>\[id\]<\/button><code class="dra-pop" role="tooltip" id="[^"]+">\(\?P&lt;id&gt;\[\\\\d\]\+\)<\/code>/', $html );
		$this->assertStringNotContainsString( '/wp/v2/users/(', $html, 'Raw patterns only behind chips.' );

		// Every group is on the page; the hidden ones have their rules disabled, so saving without JavaScript sends one group.
		$_GET['group'] = 'oembed/1.0';
		$html          = $this->render();
		$this->assertMatchesRegularExpression( '/<section [^>]*data-dra-group="oEmbed">/', $html, 'The picked group is shown.' );
		$this->assertMatchesRegularExpression( '/<section [^>]*data-dra-group="WordPress core" hidden>/', $html );
		$this->assertStringContainsString( '<input type="hidden" name="group" value="oembed/1.0">', $html );
		preg_match( '/<section [^>]*data-dra-group="oEmbed">.*?<\/section>/s', $html, $shown );
		$this->assertStringNotContainsString( ' disabled', $shown[0] );
		$this->assertStringNotContainsString( '/batch/v1', $html, 'Routes with no namespace have no rules to show.' );
		$this->assertStringNotContainsString( 'dra-r-' . self::field( '/' ) . '"', $html );
		preg_match( '/<section [^>]*data-dra-group="WordPress core" hidden>.*?<\/section>/s', $html, $other );
		$this->assertSame( substr_count( $other[0], '<fieldset' ), substr_count( $other[0], ' disabled' ) );
		$this->assertMatchesRegularExpression( '/<input type="hidden" name="dra_complete" value="1">\s*<\/form>/', $html, 'The marker is the last field.' );
	}

	/**
	 * Groups and families summarize what their endpoints get; a rule that changes nothing isn't an exception.
	 */
	public function test_summaries_and_exceptions() {
		$settings = Settings::defaults();
		$settings['logged_out']['routes']['/wp/v2/posts'] = true;
		update_option( Settings::OPTION, $settings );
		$_GET['role'] = Rules_Tab::VISITORS;

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<span class="dra-gname">WordPress core <span class="dra-eff is-mixed">Partly allowed<\/span>/', $html, 'Users blocked, the rest allowed.' );
		$this->assertMatchesRegularExpression( '/<span class="dra-gname">oEmbed <span class="dra-eff is-allow">Allowed<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/<span class="dra-famname">Users<\/span>\s*<span class="dra-desc">[^<]*<\/span>\s*<span class="dra-eff is-block">Blocked<\/span>/', $html );
		$this->assertStringContainsString( ' · 1 exception<', $html, 'Allowing posts where everything is allowed changes nothing.' );

		$settings['logged_out']['routes']['/oembed/1.0/embed'] = false;
		update_option( Settings::OPTION, $settings );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<span class="dra-gname">oEmbed <span class="dra-eff is-mixed">Partly allowed<\/span>/', $html );
	}

	/**
	 * Placeholders are the top-level groups, nested and escaped parentheses included.
	 */
	public function test_route_parts() {
		$this->assertSame( array( '/wp/v2/users' ), Route_Names::route_parts( '/wp/v2/users' ) );
		$this->assertSame(
			array( '/a/', array( 'id', '(?P<id>(?:[\d]+|me))' ), '/b/', array( 'x', '(?P<x>[\(\)]+)' ), '/', array( '…', '(\d+)' ) ),
			Route_Names::route_parts( '/a/(?P<id>(?:[\d]+|me))/b/(?P<x>[\(\)]+)/(\d+)' )
		);
	}
}
