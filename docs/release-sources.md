# Release-source API

The `releases()` API is for applications that need verified release metadata or controlled release bytes without registering a plugin/theme with WordPress's native updater.

It is an advanced public API. A release source is request-local, performs no installation, and gives the caller explicit ownership of scheduling and any application-level cache.

## Create a source

Create the source during normal early plugin/theme bootstrap so it can bind to the selected runtime, then call its operations later in the request:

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

    // Choose from $listing['value'].
});
```

The source adds no native update hooks, does not schedule retries, and never installs the acquired archive.

### Per-target custom source (`runtime_protocol` `13`)

Callers integrating non-GitHub hosts (or custom GitHub transports) bind host-protocol closures via `$registrar->with_release_source( $source_identity, $web_origin, $list_releases, $resolve_release, $canonical_update_uri )` before calling `plugin()`, `theme()`, or `releases()` (with `credentials: null`). The selected runtime wraps those closures inside `ReleaseCustodyService` so the updater retains 100% of download streaming, redirect auth stripping, byte-ceiling enforcement, on-disk SHA-256 hashing, and temp-file cleanup.

- **Declaration `source` shape:** `array{identity: string, web_origin: string, list_releases: Closure, resolve_release: Closure}` where `identity` is a bounded opaque string up to `184` bytes and `web_origin` is a canonical multi-label `https://<host>` origin (no port/path/query/fragment). `repository_locator` may be up to `512` bytes; optional `canonical_update_uri` may include a host subpath (for example `https://git.corp.example/gitlab/group/subgroup/repo`) provided it canonicalizes under `web_origin . '/'` (supply a shorter explicit `canonical_update_uri` when a very long `repository_locator` would exceed the package `Update URI` header limit).
- **`list_releases( array $conditional, bool $asset_binding ): array`:** Receives `$conditional` (`array{etag: ?string, last_modified: ?string}`) and `$asset_binding` (`bool`). Returns either an error envelope `array{ok: false, code: string, retry_after?: ?int, rejections?: list<array{reason: string, detail: ?string}>, fault?: array<string, mixed>}` (stage-allowed codes: `credential_unavailable`, `repository_access_unavailable`, `repository_identity_changed`, `rate_limited`, `plan_feature_unavailable`, `release_unavailable`, `operation_failed`, `runtime_unavailable`; other codes normalize to `operation_failed`) or `array{ok: true, not_modified?: bool, search_exhausted?: bool, conditional?: array{etag: ?string, last_modified: ?string}, rate_limit?: array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int}, candidates: list<array<string, mixed>>}`.
- **`resolve_release( string $release_identity, ?string $expected_tag ): array`:** Returns either an error envelope (same codes plus `package_incompatible` and `invalid_release`) or `array{ok: true, repository_identity: string, release_identity: string, tag: string, draft?: bool, prerelease: bool, details_url: string, commit_identity: ?string, artifact_filename: string, artifact_identity: string, artifact_size: ?int, artifact_sha256: ?string, assurance_facts: array<string, bool>, download: array{url: string, allowed_origins: non-empty-list<string>, headers?: array<string, string>, authorize?: ?callable}}`.
- **Download custody & Hop-1 headers:** `download.url` must be HTTPS under `download.allowed_origins`. Static `download.headers` allows only `Accept` (for example `Accept: application/octet-stream`, validated safe MIME value, no CR/LF/control chars, no case-duplicates; all other static headers are rejected). Optional `download.authorize( string $url ): ?array<string, string>` runs once before temp-file allocation and may return ONLY `Authorization` (`Bearer`, `Basic`, or `token` schemes) and/or `Private-Token`. Redirects follow `301`/`302`/`303`/`307`/`308` up to 5 hops and permanently reset outbound headers to only the updater's own `User-Agent` on any cross-origin or outside-`allowed_origins` hop.
- **Strict declaration identity:** Duplicate target registrations must share the exact effective canonical `Update URI` and strict `===` `source` closure references (`same_declaration()`).

The optional `releases()` arguments are the same release-read policies used by native targets, without an update policy (plus `rejection_reasons`, described below): `channel` accepts `stable` or `prerelease` and defaults to `stable`; `credentials` is an optional request-local callable returning a token string or `null` and defaults to anonymous access; `maximum_artifact_bytes` is a positive compressed-ZIP byte ceiling and defaults to 52,428,800 bytes.

