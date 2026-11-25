#!/usr/bin/env bash
# A real 1.8 → 2.0 upgrade, the way a site gets it: 1.8 from wordpress.org, rules saved through its own
# settings page, then this working tree (minus .distignore) offered as an update. Runs both update paths:
# Plugins › Update now (WordPress deactivates the plugin, then reactivates it) and a background
# auto-update from cron (the plugin stays active throughout).
# Run inside ddev, after the matrix passes:
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/upgrade-test.sh
#
# It builds a throwaway site at /dra-upgrade-test (database dra_upgrade_test) on the ddev site's WordPress
# version and deletes it on exit, even after a failure. The ddev site itself isn't touched.

set -u
cd "$(dirname "$0")/.." || exit 1

[ "${IS_DDEV_PROJECT:-}" = "true" ] || { echo "Run this inside ddev: it creates a database."; exit 1; }

P=/var/www/html/dra-upgrade-test
DB=dra_upgrade_test
URL="$(wp option get home)/dra-upgrade-test"
WP_VERSION=$(wp core version)
NEW_VERSION=$(sed -n 's/^ \* Version: *//p' disable-json-api.php)
PLUGIN=disable-json-api/disable-json-api.php
TMP=$(mktemp -d)
failed=0

sql() { mysql -uroot -proot -h db -e "$1"; }
tw() { wp --path="$P" "$@"; }

cleanup() {
	sql "DROP DATABASE IF EXISTS $DB"
	rm -rf "$P" "$TMP"
}
trap cleanup EXIT
cleanup 2> /dev/null # Leftovers from a run that was killed.
TMP=$(mktemp -d)

# check NAME CONDITION...: prints ok or FAIL, never stops.
check() {
	local name=$1; shift
	if "$@" > /dev/null 2>&1; then
		echo "ok    $name"
	else
		echo "FAIL  $name"
		failed=1
	fi
}

# A browser's login cookies for a user on the test site, as a curl -b string.
cookies() {
	tw eval "\$u = get_user_by( 'login', '$1' ); \$e = time() + HOUR_IN_SECONDS; echo LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( \$u->ID, \$e, 'logged_in' ) ) . '; ' . SECURE_AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( \$u->ID, \$e, 'secure_auth' ) );"
}

# Saves one role's rules through 1.8's own settings form: save18 ROLE DEFAULT_ALLOW route...
save18() {
	local role=$1 default=$2 page nonce args=(); shift 2
	page=$(curl -s -b "$ADMIN" "$URL/wp-admin/options-general.php?page=disable_rest_api_settings&role=$role")
	nonce=$(grep -o 'name="_wpnonce" value="[^"]*"' <<< "$page" | cut -d'"' -f4)
	args=( --data-urlencode "_wpnonce=$nonce" --data-urlencode "role=$role" --data-urlencode "default_allow=$default" )
	for route in "$@"; do
		grep -qF "value='$route'" <<< "$page" || { echo "1.8's page has no checkbox for $route"; return 1; }
		args+=( --data-urlencode "rest_routes[]=$route" )
	done
	curl -s -b "$ADMIN" "${args[@]}" -o /dev/null "$URL/wp-admin/options-general.php?page=disable_rest_api_settings&role=$role"
}

# Status codes for a fixed set of routes: logged out, then subscriber, contributor and editor by cookie.
probe() {
	local who path line nonce c
	declare -A jar
	for who in sub con ed; do jar[$who]=$(cookies "$who"); done
	for path in /wp/v2/posts /wp/v2/posts/1 /wp/v2/pages /wp/v2/users /wp/v2/users/me /wp/v2/comments /wp/v2/media /wp/v2/categories /oembed/1.0/embed /wp/v2/types /acme/v1/x /; do
		line="$path anon:$(curl -s -o /dev/null -w '%{http_code}' "$URL/?rest_route=$path")"
		for who in sub con ed; do
			c=${jar[$who]}
			nonce=$(curl -s -b "$c" "$URL/wp-admin/admin-ajax.php?action=rest-nonce")
			line+=" $who:$(curl -s -o /dev/null -b "$c" -H "X-WP-Nonce: $nonce" -w '%{http_code}' "$URL/?rest_route=$path")"
		done
		echo "$line"
	done
}

