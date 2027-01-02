# Bitbucket Pipelines

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this recipe when your plugin or theme lives in a **public** Bitbucket Cloud repository and you want tag builds to publish SHA-256-verified updates without a custom provider. For private repositories, use [Authenticated releases](authenticated-releases.md) or [S3, R2, or a CDN](s3-r2-cdn.md).

`json_manifest()` never follows redirects when fetching `releases.json` (any `30x` fails with `redirect_blocked`), and your `Update URI` host must match the manifest host. Bitbucket Downloads answers `302` to a signed URL on `https://bbuseruploads.s3.amazonaws.com`, so `releases.json` cannot live in Downloads. Bitbucket's raw branch endpoint (`https://bitbucket.org/<workspace>/<repo>/raw/main/releases.json`) answers `200` directly with an `ETag` and a 15-minute cache, so this pipeline uploads the ZIP to Downloads and commits `releases.json` to `main` with `[skip ci]`.

## What you need

- A **public** Bitbucket Cloud repository with Pipelines enabled.
- A Repository Access Token with read and write access to the repository (`repository` and `repository:write` scopes), saved as a **Secured** repository variable `BITBUCKET_ACCESS_TOKEN`.
- `"config": { "platform": { "php": "8.2.0" } }` in `composer.json` matching `Requires PHP`, because `composer:2` runs a newer PHP.
- `Update URI: https://bitbucket.org/acme/example-plugin` in your plugin header, and `package_id` set to your plugin's folder name (`example-plugin`, the default `repository_id` for `json_manifest()`).

## 1. Register the updater

Add this at top level in `example-plugin/example-plugin.php` before `plugins_loaded`:

```php
<?php

$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar
	->json_manifest(
		manifest_url: 'https://bitbucket.org/acme/example-plugin/raw/main/releases.json',
		allowed_download_origins: array( 'https://bbuseruploads.s3.amazonaws.com' )
	)
	->plugin( __FILE__ );

$release_updater->register();
```

For a theme, read `Version` from `style.css` and register with `->theme( __DIR__ . '/style.css' )` in `functions.php`.

