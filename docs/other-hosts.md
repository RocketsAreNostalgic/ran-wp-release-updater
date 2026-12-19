# Using another release host

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this page when your plugin or theme releases aren't on GitHub: they're in S3 or R2, on a CDN or your own server, on another Git host (GitLab, Bitbucket, Gitea), or in a private package registry.

Pick the tier that fits your host:

1. **Static JSON manifest (`json_manifest()`)** — built in, zero custom HTTP code. Publish one `releases.json` alongside your ZIPs on HTTPS.
2. **Custom API provider (`with_source()` or `with_release_source()`)** — pass a reusable plain PHP class (zero library imports) or two inline closures when you talk to another host's API. The updater handles downloading, redirect auth stripping, SHA-256 verification, ZIP safety, header matching, and temp-file cleanup.

## Static JSON manifest (`json_manifest()`)

Publish a `releases.json` file on HTTPS:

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

$release_updater = $registrar
    ->json_manifest(
        manifest_url: 'https://releases.example.com/acme/example-plugin/releases.json',
        allowed_download_origins: array( 'https://cdn.example.com' ),
        // Only needed if your manifest or same-origin ZIPs require a Bearer token.
        credentials: static function (): ?string {
            $token = getenv( 'EXAMPLE_RELEASE_TOKEN' );
            return is_string( $token ) && '' !== trim( $token ) ? trim( $token ) : null;
        }
    )
    ->plugin(
        plugin_file: __FILE__,
        repository: 'acme/example-plugin',
        repository_id: 'pkg-example-plugin'
    );

$release_updater->register();
```

Signature:

```text
$registrar->json_manifest(
    string $manifest_url,
    array $allowed_download_origins = [],
    ?callable $credentials = null,
    ?string $canonical_update_uri = null
): object
```

Built-in rules and defaults:

- **`Update URI` origin:** Your plugin or theme header's `Update URI` must share the manifest URL's HTTPS origin (defaults to `<manifest-origin>/<repository>`). Put S3/R2 buckets behind your own custom domain rather than shared `*.r2.dev` or `s3.amazonaws.com` hosts so `Update URI` stays under an origin you control.
- **Manifest fields:** `id`, `tag`, `published_at`, `filename`, and `zip_url` are required per release; `prerelease` (default `false`), `details_url` (defaults to the effective `Update URI`), `asset_id` (defaults to `'manifest:' . hash('sha256', "$id\0$filename")`), `size`, `sha256`, `commit_identity`, and `draft` are optional. `package_id` must match `repository_id` on both listing and resolution (`repository_identity_changed` otherwise).
- **Download origins:** The manifest's origin is automatically unioned with `allowed_download_origins` (up to 8 unique HTTPS origins total), so same-origin ZIPs need no extra `allowed_download_origins`.
- **Transport and caching:** Manifest fetches enforce `redirection => 0`, a 1 MiB response cap (`response_too_large`), `If-None-Match` / `If-Modified-Since` `304` handling with per-request conditional caching between list and resolve, and accurate `401`/`403`/`429` (`Retry-After`) classification.
- **Same-origin-only Hop-1 `Bearer` auth:** When `credentials` returns a token, `Authorization: Bearer <token>` is sent on the manifest request and on Hop-1 ZIP downloads **only** when the ZIP URL has the exact same HTTPS origin as `$manifest_url` and carries no presigned query parameters (`X-Amz-*`, `X-Goog-*`, `se`, `Expires`, `Signature`, `sig`, `AWSAccessKeyId`). Cross-origin CDNs and presigned bucket URLs never receive your token.
- **Provider default & assurance:** `provider` defaults to `'json_manifest'`. Static manifests never assert `provenance_verified` or `publication_immutable`; see [Automatic updates](#automatic-updates) below to opt into automatic updates.

### Automatic updates

Updates are installed by hand (`update_policy: 'manual'`) by default. To let WordPress install updates automatically from a JSON manifest or another mutable host, set `update_policy: 'automatic'` and opt in with `with_allow_mutable_automatic_updates(true)`:

```php
$release_updater = $registrar
    ->json_manifest(
        manifest_url: 'https://releases.example.com/acme/example-plugin/releases.json',
        allowed_download_origins: array( 'https://cdn.example.com' ),
        credentials: static function (): ?string {
            $token = getenv( 'EXAMPLE_RELEASE_TOKEN' );
            return is_string( $token ) && '' !== trim( $token ) ? trim( $token ) : null;
        }
    )
    ->with_allow_mutable_automatic_updates( true )
    ->plugin(
        plugin_file: __FILE__,
        repository: 'acme/example-plugin',
        repository_id: 'pkg-example-plugin',
        update_policy: 'automatic'
    );

