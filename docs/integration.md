# Integrating the release updater

**Release updater technical documentation** · Rockets Are Nostalgic

---

This guide is for plugin and theme authors adding `rocketsarenostalgic/wp-release-updater` to a WordPress package. It covers registering your package, every setting, building and publishing a release ZIP, and finding out why an update isn't offered.

GitHub Releases is built in. To publish releases from another Git host, an S3 or R2 bucket, a package registry, or your own server, see [Using another release host](other-hosts.md).

## Register your plugin or theme

Require `bootstrap.php` and call `register()` at top level in your plugin's main PHP file (for example `wp-content/plugins/example-plugin/example-plugin.php`), before `plugins_loaded`:

```php
$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar->plugin(
    plugin_file: __FILE__,
    repository: 'acme/example-plugin',
    repository_id: '123456789'
);

$release_updater->register();
```

For an active theme, put the equivalent call in `functions.php` (for example `wp-content/themes/example-theme/functions.php`):

```php
$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar->theme(
    stylesheet_file: __DIR__ . '/style.css',
    repository: 'acme/example-theme',
    repository_id: '987654321'
);

$release_updater->register();
```

An inactive theme doesn't run its own PHP, so register it from an active plugin instead.

**Don't defer registration to `plugins_loaded` or later.** When several plugins bundle different versions of this library, the updater waits until `after_setup_theme` (priority `PHP_INT_MAX`) to select the highest compatible copy for the site's PHP and WordPress versions. Registering too late misses selection or defers your target until the next request. See [Architecture and package relationships](architecture.md#physical-runtime-selection) for how runtime selection and the full update lifecycle work.

`register()` is passive: it resolves no credentials, contacts no host, and reads no archives. It returns `true` when your target is accepted. `status()['code']` is then `target_queued` until `after_setup_theme`, and `target_active` after it. After `after_setup_theme` runs, check `$release_updater->status()['code'] === 'target_active'` to confirm your target is live.

## Configuration options

`plugin()` and `theme()` accept the same settings (with `plugin_file` vs. `stylesheet_file`):

| Argument | Type | Default | Meaning |
| --- | --- | --- | --- |
| `plugin_file` / `stylesheet_file` | `string` | required | Absolute path to your plugin's main `.php` file or theme's `style.css`. |
| `repository` | `string` | required | Repository locator (`owner/repo` on GitHub; up to 512 bytes for custom sources). |
| `repository_id` | `string` | required | Stable repository ID as a string (GitHub's numeric ID, not `owner/repo`). |
| `provider` | `?string` | `null` | Optional. Defaults to `'github'`, or `'json_manifest'` with `json_manifest()`, or your source's identity with `with_source()` or `with_release_source()`. |
| `channel` | `string` | `'stable'` | `'stable'` or `'prerelease'`. |
| `update_policy` | `string` | `'manual'` | `'manual'`, `'automatic'`, `'forced-off'`, or `'disabled'`. |
| `credentials` | `?callable` | `null` | Request-local callback returning `?string` token. Must be `null` with `json_manifest()`, `with_source()`, or `with_release_source()`. |
| `maximum_artifact_bytes` | `int` | `52428800` | Maximum compressed ZIP size in bytes (50 MiB). |

A plugin or theme folder that's a version-control checkout is never overwritten.

For GitHub, get `repository_id` as a string:

```sh
gh api repos/acme/example-plugin --jq '.id | tostring'
```

### Update policies

- **`manual`:** Shows updates in WordPress for a person to install. They never install automatically.
- **`automatic`:** Lets WordPress install updates automatically, but only from immutable releases, because the files in other releases can be replaced later. On GitHub, turn on immutable releases for the repository. For another host, see [`assurance_facts`](other-hosts.md#assurance_facts). To accept releases that aren't immutable, or have no SHA-256 digest, chain `$registrar->with_allow_mutable_automatic_updates(true)` before `plugin()` or `theme()`.
- **`disabled` and `forced-off`:** No update is offered, and WordPress's normal checks don't contact the release host. A manager plugin can still [check for releases](controlling-updates.md#check-without-offering) when the policy is `disabled`, but not when it's `forced-off`.

## Private repositories

Pass a `credentials` callback when declaring a private GitHub repository in your plugin's main file:

```php
$release_updater = $registrar->plugin(
    plugin_file: __FILE__,
    repository: 'acme/example-plugin',
    repository_id: '123456789',
    credentials: static fn (): ?string => getenv('EXAMPLE_PLUGIN_GITHUB_TOKEN') ?: null
);

$release_updater->register();
```

The callback runs only when a provider request starts, never during `register()`. Returning `null` uses anonymous GitHub access.

**Keep tokens out of source control and out of your release ZIP.** Tokens aren't stored in target state, diagnostics, URLs, or errors. If the callback fails or returns something that isn't a token, the reason is `credential_unavailable`. If GitHub refuses the token, it's `repository_access_unavailable`. Neither falls back to anonymous access.

To check that your token works, use the `manual` or `automatic` policy on a site with direct filesystem access. Call `$release_updater->refresh()`, then `wp_update_plugins()`. In `$release_updater->status()['native']`, `failure_code` should be `null`. If the token is the problem, `candidate_validation_code` is `credential_unavailable` or `repository_access_unavailable`.

## Package headers and release ZIPs

The installed package and every release ZIP must identify the same WordPress package.

### Required headers

In a plugin's main file or a theme's `style.css`:

```text
Plugin Name: Example Plugin
Version: 1.2.3
Requires at least: 6.5
Requires PHP: 8.2
Update URI: https://github.com/acme/example-plugin
```

- `Plugin Name` (or `Theme Name`), `Version`, and `Update URI` are required.
- `Requires PHP` and `Requires at least` are optional; if present, they must be valid and met by the site.
- For child themes, `Template` must stay identical across updates; a standalone theme can't become a child theme or vice versa.
- `Update URI` must be the canonical `https://...` URL with no credentials, port, query string, fragment, release path, or trailing slash.

### Folder names and archive layout

Your plugin or theme folder name, archive root folder, and theme `Template` name must be 1–191 ASCII bytes, starting with a letter or digit followed by letters, digits, `.`, `_`, or `-`. Names are case-sensitive, can't end in `.`, and can't be Windows device names (`con`, `prn`, `aux`, `nul`, `com1`–`com9`, `lpt1`–`lpt9`, with or without an extension). For plugins, `folder/main-file.php` must fit within 255 bytes and the main `.php` filename within 104 bytes.

A release ZIP must contain one top-level folder matching the installed folder, the matching main file or `style.css`, and the bundled library under `vendor/rocketsarenostalgic/wp-release-updater/`:

```text
example-plugin/
├── example-plugin.php
├── LICENSE
└── vendor/
    └── rocketsarenostalgic/
        └── wp-release-updater/
            ├── bootstrap.php
            ├── json-manifest.php
            ├── runtime.php
            ├── runtime-copy.json
            └── src/
```

### Release rules

Every published release must satisfy all of these:

- **Not a draft.** Draft releases are ignored.
- **Supported SemVer tag:** `MAJOR.MINOR.PATCH` or `vMAJOR.MINOR.PATCH`, with optional prerelease suffix such as `1.2.3-beta.1` or `v1.2.3-beta.1`. Build metadata (`+...`) isn't supported. Two-part stable tags such as `v1.3` are read as `1.3.0` (and compare equal to `Version: 1.3`); when both `v1.3` and `v1.3.0` exist, `v1.3.0` is listed first.
- **Channel match:** On `stable`, releases marked prerelease or carrying a prerelease tag suffix are skipped.
- **One uploaded `.zip` asset:** Filename must match letters/digits/`.`/`_`/`-` ending in `.zip` (starting with a letter or digit, max 220 bytes). On GitHub, it must be in `uploaded` state with a `sha256:` digest. GitHub's generated **Source code** archives aren't accepted.
- **Safe ZIP within size bounds:** Default 50 MiB compressed (`maximum_artifact_bytes`), expanded size up to 4× that limit, at most 10,000 entries, max 100:1 compression ratio on entries 128 KiB or larger, no encryption, no symlinks, no path traversal, and no case-colliding paths.
- **Matching headers:** Inside the ZIP, `Version`, `Update URI`, `Plugin Name` / `Theme Name`, and `Template` must match the release and installed package.

Routine update checks and plugin-information reads use host metadata only (zero ZIP downloads). Because GitHub release metadata has no PHP or WordPress requirements, those headers are checked against the freshly downloaded ZIP before WordPress installs it.

### Build and attach the release ZIP in GitHub Actions

Add `.github/workflows/release.yml` to build a clean ZIP from your repository and attach it when you push a version tag such as `v1.2.4`:

```yaml
name: Build release ZIP

on:
  push:
    tags:
      - 'v*'

permissions: {}

jobs:
  release:
    runs-on: ubuntu-24.04
    permissions:
      contents: write
    env:
      PLUGIN_SLUG: example-plugin
      MAIN_FILE: example-plugin.php
      TAG: ${{ github.ref_name }}
    steps:
      - uses: actions/checkout@de0fac2e4500dabe0009e67214ff5f5447ce83dd # v6.0.2
        with:
          persist-credentials: false

      - uses: shivammathur/setup-php@f3e473d116dcccaddc5834248c87452386958240 # 2.37.2
        with:
          php-version: '8.2' # The lowest PHP your plugin supports.
          extensions: zip
          tools: composer:v2

      - name: Build installable ZIP
        run: |
          set -euo pipefail
          VERSION="${TAG#v}"
          if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]; then
            echo "$TAG isn't a supported version tag." >&2
            exit 1
          fi
          HEADER="$(sed -nE 's/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+)[[:space:]]*$/\1/p' "$MAIN_FILE" | sed -n 1p)"
          if [ "$HEADER" != "$VERSION" ]; then
            echo "The Version header in $MAIN_FILE doesn't match $TAG." >&2
            exit 1
          fi
          composer install --no-dev --no-scripts --prefer-dist --no-interaction --no-progress --optimize-autoloader
          rm -rf vendor/bin
          STAGE="$(mktemp -d)"
          mkdir -p "$STAGE/$PLUGIN_SLUG" build
          cp -R "$MAIN_FILE" LICENSE vendor "$STAGE/$PLUGIN_SLUG/"
          if [ -n "$(find "$STAGE/$PLUGIN_SLUG" -type l -print -quit)" ]; then
            echo "Symlinks are not allowed in release ZIPs." >&2
            exit 1
          fi
          (cd "$STAGE" && zip -r "$GITHUB_WORKSPACE/build/${PLUGIN_SLUG}-${VERSION}.zip" "$PLUGIN_SLUG" -x '*/.git*' '*/tests/*')
          rm -rf "$STAGE"

      - name: Create GitHub release with ZIP asset
        env:
          GH_TOKEN: ${{ secrets.GITHUB_TOKEN }}
        run: |
          set -euo pipefail
          VERSION="${TAG#v}"
          PRERELEASE=false
          case "$VERSION" in *-*) PRERELEASE=true ;; esac
          gh release create "$TAG" "build/${PLUGIN_SLUG}-${VERSION}.zip" \
            --verify-tag --title "$TAG" --generate-notes --prerelease="$PRERELEASE"
```

Set `php-version` to the version in your `Requires PHP` header. A ZIP built on a newer PHP can include code that breaks sites on an older one.

Copy any extra plugin directories (such as `includes/` or `assets/`) into `$STAGE/$PLUGIN_SLUG/` in the `cp` line, and make sure the ZIP contains no symlinks.

To check that it worked, open the release on GitHub and confirm that one `example-plugin-<version>.zip` is attached. Download it and run `unzip -l example-plugin-<version>.zip` to confirm that every entry starts with `example-plugin/` and includes `vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php`.

## IDE and PHPStan support

`bootstrap.php` returns an anonymous object so it doesn't load library classes before WordPress finishes loading plugins. To give editors and PHPStan the method signatures, the package includes type stubs in `stubs/`.

- **Editor autocomplete:** Most PHP editors read the `@var` annotation in `bootstrap.php` and offer autocomplete for `$registrar` and the handles it returns.
- **PHPStan:** Add this line to `includes:` in your `phpstan.neon` so PHPStan knows the return type of `require '.../bootstrap.php'` and every method you chain on it:

  ```neon
  includes:
      - vendor/rocketsarenostalgic/wp-release-updater/stubs/phpstan-extension.neon
  ```

- **Release ZIP:** `stubs/` is only for development and is never loaded at runtime. You can leave it out of your release ZIP.

## Why isn't an update offered?

Keep the target handle returned by `plugin()` or `theme()` and inspect it after `after_setup_theme`:

```php
$release_updater->status();
$release_updater->diagnostics();
$release_updater->refresh();
```

- **`status()`** returns `state` (`new`, `queued`, `deferred`, `active`, or `inactive`), `declaration_accepted`, `hooks_registered`, `code`, and `native`. When active, `status()['native']` holds `installed_version`, `candidate_tag`, `candidate_version`, `candidate_header_version`, `candidate_validation_code`, `offered_release_identity`, `offered_version`, `relationship`, `last_check`, `failure_code`, and `last_native_outcome`.
- **`diagnostics()`** returns `state` and a `diagnostics` list of `['code' => string]` entries (at most 16). Call `$registrar->diagnostics()` for request-wide broker state.
- **`refresh()`** clears request-local state and deletes WordPress's `update_plugins` or `update_themes` site transient so WordPress doesn't reuse its 12-hour cache. It doesn't run a check itself; call `wp_update_plugins()` or `wp_update_themes()` afterward when you need fresh results in the same request.

`last_check` is when the updater last looked for releases. It's `null` if something stopped it first, such as the `disabled` policy. Read `failure_code`, `candidate_validation_code`, `offered_version`, and `diagnostics()` to see what happened.

### Common blockers

- **Direct filesystem required:** Only WordPress's `direct` filesystem method is supported. Sites using FTP or SSH stay passive without prompting for credentials.
- **Version-control working copies:** Any target folder containing `.git`, `.svn`, `.hg`, or `.bzr` (file, folder, or symlink) is always refused (`target_is_working_copy`). Parent folders and Composer metadata don't trigger this.
- **Multisite:** Multisite isn't supported at this time. The updater doesn't turn itself off there, and nothing ties your token to one site of the network, so don't call `register()` when `is_multisite()` is `true`.
- **Security boundary:** The updater verifies packages before and after WordPress installs them, but can't isolate other PHP running as the same system user. See [Security when plugins share a copy](architecture.md#security-when-plugins-share-a-copy), [Security boundary and non-goals](architecture.md#security-boundary-and-non-goals), and [Security](../SECURITY.md).

Look up any `code`, `candidate_validation_code`, `failure_code`, or `WP_Error` code in [Failure codes](failure-codes.md).

## Where next

- [Using another release host](other-hosts.md): publish updates from another Git host, S3, R2, or your own server.
- [Failure codes](failure-codes.md): look up every status, diagnostic, and error code.
- [Controlling updates from a manager plugin](controlling-updates.md): check, refresh, offer, install, guard, or observe updates from another plugin.
- [Release-source API](release-sources.md): list, inspect, or download releases without installing them.
- [Architecture and package relationships](architecture.md): runtime selection, locking, and trust boundaries.
