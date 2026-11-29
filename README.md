# Disable REST API

**This is the public repository for the latest DEVELOPMENT copy of the plugin. There is absolutely no guarantee,
express or implied, that the code you find here is a stable build. For official releases, please see the
WordPress repository at https://wordpress.org/plugins/disable-json-api/**

**2.0 is in alpha.** It's a complete rewrite and some behavior changes on purpose. Read the 2.0 changelog in
[readme.txt](readme.txt) before trying it on a site you care about. Your 1.x settings are left untouched, so you
can go back to 1.x.

Control who can use the WordPress REST API on your site. Out of the box, logged-out visitors can't list your site's
user accounts and everything else keeps working. From there you choose which endpoints logged-out visitors and each
user role can reach, by namespace, family of endpoints or single endpoint. New endpoints stay blocked for the roles
you manage until you allow them.

Requires PHP 7.4 and WordPress 7.0.

## Installation
1. Install to WordPress plugins as normal and activate.
2. Go to Settings › Disable REST API to review the defaults and set your rules.

## Documentation
[readme.txt](readme.txt) has the full description, the FAQ (including the hooks for developers) and the changelog.

## History
1. Initial versions of this plugin simply used the existing filters of the REST API to disable it entirely.
2. As of WordPress 4.7 and version 1.3 of this plugin, the plugin would forcibly throw an authentication error for unauthenticated users.
3. In version 1.4 we introduced the Settings screen and allow site admins to whitelist routes they wish to allow for unauthenticated users.
4. In version 1.5 we added minimum requirements checks for WordPress and PHP. Fixed minor bug to prevent unintended empty routes. Minor text & text-domain updates.
5. In version 1.6 we added support for per-role rules and did a number of other housekeeping updates in the code.
6. In version 1.7 we changed how we cache-bust static file enqueues, and repaired a logic bug in the role-based default_allow checks.
7. In version 1.8 we provided a new filter so devs can customize the error message sent back if you fail the authentication check; updated minimum requirements to PHP 5.6 (up from 5.3) and WordPress 4.9 (up from WP 4.4); patched a Fatal Error when activating plugin on installations running LearnDash.
8. Version 2.0 is a ground-up rewrite: new endpoints stay blocked until allowed, every request inside a REST request is checked (embeds, batch, nested calls), rules by namespace, endpoint family or endpoint, and a settings page with a Denied log, settings history and a report of what changed after upgrading from 1.x. Requires PHP 7.4 and WordPress 7.0.

## Credits
Authored by Dave McHale. Contributed to by Tang Rufus.

## License
As with all WordPress projects, this plugin is released under the GPL
