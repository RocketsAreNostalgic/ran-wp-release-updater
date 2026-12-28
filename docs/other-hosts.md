# Using another release host

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this page when your plugin or theme releases aren't on GitHub: they're in S3 or R2, on a CDN or your own server, on another Git host (GitLab, Bitbucket, Gitea), or in a private package registry.

Choose the option that fits your host:

1. **Publish a JSON file next to your ZIPs (`json_manifest()`):** No custom HTTP code to write. Put one `releases.json` file on HTTPS alongside your ZIPs, and the updater fetches it for you.
2. **Write a small PHP class (`with_source()`):** For another host's API (such as GitLab, Bitbucket, Gitea, or a private registry) when you want a reusable provider class. It's a plain PHP class with four public methods and no imports from this library.
3. **Pass two functions (`with_release_source()`):** The same as a class, without writing one. One function lists your releases, and one describes a single release.

With all three, the updater handles downloading, stripping credentials on redirects to another host, SHA-256 verification when a digest is supplied, ZIP safety checks, header matching, and temporary-file cleanup.

## Static JSON manifest (`json_manifest()`)

Publish a `releases.json` file on HTTPS:

```json
{
  "package_id": "example-plugin",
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
      "zip_url": "https://cdn.example.com/acme/example-plugin-2.0.0.zip",
      "notes": "## Highlights\n\n- Faster updates."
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
    ->plugin( __FILE__ );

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

### Manifest rules and defaults

#### Manifest fields

At the top level, `package_id` (string) and `releases` (JSON array) are required. `package_id` must match the `repository_id` you pass to `plugin()`, `theme()`, or `releases()`, or every check fails with `repository_identity_changed`. If you leave out `repository_id`, `package_id` must be the plugin's or theme's folder name. `releases()` has no default and needs the same value passed in.

Each object in `releases` uses these fields:

| Field | Required | Meaning |
| --- | --- | --- |
| `id` | Yes | Stable release ID (1–191 UTF-8 bytes, no spaces or control characters). |
| `tag` | Yes | SemVer tag (`1.2.3`, `v1.2.3`, two-part stable `v1.2`, optional `-prerelease`, no `+build`). |
| `published_at` | Yes | ISO-8601 timestamp with `Z` or `±HH:MM` offset (max 64 bytes). |
| `filename` | Yes | Safe `.zip` filename (starts with a letter or digit, max 220 bytes). |
| `zip_url` | Yes | HTTPS URL on port 443 to download the ZIP, on an allowed download host. |
| `prerelease` | No | Boolean. Defaults to `false` when omitted. |
| `details_url` | No | HTTPS page on the manifest's host. Defaults to the target's `Update URI` when omitted. |
| `asset_id` | No | Stable asset ID. Defaults to `'manifest:' . hash('sha256', "$id\0$filename")` when omitted. |
| `size` | No | Expected ZIP size in bytes, or `null`. A whole number above 0, up to `maximum_artifact_bytes`. |
| `sha256` | No | 64 lowercase hex characters, or `null`. Without `sha256`, a manual install relies on HTTPS and the ZIP and header checks. `package_id` catches mix-ups between packages. It doesn't protect you if the host is compromised. |
| `commit_identity` | No | Optional commit ID string, or `null`. |
| `draft` | No | Boolean. Defaults to `false`; `true` skips the release. |
| `notes` | No | Optional Markdown release notes (max 16 KiB rendered through the safe subset; no `<img>`). |
| `changelog_html` | No | Optional pre-rendered changelog HTML (max 16 KiB, sanitized through the strict no-`<img>` allowlist: `h2`, `h3`, `h4`, `p`, `ul`, `ol`, `li`, `code`, `pre`, `strong`, `em`, `blockquote`, `br`, `https://` `a[href]`). When non-empty, takes precedence over `notes`. |

To get a default, leave the field out. Don't set it to `null`: a release with `null` for `prerelease`, `details_url`, or `draft` is skipped, and one with `null` for `asset_id` is listed but can't be installed.

#### `Update URI`, download hosts, and tokens

