# Failure codes

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this page to look up any public code or reason returned by `status()`, `diagnostics()`, `WP_Error`, `releases()`, control filters, or observation hooks, and see what to do next.

Tokens, credentials, signed or full URLs, filesystem paths, digests, raw exception messages, and markup never appear in codes, reasons, or `detail` strings. Free text in `detail` is at most 120 printable ASCII bytes. If any of it looks unsafe, the whole text becomes `null`. Still escape it on output.

Native WordPress install failures return a `WP_Error` with code `ran_wp_release_updater_<failure_code>`, a fixed English fallback message, and data keys `reason`, `detail` (`?string`), and optional `wordpress_code`. Map the code or `reason` to localized text in your own plugin rather than parsing the fallback message.

## Target registration and status codes

Found in `$handle->status()['code']`, `$handle->diagnostics()`, and `$registrar->diagnostics()`.

### Lifecycle states

| Code | Meaning | What to do |
| --- | --- | --- |
| `target_unregistered` | `register()` hasn't been called yet. | Call `$release_updater->register()`. |
| `target_queued` | Queued; settings are checked at `after_setup_theme`. | No action needed; recheck after `after_setup_theme`. |
| `target_active` | Target is live and hooks are registered. | Normal active state. |
| `target_duplicate` | Same target registered again with identical settings. | Reuse the existing handle or remove the duplicate call. |
| `declaration_deferred_operation_started` | Registered after an update operation already began for this package type. | Register earlier (before `plugins_loaded`). |
| `runtime_active` | Selected runtime loaded cleanly. | Normal broker state. |
| `activation_in_progress` | Broker activation is currently running. | Wait for `after_setup_theme` to finish. |
| `update_completed` | Native install finished and passed post-install checks. | Normal completion entry in `diagnostics()`. |

### Configuration and target registration failures

| Code | Meaning | What to do |
| --- | --- | --- |
| `declaration_invalid` | Invalid target arguments, guards, mutation callback pair, `canonical_update_uri`, or custom `source`. | Check argument types, pair `begin`/`complete` with `with_operation_guard()`, and verify `json_manifest()`, `with_source()`, or `with_release_source()` inputs. |
| `provider_code_invalid` | `provider` isn't a valid lowercase identifier (`a–z`, `0–9`, `_`, `-`, max 32 chars). | Pass `'github'` or a valid lowercase code. |
| `repository_locator_invalid` | `repository` is `''` (empty), over 512 bytes, has whitespace/control chars, invalid format, or was omitted (`null`) while `canonical_update_uri` was explicitly passed. | Fix `repository` (and pass **both** `repository` and `canonical_update_uri` when using a custom path on your host). |
| `repository_identity_invalid` | `repository_id` is `''` (empty), over 191 bytes, has whitespace/control chars, or was omitted (`null`) on a source other than `json_manifest()` (GitHub, `with_source()`, or `with_release_source()`). | Pass a valid stable ID string (`repository_id` is required for every source except `json_manifest()`). |
| `release_channel_invalid` | `channel` isn't `'stable'` or `'prerelease'`. | Pass `'stable'` or `'prerelease'`. |
| `update_policy_invalid` | `update_policy` isn't `'manual'`, `'automatic'`, `'forced-off'`, or `'disabled'`. | Pass one of the four policy names. |
| `credential_resolver_invalid` | `credentials` isn't callable, or was passed alongside `json_manifest()`, `with_source()`, or `with_release_source()`. | Pass a callable or `null` (must be `null` with `json_manifest()`, `with_source()`, or `with_release_source()`). |
| `maximum_artifact_bytes_invalid` | `maximum_artifact_bytes` isn't a positive integer. | Pass a positive byte integer. |
| `unsupported_provider` | Unknown `provider` without `json_manifest()`, `with_source()`, or `with_release_source()`. | Use `'github'`, or bind a source with `json_manifest()`, `with_source()`, or `with_release_source()`. |
| `target_declaration_conflict` | Same package registered twice with different settings, `Update URI`, source object, or closures. | Align both registrations and reuse the same source object or closure references. |

### Installed package location and header failures

Also appear in `status()['native']['failure_code']` and `WP_Error` during update checks or installs.

