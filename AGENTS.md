# Agent guidance

This repository is the fresh Git lineage for the provider-neutral
`rocketsarenostalgic/wp-release-updater` Composer package. Keep every committed file suitable
for eventual public disclosure.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-wp-release-updater` if it has to be absolute.
  To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## RAN quality profile

This repository uses the RAN `php-library` quality profile. PHP coding and
compatibility ancestry comes from `rocketsarenostalgic/coding-standards` through
`RANWordPressLibrary`; the tracked Composer lock binds the published v2.0.0 release
under the `^2.0` development constraint.
`RANOwnedMethods` and variable naming cover all maintained PHP, including every
current and future test root. Yoda conditions, unused parameters and reserved
parameter names likewise have no test file/root exclusions. Required foreign
signatures use exact declaration-local exceptions recorded in acceptance.
Test native filesystem, warning-suppression, subprocess and environment
operations also use exact occurrence-local exceptions. Preserve their real
identity/permission/stream semantics, process isolation and observed failure
or best-effort teardown behavior; unrelated new calls remain checked.
The test profile has no test-path exclusions. Owned free functions, classes and
constants use the package prefix; owned test namespaces use
`RAN\WPReleaseUpdater\V1\Tests` without namespace exceptions.
Foreign signatures and fixture syntax use exact local diagnostic annotations.
`WordPress.NamingConventions.PrefixAllGlobals` stays strictly enforced across all production PHP (`bootstrap.php`, `runtime.php`, `json-manifest.php`, and `src/`) and is scoped out of `tests/` and `scripts/` in `.phpcs.xml` so test harnesses and standalone CLI scripts do not carry repetitive global-prefix noise; all other naming, Yoda, unused-parameter, and security sniffs remain enforced everywhere. Native
JSON, URL parsing, internal exception text, local metadata reads, SQL and opaque
operation tokens also require exact diagnostic annotations, never severity-zero
or whole-file rules. The existing coverage guards reject broad/case-variant
suppressions, unrelated local rule exclusions, weakened severity and checker arguments,
and exercise real diagnostics immediately outside retained annotations.
The generated `src/Dependency/ArchiveSafety.php`, `src/Dependency/RepositoryRelativePath.php`, and `src/Dependency/WordPressUpdaterLock.php` stay PHPCS-excluded; they, `src/Dependency/FailureText.php`,
`src/Dependency/TargetWorkingCopy.php`, `src/Dependency/PackageDirectory.php`,
`src/Dependency/InvalidRepositoryPathException.php`,
`src/Dependency/RegularFileStat.php`, `src/Dependency/TemporaryArchive.php`, `src/Dependency/TemporaryArchiveException.php`, `src/Dependency/WordPressHeaders.php`,
`src/Dependency/RuntimeVersion.php`, `src/Dependency/PluginFileIdentifier.php`,
`src/Dependency/WordPressDirectFilesystem.php`, `src/Dependency/WordPressUpdaterLockException.php`,
`src/Dependency/WordPressUpgraderSupport.php`, and `src/Dependency/ZipArchiveInspector.php` (plus the synced `src/Dependency/VERSION` marker) are parity checked
against the locked upstream package. All 54 shipped PHP files (`bootstrap.php`, `runtime.php`, `json-manifest.php`, and 51 files under `src/`, including those generated
copies) remain directly analysed at PHPStan level 8.
Analysis defaults to the repository root, including new root/nested PHP and the
generated helper. Root-relative tests/scripts, dependencies and disposable state
are explicit exclusions; a production subdirectory with the same name is not.
ProductionAnalysisCoverageTest compares effective analyzer selection against
independent maintained-file discovery and protects new, split and excluded files.
The separate `phpstan-tools.neon` level-8 invocation in `composer analyze`
automatically includes all `scripts/` PHP without adding script symbols to
production analysis. The same coverage guard checks that profile independently.
Inline sniff-property overrides (`phpcs:set` and legacy
`@codingStandardsChangeSetting`) are forbidden in maintained PHP comments.
The existing coverage suite scans all maintained PHP for these directives,
case-insensitively; fixture strings remain data.
Every maintained test PHP file now enters a separate level-8 invocation via
`scripts/analyze-tests.php`. Its recursive effective selection defaults to all
`tests/`; new roots and split files need no profile-list update. Keep
`phpstan-tests.neon` free of broad analysis paths: the runner supplies one file
per invocation to prevent unrelated executable fixture symbols leaking in.
CI overlaps up to four such invocations; local runs default to one.
`PHPSTAN_TEST_PROCESSES=1|2|4` overrides the bound. Preserve separate processes,
complete discovery, bounded resources and propagation of every analyzer failure.
Production and tooling retain separate level-8 analysis. No maintained PHP
file is exempt from direct analysis.


Purpose-built test harnesses and fixture interfaces follow owned naming;
actual production calls, named arguments, Reflection seams and callback strings
must follow the production API. This does not exempt a production class because
it inherits or implements an interface. New owned methods must be snake_case;
PHP magic signatures remain recognized. An externally required non-snake name
needs a declaration-local justification, never a whole-class exemption.
Across all tests, owned tests/helpers and provider methods use
snake_case; update DataProvider references with their declarations. PHPUnit
`setUp`/`tearDown` overrides keep exact declaration-local exceptions. Preserve
foreign APIs, Reflection targets, wire keys and embedded fixture bytes.
See `QUALITY_ACCEPTANCE.md` for maintained scope, required gates, and reviewed
exception boundaries. Do not infer release or dependency-adoption authority from naming acceptance.

Keep release-updater identity and product constraints local: the
`RAN\WPReleaseUpdater\V1` namespace, WordPress 6.5 floor, PHP `^8.2` range,
source paths, provider/runtime rules, security-sensitive native-primitive
exceptions, fixtures, and focused integration proofs remain repository-owned.
Do not copy shared ancestry back into local PHPCS configuration and do not
promote release-updater exceptions into the shared standard merely to reduce
this file.

`composer check` remains the authoritative non-mutating PHP aggregate and must
retain strict validation, updater-support parity, Composer audit, syntax lint,
shared PHPCS/PHPCompatibility checks, PHPStan, unit tests, and the no-dev
consumer proof. The audit uses live advisory data and requires network access.
Use `lint:syntax` for parsing, `standards` for PHPCS, `standards:fix` for
PHPCBF with the same ruleset and scope, `analyze` for the existing PHPStan
boundaries, and `test` for unit tests followed by the no-dev consumer proof.

- Preserve the package coordinate, `RAN\WPReleaseUpdater\V1` namespace, and
  canonical `MAJOR.MINOR.PATCH-beta.N` prerelease line, with SemVer-core advancement permitted when reviewed release-driving metadata requires it.
- Keep the built-in providers sealed inside the selected runtime. Add
  no public adapter loader, compatibility facade, second broker, `replace`, or
  `provide` declaration.
- Keep credentials request-local and out of source, fixtures, diagnostics,
  caches, logs, URLs, and committed artifacts.
- Run `composer check` and the focused lifecycle or provider tests owned by a
  change before committing it.
- Treat pushes, pull requests, merges, visibility changes, tags, releases, and
  publication as separate operations requiring their applicable authority.
- Preserve the fresh-history boundary: import reviewed source bytes only, not
  Git objects, refs, tags, remotes, or internal planning evidence from another
  repository.

## Net concept count, `@internal` splits, and shared-primitive guardrails

Treat production NCLOC and concept count as strict reviewed restrictions:

- **Net subtraction, never sideways complexity-shifting:** Judge concept count by **net**
  concrete-type and seam delta, not a blanket ban on internal helpers. A cohesive `@internal`
  helper or type is valid **only** when it delivers a net production-NCLOC and concept reduction
  without increasing call-stack depth, retaining 1-to-1 forwarding or test-preservation wrappers,
  or steering divergent callers with mutating callbacks or mode flags. Callers must invoke the
  single owner directly.
- **No closure bags or by-ref mutable state-bag splits:** Extracted internal collaborators under
  `src/` must NOT hold more than 2 host-state closures or accept host mutable state bags by
  reference (`&$status`, `&$descriptor`, `&$discovery_snapshot`) just to shrink a single file.
- **Account for `src/Dependency/`'s 2x shipped multiplier (`>= 2` consumers):** Every class
  synced from `rocketsarenostalgic/updater-support` into `src/Dependency/` ships twice in Booster
  release ZIPs (the synced copy here plus `vendor/rocketsarenostalgic/updater-support/`). Only
  primitives with **at least two live runtime consumers** belong in `updater-support`;
  single-consumer helpers (such as `src/Provider/HttpTransferPolicy.php`) live directly in this
  repository.
- **Separate safety/convergence unification from net subtraction & enforce paired `-Y`:**
  Security- or correctness-driven cross-repo unification must be justified explicitly on
  correctness/convergence grounds under the budget gate rather than misclassified as net
  subtraction; cross-repo extractions claimed as subtraction must pair `+X` with a named
  downstream deletion `-Y` verified at whole-product NCLOC for **both** de-duplicated (`Y > X`)
  and shipped (`Y > 2X` when mirrored into `src/Dependency/`) totals, completed in the lockstep
  adoption PR (or explicitly tracked and justified when deferred).
- **Cap adapter stacking over shared primitives:** Do not stack adapters above
  `src/Dependency/*` (`ran-updater-support`) — at most one adapter layer is permitted when it
  enforces a distinct persisted or cross-runtime invariant (such as cross-copy standalone
  multi-run refcounting or a non-throwing failure-reason boundary), never pure 1-to-1
  pass-through shims. Actively retire any shim once its consumer is removed.

## Pre-implementation LoC budget gate

Before coding any PR projected to exceed **`+100` net production NCLOC** (or **`+400` net test
NCLOC**), **any `perf` change exceeding `+50` net production NCLOC**, or **any work that would
exceed an already-approved feature budget**, stop and obtain explicit maintainer sign-off with
receipts: exact projected prod/test NCLOC delta, why simplifying existing code cannot solve it,
and — for `perf` — a measured before/after benchmark on a representative production setup (e.g.
warm OPcache, not cold-only micro-cases) proving the gain justifies the complexity. Lightweight
spikes and prototypes used to size the change or gather these receipts are allowed before
sign-off; do not open the implementation PR from them until it is given. Once a feature's
projected budget is approved, proceed without re-gating unless implementation exceeds it. Adding
`0` new concrete types never exempts net growth poured into existing files.

## Blacksmith AI prohibition

Blacksmith is approved only as GitHub Actions runner infrastructure where a
repository workflow explicitly selects a Blacksmith runner.

- Never invoke, delegate work to, tag, enable, or otherwise use Blacksmith
  [code]smith, `@codesmith-bot`, Blacksmith Autofix, Blacksmith CI Tuning,
  Blacksmith Testbox agents, or any other Blacksmith AI/agent feature.
- Do not trigger "Enable autofix", ask [code]smith to investigate or repair CI,
  or call Blacksmith agent/MCP/CLI/API features that perform AI inference.
- If CI fails, inspect GitHub Actions logs directly and diagnose or fix the
  failure without delegating it to Blacksmith AI.
- This is a cost-control requirement. Do not override it for convenience, CI
  failures, review comments, or suggestions presented by GitHub or Blacksmith
  UI.


## Prerelease version policy

Release Please owns version semantics, including the beta prerelease line and
SemVer-core advancement configured in `release-please-config.json`. It owns the
changelog, release PR, tag, and GitHub Release lifecycle. The pinned shared
Profile A workflow supplies exact successful-main CI admission and bounded
exact-candidate Quality dispatch; do not duplicate those controls locally.

Ordinary Quality owns the runtime-copy product contract:
`runtime-copy.json.package_version` must match the Release Please manifest and
remain managed through its `extra-files` adapter, and `runtime-copy.json` must
preserve the protocol-16 manifest keys (`package_version`, `php_floor`,
`runtime_file`, `runtime_protocol`, `wordpress_floor`). Preserve the existing
fail-closed runtime selection and coexistence tests. Do not recreate a generic
version engine, release classifier, local publisher, lifecycle-label
reconciliation, or historical recovery system.