- **`Update URI` and custom domains:** Your plugin or theme header's `Update URI` must use the same HTTPS host as `$manifest_url` (cross-domain `Update URI` values aren't supported). By default `repository` is inferred by stripping `<web_origin>/` from `Update URI`; for sub-path-mounted hosts or custom paths on the same host, pass **both** `repository` and `canonical_update_uri`. Put S3 or R2 buckets behind your own custom domain rather than shared `s3.amazonaws.com` or `*.r2.dev` hosts, so `Update URI` stays on a host you control.
- **`repository_id` rule:** `repository_id` is required for every source except `json_manifest()` (including GitHub, `with_source()`, and `with_release_source()`).
- **Allowed download hosts:** The manifest's own host is always allowed for ZIP downloads. List any extra download or redirect target hosts (such as a CDN) in `allowed_download_origins`, up to 8 unique HTTPS origins in total; redirects to unlisted origins fail with `redirect_blocked`. Unlike custom sources (`with_source()` and `with_release_source()`), `json_manifest()` always restricts download redirects to these listed origins.
- **Where your token goes:** If you pass `credentials`, the updater sends `Authorization: Bearer <token>` when fetching `$manifest_url`. For a ZIP, it sends the token **only** when `zip_url` is on the same host as `$manifest_url`, has no port, and isn't a presigned link (one with `X-Amz-*`, `X-Goog-*`, `se`, `Expires`, `Signature`, `sig`, or `AWSAccessKeyId` in its query). The token stays with a redirect to the same host. It's dropped when a redirect goes anywhere else, so it's never sent to a CDN or another host.
- **Use a read-only token:** Limit it to the files or repository this package needs, and give it an expiry date if your host allows it. The updater can't check what a token is allowed to do.
- **Default `provider` and automatic updates:** `provider` defaults to `'json_manifest'`. Static manifests never claim immutable releases or verified build provenance, so automatic updates require the opt-in below.

#### Manifest fetches, limits, and `304` caching

| Behavior | Rule |
| --- | --- |
| Timeout and size limit | 10-second timeout and 1 MiB (1,048,576 bytes) cap. A response over 1 MiB (by `Content-Length` or body size) fails with `operation_failed` (`response_too_large`). |
| Redirects and blocked URLs | Manifest fetches don't follow redirects (`redirection => 0`); any `301`, `302`, `303`, `307`, or `308` fails with `operation_failed` (`redirect_blocked`). A `$manifest_url` rejected by WordPress's `wp_http_validate_url()` or resolving any `A`/`AAAA` record to a private, reserved, or other [non-public address](#download-and-redirects) also fails with `redirect_blocked` (even when `http_request_host_is_external` allows the host), or with `dns_failed` when the site can't look up the host. |
| HTTP error codes | `429`, and `403` with rate-limit headers (`X-RateLimit-Remaining: 0` or `Retry-After`), return `rate_limited` (reading `Retry-After` and `X-RateLimit-Reset` when present). `401`, other `403`, and `404` return `repository_access_unavailable`. `5xx` returns `operation_failed` (`http_5xx`). Anything else that isn't `200` or an expected `304` returns `operation_failed` (`response_invalid`). |
| Conditional requests (`304`) | Listing sends `If-None-Match` and `If-Modified-Since` when you pass saved conditional headers, and treats `304` as unchanged only when at least one of those headers was sent. WordPress update checks save and send the `ETag` themselves, and don't save `Last-Modified`. Within one PHP request, after a `200` fetch, resolving a release sends the saved `ETag` or `Last-Modified` back to the manifest host and reuses the parsed manifest from memory if the server replies `304`. |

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
        repository_id: 'example-plugin',
        update_policy: 'automatic'
    );

$release_updater->register();
```

You need this on any host without immutable releases or SHA-256 digests. The risk is that someone could replace a ZIP after you publish it, and sites would install the new file without anyone checking. Limit who can change files on your host.

If your custom host does prevent a published file from being replaced, report that in [`assurance_facts`](#assurance_facts) instead (set `publication_immutable` to `true`, set `provenance_verified` to `true` only if you verified cryptographic build provenance, and return `commit_identity` and `artifact_sha256`).

## Custom API provider object (`with_source()`)

When you connect another host's API (such as GitLab, Bitbucket, Gitea, or a private registry), put your host logic in a plain PHP class with four public methods, and pass an instance to `with_source()`. The class needs no imports or base class from this library:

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
                    // Omit redirect_origins to allow redirects to any public HTTPS host (credentials are still stripped off-origin).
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
        repository_id: 'example-plugin'
    );

$release_updater->register();
```

`src/Provider/GitHub/GitHubReleaseSource.php` in this repository follows the same pattern for a full REST API, including `X-GitHub-Api-Version` headers, reusing already-checked release facts during download, and allowing one redirect to GitHub's download CDN.

Signature:

```text
$registrar->with_source(
    object $source,
    ?string $canonical_update_uri = null
): object
```

### Rules for `with_source()`

