#!/usr/bin/env bash
# A real 1.8 → 2.0 upgrade, the way a site gets it: 1.8 from its SVN tag, rules saved through its own
# settings page, then this working tree (minus .distignore) offered as an update. Runs on a single site,
# on a two-site network with 1.8 network-activated (different rules on each site), and on a network with
# 1.8 active on site 2 only, each through all three
# update paths: Update now on the Plugins page (WordPress deactivates the plugin, then reactivates it),
# uploading the release zip with "Replace current with uploaded", as from a GitHub release (the plugin stays
# active), and a background auto-update from cron (the plugin stays active throughout). Ends with What changed's
# Allow all button, then deletes the plugin and checks nothing is left behind on any site.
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
WP_VERSION=$(wp core version | sed -E 's/-[0-9]+$//') # a nightly build (7.2-RC5-65922) can't be downloaded; its release (7.2-RC5) can
NEW_VERSION=$(sed -n 's/^ \* Version: *//p' disable-json-api.php)
PLUGIN=disable-json-api/disable-json-api.php
failed=0

sql() { mysql -uroot -proot -h db -e "$1"; }
tw() { wp --path="$P" "$@"; }

cleanup() {
	sql "DROP DATABASE IF EXISTS $DB"
	rm -rf "$P"
}
trap 'cleanup; rm -rf "$TMP"' EXIT
cleanup 2> /dev/null # Leftovers from a run that was killed.
TMP=$(mktemp -d)

# The working tree as a release zip, built once by the same script as the GitHub release's zip.
mkdir -p "$TMP/pkg"
cp "$(TMPDIR=$TMP bin/build-zip.sh)" "$TMP/pkg/disable-json-api.zip" || exit 1

# 1.8 comes from its SVN tag: wordpress.org's installer can't serve it (the tag is named v1.8 and there's no 1.8 zip).
svn export --quiet https://plugins.svn.wordpress.org/disable-json-api/tags/v1.8 "$TMP/v18/disable-json-api" || exit 1
(cd "$TMP/v18" && zip -qr "$TMP/disable-json-api-1.8.zip" disable-json-api) || exit 1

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

# Absolute URL from an href or src on a page under BASE: unescapes &amp; and resolves relative links.
absolute() {
	local link
	link=$(sed 's/&#038;/\&/g; s/&amp;/\&/g' <<< "$2")
	case "$link" in http*) echo "$link" ;; *) echo "$1/$link" ;; esac
}

# A browser's login cookies for a user, as a curl -b string. They work on every site of a network.
cookies() {
	tw eval "\$u = get_user_by( 'login', '$1' ); \$e = time() + HOUR_IN_SECONDS; echo LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( \$u->ID, \$e, 'logged_in' ) ) . '; ' . SECURE_AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( \$u->ID, \$e, 'secure_auth' ) );"
}

# What js/routes.js does in the admin's browser: asks the REST index to store the endpoint list.
refresh_routes() {
	local nonce
	nonce=$(curl -s -b "$ADMIN" "$1/wp-admin/admin-ajax.php?action=rest-nonce")
	curl -s -b "$ADMIN" -H "X-WP-Nonce: $nonce" "$1/?rest_route=/&disable_rest_api_routes=1"
}

# Saves one role's rules through 1.8's own settings form: save18 SITE_URL ROLE DEFAULT_ALLOW route...
save18() {
	local site=$1 role=$2 default=$3 page nonce args=(); shift 3
	page=$(curl -s -b "$ADMIN" "$site/wp-admin/options-general.php?page=disable_rest_api_settings&role=$role")
	nonce=$(grep -o 'name="_wpnonce" value="[^"]*"' <<< "$page" | cut -d'"' -f4)
	args=( --data-urlencode "_wpnonce=$nonce" --data-urlencode "role=$role" --data-urlencode "default_allow=$default" )
	for route in "$@"; do
		grep -qF "value='$route'" <<< "$page" || { echo "1.8's page on $site has no checkbox for $route"; return 1; }
		args+=( --data-urlencode "rest_routes[]=$route" )
	done
	curl -s -b "$ADMIN" "${args[@]}" -o /dev/null "$site/wp-admin/options-general.php?page=disable_rest_api_settings&role=$role"
}

