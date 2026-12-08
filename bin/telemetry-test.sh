#!/usr/bin/env bash
# Telemetry end to end, against the real server (telemetry.binarytemplar.com): opting in through the
# Telemetry tab sends a report at once, the weekly cron sends another, Stop sharing deletes the install ID,
# opting in again gets a new one, and DISABLE_REST_API_TELEMETRY = false turns sharing off for good.
# Runs on a single site and on site 2 of a two-site network (the plugin network-activated).
# Run inside ddev, before a release (not on every push: each run adds test reports to the real data):
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/telemetry-test.sh
#
# The plugin sends without waiting for an answer. A must-use plugin makes just these requests wait, and logs
# each one with the server's status code, so the test sees what left the site and that the server took it.
# It builds a throwaway site at /dra-telemetry-test (database dra_telemetry_test) with this working tree,
# and deletes it on exit, even after a failure. The ddev site itself isn't touched.

set -u
cd "$(dirname "$0")/.." || exit 1

[ "${IS_DDEV_PROJECT:-}" = "true" ] || { echo "Run this inside ddev: it creates a database."; exit 1; }

P=/var/www/html/dra-telemetry-test
DB=dra_telemetry_test
URL="$(wp option get home)/dra-telemetry-test"
HOST=$(sed 's|https\?://||; s|/.*||' <<< "$URL")
WP_VERSION=$(wp core version | sed -E 's/-[0-9]+$//') # a nightly build (7.2-RC5-65922) can't be downloaded; its release (7.2-RC5) can
NEW_VERSION=$(sed -n 's/^ \* Version: *//p' disable-json-api.php)
failed=0
IDS=()

sql() { mysql -uroot -proot -h db -e "$1"; }
tw() { wp --path="$P" "$@"; }
cleanup() {
	sql "DROP DATABASE IF EXISTS $DB"
	rm -rf "$P"
}
trap 'cleanup; rm -rf "$TMP"' EXIT
cleanup 2> /dev/null # Leftovers from a run that was killed.
TMP=$(mktemp -d)
chmod 777 "$TMP" # The web server writes the request log here.
LOG="$TMP/requests.log"

check() {
	local name=$1; shift
	if "$@" > /dev/null 2>&1; then
		echo "ok    $name"
	else
		echo "FAIL  $name"
		failed=1
	fi
}

# The throwaway site: build MODE (single or network). Sets SITE, the site the test uses.
build() {
	cleanup 2> /dev/null
	sql "CREATE DATABASE $DB" || exit 1
	mkdir -p "$P"
	tw core download --version="$WP_VERSION" --quiet || exit 1
	tw config create --dbname="$DB" --dbuser=root --dbpass=root --dbhost=db --quiet || exit 1
	local install=( --url="$URL" --title='Telemetry test' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet )
	if [ "$1" = network ]; then
		tw core multisite-install "${install[@]}" --base=/dra-telemetry-test/ || exit 1
		tw site create --slug=site2 --title='Site 2' --quiet
		# The ddev site's web server has no multisite rewrites: site 2 gets files that hand its requests on.
		mkdir -p "$P/site2"
		echo '<?php require dirname( __DIR__ ) . "/index.php";' > "$P/site2/index.php"
		ln -s ../wp-admin "$P/site2/wp-admin"
		SITE="$URL/site2"
		TABLE=wp_2_
	else
		tw core install "${install[@]}" || exit 1
		SITE=$URL
		TABLE=wp_
	fi
	rsync -a --exclude-from=.distignore ./ "$P/wp-content/plugins/disable-json-api/"
	if [ "$1" = network ]; then
		tw plugin activate disable-json-api --network --quiet || exit 1
	else
		tw plugin activate disable-json-api --quiet || exit 1
	fi
	mkdir -p "$P/wp-content/mu-plugins"
	cat > "$P/wp-content/mu-plugins/telemetry-log.php" <<- PHP
		<?php
		/* Plugin Name: Logs telemetry requests (bin/telemetry-test.sh) */
		\$dra_endpoint = function () { return BinaryTemplar\DisableRestApi\Telemetry::ENDPOINT; };
		add_filter( 'http_request_args', function ( \$args, \$url ) use ( \$dra_endpoint ) {
			if ( \$url === \$dra_endpoint() ) {
				\$args['blocking'] = true; // Only so the server's answer can be logged.
			}
			return \$args;
		}, 10, 2 );
		add_action( 'http_api_debug', function ( \$response, \$context, \$class, \$args, \$url ) use ( \$dra_endpoint ) {
			if ( \$url !== \$dra_endpoint() ) {
				return;
			}
			\$entry = array(
				'status'     => is_wp_error( \$response ) ? \$response->get_error_message() : wp_remote_retrieve_response_code( \$response ),
				'user_agent' => \$args['user-agent'],
				'headers'    => \$args['headers'],
				'body'       => json_decode( \$args['body'], true ),
			);
			error_log( wp_json_encode( \$entry ) . "\n", 3, '$LOG' );
		}, 10, 5 );
	PHP
	rm -f "$LOG"
	ADMIN=$(tw eval '$e = time() + HOUR_IN_SECONDS; echo LOGGED_IN_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "logged_in" ) ) . "; " . SECURE_AUTH_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "secure_auth" ) );')
}