| Rule | What it means for your class |
| --- | --- |
| Required public methods | Expose `source_identity(): string`, `web_origin(): string`, `list_releases(array $conditional [, bool $asset_binding]): array`, and `resolve_release(string $release_identity [, ?string $expected_tag [, ?array $locked_descriptor_facts]]): array`. If a method is missing, or `source_identity()` or `web_origin()` throws or returns an invalid value, registration is refused (`declaration_invalid` for targets, `invalid_configuration` for `releases()`). |
| `source_identity()` format | Lowercase identifier starting with `a–z`, using only `a–z`, `0–9`, `_`, or `-`, up to 32 characters. |
| Default `provider` | Leaving `provider` out of `plugin()`, `theme()`, or `releases()` defaults it to `$source->source_identity()`. |
| Omitted fields vs. `null` | Leave out `prerelease` to get `false`, or `details_url` to get the target's `Update URI`. In a candidate, you can also leave out `publication_immutable` to get `false`. Don't set them to `null`, or the release is dropped or refused. |
| Duplicate registrations | If you register the same target more than once, pass the same `$source` object instance so both registrations match. |

## Inline closures (`with_release_source()`)

To connect a host without writing a class, pass two functions directly:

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

The IDs (`repository_id`, `release_identity`, `artifact_identity`, `commit_identity`) are your own. Each can be any text of 1–191 UTF-8 bytes without spaces or control characters. An origin looks like `https://releases.example.com`: a domain name with at least one dot, and no port, path, query, or trailing slash. IP addresses, `localhost`, and `xn--` names aren't accepted.

