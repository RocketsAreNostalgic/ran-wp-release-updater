# Architecture and package relationships

**Release updater technical documentation** · Rockets Are Nostalgic

---

This document explains the durable architectural boundaries that matter when embedding, maintaining, or extending `rocketsarenostalgic/wp-release-updater`.

## Conceptual lifecycle

Both RAN updater packages can be described with the same broad security-oriented flow:

```text
Declaration
→ Provider
→ Artifact acquisition
→ Validation
→ Mutation admission
→ WordPress Core
→ Postcondition verification
```

For the release updater, that flow is distributed across WordPress callbacks rather than executed as one synchronous command.

A plugin/theme declaration records configuration without performing provider work. A built-in provider discovers and acquires a release. The updater validates release/package identity, rechecks authority immediately before mutation, gives the controlled operation to WordPress Core, and verifies the resulting installation before accepting completion.

## Responsibility boundaries

The important boundaries are behavioural rather than inheritance/class-taxonomy rules:

- **Declaration**: immutable configured or admitted facts for a target.
- **Provider**: source-specific remote access and source authority.
- **Adapter**: translation from provider-specific behaviour into a neutral lifecycle contract.
- **Artifact**: acquired bytes held under controlled custody.
- **Runner**: one synchronous ordered execution. The release updater's native lifecycle is distributed across WordPress callbacks, so this term does not imply that the release package needs a native-lifecycle runner class.
- **Coordinator**: state or authority that must span otherwise separate callbacks, events, or processes.
- **Journal**: durable transition or history semantics. The term does not imply that the release updater needs the branch updater's deployment journal model.
- **Store**: durable object persistence.
- **State**: bounded lifecycle data.
- **Archive**: ZIP path, layout, identity, and custody concerns.
- **Contract**: stable interfaces and value contracts between architectural boundaries.
- **Runtime**: package lifecycle/orchestration and selected-runtime ownership.
- **WordPress**: WordPress-specific hooks and Core mutation integration.

These are house terms for responsibilities, not a requirement that every updater contain a class or namespace corresponding to every term. Parallel names are appropriate only where responsibilities genuinely match.

The package does not introduce a generic updater base class, public provider registry, or artificial common runner hierarchy merely to resemble another updater domain.

## Native WordPress lifecycle ownership

`NativePackageUpdater` owns the package's native plugin/theme hooks and callback lifecycle. It does not own provider authority and it does not replace WordPress Core as installer. Presentation chrome stays in thin sibling units: `PackageDetailsModal` owns `plugins_api` changelog formatting and post-filter sanitization, and `WordPressAdminChrome` owns the once-per-runtime Site Health check, Plugins screen Check link, and conditional `WP_CLI` status command.

`WordPressUpdaterLock` aligns standalone release-update mutations on WordPress Core's `auto_updater.lock` contract using fractional tokens, `'off'` autoload, `INSERT IGNORE` acquisition, and exact-token `CAST(option_value AS BINARY)` deletion, while refusing acquisition whenever WordPress Core's `core_updater.lock` is unexpired or malformed. On multi-network installs, it also refuses acquisition when the current network's main site holds an unexpired or malformed `core_updater.lock` or `auto_updater.lock`. Read-only discovery writes no database lock. When a host supplies `native_mutation_begin` and `native_mutation_complete`, the host owns `auto_updater.lock`; during standalone `wp_maybe_auto_update`, the updater reuses and verifies Core's active `auto_updater.lock` without deleting it.

`RequestBroker` is the single request-local broker for declarations and physical-runtime selection. It does not replace the mutation lock.

The selected runtime captures the current network ID at activation. Target registration keys include the network, target type, and installed package identity rather than the current blog, while standalone mutation locking uses the `auto_updater.lock` row in the installation's main options table and, on multi-network installs, also refuses acquisition when the current network's main site holds an unexpired or malformed `core_updater.lock` or `auto_updater.lock`. A host that supplies mutation callbacks provides its own installation-wide exclusion and recovery policy.

