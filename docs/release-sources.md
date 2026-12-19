# Release-source API

**Release updater technical documentation** · Rockets Are Nostalgic

---

This page is for developers who want to list, inspect, or download verified release ZIPs without registering a plugin or theme with WordPress's native updater.

A release source is request-local, registers no update hooks, never installs a package, and leaves scheduling and caching to your application. It works with GitHub out of the box or with any custom host bound via [Using another release host](other-hosts.md).

## List releases

Create the source at top level in your plugin's main file before `plugins_loaded`, then call `list()` after `after_setup_theme` (for example on `init`):

```php
$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$source = $registrar->releases(
    provider: 'github',
    package_type: 'plugin',
    repository: 'acme/example-plugin',
    repository_id: '123456789'
);

add_action('init', static function () use ($source): void {
    if (!function_exists('WP_Filesystem')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if (!WP_Filesystem() || !(($GLOBALS['wp_filesystem'] ?? null) instanceof \WP_Filesystem_Direct)) {
        return;
    }

    $listing = $source->list();
    if (!$listing['ok']) {
        return;
    }

    // Choose from $listing['value']['candidates'].
});
```

To confirm it worked, check `$listing['ok'] === true` and `$listing['code'] === 'releases_listed'` (or `'releases_not_modified'` on a conditional hit). Calling any operation before `after_setup_theme` finishes returns `runtime_not_ready`.

`inspect()` and `acquire()` require WordPress's `direct` filesystem method; `list()` does not. On hosts that use FTP or SSH, don't force `FS_METHOD` from plugin code—the source returns `filesystem_unsupported` without prompting for credentials or contacting the release host.

### `releases()` arguments