| Argument | Rules |
| --- | --- |
| `source_identity` | Without `provider`: starts with `a–z`, then `a–z`, `0–9`, `_`, or `-`, up to 32 characters. With an explicit `provider`: 1–184 UTF-8 bytes without spaces or control characters. |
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
| `candidates` | Required unless `not_modified: true`. Up to 8 valid items kept, highest version first (three-part tag before two-part, then `release_identity`). Set `search_exhausted: true` only when pagination or source truncation prevented inspecting potentially newer releases. |
| `not_modified`, `search_exhausted` | Optional booleans (default `false`). |
| `conditional` | Optional `etag` in quotes, as HTTP sends it (`"abc"` or `W/"abc"`, <= 512 bytes), and `last_modified` (an HTTP date such as `Wed, 21 Oct 2026 07:28:00 GMT`, <= 128 bytes). Return an `etag` only when one response covers the whole listing. The updater saves it and sends it with the next update check, and a `not_modified` answer means no release has changed. |
| `rate_limit` | Optional `limited`, `remaining`, `reset_at`, `retry_after`; `limited: true` reports `rate_limited`. |
| `diagnostics` | Optional report of skipped releases (`scanned_count`, `dropped_count`, `drops`, `truncated`), in the form [`list()` returns](release-sources.md#what-list-returns-in-value). |

### Candidate keys

| Key | Rules |
| --- | --- |
| `release_identity` | Required stable opaque ID. |
| `tag` | Required SemVer tag (`1.2.3`, `v1.2.3`, two-part stable `v1.2`, optional `-prerelease`, no `+build`). |
| `published_at` | Required ISO-8601 `Z` or `±HH:MM` timestamp (max 64 bytes). |
| `prerelease`, `publication_immutable` | Booleans; default to `false` when omitted through `with_source()` or `with_release_source()` (explicit `null` drops the candidate). Prerelease tags also count as prerelease. |
| `details_url` | `https://<web_origin-host>/<path>` (non-empty path, max 2,048 bytes, no port/userinfo/query/fragment). Defaults to the target's `Update URI` when omitted (explicit `null` drops the candidate). |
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

When the updater already checked a release and is about to download it, it passes those verified facts in `$locked_descriptor_facts`. Your code can ignore this parameter, or use it to skip extra API lookups when `artifact_identity` and `artifact_sha256` are already known.

A failure can also use `package_incompatible` or `invalid_release`. With `package_incompatible`, you can add `rejections`, a list of `['reason' => ..., 'detail' => ...]`. Success (`ok: true`):

| Key | Rules |
| --- | --- |
| `repository_identity` | Required; must match `repository_id` (else `repository_identity_changed`). |
| `release_identity`, `tag` | Required; must match `$release_identity` and non-null `$expected_tag` (valid SemVer). |
| `prerelease`, `draft` | `prerelease` defaults to `false` when omitted through `with_source()` or `with_release_source()` (explicit `null` refuses the release); `draft` optional `bool` (default `false`; `true` rejects as `release_draft`). |
| `details_url` | Same origin and URL rules as `list_releases()`; defaults to the target's `Update URI` when omitted (explicit `null` refuses the release). |
| `commit_identity` | Optional `?string` opaque ID. |
| `artifact_filename`, `artifact_identity` | Required safe `.zip` name (letter/digit start, max 220 bytes) and opaque ID. |
| `artifact_size`, `artifact_sha256` | Optional positive `int` (<= `maximum_artifact_bytes`) and 64-char lowercase hex, or `null`. |
| `download` | Required array, [below](#download-and-redirects). |
| `assurance_facts` | Optional array, below. |
| `release_notes` | Optional Markdown release notes string for the **View version … details** modal (max 16 KiB rendered through the safe subset; no `<img>`). Never blocks discovery or install if invalid or oversized. |
| `changelog_html` | Optional pre-rendered changelog HTML string (max 16 KiB, sanitized through the strict no-`<img>` allowlist). Takes precedence over `release_notes` when non-empty. |
| `published_at` | Optional ISO-8601 timestamp string used to populate `last_updated` in the details modal. |

### `assurance_facts`

Leave this out unless your host can promise one of these. Both are `false` by default, and both count as `false` without an `artifact_sha256`. Any other key, or a value that isn't `true` or `false`, refuses the release.

| Key | Set it to `true` when |
| --- | --- |
| `publication_immutable` | Nobody can replace the ZIP after it's published. |
| `provenance_verified` | Your code checked cryptographic proof of where the ZIP was built. Built-in GitHub releases report `false` until real attestation verification is added. |

Automatic updates need `publication_immutable`, `commit_identity`, and `artifact_sha256` (with known assurance facts), unless you [opt in](#automatic-updates).

### `download` and redirects

| Key | Rules |
| --- | --- |
| `url` | Required HTTPS URL on port 443 (max 4,096 bytes), no userinfo, fragment, control chars, or `\`; origin in `allowed_origins`. When the URL also carries a signature query parameter (`sig`, `signature`, `x-amz-signature`, or `x-goog-signature`), expired timestamps (`se`, `expires`, `x-amz-date`/`x-amz-expires`, or `x-goog-date`/`x-goog-expires`) fail with `operation_failed` (`signed_url_expired`). |
| `allowed_origins` | Required list of 1–8 canonical `https://<host>` origins for the first request. |
| `redirect_origins` | Optional list of 1–8 exact `https://<host>` origins that redirects may go to. Leave the key out to allow redirects to any public HTTPS host (port 443) — recommended when storage or CDN hosts can change or self-hosted servers use their own object storage. Supply 1–8 origins when redirect hosts are known and stay fixed; any redirect to another host fails with `redirect_blocked` (include the first host if it redirects to itself). An explicit `null` or empty list (`[]`) is refused (`package_incompatible`), so a bug can't accidentally widen access. |
| `max_redirects` | Optional integer `0`–`5` (default `5`) capping redirect hops (for example `1` when an API redirects once to a signed object URL). |
| `headers` | Optional. Only `Accept` (safe MIME value, max 1,024 bytes) and `X-GitHub-Api-Version` (`YYYY-MM-DD`). No control characters or duplicate header names. |
| `authorize` | Optional callable receiving `$url` once before temp-file allocation. Returns `null`, `[]`, or **only** `Authorization` (`Bearer`, `Basic`, or `token`) and/or `Private-Token` (max 4,096 bytes each, printable ASCII, with no spaces in the token). Any other header or exception fails with `credential_unavailable`. |

Downloads time out at 120 seconds and follow `301`/`302`/`303`/`307`/`308` redirects. Every redirect hop is checked against all of these rules, whether `redirect_origins` is omitted or set:

- The `Location` header must be a full `https://` address; relative redirects are refused.
- Port 443 only, no IP-address hosts, no single-label (`localhost`) or `xn--` hosts, and no username or password.
- No hostname that resolves any `A`/`AAAA` record to a private, reserved, or other non-public address, even if `http_request_host_is_external` allows it. This includes shared addresses (`100.64.0.0/10`, which some VPNs and carrier networks use), multicast and documentation ranges, and IPv6 addresses that wrap a non-public IPv4 address.
- At most `max_redirects` hops (default `5`).

Redirects on the same host keep your headers. As soon as a redirect goes to a different host, `Authorization`, `Private-Token`, `Accept`, and `X-GitHub-Api-Version` are dropped permanently for the rest of the download — even if a later hop redirects back to the first host — so your token is never sent there. Rate-limited downloads (`429`, or `403` with rate-limit headers) are reported as `rate_limited`.

## Failure text rules

Optional `detail` strings in `rejections` or `fault` are screened whole and dropped to `null` if they break any rule:

- Max 120 printable ASCII bytes (no newlines, tabs, or non-ASCII).
- No tokens, passwords, auth headers, URLs, paths, hashes, markup, or raw exception messages.
- Use short plain labels (`found 1.2.0, expected 1.2.3`) or `null`.

## Where next

- [Integrating the release updater](integration.md): headers, ZIP layout, and WordPress settings.
- [Release-source API](release-sources.md): list, inspect, or download without installing.
- [Failure codes](failure-codes.md): every error, rejection, and fault code.
