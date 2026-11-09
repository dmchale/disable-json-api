#!/usr/bin/env bash
# Runs the test suite on every matrix cell. Run inside ddev:
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/test-matrix.sh
# Each WP version's test library is installed into /tmp/wp-tests/<version> on first use.

cd "$(dirname "$0")/.." || exit 1

CELLS=()
for php in 7.4 8.0 8.1 8.2 8.3 8.4 8.5; do
	for wp in 7.0 latest; do
		CELLS+=( "$php $wp" )
	done
done
CELLS+=( "8.5 latest multisite" )

mkdir -p /tmp/wp-tests
# Created here so install-wp-tests.sh never stops to ask about an existing database.
mysql --user=root --password=root --host=db --execute='CREATE DATABASE IF NOT EXISTS wordpress_test' || exit 1

failed=0
for cell in "${CELLS[@]}"; do
	read -r php wp multisite <<< "$cell"
	export WP_TESTS_DIR="/tmp/wp-tests/$wp/lib" WP_CORE_DIR="/tmp/wp-tests/$wp/wordpress"

	if [ ! -d "$WP_TESTS_DIR" ]; then
		if ! bash bin/install-wp-tests.sh wordpress_test root root db "$wp" true > "/tmp/wp-tests/install-$wp.log" 2>&1; then
			echo "Installing WP $wp failed, see /tmp/wp-tests/install-$wp.log"
			exit 1
		fi
	fi

	label="PHP $php × WP $wp $multisite"
	if output=$(WP_MULTISITE=${multisite:+1} "php$php" vendor/bin/phpunit 2>&1); then
		echo "ok    $label"
	else
		echo "FAIL  $label"
		echo "$output" | tail -n 20
		failed=1
	fi
done

exit $failed
