#!/usr/bin/env bash
# Real-request checks against the ddev site: what the PHPUnit suite can't do, because it never sends an
# HTTP request (no REST_REQUEST, no cookies or application passwords, no real batch or _embed).
# Run inside ddev, after the matrix passes:
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/smoke-test.sh
#
# It changes the site while it runs (rules, test users, a test post, a must-use plugin) and puts it all
# back on exit, even after a failure: every disable_rest_api_* option is restored exactly as it was.
#
# Then it runs the same checks on multisite: site 2 of a throwaway two-site network at /dra-smoke-network
# (database dra_smoke_network) with this working tree (minus .distignore) network-activated, plus checks
# of its own. The network is deleted on exit, even after a failure.

set -u
cd "$(dirname "$0")/.." || exit 1

[ "${IS_DDEV_PROJECT:-}" = "true" ] || { echo "Run this inside ddev: it changes the site's database."; exit 1; }
command -v jq > /dev/null || { echo "jq is missing."; exit 1; }

# --- The two runs: this script calls itself once per site ----------------------------------------------

NET=/var/www/html/dra-smoke-network
NET_DB=dra_smoke_network

if [ -z "${SMOKE_RUN:-}" ]; then
	net_cleanup() {
		mysql -uroot -proot -h db -e "DROP DATABASE IF EXISTS $NET_DB"
		rm -rf "$NET"
	}
	trap net_cleanup EXIT
	net_cleanup 2> /dev/null # Leftovers from a run that was killed.
	status=0

	echo "== Single site: the ddev site"
	SMOKE_RUN=single "$0" || status=1

	NET_URL="$(wp option get home)/dra-smoke-network"
	nw() { wp --path="$NET" "$@"; }
	mysql -uroot -proot -h db -e "CREATE DATABASE $NET_DB" || exit 1
	mkdir -p "$NET"
	nw core download --version="$(wp core version | sed -E 's/-[0-9]+$//')" --quiet || exit 1
	nw config create --dbname="$NET_DB" --dbuser=root --dbpass=root --dbhost=db --quiet || exit 1
	nw core multisite-install --url="$NET_URL" --base=/dra-smoke-network/ --title='Smoke test network' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet || exit 1
	nw site create --slug=site2 --title='Site 2' --quiet
	nw eval 'remove_user_from_blog( 1, 2 );' # WordPress makes the creator site 2's administrator.
	# The ddev site's web server has no multisite rewrites, so site 2's front end and admin get files of
	# their own that hand the request to WordPress with site 2's path intact. Pretty permalinks can't
	# reach the network's sites either, so their REST requests use ?rest_route=.
	mkdir -p "$NET/site2"
	echo '<?php require dirname( __DIR__ ) . "/index.php";' > "$NET/site2/index.php"
	ln -s ../wp-admin "$NET/site2/wp-admin"
	rsync -a --exclude-from=.distignore ./ "$NET/wp-content/plugins/disable-json-api/"
	# net_pass LABEL SITE OTHER_SITE ACTIVATION: one run of the checks on a site of the network.
	net_pass() {
		echo "== Multisite: $1"
		SMOKE_RUN=network SMOKE_NETWORK="$NET" SMOKE_SITE="$2" SMOKE_OTHER="$3" SMOKE_ACTIVATION="$4" "$0" || status=1
	}
	nw plugin activate disable-json-api --network --quiet || exit 1
	net_pass "site 2, network-activated" "$NET_URL/site2" "$NET_URL" network
	net_pass "the main site, network-activated" "$NET_URL" "$NET_URL/site2" network
	nw plugin deactivate disable-json-api --network --quiet
	nw plugin activate disable-json-api --url="$NET_URL/site2/" --quiet || exit 1
	net_pass "site 2, activated on that site only" "$NET_URL/site2" "$NET_URL" site

	[ "$status" = 0 ] && echo "All checks passed." || echo "Some checks failed."
	exit "$status"
fi

if [ "$SMOKE_RUN" = network ]; then
	wp() { command wp --path="$SMOKE_NETWORK" --url="$SMOKE_SITE/" "$@"; }
	SITE=$SMOKE_SITE
	API=
else
	SITE=$(wp option get home)
	API="$SITE/wp-json"
fi
TMP=$(mktemp -d)
MU_DIR=$(wp eval 'echo WPMU_PLUGIN_DIR;')
MU_FILE="$MU_DIR/dra-smoke-test.php"
MU_DIR_EXISTED=$([ -d "$MU_DIR" ] && echo 1 || echo 0)
DENIED_FILE="$TMP/denied.log"
failed=0

# --- Backup and restore ------------------------------------------------------------------------------

