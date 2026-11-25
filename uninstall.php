<?php
/**
 * Uninstall: deletes the plugin's options on every site (rules model 7.9, multisite Level 1).
 *
 * This file must stay parseable by PHP 5.6: a dormant 2.0 on an old host can still be deleted.
 *
 * @package Disable_REST_API
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$disable_rest_api_options = array( 'disable_rest_api_rules', 'disable_rest_api_rules_unusable', 'disable_rest_api_rules_revisions', 'disable_rest_api_preferences', 'disable_rest_api_denied_log', 'disable_rest_api_denied_ignored', 'disable_rest_api_telemetry', 'disable_rest_api_changed', 'disable_rest_api_routes', 'disable_rest_api_options', 'DRA_route_whitelist' );

/**
 * Deletes the current site's options, and any import an admin uploaded but hadn't confirmed yet
 * (one transient per admin, `disable_rest_api_import_<user id>`, normally gone within 10 minutes).
 */
$disable_rest_api_clean = function () use ( $disable_rest_api_options ) {
	global $wpdb;
	array_map( 'delete_option', $disable_rest_api_options );
	wp_clear_scheduled_hook( 'disable_rest_api_telemetry_send' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- once, on uninstall: transients can't be listed any other way.
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_disable_rest_api_import_' ) . '%' ) );
	foreach ( $names as $name ) {
		delete_transient( substr( $name, strlen( '_transient_' ) ) ); // Through WordPress, so a cached copy goes too.
	}
};

if ( is_multisite() ) {
	// shortcut: one pass over every site; a very large network may time out. Upgrade if that's ever reported.
	$disable_rest_api_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $disable_rest_api_sites as $disable_rest_api_site ) {
		switch_to_blog( $disable_rest_api_site );
		$disable_rest_api_clean();
		restore_current_blog();
	}
} else {
	$disable_rest_api_clean();
}

// Users are shared by the whole network, so once.
delete_metadata( 'user', 0, 'disable_rest_api_dismissed_notices', '', true );
delete_metadata( 'user', 0, 'disable_rest_api_user_preferences', '', true );