# Status codes for a fixed set of routes on one site: logged out, then subscriber, contributor and editor
# by cookie.
probe() {
	local site=$1 who path line nonce
	declare -A jar
	for who in sub con ed; do jar[$who]=$(cookies "dra$who"); done
	for path in /wp/v2/posts /wp/v2/posts/1 /wp/v2/pages /wp/v2/users /wp/v2/users/me /wp/v2/comments /wp/v2/media /wp/v2/categories /oembed/1.0/embed /wp/v2/types /acme/v1/x /; do
		line="$path anon:$(curl -s -o /dev/null -w '%{http_code}' "$site/?rest_route=$path")"
		for who in sub con ed; do
			nonce=$(curl -s -b "${jar[$who]}" "$site/wp-admin/admin-ajax.php?action=rest-nonce")
			line+=" $who:$(curl -s -o /dev/null -b "${jar[$who]}" -H "X-WP-Nonce: $nonce" -w '%{http_code}' "$site/?rest_route=$path")"
		done
		echo "$line"
	done
}

# 2.0 must answer every probe as 1.8 did, except an unknown route: 1.x let it through to WordPress (404),
# 2.0 denies it to anyone whose role doesn't allow everything (fail-closed). same_as_18 BEFORE AFTER ACME_LINE
same_as_18() { diff <(grep -v '^/acme/' "$1") <(grep -v '^/acme/' "$2") && grep -qxF "$3" "$2"; }
no_php_errors() { ! grep -q "PHP \(Fatal\|Parse\|Warning\|Notice\|Deprecated\)" "$TMP/debug.log" 2> /dev/null; } # Auto-updates log their progress there too.

# --- Building a 1.8 site -------------------------------------------------------------------------------

# Per site, in the order they're built: URL, a name for the output, and the unknown route's line after 2.0.
SITES=()
NAMES=()
ACME=()

