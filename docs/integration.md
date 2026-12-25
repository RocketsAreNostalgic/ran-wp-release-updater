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
    repository_id: '123456789'
);

$release_updater->register();
```

For an active theme, put the equivalent call in `functions.php` (for example `wp-content/themes/example-theme/functions.php`):

```php
$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar->theme(
    stylesheet_file: __DIR__ . '/style.css',
    repository_id: '987654321'
);

$release_updater->register();
```

An inactive theme doesn't run its own PHP, so register it from an active plugin instead.

**Don't defer registration to `plugins_loaded` or later.** When several plugins bundle different versions of this library, the updater waits until `after_setup_theme` (priority `PHP_INT_MAX`) to select the highest compatible copy for the site's PHP and WordPress versions. Registering too late misses selection or defers your target until the next request. See [Architecture and package relationships](architecture.md#physical-runtime-selection) for how runtime selection and the full update lifecycle work.

`register()` is passive: it resolves no credentials, contacts no host, and reads no archives. It returns `true` when your target is queued. Your settings are checked later, at `after_setup_theme`, so `true` doesn't mean they're valid. `status()['code']` is `target_queued` until then. Afterward, it's `target_active` if your target is live, or a code that says why it was rejected. After `after_setup_theme` runs, check `$release_updater->status()['code'] === 'target_active'` to confirm your target is live.

## Configuration options

`plugin()` and `theme()` accept the same settings (with `plugin_file` vs. `stylesheet_file`):

| Argument | Type | Default | Meaning |
| --- | --- | --- | --- |
| `plugin_file` / `stylesheet_file` | `string` | required | Absolute path to your plugin's main `.php` file or theme's `style.css`. |
| `repository` | `?string` | `null` | Read from the installed package's `Update URI`. Pass it, with `canonical_update_uri`, if that address isn't your host's address followed by the repository (for example, a sub-path-mounted Git host). |
| `repository_id` | `?string` | `null` | Required, except with `json_manifest()`, where it defaults to the package's folder name. |
| `provider` | `?string` | `null` | Optional. Defaults to `'github'`, or `'json_manifest'` with `json_manifest()`, or your source's identity with `with_source()` or `with_release_source()`. |
| `channel` | `string` | `'stable'` | `'stable'` or `'prerelease'`. |
| `update_policy` | `string` | `'manual'` | `'manual'`, `'automatic'`, `'forced-off'`, or `'disabled'`. |
| `credentials` | `?callable` | `null` | Request-local callback returning `?string` token. Must be `null` with `json_manifest()`, `with_source()`, or `with_release_source()`. |
| `maximum_artifact_bytes` | `int` | `52428800` | Maximum compressed ZIP size in bytes (50 MiB). |
| `show_check_link` (`plugin()` only) | `bool` | `true` | Shows a capability- and nonce-checked **Check for updates** link in the Plugins screen row meta. Set `false` if your host plugin provides its own UI. |
| `icons` (`plugin()` only) | `array<string,string>` | `[]` | Optional icon URLs (`'1x'`, `'2x'`, `'svg'`) for **View details**. Allows `https://` or same-site `plugins_url()` / `content_url()` URLs (recommended: `plugins_url(...)`). |
| `banners` (`plugin()` only) | `array<string,string>` | `[]` | Optional banner URLs (`'low'`, `'high'`) for **View details**. Uses the same URL rules as `icons`. |

Use named arguments whenever you pass options (except single-argument `plugin( __FILE__ )` with `json_manifest()`). Only `null` triggers inference/defaulting; passing `''` fails closed immediately. Optional PHP extensions `ext-mbstring` and `ext-intl` are not required, though `ext-mbstring` helps multibyte handling in WordPress admin environments.

A plugin or theme folder that's a version-control checkout is never overwritten.

For GitHub, get `repository_id` as a string (needs the GitHub CLI, signed in for a private repo):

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

