# Disable REST API

**This is the public repository for the latest DEVELOPMENT copy of the plugin. There is absolutely no guarantee,
express or implied, that the code you find here is a stable build. For official releases, please see the
WordPress repository at https://wordpress.org/plugins/disable-json-api/**

**2.0 is in alpha.** It's a complete rewrite and some behavior changes on purpose. Read the 2.0 changelog in
[readme.txt](readme.txt) before trying it on a site you care about, then
[download the alpha](https://github.com/dmchale/disable-json-api/releases/tag/2.0-alpha) and install it over 1.x
like any plugin update. Your 1.x settings are left untouched, so you
can go back to 1.x if you need to, but 1.x is no longer maintained and gets no further updates.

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

## Contributing
See [CONTRIBUTING.md](CONTRIBUTING.md).

## Credits
Authored by Dave McHale. Contributed to by Tang Rufus.

## License
As with all WordPress projects, this plugin is released under the GPL