The runtime and its callbacks are request-local. Capturing a network ID does not
bind host credentials or authorization to that origin, or follow later context
switches. Hosts that depend on an origin must bind and recheck it in their own
callbacks. Cleanup and completion must retain the operation's original owner,
even if the ambient context or provider availability changes.

These names describe different lifetimes:

- request-local runtime selection;
- persistent authority across callbacks/processes;
- WordPress's native callback lifecycle.

Keeping those lifetimes separate is more important than giving the release updater the same object graph as another package.

## Provider authority

The release updater has a fixed list of built-in providers alongside its static JSON manifest loader and caller-supplied release sources. A consumer chooses `'github'` (the default) through `plugin()`, `theme()`, or `releases()`, uses the built-in static JSON manifest source through `json_manifest()`, or connects another host through `with_source()` or `with_release_source()` for one target. Consumers can't register custom adapter classes or provider loaders into the built-in list. See [Using another release host](other-hosts.md).

`json-manifest.php` declares no classes, interfaces, traits, enums, constants, or named functions, and is loaded from the chosen copy only when a consumer calls `json_manifest()`. That keeps it out of memory on sites that don't use it and avoids name collisions across bundled copies. Editor and PHPStan stubs live in `stubs/` and are never loaded at runtime.

GitHub Releases is currently the only built-in provider. Provider-specific code owns GitHub repository identity, credentials, HTTP classification, release/asset identity, redirect rules and acquisition behaviour. The rest of the lifecycle consumes the provider-neutral `ReleaseAdapter` contract.

This is an intentional trust boundary. Adding a built-in provider is a package change with its own identity, credential, transport, rate-limit and artifact rules; it is not a consumer extension hook.

## WordPress Core owns installation

The release updater verifies and admits the operation around Core. WordPress remains responsible for filesystem mutation, extraction, installation, rollback/temporary backup behaviour and the native update UI/scheduling.

The package therefore does not maintain a parallel installer or custom backup/rollback
recovery layer. Its security model depends on:

1. validating the exact provider/release/archive (`sha256` digest, archive safety, package headers/identity, `Update URI`, compatibility) before Core mutation;
2. fencing the target against stale/competing operations;
3. checking Core's install result, mutation lock, destination path, and lightweight staged/installed package header/identity without recursive directory-tree re-hashing;
4. refusing to claim a verified terminal outcome when those postconditions cannot be established.

## Physical runtime selection

WordPress can load several independently distributed plugins/themes that each bundle their own physical copy—and potentially a different version—of this library. Production Composer does not PSR-4-autoload the release-updater implementation; each host package enters through its bundled `bootstrap.php`.

The first valid bootstrap establishes the request-local broker. Other physical copies loaded before the activation boundary register themselves as candidates without loading their runtime implementation. At `after_setup_theme` priority `PHP_INT_MAX`, the broker filters the candidates for the current PHP and WordPress versions, selects the highest compatible package version, and loads `RequestProtocolValidator` and `SelectedRuntimeState` strictly from the chosen folder (failing closed if either was already loaded from anywhere else).

The broker then loads only the chosen copy's `runtime.php`. `runtime.php` confirms all lifecycle files exist, are readable, and are non-empty inside the chosen folder and rejects any preloaded lifecycle class or interface from outside that folder. On admin, WP-Cron, and WP-CLI requests (and standalone PHP runs without WordPress's `is_admin()`), `runtime.php` eagerly loads and verifies all lifecycle files at startup, catching damaged or empty files immediately and keeping every class in memory if a package folder is replaced or deleted later in the same request. On front-end and REST requests (`is_admin()` is `false`, outside WP-Cron and WP-CLI), `runtime.php` registers a prepended classmap autoloader scoped to the chosen folder so non-boot lifecycle classes load only when needed, and hooks `upgrader_package_options`, `upgrader_pre_install`, `delete_plugin`, and `delete_theme` to preload any remaining files before WordPress replaces or removes a package on disk. If a damaged, unreadable, empty, or missing file is found during preloading, the preload hook catches the error, revokes request-local `SelectedRuntimeState` (so later updater callbacks fail closed), reports once on `ran_wp_release_updater_runtime_failed_v1`, and lets WordPress's own update or deletion continue; if hit directly during lazy autoloading before preload runs, the autoloader revokes `SelectedRuntimeState` and reports once before rethrowing (so `releases()` composition returns `runtime_unavailable`, subsequent updater callbacks fail closed, and an uncontained WordPress callback that triggered the first load still throws). Declarations collected through every participating bootstrap are then routed through the selected runtime, so the request has one runtime authority and one hook-owning implementation.

