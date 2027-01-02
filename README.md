![RAN WP Release Updater — WordPress plugin and theme release updates from GitHub Releases or any release host.](docs/assets/banner-1544x500.png)

# RAN WP Release Updater

**Overview** · Rockets Are Nostalgic

---

`rocketsarenostalgic/wp-release-updater` gives your WordPress plugin or theme updates through WordPress's own updater, wherever you publish your releases: GitHub, another Git host, a storage bucket such as S3 or R2, a private package registry, or your own server. GitHub Releases works out of the box, and so does a JSON file you publish with your ZIPs. For any other host, you write a small PHP class or two functions.

It's a Composer library that you bundle in your plugin or theme. [Booster](https://github.com/RocketsAreNostalgic/ran-booster) uses it too, but you don't need Booster.

It's in beta. Use a tagged version, and test a full update of your own plugin or theme before you ship it.

## What it does

- **Updates from any HTTPS release host.** Use GitHub Releases, or publish a JSON file that lists your releases. For a host with its own API, you write one function that lists your releases and one that describes a single release. The updater does the downloading and the checks, and WordPress installs it.
- **Shows updates in the usual places:** **Plugins**, **Themes**, and **Dashboard → Updates**, with a **Check for updates** row link, a Site Health status check, and a `wp ran-release-updater status` WP-CLI command.
- **Populates View details for plugins automatically:** When a plugin update is available, **View version … details** in the update notice shows your formatted release notes (safe Markdown subset with no remote images) and a link to the release page with zero extra setup, plus a `ran_wp_release_updater_package_details_v1` filter when you want custom tabs or icons.
- **Checks each release before and after install:** right repository, safe ZIP, matching version and headers, and a verified installed package.
- **Coexists across plugins.** When several plugins bundle different versions, the newest copy that suits the site's PHP and WordPress handles them all. See [Security when plugins share a copy](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/architecture.md#security-when-plugins-share-a-copy).
- **Supports private repositories** and reading releases without installing them.

## Requirements and install

- PHP 8.2 or newer, with the `hash`, `json`, and `zip` extensions
- WordPress 6.5 or newer. Multisite support is in beta: it should work, but isn't thoroughly tested yet.
- WordPress's `direct` filesystem method
- Composer 2 to build your ZIP; sites installing it don't need Composer

Add this GitHub repository to your `composer.json` `repositories` list:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/RocketsAreNostalgic/ran-wp-release-updater"
        }
    ]
}
```

Then require a tagged beta:

```sh
composer require rocketsarenostalgic/wp-release-updater:^1.0@beta
```

Include `vendor/rocketsarenostalgic/wp-release-updater` in your release ZIP. Composer's autoloader doesn't load this library; require `bootstrap.php` directly as shown below.

## Choose your release host

| Release host or pattern | Start here |
| --- | --- |
| GitHub Releases | [Quick start: GitHub](#releases-on-github) |
| Bitbucket Cloud (public repository) | [Bitbucket Pipelines](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/recipes/bitbucket-pipelines.md) |
| GitLab (public project) | [GitLab CI](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/recipes/gitlab-ci.md) |
| Amazon S3, Cloudflare R2, or static CDN | [S3, R2, and static CDNs](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/recipes/s3-r2-cdn.md) |
| Private host, custom auth headers, or signed URLs | [Authenticated releases](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/recipes/authenticated-releases.md) |

To render fuller Markdown or add custom tabs, icons, or banners to a plugin's **View details** modal, see [Custom modal and Markdown](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/recipes/custom-modal-markdown.md).

## Quick start: plugin

Give your plugin's main file a `Version` and a canonical `Update URI`:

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

### Releases on GitHub

Require `bootstrap.php` in your plugin's main file before `plugins_loaded`, then register it. The updater reads `repository` from your plugin's `Update URI` header automatically:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$registrar->plugin(
    plugin_file: __FILE__,
    repository_id: '123456789'
)->register();
```

`repository_id` is GitHub's numeric repository ID as a string. Get it with the GitHub CLI (signed in for a private repo):

```sh
gh api repos/acme/example-plugin --jq '.id | tostring'
```

`provider` defaults to `'github'`, `channel` to `'stable'`, and `update_policy` to `'manual'`. `register()` doesn't contact GitHub; WordPress checks on its normal schedule. For a theme, use `$registrar->theme( stylesheet_file: __DIR__ . '/style.css', repository_id: '987654321' )->register()`.