sent() { [ -f "$LOG" ] && wc -l < "$LOG" || echo 0; }
last() { tail -n 1 "$LOG" | jq -e "$1"; }
stored() { tw option get disable_rest_api_telemetry --format=json --url="$SITE/" 2> /dev/null | jq -e "$@"; }
# The stored choice and the cron list straight from the database. WP-CLI loads WordPress, which runs the
# plugin's own kill-switch check on init, so it can't tell whether a page load did the work.
raw() { mysql -uroot -proot -h db -N -e "SELECT option_value FROM $DB.${TABLE}options WHERE option_name = '$1'"; }
raw_has_id() { raw disable_rest_api_telemetry | grep -q install_id; }
raw_no_id() { ! raw_has_id; }
raw_unscheduled() { ! raw cron | grep -q disable_rest_api_telemetry_send; }
scheduled() { tw cron event list --fields=hook --format=csv --url="${1:-$SITE}/" | grep -qx disable_rest_api_telemetry_send; }
not_scheduled() { ! scheduled "$@"; }
not_stored_on() { ! tw option get disable_rest_api_telemetry --url="$1/" > /dev/null 2>&1; }

# Presses a button on the Telemetry tab: choose CHOICE (share, stop). Keeps the form's nonce in NONCE.
choose() {
	local form
	form=$(curl -s -b "$ADMIN" "$SITE/wp-admin/options-general.php?page=disable_rest_api_settings&tab=telemetry" | tr '\n' ' ' | grep -o '<form class="dra-buttons"[^<]*\(<[^/][^>]*>\|</[^f][^>]*>\|[^<]\)*</form>' | grep "value=\"$1\"" | head -1)
	NONCE=$(grep -o 'name="_wpnonce" value="[^"]*"' <<< "$form" | cut -d'"' -f4)
	[ -n "$NONCE" ] || return 1
	post "$1"
}
post() { curl -s -b "$ADMIN" -o /dev/null --data-urlencode action=disable_rest_api_telemetry --data-urlencode "_wpnonce=$NONCE" --data-urlencode "choice=$1" "$SITE/wp-admin/admin-post.php"; }

run() {
	local mode=$1 multisite=false n id
	[ "$mode" = network ] && multisite=true
	echo "== $mode: WordPress $WP_VERSION, Disable REST API $NEW_VERSION"
	build "$mode"

	check "$mode: nothing sent before anyone chooses" [ "$(sent)" = 0 ]
	check "$mode: nothing scheduled before anyone chooses" not_scheduled

	check "$mode: Share usage data button is there" choose share
	check "$mode: opting in sends a report at once" [ "$(sent)" = 1 ]
	id=$(stored -r '.install_id')
	IDS+=( "$id" )
	check "$mode: the server accepted it (204)" last '.status == 204'
	check "$mode: report fields and types" last ".body.schema == 1 and .body.plugin_version == \"$NEW_VERSION\" and .body.wp_version == \"$WP_VERSION\" and (.body.php_version | test(\"^[0-9]+\\\\.[0-9]+\$\")) and .body.multisite == $multisite and (.body.rules.schema | type == \"number\")"
	check "$mode: the report carries the stored install ID" last ".body.install_id == \"$id\""
	check "$mode: the rules leave out when the site migrated or installed" last '.body.rules | has("migration") or has("installed") | not'
	check "$mode: no site address anywhere in what was sent" bash -c "! tail -n 1 '$LOG' | grep -qiF '$HOST'"
	check "$mode: own User-Agent" last ".user_agent == \"DisableRestApi/$NEW_VERSION\""
	check "$mode: weekly send scheduled" scheduled

	tw cron event run disable_rest_api_telemetry_send --url="$SITE/" > /dev/null
	check "$mode: the weekly send sends another" [ "$(sent)" = 2 ]
	check "$mode: ...with the same install ID, accepted" last ".status == 204 and .body.install_id == \"$id\""

	if [ "$mode" = network ]; then
		check "network: site 1 hasn't been opted in" not_stored_on "$URL"
		check "network: nothing scheduled on site 1" not_scheduled "$URL"
	fi

	n=$(sent)
	check "$mode: Stop sharing button is there" choose stop
	check "$mode: Stop sharing deletes the install ID" stored '. == {"state": "no"}'
	check "$mode: ...and the weekly send" not_scheduled
	check "$mode: ...and sends nothing" [ "$(sent)" = "$n" ]

	choose share
	IDS+=( "$(stored -r '.install_id')" )
	check "$mode: opting in again gets a new install ID" [ "${IDS[-1]}" != "$id" ]
	check "$mode: ...and sends a report with it, accepted" last ".status == 204 and .body.install_id == \"${IDS[-1]}\""

	# The kill switch, set while sharing: the next page load turns sharing off like Stop sharing.
	tw config set DISABLE_REST_API_TELEMETRY false --raw --type=constant --quiet
	sleep 3 # Lets PHP's opcache notice that wp-config.php changed.
	n=$(sent)
	check "kill switch ($mode): install ID still stored before any page load" raw_has_id
	curl -s -o /dev/null "$SITE/"
	check "kill switch ($mode): install ID deleted on the next page load" raw_no_id
	check "kill switch ($mode): weekly send unscheduled" raw_unscheduled
	curl -s -b "$ADMIN" -o "$TMP/tab.html" "$SITE/wp-admin/options-general.php?page=disable_rest_api_settings&tab=telemetry"
	check "kill switch ($mode): the tab says why" grep -q 'turned off by this site' "$TMP/tab.html"
	check "kill switch ($mode): ...and has no Share button" bash -c "! grep -q 'value=\"share\"' '$TMP/tab.html'"
	post share # With the nonce from the last real Share press, still valid: as if the button were there.
	check "kill switch ($mode): a Share request anyway changes nothing" stored '. == {"state": "no"}'
	check "kill switch ($mode): nothing sent" [ "$(sent)" = "$n" ]
}

run single
run network

echo "Test reports sent to the real server (install IDs): ${IDS[*]}"
[ "$failed" = 0 ] && echo "All checks passed." || echo "Some checks failed."
exit "$failed"
