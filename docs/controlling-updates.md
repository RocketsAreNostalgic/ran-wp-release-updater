# Controlling updates from a manager plugin

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this guide if your plugin manages updates for other plugins or themes, as [Booster](https://github.com/RocketsAreNostalgic/ran-booster) does. It shows how to check for releases, install an exact one, refuse an operation, bring your own lock, and listen to what happens. If you only want updates for your own plugin or theme, you need [Integrating the release updater](integration.md) instead.

## Shared rules for control filters

Three WordPress filters let your plugin drive an already registered target. Follow these rules for all three:

- **You check permissions.** None of these filters verify WordPress user capabilities or nonces. Authorize the current user and verify nonces before calling `apply_filters()`.
- **Pass `null` as the first argument, and check for `null` back.** Only the matching live target answers. A `null` return means nothing answered (unregistered target, inactive handle, or runtime unavailable)—treat it as unavailable, never as up to date or succeeded.
- **Check whether a target is registered** after `after_setup_theme` (priority `PHP_INT_MAX`) with `$registrar->has_registered_target(string $target_type, string $installed_package_identity): bool`. It returns `false` before activation, and for a target that was never accepted. `true` doesn't prove that the target works: a target that was deferred, or failed later, still counts. For that, check that `$handle->status()['code']` is `target_active`.

## Check without offering

Use `ran_wp_release_updater_check_releases_v1` inside your authorized admin action (for example an `admin_post_*` or REST callback after `after_setup_theme`) behind a manual "Check releases" control—including for `disabled` targets, which skip discovery during WordPress's normal update check:

```php
$report = apply_filters(
    'ran_wp_release_updater_check_releases_v1',
    null,
    'plugin',
    'package/package.php'
);
```

For a theme, pass `'theme'` and its stylesheet directory slug. To verify it worked, confirm `is_array($report)` and check `$report['status']` and `$report['reason']`.

| Key | Value |
| --- | --- |
| `status` | `'succeeded'`, `'rejected'`, `'skipped'`, or `'failed'`. |
| `reason` | Check reason (`newer_release_observed`, `no_newer_candidate`, `no_candidates`, `candidate_rejected`, `candidate_not_eligible`, `policy_forced_off`, `runtime_busy`, or a failure reason). |
| `policy` | Target's `update_policy`. |
| `relationship` | `'newer'`, `'same'`, `'older'`, `'invalid'`, or `null`. |
| `installed_version`, `candidate_version` | Validated version string (max 64 bytes) or `null`. |
| `candidate_validation_code` | Validation code or `null`. |
| `offered` | Always `false`. |

- **What it changes:** Reads fresh release metadata without downloading a ZIP. Emits `check_started_v1` and `check_completed_v1`, except on `runtime_busy` or `null`. Register all your targets first: another package of the same type that registers after this call waits until the next request.
- **What it never changes:** Never writes or deletes `update_plugins`/`update_themes`, never creates an offer or download token, takes no database lock, and leaves `$handle->status()['native']` untouched.
- **Policy behavior:** Runs for `disabled`, `manual`, and `automatic`. `forced-off` stays blocked (`status: 'skipped'`, `reason: 'policy_forced_off'`, and the release host isn't contacted). If the installed headers can't be read, you get that failure instead.
- **Not an offer:** `status: 'succeeded'` with `reason: 'newer_release_observed'` means a newer manually eligible release exists, not that WordPress can install it. Don't expose this filter to unauthenticated or high-frequency paths.

## Refresh one target's cached offer

`$handle->refresh()` clears only this target's cached entries and ETag without contacting the release host, so WordPress fetches fresh metadata on its next update check. To contact the release host immediately for one target and get a structured report back in the same request, call `ran_wp_release_updater_refresh_target_v1`:

```php
$report = apply_filters(
    'ran_wp_release_updater_refresh_target_v1',
    null,
    'plugin',
    'package/package.php'
);
```

It returns the same 8 keys as `check_releases_v1` plus `offered_version` (`?string`), and sets `offered` to `true` only when an eligible metadata offer was written to the site transient. To verify it worked, confirm `is_array($report)` and check `$report['status']` and `$report['offered']`. If the host limited the request, `$report['reason']` is `rate_limited`. `fault['retry_after']` on [`check_completed_v1`](#observation-hooks) says how many seconds to wait, when the host gives a time.

- **What it changes:** Only this target's cached offer, ETag, and last-check summary in `update_plugins` or `update_themes`, as the table below shows. It checks release metadata without downloading a ZIP, and emits the check hooks.
- **What it never changes:** Never calls `delete_site_transient()`. On `runtime_busy`, leaves the site transient untouched. On `policy_disabled`, `policy_forced_off`, rate limits, or transient provider errors, leaves this target's cached offer untouched while recording or clearing its bounded last-check summary when needed.

| Result | What happens to this target's cached offer |
| --- | --- |
| `update_available` | The new offer is written. |
| `not_modified` | The cached offer stays as it is (`status: 'skipped'`, `offered: false`). If the offer saved with that ETag is missing, invalid, or no longer allowed, the updater forgets the ETag and checks again without it. |
| `no_candidates`, `no_newer_candidate`, `candidate_rejected` | Any old offer is removed, unless the search reached its limit (next row). |
| The search reached its limit, with an offer already cached | That exact release is checked again. The offer stays if the release is still valid, or if the check hits a temporary error. It's removed if the release is invalid, withdrawn, or no longer newer. A newer release may exist beyond the releases searched. |

WordPress's own update checks also keep a valid offer when the release host is temporarily unavailable: a rate limit, a timeout, a 5xx error, or a DNS failure. Other failures, such as a refused token, remove it.

## Install one exact release synchronously

When your plugin needs to install a chosen release—such as a same-version release, a specific newer release, or a downgrade—and know whether it finished before returning, load WordPress's admin filesystem and upgrader files (`wp-admin/includes/file.php` and `wp-admin/includes/class-wp-upgrader.php`), authorize the operator, and call `ran_wp_release_updater_install_exact_release_v1`:

```php
$report = apply_filters(
    'ran_wp_release_updater_install_exact_release_v1',
    null,
    'plugin',
    'package/package.php',
    $release_identity,
    $tag,
    $listed_version,
    $older_intended,
    array(
        'artifact_identity' => $artifact_identity,
        'artifact_sha256'   => $artifact_sha256,
        'installed_version' => $installed_version,
    )
);
```

For a theme, pass `'theme'` and its stylesheet directory slug. Pass `$release_identity`, `$tag`, and three-part `$listed_version` from the same listing entry; only literal `true` allows an older release (anything else returns `release_older`).

**Warn the operator before passing `$older_intended: true`:** database migrations made by the newer version aren't undone, WordPress's next update check will offer the newest release again, and older releases may still be refused if they lack required headers. `disabled` and `forced-off` targets always refuse; enforce any extra downgrade policy yourself.

The last argument is required. It records what the operator confirmed:

- **`artifact_identity` and `artifact_sha256`** come from the listing. If either is missing or `null` there, get them from [`inspect()`](release-sources.md#what-inspect-returns-in-value) first. `artifact_sha256` is 64 lowercase hex characters.
- **`installed_version`** must be exactly what the installed `Version` header says: `1.3` and `1.3.0` don't match.

Bind all three to your authorized request. If one is missing, or no longer matches before or during the install, the call fails with `confirmation_changed`. Show the operator the current values and ask again. When the host gives no digest, `artifact_sha256` is checked against the downloaded file.

### Reading the exact-install report

| Key | Values |
| --- | --- |
| `status` | `'installed'`, `'refused'`, `'failed'`, or `'pending'`. |
| `code` | `'update_completed'` on verified success, or a [failure code](failure-codes.md#exact-install-codes). |
| `version`, `relationship` | Inspected version and relationship to installed, or `null`. |
| `finalization_pending` | `bool` (`true` when shutdown finalization is still pending). |
| `finalization` | `null` before finalization, or `['commit', 'host_completion', 'lease', 'archive_cleanup']`. |

`finalization` values:

| Field | Values |
| --- | --- |
| `commit` | `'completed'`, `'failed'`, or `'not_attempted'` |
| `host_completion` | `'completed'`, `'failed'`, or `'not_applicable'` |
| `lease` | `'released'`, `'failed'`, or `'not_held'` |
| `archive_cleanup` | `'clean'` or `'failed'` |

**Only `status === 'installed'` is success.** Everything else is not success:

- `refused` stopped before WordPress touched files (missing upgrader classes return `wordpress_unavailable`; active `.maintenance` returns `maintenance_active`; policy, working copy, or busy checks refuse early).
- `failed` ran after WordPress started, or hit a post-commit error (`cleanup_failed`, `host_completion_failed`, `lease_release_failed`, `install_commit_failed`). When `finalization['commit']` is `'completed'`, the update itself succeeded and only the cleanup, your `complete()` callback, or the lock release failed. Check your own plugin's state before you report a clean update.
- `pending` (`backup_restore_pending` or an unsettled invocation) means synchronous backup restoration failed or the updater's finalization still runs at shutdown.

What it changes: acquires and verifies the ZIP into private custody, runs WordPress's `Plugin_Upgrader::bulk_upgrade()` or `Theme_Upgrader::upgrade()` with output buffered (no response flushing, unwinding nested removable buffers) and async translation updates deferred, executes WordPress Core's temporary backup restoration and cleanup synchronously while the update lock is still held, verifies the installed destination and headers, and cleans up custody.

**Maintenance mode:** The updater refuses to start while `.maintenance` is active (checked before locking, under lock, and again right before invoking WordPress). On Multisite it turns maintenance mode on for the whole network while a theme's files are replaced, because any site may be using that theme. It turns maintenance mode off afterwards, but leaves a `.maintenance` file that was already there if WordPress stopped before moving any files (though if `.maintenance` is created after `Plugin_Upgrader::bulk_upgrade()` starts, Core's own closing cleanup can still clear it), and enables maintenance mode if synchronous backup restoration fails.

**Deferred rollbacks after ordinary updates:** After an ordinary update that WordPress rolls back at the end of the request, the updater verifies the rollback at `shutdown:11` before WordPress's `shutdown:100` cleanup: if the plugin or theme folder is missing or is a symlink, or if the expected backup directory still remains in `wp-content/upgrade-temp-backup/`, the updater detaches that backup from deletion and keeps `auto_updater.lock` (when the updater owns it) until it expires after an hour. Other updates are then refused while the lock is held. Check the installed files and `wp-content/upgrade-temp-backup/` before retrying.

**Failed synchronous restore or fatal PHP error mid-install:** If an exact install's synchronous backup restoration fails (returning `status: 'pending'`, `code: 'backup_restore_pending'`), the old files remain in `wp-content/upgrade-temp-backup/`, the updater enables `.maintenance` mode for up to 10 minutes (putting the site in maintenance mode even if the package was inactive), and `auto_updater.lock` is kept on purpose so other updates are refused until it expires after an hour. Shutdown recovery (`shutdown:9`) covers fatal PHP errors on exact installs as well as ordinary installs: if PHP reaches shutdown after WordPress moved the old files to `wp-content/upgrade-temp-backup/`, recovery restores that target's backup, removes the consumed backup entry, and clears `.maintenance` when it wasn't already active before the update and no sibling restore remains pending; if PHP reaches shutdown during download or staging before any files moved, recovery clears `.maintenance` under the same guard when the live package folder is still intact; if shutdown restoration fails, the old files remain in `wp-content/upgrade-temp-backup/`, `.maintenance` is left as it was (if it was on, it lasts up to 10 minutes), and `auto_updater.lock` is kept until it expires after an hour. If PHP exits before shutdown recovery runs, the package can still be left half replaced. Tell the operator to check the installed files before retrying.

## Guarding operations, custom locks, and candidate admission

Each modifier method returns a cloned registrar. Keep that clone and pass the exact same callable references (`===`) across duplicate registrations.

### Refuse operations when authority changes

```php
$guarded = $registrar->with_operation_guard(
    static fn (): bool => my_manager_is_active()
);
```

Works with `plugin()`, `theme()`, and `releases()`. Your guard must return literal `true`; `false`, any other type, or an exception fails closed (blocking update checks, auto-updates, downloads, and `releases()` calls). Bind it to your current request authority—including for anonymous operations.

### Bring your own mutation lock

```php
$locked = $registrar
    ->with_operation_guard($operation_allowed)
    ->with_native_mutation_callbacks($begin, $complete);
```

Both callbacks must be supplied as a pair and require `with_operation_guard()`. When set, your plugin owns installation-wide locking instead of the updater's standalone `auto_updater.lock`:

- **`$begin(string $target_type, string $installed_identity): string`** runs after staged-package verification, right before WordPress changes installed files. Take your lock atomically and check again that the operation is allowed. Save a marker that an update is in progress, in case PHP stops partway. Then return an owner tag of 1–191 bytes, without spaces or control characters. If you return anything else or throw, the update is refused. Keep any marker you saved.
- **`$complete(string $owner_tag, string $target_type, string $installed_identity, string $outcome): void`** runs at most once after verification and archive cleanup, using the original `$owner_tag` even if the operation guard later fails. `$outcome` is `'verified_success'` only when Core's install result, lock, installed headers/destination, and archive cleanup all passed; otherwise `'uncertain'`. Clear your marker only on `'verified_success'`, or after someone has checked the package. PHP can stop before `$complete` runs, so never clear it just because time has passed.

### Allow or refuse candidates with `with_descriptor_admission()`

Attach a candidate policy to any `plugin()` or `theme()` target (works for standalone plugins too, in your main plugin file before `plugins_loaded`):

```php
$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';

$release_updater = $registrar
	->with_descriptor_admission(
		static function ( \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor ): bool {
			$facts = $descriptor->to_array();
			return true === version_compare( $facts['version'], '2.0.0', '<' );
		}
	)
	->plugin(
		provider: 'github',
		plugin_file: __FILE__,
		repository: 'acme/example-plugin',
		repository_id: '123456789',
		update_policy: 'manual'
	);

$release_updater->register();
```

Your callback is called again at discovery, cached-offer reuse, acquisition, staging, and final verification. Return literal `true` to admit; any other value or exception rejects the candidate. Don't cache an earlier acceptance as authority for a later update.

`$descriptor->to_array()` provides: `provider_code`, `target_type`, `installed_package_identity`, `repository_locator`, `repository_identity`, `canonical_update_uri`, `channel`, `release_identity`, `tag`, `version`, `prerelease`, `commit_identity`, `artifact_identity`, `artifact_filename`, `artifact_size`, `artifact_sha256`, `assurance_facts`, and `fingerprint`. For GitHub targets, `commit_identity` is resolved whenever `with_descriptor_admission()` is configured (and before install); other release hosts may supply `null` when they do not publish a commit hash.

## Reading the last native update outcome

`$handle->status()['native']['last_native_outcome']` keeps the most recent install attempt's outcome in memory for the current request (`null` until an attempt runs or when the handle is inactive; never written to `wp_options`):

| Key | Value |
| --- | --- |
| `outcome` | `'verified_success'`, `'uncertain'`, or a [native failure code](failure-codes.md#native-install-and-wp_error-codes). |
| `source` | `'wordpress'` for an attributable WordPress Core error, or `'release_updater'`. |
| `wordpress_code` | Screened foreign `WP_Error` code (up to 64 chars) or `null`. |
| `release_identity`, `version` | Release attempted. |
| `last_observed_step` | `'archive_admitted'`, `'extraction_admitted'`, `'staging_verified'`, `'install_result_captured'`, `'completion_observed'`, or `null`. |
| `recorded_at` | Unix timestamp in seconds. |

`last_observed_step` shows the last step seen, not proof it succeeded, and `'uncertain'` never proves WordPress rolled back.

## Observation hooks

Register listeners with `add_action()` during normal plugin bootstrap:

| Hook | When it fires | Payload keys |
| --- | --- | --- |
| `ran_wp_release_updater_check_started_v1` | Before discovery on native checks, `check_releases_v1`, and `refresh_target_v1` (not on `refresh()`, plugin info, or reused snapshots). | `check_id` (32-char hex), `network_id`, `blog_id`, `target_type`, `installed_identity`, `provider_code`, `repository_identity`, `channel`, `binding_hash` (correlation only, not authority). |
| `ran_wp_release_updater_check_completed_v1` | After a started check finishes. | `check_id`, `status`, `reason`, `relationship`, `installed_version`, `candidate_version`, `offered_version`, `candidate_validation_code`, `rejections`, `fault`. |
| `ran_wp_release_updater_operation_failed_v1` | On native install hook failures (`upgrader_pre_download` through `upgrader_install_package_result`) and archive/lease cleanup failures (`stage: 'cleanup'`). Most exact-install refusals before WordPress runs return only in the exact-install report. `binding_fence_lost` also fires this hook. | `target_type`, `installed_identity`, `stage` (`admission`, `acquire`, `verify`, `install`, `cleanup`), `failure_code`, `reason`, `detail`, `wordpress_code`, `fault`. |
| `ran_wp_release_updater_runtime_failed_v1` | On bootstrap, candidate registration, runtime selection, load, handoff, target fault, or release-source creation failure. | `stage`, `code`, `reason`, `detail`, `target_type`, `submission_id`, `copy_slug`, `copy_version`. |

Each hook passes one array, and every key is always there (`copy_slug` and `copy_version` on `runtime_failed_v1` may be `null` when no copy inside a standard WordPress root can be safely identified, and are omitted if an older `1.x` copy loaded first). In `check_completed_v1`:

- `rejections` lists up to 16 [rejection reasons](failure-codes.md#rejection-reasons) when `status` is `'rejected'`. Otherwise it's empty.
- `fault` gives the cause when the release host or the search was the problem, and also for `not_modified`. Otherwise it's `null`, even for some failures, so read `status` to tell whether a check failed. Its keys are `code`, `reason`, `detail`, `http_status`, `retry_after`, `reset_at`, `remaining`, and `credential_present`.

**Your listener must not throw.** The updater releases its locks and removes its temporary files, then lets the error through. An error during a check stops the check. An error during an install can [leave the package half replaced](#reading-the-exact-install-report), and an exact-install call throws instead of returning a report. An error from a `runtime_failed_v1` listener can stop the whole page from loading. Catch errors inside your listener.

A check can start without ever completing if PHP stops partway. Escape any `detail` string before output.

## Where next

- [Failure codes](failure-codes.md): every status, check, install, exact-install, and runtime failure code.
- [Integrating the release updater](integration.md): registration, settings, headers, and release ZIPs.
- [Using another release host](other-hosts.md): publish releases from a static JSON manifest (`json_manifest()`), a custom PHP class (`with_source()`), or two functions (`with_release_source()`).
- [Release-source API](release-sources.md): list, inspect, and download releases without installing them.