Different package versions are therefore expected to coexist. A newer copy can be ignored when its environment floor is not satisfied and an older compatible copy can be selected instead. When two copies have the same highest version, the updater uses one of them and doesn't compare their contents. Copies with a different `runtime_protocol` can't work together, and a copy that arrives after activation can't replace the one already chosen.

This mechanism lets downstream plugins/themes update the dependency independently while preventing separate bundled versions from competing for WordPress lifecycle authority.

### What stays fixed across 1.x and how prefixed copies stay separate

Because different plugins on one site can bundle different `1.x` versions of this library, an older plugin's copy has to work with a newer selected copy, and a newer plugin's copy has to work with an older selected copy. For all of `1.x`, `runtime_protocol` stays at `16` and these six contracts stay backwards-compatible:

| Boundary | What stays backwards-compatible across `1.x` |
| --- | --- |
| Bootstrap and manifest | `bootstrap.php`, `runtime-copy.json` (`package_version`, `php_floor`, `runtime_file`, `runtime_protocol: 16`, `wordpress_floor`), and optional `json-manifest.php`. A target that uses `json_manifest()` is rejected at activation if the chosen copy has no valid `json-manifest.php` file. |
| Request broker | `RequestBroker`'s public methods (`global_key`, `protocol_version`, `register_candidate`, `activate`, `register_target`, `release_source`, `has_registered_target`, `target_status`, `target_diagnostics`, `refresh_target`, `diagnostics`) and the protocol-scoped broker global `$GLOBALS['ran_wp_release_updater_v1_broker_p16']`. |
| Selected-copy handoff | `runtime.php` receives the broker's selected state, its failure observer, and the selected copy's folder, and returns a handoff object with `boot`, `register_target`, and `release_source`. An older copy's broker doesn't pass the folder, so `runtime.php` then uses its own. |
| Registrar and handles | `releases()` keeps its required target arguments first (`package_type`, `repository`, `repository_id`), while `plugin()` and `theme()` keep `plugin_file` / `stylesheet_file` first with optional `?string $repository = null` and `?string $repository_id = null` and optional `?string $provider = null` after them. The registrar keeps `with_source()`, `json_manifest()`, `with_release_source()`, `with_allow_mutable_automatic_updates()`, `with_operation_guard()`, `with_native_mutation_callbacks()`, `with_descriptor_admission()`, `has_registered_target()`, and `diagnostics()`, plus the `TargetHandle` (`register()`, `status()`, `diagnostics()`, `refresh()`) and `ReleaseSourceHandle` (`list()`, `inspect()`, `acquire()`) methods. |
| WordPress hooks and control filters | `update_plugins_<host>`, `update_themes_<host>`, and the `ran_wp_release_updater_*_v1` control and observation hooks. |
| Cross-copy `src/` classes and helpers | Older `1.x` `bootstrap.php` copies (and older copies that load their own `json-manifest.php` during bootstrap instead of deferring it to the chosen copy) call these symbols directly against whichever `1.x` copy was selected, so their names, parameter lists, and return shapes stay backwards-compatible: `IdentityDescriptor`, `ProspectiveReleaseInspection`, `TemporaryArtifact::discard()`, `ReleaseRejection::valid_diagnostics()`, `ReleaseVersion` (`normalize()`, `normalize_header()`, `normalize_php_version()`), `CanonicalUpdateUri::canonicalize()`, `PackageDirectory::is_valid_name()`, `PluginFileIdentifier::is_valid()`, `ReleaseCustodyService` (`valid_etag()`, `valid_last_modified()`), `ReleaseDownloadTransport` (`classify_transport_error()`, `wordpress_url_refusal()`, `classify_rate_limit()` returning `'retry_after'`), and the closed `ReleaseFailure` code and fault-reason sets. |

