<?php
/**
 * Tests for the Inactive rules tab.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Inactive_Rules_Tab;
use BinaryTemplar\DisableRestApi\Route_Catalog;
use BinaryTemplar\DisableRestApi\Rules_Tab;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Inactive rules tests (rules model point 5 and "Inactive rules" tab).
 */
class Test_Inactive_Rules extends WP_UnitTestCase {

	/**
	 * Logs in an admin and stores settings with active and inactive rules at every level.
	 */
	public function set_up() {
		parent::set_up();
		Route_Catalog::capture( rest_get_server() ); // A current endpoint list, as the settings page's refresh leaves it.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$settings               = Settings::defaults();
		$settings['logged_out'] = array(
			'default'    => false,
			'namespaces' => array(
				'wp/v2'      => true,  // Active.
				'gone-ns/v1' => true,  // Inactive group.
			),
			'prefixes'   => array( '/wp/v2/nothing-here' => true ), // Inactive family in an active group.
			'routes'     => array(
				'/wp/v2/posts'                => true,  // Active.
				'/'                           => true,  // The index takes no rules (6.4).
				'/contact-form-7/v1/feedback' => true,  // Inactive, group gone.
			),
		);
		$settings['roles']      = array(
			'editor'        => array(
				'default' => true,
				'routes'  => array(
					'/wp/v2/users/(?P<id>[\d]+)' => false, // Active.
					'/wp/v2/old-name'            => false, // Risky: a block on an allow-default role.
				),
			),
			'author'        => array(
				'default'    => false,
				'namespaces' => array( 'wp/v2' => false ), // On hold (same as the default): active, never listed.
			),
			'administrator' => array(
				'default' => true,
				'routes'  => array( '/gone/v1/x' => false ), // Settings managers always have full access.
			),
			'ghost'         => array(
				'default' => true,
				'routes'  => array( '/gone/v1/y' => false ), // A role that no longer exists.
			),
		);
		update_option( Settings::OPTION, $settings );
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Every level is checked against the site's endpoints; risky rows come first; locked roles, roles
	 * that are gone and group rules on hold aren't listed.
	 */
	public function test_rules() {
		$rules = Inactive_Rules_Tab::rules();
		$keys  = array_map(
			function ( $rule ) {
				return $rule['who'] . ' ' . $rule['key'];
			},
			$rules
		);
		$this->assertSame(
			array(
				'editor /wp/v2/old-name',
				Rules_Tab::VISITORS . ' /',
				Rules_Tab::VISITORS . ' /contact-form-7/v1/feedback',
				Rules_Tab::VISITORS . ' /wp/v2/nothing-here',
				Rules_Tab::VISITORS . ' gone-ns/v1',
			),
			$keys
		);
		$this->assertTrue( $rules[0]['risky'] );
		$this->assertSame( 'wp/v2', $rules[0]['group'] );
		$this->assertTrue( $rules[0]['group_exists'], 'Still active, but this endpoint isn\'t.' );
		$this->assertSame( 'contact-form-7/v1', $rules[2]['group'], 'Guessed from the path when the group is gone.' );
		$this->assertFalse( $rules[2]['group_exists'] );
		$this->assertSame( '', $rules[1]['group'] );
		$this->assertSame( array( 5, 1 ), Inactive_Rules_Tab::counts() );
	}

	/**
	 * Prints the settings page on a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function page( $tab ) {
		$_GET             = array( 'tab' => $tab );
		$GLOBALS['title'] = 'Disable REST API Settings'; // Set by wp-admin before a page renders.
		ob_start();
		Admin::render();
		return ob_get_clean();
	}

	/**
	 * The tab: dashed, red badge while any rule is risky, the risk line, risky rows marked in text with
	 * a link to Rules; grey badge and the harmless line once none are.
	 */
	public function test_tab() {
		$html = $this->page( 'inactive' );
		$this->assertMatchesRegularExpression( '/class="nav-tab nav-tab-active dra-tab-extra"[^>]*>Inactive rules<span class="dra-count is-risky"/', $html );
		$this->assertStringContainsString( '(5 inactive rules, 1 need checking)', $html );
		$this->assertStringContainsString( '5 rules are for endpoints that don&#039;t exist on this site right now', $html );
		$this->assertStringContainsString( '1 of these blocked access for a role that otherwise allows it.', $html );
		$this->assertStringContainsString( 'Check this', $html );
		$this->assertMatchesRegularExpression( '/value="remove_all" data-dra-confirm="Remove all 5 inactive rules\? You can undo this from Settings › History\.">\s*Remove all 5\s*<\/button>/', $html, 'Remove all asks first.' );
		$this->assertMatchesRegularExpression( '/value="remove_selected">Remove selected/', $html, 'Remove selected doesn\'t.' );

		$settings = Settings::load();
		unset( $settings['roles']['editor']['routes']['/wp/v2/old-name'] );
		update_option( Settings::OPTION, $settings );
		$html = $this->page( 'inactive' );
		$this->assertStringContainsString( '<span class="dra-count" aria-hidden="true">4</span>', $html );
		$this->assertStringContainsString( 'keeping them is harmless', $html );
		$this->assertStringNotContainsString( 'Check this', $html );
	}

	/**
	 * Runs the remove handler and returns where it redirected.
	 *
	 * @param array $fields POST fields besides the nonce.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function remove( array $fields ) {
		$_POST    = $fields;
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( Inactive_Rules_Tab::ACT ) );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Inactive_Rules_Tab::handle();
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
	 * Remove selected takes only the ticked rules, Remove all the rest, one History version each; then
	 * the tab is gone and it's Overview. Active rules are never touched.
	 */
	public function test_remove() {
		preg_match_all( '/name="rules\[\]" value="([0-9a-f]{12})"/', $this->page( 'inactive' ), $ids );
		$this->assertCount( 5, $ids[1] );

		$to = $this->remove(
			array(
				'do'    => 'remove_selected',
				'rules' => array( $ids[1][0] ),
			)
		);
		$this->assertStringContainsString( 'dra_notice=inactive-removed', $to );
		$this->assertArrayNotHasKey( '/wp/v2/old-name', Settings::load()['roles']['editor']['routes'] );
		$this->assertSame( 'inactive', Settings::revisions()[0]['source'] );
		$this->assertSame( array( 4, 0 ), Inactive_Rules_Tab::counts() );

		$this->assertStringContainsString( 'dra_notice=inactive-none', $this->remove( array( 'do' => 'remove_selected' ) ) );

		$to = $this->remove( array( 'do' => 'remove_all' ) );
		$this->assertStringContainsString( 'dra_notice=inactive-done', $to );
		$this->assertStringNotContainsString( 'tab=', $to );
		$this->assertSame( array( 0, 0 ), Inactive_Rules_Tab::counts() );
		$this->assertCount( 2, Settings::revisions() );

		$settings = Settings::load();
		$this->assertSame( array( 'wp/v2' => true ), $settings['logged_out']['namespaces'] );
		$this->assertSame( array( '/wp/v2/posts' => true ), $settings['logged_out']['routes'] );
		$this->assertArrayNotHasKey( 'prefixes', $settings['logged_out'] );
		$this->assertSame( array( '/gone/v1/x' => false ), $settings['roles']['administrator']['routes'], 'Locked roles are left alone.' );
		$this->assertStringNotContainsString( 'tab=inactive', $this->page( 'overview' ) );
	}

	/**
	 * Only admins with a valid nonce.
	 */
	public function test_refused() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		$this->remove( array( 'do' => 'remove_all' ) );
	}
}
