# Runbook: a new WordPress or PHP version

Follow this when a new WordPress major reaches RC1 (to catch problems before release day), again when it ships and "Tested up to" moves, and when a new PHP version comes out (usually late November) or WordPress changes which PHP versions it supports.

Everything runs inside ddev. From the site root (`~/projects/disable-json-api`):

```bash
D=/var/www/html/wp-content/plugins/disable-json-api
```

## 1. Point the test matrix at the new version

- In `bin/test-matrix.sh`, set `WP_NEXT`: `nightly` during beta (a beta's tests come from trunk, because the release branch only exists from RC1), then the newest RC (e.g. `7.2-RC1`). Once the release is out and `latest` has caught up, remove `WP_NEXT` from the loop.
- `ddev restart` so the cached `latest` and `nightly` test libraries are downloaded again.
- Run the matrix and fix what fails: `ddev exec --dir $D bin/test-matrix.sh`

## 2. Check the WordPress internals the plugin depends on

A change to any of these can quietly change what the plugin protects, so read the diff rather than rely on tests alone:

| What | Why it matters |
|---|---|
| `WP_REST_Server::match_request_to_handler()` | Protected; called directly so our route match is WordPress's own. If it fails, every request is denied. |
| `WP_REST_Server::dispatch()`, `serve_batch_request_v1()`, `embed_links()` | Where `rest_pre_dispatch` fires for main, batch and `_embed` requests. |
| `rest_pre_dispatch` filter arguments | The enforcement hook. |
| `wp_is_serving_rest_request()` | Tells REST HTTP requests from internal dispatches. |
| `_deprecated_hook()`, `deprecated_hook_trigger_error` | The `dra_allow_rest_api` deprecation. |
| `wp_admin_notice()` / `wp_get_admin_notice()` | Our notices; 7.2 moved it to the HTML API and changed how attributes are encoded. |
| `rest_preload_api_request()` | The block editor's internal dispatches, which must stay unchecked. |

```bash
OLD=tags/7.1.4 NEW=trunk   # NEW=branches/7.2 from RC1, tags/7.2 once released
for f in rest-api/class-wp-rest-server.php rest-api.php functions.php; do
	ddev exec "svn diff https://develop.svn.wordpress.org/$OLD/src/wp-includes/$f https://develop.svn.wordpress.org/$NEW/src/wp-includes/$f"
done > /tmp/core-diff.txt   # On the host: search it for the names in the table.
```

Also skim the release's Field Guide and dev notes on make.wordpress.org/core for REST API, HTML API, kses and admin changes.

## 3. Real-request smoke test

Switch the ddev site to the new version (`ddev wp core update --version=<version>`), then:

```bash
ddev exec --dir $D bin/smoke-test.sh
```

It sends real HTTP requests (logged out, application passwords, cookies with and without a nonce, batch, `_embed`, the block editor) and checks every filter and the denial action through a temporary must-use plugin. It puts the site back as it was when it exits, even after a failure. Then it runs the same checks on a throwaway multisite network (a subsite and the main site with the plugin network-activated, and a subsite with it active there only) on the same WordPress version, plus checks of its own (rules stay per site; a super admin who isn't a member of the site is never blocked), and deletes the network afterwards. Any FAIL line needs a look.

Then a WooCommerce store, the realistic large site (its latest release; WooCommerce registers some endpoints only during REST requests, which the endpoint list has to catch):

```bash
ddev exec --dir $D bin/woocommerce-test.sh
```

Then the real 1.8 → 2.x upgrade, on a throwaway single site and a two-site network (network-activated, and active on one site only) with the same WordPress version (all three update paths: Update now on the Plugins page, uploading the release zip with "Replace current with uploaded", and a background auto-update), ending with deleting the plugin and checking nothing is left behind on any site:

```bash
ddev exec --dir $D bin/upgrade-test.sh
```

## 4. Look at the admin screens

Open every tab of Settings › Disable REST API on the new version: admin CSS changes can break layouts that tests can't see. Dismiss a notice with the × (JavaScript) and with the Dismiss link (no JavaScript).

## 5. Review the minimum versions

- **WordPress:** when "Tested up to" moves to a new major, decide whether the minimum WordPress version stays.
- **PHP:** add a PHP version WordPress now supports to the loop in `bin/test-matrix.sh` (and to the site's `.ddev/config.tests.yaml` if ddev doesn't ship it). Drop one only when WordPress raises its own minimum.
- A minimum lives in three places that must match: the `disable-json-api.php` header, `MIN_PHP` / `MIN_WP` in `includes/requirements.php`, and `readme.txt`. `disable-json-api.php`, `includes/requirements.php` and `uninstall.php` must still parse on PHP 5.6 (the matrix checks).

## 6. Update the tooling

- Update the Plugin Check plugin on the ddev site, then run `ddev exec --dir $D bin/plugin-check.sh` (it exits 0 even with findings, so read the output).
- `ddev exec --dir $D 'composer update'` for PHPCS, WPCS and PHPCompatibility (new PHP versions need current compatibility rules). PHPUnit stays on 9.6 while PHP 7.4 is supported.
- Refresh `bin/install-wp-tests.sh` from WP-CLI's `wp scaffold plugin-tests` (copied unmodified; never edit it).

## 7. Release

- Only "Tested up to" changed: update `readme.txt` in SVN trunk and the current tag, no new version needed.
- Code changed: a normal release, with the `Version:` header and the `VERSION` constant matching, `Stable tag` updated, and a changelog entry.
- Either way, the test matrix and the smoke, WooCommerce and upgrade tests all pass first. They also run before every push to GitHub (the maintainer's clone enforces this with a local pre-push hook).