$release_updater->register();
```

You need this on any host without immutable releases or SHA-256 digests. The risk is that someone could replace a ZIP after you publish it, and sites would install the new file without anyone checking. Limit who can change files on your host.

If your custom host does prevent a published file from being replaced, report that in [`assurance_facts`](#assurance_facts) instead (set both facts to `true`, and return `commit_identity` and `artifact_sha256`).

## Custom API provider object (`with_source()`)

When you integrate another host's API (GitLab, Bitbucket, Gitea, or a private registry), put your host logic in a plain PHP class with four public methods — **no `RAN\WPReleaseUpdater\*` imports or base class required** — and pass an instance to `with_source()`:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

final class ExampleReleaseHost {
    public function __construct(
        private string $manifest_url,
        private string $download_origin
    ) {}

    public function source_identity(): string {
        return 'acme_api';
    }

    public function web_origin(): string {
        return 'https://releases.example.com';
    }

    public function list_releases( array $conditional ): array {
        $data = $this->fetch_manifest( $conditional );
        if ( ! $data['ok'] || ! empty( $data['not_modified'] ) ) {
            return $data;
        }
        $candidates = array();
        foreach ( $data['data']['releases'] as $item ) {
            $candidates[] = array(
                'release_identity'     => (string) $item['id'],
                'tag'                  => (string) $item['tag'],
                'published_at'         => (string) $item['published_at'],
                'expected_asset_names' => array( (string) $item['filename'] ),
                'artifact_identity'    => (string) $item['asset_id'],
                'artifact_sha256'      => $item['sha256'] ?? null,
            );
        }
        return array(
            'ok'          => true,
            'conditional' => $data['conditional'],
            'candidates'  => $candidates,
        );
    }

    public function resolve_release( string $release_identity, ?string $expected_tag = null ): array {
        $data = $this->fetch_manifest( array() );
        if ( ! $data['ok'] ) {
            return $data;
        }
        foreach ( $data['data']['releases'] as $item ) {
            if ( (string) $item['id'] !== $release_identity ) {
                continue;
            }
            return array(
                'ok'                  => true,
                'repository_identity' => (string) $data['data']['package_id'],
                'release_identity'    => (string) $item['id'],
                'tag'                 => (string) $item['tag'],
                'artifact_filename'   => (string) $item['filename'],
                'artifact_identity'   => (string) $item['asset_id'],
                'artifact_size'       => is_int( $item['size'] ?? null ) ? $item['size'] : null,
                'artifact_sha256'     => is_string( $item['sha256'] ?? null ) ? $item['sha256'] : null,
                'download'            => array(
                    'url'             => (string) $item['zip_url'],
                    'allowed_origins' => array( $this->download_origin ),
                    'headers'         => array( 'Accept' => 'application/octet-stream' ),
                ),
            );
        }
        return array( 'ok' => false, 'code' => 'release_unavailable' );
    }

    private function fetch_manifest( array $conditional ): array {
        $headers = array_filter(
            array(
                'If-None-Match'     => $conditional['etag'] ?? null,
                'If-Modified-Since' => $conditional['last_modified'] ?? null,
            )
        );
        $res = wp_safe_remote_get(
            $this->manifest_url,
            array(
                'headers'             => $headers,
                'timeout'             => 10,
                'redirection'         => 0,
                'limit_response_size' => 1048576,
            )
        );
        if ( is_wp_error( $res ) ) {
            return array( 'ok' => false, 'code' => 'operation_failed' );
        }
        $status = (int) wp_remote_retrieve_response_code( $res );
        if ( 304 === $status ) {
            return array( 'ok' => true, 'not_modified' => true, 'candidates' => array(), 'conditional' => $conditional );
        }
        $decoded = 200 === $status ? json_decode( (string) wp_remote_retrieve_body( $res ), true ) : null;
        if ( ! is_array( $decoded ) || ! is_array( $decoded['releases'] ?? null ) || ! is_string( $decoded['package_id'] ?? null ) ) {
            return array( 'ok' => false, 'code' => 'operation_failed' );
        }
        return array(
            'ok'          => true,
            'data'        => $decoded,
            'conditional' => array(
                'etag'          => wp_remote_retrieve_header( $res, 'etag' ) ?: null,
                'last_modified' => wp_remote_retrieve_header( $res, 'last-modified' ) ?: null,
            ),
        );
    }
}

$source          = new ExampleReleaseHost( 'https://releases.example.com/acme/example-plugin/releases.json', 'https://cdn.example.com' );
$release_updater = $registrar
    ->with_source( $source )
    ->plugin(
        plugin_file: __FILE__,
        repository: 'acme/example-plugin',
        repository_id: 'pkg-example-plugin'
    );

$release_updater->register();
```

