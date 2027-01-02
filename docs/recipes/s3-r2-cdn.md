# Amazon S3, Cloudflare R2, and static CDNs

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this recipe when you host release ZIPs and `releases.json` in Amazon S3, Cloudflare R2, or any static HTTPS bucket or CDN. Putting your bucket behind a domain you control keeps `Update URI` stable if you switch storage providers later, and gives every install full SHA-256 verification.

Avoid shared `s3.amazonaws.com` or `*.r2.dev` hostnames in `Update URI`; attach a custom HTTPS domain (such as `https://releases.example.com`) via CloudFront, a Cloudflare R2 Custom Domain, or your CDN. Upload the versioned ZIP **first** and `releases.json` **last** so no site ever fetches a manifest pointing at a missing file.

## What you need

- An S3 bucket behind an HTTPS CDN or a Cloudflare R2 bucket with a **Custom Domain** attached (HTTPS on port 443, no redirects on `releases.json`).
- AWS CLI v2 (used for both S3 and R2's S3-compatible API), plus `jq`, `zip`, PHP, and Composer 2.
- Bucket credentials with `s3:ListBucket`, `s3:GetObject`, and `s3:PutObject` (`s3:ListBucket` is required so S3 returns `NoSuchKey` instead of `403` before your first release). For R2, set `AWS_DEFAULT_REGION=auto` and `ENDPOINT_URL=https://<account-id>.r2.cloudflarestorage.com`.
- `"config": { "platform": { "php": "8.2.0" } }` in `composer.json` matching `Requires PHP`.
- `Update URI: https://releases.example.com/example-plugin` in your plugin header, and `package_id` equal to your plugin folder name (`example-plugin`, the default `repository_id` for `json_manifest()`).

## 1. Register the updater

Add this at top level in `example-plugin/example-plugin.php` before `plugins_loaded`:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar
	->json_manifest(
		manifest_url: 'https://releases.example.com/example-plugin/releases.json',
		allowed_download_origins: array( 'https://cdn.example.com' )
	)
	->plugin( __FILE__ );

$release_updater->register();
```

For a theme, read `Version` from `style.css` and register with `->theme( __DIR__ . '/style.css' )` in `functions.php`.

Omit `allowed_download_origins` if your ZIPs share the manifest host; `json_manifest()` blocks downloads and redirects to any unlisted origin. Updates install manually by default — see [Automatic updates](../other-hosts.md#automatic-updates) (`with_allow_mutable_automatic_updates( true )`).

## 2. Build and upload the release

Save this as `scripts/publish-release.sh`. From a clean checkout of the tag, run `BUCKET=my-bucket bash scripts/publish-release.sh v1.2.4` (for R2, also set the two variables above). List every file and folder your plugin needs at runtime on the `cp` line:

```bash
#!/usr/bin/env bash
set -euo pipefail

TAG="${1:?Usage: publish-release.sh vMAJOR.MINOR.PATCH}"
PLUGIN_SLUG="example-plugin"
MAIN_FILE="example-plugin.php"
DOWNLOAD_BASE="https://cdn.example.com/${PLUGIN_SLUG}" # Public folder holding the ZIPs; use the manifest host if you have one domain.
BUCKET="${BUCKET:?Set BUCKET to your bucket name}"
VERSION="${TAG#v}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || { echo "Bad tag: $TAG" >&2; exit 1; }

HEADER="$(sed -nE 's/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+)[[:space:]]*$/\1/p' "$MAIN_FILE" | sed -n 1p)"
[ "$HEADER" = "$VERSION" ] || { echo "Header ($HEADER) != tag ($TAG)." >&2; exit 1; }

AWS=(aws)
if [ -n "${ENDPOINT_URL:-}" ]; then
  AWS+=(--endpoint-url "$ENDPOINT_URL")
  # Newer AWS CLI versions add checksums by default that other S3-compatible hosts can refuse.
  export AWS_REQUEST_CHECKSUM_CALCULATION=when_required
  export AWS_RESPONSE_CHECKSUM_VALIDATION=when_required
fi

COMMIT_SHA="$(git rev-parse HEAD)"
{ [ "$(git rev-parse "${TAG}^{commit}")" = "$COMMIT_SHA" ] && git diff --quiet HEAD; } || { echo "Check out $TAG with no local changes first." >&2; exit 1; }
ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
ZIP_URL="${DOWNLOAD_BASE}/${ZIP_NAME}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

# Read releases.json from the bucket, never the CDN, so a cached manifest never drops a recent release.
if ERR="$("${AWS[@]}" s3api get-object --bucket "$BUCKET" --key "${PLUGIN_SLUG}/releases.json" "$STAGE/current.json" 2>&1 >"$STAGE/meta.json")"; then
  MANIFEST_GUARD=(--if-match "$(jq -er .ETag "$STAGE/meta.json")")
  jq -e 'type == "object" and (.releases | type == "array")' "$STAGE/current.json" >/dev/null
elif printf '%s' "$ERR" | grep -q '(NoSuchKey)'; then
  MANIFEST_GUARD=(--if-none-match "*")
  jq -n --arg id "$PLUGIN_SLUG" '{package_id: $id, releases: []}' > "$STAGE/current.json"
else
  printf '%s\n' "$ERR" >&2
  echo "Failed to read releases.json (grant s3:ListBucket so missing keys return NoSuchKey instead of 403)." >&2
  exit 1
fi

EXISTING_COMMIT="$(jq -r --arg tag "$TAG" '(.releases[] | select(.tag == $tag) | .commit_identity) // empty' "$STAGE/current.json" | sed -n 1p)"
if [ -n "$EXISTING_COMMIT" ]; then
  [ "$EXISTING_COMMIT" = "$COMMIT_SHA" ] && { echo "$TAG already published."; exit 0; }
  echo "Refusing to replace $TAG ($EXISTING_COMMIT) with $COMMIT_SHA." >&2; exit 1
fi

composer install --no-dev --no-scripts --prefer-dist --no-interaction --no-progress --optimize-autoloader
rm -rf vendor/bin
mkdir -p "$STAGE/$PLUGIN_SLUG" build
cp -R "$MAIN_FILE" vendor "$STAGE/$PLUGIN_SLUG/"
[ -z "$(find "$STAGE/$PLUGIN_SLUG" -type l -print -quit)" ] || { echo "Symlinks not allowed." >&2; exit 1; }

rm -f "build/$ZIP_NAME"
(cd "$STAGE" && zip -qr "$OLDPWD/build/$ZIP_NAME" "$PLUGIN_SLUG" -x '*/.git*' '*/tests/*')
SHA256="$(php -r 'echo hash_file("sha256", $argv[1]);' "build/$ZIP_NAME")"
SIZE="$(wc -c < "build/$ZIP_NAME" | tr -d ' ')"
PRERELEASE=false; case "$VERSION" in *-*) PRERELEASE=true ;; esac

