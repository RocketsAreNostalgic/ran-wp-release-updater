# RAN WP Release Updater

**Overview** · Rockets Are Nostalgic

---

`rocketsarenostalgic/wp-release-updater` gives your WordPress plugin or theme updates from its published releases, through WordPress's own updater. It's a Composer library that comes inside Booster. You can also bundle it in your own plugin or theme, without Booster, and publish updates from GitHub Releases or another host.

It's in beta. Use a tagged version, and test a full update of your own plugin or theme before you ship it.

## What it does

- Shows updates in the usual places: **Plugins**, **Themes** and **Dashboard → Updates**.
- Checks each release before WordPress touches any files: that it came from the right repository, the ZIP is safe, and its version and headers match. It checks the installed package afterward.
- Works when several plugins bundle different versions of it. The newest copy that suits the site's PHP and WordPress handles them all.
- Supports private repositories and hosts other than GitHub. It can also read releases without installing them.

## Requirements and install

- PHP 8.2 or newer, with the `hash`, `json`, and `zip` extensions
- WordPress 6.5 or newer, on a single site (multisite is not supported at this time)
- WordPress must be able to write files itself (its `direct` filesystem method)
- Composer 2 to build your ZIP; the sites that install it don't need Composer

Require a tagged beta:

```sh
composer require rocketsarenostalgic/wp-release-updater:^1.0@beta
```

Include `vendor/rocketsarenostalgic/wp-release-updater` in the ZIP you publish. Composer's autoloader doesn't load this library, so your plugin loads its `bootstrap.php` directly, as shown below.

## Quick start: plugin

Give your plugin a `Version`, and an `Update URI` that points to its repository:

```php
<?php
/**
 * Plugin Name: Example Plugin
 * Plugin URI: https://github.com/acme/example-plugin
 * Version: 1.2.3
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Update URI: https://github.com/acme/example-plugin
 */
```

Load `bootstrap.php` from your plugin's main file before `plugins_loaded`, then register it:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar->plugin(
    provider: 'github',
    plugin_file: __FILE__,
    repository: 'acme/example-plugin',
    repository_id: '123456789',
    channel: 'stable',
    update_policy: 'manual'
);

$release_updater->register();
```

`repository_id` is GitHub's numeric ID for the repository, written as a string. `register()` doesn't contact GitHub; WordPress checks for updates on its normal schedule. For a theme, use `$registrar->theme(...)`.

To publish an update, attach one ready-to-install ZIP to a GitHub release. [Integrating the release updater](docs/integration.md) covers the ZIP, every setting, private repositories and status checks.

## Before you rely on it

- **Automatic updates need more than `update_policy: 'automatic'`.** By default, only releases that GitHub marks as immutable install automatically, because files in other releases can be replaced later. People can still install those by hand.
- **GitHub's Source code downloads don't work.** They aren't built for installing, so the updater only accepts a ZIP you attached yourself.
- **Other hosts need some code.** GitHub is the only host built in. For another one, write a source and pass it to `with_release_source()`. See [Release-source API](docs/release-sources.md).
- **Sites that use FTP or SSH to write files get no updates.** The updater does nothing there, and doesn't ask for a password.
- **Git checkouts are never overwritten.** If the plugin or theme folder contains `.git`, `.svn`, `.hg` or `.bzr`, the update is refused so local work isn't lost. You can't turn this off.
- **ZIPs can be up to 50 MiB (52,428,800 bytes).** Set `maximum_artifact_bytes` if yours is larger.
- **It can't protect a site from its own code.** Any other plugin on the site can still change the installed files.

## Where next

| If you want to | Start here |
| --- | --- |
| Add updates to your plugin or theme | [Integrating the release updater](docs/integration.md) |
| Read releases without installing them, or use another host | [Release-source API](docs/release-sources.md) |
| See how the parts fit together | [Architecture and package relationships](docs/architecture.md) |
| Run the tests | [Testing](docs/testing.md) |
| Install releases with Booster | [RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster) |
| Ask a question | [Support](https://github.com/RocketsAreNostalgic/.github/blob/main/SUPPORT.md) |
| Report a bug, suggest a change, or work on the code | [Contributing](CONTRIBUTING.md) |
| Report a security problem | [Security](SECURITY.md), in private |

Licensed under [GPL-2.0-or-later](LICENSE), with no warranty. It's up to you to test each release ZIP before you publish it.

The license doesn't cover the Rockets Are Nostalgic™ name and logos, which are our trademarks. This project is independent, and isn't affiliated with or endorsed by WordPress or GitHub.
