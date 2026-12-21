=== Disable REST API ===
Contributors: dmchale, tangrufus
Tags: api, json, REST, rest-api, disable
Requires at least: 7.0
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 2.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stops user enumeration through the REST API out of the box, and lets you choose which endpoints logged-out visitors and each user role can reach.

== Description ==

Control who can use the WordPress REST API on your site.

Activate the plugin and logged-out visitors can no longer list your site's user accounts through the REST API, which is how most usernames leak. Everything else keeps working: contact forms, checkout blocks and other features that rely on the REST API aren't broken the moment you turn it on.

From there, tighten it as far as you need on the plugin's settings page:

* **Logged-out visitors:** block only user accounts, block everything, or allow everything.
* **Each user role:** give full access, or manage it with its own rules. For example, WooCommerce's `customer` role is anyone who registered on your store, so you may not want it to have the same access as your editors.
* **Rules at any level:** allow or block a whole namespace (such as `wp/v2`), a family of endpoints (such as everything under `/wp/v2/users`), or a single endpoint.
* **New endpoints stay blocked** for a role you manage, until you allow them. Installing a plugin doesn't quietly open up new endpoints.
* **Every request is checked,** including `_embed` requests, each request inside a batch, and REST calls made from inside another endpoint.

The settings page also has:

* **Denied:** a log of what was recently blocked and for whom, so you can see what a rule is stopping.
* **Inactive rules:** rules for endpoints that no longer exist, for example after you deactivate a plugin. They're kept in case the endpoints come back, and you're warned if one of them was blocking something.
* **History:** every change to your rules is saved (up to 50 revisions, based on your plugin settings) so you can go back to an earlier version. Settings can also be exported and imported between sites.
* **What changed:** on sites upgraded from 1.x, the endpoints that 2.0 now blocks that 1.x allowed, to allow again or keep blocked.

Administrators always have full access, so you can't lock yourself out. On multisite, super admins always have full access too.

Multisite is supported: the plugin can be network-activated or activated on individual sites, and each site has its own rules.

== Installation ==

1. In your WordPress admin, go to Plugins › Add New, search for "Disable REST API", then install and activate it.
2. Go to Settings › Disable REST API to review the defaults and set your rules.

== Frequently Asked Questions ==

= How do I know if this plugin is working? =

Administrators always have full access, so test in a private browser window where you're not logged in. Visit `yourdomain.com/wp-json/wp/v2/users` (or `yourdomain.com/?rest_route=/wp/v2/users` if pretty permalinks are off). With the default settings, you'll see an error with the code `rest_cannot_access` and the message "DRA: You don't have access to this REST API endpoint."

= Something on my site stopped working. What do I do? =

Open the Denied tab on the plugin's settings page. It lists the endpoints that were blocked recently and who was blocked, so you can allow what the feature needs on the Rules tab. Every change to your rules is kept in History on the Settings tab, so you can also go back to the rules you had before.

= I'm upgrading from 1.x. What happens to my settings? =

They carry over automatically. 2.0 saves your rules in a new format and leaves the 1.x settings untouched, so if you need to go back to 1.x, your old settings are still there and work exactly as before. 1.x is no longer maintained, though, and gets no further updates.

2.0 changes some of the plugin's behavior on purpose, most importantly that new endpoints stay blocked for managed roles instead of being allowed. The changelog lists every change that may affect your site. After the upgrade, a notice links to the What changed tab, which lists the endpoints your 1.x rules allowed that 2.0 now blocks, so you can allow them again or keep them blocked.

Settings saved by 1.5 or older (and never saved again in 1.6 to 1.8) can't be carried over. Those sites start with logged-out visitors blocked from every endpoint, and every role keeping full access.

= Does this plugin disable every REST API that is installed on my site? =

It controls the WordPress REST API (everything under `/wp-json/`), including the endpoints that plugins and themes add to it. If a plugin or theme runs its own separate API outside the WordPress REST API, this plugin has no effect on it.

= Does it block REST requests that WordPress makes while building a page? =

No. When WordPress, a theme or a page builder uses the REST API internally while rendering a page (e.g. the block editor preloading its data), that's your site talking to itself, and visitors can't trigger it. Only requests that come in through the REST API itself are checked. Developers can change this with the `disable_rest_api_check_internal_requests` filter.

= For developers: which hooks does the plugin provide? =

Filters:

* `disable_rest_api_bypass( bool $bypass, WP_REST_Request $request )`: return `true` to skip the plugin's rules for this request. It runs for every dispatch, including embeds, batch sub-requests and nested calls, so you can decide per route.
* `disable_rest_api_error_message( string $message, WP_REST_Request $request )`: change the message in the denial error. The code (`rest_cannot_access`) and status (401 logged out, 403 logged in) don't change. Clients should match on the code, since the message is translated.
* `disable_rest_api_check_internal_requests( bool $check, WP_REST_Request $request )`: return `true` to also check REST requests made internally while WordPress builds a page (see the previous question).