# build MODE: a fresh single site or two-site network with 1.8 and its rules, a database snapshot in
# $TMP/site-18.sql, and the baseline probes.
build() {
	local mode=$1 i
	cleanup 2> /dev/null
	sql "CREATE DATABASE $DB" || exit 1
	mkdir -p "$P"
	tw core download --version="$WP_VERSION" --quiet || exit 1
	tw config create --dbname="$DB" --dbuser=root --dbpass=root --dbhost=db --quiet --extra-php <<- PHP
		define( 'WP_DEBUG', true );
		define( 'WP_DEBUG_LOG', '$TMP/debug.log' );
		define( 'WP_DEBUG_DISPLAY', false );
	PHP
	local install=( --url="$URL" --title='Upgrade test' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet )
	SITES=( "$URL" )
	ACME=( 'anon:401 sub:403 con:404 ed:404' )
	if [ "$mode" = single ]; then
		tw core install "${install[@]}" || exit 1
		NAMES=( "single site" )
		MULTI=
		ACTIVE=
		tw plugin install "$TMP/disable-json-api-1.8.zip" --activate --quiet || exit 1
	else
		tw core multisite-install "${install[@]}" --base=/dra-upgrade-test/ || exit 1
		tw site create --slug=site2 --title='Site 2' --quiet
		MULTI=1
		# The ddev site's web server has no multisite rewrites, so site 2's front end and admin get files
		# of their own that hand the request to WordPress with site 2's path intact.
		mkdir -p "$P/site2"
		echo '<?php require dirname( __DIR__ ) . "/index.php";' > "$P/site2/index.php"
		ln -s ../wp-admin "$P/site2/wp-admin"
		if [ "$mode" = network ]; then
			SITES+=( "$URL/site2" )
			ACME+=( 'anon:401 sub:404 con:404 ed:403' )
			NAMES=( "network site 1" "network site 2" )
			ACTIVE=--network
			tw plugin install "$TMP/disable-json-api-1.8.zip" --activate-network --quiet || exit 1
		else
			# Active on site 2 only; site 1 never runs it.
			SITES=( "$URL/site2" )
			ACME=( 'anon:401 sub:404 con:404 ed:403' )
			NAMES=( "site 2" )
			ACTIVE="--url=$URL/site2/"
			tw plugin install "$TMP/disable-json-api-1.8.zip" --quiet || exit 1
			tw plugin activate disable-json-api "$ACTIVE" --quiet || exit 1
		fi
	fi
	# Logins dra + sub/con/ed: multisite only accepts lowercase letters and digits, at least 4 of them.
	for who in sub:subscriber con:contributor ed:editor; do
		tw user create "dra${who%%:*}" "dra${who%%:*}@example.test" --role="${who#*:}" --porcelain > /dev/null || exit 1
	done

	ADMIN=$(cookies admin)
	if [ "$mode" != site ]; then
		save18 "$URL" none 0 '/wp/v2/posts' '/wp/v2/posts/(?P<id>[\d]+)' '/wp/v2/pages' '/oembed/1.0/embed' '/wp/v2/categories' '/wp/v2/tags'
		save18 "$URL" subscriber 0 '/wp/v2/posts' '/wp/v2/users/me'
		save18 "$URL" editor 1 '/wp/v2/posts'
	fi
	if [ -n "$MULTI" ]; then
		# Different rules on site 2: the subscriber role unmanaged, the editor managed.
		for who in sub:subscriber con:contributor ed:editor; do
			tw user set-role "dra${who%%:*}" "${who#*:}" --url="$URL/site2" > /dev/null
		done
		save18 "$URL/site2" none 0 '/wp/v2/posts'
		save18 "$URL/site2" editor 0 '/wp/v2/posts' '/wp/v2/pages'
	fi
	tw plugin activate akismet ${MULTI:+--network} --quiet # Its routes arrive after the rules were saved, so 1.8 never listed them.

	OPTIONS_18=()
	for i in "${!SITES[@]}"; do
		check "${NAMES[$i]}: 1.8 rules saved through its settings page" tw option get disable_rest_api_options --url="${SITES[$i]}"
		OPTIONS_18+=( "$(tw option get disable_rest_api_options --format=json --url="${SITES[$i]}" | md5sum)" )
		probe "${SITES[$i]}" > "$TMP/probe-18-$i.txt"
	done
	if [ "$mode" = network ]; then
		check "network: the two sites' 1.8 rules differ" [ "${OPTIONS_18[0]}" != "${OPTIONS_18[1]}" ]
	fi

	mkdir -p "$P/pkg" "$P/wp-content/mu-plugins"
	cp "$TMP/pkg/disable-json-api.zip" "$P/pkg/"
	cat > "$P/wp-content/mu-plugins/fake-update.php" <<- PHP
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
	tw db export "$TMP/site-18.sql" --quiet
}

# Back to the 1.8 snapshot: database and plugin files.
restore_18() {
	tw db import "$TMP/site-18.sql" --quiet
	tw plugin install "$TMP/disable-json-api-1.8.zip" --force --quiet
}

# --- The two update paths, and the checks after them ---------------------------------------------------

update_now() {
	local admin="$URL/wp-admin" link iframe
	[ -n "$MULTI" ] && admin="$URL/wp-admin/network" # On a network, plugins are only updated there.
	rm -f "$TMP/debug.log"
	link=$(curl -s -b "$ADMIN" "$admin/plugins.php" | grep -o 'href="[^"]*action=upgrade-plugin[^"]*"' | head -1 | cut -d'"' -f2)
	check "$1, update now: offered on the Plugins page" [ -n "$link" ]
	curl -s -b "$ADMIN" -o "$TMP/update.html" "$(absolute "$admin" "$link")"
	# The update page reactivates the plugin in an iframe, as a browser would load it. When it's active on
	# a subsite only, WordPress never deactivated it, so there's nothing to reactivate.
	iframe=$(grep -o 'src="[^"]*action=activate-plugin[^"]*"' "$TMP/update.html" | cut -d'"' -f2)
	if [ "$1" = site ]; then
		check "$1, update now: no reactivation needed" [ -z "$iframe" ]
	else
		check "$1, update now: WordPress offers to reactivate it" [ -n "$iframe" ]
	fi
	[ -n "$iframe" ] && curl -s -b "$ADMIN" -o /dev/null "$(absolute "$admin" "$iframe")"
}

