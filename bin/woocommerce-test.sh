#!/usr/bin/env bash
# The plugin on a WooCommerce store, the realistic large site: hundreds of extra routes, the customer and
# shop_manager roles, the Store API that logged-out shoppers use, and REST API keys for integrations.
# Runs on a single site and on site 2 of a two-site network (both plugins network-activated):
#   1. 1.x settings saved before WooCommerce arrived, then the upgrade: What changed waits for the full
#      endpoint list (WooCommerce registers its Store API only outside wp-admin, so an admin page can't
#      see it), then lists every WooCommerce route on one page, and Allow all opens them.
#   2. The fresh-install defaults: shopping works logged out, users stay blocked, roles WooCommerce adds
#      are unmanaged until an admin manages them, and the Rules tab offers every WooCommerce group.
#   3. Group and family rules on WooCommerce's routes, for logged-out visitors and for a shop manager
#      signed in with a WooCommerce API key, and Inactive rules leaving working Store API rules alone.
# Run inside ddev, after the matrix passes:
#   ddev exec --dir /var/www/html/wp-content/plugins/disable-json-api bin/woocommerce-test.sh
#
# It builds a throwaway site at /dra-woo-test (database dra_woo_test) with the latest WooCommerce from
# wordpress.org and this working tree, and deletes it on exit, even after a failure.

set -u
cd "$(dirname "$0")/.." || exit 1

[ "${IS_DDEV_PROJECT:-}" = "true" ] || { echo "Run this inside ddev: it creates a database."; exit 1; }

P=/var/www/html/dra-woo-test
DB=dra_woo_test
URL="$(wp option get home)/dra-woo-test"
WP_VERSION=$(wp core version | sed -E 's/-[0-9]+$//') # a nightly build (7.2-RC5-65922) can't be downloaded; its release (7.2-RC5) can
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
chmod 777 "$TMP" # WordPress writes its debug log here.

check() {
	local name=$1; shift
	if "$@" > /dev/null 2>&1; then
		echo "ok    $name"
	else
		echo "FAIL  $name"
		echo "      last response: ${STATUS:-} $(head -c 200 <<< "${BODY:-}")"
		failed=1
	fi
}

# On the site under test (SITE). ws: WP-CLI there. req [curl options...] PATH: sets STATUS and BODY.
ws() { tw --url="$SITE/" "$@"; }
req() {
	local opts=() out path
	while [ "${1#-}" != "$1" ]; do opts+=( "$1" "$2" ); shift 2; done
	path=$1
	out=$(curl -s "${opts[@]}" -w '\n%{http_code}' "$SITE/?rest_route=${path/\?/\&}")
	STATUS=$(tail -n 1 <<< "$out")
	BODY=$(sed '$d' <<< "$out")
}
status() { [ "$STATUS" = "$1" ]; }
ours() { status "$1" && jq -e '.code == "rest_cannot_access"' <<< "$BODY"; }
not_ours() { ! jq -e '.code == "rest_cannot_access"' <<< "$BODY"; }
rules() { ws eval "use BinaryTemplar\\DisableRestApi\\Settings; update_option( Settings::OPTION, $1 );"; }
cookies() {
	ws eval "\$e = time() + HOUR_IN_SECONDS; echo LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $1, \$e, 'logged_in' ) ) . '; ' . SECURE_AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $1, \$e, 'secure_auth' ) );"
}
nonce() { curl -s -b "$1" "$SITE/wp-admin/admin-ajax.php?action=rest-nonce"; }
admin_page() { curl -s -b "$ADMIN" -o "$TMP/page.html" -w '%{time_total}' "$SITE/wp-admin/options-general.php?page=disable_rest_api_settings&tab=$1"; }
fast() { awk "BEGIN { exit !($1 < 5) }"; }
refresh_routes() { curl -s -b "$ADMIN" -H "X-WP-Nonce: $(nonce "$ADMIN")" -o /dev/null "$SITE/?rest_route=/&disable_rest_api_routes=1"; }
not_frozen() { ! ws option get disable_rest_api_changed > /dev/null 2>&1; }
stored_route() { ws option get disable_rest_api_routes --format=json | jq -e --arg r "$1" '.routes[$r] != null'; }
our_php_errors() { ! grep 'PHP \(Fatal\|Parse\|Warning\|Notice\|Deprecated\)' "$TMP/debug.log" 2> /dev/null | grep -q 'disable-json-api'; }