# 1.8 and 2.0 must answer every probe the same, except an unknown route: 1.x let it through to WordPress
# (404), 2.0 denies it to anyone whose role doesn't allow everything (fail-closed).
EXPECTED_DIFF='/acme/v1/x anon:401 sub:403 con:404 ed:404'
same_as_18() { diff <(grep -v '^/acme/' "$TMP/probe-18.txt") <(grep -v '^/acme/' "$1") && grep -qxF "$EXPECTED_DIFF" "$1"; }
no_php_errors() { ! grep -q "PHP \(Fatal\|Parse\|Warning\|Notice\|Deprecated\)" "$TMP/debug.log" 2> /dev/null; } # Auto-updates log their progress there too.

# The checks after each update path.
after_upgrade() {
	local how=$1
	check "$how: $NEW_VERSION installed" [ "$(tw plugin get disable-json-api --field=version)" = "$NEW_VERSION" ]
	check "$how: still active" tw plugin is-active disable-json-api
	check "$how: 1.x option left untouched" [ "$(tw option get disable_rest_api_options --format=json | md5sum)" = "$OPTIONS_18" ]
	probe > "$TMP/probe-$how.txt"
	check "$how: every request answered as 1.8 did, except an unknown route" same_as_18 "$TMP/probe-$how.txt"
	same_as_18 "$TMP/probe-$how.txt" > /dev/null 2>&1 || diff "$TMP/probe-18.txt" "$TMP/probe-$how.txt" | sed 's/^/      /'
	check "$how: 2.0 rules written on the first request" tw option get disable_rest_api_rules
	ADMIN=$(cookies admin)
	curl -s -b "$ADMIN" -o "$TMP/dashboard.html" "$URL/wp-admin/index.php"
	check "$how: upgrade notice on the Dashboard" grep -q 'Disable REST API 2.0' "$TMP/dashboard.html"
	curl -s -b "$ADMIN" -o "$TMP/changed.html" "$URL/wp-admin/options-general.php?page=disable_rest_api_settings&tab=changed"
	check "$how: What changed lists the routes 1.8 never saw (Akismet)" grep -qi akismet "$TMP/changed.html"
	check "$how: no PHP errors, warnings or notices" no_php_errors
	no_php_errors || grep "PHP " "$TMP/debug.log" | sed "s/^/      /"
}

# --- A 1.8 site ----------------------------------------------------------------------------------------

echo "Building a WordPress $WP_VERSION site with 1.8, upgrading to $NEW_VERSION."
sql "CREATE DATABASE $DB" || exit 1
mkdir -p "$P"
tw core download --version="$WP_VERSION" --quiet || exit 1
tw config create --dbname="$DB" --dbuser=root --dbpass=root --dbhost=db --quiet --extra-php << PHP
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$TMP/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
PHP
tw core install --url="$URL" --title='Upgrade test' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet
tw plugin install disable-json-api --version=1.8 --activate --quiet || exit 1
for who in sub:subscriber con:contributor ed:editor; do
	tw user create "${who%%:*}" "${who%%:*}@example.test" --role="${who#*:}" --porcelain > /dev/null
done