Release-source operations require WordPress's `direct` filesystem implementation. On a normal request where `FS_METHOD` is not explicitly configured, initialize the WordPress Filesystem API before the operation as shown above and continue only when `$GLOBALS['wp_filesystem']` is a `WP_Filesystem_Direct`. If the host resolves to FTP/SSH or initialization fails, do not force `FS_METHOD` from plugin code; the source returns `filesystem_unsupported` and does not prompt for filesystem credentials or perform provider work. A site that explicitly configures `FS_METHOD` as `direct` already satisfies the source's direct-method gate.

## Result envelope

Every operation returns exactly these top-level fields:

```text
ok
code
value
retry_after
cleanup_status
```

A failure has `value: null`. Only rate-limited results carry a non-null retry delay. Cleanup status describes custody of any archive allocated by that operation rather than the application's own files.

### Rejection reasons (opt-in)

By default a rejected release is just `package_incompatible`. A source created with `rejection_reasons: true` (the last optional `releases()` argument) adds a sixth envelope key, `rejections`, to every result of that source. Sources created without it return exactly the five fields above, so a consumer that has not opted in never sees the key and a consumer that has can fall back to `package_incompatible` when `rejections` is `null`.

`rejections` is `null` except on a failed `inspect()` or `acquire()` with code `package_incompatible` for one or more known causes, where it is a non-empty list (at most 16 entries) of `['reason' => string, 'detail' => string|null]` items in check order. Independent checks whose inputs are already known are reported together in one inspection: single-asset listing checks (`asset_metadata_invalid`, `asset_too_large`, `asset_not_uploaded`, `digest_missing`) before any download, and the four package header comparisons (`header_update_uri_mismatch`, `header_version_mismatch`, `header_requires_php_unmet`, `header_requires_wp_unmet`) once a package header is parsed. Blocking failures that prevent downstream checks from running (such as a draft release, zero or multiple package ZIPs, download size or digest mismatch, unreadable or unsafe archives, or a missing/invalid package header) stop immediately at the blocking failure.

Each entry's `detail` is `null` or one short printable-ASCII string (at most 120 characters) such as `found 1.2.0, expected 1.2.3`. It is publisher-controlled text taken from a release tag or a downloaded package header: treat it as untrusted and escape it on output. The updater screens the complete text with the shared `FailureText::strict()` of `ran/updater-support` (generated into the sealed runtime) before bounding it to 120 bytes, and drops the whole detail (it never redacts or rewrites) when any rule matches. Text that is not printable ASCII is dropped, not repaired, and surrounding spaces are trimmed. The rules are by shape and deliberately broad: markup and entities; brackets, braces, pipes, backticks, `=`, `@`, `%XX` escapes, `/`, `\`, `~` and an attached `:` or `?`; URL schemes; provider-token prefixes (`ghp_`-family, `github_pat_`, `glpat-`, `xox*-`, `npm_`, `sk_live_`, `AKIA`/`ASIA`, `eyJ`, `ATBB` and others); `Basic` or `Bearer` followed by text; a credential word (password, secret, token, API key, authorization or authorisation, signature, nonce, cookie) beside any other text, and credential header names; hash-algorithm prefixes; hex runs and long or mixed-case random-looking words; WordPress path and session-cookie names; private-key material; and application-password shapes. Benign text that resembles one of these shapes is dropped by design; real updater details newly dropped are a tag with `/` or `~` (`release/v1.2.3`, `v1.2.3~1`), text with a trailing newline or non-ASCII characters (previously trimmed or replaced by `?`), and an Update URI containing `~`. The screen is a safety net and not a guarantee that no sensitive text can pass, so consumers must still escape the detail on output. The one exception is the `Update URI` echo of `header_update_uri_mismatch`: it is kept only when it is a canonical `https` URI on the expected host (no userinfo, port, query or fragment), no longer than the bound, with the host and path words, read together, passing the same screen (the producer has already tied the host to the expected one); any other text for that reason is screened like every other detail. The option takes exactly `true`; any other value is `invalid_configuration`. Treat an unknown `reason` as the generic code: new reasons may be added, existing names are stable.

