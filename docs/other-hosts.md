# Using another release host

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this page when your plugin or theme releases aren't on GitHub: they're on another Git host, in S3 or R2, in a private registry, or on your own server.

You write two functions. `list_releases()` says which releases exist, and `resolve_release()` describes one of them and says where its ZIP is. The updater does the rest: it downloads the ZIP, checks its size, digest, contents, and headers, and deletes its temporary files.

## Complete example

This example reads a JSON file that you publish on your own server. The file's format is up to you, because your functions are the only code that reads it. This one looks like this:

```json
{
  "package_id": "pkg-example-plugin",
  "releases": [
    {
      "id": "rel-200",
      "tag": "v2.0.0",
      "prerelease": false,
      "published_at": "2026-01-15T12:00:00Z",
      "details_url": "https://releases.example.com/acme/example-plugin/v2.0.0",
      "asset_id": "asset-200",
      "filename": "example-plugin-2.0.0.zip",
      "size": 48213,
      "sha256": "<64 lowercase hex characters>",
      "zip_url": "https://cdn.example.com/acme/example-plugin-2.0.0.zip"
    }
  ]
}
```

Put this at top level in your plugin's main file (`wp-content/plugins/example-plugin/example-plugin.php`) before `plugins_loaded`, with `Update URI: https://releases.example.com/acme/example-plugin` in the header:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$fetch_manifest = static function (array $headers = []): array {
    $res = wp_safe_remote_get(
        'https://releases.example.com/acme/example-plugin/releases.json',
        ['headers' => $headers, 'timeout' => 10]
    );
    if (is_wp_error($res)) {
        return ['ok' => false, 'code' => 'operation_failed'];
    }
    $status = (int) wp_remote_retrieve_response_code($res);
    if (304 === $status) {
        return ['ok' => true, 'not_modified' => true, 'candidates' => []];
    }
    if (401 === $status || 403 === $status) {
        return ['ok' => false, 'code' => 'repository_access_unavailable'];
    }
    if (429 === $status) {
        return ['ok' => false, 'code' => 'rate_limited', 'retry_after' => 60];
    }
    $data = 200 === $status ? json_decode((string) wp_remote_retrieve_body($res), true) : null;
    if (!is_array($data)) {
        return ['ok' => false, 'code' => 'operation_failed'];
    }
    return [
        'ok' => true,
        'data' => $data,
        'conditional' => [
            'etag' => wp_remote_retrieve_header($res, 'etag') ?: null,
            'last_modified' => wp_remote_retrieve_header($res, 'last-modified') ?: null,
        ],
    ];
};

$list_releases = static function (array $conditional, bool $asset_binding) use ($fetch_manifest): array {
    $res = $fetch_manifest(array_filter([
        'If-None-Match' => $conditional['etag'],
        'If-Modified-Since' => $conditional['last_modified'],
    ]));
    if (!$res['ok'] || !empty($res['not_modified'])) {
        return $res;
    }
    $candidates = [];
    foreach ($res['data']['releases'] ?? [] as $item) {
        $entry = [
            'release_identity' => (string) $item['id'],
            'tag' => (string) $item['tag'],
            'prerelease' => (bool) ($item['prerelease'] ?? false),
            'publication_immutable' => false,
            'published_at' => (string) $item['published_at'],
            'details_url' => (string) $item['details_url'],
            'expected_asset_names' => [(string) $item['filename']],
        ];
        if ($asset_binding) {
            $entry['artifact_identity'] = (string) $item['asset_id'];
            $entry['artifact_sha256'] = $item['sha256'] ?? null;
        }
        $candidates[] = $entry;
    }
    return ['ok' => true, 'conditional' => $res['conditional'], 'candidates' => $candidates];
};

$resolve_release = static function (string $release_identity, ?string $expected_tag) use ($fetch_manifest): array {
    $res = $fetch_manifest();
    if (!$res['ok']) {
        return $res;
    }
    foreach ($res['data']['releases'] ?? [] as $item) {
        if ((string) $item['id'] !== $release_identity) {
            continue;
        }
        $sha256 = is_string($item['sha256'] ?? null) ? $item['sha256'] : null;
        return [
            'ok' => true,
            'repository_identity' => (string) $res['data']['package_id'],
            'release_identity' => (string) $item['id'],
            'tag' => (string) $item['tag'],
            'prerelease' => (bool) ($item['prerelease'] ?? false),
            'details_url' => (string) $item['details_url'],
            'commit_identity' => null,
            'artifact_filename' => (string) $item['filename'],
            'artifact_identity' => (string) $item['asset_id'],
            'artifact_size' => is_int($item['size'] ?? null) ? $item['size'] : null,
            'artifact_sha256' => $sha256,
            'assurance_facts' => [
                'exact_artifact_identity' => true,
                'exact_commit_identity' => false,
                'exact_reacquisition_supported' => true,
                'exact_release_identity' => true,
                'provenance_verified' => false,
                'publication_immutable' => false,
                'repository_identity_stable' => true,
                'trusted_digest_source' => null !== $sha256,
            ],
            'download' => [
                'url' => (string) $item['zip_url'],
                'allowed_origins' => ['https://cdn.example.com'],
                'headers' => ['Accept' => 'application/octet-stream'],
                'authorize' => static fn (string $url): ?array => ($token = getenv('EXAMPLE_RELEASE_TOKEN'))
                    ? ['Authorization' => 'Bearer ' . $token]
                    : null,
            ],
        ];
    }
    return ['ok' => false, 'code' => 'release_unavailable'];
};