`src/Provider/GitHub/GitHubReleaseSource.php` in this repository follows the same host-protocol pattern for a full REST API (including `X-GitHub-Api-Version` headers, locked-descriptor fast-path resolution, and 1-hop CDN redirect allowlisting).

Signature:

```text
$registrar->with_source(
    object $source,
    ?string $canonical_update_uri = null
): object
```

Rules for `with_source()`:

- **Required methods:** `$source` must expose public `source_identity(): string`, `web_origin(): string`, `list_releases(array $conditional [, bool $asset_binding]): array`, and `resolve_release(string $release_identity [, ?string $expected_tag [, ?array $locked_descriptor_facts]]): array`. Missing methods or throwing/invalid identity/origin fail closed at registration (`declaration_invalid` / `invalid_configuration`).
- **Default `provider`:** Omitting `provider` defaults to `$source->source_identity()`.
- **Omitted field defaults:** Omitting `publication_immutable`, `prerelease`, or `details_url` from candidate or resolve arrays automatically defaults them to `false`, `false`, and the effective `Update URI`. Passing explicit `null` is not overwritten and fails closed.
- **Duplicate registration:** Pass the same `$source` instance so `WeakMap` memoization preserves duplicate-registration identity.

## Inline closures (`with_release_source()`)

For quick one-off adapters without defining a class, bind two closures directly:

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

The IDs (`repository_id`, `release_identity`, `artifact_identity`, `commit_identity`) are your own. Each can be any text of 1–191 UTF-8 bytes without spaces or control characters. Origins are `https://<host>` with a multi-label host name (no port, path, query, fragment, trailing slash, IP, `localhost`, or Punycode `xn--`).

| Argument | Rules |
| --- | --- |
| `source_identity` | Lowercase identifier (`a–z`, up to 32 chars when used as default `provider`; 1–184 opaque bytes with an explicit `provider`). |
| `web_origin` | Canonical `https://<host>` (max 261 bytes). |
| `list_releases` | Callable returning the list envelope. |
| `resolve_release` | Callable returning one release and download descriptor. |
| `canonical_update_uri` | Optional `https://<web_origin-host>/<path>` (no dot segments, at most 500 bytes). Defaults to `$web_origin . '/' . $repository`. |