| Reason | Detail |
| --- | --- |
| `release_draft` | none |
| `tag_not_version` | the release tag |
| `tag_mismatch` | `found <tag>, expected <tag>` |
| `prerelease_not_allowed` | the release tag (Stable channel) |
| `no_package_zip` | none |
| `multiple_package_zips` | `<n> ZIP assets` |
| `asset_not_uploaded` | `state <state>` |
| `asset_metadata_invalid` | none |
| `asset_too_large` | `<bytes> bytes, limit <bytes>` |
| `digest_missing` | none (no GitHub `sha256:` digest) |
| `download_size_mismatch` | `downloaded <n> bytes, expected <n>` |
| `download_digest_mismatch` | none |
| `archive_unreadable`, `archive_encrypted`, `archive_entry_limit`, `archive_path_duplicate` | none |
| `archive_size_limit`, `archive_path_unsafe` | closed `ArchiveSafety` or UTF-8 normalization rule identifier (never archive text), or none |
| `archive_root_not_single` | none (empty archive, more than one top-level folder, or a loose top-level file; the folder name is not compared with an expected slug at inspection) |
| `no_package_header` | none (no plugin main file or `style.css` header) |
| `package_type_mismatch` | none (archive contains a theme header for a plugin source, or a plugin header for a theme source, and no valid header of the expected type) |
| `header_plugin_ambiguous` | none (more than one plugin main file) |
| `header_name_missing`, `header_version_missing`, `header_update_uri_missing` | none |
| `header_invalid`, `header_duplicate` | the header key, for example `Version` |
| `header_version_mismatch` | `found <header>, expected <tag version>` |
| `header_update_uri_mismatch` | the header's `Update URI` |
| `header_requires_php_unmet`, `header_requires_wp_unmet` | the header value; an absent `Requires PHP` or `Requires at least` header is accepted, a present empty, invalid or unmet one is not |

Earlier bundled copies (through `1.0.0-beta.28`) supported `rejection_reasons: true` with a singular `rejection` envelope key rather than the ordered `rejections` list; copies from that earlier runtime generation and this generation fail closed when loaded together in the same request rather than mixing envelope shapes. An older standalone copy that predates `rejection_reasons` altogether fails with `invalid_configuration`, so create the source with the option and, on that code, create it again without it.

## Operations

| Operation | Successful code | What it does |
| --- | --- | --- |
| `list($conditional = array())` | `releases_listed` or `releases_not_modified` | Lists bounded candidate metadata, optionally using caller-supplied conditional metadata |
| `inspect($release_id, $expected_tag)` | `release_inspected` | Freshly verifies the selected provider release and returns an opaque fingerprint plus release facts |
| `acquire($release_id, $expected_tag, $expected_fingerprint = null)` | `release_acquired` | Re-inspects the release, requires the same fingerprint when one is given, and returns a controlled temporary artifact |

The public value path is deliberate. `list()` returns candidate entries carrying the provider `release_identity` and `tag` that identify the release to inspect. Pass those values to `inspect()`. A successful inspection returns the opaque `fingerprint` for that exact inspected release; pass the same release identity/tag together with that fingerprint to `acquire()`.

Passing `null` (or omitting the fingerprint) acquires in one pass. The release identity and tag are still validated before any network access, and the same full proof runs: live repository identity, the exact release, draft, tag and channel checks, the single ZIP asset with its digest and size limit, the tagged commit, a fresh download re-hashed locally, and package validation. The returned `inspection` carries the freshly computed `fingerprint`, so no earlier `inspect()` is required. Only `null` selects this mode: an empty string or any other malformed fingerprint is still `invalid_release` before network access, and a well-formed fingerprint that does not match is still `release_changed`. An older selected runtime that predates one-shot acquisition answers `null` with `invalid_release` and stays usable: inspect first, then acquire with that fingerprint.

`inspect()` is not a metadata-only call: it downloads and validates the full ZIP, then discards those inspection bytes synchronously before returning. A later `acquire()` performs a fresh download and validation rather than reusing the inspection ZIP. Callers should therefore budget one full ZIP transfer for inspection and another for acquisition.

