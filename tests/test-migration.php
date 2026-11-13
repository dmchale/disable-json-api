<?php
/**
 * Tests for the 1.x migration (includes/class-migration.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Migration;

/**
 * Migration tests (rules model 7).
 */
class Test_Migration extends WP_UnitTestCase {

	const NOW = 1762300000;

	/**
	 * A 1.x option as 1.6–1.8 save it: keys esc_html()-encoded, a true/false snapshot of every route.
	 *
	 * @param array $roles 1.x role entries.
	 * @return array
	 */
	private function old( array $roles ) {
		return array(
			'version'       => '1.7',
			'default_allow' => true,
			'roles'         => $roles,
		);
	}

	/**
	 * Builds a 1.x allow_list, encoding keys the way 1.x did.
	 *
	 * @param array $rules Raw route => bool.
	 * @return array
	 */
	private function allow_list( array $rules ) {
		$list = array();
		foreach ( $rules as $route => $allowed ) {
			$list[ esc_html( $route ) ] = $allowed;
		}
		return $list;
	}

	/**
	 * Migrates without a real `none` role.
	 *
	 * @param mixed $old 1.x option.
	 * @return array|null
	 */
	private function migrate( $old ) {
		return Migration::from_1x( $old, false, self::NOW );
	}

	/**
	 * A typical 1.x site: none -> logged_out, true entries become decoded route allows,
	 * false entries are dropped, full-access roles keep default true with no exceptions.
	 */
	public function test_typical_site() {
		$old = $this->old(
			array(
				'none'          => array(
					'default_allow' => false,
					'allow_list'    => $this->allow_list(
						array(
							'/wp/v2/posts'               => true,
							'/wp/v2/posts/(?P<id>[\d]+)' => true,
							'/wp/v2/users'               => false,
							"/acme/v1/quote/(?P<q>[^'\"]+)" => true,
						)
					),
				),
				'editor'        => array(
					'default_allow' => true,
					'allow_list'    => $this->allow_list( array( '/wp/v2/users' => false ) ),
				),
				'gone_old_role' => array(
					'default_allow' => false,
					'allow_list'    => $this->allow_list( array( '/gone-plugin/v1/thing' => true ) ),
				),
			)
		);

		$this->assertSame(
			array(
				'schema'     => 1,
				'migration'  => array(
					'at'   => self::NOW,
					'hash' => md5( serialize( $old ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				),
				'logged_out' => array(
					'default' => false,
					'routes'  => array(
						'/wp/v2/posts'                  => true,
						'/wp/v2/posts/(?P<id>[\d]+)'    => true,
						"/acme/v1/quote/(?P<q>[^'\"]+)" => true,
					),
				),
				'roles'      => array(
					'editor'        => array(
						'default' => true,
						'all'     => true,
					),
					'gone_old_role' => array(
						'default' => false,
						'routes'  => array( '/gone-plugin/v1/thing' => true ),
					),
				),
			),
			$this->migrate( $old )
		);
	}

	/**
	 * A real role called `none` keeps the logged-out rules it had in 1.x (7.11).
	 */
	public function test_real_none_role_keeps_logged_out_rules() {
		$old = $this->old(
			array(
				'none' => array(
					'default_allow' => false,
					'allow_list'    => array( '/wp/v2/posts' => true ),
				),
			)
		);

		$this->assertArrayNotHasKey( 'none', $this->migrate( $old )['roles'] );

		$migrated = Migration::from_1x( $old, true, self::NOW );
		$this->assertSame( $migrated['logged_out'], $migrated['roles']['none'] );
	}

	/**
	 * No managed roles still stores an explicit empty roles list (6.7).
	 */
	public function test_roles_always_stored() {
		$migrated = $this->migrate(
			$this->old( array( 'none' => array( 'default_allow' => false ) ) )
		);
		$this->assertSame( array(), $migrated['roles'] );
	}

	/**
	 * Broken entries fail closed for that entry only: managed, nothing allowed (6.6, 7.10).
	 * That includes no allow_list (1.x allowed every route) and 1.x-truthy non-true values.
	 *
	 * @dataProvider broken_entries
	 *
	 * @param mixed $entry 1.x role entry.
	 */
	public function test_broken_entry_fails_closed( $entry ) {
		$migrated = $this->migrate(
			$this->old(
				array(
					'none'   => $entry,
					'editor' => $entry,
					'author' => array( 'default_allow' => true ),
				)
			)
		);

		$this->assertSame( array( 'default' => false ), $migrated['logged_out'] );
		$this->assertSame( array( 'default' => false ), $migrated['roles']['editor'] );
		$this->assertSame(
			array(
				'default' => true,
				'all'     => true,
			),
			$migrated['roles']['author']
		);
	}

	/**
	 * Broken 1.x role entries.
	 *
	 * @return array
	 */
	public function broken_entries() {
		return array(
			'not an array'      => array( 'yes' ),
			'no allow_list'     => array( array( 'default_allow' => false ) ),
			'allow_list string' => array(
				array(
					'default_allow' => false,
					'allow_list'    => '/wp/v2/posts',
				),
			),
			'truthy values'     => array(
				array(
					'default_allow' => 1,
					'allow_list'    => array(
						'/wp/v2/posts' => 1,
						'/wp/v2/pages' => '1',
					),
				),
			),
			'empty entry'       => array( array() ),
		);
	}

	/**
	 * No `none` entry: logged-out users are managed with nothing allowed (point 7, shape A shim).
	 */
	public function test_missing_none_fails_closed() {
		$migrated = $this->migrate( $this->old( array( 'editor' => array( 'default_allow' => true ) ) ) );
		$this->assertSame( array( 'default' => false ), $migrated['logged_out'] );
	}

	/**
	 * Not a usable 1.6+ option: null, so the caller uses fresh defaults (7.10).
	 *
	 * @dataProvider unusable_options
	 *
	 * @param mixed $old 1.x option.
	 */
	public function test_unusable_option( $old ) {
		$this->assertNull( $this->migrate( $old ) );
	}

	/**
	 * Unusable 1.x options.
	 *
	 * @return array
	 */
	public function unusable_options() {
		return array(
			'false'          => array( false ),
			'string'         => array( 'garbage' ),
			'empty array'    => array( array() ),
			'no roles'       => array( array( 'default_allow' => true ) ),
			'roles a string' => array( array( 'roles' => 'none' ) ),
		);
	}
}