$release_updater = $registrar
    ->with_release_source(
        source_identity: 'acme-manifest',
        web_origin: 'https://releases.example.com',
        list_releases: $list_releases,
        resolve_release: $resolve_release
    )
    ->plugin(
        provider: 'custom',
        plugin_file: __FILE__,
        repository: 'acme/example-plugin',
        repository_id: 'pkg-example-plugin',
        channel: 'stable',
        update_policy: 'manual'
    );

$release_updater->register();
```

Confirm `$release_updater->status()['code'] === 'target_active'` after `after_setup_theme`, then call `refresh()` and `wp_update_plugins()`. The new version appears in **Plugins**. `with_release_source()` also works with `theme()` and `releases()`.

People install these updates by hand, because the example doesn't claim that releases are immutable. Claim it only if your host really prevents a published file from being replaced. See [`assurance_facts`](#assurance_facts).

## Binding with `with_release_source()`

```text
$registrar->with_release_source(
    string $source_identity,
    string $web_origin,
    callable $list_releases,
    callable $resolve_release,
    ?string $canonical_update_uri = null
): object
```

Returns a cloned registrar; call `plugin()`, `theme()`, or `releases()` on that clone.

Opaque IDs (`repository_id`, `release_identity`, `artifact_identity`, `commit_identity`) are 1–191 UTF-8 bytes without whitespace or control characters. Origins are `https://<host>` with a multi-label host name (no port, path, query, fragment, trailing slash, IP, `localhost`, or Punycode `xn--`).

| Argument | Rules |
| --- | --- |
| `source_identity` | 1–184 opaque bytes. |
| `web_origin` | Canonical `https://<host>` (max 261 bytes). |
| `list_releases` | Callable returning the list envelope. |
| `resolve_release` | Callable returning one release and download descriptor. |
| `canonical_update_uri` | Optional `https://<web_origin-host>/<path>` (max 2,048 bytes, no dot segments). Defaults to `$web_origin . '/' . $repository`. |

Paired declaration rules:

- **Keep `credentials: null`.** Passing both fails registration; put auth in your callbacks and `download.authorize`.
- **Lowercase `provider`:** starts with `a–z`, up to 32 letters, digits, `_`, or `-`.
- **Stable `repository_id`:** `repository` allows 512 bytes; set `canonical_update_uri` if `$web_origin . '/' . $repository` isn't a valid or short `Update URI`.
- **Same closures (`===`)** and `Update URI` are required on duplicate registrations.

## `list_releases()` answers

```text
list_releases( array $conditional, bool $asset_binding ): array
```

`$conditional` holds `etag` and `last_modified` (`?string`). `$asset_binding` is `true` when asset identity and digest fields are requested.

### Success (`ok: true`)

| Key | Rules |
| --- | --- |
| `candidates` | Required unless `not_modified: true`. Up to 8 valid items kept, highest version first (three-part tag before two-part, then `release_identity`); over 8 sets `search_exhausted: true`. |
| `not_modified`, `search_exhausted` | Optional booleans (default `false`). |
| `conditional` | Optional `etag` (<= 512 bytes) and `last_modified` (IMF-fixdate <= 128 bytes). |
| `rate_limit` | Optional `limited`, `remaining`, `reset_at`, `retry_after`; `limited: true` reports `rate_limited`. |

### Candidate keys