The returned `package_root` uses the shared 1–191-byte folder-name rule described
in [Package folder names](integration.md#package-folder-names). The main-file
constraints remain unchanged.

The fingerprint is opaque. Store and replay it unchanged; do not parse it or build your own equivalent token.

## Failure codes

| Code | Meaning / caller action |
| --- | --- |
| `invalid_configuration` | The source declaration or `list()` conditional metadata is invalid; fix the relevant input rather than retrying |
| `invalid_release` | The release identifier/tag is invalid, or `acquire()` received a non-null malformed/unsupported fingerprint |
| `runtime_not_ready` | The selected runtime has not reached the operation point yet |
| `runtime_unavailable` | The request can no longer use the selected runtime; do not retry through the same source |
| `provider_unavailable` | The requested provider code is not available in the sealed provider catalogue; choose a provider shipped by this package |
| `filesystem_unsupported` | WordPress is not using the supported `direct` filesystem path |
| `credential_unavailable` | The configured credentials callback did not produce usable material |
| `repository_access_unavailable` | Provider authentication/authorization or repository access failed |
| `repository_identity_changed` | The live repository at the configured locator no longer matches the bound stable repository identity |
| `release_unavailable` | The concrete release/commit/asset is absent; discovery may choose another candidate where appropriate |
| `package_incompatible` | The candidate/release ZIP does not satisfy the package contract; discovery may choose another candidate |
| `rate_limited` | Retry is caller-owned; `retry_after` is an integer from 1 to 86,400 seconds (clamped when a provider delay exceeds one day), or `null` when the provider supplied no usable retry timing (pair matching runtime and facade versions to receive untimed `retry_after: null`; older bundled facades require an integer and fall back to `operation_failed`) |
| `plan_feature_unavailable` | The remote host rejected the release operation with `HTTP 402` because the feature is unavailable on the repository's current plan |
| `operation_failed` | Network, malformed provider response, provider/server failure, or another non-recoverable operation failure |
| `release_changed` | `acquire()` found that the release no longer matches the fingerprint retained from inspection |
| `cleanup_failed` | The primary operation succeeded or had no stronger error, but owned temporary bytes could not be discharged safely |

Provider-specific HTTP details are intentionally mapped into these neutral codes. For GitHub, ordinary authorization failures remain distinct from rate limits; a rate-limit response is not silently treated as a missing release. `repository_identity_changed` was added to the failure-code set in pre-release `1.0.0-beta.27` and is also propagated as the `reason` on native check events (`ran_wp_release_updater_check_completed_v1`) and read-only/refresh check reports.

### Additive structured failure reasons (native hooks and `WP_Error` data)

Under `runtime_protocol` `13`, the five-key (or opt-in six-key) `releases()` envelope, `status()` / `diagnostics()` shapes, native hooks (`ran_wp_release_updater_check_completed_v2` and `ran_wp_release_updater_operation_failed_v1`), and native `WP_Error` data carry closed, screened failure reasons (including `plan_feature_unavailable` for `HTTP 402`):

| Surface | Closed reasons |
| --- | --- |
| Transport & redirects | `http_timeout`, `dns_failed`, `tls_failed`, `transport_other`, `redirect_blocked`, `signed_url_expired` |
| HTTP & rate limiting | `http_401`, `http_403`, `http_404`, `http_422`, `http_5xx`, `plan_feature_unavailable`, `rate_limited`, `rate_limited_secondary` (with bounded `http_status`, `retry_after` `1..86400` or `null`, `reset_at`, `remaining`, `credential_present`) |
| Credentials & responses | `credential_resolver_failed`, `credential_format_invalid`, `response_invalid`, `repository_identity_changed` |
| Check listing states (`v2`) | `search_exhausted`, `not_modified` (while `v1` keeps its allow-listed `release_list_failed`) |
| Archive, custody & install | `archive_empty` (mapped to `archive_root_mismatch` / `archive_root_not_single`), `archive_root_unexpected`, `archive_root_multiple`, `archive_root_loose_file`, `zip_*` / `archive_open_failed`, `ArchiveSafety` path/type/size identifiers, `temp_unwritable`, `cleanup_incomplete`, `lease_release_failed`, `core_install_error` (with screened `wordpress_code`) |

Every non-closed detail value is screened whole with `FailureText::strict()` before bounding to 120 bytes and dropped (never redacted) on failure. Raw exception text, URLs, credentials, filesystem paths, and markup never travel in reasons or details.

### Deliberate redaction register

The updater deliberately withholds raw internal failure details at its boundaries rather than attempting partial redaction. Every withheld class below is guarded by automated contract tests or PHPCS rules:

| Boundary | Withheld fact | Why it is withheld | Guard |
| --- | --- | --- | --- |
| `Runtime/ReleaseSource` | Caught `ReleaseFailure` / `\Throwable` messages, stack traces, and `$previous` causes | Provider/transport/PHP exceptions can carry credentials, Authorization headers, signed download URLs, absolute filesystem paths, or unbounded remote body text | `FailureRedactionContractTest::test_release_failure_and_release_source_never_leak_hostile_exception_text` |
| `Runtime/ReleaseFailure` | Fixed `'Release operation failed.'` exception message; drops any hostile `rejection_detail` or `fault['detail']` via `FailureText::strict()` | Prevents credentials, signed URLs, digests, paths, or markup from surviving across throw/catch boundaries or being split at a truncation bound | `FailureRedactionContractTest::test_release_failure_and_release_source_never_leak_hostile_exception_text` |
| Native failure surfaces (`NativePackageUpdater`, `WP_Error`, `status()`, `diagnostics()`, `check_completed_v1`/`v2`, `operation_failed_v1`) | Raw exception text, URLs, tokens, digests, filesystem paths, OS errors, and unscreened WordPress messages | Preserves protocol-12 closed-code contracts and stops secrets, local paths, or attacker-controlled archive text from leaving the package | `NativePackageUpdaterTest::test_hostile_details_are_dropped_whole_across_native_wp_error_operation_and_check_v2_surfaces` |
| Production `@`-suppressed filesystem calls (`PackageIdentityValidator`, `RegularFileStat`, `WordPressHeaders`, `ReleaseCustodyService`, `InstalledPackageResolver`, `NativePackageUpdater`, `OwnedArchiveStore`) | PHP warning / OS `errno` text containing absolute local paths and host filesystem topology | Every `@` suppression is audited: `InstalledPackageResolver` (8 sites: `lstat`, `realpath`, `file_get_contents`), `PackageIdentityValidator` (`hash_file`), `RegularFileStat` (`lstat`), `WordPressHeaders` (`fopen`, `fread`), `ReleaseCustodyService` (`fopen`, `fstat`), `NativePackageUpdater` (`lstat`, `file_get_contents`), and `OwnedArchiveStore` (`mkdir`, `fopen`, `lstat`, `rmdir`, `unlink`, `hash_file`) all feed fail-closed checks or `cleanup_incomplete` reporting; the three `@chmod` sites (`ReleaseCustodyService::allocate_temp_file`, `OwnedArchiveStore::copy`, `OwnedArchiveStore::remove`) are best-effort permission adjustments governed by subsequent identity or unlink checks | `.phpcs.xml` (`WordPress.PHP.NoSilencedErrors`) |

## Conditional listing and caller-owned cache

A caller may retain the conditional metadata returned by `list()` in application-owned storage and pass it to a later listing. A successful conditional `304` appears as `releases_not_modified` and creates no new candidate work.
A caller may also retain an inspection fingerprint alongside the exact release facts it selected. Scope retained data to the provider, repository identity, package type and other facts that make that selection meaningful. Do not reuse it for another repository/target merely because a tag or version is the same.

The library itself keeps source credentials request-local. It does not provide an application persistence layer or retry scheduler.

## Artifact custody

A successful `acquire()` returns a controlled artifact. The artifact exposes only scoped `inspect()` and `discard()` operations; its path is not an application-owned file.

Copy bytes inside `inspect()` if the application needs a durable copy, verify the copied size/digest against the returned inspection facts, and then call `discard()` on the updater-owned artifact.

Before running this custody step, supply the ready `$source`, the selected
`$release_id`/`$tag` and retained `$fingerprint` from a successful inspection.
Set `$application_storage_directory` from your application's configuration to
an existing, writable, private directory owned by the application. The example
constructs its destination there; it does not create or select a storage directory.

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

Opening the destination with `xb` deliberately refuses to overwrite an existing application file. Failure cleanup removes the destination only when this invocation actually created it.

The reader is synchronous. Do not retain, rename, modify, or persist the updater-owned artifact path after the callback.

Artifact guard exceptions use `RuntimeException` codes:

- `1001`: changed or unavailable artifact;
- `1002`: selected runtime unavailable;
- `1003`: artifact already busy/in use.

## Cleanup semantics

`cleanup_status` is one of the library's bounded custody outcomes:

- `not_applicable`: the operation did not allocate owned archive bytes;
- `complete`: allocated updater-owned bytes were discharged;
- `retained`: successful acquisition intentionally returned custody through the controlled artifact object;
- `failed`: updater-owned bytes could not be proven cleaned.

If cleanup reports `failed`, treat that as an operational fault rather than ignoring it. The library does not claim a clean terminal outcome when it cannot discharge bytes it owns.

## When to use this API

Use `releases()` when your application needs prospective release inspection, release selection, metadata display, or a verified archive for a purpose other than the native WordPress update target.

Use `plugin()` or `theme()` plus `register()` when the goal is to participate in WordPress Core's normal plugin/theme update lifecycle. See [Integrating the release updater](integration.md).

## Two-part stable tags

A stable tag such as `v1.3` is listed and offered as version `1.3.0` (`new_version` `1.3.0`) while its package header may still read `Version: 1.3`; the two compare equal. When `v1.3` and `v1.3.0` both exist the complete tag is listed first.
