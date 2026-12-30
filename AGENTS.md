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
- **Write instead** a path inside the repository, or `/path/to/ran-wp-release-updater` if it has to
  be absolute. To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## RAN quality profile and product boundaries

This repository uses the RAN `php-library` quality profile via
`rocketsarenostalgic/coding-standards` (`RANWordPressLibrary`, `^2.0` locked to `v2.0.0`). Keep
release-updater identity and constraints local — `RAN\WPReleaseUpdater\V1` (tests under
`RAN\WPReleaseUpdater\V1\Tests`), WordPress 6.5 floor, PHP `^8.2` range, source paths,
security-sensitive native-primitive exceptions, and focused integration proofs — without copying
shared ancestry into local PHPCS configuration.

- **Worktree & checkout hygiene:** Do not create unrequested clones, extra worktrees, or
  stacked/accumulator branches; report unexpected local worktrees or branches without reusing,
  switching to, or deleting them. A PR reviewer may use one temporary `git worktree add --detach`
  outside this repository and any WordPress site tree (no commits or branches) and must remove it
  when done.
- **Local gates:** `composer check` is the non-mutating PHP aggregate (strict validation,
  updater-support parity, live advisory `composer audit`, `lint:syntax`, `standards` /
  `standards:fix`, `analyze`, unit tests, and the no-dev consumer proof). Run `composer check` and
  focused lifecycle/provider tests before committing.
- **PHPCS/WPCS policy:** `RANOwnedMethods`, variable naming, Yoda conditions, unused parameters,
  and reserved parameter names apply across all maintained PHP (owned methods, tests, helpers, and
  providers use `snake_case`, including in inherited classes).
  `WordPress.NamingConventions.PrefixAllGlobals` stays strictly enforced across all production PHP
  (`bootstrap.php`, `runtime.php`, `json-manifest.php`, `src/`) and is scoped out of `tests/` and
  `scripts/` in `.phpcs.xml`. Retained exceptions must be exact occurrence- or declaration-local
  annotations (never `phpcs:set`, `@codingStandardsChangeSetting`, severity-zero, or broad
  ignores); see `QUALITY_ACCEPTANCE.md`. Synced `src/Dependency/` files (`ArchiveSafety.php`,
  `RepositoryRelativePath.php`, `WordPressUpdaterLock.php`, `VERSION`) are PHPCS-excluded,
  parity-checked by `scripts/sync-updater-support.php --check` and `UpdaterSupportParityTest`, and
  directly analyzed at PHPStan level 8.
- **PHPStan level 8 coverage:** Every maintained PHP file enters level-8 analysis with no baseline
  or exemptions — root-discovered production PHP (`ProductionAnalysisCoverageTest`),
  `phpstan-tools.neon` for `scripts/`, and `scripts/analyze-tests.php` (`phpstan-tests.neon`) for
  conflict-free batched `tests/` discovery (`PHPSTAN_TEST_PROCESSES=1|2|4`; CI overlaps up to 4,
  local defaults to 1).
- **Runtime & boundary invariants:**
  - Preserve the package coordinate, `RAN\WPReleaseUpdater\V1` namespace, and canonical
    `MAJOR.MINOR.PATCH-beta.N` prerelease line (with SemVer-core advancement when release-driving
    metadata requires it).
  - Keep built-in providers sealed inside the selected runtime; add no public adapter loader,
    compatibility facade, second broker, `replace`, or `provide` declaration.
  - Keep credentials request-local and out of source, fixtures, diagnostics, caches, logs, URLs,
    and committed artifacts.
  - Preserve the fresh-history boundary: import reviewed source bytes only, not Git objects, refs,
    tags, remotes, or internal planning evidence from another repository.

## Splits and shared code

- A new helper takes values in and returns a result. It never changes its caller's state (by
  reference, callback, or shared mutable object), never takes a flag that selects one caller's
  behavior, and never only forwards a call. Otherwise keep the code together.
- Shared primitives need two shipped packages using them now. Wrap one at most once, and only to add
  behavior it lacks.
- Call a change a reduction only if the total shipped in Booster falls, counting every copy. Work
  that aligns failure behavior may add lines; name the defect or difference it fixes.
- Counting method: `PU-021` in Booster's
  [decision register](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration-decision-register.md).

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
- AI tools are tools, not authors: never add Co-Authored-By, Generated with, or any AI/model/agent
  attribution to commits, PRs, issues, reviews, release notes, or docs.

## Merging and prerelease version policy (Profile A)

Treat pushes, pull requests, merges, visibility changes, tags, releases, and publication as separate
operations requiring their applicable authority. Every PR requires independent review against its
exact base/head SHAs, and **agents never merge without explicit owner authorization** for that
specific PR (including Release Please PRs). Prefer **Squash and merge** for ordinary PRs, never
rebase-merge, and merge `chore(main): release ...` PRs with **Create a merge commit** (per
`CONTRIBUTING.md`).

Release Please owns version semantics (including the beta prerelease line and SemVer-core
advancement configured in `release-please-config.json`), changelog, release PR, tag, and GitHub
Release lifecycle. The pinned shared Profile A workflow supplies exact successful-main CI admission
and bounded exact-candidate Quality dispatch; do not duplicate those controls locally.

Ordinary Quality owns the runtime-copy product contract: `runtime-copy.json.package_version` must
match the Release Please manifest via its `extra-files` adapter, and `runtime-copy.json` must
preserve the protocol-16 manifest keys (`package_version`, `php_floor`, `runtime_file`,
`runtime_protocol`, `wordpress_floor`). Preserve fail-closed runtime selection and coexistence
tests; do not recreate a version engine, release classifier, local publisher, lifecycle-label
reconciliation, or historical recovery system.
