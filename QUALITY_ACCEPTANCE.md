# PHP quality acceptance

Current-truth quality gates, maintained scope, and reviewed exception boundaries for `rocketsarenostalgic/ran-wp-release-updater`.

## Maintained scope

| Surface | Required evidence |
| --- | --- |
| `bootstrap.php`, `runtime.php`, `json-manifest.php`, and all PHP files under `src/` | Every shipped PHP file is a direct PHPStan level-8 root (`phpstan.neon`). `scanDirectories` is supplementary discovery only, never coverage. |
| Maintained production PHP (except separately verified generated copies below) | PHPCS/PHPCBF use `.phpcs.xml` (`RANWordPressLibrary`, `RANOwnedMethods`, `PrefixAllGlobals`, `PHPCompatibility` 8.2+, WP 6.5+). |
| Generated helpers under `src/Dependency/` | Byte-for-byte namespace-rewritten copies of `rocketsarenostalgic/updater-support` verified by `composer check:updater-support` and `UpdaterSupportParityTest`. Never hand-edit these files. `ArchiveSafety.php`, `RepositoryRelativePath.php`, and `WordPressUpdaterLock.php` are excluded from local PHPCS in `.phpcs.xml` (verified in `ran-updater-support` under `RANWordPressLibrary`) while remaining directly analyzed at PHPStan level 8. |
| `scripts/` and `tests/` | PHP syntax lint, shared standards (owned methods/variables, Yoda conditions, unused/reserved parameters; `PrefixAllGlobals` scoped out of `scripts/` and `tests/`), and PHPStan level 8 (`phpstan-tools.neon`, `phpstan-tests.neon`). |

## Required gates

`composer check` runs strict `composer validate`, synced-dependency parity (`composer check:updater-support`), live advisory audit, PHP syntax lint, PHPCS/PHPCompatibility standards, PHPStan level-8 production/tools/tests analysis, PHPUnit unit and architecture suites, and the `--no-dev` consumer smoke proof.

CI additionally runs PHP 8.2 floor, PHP 8.5 compatibility, installed WordPress 6.5 and 7.1 integration proofs, MySQL CAS lock proof, Windows portability proof, automatic example proofs, and `pnpm check`.

## Retained local exception boundaries

`.phpcs.xml` keeps every active diagnostic at severity `>= 5` with no rule-specific file exemptions beyond `PrefixAllGlobals` on `scripts/` and `tests/` and the three generated `src/Dependency/` files above. Occurrence-local annotations are restricted to:

| Boundary | Reason |
| --- | --- |
| Internal exception text | Closed failure identifiers/messages are internal protocol data, never HTML output. |
| Native `json_encode` / `parse_url` | Canonical protocol hashes and URL normalization must work before WordPress helpers load. |
| Native filesystem / stream ops and `@` suppression | Archive validation, custody verification, atomic writes, and cleanup require exact OS-level identity and permission checks. |
| Trusted local metadata reads | `bootstrap.php` and `RequestBroker` read verified local `runtime-copy.json` metadata. |
| Prepared SQL lock boundary | `WordPressUpdaterLock` validates table identifiers and prepares every query with `%i` and `%s` placeholders. |
| Bounded URL-safe base64 tokens | `NativeOfferProjection` encodes/decodes bounded opaque operation tokens (never executable code). |
| External extension/Core APIs | Native `ZipArchive::$numFiles` reads and minimal `WP_Upgrader` / `SelectedRuntimeState` coexistence guards. |
| Test fixtures and harnesses | Synthetic namespaces, globals, hooks, subprocesses, and SQL/filesystem doubles isolated to `tests/`. |