Paired declaration rules:

- **Keep `credentials: null` on `plugin()` / `theme()` / `releases()`.** Passing both fails registration; put auth in `json_manifest(..., credentials: ...)`, your object/callbacks, and `download.authorize`.
- **Long or unusual `repository` values:** set `canonical_update_uri` when `$web_origin . '/' . $repository` isn't a valid URL, or is longer than 500 bytes.
- **Same closures (`===`)** and `Update URI` are required on duplicate registrations.

## `list_releases()` answers

```text
list_releases( array $conditional, bool $asset_binding = false ): array
```

`$conditional` holds `etag` and `last_modified` (`?string`). `$asset_binding` is `true` when the updater will use `artifact_identity` and `artifact_sha256`. Leave it out unless your host needs extra requests to find them.

### Success (`ok: true`)

| Key | Rules |
| --- | --- |
| `candidates` | Required unless `not_modified: true`. Up to 8 valid items kept, highest version first (three-part tag before two-part, then `release_identity`); over 8 sets `search_exhausted: true`. |
| `not_modified`, `search_exhausted` | Optional booleans (default `false`). |
| `conditional` | Optional `etag` in quotes, as HTTP sends it (`"abc"` or `W/"abc"`, <= 512 bytes), and `last_modified` (IMF-fixdate <= 128 bytes). |
| `rate_limit` | Optional `limited`, `remaining`, `reset_at`, `retry_after`; `limited: true` reports `rate_limited`. |
| `diagnostics` | Optional bounded listing report (`scanned_count`, `dropped_count`, `drops`, `truncated`) matching `ReleaseRejection::valid_diagnostics()`. |

### Candidate keys

| Key | Rules |
| --- | --- |
| `release_identity` | Required stable opaque ID. |
| `tag` | Required SemVer tag (`1.2.3`, `v1.2.3`, two-part stable `v1.2`, optional `-prerelease`, no `+build`). |
| `published_at` | Required ISO-8601 `Z` or `±HH:MM` timestamp (max 64 bytes). |
| `prerelease`, `publication_immutable` | Booleans; default to `false` when omitted through `with_source()` / `with_release_source()` (explicit `null` fails closed). Prerelease tags also count as prerelease. |
| `details_url` | `https://<web_origin-host>/<path>` (non-empty path, max 2,048 bytes, no port/userinfo/query/fragment). Defaults to the effective `Update URI` when omitted (explicit `null` fails closed). |
| `draft` | Optional `bool` (default `false`; `true` drops the row). |
| `version` | Optional `?string`; must equal the tag's version if set. |
| `expected_asset_names` | Optional list of safe `.zip` names (up to 2 kept). |
| `artifact_identity`, `artifact_sha256` | Optional opaque ID and 64-char lowercase hex (or `null`). |

### Failure (`ok: false`)

| Key | Rules |
| --- | --- |
| `code` | Required: `credential_unavailable`, `repository_access_unavailable`, `repository_identity_changed`, `rate_limited`, `plan_feature_unavailable`, `release_unavailable`, `operation_failed`, or `runtime_unavailable` (others become `operation_failed`). |
| `retry_after` | Optional `1`–`86400` seconds or `null` (with `rate_limited`). |
| `fault` | Optional array of fault keys (`reason`, `detail`, `http_status`, `retry_after`, `reset_at`, `remaining`, `credential_present`). |

## `resolve_release()` answers

```text
resolve_release( string $release_identity, ?string $expected_tag = null, ?array $locked_descriptor_facts = null ): array
```

`$locked_descriptor_facts` is passed when the updater already holds a verified descriptor for the release (allowing providers that already locked `artifact_identity` and `artifact_sha256` to skip redundant API lookups).

A failure can also use `package_incompatible` or `invalid_release`. With `package_incompatible`, you can add `rejections`, a list of `['reason' => ..., 'detail' => ...]`. Success (`ok: true`):

