# Testing

**Release updater technical documentation** · Rockets Are Nostalgic

---

This page is for maintainers. It says what to run before you push, which smaller check fits your change, and what the tests don't prove.

## Before you push

After `composer install`, run the default check:

```sh
composer check
```

It checks coding standards and types, looks for known security problems in our dependencies, runs the PHPUnit tests, and proves the package still works once it's installed in another project. If it runs out of memory, see [Contributing](../CONTRIBUTING.md#set-up-and-check).

If you changed JavaScript or a GitHub workflow, also run:

```sh
pnpm install --frozen-lockfile
pnpm check
```

Both need a network connection.

## Smaller checks

Use these while you work, then run `composer check` before you push:

| Command | Use when you change |
| --- | --- |
| `composer lint:syntax` | Any PHP file, for a quick syntax check |
| `composer standards` | Formatting or coding standards (`composer standards:fix` edits files) |
| `composer analyze` | Types or signatures (PHPStan level 8 on `src/`, `scripts/`, and `tests/`) |
| `composer test:unit` | Library logic, providers, archive checks, or runtime selection |
| `composer test:no-dev-consumer` | Packaging, `bootstrap.php`, `runtime.php`, or `composer.json` |
| `composer check:updater-support` | Copies under `src/Dependency/` (update with `composer sync:updater-support`) |
| `pnpm test` | Release workflow contracts or ESLint tests |
| `composer test:wordpress-integration` | WordPress hooks, caching, locking, or installs. See [Testing on a WordPress site](testing-on-wordpress.md) |

`composer test` runs `test:unit` and `test:no-dev-consumer`.

### Good to know

- **PHPStan finds new files by itself.** You don't need to list them anywhere. A test fails if one is missed.
- **Checking the types in the tests is slow.** If you have memory to spare, set `PHPSTAN_TEST_PROCESSES` to `2` or `4` to check that many files at once. Each one can use up to 1 GB.
- **Never edit `src/Dependency/` here.** Those files are copies from `rocketsarenostalgic/updater-support`. Change them there, update the version here, and run `composer sync:updater-support`.

## What CI adds

[CI](../.github/workflows/ci.yml) runs both checks, and adds:

- a newer PHP, as well as 8.2
- Windows
- a real MySQL database, with two processes competing for the update lock
- both sets of WordPress tests

## What don't the tests prove?

- **That GitHub works as expected.** The tests use saved or made-up answers, so they don't depend on GitHub being up.
- **That Booster works.** It uses this package, and has its own tests.
- **That updates work over FTP or SSH.** The updater supports only WordPress's `direct` method.
- **That every PHP and WordPress version works.** CI tests the oldest and newest we support, not each one between.
- **That full multisite flows work end to end.** Multisite support is beta/experimental; CI currently tests two sites sharing one update lock.
- **That it can resist harmful code on the same site.** Other PHP on the site can reach the same files and database.

## Where next

- [Testing on a WordPress site](testing-on-wordpress.md): run the WordPress tests on your own computer.
- [Contributing](../CONTRIBUTING.md): setting up, and the rules for changes.
- [Integrating the release updater](integration.md): use the library in your own plugin or theme.