| Code | Meaning | What to do |
| --- | --- | --- |
| `installed_file_invalid` | Path isn't an absolute valid file path or plugin folder/file name exceeds limits. | Pass `__FILE__` or `__DIR__ . '/style.css'` with a valid [folder name](integration.md#folder-names-and-archive-layout). |
| `installed_file_missing` | Registered main file or `style.css` doesn't exist. | Verify the file path passed to `plugin()` or `theme()`. |
| `installed_file_unreadable` | File can't be read or resolved. | Check filesystem permissions. |
| `installed_file_not_regular` | Path isn't a regular file. | Point to the actual plugin `.php` file or theme `style.css`. |
| `installed_file_symlink` | Registered file is a symbolic link. | Use a real file inside the plugin or theme directory. |
| `installed_file_outside_root` | File lies outside WordPress's plugin/theme directory, crosses an internal symlink, or is a theme copy shadowed by another theme folder that WordPress uses instead. | Install the package under the standard plugins or themes directory. For a duplicate theme copy, remove the extra copy or register the updater from the copy WordPress uses. |
| `installed_file_root_ambiguous` | File matches more than one registered root. | Resolve duplicate entries in `$wp_plugin_paths` or theme directories. |
| `installed_file_changed` | File changed on disk while headers were read. | Retry after deployment finishes. |
| `plugin_root_level_unsupported` | Single-file plugin placed directly in `wp-content/plugins/` without a subfolder. | Move the plugin into its own folder. |
| `theme_header_file_invalid` | Theme file isn't `style.css`. | Pass `__DIR__ . '/style.css'`. |
| `theme_nested_identity_unsupported` | Theme `style.css` is nested or has an invalid folder name. | Keep `style.css` directly inside one valid theme folder. |
| `installed_header_missing` | Missing `Plugin Name`/`Theme Name`, `Version`, or `Update URI`. | Add the required headers. |
| `installed_header_ambiguous` | Duplicate header key anywhere in the first 8 KiB of the main file or `style.css` (including later comment blocks, even after code, matching WordPress `get_file_data()`). | Reword or remove the extra `Name:`-style line in the first 8 KiB (`@version` and `@author` PHPDoc tags without a colon are fine). |
| `installed_header_invalid` | Header has invalid `Version`, `Requires PHP`, `Requires at least`, `Template`, or invalid characters/length. | Fix the malformed header value. |
| `installed_update_uri_mismatch` | Installed `Update URI` doesn't match the registered repository or `canonical_update_uri`, or (when `repository` is omitted) uses a different host than the source's `web_origin`, extra path segments such as `/releases`, or a `.git` suffix. | Make the header match the canonical `<web_origin>/<repository>` URL without extra path parts or `.git`. |
| `installed_requirement_incompatible` | Installed `Requires PHP` or `Requires at least` isn't met by this site (or the runtime PHP/WordPress version couldn't be verified). | Fix the header or upgrade PHP/WordPress. |

### Runtime selection and target-fault codes

| Code | Meaning | What to do |
| --- | --- | --- |
| `activation_boundary_missed` | First bootstrap loaded after `after_setup_theme` already ran. | Require `bootstrap.php` before `plugins_loaded`. |
| `runtime_candidate_invalid` | A bundled copy of the library is damaged or incomplete (in `$registrar->diagnostics()`). | Reinstall the plugin that bundles it. Listen to `ran_wp_release_updater_runtime_failed_v1` for the reason. |
| `late_candidate_rejected` | Another copy registered after runtime selection finished. | Load all bundled copies before `after_setup_theme`. |
| `runtime_environment_invalid` | Current PHP or WordPress version or network ID couldn't be validated. | Check `wp_get_wp_version()` (or `$wp_version` on WordPress 6.5–6.6) and PHP runtime configuration. |
| `runtime_selection_inactive` | No bundled copy could be used: each one needs a newer PHP or WordPress version, or has a missing, empty, or unreadable file. | Check the reported reason. Update PHP or WordPress if a version is too old; otherwise reinstall the plugin or theme that includes the damaged copy. |
| `runtime_load_failed` | Selected `runtime.php` or a required runtime file was missing, unreadable, threw while loading, or had a class or interface already loaded from another folder. | If a file is missing or damaged, reinstall cleanly. If another plugin or autoloader loaded this library's classes directly, stop it from doing so and load this library through `bootstrap.php` instead. |
| `runtime_handoff_invalid` | Runtime handoff failed, or this target's handle faulted (contained to this target). | Listen to `ran_wp_release_updater_runtime_failed_v1` for the exact stage and reason. |
| `protocol_conflict_inactive` | Incompatible copies of the library couldn't share the request broker, the broker was replaced, or this plugin's own copy is damaged. | Check the reason on `ran_wp_release_updater_runtime_failed_v1`. For `candidate_files_missing` or `candidate_unreadable`, reinstall this plugin. Otherwise, update all plugins bundling the library to compatible versions. |
| `target_composition_failed` | Target couldn't be composed (for example missing `$wpdb` or hooks, or invalid environment). | Check `ran_wp_release_updater_runtime_failed_v1` for the exact reason. |
| `target_registration_threw`, `target_status_threw`, `target_status_invalid`, `target_diagnostics_threw`, `target_diagnostics_invalid`, `target_refresh_threw`, `target_refresh_invalid` | Contained per-target fault recorded in that target's `diagnostics()`. | Inspect `runtime_failed_v1` detail for the exception class name. |

