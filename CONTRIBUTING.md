# Contributing to Disable REST API

Thanks for wanting to help! The best way to do that right now is to open an issue. I'm not accepting pull requests
at the moment, so please don't send code. If you've found a fix, describe it in an issue and I'll take it from there.

Only 2.0 (the `master` branch) is maintained. 1.x gets no further updates, so please check that whatever you're
reporting still happens in 2.0.

## Something isn't working

Open an issue and include:

- the plugin, WordPress and PHP versions, and whether the site is a multisite;
- what you did, step by step, and the request that misbehaved (method and URL);
- what you expected to happen, and what happened instead.

If something is being blocked, the Denied tab on the plugin's settings page shows what was blocked and for which
role. A screenshot of it helps a lot. If your rules matter, you can attach an export from the Settings tab.

## You have an idea

Open an issue too. Tell me what you're trying to do and what's getting in the way, not just the feature you have in
mind. Knowing the problem helps me find the right fix, even if it ends up looking different from what you pictured.

## You found a security problem

Please don't open a public issue. If someone can reach an endpoint they shouldn't, or see data they shouldn't, report
it privately through GitHub instead: go to the Security tab and choose "Report a vulnerability". I'll reply there.

## License

Anything you share in an issue that ends up in the plugin is released under the GPL, like the rest of the plugin.