Action:

* `disable_rest_api_denied( WP_REST_Request $request, WP_Error $error )`: fires every time the plugin blocks a request. Useful for security plugins, log watchers and custom logging.

Example: let a monitoring service reach one endpoint.

`add_filter( 'disable_rest_api_bypass', function ( $bypass, $request ) {
	return $bypass || '/my-plugin/v1/status' === $request->get_route();
}, 10, 2 );`

Deprecated: `dra_allow_rest_api` from 1.x still works, as an alias of `disable_rest_api_bypass`, and will be removed in 3.0. The plugin's settings page shows a notice when something uses it. `dra_error_message` was removed in 2.0; use `disable_rest_api_error_message` instead.

To turn off usage sharing for good, so admins can't turn it on, add this to `wp-config.php`:

`define( 'DISABLE_REST_API_TELEMETRY', false );`

= Does this plugin send any data from my site? =

Only if you choose to share usage data. Nothing is sent until an admin opts in on the plugin's Telemetry tab, and you can stop at any time.

When sharing is on, the plugin sends a report to telemetry.binarytemplar.com which is run by the plugin's author: data is sent once when you opt in, and then weekly thereafter. The report contains your rules (including any custom endpoint and role names), whether your site is a multisite, your WordPress, PHP and plugin versions, and a random ID for your site. Your site's URI, your content, users, email addresses or passwords, and the requests your site blocked are never sent. If you choose to stop sharing telemetry data, your random identifier is deleted and nothing more is sent.

The Telemetry tab shows a preview of the report. For how the data is handled and how long it's kept, see the [privacy policy](https://www.binarytemplar.com/privacy/#telemetry).

== Screenshots ==

1. Overview: what logged-out visitors and each user role can reach.
2. Rules: allow or block namespaces, families of endpoints and single endpoints.
3. Denied: what was recently blocked, and for whom.
4. Telemetry: opt-in usage sharing. Nothing is sent until you choose to share, and you can preview exactly what would be sent.

== Changelog ==

= 2.0.2 =
* Rules tab: "Refresh the list" now says so when it fails, and what to try.
* Rules tab: fixed a fatal error on PHP 8 when another plugin removes every REST API endpoint.
* Usage sharing: deactivating the plugin now clears its weekly scheduled send, on every site when it's network-deactivated. Your sharing choice is kept.
* Translations: several notices and a heading are now whole sentences, so they can be translated properly.
* Plugin, author and license links use https.

= 2.0.1 =
* What changed tab: each role's whole list now shows at once instead of ten per page, so a long list (150+ endpoints) is quicker to review. Thanks to seth-hayward for the report.
* What changed tab: tick several endpoints and allow them, or keep them blocked, in one go (one change in History). Select all, and Shift+click for a range.
* What changed tab: sort by endpoint, group or times blocked. Group is the default.
* What changed tab: Allow again, Keep blocked and Undo save without reloading the page, with an Undo for the last single endpoint.

= 2.0.0 =
A complete rewrite. Your 1.6+ settings carry over automatically, and the 1.x settings are left untouched in case you need to go back to 1.x. **Some behavior changes on purpose; read the list under "May affect your site" before updating.**

New:

* New endpoints stay blocked for managed roles until you allow them (1.x allowed them).
* Fresh installs block only the user account endpoints for logged-out visitors, so the plugin no longer breaks contact forms or checkout when it's activated.
* Each role, and logged-out visitors, can be set to full access, full access except what you block, or nothing except what you allow.
* Rules for a whole namespace, a family of endpoints, or a single endpoint.
* `_embed` requests, batch sub-requests and nested REST calls are now checked. In 1.x, `/wp/v2/posts?_embed` returned author details even when the user endpoints were blocked.
* Denied log, Inactive rules, settings History, export and import, and a What changed tab for sites upgraded from 1.x.
* Admins who can change the plugin's settings, and multisite super admins, always have full access.
* Full multisite support: network activation, per-site rules, and uninstall cleans up every site.
* New hooks: `disable_rest_api_bypass`, `disable_rest_api_error_message`, `disable_rest_api_check_internal_requests` and `disable_rest_api_denied`.
* Optional, opt-in usage sharing (see the FAQ).
* Requires PHP 7.4 (up from 5.6) and WordPress 7.0 (up from 4.9). On older sites 2.0 stays inactive and shows a notice, without breaking the site.

May affect your site:

