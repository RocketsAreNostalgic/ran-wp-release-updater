# Testing on a WordPress site

**Release updater technical documentation** · Rockets Are Nostalgic

---

This page is for maintainers changing how releases are found, installed, or locked. The
ordinary tests don't load WordPress. These ones update plugins and themes on real sites.

**You don't need to make a site, and yours aren't at risk.** The tests build their own sites
from a clean copy of WordPress, and start their own private MySQL server. They don't use your
existing sites or databases, and they remove what they made at the end, even if a test fails.

## Set up

You need:

- PHP 8.2 or newer, with the `mysqli` and `zip` extensions
- WP-CLI and the MySQL server program, `mysqld`
- a clean copy of WordPress, which the tests only read. Get one with
  `wp core download --skip-content --path=/path/to/clean-wordpress`
- an empty folder for the test sites, outside any Git repository. WordPress turns off
  automatic updates if it finds one in a parent folder
- an empty folder with a short path, such as one in your home folder, for MySQL's socket
  file. The system limits that path to about 100 characters

Neither folder can be a symbolic link. [CI](../.github/workflows/ci.yml) has the exact
commands, and the WordPress and PHP versions we test.

## Run it

From this repository, after `composer install`:

```sh
export RAN_UPDATER_WP_CLI=/path/to/wp
export RAN_UPDATER_MYSQLD_BIN=/path/to/mysqld
export RAN_UPDATER_WP_ROOT=/path/to/clean-wordpress
export RAN_UPDATER_INTEGRATION_ROOT=/path/to/test-sites
export RAN_UPDATER_SOCKET_ROOT=/path/to/short-folder
composer test:wordpress-integration
```

It prints a report, which includes `"status": "passed"` if everything worked. A copy stays in the test
sites folder, as `ran-wp-release-updater-result-*.json`.

If the run is killed partway, it can leave its folders and its `mysqld` running. Stop that
`mysqld`, then delete the `ran-wp-release-updater-run-*` folder, and the `s-*` folder beside the socket.

## Test automatic updates

This one takes an example plugin through WordPress's own automatic updater: two updates, then
a check that finds nothing new. GitHub's answers are faked, so it doesn't go online.

You also need Python 3, and a copy of the
[example plugin](https://github.com/RocketsAreNostalgic/ran-wp-release-updater-example) at the
commit named in the "Check out pinned automatic example" step in
[CI](../.github/workflows/ci.yml). Keep the settings above, and add:

```sh
export RAN_UPDATER_EXAMPLE_ROOT=/path/to/ran-wp-release-updater-example
composer test:wordpress-automatic-example
```

## What does it prove?

- The updater works from its installed copy, not just from this repository.
- Updating several plugins or themes at once keeps each one's files, rollback, and temporary
  files separate, even when one fails.
- A version that needs a newer PHP isn't installed.
- Installing a chosen release works, whether it's newer, older, or the same version.
- Several plugins can each bring their own copy of the updater. The newest valid copy serves
  them all, whichever loads first. If that one is removed or fails its startup checks, another
  takes over.
- Copies too different to work together all stop, and offer no updates.
- Two sites in a multisite network share one update lock.

## What doesn't it prove?

- That GitHub, or your host's scheduled tasks, work as expected.
- That WordPress undoes an update when a plugin crashes the site. The example only fakes a
  reported failure.
- That this works over FTP or SSH, or with the rest of multisite.
- That the whole update works in Booster, from start to finish. Booster tests that.

## Where next

- [Testing](testing.md): what to run before you push, and the smaller checks.
- [Contributing](../CONTRIBUTING.md): setting up, and the rules for changes.
- [Architecture](architecture.md): how the parts of the updater fit together.