ADMIN=$(cookies admin)
save18 none 0 '/wp/v2/posts' '/wp/v2/posts/(?P<id>[\d]+)' '/wp/v2/pages' '/oembed/1.0/embed' '/wp/v2/categories' '/wp/v2/tags'
save18 subscriber 0 '/wp/v2/posts' '/wp/v2/users/me'
save18 editor 1 '/wp/v2/posts'
check "1.8: rules saved through its settings page" [ "$(tw option get disable_rest_api_options --format=json | jq -c '[.roles.none.default_allow, .roles.subscriber.allow_list["/wp/v2/users/me"]]')" = '[false,true]' ]
tw plugin activate akismet --quiet # Its routes arrive after the rules were saved, so 1.8 never listed them.
OPTIONS_18=$(tw option get disable_rest_api_options --format=json | md5sum)
probe > "$TMP/probe-18.txt"
tw db export "$TMP/site-18.sql" --quiet

# The working tree as a release zip, offered as an update to 1.8 by a must-use plugin.
mkdir -p "$P/pkg/disable-json-api" "$P/wp-content/mu-plugins"
rsync -a --exclude-from=.distignore ./ "$P/pkg/disable-json-api/"
(cd "$P/pkg" && zip -qr disable-json-api.zip disable-json-api && rm -rf disable-json-api)
cat > "$P/wp-content/mu-plugins/fake-update.php" << PHP
<?php
/* Plugin Name: Offers this working tree as the update (bin/upgrade-test.sh) */
add_filter( 'site_transient_update_plugins', function ( \$value ) {
	\$value = is_object( \$value ) ? \$value : new stdClass();
	\$value->response['$PLUGIN'] = (object) array(
		'id' => 'w.org/plugins/disable-json-api', 'slug' => 'disable-json-api', 'plugin' => '$PLUGIN',
		'new_version' => '$NEW_VERSION', 'url' => 'https://wordpress.org/plugins/disable-json-api/',
		'package' => '$URL/pkg/disable-json-api.zip', 'requires' => '7.0', 'requires_php' => '7.4',
	);
	unset( \$value->no_update['$PLUGIN'] );
	return \$value;
} );
// Only the cron path turns auto-updates on, so they can't race the Plugins page path.
add_filter( 'auto_update_plugin', function ( \$update, \$item ) {
	return get_option( 'dra_test_auto_update' ) && 'disable-json-api' === ( \$item->slug ?? '' ) ? true : \$update;
}, 10, 2 );
PHP

# --- Path 1: Plugins › Update now ------------------------------------------------------------------------

rm -f "$TMP/debug.log"
link=$(curl -s -b "$ADMIN" "$URL/wp-admin/plugins.php" | grep -o 'href="[^"]*action=upgrade-plugin[^"]*"' | head -1 | cut -d'"' -f2 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
curl -s -b "$ADMIN" -o "$TMP/update.html" "$link"
# The update page reactivates the plugin in an iframe, as a browser would load it.
iframe=$(grep -o 'src="[^"]*action=activate-plugin[^"]*"' "$TMP/update.html" | cut -d'"' -f2 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
check "update now: WordPress offers to reactivate it" [ -n "$iframe" ]
[ -n "$iframe" ] && curl -s -b "$ADMIN" -o /dev/null "$URL/wp-admin/$iframe"
after_upgrade "update now"

# --- Path 2: a background auto-update from cron ----------------------------------------------------------

tw db import "$TMP/site-18.sql" --quiet
tw plugin install disable-json-api --version=1.8 --force --quiet
tw option update dra_test_auto_update 1 --quiet
tw option delete auto_updater.lock --quiet 2> /dev/null
tw cron event delete wp_maybe_auto_update --quiet 2> /dev/null
tw cron event schedule wp_maybe_auto_update now --quiet
rm -f "$TMP/debug.log"
sleep 3 # Lets PHP's opcache notice that 1.8's files were just replaced.
curl -s -o /dev/null --max-time 120 "$URL/wp-cron.php?doing_wp_cron=$(date +%s)"
for _ in $(seq 30); do
	[ "$(tw plugin get disable-json-api --field=version)" = "$NEW_VERSION" ] && break
	sleep 2
done
after_upgrade "auto-update"

[ "$failed" = 0 ] && echo "All checks passed." || echo "Some checks failed."
exit "$failed"
