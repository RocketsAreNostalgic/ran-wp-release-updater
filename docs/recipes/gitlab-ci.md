# GitLab CI and Generic Packages

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this recipe when your plugin or theme lives in a **public** GitLab project and you want tag pipelines to publish both the ZIP and `releases.json` to GitLab's Generic Packages Registry using `CI_JOB_TOKEN`, with no commits back to the repository. For private projects, GitLab documents `Private-Token` or HTTP `Basic` for Generic Packages, so follow [Authenticated releases](authenticated-releases.md) with a custom source.

On GitLab.com, `/api/v4/projects/<id>/packages/generic/<name>/<version>/<file>` answers `200` directly with no redirect for public projects. This workflow puts each ZIP under its version (`1.2.4/example-plugin-1.2.4.zip`) and `releases.json` under a fixed package version (`manifest/releases.json`).

## What you need

- A **public** GitLab project with the Package Registry enabled, plus its numeric project ID.
- `"config": { "platform": { "php": "8.2.0" } }` in `composer.json` matching `Requires PHP`, because `composer:2` ships a newer PHP.
- `Update URI: https://gitlab.com/acme/example-plugin` in your plugin header, and `package_id` equal to your plugin folder name (`example-plugin`, the default `repository_id` for `json_manifest()`).

## 1. Register the updater

Add this at top level in `example-plugin/example-plugin.php` before `plugins_loaded`, replacing `12345678` with your project ID:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar
	->json_manifest(
		manifest_url: 'https://gitlab.com/api/v4/projects/12345678/packages/generic/example-plugin/manifest/releases.json'
	)
	->plugin( __FILE__ );

$release_updater->register();
```

For a theme, read `Version` from `style.css` and register with `->theme( __DIR__ . '/style.css' )` in `functions.php`.

Updates install manually by default; see [Automatic updates](../other-hosts.md#automatic-updates) (`with_allow_mutable_automatic_updates( true )`).

**Self-managed GitLab with object storage:** GitLab answers with a `302` to object storage unless you turn on `proxy_download`, which is off by default. Because `json_manifest()` blocks redirects on `releases.json` (`redirect_blocked`), set `proxy_download: true` for packages, or host `releases.json` without redirects on the same host and list your storage origin in `allowed_download_origins`. To read GitLab's Releases API directly instead, write a provider with `with_source()` or `with_release_source()` (see [Using another release host](../other-hosts.md#custom-api-provider-object-with_source)).

## 2. Add `.gitlab-ci.yml`

Save this at the repository root. List every file and folder your plugin needs at runtime on the `cp` line. `resource_group` serializes tag builds so two concurrent tags never overwrite each other's `releases.json`:

```yaml
publish_release:
  image: composer:2
  resource_group: release-manifest
  rules:
    - if: '$CI_COMMIT_TAG =~ /^v/'
  before_script:
    - apk add --no-cache bash curl jq zip
  script:
    - |
      bash -euo pipefail <<'SCRIPT'
      PLUGIN_SLUG="example-plugin"
      MAIN_FILE="example-plugin.php"
      TAG="${CI_COMMIT_TAG}"
      VERSION="${TAG#v}"
      [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || { echo "Bad tag: $TAG" >&2; exit 1; }

      HEADER="$(sed -nE 's/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+)[[:space:]]*$/\1/p' "$MAIN_FILE" | sed -n 1p)"
      [ "$HEADER" = "$VERSION" ] || { echo "Header ($HEADER) != tag ($TAG)." >&2; exit 1; }

      BASE_URL="${CI_API_V4_URL}/projects/${CI_PROJECT_ID}/packages/generic/${PLUGIN_SLUG}"
      MANIFEST_URL="${BASE_URL}/manifest/releases.json"
      ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
      ZIP_URL="${BASE_URL}/${VERSION}/${ZIP_NAME}"

      STAGE="$(mktemp -d)"
      trap 'rm -rf "$STAGE"' EXIT

      # Tell "not published yet" (404) apart from errors so a failed fetch never wipes earlier releases.
      MANIFEST_CODE="$(printf 'header = "JOB-TOKEN: %s"\n' "$CI_JOB_TOKEN" \
        | curl --silent --show-error --config - --output "$STAGE/current.json" --write-out '%{http_code}' "$MANIFEST_URL")"
      if [ "$MANIFEST_CODE" = "200" ]; then
        jq -e 'type == "object" and (.releases | type == "array")' "$STAGE/current.json" >/dev/null
      elif [ "$MANIFEST_CODE" = "404" ]; then
        jq -n --arg id "$PLUGIN_SLUG" '{package_id: $id, releases: []}' > "$STAGE/current.json"
      else
        echo "Failed to fetch releases.json (HTTP ${MANIFEST_CODE})." >&2; exit 1
      fi

      EXISTING_COMMIT="$(jq -r --arg tag "$TAG" '(.releases[] | select(.tag == $tag) | .commit_identity) // empty' "$STAGE/current.json" | sed -n 1p)"
      if [ -n "$EXISTING_COMMIT" ]; then
        [ "$EXISTING_COMMIT" = "$CI_COMMIT_SHA" ] && { echo "$TAG already published."; exit 0; }
        echo "Refusing to replace $TAG ($EXISTING_COMMIT) with $CI_COMMIT_SHA." >&2; exit 1
      fi

      ZIP_CODE="$(printf 'header = "JOB-TOKEN: %s"\n' "$CI_JOB_TOKEN" \
        | curl --silent --show-error --config - --output /dev/null --write-out '%{http_code}' "$ZIP_URL")"
      if [ "$ZIP_CODE" != "404" ]; then
        echo "Expected 404 before upload, got HTTP ${ZIP_CODE}. If ${ZIP_NAME} is not in releases.json, delete it from Package Registry and retry, or tag a new patch release." >&2
        exit 1
      fi

      composer install --no-dev --no-scripts --prefer-dist --no-interaction --no-progress --optimize-autoloader
      rm -rf vendor/bin
      mkdir -p "$STAGE/$PLUGIN_SLUG" build
      cp -R "$MAIN_FILE" vendor "$STAGE/$PLUGIN_SLUG/"
      [ -z "$(find "$STAGE/$PLUGIN_SLUG" -type l -print -quit)" ] || { echo "Symlinks not allowed." >&2; exit 1; }

      (cd "$STAGE" && zip -qr "$OLDPWD/build/$ZIP_NAME" "$PLUGIN_SLUG" -x '*/.git*' '*/tests/*')
      SHA256="$(php -r 'echo hash_file("sha256", $argv[1]);' "build/$ZIP_NAME")"
      SIZE="$(wc -c < "build/$ZIP_NAME" | tr -d ' ')"
      PRERELEASE=false; case "$VERSION" in *-*) PRERELEASE=true ;; esac

      printf 'header = "JOB-TOKEN: %s"\n' "$CI_JOB_TOKEN" \
        | curl --fail-with-body --silent --show-error --config - --upload-file "build/${ZIP_NAME}" "$ZIP_URL"

      jq \
        --arg package_id "$PLUGIN_SLUG" --arg id "rel-${VERSION}" --arg tag "$TAG" \
        --argjson prerelease "$PRERELEASE" --arg published_at "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" \
        --arg details_url "${CI_PROJECT_URL}/-/tags/${TAG}" \
        --arg filename "$ZIP_NAME" --argjson size "$SIZE" --arg sha256 "$SHA256" \
        --arg commit "$CI_COMMIT_SHA" --arg zip_url "$ZIP_URL" \
        '{package_id: $package_id, releases: ([{id:$id, tag:$tag, prerelease:$prerelease, published_at:$published_at, details_url:$details_url, filename:$filename, size:$size, sha256:$sha256, commit_identity:$commit, zip_url:$zip_url}] + [.releases[] | select(.tag != $tag)])[:20]}' \
        "$STAGE/current.json" > build/releases.json

      printf 'header = "JOB-TOKEN: %s"\n' "$CI_JOB_TOKEN" \
        | curl --fail-with-body --silent --show-error --config - --upload-file "build/releases.json" "$MANIFEST_URL"
      SCRIPT
