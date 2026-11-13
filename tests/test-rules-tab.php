<?php
/**
 * Tests for the Rules tab.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Overview_Tab;
use BinaryTemplar\DisableRestApi\Rules_Tab;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Rules: picking a role and saving its default.
 */
class Test_Rules_Tab extends WP_UnitTestCase {

	/**
	 * Loads the admin classes (the plugin only loads them in wp-admin).
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/class-admin.php';
		require_once dirname( __DIR__ ) . '/includes/admin/class-overview-tab.php';
		require_once dirname( __DIR__ ) . '/includes/admin/class-rules-tab.php';
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_GET['role'], $_GET['dra_notice'], $_POST['role'], $_POST['default'] );
		parent::tear_down();
	}

	/**
	 * Saves a default as an admin with a valid nonce and returns where it redirected.
	 *
	 * @param string $role         Role slug, or Rules_Tab::VISITORS.
	 * @param string $mode         Default to save.
	 * @param string $nonce_action Nonce action to sign with.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function save( $role, $mode, $nonce_action = Rules_Tab::SAVE ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce_action );
		$_POST['role']        = $role;
		$_POST['default']     = $mode;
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
	 * VISITORS saves logged-out visitors, and an unmanaged role is configured only when it's the one picked.
	 */
	public function test_save_logged_out_and_unmanaged() {
		update_option( Settings::OPTION, Settings::defaults() );

		$location = $this->save( Rules_Tab::VISITORS, 'deny' );
		$this->assertMatchesRegularExpression( '/[?&]role=(\*|%2A)(&|$)/', $location );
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

		$_GET['role'] = 'subscriber';
		$this->assertStringNotContainsString( 'checked', $this->render(), 'An unconfigured role has no default picked.' );

		$_GET['role'] = Rules_Tab::VISITORS;
		$html         = $this->render();
		$this->assertStringContainsString( '<input type="hidden" name="role" value="*">', $html );
		$this->assertMatchesRegularExpression( '/value="allow" required\s+checked/', $html );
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
}