# Plugins › Add New › Upload Plugin with the release zip, then "Replace current with uploaded", as an admin
# installing a GitHub release does. WordPress swaps the files without deactivating the plugin.
upload() {
	local admin="$URL/wp-admin" nonce link
	[ -n "$MULTI" ] && admin="$URL/wp-admin/network"
	rm -f "$TMP/debug.log"
	sleep 3 # Lets PHP's opcache notice that 1.8's files were just put back.
	ADMIN=$(cookies admin) # restore_18's database import dropped the old login session.
	nonce=$(curl -s -b "$ADMIN" "$admin/plugin-install.php?tab=upload" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | cut -d'"' -f4)
	curl -s -b "$ADMIN" -o "$TMP/upload.html" -F "_wpnonce=$nonce" -F "pluginzip=@$TMP/pkg/disable-json-api.zip" "$admin/update.php?action=upload-plugin"
	link=$(grep -o 'href="[^"]*overwrite=update-plugin[^"]*"' "$TMP/upload.html" | head -1 | cut -d'"' -f2)
	check "$1, upload: WordPress offers to replace 1.8 with it" [ -n "$link" ]
	curl -s -b "$ADMIN" -o "$TMP/upload.html" "$(absolute "$admin" "$link")"
	check "$1, upload: WordPress reports it updated" grep -q 'Plugin updated successfully' "$TMP/upload.html"
	check "$1, upload: one copy of the plugin, not a second beside 1.8" [ "$(find "$P/wp-content/plugins" -maxdepth 1 -name 'disable-json-api*' | wc -l)" = 1 ]
}

auto_update() {
	tw option update dra_test_auto_update 1 --quiet
	tw option delete auto_updater.lock --quiet 2> /dev/null
	tw cron event delete wp_maybe_auto_update --quiet 2> /dev/null
	tw cron event schedule wp_maybe_auto_update now --quiet
	rm -f "$TMP/debug.log"
	sleep 3 # Lets PHP's opcache notice that 1.8's files were just replaced.
	curl -s -o /dev/null --max-time 120 "$URL/wp-cron.php?doing_wp_cron=$(date +%s)"
	for _ in $(seq 30); do
		# The new files land before the updater finishes; the site answers 503 until .maintenance goes.
		[ "$(tw plugin get disable-json-api --field=version)" = "$NEW_VERSION" ] && [ ! -e "$P/.maintenance" ] && break
		sleep 2
	done
}