**Use a token that can only read one repository.** On GitHub, create a fine-grained token with read-only **Contents** access to that repository, and give it an expiry date. Avoid classic tokens: for private repositories they can also write, and they cover every repository you can reach. If a read-only token is stolen, it can expose your code, but it can't be used to publish a release.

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
- `Requires PHP` and `Requires at least` are optional; if present, they must be valid and met by the site. Write a plain version number, such as `8`, `8.2`, or `8.2.0` (a trailing fourth `.0`, such as `6.5.1.0`, is also accepted). Anything else, such as `>=8.2`, is refused. WordPress pre-releases count as their final version, so `6.7-RC1` meets `Requires at least: 6.7`.
- For child themes, `Template` must stay identical across updates; a standalone theme can't become a child theme or vice versa.
- `Update URI` must be the canonical `https://...` URL with no credentials, port, query string, fragment, release path, or trailing slash.
- Header parsing and duplicate-header checks scan the full first 8 KiB of the main file or `style.css` (including later comment blocks, even after code), matching WordPress `get_file_data()`. Keep each header key once in the first 8 KiB and avoid `Version:`/`Author:`-style lines in later comments (`@version` and `@author` PHPDoc tags without a colon are fine); an installed package with a duplicate header in the first 8 KiB can't update itself out of it.

### Folder names and archive layout

Your plugin or theme folder name, archive root folder, and theme `Template` name must be 1–191 ASCII bytes, starting with a letter or digit followed by letters, digits, `.`, `_`, or `-`. Names are case-sensitive, can't end in `.`, and can't be Windows device names (`con`, `prn`, `aux`, `nul`, `com0`–`com9`, `lpt0`–`lpt9`, with or without an extension). For plugins, `folder/main-file.php` must fit within 255 bytes and the main `.php` filename within 104 bytes.

A release ZIP must contain one top-level folder matching the installed folder, the matching main file or `style.css`, and the bundled library under `vendor/rocketsarenostalgic/wp-release-updater/`. A plugin ZIP can have only one top-level `.php` file with a `Plugin Name:` header:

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
- **Safe ZIP within size bounds:** Default 50 MiB compressed (`maximum_artifact_bytes`), expanded size up to 4× that limit, at most 10,000 entries, max 100:1 compression ratio on entries 128 KiB or larger, no encryption, no symlinks, no path traversal, no `.git`, `.svn`, `.hg`, or `.bzr` directly inside the package folder, and no case-colliding paths.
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

## Release notes, View details modal, and admin tools

### Default View details modal

When an update is available for a registered plugin, clicking **View version … details** in the update notice (`plugins_api`) populates the modal with plugin headers, `last_updated`, optional `icons`/`banners`, and a formatted `sections['changelog']` with zero external dependencies (plugins only):

- **Supported Markdown subset:** `##`, `###`, and `####` headings, `-` and `*` bullet lists, paragraphs, inline `` `code` ``, `**bold**`, and `https://` links (`[text](https://...)` with `rel="noopener noreferrer"`).
- **Unsupported syntax and raw HTML:** Escaped as literal plain text.
- **Size limit and truncation:** Release notes (and `releases.json` `changelog_html`) are capped at **16,384 bytes (16 KiB)** and truncate cleanly on a UTF-8 boundary with an ellipsis (`…`). When a valid `https://` release link is present, Markdown notes always include a **View full release notes** link; `changelog_html` appends it only when truncated. Because `details_url` defaults to your `Update URI` when omitted, set `details_url` to a real release page if you want that link to point there.
- **Remote images blocked by default:** `<img>` tags in remote release notes and `releases.json` `changelog_html` are always stripped before any filter runs so viewing details never triggers unconsented requests to third-party servers.
- **Never blocks updates:** Malformed, HTML-laden, or oversized release notes never fail discovery, admission, or installation.

### Enriching View details (`ran_wp_release_updater_package_details_v1`)

To add custom tabs (such as an FAQ), richer Markdown rendering, or icons/banners from PHP code installed on the site, hook `ran_wp_release_updater_package_details_v1`:

```php
add_filter(
    'ran_wp_release_updater_package_details_v1',
    static function ( object $details, array $context ): object {
        if ( 'acme/acme.php' !== $context['package_file'] ) {
            return $details;
        }
        $details->sections['faq'] = '<p>FAQ</p><img src="' . plugins_url( 'acme/local.png' ) . '" alt="Local" />';
        $details->icons           = array( '1x' => plugins_url( 'acme/icon-128.png' ) );
        return $details;
    },
    10,
    2
);
```