jq \
  --arg package_id "$PLUGIN_SLUG" --arg id "rel-${VERSION}" --arg tag "$TAG" \
  --argjson prerelease "$PRERELEASE" --arg published_at "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" \
  --arg filename "$ZIP_NAME" --argjson size "$SIZE" --arg sha256 "$SHA256" \
  --arg commit "$COMMIT_SHA" --arg zip_url "$ZIP_URL" \
  '{package_id: $package_id, releases: ([{id:$id, tag:$tag, prerelease:$prerelease, published_at:$published_at, filename:$filename, size:$size, sha256:$sha256, commit_identity:$commit, zip_url:$zip_url}] + [.releases[] | select(.tag != $tag)])[:20]}' \
  "$STAGE/current.json" > build/releases.json

# Upload the versioned ZIP first (create-only via If-None-Match: *), then releases.json last.
if ! "${AWS[@]}" s3api put-object --bucket "$BUCKET" --key "${PLUGIN_SLUG}/${ZIP_NAME}" --body "build/${ZIP_NAME}" \
  --content-type "application/zip" --cache-control "public, max-age=31536000, immutable" --if-none-match "*"; then
  echo "ZIP upload failed (412 means the key already exists). If ${ZIP_NAME} is not in releases.json, delete it from the bucket and retry, or tag a new patch release." >&2
  exit 1