after_upgrade() {
	local how=$1 i name site
	check "$how: $NEW_VERSION installed" [ "$(tw plugin get disable-json-api --field=version)" = "$NEW_VERSION" ]
	# shellcheck disable=SC2086 # $ACTIVE is empty or one flag.
	check "$how: still active" tw plugin is-active disable-json-api $ACTIVE
	if [ "$mode" = site ]; then
		check "$how: still not network-active" bash -c "! wp --path='$P' plugin is-active disable-json-api --network"
		check "$how, site 1: plugin still off there (user endpoints open)" [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/?rest_route=/wp/v2/users")" = 200 ]
		check "$how, site 1: no 2.0 rules written there" bash -c "! wp --path='$P' option get disable_rest_api_rules --url='$URL'"
	fi
	ADMIN=$(cookies admin)
	for i in "${!SITES[@]}"; do
		site=${SITES[$i]}
		name="$how, ${NAMES[$i]}"
		check "$name: 1.x option left untouched" [ "$(tw option get disable_rest_api_options --format=json --url="$site" | md5sum)" = "${OPTIONS_18[$i]}" ]
		probe "$site" > "$TMP/probe-$i.txt"
		check "$name: every request answered as 1.8 did, except an unknown route" same_as_18 "$TMP/probe-18-$i.txt" "$TMP/probe-$i.txt" "/acme/v1/x ${ACME[$i]}"
		same_as_18 "$TMP/probe-18-$i.txt" "$TMP/probe-$i.txt" "/acme/v1/x ${ACME[$i]}" > /dev/null 2>&1 || diff "$TMP/probe-18-$i.txt" "$TMP/probe-$i.txt" | sed 's/^/      /'
		check "$name: 2.0 rules written on the first request" tw option get disable_rest_api_rules --url="$site"
		curl -s -b "$ADMIN" -o "$TMP/dashboard.html" "$site/wp-admin/index.php"
		check "$name: upgrade notice on the Dashboard" grep -q 'Disable REST API 2.0' "$TMP/dashboard.html"
		check "$name: ...which reads the full endpoint list in the background" grep -q 'js/routes.js' "$TMP/dashboard.html"
		refresh_routes "$site" > "$TMP/routes.json"
		check "$name: the REST index stores the endpoint list for an admin" jq -e '.routes > 0' "$TMP/routes.json"
		curl -s -b "$ADMIN" -o "$TMP/changed.html" "$site/wp-admin/options-general.php?page=disable_rest_api_settings&tab=changed"
		check "$name: What changed lists the routes 1.8 never saw (Akismet)" grep -qi akismet "$TMP/changed.html"
	done
	check "$how: no PHP errors, warnings or notices" no_php_errors
	no_php_errors || grep "PHP " "$TMP/debug.log" | sed "s/^/      /"
}

# What changed's Allow all for logged-out visitors, on one site: allow_all NAME SITE_URL
allow_all() {
	local name="$1, Allow all" site=$2 page form fields args=() revisions redirect
	anon_akismet() { curl -s "$site/?rest_route=/akismet/v1/stats" | jq -r .code; }
	check "$name: Akismet blocked for logged-out visitors before" [ "$(anon_akismet)" = rest_cannot_access ]
	page=$(curl -s -b "$ADMIN" "$site/wp-admin/options-general.php?page=disable_rest_api_settings&tab=changed")
	form=$(grep -o '<form [^>]*class="dra-inline">\(<input [^>]*>\)*<button[^>]*>[^<]*' <<< "$page" | grep 'name="do" value="allow_all"' | grep 'name="who" value="~logged-out"' | head -1)
	check "$name: the button is there for logged-out visitors" [ -n "$form" ]
	fields=$(grep -o '<input type="hidden" name="[^"]*" value="[^"]*"' <<< "$form" | sed 's/.*name="\([^"]*\)" value="\([^"]*\)"/\1=\2/')
	while IFS= read -r field; do [ -n "$field" ] && args+=( --data-urlencode "$field" ); done <<< "$fields"
	revisions=$(tw option get disable_rest_api_rules_revisions --format=json --url="$site" 2> /dev/null | jq length)
	redirect=$(curl -s -b "$ADMIN" "${args[@]}" -o /dev/null -w '%{redirect_url}' "$site/wp-admin/admin-post.php")
	check "$name: confirms it" grep -q 'changed-allowed-all' <<< "$redirect"
	check "$name: Akismet reaches logged-out visitors" [ "$(anon_akismet)" != rest_cannot_access ]
	check "$name: saved as one new History version" [ "$(tw option get disable_rest_api_rules_revisions --format=json --url="$site" | jq length)" = "$(( ${revisions:-0} + 1 ))" ]
	curl -s -b "$ADMIN" -o "$TMP/changed.html" "$site/wp-admin/options-general.php?page=disable_rest_api_settings&tab=changed"
	check "$name: logged-out visitors no longer on What changed" bash -c "! grep -q 'name=\"who\" value=\"~logged-out\"' '$TMP/changed.html'"
}

# --- Deleting the plugin -------------------------------------------------------------------------------

