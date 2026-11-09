<?php
/**
 * Tests for combining a user's roles (includes/class-access.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Access;

/**
 * Access tests: most-permissive-wins across roles, logged-out and role-less users, unmanaged roles.
 * See multi-role precedence, rules model 1, 6.2, 6.6.
 */
class Test_Access extends WP_UnitTestCase {

	const ROUTE = '/wp/v2/posts';
	const NS    = 'wp/v2';

	/**
	 * Settings with logged-out users and two managed roles.
	 *
	 * @return array
	 */
	private function settings() {
		return array(
			'schema'     => 1,
			'logged_out' => array( 'default' => false ),
			'roles'      => array(
				'subscriber' => array( 'default' => false ),
				'editor'     => array(
					'default'    => false,
					'namespaces' => array( self::NS => true ),
				),
			),
		);
	}

	/**
	 * Whether the given roles may reach the test route.
	 *
	 * @param array      $roles    Role slugs.
	 * @param array|null $settings Settings; defaults to settings().
	 * @return bool
	 */
	private function allowed( array $roles, $settings = null ) {
		return Access::is_allowed( $settings ?? $this->settings(), $roles, self::ROUTE, self::NS );
	}

	/**
	 * No roles (logged out, or logged in with no role on this site) use the logged_out rules.
	 */
	public function test_no_roles_use_logged_out_rules() {
		$settings = $this->settings();
		$this->assertFalse( $this->allowed( array(), $settings ) );

		$settings['logged_out'] = array( 'default' => true );
		$this->assertTrue( $this->allowed( array(), $settings ) );
	}

	/**
	 * A missing or malformed logged_out entry denies (fresh defaults: logged-out users managed).
	 */
	public function test_missing_or_malformed_logged_out_denies() {
		$settings = $this->settings();
		unset( $settings['logged_out'] );
		$this->assertFalse( $this->allowed( array(), $settings ) );

		$settings['logged_out'] = 'oops';
		$this->assertFalse( $this->allowed( array(), $settings ) );
	}

	/**
	 * A role with no entry is unmanaged: full access, even when logged-out users are denied.
	 */
	public function test_unmanaged_role_allows() {
		$this->assertTrue( $this->allowed( array( 'customer' ) ) );
	}

	/**
	 * A managed role's own rules decide.
	 */
	public function test_managed_role_rules_decide() {
		$this->assertFalse( $this->allowed( array( 'subscriber' ) ) );
		$this->assertTrue( $this->allowed( array( 'editor' ) ) );
	}

	/**
	 * Most permissive wins, whatever order the roles come in.
	 */
	public function test_most_permissive_wins() {
		$this->assertTrue( $this->allowed( array( 'subscriber', 'editor' ) ) );
		$this->assertTrue( $this->allowed( array( 'editor', 'subscriber' ) ) );
		$this->assertTrue( $this->allowed( array( 'subscriber', 'customer' ) ) );
	}

	/**
	 * A malformed role entry denies for that role only; another role can still allow.
	 */
	public function test_malformed_role_entry_denies_that_role() {
		$settings                        = $this->settings();
		$settings['roles']['subscriber'] = 'oops';
		$this->assertFalse( $this->allowed( array( 'subscriber' ), $settings ) );
		$this->assertTrue( $this->allowed( array( 'subscriber', 'editor' ), $settings ) );
	}

	/**
	 * A missing or malformed roles list denies logged-in users instead of leaving every role unmanaged.
	 */
	public function test_missing_or_malformed_roles_denies() {
		$settings = $this->settings();
		unset( $settings['roles'] );
		$this->assertFalse( $this->allowed( array( 'customer' ), $settings ) );

		$settings['roles'] = 'oops';
		$this->assertFalse( $this->allowed( array( 'customer' ), $settings ) );
	}
}