Some plugins are built with a tool such as Strauss or PHP-Scoper, which renames a library's PHP namespace so it can't clash with another plugin's copy. A copy renamed this way is called *prefixed*. It keeps its broker under its own global, `$GLOBALS['ran_wp_release_updater_v1_broker_p16_' . hash('sha256', RequestBroker::class)]`, and never removes another copy's. Prefixed and unprefixed copies share the process-local multi-run bulk lock map under `$GLOBALS['ran_wp_release_updater_multi_run_locks_v1']` (keyed by `$wpdb` and re-verified against `auto_updater.lock` in the database) so items managed by different copies don't collide during the same bulk upgrade, and share transient sidecar-preservation guards (`$GLOBALS['ran_wp_release_updater_preserved_transients_v1']` and `$GLOBALS['ran_wp_release_updater_internal_transient_write_v1']`) so one copy's filter doesn't undo another copy's ETag eviction or `refresh()`.

A future major version with breaking changes is meant to use its own namespace, such as `RAN\WPReleaseUpdater\V2\*`, and its own broker global, so both major versions can run on one site.

## Security when plugins share a copy

If one plugin on a site has a bad copy of this library, or its release host is compromised, what happens to the other plugins? This section answers that, including what the library doesn't protect against. It covers copies from the 1.x line.

### How a copy is chosen

