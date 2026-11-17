#!/usr/bin/env bash
# Runs the test suite on every matrix cell. Run inside ddev:
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/test-matrix.sh
# Each WP version's test library is installed into /tmp/wp-tests/<version> on first use.

cd "$(dirname "$0")/.." || exit 1

# Coding standards first (.phpcs.xml.dist), failing on warnings as well as errors.
php8.5 vendor/bin/phpcs -q || { echo "FAIL  phpcs"; exit 1; }

# The requirements guard (see includes/requirements.php) and uninstall.php, which runs even while 2.0 is dormant, must work on PHP 5.6; the matrix starts at 7.4.
GUARD_FILES=( disable-json-api.php includes/requirements.php uninstall.php )
php8.5 vendor/bin/phpcs -q --standard=PHPCompatibilityWP --runtime-set testVersion 5.6- "${GUARD_FILES[@]}" || { echo "FAIL  guard files use PHP newer than 5.6"; exit 1; }
for file in "${GUARD_FILES[@]}"; do
	php5.6 -l "$file" > /dev/null || { echo "FAIL  $file does not parse on PHP 5.6"; exit 1; }
done

CELLS=()
# The next WordPress release while it's in beta/RC. During beta there's no branch to take its tests
# from, so it's "nightly" (trunk, 7.2-beta5 as of 2026-11-17; installed once, so `ddev restart` picks
# up a newer trunk). From RC1 on, use the RC's version (e.g. 7.2-RC1), and drop this once "latest"
# has caught up.
WP_NEXT=nightly
for php in 7.4 8.0 8.1 8.2 8.3 8.4 8.5; do
	for wp in 7.0 latest $WP_NEXT; do
		CELLS+=( "$php $wp" "$php $wp multisite" )
	done
done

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
			rm -rf "/tmp/wp-tests/$wp" # A half-finished install would otherwise be skipped on the next run.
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
