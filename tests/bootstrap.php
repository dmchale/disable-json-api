<?php
/**
 * PHPUnit bootstrap: loads the WP test library, then the plugin.
 *
 * @package Disable_REST_API
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = '/tmp/wp-tests/latest/lib'; // Where bin/test-matrix.sh installs latest WP.
}

if ( ! file_exists( "{$_tests_dir}/includes/functions.php" ) ) {
	echo "Could not find {$_tests_dir}/includes/functions.php, have you run bin/test-matrix.sh?" . PHP_EOL;
	exit( 1 );
}

require_once "{$_tests_dir}/includes/functions.php";

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__ ) . '/disable-json-api.php';

		// The plugin only loads its admin classes in wp-admin; the tests always need them.
		require_once dirname( __DIR__ ) . '/includes/class-admin.php';
		foreach ( glob( dirname( __DIR__ ) . '/includes/admin/*.php' ) as $file ) {
			require_once $file;
		}
	}
);

require "{$_tests_dir}/includes/bootstrap.php";