### Releases from a JSON file (S3, R2, CDN, or your own server)

Publish a `releases.json` file that lists your releases (with `"package_id"` set to your plugin's folder name, such as `"example-plugin"`). Set `Update URI` in your plugin's header to a URL on the same host, such as `https://releases.example.com/acme/example-plugin`. When your ZIPs live on the same host as `releases.json`, registration is three lines:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$registrar
    ->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' )
    ->plugin( __FILE__ )
    ->register();
```

Pass `allowed_download_origins: array( 'https://cdn.example.com' )` to `json_manifest()` if your ZIPs are served from or redirect to a separate CDN host. Unlike custom sources (`with_source()` and `with_release_source()`), `json_manifest()` blocks redirects to any host not listed there.

[Using another release host](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/other-hosts.md) shows what goes in `releases.json`, how to keep it private, and how to connect a host with its own API, such as GitLab, Bitbucket, Gitea, or a private registry.

For any host, [Integrating the release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/integration.md) covers the release ZIP, the settings, **View details** formatting, and what to check when no update appears. If your plugin manages updates for other plugins or themes, start at [Controlling updates from a manager plugin](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/controlling-updates.md).

## When to choose this library vs. Plugin Update Checker

- **Choose `rocketsarenostalgic/wp-release-updater`** when you want strict fail-closed package and identity checks (pinned repository IDs, ZIP safety and header checks, SHA-256 checks when the host supplies a digest, safe coexistence across plugins bundling different versions, and host-manager controls).
- **Choose `YahnisElsts/plugin-update-checker`** when you want ready-made GitHub, GitLab, and Bitbucket support, or its simpler JSON file and `readme.txt` parsing, and don't need these checks.

## Before you rely on it

- **Add `sha256` to your JSON file.** Without it, a manual install relies on HTTPS and the ZIP and header checks.
- **Automatic updates work with any host, but you may need to opt in.** With `update_policy: 'automatic'`, only immutable releases install by themselves, because files in other releases can be replaced later. On GitHub, turn on immutable releases for the repository. If your host doesn't have them, call [`with_allow_mutable_automatic_updates(true)`](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/other-hosts.md#automatic-updates).
- **Custom hosts have transport and sign-in limits.** Your host and download links must use HTTPS on the standard port with a real domain name. The package and each release need IDs that don't change. Download sign-in supports only `Authorization` (`Bearer`, `Basic`, or `token`) and `Private-Token` headers.
- **GitHub's Source code downloads don't work.** The updater accepts only a ZIP you attached yourself.
- **FTP and SSH sites get no updates.** The updater stays passive and never asks for credentials.
- **Git checkouts and symlinked package folders are never overwritten.** Target folders containing `.git`, `.svn`, `.hg`, or `.bzr` — or package directories that are themselves symlinks — are always refused. Parent folders outside the package directory don't block updates.
- **ZIPs can be up to 50 MiB (52,428,800 bytes).** Set `maximum_artifact_bytes` if yours is larger.
- **It can't protect a site from its own code.** Other PHP on the site can still change installed files.

## Where next

| If you want to | Start here |
| --- | --- |
| Add updates to your plugin or theme | [Integrating the release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/integration.md) |
| Publish releases from a host other than GitHub | [Using another release host](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/other-hosts.md) |
| List, inspect, or download releases without installing them | [Release-source API](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/release-sources.md) |
| Control updates or listen to hooks from a manager plugin | [Controlling updates from a manager plugin](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/controlling-updates.md) |
| Look up a status, diagnostic, or error code | [Failure codes](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/failure-codes.md) |
| See how the parts fit together | [Architecture and package relationships](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/architecture.md) |
| Run the tests | [Testing](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/testing.md) and [Testing on a WordPress site](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/testing-on-wordpress.md) |
| Install releases with Booster | [RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster) |
| Ask a question | [Support](https://github.com/RocketsAreNostalgic/.github/blob/main/SUPPORT.md) |
| Report a bug, suggest a change, or work on the code | [Contributing](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/CONTRIBUTING.md) |
| Report a security problem | [Security](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/SECURITY.md), in private |

Licensed under [GPL-2.0-or-later](LICENSE), with no warranty. It's up to you to test each release ZIP before you publish it.

The license doesn't cover the Rockets Are Nostalgic™ name and logos, which are our trademarks. This project is independent, and isn't affiliated with or endorsed by WordPress or GitHub.