| Key | Rules |
| --- | --- |
| `release_identity` | Required stable opaque ID. |
| `tag` | Required SemVer tag (`1.2.3`, `v1.2.3`, two-part stable `v1.2`, optional `-prerelease`, no `+build`). |
| `prerelease`, `publication_immutable` | Required booleans (prerelease tags also count as prerelease). |
| `published_at` | Required ISO-8601 `Z` or `±HH:MM` timestamp (max 64 bytes). |
| `details_url` | Required `https://<web_origin-host>/<path>` (non-empty path, max 2,048 bytes, no port/userinfo/query/fragment). |
| `draft` | Optional `bool` (default `false`; `true` drops the row). |
| `version` | Optional `?string`; must equal the tag's version if set. |
| `expected_asset_names` | Optional list of safe `.zip` names (up to 2 kept). |
| `artifact_identity`, `artifact_sha256` | Optional opaque ID and 64-char lowercase hex (or `null`); kept when `$asset_binding` is `true`. |

### Failure (`ok: false`)

| Key | Rules |
| --- | --- |
| `code` | Required: `credential_unavailable`, `repository_access_unavailable`, `repository_identity_changed`, `rate_limited`, `plan_feature_unavailable`, `release_unavailable`, `operation_failed`, or `runtime_unavailable` (others become `operation_failed`). |
| `retry_after` | Optional `1`–`86400` seconds or `null` (with `rate_limited`). |
| `rejections`, `fault` | Optional rejection list (`['reason', 'detail']`) or fault keys (`reason`, `detail`, `http_status`, `retry_after`, `reset_at`, `remaining`, `credential_present`). |

## `resolve_release()` answers

```text
resolve_release( string $release_identity, ?string $expected_tag ): array
```

Failure envelopes also allow `package_incompatible` and `invalid_release`. Success (`ok: true`):

| Key | Rules |
| --- | --- |
| `repository_identity` | Required; must match `repository_id` (else `repository_identity_changed`). |
| `release_identity`, `tag` | Required; must match `$release_identity` and non-null `$expected_tag` (valid SemVer). |
| `prerelease`, `draft` | `prerelease` required `bool`; `draft` optional `bool` (default `false`; `true` rejects as `release_draft`). |
| `details_url` | Required; same origin and URL rules as `list_releases()`. |
| `commit_identity` | Optional `?string` opaque ID; required if `exact_commit_identity` is `true`. |
| `artifact_filename`, `artifact_identity` | Required safe `.zip` name (letter/digit start, max 220 bytes) and opaque ID. |
| `artifact_size`, `artifact_sha256` | Optional positive `int` (<= `maximum_artifact_bytes`) and 64-char lowercase hex, or `null`. |
| `assurance_facts`, `download` | Required arrays below. |

### `assurance_facts`

| Key | Requirement |
| --- | --- |
| `repository_identity_stable`, `exact_release_identity`, `exact_artifact_identity`, `exact_reacquisition_supported` | All four must be `true` to allow installs. |
| `exact_commit_identity` | `true` (with `commit_identity`) required for default automatic updates. |
| `trusted_digest_source` | **Must equal `null !== $artifact_sha256`** (else `package_incompatible`). |
| `publication_immutable`, `provenance_verified` | Forced `false` when `artifact_sha256` is `null`; required `true` for default automatic updates. |

### `download` and redirects

| Key | Rules |
| --- | --- |
| `url` | Required HTTPS URL on port 443 (max 4,096 bytes), no userinfo, fragment, control chars, or `\`; origin in `allowed_origins`. Expired signed URLs (`se`, `expires`, `x-amz-date`/`x-amz-expires`) fail with `signed_url_expired`. |
| `allowed_origins` | Required list of 1–8 canonical `https://<host>` origins. |
| `headers` | Optional. **Only** `Accept` (safe MIME value, max 1,024 bytes, no control chars or duplicates). |
| `authorize` | Optional callable receiving `$url` once before temp-file allocation. Returns `null`, `[]`, or **only** `Authorization` (`Bearer`, `Basic`, or `token`) and/or `Private-Token` (max 4,096 printable ASCII bytes each). Any other header or exception fails with `credential_unavailable`. |

Downloads time out at 120 seconds and follow `301`/`302`/`303`/`307`/`308` redirects up to 5 hops over public HTTPS. A redirect to a different host is followed, but your token isn't sent there: `Authorization`, `Private-Token`, and `Accept` are dropped for the rest of the download.

## Failure text rules

Optional `detail` strings in `rejections` or `fault` are screened whole and dropped to `null` if they break any rule:

- Max 120 printable ASCII bytes (no newlines, tabs, or non-ASCII).
- No tokens, passwords, auth headers, URLs, paths, hashes, markup, or raw exception messages.
- Use short plain labels (`found 1.2.0, expected 1.2.3`) or `null`.

## Where next

- [Integrating the release updater](integration.md): headers, ZIP layout, and WordPress settings.
- [Release-source API](release-sources.md): list, inspect, or download without installing.
- [Failure codes](failure-codes.md): every error, rejection, and fault code.
