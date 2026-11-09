<?php
/**
 * Requirements guard.
 *
 * WordPress 5.2+ refuses to activate a plugin, or update to a version, whose
 * "Requires PHP" / "Requires at least" aren't met, so on those sites this never
 * fires. It exists for sites on WP 4.9-5.1 running 1.x: their core has no such
 * check, so clicking "Update" installs 2.0 anyway and it would fatal. Instead we
 * stay active but dormant and say why. It may look unnecessary; keep it anyway.
 *
 * Must stay parseable by PHP 5.6 (the 1.x minimum).
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Keep in sync with "Requires PHP" / "Requires at least" in disable-json-api.php and readme.txt.
const MIN_PHP = '7.4';
const MIN_WP  = '7.0';

/**
 * Whether this site can run the plugin. If not, queues an admin notice explaining why.
 *
 * @return bool
 */
function requirements_met() {
	if ( version_compare( PHP_VERSION, MIN_PHP, '>=' ) && version_compare( $GLOBALS['wp_version'], MIN_WP, '>=' ) ) {
		return true;
	}

	add_action( 'admin_notices', __NAMESPACE__ . '\requirements_notice' );
	add_action( 'network_admin_notices', __NAMESPACE__ . '\requirements_notice' );
	return false;
}

/**
 * Admin notice shown while the plugin is dormant.
 */
function requirements_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = sprintf(
		/* translators: 1: required PHP version, 2: required WordPress version, 3: current PHP version, 4: current WordPress version */
		__( 'Disable REST API is not protecting your site: it requires PHP %1$s and WordPress %2$s or newer, and this site runs PHP %3$s and WordPress %4$s. Upgrade, or reinstall version 1.8 of the plugin until you can.', 'disable-json-api' ),
		MIN_PHP,
		MIN_WP,
		PHP_VERSION,
		$GLOBALS['wp_version']
	);

	echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
}
