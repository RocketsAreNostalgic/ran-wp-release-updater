# Authenticated and private releases

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this recipe when your plugin or theme updates come from a private host, token-gated endpoint, or short-lived signed download URLs. It shows how sites supply tokens safely, when `json_manifest()` suffices versus when you need a custom source, and why download URLs must be signed on demand.

## What you need

- A **read-only** token scoped to one package or repository with an expiry date, so a leaked token cannot publish releases or read other repositories.
- Per-site configuration via a `wp-config.php` constant or environment variable (`getenv()`). **Never commit a token or ship one in your plugin ZIP.**
- `Update URI` on the manifest's HTTPS host, and `package_id` equal to your plugin folder name (or explicit `repository_id`).

## 1. Choose `json_manifest()` vs. a custom source

`json_manifest()` sends **only** `Authorization: Bearer <token>`, and **only** to the manifest's own host. It omits the token on other origins and on presigned URLs (`X-Amz-*`, `X-Goog-*`, `se`, `Expires`, `Signature`, `sig`, `AWSAccessKeyId`), and strips it permanently on off-origin redirects.

If your `json_manifest()` `credentials` callback returns `null`, the updater sends the request without a token. The host's `401` is reported as `repository_access_unavailable` (`fault['reason'] => 'http_401'`, `credential_present => false`) — never `credential_missing`.

### Option A: `Authorization: Bearer` with `json_manifest()`

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar
	->json_manifest(
		manifest_url: 'https://releases.example.com/acme/example-plugin/releases.json',
		allowed_download_origins: array( 'https://downloads.example.com' ),
		credentials: static function (): ?string {
			$raw = defined( 'EXAMPLE_RELEASE_TOKEN' ) ? constant( 'EXAMPLE_RELEASE_TOKEN' ) : getenv( 'EXAMPLE_RELEASE_TOKEN' );
			return is_string( $raw ) && '' !== trim( $raw ) ? trim( $raw ) : null;
		}
	)
	->plugin( __FILE__ );

$release_updater->register();
```

### Option B: `Private-Token`, `Basic`, or `credential_missing` (`with_release_source()`)

`Private-Token` (documented by GitLab for private packages) and `Authorization: Basic` work **only** from `download.authorize` in `with_source()` or `with_release_source()`. Only a custom source can fail fast before HTTP and report `credential_missing`:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$token_fn = static function (): ?string {
	$raw = defined( 'EXAMPLE_PRIVATE_TOKEN' ) ? constant( 'EXAMPLE_PRIVATE_TOKEN' ) : getenv( 'EXAMPLE_PRIVATE_TOKEN' );
	return is_string( $raw ) && '' !== trim( $raw ) ? trim( $raw ) : null;
};

// The one place that decides which header carries the token, for the manifest and the ZIP.
$auth = static function () use ( $token_fn ): ?array {
	$token = $token_fn();
	return null === $token ? null : array( 'Private-Token' => $token );
};

$fetch = static function ( array $cond ) use ( $auth ): array {
	$headers = $auth();
	if ( null === $headers ) {
		return array( 'ok' => false, 'code' => 'credential_unavailable', 'fault' => array( 'reason' => 'credential_missing', 'credential_present' => false ) );
	}
	$res = wp_safe_remote_get(
		'https://releases.example.com/acme/example-plugin/releases.json',
		array(
			'headers'             => array_filter( $headers + array( 'If-None-Match' => $cond['etag'] ?? null ) ),
			'timeout'             => 10,
			'redirection'         => 0,
			'limit_response_size' => 1048576,
		)
	);
	if ( is_wp_error( $res ) ) {
		return array( 'ok' => false, 'code' => 'operation_failed' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 304 === $code && ! empty( $cond['etag'] ) ) {
		return array( 'ok' => true, 'not_modified' => true, 'candidates' => array(), 'conditional' => $cond );
	}
	if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
		return array( 'ok' => false, 'code' => 'operation_failed', 'fault' => array( 'reason' => 'redirect_blocked', 'http_status' => $code ) );
	}
	if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
		return array( 'ok' => false, 'code' => 'repository_access_unavailable', 'fault' => array( 'reason' => 'http_' . $code, 'http_status' => $code, 'credential_present' => true ) );
	}
	$data = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $res ), true ) : null;
	if ( ! is_array( $data ) || ! is_array( $data['releases'] ?? null ) || ! is_string( $data['package_id'] ?? null ) ) {
		return array( 'ok' => false, 'code' => 'operation_failed', 'fault' => array( 'reason' => 'response_invalid' ) );
	}
	return array( 'ok' => true, 'data' => $data, 'conditional' => array( 'etag' => wp_remote_retrieve_header( $res, 'etag' ) ?: null ) );
};

// Pass these on only when the manifest sets them, so drafts and prereleases stay off stable sites.
$flags = static fn ( array $r ): array => array_intersect_key( $r, array( 'draft' => true, 'prerelease' => true ) );

$list = static function ( array $cond ) use ( $fetch, $flags ): array {
	$res = $fetch( $cond );
	if ( ! $res['ok'] || ! empty( $res['not_modified'] ) ) {
		return $res;
	}
	$out = array();
	foreach ( $res['data']['releases'] as $r ) {
		$out[] = array( 'release_identity' => (string) $r['id'], 'tag' => (string) $r['tag'], 'published_at' => (string) $r['published_at'], 'expected_asset_names' => array( (string) $r['filename'] ), 'artifact_identity' => (string) ( $r['asset_id'] ?? $r['id'] ), 'artifact_sha256' => $r['sha256'] ?? null ) + $flags( $r );
	}
	return array( 'ok' => true, 'conditional' => $res['conditional'], 'candidates' => $out );
};

$resolve = static function ( string $id ) use ( $fetch, $auth, $flags ): array {
	$res = $fetch( array() );
	if ( ! $res['ok'] ) {
		return $res;
	}
	foreach ( $res['data']['releases'] as $r ) {
		if ( (string) $r['id'] !== $id ) {
			continue;
		}
		return array(
			'ok'                  => true,
			'repository_identity' => (string) $res['data']['package_id'],
			'release_identity'    => (string) $r['id'],
			'tag'                 => (string) $r['tag'],
			'artifact_filename'   => (string) $r['filename'],
			'artifact_identity'   => (string) ( $r['asset_id'] ?? $r['id'] ),
			'artifact_size'       => is_int( $r['size'] ?? null ) ? $r['size'] : null,
			'artifact_sha256'     => is_string( $r['sha256'] ?? null ) ? $r['sha256'] : null,
			'download'            => array(
				'url'             => (string) $r['zip_url'],
				'allowed_origins' => array( 'https://releases.example.com', 'https://downloads.example.com' ),
				'authorize'       => static function ( string $url ) use ( $auth ): ?array {
					// Never send auth headers to a presigned URL or another origin.
					if ( ! str_starts_with( $url, 'https://releases.example.com/' ) || 1 === preg_match( '/[?&](?:x-amz-|x-goog-|sig=|signature=|expires=|se=)/i', $url ) ) {
						return null;
					}
					return $auth();
				},
			),
		) + $flags( $r );
	}
	return array( 'ok' => false, 'code' => 'release_unavailable' );
};

$release_updater = $registrar
	->with_release_source( 'acme_private', 'https://releases.example.com', $list, $resolve )
	->plugin( plugin_file: __FILE__, repository: 'acme/example-plugin', repository_id: 'example-plugin' );

$release_updater->register();
```