```

By default, GitLab allows duplicate filenames in a Generic Package version and serves the **most recently uploaded file** on download. That lets `manifest/releases.json` update in place (older file revisions remain in the registry until cleaned up). If your group turns off **Allow duplicates** under **Settings → Packages and registries → Duplicate packages**, add an exception regex for the manifest package so `releases.json` uploads still succeed.

`[:20]` keeps `releases.json` small. The updater offers a site the 8 newest releases on its channel, so raise the number if you often publish more than a dozen prereleases between stable releases.

## How do I know it worked?

1. Push a tag (`git tag v1.2.4 && git push origin v1.2.4`) and confirm `publish_release` succeeds.
2. Run `curl -I https://gitlab.com/api/v4/projects/<id>/packages/generic/example-plugin/manifest/releases.json` and confirm HTTP `200` with no redirect.
3. Download the ZIP from **Deploy → Package Registry** and run `unzip -l example-plugin-1.2.4.zip` to confirm one `example-plugin/` root folder containing `vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php`.
4. On a WordPress site running an older version, click **Check for updates** (or run `wp ran-release-updater status`) and confirm `target_active` and offered version `1.2.4`.

## When something goes wrong

| Code or fault | Likely cause | Fix |
| --- | --- | --- |
| `Expected 404 before upload` | A previous run uploaded the ZIP but failed before updating `releases.json`. | Nothing has been offered to sites yet: delete that one ZIP from Package Registry and re-run, or tag a new patch release. Never delete a ZIP listed in `releases.json`. |
| `redirect_blocked` | Self-managed GitLab redirected to object storage (`proxy_download: false`). | Set `proxy_download: true` for packages, or serve `releases.json` without redirects and allowlist the storage origin for ZIPs. |
| `repository_access_unavailable` | Private project/registry or wrong project ID. | Check public visibility and project ID, or use [Authenticated releases](authenticated-releases.md). |
| `repository_identity_changed` | `package_id` does not match the plugin folder name. | Set `PLUGIN_SLUG` to the exact folder name. |
| `response_invalid` | Malformed JSON or HTML sign-in page returned. | Confirm `manifest_url` returns `200` JSON anonymously. |
| `download_digest_mismatch` | A second ZIP with different bytes was uploaded to the same version. | Tag a new patch release instead of reusing a version. |

## Where next

- [Using another release host](../other-hosts.md): full `releases.json` rules, custom providers, and automatic updates.
- [Authenticated releases](authenticated-releases.md): private GitLab projects (`Private-Token` / `Basic`) and signed URLs.
- [Failure codes](../failure-codes.md): every status, rejection, and fault code.
