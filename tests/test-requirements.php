<?php
/**
 * Tests for the requirements guard (includes/requirements.php).
 *
 * @package Disable_REST_API
 */

use function BinaryTemplar\DisableRestApi\requirements_met;

/**
 * Requirements guard tests.
 */
class Test_Requirements extends WP_UnitTestCase {

	/**
	 * On supported PHP and WP the plugin loads and queues no notice.
	 */
	public function test_met_on_supported_versions() {
		$this->assertTrue( requirements_met() );
		$this->assertFalse( has_action( 'admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
		$this->assertFalse( has_action( 'network_admin_notices', 'BinaryTemplar\DisableRestApi\requirements_notice' ) );
	}

	/**
	 * On too-old WP the plugin goes dormant and queues the notice for site and Network Admin.
	 */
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