- **Only local files count.** Each active plugin or theme that loads `bootstrap.php` offers the `runtime-copy.json` in its own folder, before `after_setup_theme` finishes. Nothing from a release host takes part.
- **The highest version that suits the site wins.** The choice depends on the site's PHP and WordPress versions. An inactive plugin's copy takes no part.
- **A copy that fails the first checks is skipped.** The highest copy that passes is used. Before election, `RequestBroker` checks that `runtime-copy.json`, `bootstrap.php`, `runtime.php`, the three files in `src/Runtime/`, every lifecycle file mapped in the candidate's `runtime.php`, and (if present) optional `json-manifest.php` exist inside the copy's folder, are readable, and are non-empty. If the library's folder itself is a symlink, or is inside one, its real location is used.
- **Syntax or parse damage isn't detected until the chosen copy loads.** A copy whose files are all present, readable, and non-empty—but contain a syntax/parse error—can still win election and then [fail to start](#when-the-newest-copy-has-a-bug). On admin, WP-Cron, and WP-CLI requests, a syntax-damaged lifecycle file is caught at startup; on a pure front-end or REST request, a damaged non-boot file isn't reported until that class is first needed or preloaded before an upgrade or deletion (preloading catches the error, revokes request-local `SelectedRuntimeState`, reports once on `ran_wp_release_updater_runtime_failed_v1`, and lets WordPress's own update or deletion continue; direct lazy autoloading revokes state and reports once before rethrowing).
- **A damaged first-loaded copy isolates its broker boot.** `bootstrap.php` only needs its own readable, non-empty `src/Runtime/RequestBroker.php` to establish the shared pre-election broker. If that copy's `RequestProtocolValidator.php`, `SelectedRuntimeState.php`, or another runtime file is missing, empty, or unreadable, its candidate is skipped during registration while its target declarations still buffer into the shared broker for a healthy copy. Only if the first copy's own `RequestBroker.php` is missing, empty, or unreadable does that plugin fail closed for the request while other plugins still use the highest healthy copy (in that case the active healthy copy owns Site Health while the damaged plugin's registrar stays inactive and emits `ran_wp_release_updater_runtime_failed_v1`).

### What a newer copy fixes

When one active plugin brings a newer copy with a fix, every plugin with an unprefixed copy uses it from the next request. That covers `RequestProtocolValidator`, `SelectedRuntimeState`, `json-manifest.php`, downloading the ZIP, checking it, and everything else that `runtime.php` loads.

These files aren't replaced by another plugin's newer copy:

| File | Whose copy runs | What it does |
| --- | --- | --- |
| `bootstrap.php` | Each plugin's own | Takes your settings, queues declarations, and delegates `releases()` calls to the selected runtime. |
| `RequestBroker` in `src/Runtime/` | The first valid copy to load | Chooses which copy runs, buffers declarations (including unknown optional keys for the chosen copy's validator), and passes calls to the chosen runtime for the rest of the request. It makes no network requests, opens no ZIPs, and writes nothing to the database. |

`json-manifest.php`, `RequestProtocolValidator`, and `SelectedRuntimeState` run from the **chosen** copy, not each plugin's own or the first-loaded copy. When a plugin uses `json_manifest()`, its manifest token is read and sent by the chosen copy's `json-manifest.php` (which another active plugin may have supplied).

A fix to `bootstrap.php` reaches a plugin only when that plugin updates its own copy. A fix to `RequestBroker` takes effect when the plugin that loads first has it.

### When the newest copy has a bug

Sharing works both ways. A bug in the newest copy affects every plugin that shares it, until an active plugin brings a higher version with the fix.

**If the chosen copy can't start, no plugin that shares it gets updates through this library.** The updater doesn't try an older copy instead, so a copy that breaks while starting can't quietly move the site back to an older version.

The updater catches errors while it loads and starts the chosen copy (including damaged lifecycle files on admin, WP-Cron, and WP-CLI requests), so the plugins keep running. It can't catch:

- a PHP error that always ends the request, such as running out of memory
- an error in a plugin's own `bootstrap.php`, or in the first copy's `RequestBroker` after it loads
- an error in the chosen copy (including its `json-manifest.php`, or the first direct lazy load of a damaged non-boot file on a front-end or REST request before preloading runs, which still revokes state and reports once before rethrowing) after it has started, while WordPress checks for or installs updates
- an error thrown by your own listener on one of the updater's hooks

### Getting updates working again

The choice is made again on every request, so there's nothing to clear. Any one of these fixes it on the next request:

- **Update or reinstall the plugin that brings the broken copy.** Upload its ZIP in WordPress, because it can't update through this library until a working copy is chosen.
- **Deactivate that plugin.** The next-highest copy is used.
- **Bring a higher working version** in any other active plugin.

To find the plugin or theme that brought the broken copy, check `copy_slug` and `copy_version` on the `ran_wp_release_updater_runtime_failed_v1` hook, or `failing_copy_slug` and `failing_copy_version` on `$registrar->diagnostics()`. Both report the sanitized top-level plugin, mu-plugin, or theme directory name (never an absolute server path) when the failing copy resolves inside a standard WordPress package root, and `null` otherwise (for example, symlinked plugins resolving outside `wp-content/plugins`, custom paths, or external broker replacement). If an older `1.x` copy loaded first before this field was added, those keys are absent. For custom layouts, you can also run this from the site's root folder to list each copy's version:

```sh
grep -r --include=runtime-copy.json '"package_version"' wp-content/plugins wp-content/themes
```

See [Runtime failure hook reasons](failure-codes.md#runtime-failure-hook-reasons).

### When a release host is compromised

A compromised host can offer updates only for the packages that use it. Each registered plugin or theme accepts updates only for itself, and every release is checked against its `repository_id`, `Update URI`, installed folder, main file or `style.css`, name, and, for a theme, `Template`.

**Those checks confirm that a release belongs to the package. They don't show that its code is safe.** Releases aren't signed. The SHA-256 digest comes from the host, so a compromised host can supply one that matches a malicious ZIP. Once installed, a malicious update can do anything other PHP on the site can do, including to other plugins. That's true of any WordPress update.

### What isn't checked

- **The version is a claim.** `package_version` comes from each copy's own `runtime-copy.json`. It isn't compared with the PHP files on each request, so an altered copy that claims the highest version is used.
- **The chosen copy handles every plugin's tokens.** It runs each plugin's `credentials` and `authorize` callbacks, reads its JSON manifest, and sends its tokens to the release hosts.
- **Active plugins are trusted.** A plugin that's already running can change files, the database, or this choice. No PHP library can prevent that.

### Prefixed copies

A prefixed copy is chosen and run separately. A bug in another plugin's copy doesn't affect it, and neither does a fix. Prefixed and unprefixed copies still use the same WordPress hook names and the same update lock. Don't register one plugin or theme through both, because neither copy can see the other's registration.

### Keep your own copy up to date

Don't rely on another plugin to bring a newer one. Yours may be the only active plugin that bundles the library, and your `bootstrap.php` is never replaced.

## `rocketsarenostalgic/updater-support`

The release updater uses `rocketsarenostalgic/updater-support` differently from the branch updater.

During development/build, shared archive-safety, checked-ZIP inspection, direct-filesystem, update-lock, and WordPress upgrader-recovery primitives come from the Composer dependency. The release package then generates/reviews a namespace-scoped copy inside its sealed runtime. The distributed runtime therefore does not depend on another production Composer package being loaded in the WordPress request.

The branch updater can use `rocketsarenostalgic/updater-support` as an ordinary production dependency. This difference reflects their loading/trust models and is not dependency drift that should be normalized away.

Folder-name comparison uses the shared `PackageDirectory` methods (`installed_folder_matches`, `collision_key`, `names_collide`) wherever this package compares folder names. It has no such comparison today, and these places stay exact or outside the folder rule on purpose:

- The archive root against the installed folder is exact, because native staging writes to the staged directory's name. A differently-cased root would create a second folder instead of updating the installed one.
- Archive entry paths are folded by the archive scanner, and filesystem paths by the installed-package resolver. The archive safety check and the filesystem own those rules, not the folder-name rule.

Shared support is appropriate only for stable, non-trivial correctness/security rules whose semantics genuinely match across packages. Small conveniences or domain policy remain local.

## Relationship to the branch updater

`rocketsarenostalgic/wp-release-updater` and `rocketsarenostalgic/wp-branch-updater` share security vocabulary and some low-level archive rules, but they solve different product problems.

| Release updater | Branch updater |
| --- | --- |
| Joins WordPress's future native update lifecycle | Performs an explicitly requested branch deployment |
| Consumer ends with `register()` | Consumer ends with `deploy()` |
| Lifecycle is distributed over native callbacks | One admitted attempt has a synchronous ordered runner |
| Providers are package-owned/sealed | Providers are supplied by the host |
| The `auto_updater.lock` row spans callbacks/processes | Deployment journal/runner state follows the explicit attempt |
| Generated updater-support copy is part of the sealed runtime | updater-support can be a normal production dependency |

The common conceptual flow is useful for reasoning and review, but neither package should acquire abstractions solely to look structurally identical to the other.

## Relationship to Booster

Booster is a downstream consumer of `rocketsarenostalgic/wp-release-updater`; the release-updater library itself does **not** depend on Booster. Booster supplies product-specific configuration, administration, release-selection/workflow behaviour and any additional host policy around the library.

That relationship is useful as a real integration example, but Booster is not part of this package's runtime contract:

- a third-party plugin/theme can embed and use the updater directly;
- the release updater's own tests do not require a Booster checkout or a live Booster site;
- package behaviour should remain valid without Booster-specific classes, state or UI;
- Booster-specific release policy belongs in Booster rather than being generalized into this library unless it is genuinely part of the reusable updater contract.

This separation is intentional: the public release updater is a reusable Composer library, while Booster is one product that consumes it.

## Security boundary and non-goals

The updater authenticates/validates the provider and package evidence it owns, controls temporary artifact custody, fences its target operation and verifies Core's result. It does not sandbox arbitrary PHP already executing as the same operating-system user, and it cannot stop unrelated code with equivalent filesystem/database authority from changing the installation outside the updater lifecycle.

The package also does not own:

- application scheduling outside WordPress's normal update lifecycle;
- product-specific inventory/administration policy;
- arbitrary third-party provider plugins;
- FTP/SSH filesystem transports;
- a general persistent cache for host applications;
- network activation policy in multisite.

See [Integrating the release updater](integration.md) for the consumer-facing lifecycle and [Testing and verification](testing.md) for what the repository's test matrix does and does not prove.
