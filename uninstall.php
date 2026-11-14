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

$disable_rest_api_options = array( 'disable_rest_api_rules', 'disable_rest_api_rules_unusable', 'disable_rest_api_rules_revisions', 'disable_rest_api_preferences', 'disable_rest_api_denied_log', 'disable_rest_api_denied_ignored', 'disable_rest_api_options', 'DRA_route_whitelist' );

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
		array_map( 'delete_option', $disable_rest_api_options );
		restore_current_blog();
	}
} else {
	array_map( 'delete_option', $disable_rest_api_options );
}

// Users are shared by the whole network, so once.
delete_metadata( 'user', 0, 'disable_rest_api_dismissed_notices', '', true );