# Everything the plugin may have stored, on every site: options (and transients) with our prefix or 1.x's,
# telemetry's cron event, and user meta, which a network shares. Searched by name rather than taken from
# uninstall.php's list, so a new option that list forgot shows up here.
leftovers() {
	local table
	for table in $(mysql -uroot -proot -h db -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$DB' AND table_name LIKE '%\_options'"); do
		mysql -uroot -proot -h db -N -e "SELECT '$table', option_name FROM $DB.$table WHERE option_name LIKE '%disable\_rest\_api%' OR option_name = 'DRA_route_whitelist' OR ( option_name = 'cron' AND option_value LIKE '%disable\_rest\_api%' )"
	done
	mysql -uroot -proot -h db -N -e "SELECT 'usermeta', meta_key FROM $DB.wp_usermeta WHERE meta_key LIKE 'disable\_rest\_api%'"
}

# Deletes the plugin the way an admin does, from the (Network Admin) Plugins page: Deactivate, then Delete.
delete_plugin() {
	local admin="$URL/wp-admin" page link nonce site
	[ -n "$MULTI" ] && admin="$URL/wp-admin/network"
	# What a site in use also has: a pending import, a dismissed notice, telemetry's scheduled send.
	for site in "${SITES[@]}"; do
		tw eval 'set_transient( "disable_rest_api_import_1", "x", 600 ); update_user_meta( 1, "disable_rest_api_dismissed_notices", array( "x" => 1 ) ); wp_schedule_event( time() + HOUR_IN_SECONDS, "daily", "disable_rest_api_telemetry_send" );' --url="$site/"
	done
	leftovers > "$TMP/leftovers-before.txt"
	check "$1, delete: there's data to delete first" [ -s "$TMP/leftovers-before.txt" ]

	if [ "$1" = site ]; then
		tw plugin deactivate disable-json-api "$ACTIVE" --quiet # Network Admin can't deactivate it on one site.
	else
		page=$(curl -s -b "$ADMIN" "$admin/plugins.php")
		link=$(grep -o 'href="[^"]*action=deactivate[^"]*plugin=disable-json-api[^"]*"' <<< "$page" | head -1 | cut -d'"' -f2)
		curl -s -b "$ADMIN" -o /dev/null "$(absolute "$admin" "$link")"
	fi
	page=$(curl -s -b "$ADMIN" "$admin/plugins.php")
	nonce=$(grep -o '"ajax_nonce":"[^"]*"' <<< "$page" | head -1 | cut -d'"' -f4)
	curl -s -b "$ADMIN" -o "$TMP/delete.json" "$URL/wp-admin/admin-ajax.php" --data-urlencode action=delete-plugin \
		--data-urlencode "_ajax_nonce=$nonce" --data-urlencode "plugin=$PLUGIN" --data-urlencode slug=disable-json-api
	check "$1, delete: WordPress reports it deleted" jq -e '.success' "$TMP/delete.json"
	check "$1, delete: the plugin's files are gone" [ ! -e "$P/wp-content/plugins/disable-json-api" ]
	leftovers > "$TMP/leftovers.txt"
	check "$1, delete: nothing left behind on any site" [ ! -s "$TMP/leftovers.txt" ]
	sed 's/^/      /' "$TMP/leftovers.txt"
}

# --- Run -----------------------------------------------------------------------------------------------

# Modes: single (a single site), network (a network with 1.8 network-activated), site (a network with
# 1.8 active on site 2 only).
for mode in single network site; do
	echo "== $mode: WordPress $WP_VERSION with 1.8, upgrading to $NEW_VERSION"
	build "$mode"
	update_now "$mode"
	after_upgrade "$mode, update now"
	restore_18
	upload "$mode"
	after_upgrade "$mode, upload"
	restore_18
	auto_update
	after_upgrade "$mode, auto-update"
	allow_all "${NAMES[-1]}" "${SITES[-1]}"
	delete_plugin "$mode"
done

[ "$failed" = 0 ] && echo "All checks passed." || echo "Some checks failed."
exit "$failed"