mapfile -t OPTIONS < <(wp option list --search='disable_rest_api_*' --field=option_name)
for option in "${OPTIONS[@]}"; do
	wp option get "$option" --format=json > "$TMP/option-$option.json"
done

restore() {
	rm -f "$MU_FILE"
	[ "$MU_DIR_EXISTED" = 1 ] || rmdir "$MU_DIR" 2> /dev/null
	for option in $(wp option list --search='disable_rest_api_*' --field=option_name); do
		[ -f "$TMP/option-$option.json" ] || wp option delete "$option" > /dev/null
	done
	for option in "${OPTIONS[@]}"; do
		wp option update "$option" --format=json < "$TMP/option-$option.json" > /dev/null
	done
	for login in drasmokesub drasmokeed drasmokeadmin; do
		# Their posts go with them. On a network, deleted from the whole network, so the next site's run can
		# create them again.
		id=$(wp user get "$login" --field=ID 2> /dev/null) && wp user delete "$id" --yes ${SMOKE_NETWORK:+--network} > /dev/null
	done
	[ -n "${POST_ID:-}" ] && wp post delete "$POST_ID" --force > /dev/null 2>&1 # In case its author was never created.
	rm -rf "$TMP"
}
trap restore EXIT

# --- Fixtures ----------------------------------------------------------------------------------------

# Logins are lowercase letters only: multisite accepts nothing else.
user() { wp user create "$1" "$1@example.test" --role="$2" --porcelain; }
SUB_ID=$(user drasmokesub subscriber)
ED_ID=$(user drasmokeed editor)
ADMIN_ID=$(user drasmokeadmin administrator)
SUB_APP="drasmokesub:$(wp user application-password create "$SUB_ID" smoke --porcelain)"
ADMIN_APP="drasmokeadmin:$(wp user application-password create "$ADMIN_ID" smoke --porcelain)"
POST_ID=$(wp post create --post_title='Smoke test' --post_status=publish --post_author="$ADMIN_ID" --porcelain)

# A browser's login cookies for a user, as a curl -b string.
cookies() {
	wp eval "\$e = time() + HOUR_IN_SECONDS; echo LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $1, \$e, 'logged_in' ) ) . '; ' . SECURE_AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $1, \$e, 'secure_auth' ) );"
}
SUB_COOKIES=$(cookies "$SUB_ID")
ED_COOKIES=$(cookies "$ED_ID")
ADMIN_COOKIES=$(cookies "$ADMIN_ID")
nonce() { curl -s -b "$1" "$SITE/wp-admin/admin-ajax.php?action=rest-nonce"; }

mkdir -p "$MU_DIR"
cat > "$MU_FILE" << EOF
<?php
/*
 * Plugin Name: DRA smoke test
 * Description: Temporary, added by bin/smoke-test.sh. Delete it if it's still here.
 */
add_filter( 'dra_allow_rest_api', function () { return isset( \$_SERVER['HTTP_X_LEGACY'] ); } );
add_filter( 'disable_rest_api_bypass', function ( \$bypass, \$request ) {
	return \$bypass || ( isset( \$_SERVER['HTTP_X_BYPASS'] ) && '/wp/v2/users' === \$request->get_route() );
}, 10, 2 );
add_filter( 'disable_rest_api_error_message', function ( \$message ) {
	return isset( \$_SERVER['HTTP_X_MSG'] ) ? 'Custom: ' . \$message : \$message;
} );
add_action( 'disable_rest_api_denied', function ( \$request, \$error ) {
	error_log( \$request->get_route() . ' ' . \$error->get_error_code() . "\n", 3, '$DENIED_FILE' );
}, 10, 2 );
EOF

# --- Helpers -----------------------------------------------------------------------------------------

# Stores the rules from a PHP expression, e.g. rules 'Settings::defaults()'.
rules() {
	wp eval "use BinaryTemplar\\DisableRestApi\\Settings; \$s = $1; update_option( Settings::OPTION, \$s );"
}

# Sends a request: req [curl options...] METHOD PATH [JSON body]. Sets $STATUS and $BODY.
req() {
	local opts=()
	while [ "${1#-}" != "$1" ]; do opts+=( "$1" "$2" ); shift 2; done
	local out
	local url="$API$2"
	[ -z "$API" ] && url="$SITE/?rest_route=${2/\?/\&}" # \& because bash 5.2 reads a bare & as "the match".
	out=$(curl -s -X "$1" "${opts[@]}" -H 'Content-Type: application/json' ${3:+-d "$3"} -w '\n%{http_code}' "$url")
	STATUS=$(tail -n 1 <<< "$out")
	BODY=$(sed '$d' <<< "$out")
}