| Key | Rules |
| --- | --- |
| `repository_identity` | Required; must match `repository_id` (else `repository_identity_changed`). |
| `release_identity`, `tag` | Required; must match `$release_identity` and non-null `$expected_tag` (valid SemVer). |
| `prerelease`, `draft` | `prerelease` defaults to `false` when omitted through `with_source()` / `with_release_source()` (explicit `null` fails closed); `draft` optional `bool` (default `false`; `true` rejects as `release_draft`). |
| `details_url` | Same origin and URL rules as `list_releases()`; defaults to effective `Update URI` when omitted (explicit `null` fails closed). |
| `commit_identity` | Optional `?string` opaque ID. |
| `artifact_filename`, `artifact_identity` | Required safe `.zip` name (letter/digit start, max 220 bytes) and opaque ID. |
| `artifact_size`, `artifact_sha256` | Optional positive `int` (<= `maximum_artifact_bytes`) and 64-char lowercase hex, or `null`. |
| `download` | Required array, [below](#download-and-redirects). |
| `assurance_facts` | Optional array, below. |

### `assurance_facts`

Leave this out unless your host can promise one of these. Both are `false` by default, and both count as `false` without an `artifact_sha256`. Any other key, or a value that isn't `true` or `false`, refuses the release.

| Key | Set it to `true` when |
| --- | --- |
| `publication_immutable` | Nobody can replace the ZIP after it's published. |
| `provenance_verified` | Your code checked proof of where the ZIP was built. |

Automatic updates need both, plus `commit_identity` and `artifact_sha256`, unless you [opt in](#automatic-updates).

### `download` and redirects

| Key | Rules |
| --- | --- |
| `url` | Required HTTPS URL on port 443 (max 4,096 bytes), no userinfo, fragment, control chars, or `\`; origin in `allowed_origins`. Expired signed URLs (`se`, `expires`, `x-amz-date`/`x-amz-expires`) fail with `operation_failed`, and the fault reason is `signed_url_expired`. |
| `allowed_origins` | Required list of 1–8 canonical `https://<host>` origins for the initial hop. |
| `redirect_origins` | Optional list of canonical `https://<host>` origins permitted on redirect hops (omit to allow any public HTTPS redirect target). |
| `max_redirects` | Optional integer `0`–`5` (default `5`) capping redirect hops (for example `1` when an API redirects once to a signed object URL). |
| `headers` | Optional. **Only** `Accept` (safe MIME value, max 1,024 bytes, no control chars or duplicates). |
| `authorize` | Optional callable receiving `$url` once before temp-file allocation. Returns `null`, `[]`, or **only** `Authorization` (`Bearer`, `Basic`, or `token`) and/or `Private-Token` (max 4,096 bytes each, printable ASCII, with no spaces in the token). Any other header or exception fails with `credential_unavailable`. |

Downloads time out at 120 seconds and follow `301`/`302`/`303`/`307`/`308` redirects up to `max_redirects` (default 5) hops over public HTTPS. A redirect to a different host is followed (within `redirect_origins` if set), and your token is never sent there: `Authorization`, `Private-Token`, and `Accept` are dropped for the rest of the download. Download-phase `429` responses (with optional `Retry-After`) are classified as `rate_limited`.

## Failure text rules

Optional `detail` strings in `rejections` or `fault` are screened whole and dropped to `null` if they break any rule:

- Max 120 printable ASCII bytes (no newlines, tabs, or non-ASCII).
- No tokens, passwords, auth headers, URLs, paths, hashes, markup, or raw exception messages.
- Use short plain labels (`found 1.2.0, expected 1.2.3`) or `null`.

## Where next

- [Integrating the release updater](integration.md): headers, ZIP layout, and WordPress settings.
- [Release-source API](release-sources.md): list, inspect, or download without installing.
- [Failure codes](failure-codes.md): every error, rejection, and fault code.