`https://bbuseruploads.s3.amazonaws.com` is a shared host that Bitbucket controls and can change; `sha256` in `releases.json` is what protects the downloaded ZIP. Updates install manually by default — see [Automatic updates](../other-hosts.md#automatic-updates) (`with_allow_mutable_automatic_updates( true )`).

## 2. Add `bitbucket-pipelines.yml`

Save this at the repository root. List every file and folder your plugin needs at runtime on the `cp` line, and publish one tag at a time so concurrent pushes to `main` do not collide:

```yaml
image: composer:2

pipelines:
  tags:
    'v*':
      - step:
          name: Build ZIP and publish manifest
          script:
            - apk add --no-cache bash curl git jq zip
            - |
              bash -euo pipefail <<'SCRIPT'
              PLUGIN_SLUG="example-plugin"
              MAIN_FILE="example-plugin.php"
              MANIFEST_BRANCH="main"
              TAG="${BITBUCKET_TAG}"
              VERSION="${TAG#v}"
              [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || { echo "Bad tag: $TAG" >&2; exit 1; }

              HEADER="$(sed -nE 's/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+)[[:space:]]*$/\1/p' "$MAIN_FILE" | sed -n 1p)"
              [ "$HEADER" = "$VERSION" ] || { echo "Header ($HEADER) != tag ($TAG)." >&2; exit 1; }

              STAGE="$(mktemp -d)"
              trap 'rm -rf "$STAGE"' EXIT
              git fetch origin "refs/heads/${MANIFEST_BRANCH}:refs/remotes/origin/${MANIFEST_BRANCH}"
              if git show "origin/${MANIFEST_BRANCH}:releases.json" > "$STAGE/current.json" 2>/dev/null; then
                jq -e 'type == "object" and (.releases | type == "array")' "$STAGE/current.json" >/dev/null
              else
                jq -n --arg id "$PLUGIN_SLUG" '{package_id: $id, releases: []}' > "$STAGE/current.json"
              fi

              EXISTING_COMMIT="$(jq -r --arg tag "$TAG" '(.releases[] | select(.tag == $tag) | .commit_identity) // empty' "$STAGE/current.json" | sed -n 1p)"
              if [ -n "$EXISTING_COMMIT" ]; then
                [ "$EXISTING_COMMIT" = "$BITBUCKET_COMMIT" ] && { echo "$TAG already published."; exit 0; }
                echo "Refusing to replace $TAG ($EXISTING_COMMIT) with $BITBUCKET_COMMIT." >&2; exit 1
              fi

              ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
              API_URL="https://api.bitbucket.org/2.0/repositories/${BITBUCKET_WORKSPACE}/${BITBUCKET_REPO_SLUG}/downloads"
              CODE="$(printf 'header = "Authorization: Bearer %s"\n' "$BITBUCKET_ACCESS_TOKEN" \
                | curl --silent --show-error --config - --output /dev/null --write-out '%{http_code}' "${API_URL}/${ZIP_NAME}")"
              if [ "$CODE" != "404" ]; then
                echo "Expected 404 before upload, got HTTP ${CODE}. If ${ZIP_NAME} is not in releases.json, delete it from Downloads and retry, or tag a new patch release." >&2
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

              printf 'header = "Authorization: Bearer %s"\n' "$BITBUCKET_ACCESS_TOKEN" \
                | curl --fail --silent --show-error --config - --form "files=@build/${ZIP_NAME}" "$API_URL"

              git checkout -B "$MANIFEST_BRANCH" "origin/$MANIFEST_BRANCH"
              jq \
                --arg package_id "$PLUGIN_SLUG" --arg id "rel-${VERSION}" --arg tag "$TAG" \
                --argjson prerelease "$PRERELEASE" --arg published_at "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" \
                --arg details_url "https://bitbucket.org/${BITBUCKET_WORKSPACE}/${BITBUCKET_REPO_SLUG}/src/${TAG}" \
                --arg filename "$ZIP_NAME" --argjson size "$SIZE" --arg sha256 "$SHA256" \
                --arg commit "$BITBUCKET_COMMIT" \
                --arg zip_url "https://bitbucket.org/${BITBUCKET_WORKSPACE}/${BITBUCKET_REPO_SLUG}/downloads/${ZIP_NAME}" \
                '{package_id: $package_id, releases: ([{id:$id, tag:$tag, prerelease:$prerelease, published_at:$published_at, details_url:$details_url, filename:$filename, size:$size, sha256:$sha256, commit_identity:$commit, zip_url:$zip_url}] + [.releases[] | select(.tag != $tag)])[:20]}' \
                "$STAGE/current.json" > releases.json

              git add releases.json
              git commit -m "[skip ci] Publish ${TAG} release manifest"
              git push "$BITBUCKET_GIT_HTTP_ORIGIN" "$MANIFEST_BRANCH"
              SCRIPT
```

The token goes to `curl` over stdin (`--config -`) so it never appears in process arguments or echoed logs. Checking `releases.json` and expecting `404` before upload stops re-runs from creating duplicate entries or overwriting a published ZIP (Bitbucket's Downloads API otherwise replaces matching filenames). `[:20]` keeps the file small. The updater offers a site the 8 newest releases on its channel, so raise the number if you often publish more than a dozen prereleases between stable releases.

## How do I know it worked?

1. Push a tag (`git tag v1.2.4 && git push origin v1.2.4`) and wait for the pipeline.
2. Run `curl -I https://bitbucket.org/<workspace>/<repo>/raw/main/releases.json` and confirm HTTP `200` with an `ETag`.
3. Download the ZIP and run `unzip -l example-plugin-1.2.4.zip` to confirm one `example-plugin/` root folder containing `vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php`.
4. On a WordPress site running an older version, click **Check for updates** (or run `wp ran-release-updater status`) and confirm `target_active` and offered version `1.2.4`.

## When something goes wrong

| Code or fault | Likely cause | Fix |
| --- | --- | --- |
| `Expected 404 before upload` | A previous run uploaded the ZIP but failed before pushing `releases.json`. | Nothing has been offered to sites yet: delete that one ZIP from Downloads and re-run, or tag a new patch release. Never delete a ZIP listed in `releases.json`. |
| `redirect_blocked` | `manifest_url` points at `/downloads/` instead of `/raw/main/`, or S3 origin missing from `allowed_download_origins`. | Use `/raw/<branch>/releases.json` and keep `https://bbuseruploads.s3.amazonaws.com` allowed. |
| `repository_access_unavailable` | Private repository or wrong branch name. | Make it public, fix the branch, or use [Authenticated releases](authenticated-releases.md). |
| `repository_identity_changed` | `package_id` does not match the plugin folder name. | Set `PLUGIN_SLUG` to the exact folder name. |
| `download_digest_mismatch` | ZIP in Downloads changed after `releases.json` was written. | Tag a new patch release instead of replacing a ZIP. |
| `archive_version_mismatch` | `Version:` header inside the ZIP disagrees with the tag. | Update `Version:` before tagging. |

## Where next

- [Using another release host](../other-hosts.md): full `releases.json` rules, redirects, and automatic updates.
- [Authenticated releases](authenticated-releases.md): private repositories and signed download URLs.
- [Failure codes](../failure-codes.md): every status, rejection, and fault code.