# check NAME CONDITION...: prints ok or FAIL (with the last response), never stops.
check() {
	local name=$1; shift
	if "$@" > /dev/null 2>&1; then
		echo "ok    $name"
	else
		echo "FAIL  $name"
		echo "      last response: $STATUS $(head -c 300 <<< "$BODY")"
		failed=1
	fi
}
status() { [ "$STATUS" = "$1" ]; }
json() { jq -e "$1" <<< "$BODY"; } # Also fails when the body isn't JSON, e.g. a PHP notice printed into it.
ours() { status "$1" && json '.code == "rest_cannot_access" and (.message | startswith("DRA: "))'; }

# --- Checks ------------------------------------------------------------------------------------------

wp eval '$p = (array) get_option( "disable_rest_api_preferences" ); $p["denied_log"] = "normal"; update_option( "disable_rest_api_preferences", $p );'
wp option delete disable_rest_api_denied_log > /dev/null 2>&1

# Logged-out visitors get the posts; the subscriber role is managed and gets posts only.
rules 'array( "schema" => Settings::SCHEMA,
	"logged_out" => array( "default" => false, "routes" => array( "/wp/v2/posts" => true, "/wp/v2/posts/(?P<id>[\\d]+)" => true ) ),
	"roles" => array( "subscriber" => array( "default" => false, "routes" => array( "/wp/v2/posts" => true ) ) ) )'

req GET /wp/v2/posts;                       check "logged out: allowed route 200" status 200
req GET /wp/v2/users;                       check "logged out: blocked route 401 rest_cannot_access" ours 401
req GET "/wp/v2/posts/$POST_ID?_embed";     check "_embed: author blocked inside an allowed request" json '[._embedded.author[] | .code == "rest_cannot_access"] | length > 0 and all'
# A route nothing else here is denied (the _embed above hits comments and terms): the "normal" log
# level throttles repeats of an entry, `inside` included.
req POST /batch/v1 '{"requests":[{"method":"POST","path":"/wp/v2/posts","body":{"title":"x"}},{"method":"POST","path":"/wp/v2/pages","body":{"title":"x"}}]}'
check "batch: each item judged on its own" json '.responses[0].body.code != "rest_cannot_access" and .responses[1].body.code == "rest_cannot_access"'
req GET /acme-payroll/v1/employees;         check "unknown path: same 401, not 404" ours 401
req GET /;                                  check "index: blocked for a managed default" ours 401

req -u "$SUB_APP" GET /wp/v2/posts;         check "subscriber (app password): allowed 200" status 200
req -u "$SUB_APP" GET /wp/v2/users/me;      check "subscriber (app password): blocked 403" ours 403
req -b "$SUB_COOKIES" GET /wp/v2/users/me;  check "cookie without nonce: judged logged out (401)" ours 401
req -b "$SUB_COOKIES" -H "X-WP-Nonce: $(nonce "$SUB_COOKIES")" GET /wp/v2/users/me
check "cookie with nonce: judged as subscriber (403)" ours 403
req -u "$ADMIN_APP" GET /wp/v2/users;       check "administrator: never blocked" status 200
req -u "$ADMIN_APP" GET /;                  check "administrator: index too" status 200

LOG=$(wp option get disable_rest_api_denied_log --format=json 2> /dev/null || echo '{}')
log() { jq -e "$1" <<< "$LOG"; }
check "denied log: _embed entry names its request" log '[.[] | select(.route == "/wp/v2/users/(?P<id>[\\d]+)" and .inside != null)] | length > 0'
check "denied log: batch entry names /batch/v1" log '[.[] | select(.route == "/wp/v2/pages" and .inside == "/batch/v1")] | length == 1'
check "denied log: signed-in entry has the role" log '[.[] | select(.roles == ["subscriber"])] | length > 0'
check "denied log: the index isn't logged" log '[.[] | select(.route == "/")] | length == 0'

# Hooks, through the must-use plugin.
req GET /wp/v2/users;                       check "hooks: blocked without them" ours 401
req -H 'X-Legacy: 1' GET /wp/v2/users;      check "dra_allow_rest_api: lets the request through" status 200
check "dra_allow_rest_api: no deprecation printed into the JSON" json 'type == "array"'
req -H 'X-Bypass: 1' GET /wp/v2/users;      check "disable_rest_api_bypass: its route through" status 200
req -H 'X-Bypass: 1' GET /wp/v2/categories; check "disable_rest_api_bypass: other routes still blocked" ours 401
req -H 'X-Msg: 1' GET /wp/v2/categories;    check "disable_rest_api_error_message: changes the text" json '.message | startswith("Custom: DRA: ")'
check "disable_rest_api_denied: fires on denial" grep -q '^/wp/v2/categories rest_cannot_access$' "$DENIED_FILE"
curl -s -b "$ADMIN_COOKIES" -o "$TMP/settings.html" "$SITE/wp-admin/options-general.php?page=disable_rest_api_settings"
check "settings page: names what uses dra_allow_rest_api" grep -q 'Used by: DRA smoke test (must-use plugin)' "$TMP/settings.html"
rm -f "$MU_FILE"