* **New endpoints are blocked for managed roles.** If you relied on a newly installed plugin's endpoints working without allowing them, allow them, or allow their namespace.
* **Users with several roles get the most access any of their roles gives.** In 1.x, the result depended on the order of the user's roles.
* **Embeds, batch sub-requests and nested calls are checked.** If a client uses `?_embed`, embedded items it isn't allowed to reach now come back as errors. If an allowed endpoint calls another endpoint internally, that one must be allowed too.
* **Logged-in users with no role on the site get the logged-out rules.** In 1.x they had full access (for example, a multisite user from another site).
* **Unknown paths are denied, not 404,** for managed roles, so visitors can't probe which plugins are installed. Clients that relied on the 404 get the denial error instead.
* **Rules match only the endpoint WordPress actually runs.** In 1.x, allowing one endpoint sometimes also allowed another whose path happened to match it, such as `/wp/v2/templates/lookup`. Allow those explicitly.
* **The REST API index (`/wp-json/`) has no rule of its own.** It follows each role's default, so if you allowed it for logged-out visitors in 1.x, it's now blocked unless their default allows everything. Use the `disable_rest_api_bypass` filter if a client needs it.
* **The default denial message changed** to "DRA: You don't have access to this REST API endpoint." The error code and status are unchanged; clients should match on the code.
* **`dra_error_message` is removed.** Use `disable_rest_api_error_message` instead.
* **`dra_allow_rest_api` is deprecated** and runs later than before: after the user is logged in by cookie or application password, and once per dispatched request instead of once per HTTP request.
* **The plugin decides later in the request,** on `rest_pre_dispatch` instead of `rest_authentication_errors`. Code that hooked `rest_authentication_errors` to change the plugin's error no longer sees it. A browser cookie sent without a REST nonce now gets the logged-out rules, since that's how WordPress runs the request.
* **Settings from 1.5 or older aren't carried over.** Those sites start with logged-out visitors blocked from everything. Re-create your rules after upgrading.
* **A 1.x role edited by hand to have no allow-list** is carried over as a managed role with nothing allowed, not full access. The 1.x settings page never saved this.

= 1.8 =
* Tested up to WP v6.3
* Added `dra_error_message` filter so devs can customize the access error message
* Fixed bug that caused fatal errors if activating plugin on installations running the LearnPress plugin
* Changed minimum requirements to PHP 5.6 (up from 5.3) and WordPress 4.9 (up from 4.4). Adding docblock comments to support minimums.

= 1.7 =
* Tested up to WP v5.8
* Replace use of filemtime() with plugin version number for static file enqueues. Props @tangrufus for bringing this up!
* Fixed logic bug for role-based default_allow rules. Props @msp1974 for the report!
* Few small code-style updates

= 1.6 =
* Tested up to WP v5.6
* Added support for managing endpoint access on a per-user-role basis
* Soooooooo many small changes behind the scenes to support the above

= 1.5.1 =
* Tested up to WP v5.5

= 1.5 =
* Tested up to WP v5.3
* Added enforcement for WordPress and PHP minimum version requirements
* Fixed minor bug to prevent unintended empty routes
* Minor text updates and adding textdomain to translation functions that didn't have them

= 1.4.3 =
* Added `load_plugin_textdomain()` for i18n

= 1.4.2 =
* Fixed issue causing unintentional unlocking of endpoints when another WP_Error existed before this plugin did its job

= 1.4.1 =
* Fixed echo of text URL to primary Plugins page in WP Dashboard

= 1.4 =
* Tested for WP v4.8
* Tested for PHP 5.3+
* Added settings screen
* Site Admins may now whitelist routes that they wish to allow unauthenticated access to
* Added `dra_allow_rest_api` filter to the is_logged_in() check, so developers can get more granular with permissions
* Props to @tangrufus for all of the help that went into this release

= 1.3 =
* Tested for WP v4.7
* Adding new functionality to raise authentication errors in 4.7+ for non-logged-in users

= 1.2 =
* Tested for WP v4.5
* Removal of actions which publish REST info to the head and header

= 1.1 =
* Updated to support the new filters created in the 2.0 beta API

= 1.0 =
* Initial Release

== Upgrade Notice ==

= 2.0.2 =
Small fixes: a clear message when the endpoint list can't be refreshed, a rare fatal error on the Rules tab, and scheduled event cleanup on deactivation.

= 2.0.1 =
Faster review on the What changed tab: the whole list at once, several endpoints in one go, sorting, and no page reload per endpoint.

= 2.0.0 =
A rewrite that may change who can reach your REST API. Your rules carry over, but new endpoints now stay blocked for managed roles, and embeds and batch requests are checked. Read the changelog before updating. Afterwards, the What changed tab lists what's now blocked.
