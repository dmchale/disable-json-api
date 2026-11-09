<?php

use function BinaryTemplar\DisableRestApi\requirements_met;

class Test_Requirements extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'network_admin_notices' );
		parent::tear_down();
	}

	public function test_met_on_supported_versions() {
		$this->assertTrue( requirements_met() );
		$this->assertFalse( has_action( 'admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
		$this->assertFalse( has_action( 'network_admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
	}

	public function test_old_wordpress_goes_dormant_with_notice() {
		$real_version          = $GLOBALS['wp_version'];
		$GLOBALS['wp_version'] = '4.9';
		$met                   = requirements_met();
		$GLOBALS['wp_version'] = $real_version;

		$this->assertFalse( $met );
		$this->assertNotFalse( has_action( 'admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
		$this->assertNotFalse( has_action( 'network_admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
	}
}