# Internal dispatches during a normal page load aren't checked (internal dispatch policy).
rules 'array_merge( Settings::defaults(), array( "roles" => array( "editor" => array( "default" => false ) ) ) )'
curl -s -b "$ED_COOKIES" -o "$TMP/editor.html" "$SITE/wp-admin/post.php?post=$POST_ID&action=edit"
check "block editor: preloads for a managed editor with nothing allowed" grep -q 'createPreloadingMiddleware' "$TMP/editor.html"
check "block editor: no denial in the preloaded data" bash -c "! grep -q rest_cannot_access '$TMP/editor.html'"
req -b "$ED_COOKIES" -H "X-WP-Nonce: $(nonce "$ED_COOKIES")" GET '/wp/v2/types?context=view'
check "block editor: the same request over HTTP is blocked" ours 403

# The fresh-install defaults.
rules 'Settings::defaults()'
req GET /;                                  check "defaults: index allowed" status 200
req GET /wp/v2/users;                       check "defaults: user endpoints blocked" ours 401
req GET /wp/v2/categories;                  check "defaults: everything else allowed" status 200

# The endpoint list (Route_Catalog), stored when an admin's browser asks the REST index for it.
wp option delete disable_rest_api_routes > /dev/null 2>&1
stored_routes() { wp option get disable_rest_api_routes --format=json | jq -e '.routes["/wp/v2/posts"] == "wp/v2"'; }
req -u "$SUB_APP" GET '/?disable_rest_api_routes=1'
check "endpoint list: not stored for a subscriber (the normal index)" json '.routes | type == "object"'
check "endpoint list: ...and nothing written" bash -c "! wp ${SMOKE_NETWORK:+--path=$SMOKE_NETWORK --url=$SITE/} option get disable_rest_api_routes"
req -u "$ADMIN_APP" GET '/?disable_rest_api_routes=1'
check "endpoint list: an admin gets the short answer" json '.routes > 50 and .changed == true'
check "endpoint list: ...and it's stored" stored_routes
curl -s -b "$ADMIN_COOKIES" -o "$TMP/rules.html" "$SITE/wp-admin/options-general.php?page=disable_rest_api_settings&tab=rules"
check "endpoint list: the Rules tab says when it was read" grep -q 'Endpoint list read from the REST API' "$TMP/rules.html"

if [ "$SMOKE_RUN" = network ]; then
	rules 'array( "schema" => Settings::SCHEMA, "logged_out" => array( "default" => false ) )'
	req GET /wp/v2/categories;              check "network: this site's rules block logged-out visitors here" ours 401
	other() { curl -s -o /dev/null -w '%{http_code}' "$SMOKE_OTHER/?rest_route=$1"; }
	if [ "$SMOKE_ACTIVATION" = network ]; then
		check "network: these rules don't reach the other site (on defaults, categories open)" [ "$(other /wp/v2/categories)" = 200 ]
		check "network: ...where the plugin still runs (on defaults, users blocked)" [ "$(other /wp/v2/users)" = 401 ]
	else
		check "network: active on this site only" bash -c "$(declare -f wp); wp plugin is-active disable-json-api && ! wp plugin is-active disable-json-api --network"
		check "network: the other site doesn't run the plugin (users open)" [ "$(other /wp/v2/users)" = 200 ]
	fi
	# The network's super admin (user 1) is a member of the main site only.
	SUPER_COOKIES=$(cookies 1)
	req -b "$SUPER_COOKIES" -H "X-WP-Nonce: $(nonce "$SUPER_COOKIES")" GET /wp/v2/users
	if [ "$(wp eval 'echo (int) is_main_site();')" = 1 ]; then
		check "network: the super admin is never blocked" status 200
	else
		check "network: a super admin who isn't a member of this site is never blocked" status 200
		members=$(wp user list --field=ID)
		check "network: ...and isn't a member (so this tests the super admin rule)" bash -c "! grep -qx 1 <<< '$members'"
	fi
fi

[ "$failed" = 0 ] && echo "Run passed." || echo "Run failed."
exit "$failed"