| Argument | Type | Default | Meaning |
| --- | --- | --- | --- |
| `provider` | `string` | required | `'github'`, or your custom code with `with_release_source()`. |
| `package_type` | `string` | required | `'plugin'` or `'theme'`. |
| `repository` | `string` | required | Repository locator (`owner/repo` on GitHub; up to 512 bytes for custom sources). |
| `repository_id` | `string` | required | Stable repository ID string (GitHub's numeric ID). |
| `channel` | `string` | `'stable'` | `'stable'` or `'prerelease'`. |
| `credentials` | `?callable` | `null` | Request-local callback returning `?string` token. Must be `null` with `with_release_source()`. |
| `maximum_artifact_bytes` | `int` | `52428800` | Maximum compressed ZIP size in bytes (50 MiB). |
| `rejection_reasons` | `bool` | `false` | When `true`, adds a `rejections` key to every result envelope. |

## Operations and return values

| Call | Success `code` | What it does |
| --- | --- | --- |
| `$source->list(array $conditional = array())` | `releases_listed` or `releases_not_modified` | Fetches bounded candidate metadata (zero ZIP downloads). |
| `$source->inspect(string $release_id, string $expected_tag)` | `release_inspected` | Downloads and validates the full ZIP, deletes it synchronously, and returns release facts plus an opaque `fingerprint`. |
| `$source->acquire(string $release_id, string $expected_tag, ?string $expected_fingerprint = null)` | `release_acquired` | Downloads and validates afresh, verifies `$expected_fingerprint` when provided (`release_changed` if it differs), and returns a controlled temporary artifact. |

Passing `null` (or omitting `$expected_fingerprint`) in `acquire()` runs the same full proof in one pass and returns the fresh `fingerprint` in `value['inspection']`. An empty or malformed string still fails before any network call with `invalid_release`.

**Budget two ZIP downloads if you call `inspect()` and then `acquire()`.** `inspect()` always discards its ZIP before returning, and `acquire()` always downloads fresh bytes. Store and pass `fingerprint` unchanged; don't parse or construct it yourself.

Two-part stable tags such as `v1.3` are listed as version `1.3.0` (matching header `Version: 1.3`); if both `v1.3` and `v1.3.0` exist, `v1.3.0` is listed first.

### What `list()` returns in `value`

- **`candidates`:** Up to 8 releases, highest version first. Each entry has `release_identity`, `tag`, `version`, `prerelease`, `publication_immutable`, `published_at` (UTC ISO-8601), `details_url`, `expected_asset_names` (0–2 `.zip` names), and—when one valid uploaded ZIP can be bound from metadata—`artifact_identity` and `artifact_sha256`.
- **`conditional`:** `['etag' => ?string, 'last_modified' => ?string]`.
- **`not_modified`:** `bool` (`true` on HTTP `304`, with empty `candidates` and `diagnostics: null`).
- **`rate_limit`:** `['limited' => false, 'remaining' => ?int, 'reset_at' => ?int, 'retry_after' => 0]`.
- **`search_exhausted`:** `bool` (`true` if more releases existed beyond the bounded scan).
- **`diagnostics`:** Skipped-release report—`null` on `304` or if more than 40 records were scanned; otherwise `scanned_count` (0–40), `dropped_count` (0–40), `drops` (up to 8 `['release_identity' => ?string, 'tag' => ?string, 'reason' => string]` samples in scan order), and `truncated` (`bool`). Duplicates and valid entries beyond the 8-item cap aren't drops. See [Listing drop reasons](failure-codes.md#listing-drop-reasons).

### What `inspect()` returns in `value`

`value` (also returned as `value['inspection']` by `acquire()`) contains: `fingerprint`, `provider_code`, `target_type`, `repository_locator`, `repository_identity`, `canonical_update_uri`, `channel`, `release_identity`, `tag`, `version`, `commit_identity`, `artifact_identity`, `artifact_filename`, `artifact_size`, `artifact_sha256`, `maximum_artifact_bytes`, `package_root`, `main_file`, `php_runtime_version`, `wordpress_runtime_version`, and `assurance_facts`. `package_root` follows the [package folder name rules](integration.md#folder-names-and-archive-layout). To confirm `inspect()` worked, check `$result['ok'] === true`, `$result['code'] === 'release_inspected'`, and `$result['cleanup_status'] === 'complete'`.

## Result envelope and rejection reasons

Every operation returns these five keys (plus `rejections` when created with `rejection_reasons: true`):

| Key | Value |
| --- | --- |
| `ok` | `bool` |
| `code` | Success code above, or one of the 16 [release-source failure codes](failure-codes.md#release-source-codes). |
| `value` | Result array on success, or `null` on failure. |
| `retry_after` | Integer `1`–`86400` seconds or `null` on `rate_limited`; always `null` otherwise. |
| `cleanup_status` | `not_applicable`, `complete`, `retained`, or `failed`. |
| `rejections` | Opt-in only. `null` except on `package_incompatible` in `inspect()` or `acquire()`, where it holds up to 16 `['reason' => string, 'detail' => ?string]` items in check order. |

Asset problems found before the download are listed together, and so are header problems found in the ZIP. An error that stops the later checks, such as a draft release or an unreadable ZIP, is listed on its own. Each `detail` is screened printable ASCII (up to 120 bytes) or `null`—it comes from publisher tags or headers, so escape it on output. Treat any unknown `reason` as `package_incompatible`. See [Opt-in rejection reasons](failure-codes.md#opt-in-rejection-reasons) for all 31 reasons.

## Conditional listing and caching

Save `value['conditional']` in your own storage and pass `['etag' => ..., 'last_modified' => ...]` to the next `list()` call. A `304` response returns `releases_not_modified` without re-scanning candidates.

Scope any cached candidates, conditional headers, or retained `fingerprint` to the provider, `repository_id`, and `package_type`—never reuse them across repositories just because a tag matches.

## Copy and discard an acquired artifact

Run this inside an `init` or later callback (after `after_setup_theme`, with `WP_Filesystem_Direct` ready). Supply a ready `$source`, `$release_id`, `$tag`, `$fingerprint` from `inspect()`, and an existing writable private `$application_storage_directory` owned by your application:

```php
$application_owned_path = $application_storage_directory . '/prepared-release.zip';

$acquisition = $source->acquire(
    release_id: $release_id,
    expected_tag: $tag,
    expected_fingerprint: $fingerprint
);

if (!$acquisition['ok']) {
    return;
}

$artifact = $acquisition['value']['artifact'];
$facts = $acquisition['value']['inspection'];
$created_application_copy = false;

try {
    $artifact->inspect(static function (string $path) use ($application_owned_path, $facts, &$created_application_copy): void {
        $input = fopen($path, 'rb');
        if (false === $input) {
            throw new \RuntimeException('Unable to open verified artifact.');
        }

        $output = fopen($application_owned_path, 'xb');
        if (false === $output) {
            fclose($input);
            throw new \RuntimeException('Unable to create application copy.');
        }
        $created_application_copy = true;

        try {
            stream_copy_to_stream($input, $output, $facts['artifact_size']);
        } finally {
            fclose($input);
            fclose($output);
        }

        if (hash_file('sha256', $application_owned_path) !== $facts['artifact_sha256']) {
            throw new \RuntimeException('Application copy did not preserve the verified digest.');
        }
    });

    if (!$artifact->discard()) {
        throw new \RuntimeException('Updater-owned artifact cleanup failed.');
    }
} catch (\Throwable $failure) {
    try {
        $artifact->discard();
    } catch (\Throwable) {
        // Preserve the primary failure.
    }
    if ($created_application_copy) {
        @unlink($application_owned_path);
    }
    throw $failure;
}
```

Opening your destination with `xb` refuses to overwrite an existing file, and error cleanup deletes it only if this call created it. To verify it worked, confirm `$acquisition['ok'] === true`, `$artifact->discard() === true`, and `hash_file('sha256', $application_owned_path) === $facts['artifact_sha256']`.

The artifact object exposes four methods: `inspect(callable $fn)`, `discard(): bool`, `sha256(): string`, and `size(): int`. It can't be cloned or serialized. **Never save, rename, or modify `$path` outside `inspect()`.** Guard failures throw `RuntimeException` with code `1001` (file changed or unavailable), `1002` (runtime unavailable), or `1003` (artifact already busy).

Treat `cleanup_status: 'failed'` or `$artifact->discard() === false` as an operational fault—the updater couldn't confirm its temporary file was removed.

## Where next

- [Using another release host](other-hosts.md): list and download releases from a host other than GitHub.
- [Failure codes](failure-codes.md): every release-source failure code, rejection reason, and listing drop reason.
- [Integrating the release updater](integration.md): connect a plugin or theme to WordPress's native updater.
- [Controlling updates from a manager plugin](controlling-updates.md): check, offer, or install exact releases on registered targets.