## Native update checks and candidate validation

Found in `status()['native']['candidate_validation_code']`, `check_releases_v1`, `refresh_target_v1`, and `check_completed_v1`. The [installed-package codes](#installed-package-location-and-header-failures) and `runtime_liveness_lost` can appear here too.

| Code / reason | Meaning | What to do |
| --- | --- | --- |
| `update_available` | Eligible newer release offered. | Ready to install. |
| `newer_release_observed` | Read-only check found a newer manually eligible release (not offered). | Install explicitly if desired. |
| `no_candidates` | Listing succeeded and found no eligible releases. | Publish a valid release. |
| `no_newer_candidate` | No release found in the search is newer than installed. | Nothing to do. If the repository has more releases than one search covers, a newer version may be outside it. |
| `candidate_rejected` | One or more newer candidates failed inspection or admission. | Check `candidate_validation_code`, and `rejections` on `check_completed_v1`. |
| `policy_disabled` | Target policy is `'disabled'`. | Switch policy to `'manual'` or `'automatic'`, or use `check_releases_v1`. |
| `policy_forced_off` | Target policy is `'forced-off'`. | Change site policy to enable checks or updates. |
| `discovery_not_admitted` | Discovery skipped before listing. | Check target state and policy. |
| `filesystem_unsupported` | WordPress isn't using the `direct` filesystem method. | Enable `direct` filesystem access on the host. |
| `runtime_identity_invalid` | Installed version or `Update URI` passed by WordPress didn't match the target. | Check the installed plugin/theme headers. |
| `rate_limited` | Release host limited the request. | Wait, then try again. `fault['retry_after']` on `check_completed_v1` says how many seconds, when the host gives a time. |
| `credential_unavailable` | `credentials` callback threw or returned something that isn't a token. | Fix the callback or the token. |
| `repository_access_unavailable` | Release host refused access to the repository, or it doesn't exist. | Check the token's access and the repository name. |
| `repository_identity_changed` | Live repository ID (or `releases.json` `package_id`) no longer matches `repository_id` (or the installed package's folder name when `repository_id` was omitted on `json_manifest()`). | Stop; check whether the repository was moved or replaced, or verify `package_id` matches your folder name. |
| `plan_feature_unavailable` | Release host returned HTTP `402`. | Check your release host plan. |
| `search_exhausted` | The search reached its limit without finding a usable release. | This doesn't mean the package is up to date. Install a chosen release instead. |
| `not_modified` | Release host says nothing changed since the last check (`status: 'skipped'`). | No action needed. |
| `release_list_failed` | Release listing failed for another reason, such as a network error. | Check `fault` on `check_completed_v1` for the cause. |
| `candidate_list_invalid` | Provider returned a malformed or oversized (>8) candidate list. | Fix custom `list_releases()` output. |
| `candidate_invalid` | Candidate lacked valid identity, tag, or version, or the list itself was invalid. | Fix release tag or custom source metadata. |
| `candidate_not_newer` | Candidate version is same as or older than installed. | Normal for older releases; use an exact install to downgrade. |
| `candidate_inspection_failed` | Resolving candidate metadata failed. | Check `fault` or `rejections` on `check_completed_v1`. |
| `candidate_admission_rejected` | Your `with_descriptor_admission()` callback didn't return `true`. | Check your admission callback rules. |
| `candidate_descriptor_mismatch` | Resolved release didn't match the listed `release_identity`, `tag`, or `version`. | Ensure `list_releases()` and `resolve_release()` agree. |
| `offer_token_unavailable` | Update token exceeded size bounds or couldn't be encoded. | Shorten oversized metadata fields. |
| `archive_identity_verified` | Archive passed validation. | Informational success code. |
| `runtime_busy` | Native install is already running for this target. | Retry after the install completes. |
| `unexpected_failure` | Unclassified error during check or install. | Check error logs and retry. |

When `reason` is `release_list_failed` or `candidate_inspection_failed` in a report, `check_completed_v1` gives the cause instead, in both `reason` and `fault['code']`. It's usually `operation_failed` or `runtime_unavailable`.

**Release notes never block updates:** Malformed, HTML-laden, or oversized release notes or `changelog_html` entries are safely escaped or truncated when rendering **View details** and can never fail discovery, admission, or installation.

## Native install and `WP_Error` codes

Found in `status()['native']['failure_code']`, `WP_Error` (`ran_wp_release_updater_<code>`), `last_native_outcome['outcome']`, and `operation_failed_v1`.

### Admission, custody, and install failures

| Code | Meaning | What to do |
| --- | --- | --- |
| `policy_blocked` | Target policy is `'disabled'` or `'forced-off'`, or file modifications are disabled (`DISALLOW_FILE_MODS` / `wp_is_file_mod_allowed()`, reason `file_mods_disabled` when a download or extraction is refused; an exact install refused earlier returns `policy_blocked` without a reason; automatic updates are skipped). | Change policy or allow file modifications before updating. |
| `runtime_liveness_lost` | Runtime or `with_operation_guard()` became inactive, or mutation `begin()` failed. | Re-establish authority and retry in a fresh request. |
| `binding_fence_lost` | Couldn't acquire, keep, or verify WordPress's `auto_updater.lock` (`reason`: `lock_held`, `lock_token_invalid`, `core_lock_held`, `core_lock_invalid`, `lock_stale_release_failed`, `lock_stale_reinsert_failed`, or `lock_storage`; also shown alongside `binding_fence_lost` in Site Health). An earlier `upgrader_pre_download` `WP_Error` comes back unchanged instead. | If another update is running (`lock_held`, `core_lock_held`), wait and retry. If a lock is malformed (`lock_token_invalid`, `core_lock_invalid`), waiting won't help: inspect the stored lock option and remove it if it's corrupt. For `lock_stale_release_failed` or `lock_stale_reinsert_failed`, retry after confirming no competing updater is writing `auto_updater.lock`. For `lock_storage`, check the database. |
| `target_is_working_copy` | Target folder contains `.git`, `.svn`, `.hg`, or `.bzr`, or the package directory itself is a symlink (`reason: 'target_is_symlink'`). | Update via version control or install into a regular non-symlinked directory; release updates refuse working copies and symlinked target directories. |
| `runtime_package_identity_invalid` | Installed package path, version, or `Update URI` no longer matches. | Check installed headers and files. |
| `confirmation_changed` | Confirmed `artifact_identity`, `artifact_sha256`, or `installed_version` changed. | Refresh release details and have the operator confirm again. |
| `descriptor_admission_rejected` | `with_descriptor_admission()` refused the release. | Check your admission policy. |
| `unverified_pre_download` | Pre-download check failed (`reason`: `filesystem_unsupported`, `download_token_invalid`, `descriptor_admission_rejected`, `download_version_not_admitted`, `candidate_not_eligible`, `exact_token_unexpected`, `runtime_liveness_lost`). | Refresh updates and retry from a fresh offer. |
| `unverified_pre_download_result` | Another `upgrader_pre_download` filter returned an unexpected value. | Check conflicting plugins hooking `upgrader_pre_download`. |
| `unverified_pre_unzip_result` | Another `pre_unzip_file` filter returned an unexpected non-null value for an owned archive. | Check conflicting plugins hooking `pre_unzip_file`. |
| `acquisition_failed` | Couldn't inspect, download, or stage the ZIP (`reason` may be a transport/HTTP fault or `temp_unwritable`, including when `DISALLOW_FILE_MODS` blocks a `WP_CONTENT_DIR` temp fallback). | Check host connectivity, credentials, file-modification policy, and temp directory permissions. |
| `release_changed` | Release metadata or asset changed after it was offered. | Refresh updates to inspect the updated release. |
| `download_digest_mismatch` | Downloaded bytes didn't match the expected SHA-256 digest. | Retry; if persistent, check the published asset. |
| `download_size_mismatch` | Downloaded byte count didn't match expected size. | Retry; if persistent, check the release host. |
| `acquisition_identity_invalid` | Acquired archive failed validation or changed before handoff. | Check archive validity or retry. |
| `archive_changed_before_extraction` | Verified archive or lock changed before WordPress unzipped it. | Retry; check for concurrent cleanup or disk changes. |
| `unverified_pre_install` | Pre-install verification failed. | Retry; verify lock and filesystem state. |
| `staged_package_identity_invalid` | Extracted package folder or headers didn't match the admitted release. | Check the ZIP's folder name and headers. |
| `unverified_install_result` | WordPress returned an error (`reason: 'core_install_error'`, check `wordpress_code`) or missing result (`install_result_missing`). | Inspect `wordpress_code` and filesystem permissions. |
| `outcome_uncertain` | WordPress ran, but final post-install or cleanup checks couldn't prove success. | Inspect the installed package on disk before retrying. |
| `plan_feature_unavailable` | Release host returned HTTP `402` (plan feature unavailable). | Check your release host plan. |
| `cleanup_failed` | Emitted on `operation_failed_v1` (`stage: 'cleanup'`) when a temp archive couldn't be removed. | Check temp directory permissions and remove stray files. |
| `lease_release_failed` | Emitted on `operation_failed_v1` (`stage: 'cleanup'`) when `auto_updater.lock` couldn't be released. | Check database health and lock option state. |

### Archive validation codes

| Code | Meaning | What to do |
| --- | --- | --- |
| `archive_unreadable` | ZIP couldn't be opened with `ZipArchive::CHECKCONS \| ZipArchive::RDONLY` or streamed (`reason`: `zip_not_archive`, `zip_inconsistent`, `zip_crc_error`, `zip_file_missing`, `zip_open_error`, `zip_read_error`, `zip_seek_error`, `zip_memory_error`, `zip_exists_error`, or `archive_open_failed`). | Rebuild and re-upload a valid ZIP. |
| `archive_zip_extension_unavailable` | PHP `zip` extension (`ZipArchive`) isn't loaded or `unzip_file_use_ziparchive` returned `false`. | Enable PHP `ext-zip` and allow `ZipArchive` extraction (PclZip fallback is refused). |
| `archive_encrypted` | ZIP contains encrypted entries. | Build an unencrypted ZIP. |
| `archive_entry_limit` | ZIP exceeds 10,000 entries. | Trim unnecessary files from the release ZIP. |
| `archive_entry_unreadable` | An entry inside the ZIP couldn't be read or its stream size disagreed with its header. | Rebuild the ZIP. |
| `archive_size_limit` | Expanded size exceeds 4× `maximum_artifact_bytes`, directory has payload, or ratio exceeds 100:1 (`reason`: `archive_expanded_limit`, `entry_directory_payload`, `entry_compression_ratio`). | Reduce archive size or raise `maximum_artifact_bytes`. |
| `archive_path_unsafe` | Unsafe entry path, symlink/special file, root version-control folder/file (`.git`, `.svn`, `.hg`, or `.bzr` directly inside the package folder), or unnormalizable UTF-8 (`reason`: `path_*`, `component_*`, `entry_*`, `file_parent_collision`, `utf8_intl_unavailable`, `utf8_mbstring_unavailable`, `utf8_normalization_failed`). | Remove symlinks, traversal, root `.git`/`.svn`/`.hg`/`.bzr` entries, reserved names, or problematic filenames. |
| `archive_path_duplicate` | Two entries collide after case/Unicode folding. | Remove duplicate case-colliding files from the ZIP. |
| `archive_root_mismatch` | Top-level folder doesn't match (`reason`: `archive_empty`, `archive_root_unexpected`, `archive_root_multiple`, `archive_root_loose_file`). | Package exactly one top-level folder matching the installed folder. |
| `archive_header_missing`, `archive_header_duplicate`, `archive_header_unreadable` | Expected main plugin file or `style.css` is missing, duplicated (including a second top-level plugin `.php` file with a `Plugin Name:` header), or unreadable. | Include one valid main header file at the expected path, and remove any extra top-level `.php` file or its `Plugin Name:` header. |
| `archive_metadata_identity_mismatch` | `Plugin Name`/`Theme Name` or child-theme `Template` changed. | Keep package name and `Template` consistent. |
| `archive_update_uri_mismatch` | Archive `Update URI` doesn't match the target. | Set `Update URI` to the canonical repository URL. |
| `archive_version_mismatch` | Archive `Version` header doesn't match the release tag. | Match the header `Version` to the tag before building. |
| `archive_php_requirement_incompatible` | Archive `Requires PHP` is higher than the site's PHP version, or isn't a valid version number (`reason`: `header_invalid`). | Upgrade PHP or correct the header. |
| `archive_wordpress_requirement_incompatible` | Archive `Requires at least` is higher than the site's WordPress version, or isn't a valid version number (`reason`: `header_invalid`). | Upgrade WordPress or correct the header. |
| `archive_file_identity_mismatch` | Downloaded file identity or digest changed during validation. | Retry the update. |
| `archive_target_policy_invalid` | Target binding policy didn't match the release descriptor. | Check target registration settings. |

## Exact-install codes

Returned by `ran_wp_release_updater_install_exact_release_v1`. It can also return the installed-package, check, install, and archive codes above.

| Code | Meaning | What to do |
| --- | --- | --- |
| `update_completed` | Exact install succeeded and finalized (`status: 'installed'`). | Done. |
| `release_older` | Release is older than installed and `$older_intended` wasn't literal `true`. | Confirm downgrade with the operator, then pass `true`. |
| `invalid_release` | Invalid `release_identity`, `tag`, three-part `expected_version`, or uncomparable version. | Pass valid values from the same listing entry. |
| `candidate_not_eligible` | Release didn't meet manual eligibility assurance requirements (for example `exact_reacquisition_supported` is `false`), or your admission callback refused it during an exact install. Checks report `candidate_admission_rejected` when a callback refuses. | Check the release's assurance facts or what your admission callback returned. |
| `release_unavailable` | Release couldn't be resolved or bound. | Refresh the release list and verify the release still exists. |
| `confirmation_changed` | Confirmed `artifact_identity`, `artifact_sha256`, or `installed_version` was missing or didn't match. | Re-inspect and have the operator confirm again. |
| `wordpress_unavailable` | Required WordPress upgrader/skin classes aren't loaded. | Require `wp-admin/includes/file.php` and `class-wp-upgrader.php` first. |
| `maintenance_active` | WordPress's `.maintenance` file is already active (less than 10 minutes old), or is symlinked, unreadable, or malformed (those don't expire automatically). | Wait up to 10 minutes if a normal update is running; if `.maintenance` is symlinked, unreadable, or malformed, inspect and remove it before retrying. |
| `backup_restore_pending` | Synchronous temporary backup restoration failed or remained pending (`status: 'pending'`). When restoration failed, the old files remain in `wp-content/upgrade-temp-backup/`, `.maintenance` is turned on for up to 10 minutes, and `auto_updater.lock` is kept for up to an hour. | Inspect `wp-content/upgrade-temp-backup/` and verify package state before retrying. |
| `cleanup_failed` | The updater couldn't remove its temporary ZIP. | Inspect `finalization['commit']` and clean temp storage. |
| `host_completion_failed` | Your `complete()` mutation callback threw. | Inspect `finalization['commit']` and reconcile your host marker. |
| `lease_release_failed` | Standalone `auto_updater.lock` couldn't be released. | Check database health and lock option state. |
| `install_commit_failed` | Commit step didn't complete synchronously. | Verify the installed package before retrying. |

## Release-source codes

Returned in `$result['code']` from `$source->list()`, `inspect()`, and `acquire()`.

Success codes: `releases_listed`, `releases_not_modified`, `release_inspected`, `release_acquired`.

| Failure code | Meaning | What to do |
| --- | --- | --- |
| `invalid_configuration` | Invalid `releases()` arguments or `list()` `$conditional` array. | Fix configuration or conditional header format. |
| `invalid_release` | Invalid `release_id`, `expected_tag`, or malformed non-null `expected_fingerprint`. | Pass valid values from `list()` / `inspect()`, or `null` for one-shot acquire. |
| `runtime_not_ready` | Called before `after_setup_theme` finished. | Call operations on `init` or later. |
| `runtime_unavailable` | Runtime is inactive, displaced, or hit an unexpected error, or `operation_guard` refused. | Try once more. If it fails again, stop for this request. |
| `unsupported_provider` | Unknown `provider` without `json_manifest()`, `with_source()`, or `with_release_source()`. | Use `'github'`, or bind a source with `json_manifest()`, `with_source()`, or `with_release_source()`. |
| `filesystem_unsupported` | `inspect()` or `acquire()` called without `direct` filesystem access. | Requires `direct` filesystem method. |
| `credential_unavailable` | `credentials` callback or `download.authorize` threw or returned invalid headers/token. | Fix credential callback or token format. |
| `repository_access_unavailable` | Release host returned HTTP `401`, `403`, or `404` on repository access. | Verify token scopes and repository access. |
| `repository_identity_changed` | Live repository ID (or `releases.json` `package_id`) no longer matches `repository_id`. | Stop; verify repository wasn't renamed, moved, or swapped (or check `package_id` matches the value passed to `releases()`). |
| `release_unavailable` | Release, commit, or asset wasn't found. | Refresh the listing or choose another release. |
| `package_incompatible` | Release or ZIP violated the package contract. | Read `$result['rejections']` for the exact reasons, listed below. |
| `rate_limited` | Release host rate-limited the request (`retry_after`: `1`–`86400` seconds or `null`). | Wait before retrying; pass conditional headers when listing. |
| `plan_feature_unavailable` | Release host returned HTTP `402`. | Check your release host plan. |
| `operation_failed` | Network, malformed response, server error, or unclassified failure. | Read `$result['fault']['reason'] ?? null` for the cause, listed below, then retry with backoff. |
| `release_changed` | `acquire()` found the release no longer matches `$expected_fingerprint`. | Re-run `inspect()` and review the changed release. |
| `cleanup_failed` | Primary work finished, but the updater couldn't remove its temporary file. | Check temp directory permissions. |

### Rejection reasons

Returned in `$result['rejections']` with `package_incompatible` (and in `check_completed_v1`, without details).

| Reason | `detail` | What to do |
| --- | --- | --- |
| `release_draft` | `null` | Publish the release (drafts are rejected). |
| `tag_not_version` | release tag | Use a supported SemVer tag. |
| `tag_mismatch` | `found <tag>, expected <tag>` | Pass the release's actual tag. |
| `prerelease_not_allowed` | release tag | Publish a stable release or switch to `'prerelease'` channel. |
| `no_package_zip` | `null` | Attach one `.zip` release asset. |
| `multiple_package_zips` | `<n> ZIP assets` | Attach only one `.zip` asset per release. |
| `asset_not_uploaded` | `state <state>` | Finish uploading the asset. |
| `asset_metadata_invalid` | `null` | Fix asset filename, identity, size, or digest metadata. |
| `asset_too_large` | `<bytes> bytes, limit <bytes>` | Shrink the ZIP or raise `maximum_artifact_bytes`. |
| `digest_missing` | `null` | Ensure the host exposes a `sha256:` digest. |
| `download_size_mismatch` | `downloaded <n> bytes, expected <n>` | Retry or re-upload the asset. |
| `download_digest_mismatch` | `null` | Retry or re-upload the asset. |
| `archive_unreadable`, `archive_encrypted`, `archive_entry_limit`, `archive_path_duplicate` | `null` | Rebuild a clean, unencrypted ZIP within limits. |
| `archive_size_limit`, `archive_path_unsafe` | closed rule ID or `null` | Fix the ZIP entry or size rule named in `detail`. |
| `archive_root_mismatch` | `archive_empty`, `archive_root_multiple`, or `archive_root_loose_file` | Put every file in exactly one top-level folder. |
| `no_package_header` | `null` | Add a valid plugin main file or theme `style.css` header. |
| `package_type_mismatch` | `null` | Match `package_type` (`plugin` vs. `theme`) to the archive. |
| `header_plugin_ambiguous` | `null` | Keep only one file with a `Plugin Name:` header at the root. |
| `header_name_missing`, `header_version_missing`, `header_update_uri_missing` | `null` | Add the missing required header. |
| `header_invalid` | header key | Fix the malformed header value. |
| `header_duplicate` | header key | The check scans the full first 8 KiB of the main file or `style.css` (including later comment blocks, even after code). Reword or remove the extra `Name:`-style line (`@version` and `@author` PHPDoc tags without a colon are fine). |
| `header_version_mismatch` | `found <header>, expected <tag version>` | Match `Version` header to the release tag. |
| `header_update_uri_mismatch` | header `Update URI` (when safe) | Set `Update URI` to the canonical URL. |
| `header_requires_php_unmet`, `header_requires_wp_unmet` | header value | Fix the header or upgrade PHP/WordPress. |

### Listing drop reasons

Found in `$listing['value']['diagnostics']['drops'][*]['reason']`:

| Reason | Meaning | What to do |
| --- | --- | --- |
| `release_metadata_invalid` | Missing or malformed release fields or mismatched `version`. | Fix the release record. |
| `release_immutable_invalid` | `immutable` / `publication_immutable` wasn't a boolean. | Return a boolean (`true` or `false`). |
| `release_publication_invalid` | Missing or invalid ISO-8601 `published_at`. | Use a valid ISO-8601 UTC or offset timestamp. |
| `release_page_invalid` | `details_url` isn't a valid HTTPS URL on `web_origin`. | Use a clean HTTPS URL on the configured origin. |
| `release_draft` | Release is marked draft. | Publish the release when ready. |
| `tag_not_version` | Tag isn't supported SemVer. | Tag with `MAJOR.MINOR.PATCH` or `vMAJOR.MINOR.PATCH`. |
| `prerelease_not_allowed` | Prerelease skipped on `'stable'` channel. | Expected on `stable`; switch to `'prerelease'` to include it. |

### Transport and provider fault reasons

Found in `fault['reason']` on `check_completed_v1` and `operation_failed_v1`, and in `$result['fault']['reason']` from `list()`, `inspect()` and `acquire()`:

| Category | Reasons | What to do |
| --- | --- | --- |
| Transport & redirects | `http_timeout`, `dns_failed`, `tls_failed`, `blocked_by_site`, `transport_other`, `redirect_blocked`, `signed_url_expired` | Check connectivity, local outbound-HTTP blocks (`blocked_by_site`, such as `WP_HTTP_BLOCK_EXTERNAL`), TLS certs, allowed redirect origins (`redirect_origins` if set on a custom source, or `allowed_download_origins` for JSON manifests; when a custom source leaves `redirect_origins` out, only unsafe targets or exceeding `max_redirects` cause `redirect_blocked`), redirect count (<=5 for downloads; JSON manifests don't follow redirects and block URLs WordPress rejects), and signed URL TTL. For `dns_failed`, check the site's DNS: it couldn't look up the host. WordPress can't use a host that has only an IPv6 address, and any host with a private, reserved, or other non-public `A`/`AAAA` record (including `100.64.0.0/10`) is also refused (even if `http_request_host_is_external` allows it). Both report `redirect_blocked`, not `dns_failed`. Use a public host with an IPv4 address. |
| HTTP & rate limits | `http_401`, `http_403`, `http_404`, `http_422`, `http_5xx`, `plan_feature_unavailable`, `rate_limited`, `rate_limited_secondary` | Check credentials, repository access, host plan, and `retry_after` / `reset_at`. |
| Credentials & responses | `credential_missing`, `credential_resolver_failed`, `credential_format_invalid`, `response_invalid`, `response_too_large`, `repository_identity_changed` | Supply a saved credential (`credential_missing`, reported only by custom sources), fix credential callback (`credential_resolver_failed` / `credential_format_invalid`), host JSON response (JSON manifests are capped at 1 MiB), or repository ID binding. |
| Runtime & listing states | `runtime_unavailable`, `operation_failed`, `search_exhausted`, `not_modified`, `temp_unwritable` | Inspect runtime state, pagination limits, conditional cache hit, or temporary directory permissions. |

### Artifact exception codes

`RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact` throws `RuntimeException` with these codes from `inspect()` and `copy_to()`:

| Constant | Code | Meaning |
| --- | --- | --- |
| `TemporaryArtifact::ERROR_UNAVAILABLE` | `1001` | File changed or was discarded. |
| `TemporaryArtifact::ERROR_RUNTIME_UNAVAILABLE` | `1002` | Selected runtime is unavailable. |
| `TemporaryArtifact::ERROR_BUSY` | `1003` | Artifact is busy inside `inspect()`. |

`discard()` throws only `TemporaryArtifact::ERROR_BUSY`; otherwise it returns `true` or `false`. `copy_to()` also throws `InvalidArgumentException` for invalid paths and `RuntimeException` (code `0`) for existing files, symlinks, or copy and digest failures.

## Runtime failure hook reasons

Emitted on `ran_wp_release_updater_runtime_failed_v1` (`stage`, `code`, `reason`, `detail`, `target_type`, `submission_id`, `copy_slug`, `copy_version`):

| Stage | Closed reasons | Bounded `detail` |
| --- | --- | --- |
| `bootstrap` | `candidate_files_missing`, `candidate_unreadable`, `runtime_protocol_mismatch`, `broker_origin_invalid` | Protocol mismatch string or `null`. |
| `candidate_registration` | `candidate_filename_invalid`, `candidate_unreadable`, `manifest_json_invalid`, `manifest_keys_invalid`, `runtime_file_invalid`, `runtime_protocol_mismatch`, `manifest_version_invalid`, `candidate_files_missing`, `late_candidate_rejected`, `activation_boundary_missed`, `runtime_candidate_invalid` | Protocol mismatch string, manifest version field name, or `null`. |
| `runtime_selection` | `environment_keys_invalid`, `runtime_protocol_mismatch`, `php_version_invalid`, `wp_version_invalid`, `no_candidates`, `php_floor_unmet`, `wp_floor_unmet`, `environment_floors_unmet`, `runtime_environment_invalid`, `runtime_selection_inactive` | `php <v>, required <floor>`, `wp <v>, required <floor>`, protocol mismatch string, or `null`. |
| `runtime_load` | `candidate_unreadable` (missing/unreadable file, or a class/interface already loaded from another folder), `runtime_parse_error`, `runtime_fatal_error`, `runtime_load_threw` | Screened short exception class name or `null`. |
| `runtime_handoff` | `broker_replaced`, `handoff_abi_invalid`, `boot_threw`, `boot_result_invalid`, `target_result_invalid` | Screened short exception class name or `null`. |
| `target_registration`, `target_composition`, `target_status`, `target_diagnostics`, `target_refresh` | `target_registration_threw`, `target_composition_threw`, `wpdb_unavailable`, `wordpress_hooks_unavailable`, `wp_version_invalid`, `php_version_invalid`, `mutation_callbacks_invalid`, `network_id_invalid`, `target_composition_failed`, `target_status_threw`, `target_status_invalid`, `target_diagnostics_threw`, `target_diagnostics_invalid`, `target_refresh_threw`, `target_refresh_invalid` | Screened short exception class name (`anonymous` for anonymous classes) or `null`. |
| `release_source` | `release_declaration_invalid`, `unsupported_provider`, `runtime_not_live`, `runtime_not_ready`, `runtime_unavailable`, `activation_boundary_missed`, `runtime_environment_invalid`, `runtime_selection_inactive`, `runtime_load_failed`, `runtime_handoff_invalid`, `protocol_conflict_inactive`, `wp_version_invalid`, `php_version_invalid`, `release_source_composition_threw` | Invalid declaration field name, screened short exception class name, or `null`. |

## Where next

- [Integrating the release updater](integration.md): check target status and fix common setup blockers.
- [Using another release host](other-hosts.md): return valid envelopes from custom release sources.
- [Release-source API](release-sources.md): handle failures and rejection reasons.
- [Controlling updates from a manager plugin](controlling-updates.md): observe check, operation, and runtime failure hooks.