For HTTP Basic auth, return `array( 'Authorization' => 'Basic ' . base64_encode( $user . ':' . $token ) )` from `$auth` instead. It covers both the manifest and the ZIP. Keep `credentials: null` on `plugin()` and pass `repository_id`. Updates install manually by default; see [Automatic updates](../other-hosts.md#automatic-updates) (`with_allow_mutable_automatic_updates( true )`).

## 2. Sign download URLs when answering, not at publish time

Update checks save only the release fingerprint (which excludes `zip_url`). When an admin clicks **Update Now** later, `resolve_release()` runs again in a fresh PHP request and re-fetches the manifest with no cached state.

Never bake a signed URL into a static file at publish time — it will expire before install. Have your authenticated manifest endpoint generate a fresh short-lived signed `zip_url` (for example, 5–15 minutes) on every answer, send `Cache-Control: private, no-store`, and list the storage origin in `allowed_download_origins` (or `download.allowed_origins`). **Never send a `Bearer` or `Private-Token` header to a presigned URL**: object stores reject dual authentication.

## How do I know it worked?

1. Set the token on the site, run `$release_updater->refresh(); wp_update_plugins();` (or click **Check for updates**), and confirm that `$release_updater->status()['native']` has your new version in `offered_version` and `null` in `candidate_validation_code`.
2. Unset the token and check again. `candidate_validation_code` should now be `repository_access_unavailable` for Option A, or `credential_unavailable` for Option B.
3. To see the exact cause (`http_401` or `credential_missing`), read `fault['reason']` from the array passed to the `ran_wp_release_updater_check_completed_v1` action. `status()` doesn't include it.

## When something goes wrong

| Code or fault | Likely cause | Fix |
| --- | --- | --- |
| `credential_unavailable` (`credential_missing`) | Custom source found no token on the site. | Set the constant or environment variable. |
| `credential_unavailable` (`credential_format_invalid` / `credential_resolver_failed`) | Callback threw or returned whitespace/unsupported headers. | Trim tokens; return only `Authorization` (`Bearer`/`Basic`/`token`) or `Private-Token`. |
| `repository_access_unavailable` (`http_401` / `http_403` / `http_404`) | Missing token on `json_manifest()`, expired token, or wrong scope. | Check `credential_present`, token scope, and expiry. |
| `operation_failed` (`signed_url_expired`) | Signed `zip_url` expired before download. | Sign URLs dynamically per request with `Cache-Control: private, no-store`. |
| `operation_failed` (`redirect_blocked`) | Manifest redirected, or storage host missing from `allowed_download_origins`. | Return `200` directly and allowlist the storage origin. |

## Where next

- [Using another release host](../other-hosts.md): full `download.authorize`, redirect, and custom-source rules.
- [Amazon S3, Cloudflare R2, and static CDNs](s3-r2-cdn.md): bucket layout and publish scripts.
- [Failure codes](../failure-codes.md): every status, rejection, and fault code.
