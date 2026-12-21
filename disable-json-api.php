<?php
/**
 * Plugin Name: Disable REST API
 * Plugin URI: https://www.binarytemplar.com/disable-json-api
 * Description: Blocks the REST API for logged-out visitors and lets you choose which endpoints each role can use. New endpoints stay blocked until you allow them.
 * Version: 2.0.1
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Author: Dave McHale
 * Author URI: https://www.binarytemplar.com
 * License: GPL2+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: disable-json-api
 *
 * @package Disable_REST_API
 */

// This file must stay parseable by PHP 5.6: the requirements guard runs before any PHP 7.4 code loads.

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Must match the Version header above (tests/test-admin.php checks it). Busts browser caches for our assets.
const VERSION = '2.0.1';

require_once __DIR__ . '/includes/requirements.php';

if ( ! requirements_met() ) {
	return;
}

require_once __DIR__ . '/includes/class-route-matcher.php';
require_once __DIR__ . '/includes/class-rule-evaluator.php';
require_once __DIR__ . '/includes/class-access.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-migration.php';
require_once __DIR__ . '/includes/class-preferences.php';
require_once __DIR__ . '/includes/class-denied-log.php';
require_once __DIR__ . '/includes/class-dispatch-guard.php';
require_once __DIR__ . '/includes/class-telemetry.php';
require_once __DIR__ . '/includes/class-route-catalog.php';

register_deactivation_hook( __FILE__, array( __NAMESPACE__ . '\\Telemetry', 'deactivate' ) );

Dispatch_Guard::register();
Route_Catalog::register();
Telemetry::register();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	require_once __DIR__ . '/includes/admin/class-overview-tab.php';
	require_once __DIR__ . '/includes/admin/class-route-names.php';
	require_once __DIR__ . '/includes/admin/class-rules-tab.php';
	require_once __DIR__ . '/includes/admin/class-denied-tab.php';
	require_once __DIR__ . '/includes/admin/class-telemetry-tab.php';
	require_once __DIR__ . '/includes/admin/class-settings-tab.php';
	require_once __DIR__ . '/includes/admin/class-what-changed.php';
	require_once __DIR__ . '/includes/admin/class-what-changed-tab.php';
	require_once __DIR__ . '/includes/admin/class-inactive-rules-tab.php';
	require_once __DIR__ . '/includes/admin/class-notices.php';
	Admin::register( plugin_basename( __FILE__ ) );
}