run() {
	local mode=$1 time count n rows
	echo "== $mode: WordPress $WP_VERSION, WooCommerce (latest), Disable REST API from this working tree"

	# --- The site: WordPress, then 1.x settings, then WooCommerce ------------------------------------
	cleanup 2> /dev/null
	sql "CREATE DATABASE $DB" || exit 1
	mkdir -p "$P"
	tw core download --version="$WP_VERSION" --quiet || exit 1
	tw config create --dbname="$DB" --dbuser=root --dbpass=root --dbhost=db --quiet --extra-php <<- PHP || exit 1
		define( 'WP_DEBUG', true );
		define( 'WP_DEBUG_LOG', '$TMP/debug.log' );
		define( 'WP_DEBUG_DISPLAY', false );
	PHP
	local install=( --url="$URL" --title='WooCommerce test' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet )
	local network=
	if [ "$mode" = network ]; then
		tw core multisite-install "${install[@]}" --base=/dra-woo-test/ || exit 1
		tw site create --slug=site2 --title='Site 2' --quiet
		# The ddev site's web server has no multisite rewrites: site 2 gets files that hand its requests on.
		mkdir -p "$P/site2"
		echo '<?php require dirname( __DIR__ ) . "/index.php";' > "$P/site2/index.php"
		ln -s ../wp-admin "$P/site2/wp-admin"
		SITE="$URL/site2"
		network=--network
	else
		tw core install "${install[@]}" || exit 1
		SITE=$URL
	fi

	# 1.x's settings as its page saves them: every route then on the site listed, logged-out visitors
	# allowed the posts only. Saved before WooCommerce, so none of its routes are on the list.
	ws option update disable_rest_api_options --format=json < <(ws eval '
		$list = array();
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			$list[ esc_html( $route ) ] = "/wp/v2/posts" === $route;
		}
		echo wp_json_encode( array( "version" => "1.7", "default_allow" => true, "roles" => array( "none" => array( "default_allow" => false, "allow_list" => $list ) ) ) );') > /dev/null
	tw plugin install woocommerce --quiet || exit 1
	tw plugin activate woocommerce $network --quiet 2> /dev/null || exit 1 # WooCommerce's own too-early translation notice.
	rsync -a --exclude-from=.distignore ./ "$P/wp-content/plugins/disable-json-api/"
	tw plugin activate disable-json-api $network --quiet || exit 1
	ADMIN=$(cookies 1)
	curl -s -b "$ADMIN" -o /dev/null "$SITE/wp-admin/" # WooCommerce finishes installing on a site's first admin page.

	# --- 1. The upgrade -------------------------------------------------------------------------------
	# An admin page alone can't see the Store API: WooCommerce starts it only outside wp-admin.
	admin_page changed > /dev/null
	check "$mode, upgrade: What changed waits for the full endpoint list" not_frozen
	refresh_routes # What js/routes.js does in the admin's browser.
	count=$(ws option get disable_rest_api_routes --format=json | jq '[.routes | keys[] | select(startswith("/wc"))] | length')
	check "$mode, upgrade: the endpoint list has WooCommerce's routes ($count starting /wc)" [ "$count" -gt 400 ]
	check "$mode, upgrade: ...the Store API included" stored_route /wc/store/v1/cart
	time=$(admin_page changed)
	n=$(ws option get disable_rest_api_changed --format=json | jq '[.lists["~logged-out"][] | select(startswith("/wc"))] | length')
	check "$mode, upgrade: What changed lists every one of them ($n)" [ "$n" = "$count" ]
	# No pager: every row is on the page, each ticked into the logged-out box's own selection form.
	rows=$(grep -o "form=\"dra-pick-$(printf '%s' '~logged-out' | md5sum | cut -d' ' -f1)\"" "$TMP/page.html" | wc -l)
	check "$mode, upgrade: ...all on one page ($rows rows)" [ "$rows" -ge "$n" ]
	check "$mode, upgrade: What changed loads in under 5s (${time}s)" fast "$time"
	req /wc/store/v1/products
	check "$mode, upgrade: Store API blocked for logged-out visitors, as listed" ours 401
	local form fields args=()
	form=$(grep -o '<form [^>]*class="dra-inline">\(<input [^>]*>\)*<button[^>]*>[^<]*' "$TMP/page.html" | grep 'name="do" value="allow_all"' | grep 'name="who" value="~logged-out"' | head -1)
	fields=$(grep -o '<input type="hidden" name="[^"]*" value="[^"]*"' <<< "$form" | sed 's/.*name="\([^"]*\)" value="\([^"]*\)"/\1=\2/')
	while IFS= read -r field; do [ -n "$field" ] && args+=( --data-urlencode "$field" ); done <<< "$fields"
	curl -s -b "$ADMIN" "${args[@]}" -o /dev/null "$SITE/wp-admin/admin-post.php"
	req /wc/store/v1/products
	check "$mode, upgrade: Allow all opens them all at once" status 200
	n=$(ws option get disable_rest_api_rules --format=json | jq '[.logged_out.routes // {} | keys[] | select(startswith("/wc"))] | length')
	check "$mode, upgrade: one endpoint rule per WooCommerce route ($n)" [ "$n" = "$count" ]

	# --- 2. The fresh-install defaults ----------------------------------------------------------------
	rules 'Settings::defaults()'
	req /wc/store/v1/products;      check "$mode, defaults: logged out, Store API products" status 200
	req /wc/store/v1/cart;          check "$mode, defaults: logged out, Store API cart" status 200
	req /wc/v3/products;            check "$mode, defaults: logged out, admin API left to WooCommerce's own check" not_ours
	req /wp/v2/users;               check "$mode, defaults: logged out, users still blocked" ours 401
	local customer manager
	customer=$(ws user create shopper shopper@example.test --role=customer --porcelain)
	manager=$(ws user create manager manager@example.test --role=shop_manager --porcelain)
	local c
	c=$(cookies "$customer")
	req -b "$c" -H "X-WP-Nonce: $(nonce "$c")" /wp/v2/users/me
	check "$mode, defaults: a customer is unmanaged (full access)" status 200
	time=$(admin_page 'rules&role=%7Elogged-out')
	check "$mode, Rules tab: the Store API group is there to configure" grep -q 'wc/store/v1' "$TMP/page.html"
	check "$mode, Rules tab: ...and the analytics group (loaded only on request)" grep -q 'wc-analytics' "$TMP/page.html"
	check "$mode, Rules tab: Customer and Shop manager roles listed" bash -c "grep -q 'Customer' '$TMP/page.html' && grep -q 'Shop manager' '$TMP/page.html'"
	check "$mode, Rules tab: loads in under 5s (${time}s)" fast "$time"

	# --- 3. Rules on WooCommerce's routes -------------------------------------------------------------
	# A locked-down store: logged-out visitors get the Store API group only, minus the products family.
	rules 'array( "schema" => Settings::SCHEMA, "logged_out" => array( "default" => false, "namespaces" => array( "wc/store/v1" => true ), "prefixes" => array( "/wc/store/v1/products" => false ) ), "roles" => array() )'
	req /wc/store/v1/cart;          check "$mode, rules: group rule lets the cart through" status 200
	req /wc/store/v1/products;      check "$mode, rules: family rule inside it blocks products" ours 401
	req /wc/store/v1/products/1;    check "$mode, rules: ...and a single product" ours 401
	req /wc/v3/products;            check "$mode, rules: another WooCommerce group stays blocked" ours 401
	req /wp/v2/posts;               check "$mode, rules: core stays blocked" ours 401
	admin_page overview > /dev/null
	check "$mode, Inactive rules: the working Store API rules aren't called inactive" bash -c "! grep -q 'tab=inactive' '$TMP/page.html'"

	# An integration signed in with a WooCommerce API key belongs to the shop manager: judged by that role.
	# WooCommerce signs keys in on its own routes only, so the checks stay inside wc/v3.
	local key secret
	key="ck_$(openssl rand -hex 20)"
	secret="cs_$(openssl rand -hex 20)"
	ws eval "global \$wpdb; \$wpdb->insert( \$wpdb->prefix . 'woocommerce_api_keys', array( 'user_id' => $manager, 'description' => 'test', 'permissions' => 'read_write', 'consumer_key' => wc_api_hash( '$key' ), 'consumer_secret' => '$secret', 'truncated_key' => substr( '$key', -7 ) ) );"
	rules 'array( "schema" => Settings::SCHEMA, "logged_out" => array( "default" => false ), "roles" => array( "shop_manager" => array( "default" => false, "namespaces" => array( "wc/v3" => true ), "prefixes" => array( "/wc/v3/customers" => false ) ) ) )'
	req -u "$key:$secret" /wc/v3/products
	check "$mode, API key: shop manager allowed wc/v3" status 200
	req -u "$key:$secret" /wc/v3/customers
	check "$mode, API key: ...but not its customers family (403, signed in)" ours 403
	rules 'array( "schema" => Settings::SCHEMA, "logged_out" => array( "default" => false ), "roles" => array( "shop_manager" => array( "default" => false ) ) )'
	req -u "$key:$secret" /wc/v3/products
	check "$mode, API key: shop manager blocked from wc/v3 once it's not allowed" ours 403

	curl -s -o /dev/null "$SITE/"
	curl -s -b "$ADMIN" -o /dev/null "$SITE/wp-admin/"
	check "$mode: no PHP errors, warnings or notices from this plugin" our_php_errors
	our_php_errors || grep 'disable-json-api' "$TMP/debug.log" | sed 's/^/      /'
}

run single
run network

[ "$failed" = 0 ] && echo "All checks passed." || echo "Some checks failed."
exit "$failed"