- **Arguments and timing:** Runs inside WordPress's `plugins_api` (`plugin_information`) request with `( object $details, array $context )`. `$context` is read-only and contains `package_type`, `package_file`, `slug`, `version`, `release_url`, and `raw_notes`. Always guard on `$context['package_file']` so coexisting plugins bundling this library don't alter each other's modals.
- **Post-filter sanitization:** Every string in `$details->sections` is re-sanitized through `wp_kses()` with the allowlist `h2`, `h3`, `h4`, `p`, `ul`, `ol`, `li`, `code`, `pre`, `strong`, `em`, `blockquote`, `br`, `a[href]` (`https://` links only, with `rel="noopener noreferrer"` enforced and other attributes stripped), plus `img[src,alt]` from callback sections.
- **Images, icons, banners, and homepage:** Callback `<img>` `src` values and `icons`/`banners` accept `https://` URLs or URLs on the site's own host and port (`plugins_url()` / `content_url()`, including `http://` on local development sites). Image, icon, and banner URLs containing parentheses, quotes, spaces, semicolons, braces, or angle brackets are rejected. Use `plugins_url()` for local icons and banners. Base64 `data:` images don't work because WordPress's `wp_kses()` strips them, and `homepage` stays `https://` only. Note that a callback which runs `$context['raw_notes']` through its own Markdown parser will also render any `https://` images present in those notes, causing the admin's browser to contact the servers hosting them.
- **Immutable fields:** After the filter runs, the updater always restores `slug`, `version`, `download_link`, and `external = true`.

### Site Health, Plugins Check link, and WP-CLI

- **Site Health:** Registers one direct status test (`ran_wp_release_updater_status`) under **Tools → Site Health** (including scheduled `DOING_CRON` checks) reporting runtime conflicts, inactive or rejected targets (such as a missing `repository_id`), and the code (plus any distinct failure reason, such as `binding_fence_lost: core_lock_invalid`) from each package's last failed check or update. Because that summary lives on WordPress's update transient, an install or check failure clears when a verified install completes, the next check runs, or WordPress or another plugin clears the update transient; use `ran_wp_release_updater_operation_failed_v1` to keep a lasting record.
- **Plugins row link:** Adds a capability- and nonce-checked **Check for updates** link in the Plugins list table row meta (pass `show_check_link: false` to `plugin()` to hide it).
- **WP-CLI:** When `WP_CLI` is active, registers `wp ran-release-updater status` (zero overhead on web requests) to print the elected runtime copy and enrolled target status table.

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
- **`refresh()`** clears request-local state and removes only this target's cached entries and ETag from WordPress's `update_plugins` or `update_themes` site transient, leaving other plugins and themes untouched. It doesn't contact the release host itself; call `wp_update_plugins()` or `wp_update_themes()` afterward when you need WordPress to check again in the same request, or use [`ran_wp_release_updater_refresh_target_v1`](controlling-updates.md#refresh-one-targets-cached-offer) to run one target's check immediately.

`last_check` is when the updater last looked for releases. It's `null` if something stopped it first, such as the `disabled` policy. Read `failure_code`, `candidate_validation_code`, `offered_version`, and `diagnostics()` to see what happened.

### Common blockers

- **Direct filesystem and file modifications required:** Only WordPress's `direct` filesystem method is supported (sites using FTP or SSH stay passive without prompting for credentials). Sites that disable file modifications (`DISALLOW_FILE_MODS` or the `file_mod_allowed` filter returning `false`) refuse installs, automatic updates, and guarded `WP_CONTENT_DIR` temporary-directory creation fail-closed.
- **Version-control working copies and symlinked package folders:** Any target folder containing `.git`, `.svn`, `.hg`, or `.bzr` (file, folder, or symlink), or any package directory that is itself a symlink, is always refused (`target_is_working_copy`). Parent folders and Composer metadata don't trigger this.
- **Multisite:** Single-site installations are the primary target; multisite support is in beta (it should work, but isn't thoroughly tested yet). The updater doesn't turn itself off on multisite and honors network update capabilities (`update_plugins` / `update_themes`), and your token isn't tied to one site of the network, so check who can reach it before you enable the updater there.
- **Security boundary:** The updater verifies packages before and after WordPress installs them, but can't isolate other PHP running as the same system user. See [Security when plugins share a copy](architecture.md#security-when-plugins-share-a-copy), [Security boundary and non-goals](architecture.md#security-boundary-and-non-goals), and [Security](../SECURITY.md).

Look up any `code`, `candidate_validation_code`, `failure_code`, or `WP_Error` code in [Failure codes](failure-codes.md).

## Where next

- [Using another release host](other-hosts.md): publish updates from another Git host, S3, R2, or your own server.
- [Failure codes](failure-codes.md): look up every status, diagnostic, and error code.
- [Controlling updates from a manager plugin](controlling-updates.md): check, refresh, install, guard, or observe updates from another plugin.
- [Release-source API](release-sources.md): list, inspect, or download releases without installing them.
- [Architecture and package relationships](architecture.md): runtime selection, locking, and trust boundaries.
