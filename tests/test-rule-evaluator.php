<?php
/**
 * Tests for the rule evaluator (includes/class-rule-evaluator.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Rule_Evaluator;

/**
 * Rule evaluator tests: one role's rules against a matched route. See rules model 2a–2e, 3, 6.
 */
class Test_Rule_Evaluator extends WP_UnitTestCase {

	const USER_BY_ID = '/wp/v2/users/(?P<id>[\d]+)';

	/**
	 * With no exceptions, the role's default decides.
	 */
	public function test_default_decides_without_rules() {
		$this->assertTrue( Rule_Evaluator::is_allowed( array( 'default' => true ), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( array( 'default' => false ), '/wp/v2/posts', 'wp/v2' ) );
	}

	/**
	 * Missing or non-boolean values never allow (fail closed).
	 */
	public function test_missing_or_odd_values_deny() {
		$this->assertFalse( Rule_Evaluator::is_allowed( array(), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( array( 'default' => 1 ), '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse(
			Rule_Evaluator::is_allowed(
				array(
					'default' => false,
					'routes'  => array( '/wp/v2/posts' => 'yes' ),
				),
				'/wp/v2/posts',
				'wp/v2'
			)
		);
	}

	/**
	 * A namespace rule covers its routes and beats the default.
	 */
	public function test_namespace_beats_default() {
		$rules = array(
			'default'    => false,
			'namespaces' => array( 'wp/v2' => true ),
		);
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wc/v3/orders', 'wc/v3' ) );
	}

	/**
	 * A prefix rule beats a namespace rule, and covers the route equal to the prefix.
	 */
	public function test_prefix_beats_namespace() {
		$rules = array(
			'default'    => false,
			'namespaces' => array( 'wp/v2' => true ),
			'prefixes'   => array( '/wp/v2/users' => false ),
		);
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, self::USER_BY_ID, 'wp/v2' ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2/users', 'wp/v2' ) );
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/posts', 'wp/v2' ) );
	}

	/**
	 * A prefix ends at a segment boundary: /wp/v2/users doesn't cover /wp/v2/usersettings.
	 */
	public function test_prefix_stops_at_segment_boundary() {
		$rules = array(
			'default'  => true,
			'prefixes' => array( '/wp/v2/users' => false ),
		);
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/usersettings', 'wp/v2' ) );
	}

	/**
	 * With nested prefixes, the longest one wins, whatever order they're stored in.
	 */
	public function test_longest_prefix_wins() {
		foreach ( array( false, true ) as $reverse ) {
			$prefixes = array(
				'/wp/v2/templates'                   => false,
				'/wp/v2/templates/(?P<parent>[\d]+)' => true, // Not a valid prefix, but must not break the compare.
				'/wp/v2/templates/lookup'            => true,
			);
			$rules    = array(
				'default'  => true,
				'prefixes' => $reverse ? array_reverse( $prefixes, true ) : $prefixes,
			);
			$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/templates/lookup', 'wp/v2' ) );
			$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2/templates', 'wp/v2' ) );
		}
	}

	/**
	 * A route rule beats a prefix rule.
	 */
	public function test_route_beats_prefix() {
		$rules = array(
			'default'  => false,
			'prefixes' => array( '/wp/v2/users' => true ),
			'routes'   => array( '/wp/v2/users/me' => false ),
		);
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2/users/me', 'wp/v2' ) );
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, self::USER_BY_ID, 'wp/v2' ) );
	}

	/**
	 * Prefixes that aren't strictly inside the route's namespace are ignored, so `/` or `/wp`
	 * can't cover every route or span namespaces.
	 */
	public function test_prefix_outside_namespace_ignored() {
		$rules = array(
			'default'  => false,
			'prefixes' => array(
				'/'      => true,
				'/wp'    => true,
				'/wp/v2' => true,
			),
		);
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2/posts', 'wp/v2' ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2', 'wp/v2' ) );
	}

	/**
	 * The API index takes no rules, even stored ones: the default decides. Other routes with no
	 * namespace take route rules only, else the default (6.4).
	 */
	public function test_route_without_namespace() {
		$rules = array(
			'default'    => false,
			'namespaces' => array( '' => true ),
			'prefixes'   => array( '/batch' => true ),
			'routes'     => array(
				'/'          => true,
				'/no-ns/one' => true,
			),
		);
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/', null ), 'A stored rule for the index is ignored.' );
		$this->assertNull( Rule_Evaluator::decided_by( $rules, '/', null ) );
		$blocks_index = array(
			'default' => true,
			'routes'  => array( '/' => false ),
		);
		$this->assertTrue( Rule_Evaluator::is_allowed( $blocks_index, '/', null ) );
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/no-ns/one', null ) );
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/batch/v1', '' ) );
	}

	/**
	 * A path that matches no route gets the default: denied for managed roles (2e).
	 */
	public function test_no_route_gets_default() {
		$this->assertFalse( Rule_Evaluator::is_allowed( array( 'default' => false ), null, null ) );
		$this->assertTrue( Rule_Evaluator::is_allowed( array( 'default' => true ), null, null ) );
	}

	/**
	 * "Allow everything" puts the role's rules on hold; `all` alone, without an allow default, allows nothing.
	 */
	public function test_allow_everything_holds_rules() {
		$rules = array(
			'default'  => true,
			'all'      => true,
			'prefixes' => array( '/wp/v2/users' => false ),
			'routes'   => array( '/wp/v2/posts' => false ),
		);
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/users', 'wp/v2' ) );
		$this->assertTrue( Rule_Evaluator::is_allowed( $rules, '/wp/v2/posts', 'wp/v2' ) );

		unset( $rules['all'] );
		$this->assertFalse( Rule_Evaluator::is_allowed( $rules, '/wp/v2/users', 'wp/v2' ), 'Without the flag the blocks apply again.' );

		$this->assertFalse(
			Rule_Evaluator::is_allowed(
				array(
					'default' => false,
					'all'     => true,
				),
				'/wp/v2/posts',
				'wp/v2'
			)
		);
		$this->assertFalse(
			Rule_Evaluator::is_allowed(
				array(
					'default' => true,
					'all'     => 1,
					'routes'  => array( '/wp/v2/posts' => false ),
				),
				'/wp/v2/posts',
				'wp/v2'
			),
			'Only a strict true counts.'
		);
	}

	/**
	 * The deciding rule is the most specific one, or none when the default decides.
	 */
	public function test_decided_by() {
		$rules = array(
			'default'    => false,
			'namespaces' => array( 'wp/v2' => true ),
			'prefixes'   => array( '/wp/v2/users' => false ),
			'routes'     => array( '/wp/v2/users/me' => true ),
		);
		$this->assertSame( array( 'routes', '/wp/v2/users/me' ), Rule_Evaluator::decided_by( $rules, '/wp/v2/users/me', 'wp/v2' ) );
		$this->assertSame( array( 'prefixes', '/wp/v2/users' ), Rule_Evaluator::decided_by( $rules, self::USER_BY_ID, 'wp/v2' ) );
		$this->assertSame( array( 'namespaces', 'wp/v2' ), Rule_Evaluator::decided_by( $rules, '/wp/v2/posts', 'wp/v2' ) );
		$this->assertNull( Rule_Evaluator::decided_by( $rules, '/wc/v3/orders', 'wc/v3' ) );
		$everything = array(
			'default' => true,
			'all'     => true,
		) + $rules;
		$this->assertNull( Rule_Evaluator::decided_by( $everything, '/wp/v2/users/me', 'wp/v2' ), '"Allow everything" puts every rule on hold.' );
	}
}