fi

# Replace releases.json only if nobody changed it since this run read it.
if ! "${AWS[@]}" s3api put-object --bucket "$BUCKET" --key "${PLUGIN_SLUG}/releases.json" --body "build/releases.json" \
  --content-type "application/json" --cache-control "public, max-age=300" "${MANIFEST_GUARD[@]}"; then
  echo "releases.json was not updated (412 or 409 means another release was published during this run). If ${ZIP_NAME} is not in releases.json, delete it from the bucket and retry." >&2
  exit 1
fi
```

Always talk to the bucket directly instead of the CDN: a 5-minute CDN cache on `releases.json` can drop a recent release during back-to-back publishes, and probing a public ZIP URL before upload can make Cloudflare cache a `404` for sites. Both S3 and R2 enforce `--if-none-match "*"` atomically on `PutObject`, returning `412 PreconditionFailed` rather than overwriting an existing ZIP. `--if-match` does the same for `releases.json`, so two publishes at once can't drop each other's release: the later one stops, and you run it again. Configure your CDN (CloudFront, Cloudflare, BunnyCDN) to preserve `ETag`, honor origin `Cache-Control`, and avoid redirects on `releases.json`.

## How do I know it worked?

1. Run `curl -I https://releases.example.com/example-plugin/releases.json` and confirm HTTP `200`, `ETag`, and `Cache-Control: public, max-age=300` with no redirect.
2. Run `unzip -l build/example-plugin-1.2.4.zip` to confirm one `example-plugin/` root folder containing `vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php`.
3. On a WordPress site running an older version, click **Check for updates** (or run `wp ran-release-updater status`) and confirm `target_active` and offered version `1.2.4`.

## When something goes wrong

| Code or fault | Likely cause | Fix |
| --- | --- | --- |
| `412 PreconditionFailed` on ZIP upload | A previous run uploaded the ZIP but failed before updating `releases.json`. | Nothing has been offered to sites yet: delete that one ZIP from the bucket and re-run, or tag a new patch release. Never delete a ZIP listed in `releases.json`. |
| `412` or `409` on `releases.json` | Another release was published during this run. | Delete this run's ZIP from the bucket if `releases.json` doesn't list it, then re-run. |
| `403 AccessDenied` reading `releases.json` | Missing `s3:ListBucket` (so S3 hides missing keys as 403) or `s3:GetObject`. | Grant `s3:ListBucket`, `s3:GetObject`, and `s3:PutObject` on the bucket. |
| `redirect_blocked` | CDN redirected `releases.json`, or ZIP host missing from `allowed_download_origins`. | Use the final HTTPS URL for `manifest_url` and list any separate ZIP CDN origin. |
| `repository_identity_changed` | `package_id` does not match the plugin folder name. | Set `PLUGIN_SLUG` to the exact folder name. |
| `download_digest_mismatch` / `download_size_mismatch` | ZIP was replaced after publishing, or CDN compressed `.zip` responses. | Never overwrite a versioned ZIP; serve `.zip` uncompressed with exact byte length. |
| `response_too_large` | `releases.json` exceeded the 1 MiB cap. | Keep fewer releases by lowering `[:20]`. |

## Where next

- [Using another release host](../other-hosts.md): full `releases.json` rules, redirects, and automatic updates.
- [Authenticated releases](authenticated-releases.md): private buckets and short-lived signed URLs.
- [Failure codes](../failure-codes.md): every status, rejection, and fault code.
