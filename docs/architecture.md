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

`NativePackageUpdater` owns the package's native plugin/theme hooks and callback lifecycle. It does not own provider authority and it does not replace WordPress Core as installer.

`WordPressUpdaterLock` aligns standalone release-update mutations on WordPress Core's `auto_updater.lock` contract using fractional tokens, `'off'` autoload, `INSERT IGNORE` acquisition, and exact-token `CAST(option_value AS BINARY)` deletion. Read-only discovery writes no database lock. When a host supplies `native_mutation_begin` and `native_mutation_complete`, the host owns `auto_updater.lock`; during standalone `wp_maybe_auto_update`, the updater reuses and verifies Core's active `auto_updater.lock` without deleting it.

`RequestBroker` is the single request-local broker for declarations and physical-runtime selection. It does not replace the mutation lock.

The selected runtime captures the current network ID at activation. Target registration keys include the network, target type, and installed package identity rather than the current blog, while standalone mutation locking uses the `auto_updater.lock` row in the installation's main options table. A host that supplies mutation callbacks provides its own installation-wide exclusion and recovery policy.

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

The release updater ships a sealed catalogue of built-in providers alongside lazy and host-supplied release sources. Consumers choose `'github'` (the default) through `plugin()`, `theme()`, or `releases()`, bind the built-in lazy-loaded static JSON manifest source through `json_manifest()`, or bind a custom host through `with_source()` / `with_release_source()` for one target; they can't add adapter classes or provider loaders to the sealed catalogue. See [Using another release host](other-hosts.md).

`json-manifest.php` is a symbol-free root factory (declaring zero classes, interfaces, traits, enums, constants, or named functions) that is loaded only when a consumer calls `json_manifest()`. IDE/PHPStan type stubs live in `stubs/` and are never loaded at runtime.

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

The first valid bootstrap establishes the request-local broker. Other physical copies loaded before the activation boundary register themselves as candidates without loading their runtime implementation. At `after_setup_theme` priority `PHP_INT_MAX`, the broker filters the candidates for the current PHP and WordPress versions, selects the highest compatible package version, and loads only that copy's runtime entrypoint. Declarations collected through every participating bootstrap are then routed through the selected runtime, so the request has one runtime authority and one hook-owning implementation.

Different package versions are therefore expected to coexist. A newer copy can be ignored when its environment floor is not satisfied and an older compatible copy can be selected instead. The integrity boundary is narrower: physical copies that claim the same package version must agree on the runtime revision, protocol-incompatible copies fail closed, and a copy arriving after activation cannot replace the already selected authority.

This mechanism lets downstream plugins/themes update the dependency independently while preventing separate bundled versions from competing for WordPress lifecycle authority.

### 1.x frozen ABI boundaries and prefix-safe coexistence

The `1.x` line freezes six wire and runtime boundaries at `runtime_protocol` `15` so independent `1.x` copies coexist safely across upgrades and downgrades:

1. **Bootstrap & manifest:** `bootstrap.php` entrypoint and `runtime-copy.json` (`package_revision`, `package_version`, `php_floor`, `runtime_file`, `runtime_protocol: 15`, `wordpress_floor`). When present in a bundled copy, `json-manifest.php` must be a non-symlink regular file; calling `json_manifest()` fails closed if `json-manifest.php` is absent or symlinked.
2. **Broker global & ABI:** The request-local broker global and `RequestBroker`'s frozen 10-method public ABI (`protocol_version`, `register_candidate`, `activate`, `register_target`, `release_source`, `has_registered_target`, `target_status`, `target_diagnostics`, `refresh_target`, `diagnostics`). Unprefixed copies share `$GLOBALS['ran_wp_release_updater_v1_broker']`; Strauss/PHP-Scoper namespace-prefixed copies automatically bind a prefix-scoped key `$GLOBALS['ran_wp_release_updater_v1_broker_' . hash('sha256', RequestBroker::class)]` and never unset another class family's broker.
3. **Selected-root handoff:** `runtime.php` receiving the broker's selected state and failure observer and returning the `boot` / `register_target` / `release_source` handoff object.
4. **Registrar & handles:** Unified `plugin()`, `theme()`, and `releases()` signatures (required target arguments first, trailing optional `?string $provider = null`), `with_source()`, `json_manifest()`, `with_release_source()`, `with_allow_mutable_automatic_updates()`, `with_operation_guard()`, `with_native_mutation_callbacks()`, `with_descriptor_admission()`, `has_registered_target()`, and `diagnostics()`, plus the `TargetHandle` and `ReleaseSourceHandle` methods.
5. **WordPress hooks & control filters:** `update_plugins_<host>`, `update_themes_<host>`, and the `ran_wp_release_updater_*_v1` control and observation hooks.
6. **Sealed value & cross-copy `src/` entrypoints:** `IdentityDescriptor`, `ProspectiveReleaseInspection`, `TemporaryArtifact` (`discard()`), `ReleaseRejection` (`valid_diagnostics()`), `ReleaseVersion` (`normalize()`, `normalize_installed_header()`, `normalize_requirement_floor()`, `is_valid()`), `CanonicalUpdateUri::canonicalize()`, `PackageDirectory::is_valid_name()`, `PluginFileIdentifier::is_valid()`, `ReleaseCustodyService` (`valid_etag()`, `valid_last_modified()`), `ReleaseDownloadTransport` (`classify_transport_error()`, `classify_rate_limit()` returning `'retry_after'`), and the closed `ReleaseFailure` code and fault-reason sets. Older `1.x` `bootstrap.php` and `json-manifest.php` copies invoke these static methods directly against a newer elected `1.x` copy, so their names, parameter lists, and return shapes remain backwards-compatible across `1.x`.

Any future breaking major line (`2.x`) will live in an isolated `RAN\WPReleaseUpdater\V2\*` namespace with its own `$GLOBALS['ran_wp_release_updater_v2_broker']` global so `1.x` and `2.x` bundled copies coexist in the same WordPress request without conflict.

## `rocketsarenostalgic/updater-support`

The release updater uses `rocketsarenostalgic/updater-support` differently from the branch updater.

During development/build, shared archive-safety primitives come from the Composer dependency. The release package then generates/reviews a namespace-scoped copy inside its sealed runtime. The distributed runtime therefore does not depend on another production Composer package being loaded in the WordPress request.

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
