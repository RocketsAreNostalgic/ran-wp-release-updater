# Contributing

**Tell us what you need, and we'll take it from there.** We don't take pull requests from
outside the project, so GitHub won't let you open one.

That's no judgment on your work. I'm the only reviewer, and this code runs on other
people's websites, so I need to understand every line before I publish it. Large pull
requests are hard for one person to check properly. AI tools can help, but a pull request
can also hide instructions meant to mislead them. It's safer for me to build the change
myself, from your description.

[Open an issue](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/issues/new/choose) instead:

- **For a bug,** give us steps we can follow, what you expected, and what
  happened instead.
- **For a feature,** treat it like a short spec: the problem and who has it, an
  example step by step, what should happen when it goes wrong, and how we'd know
  it works.
- **For a question,** [Support](https://github.com/RocketsAreNostalgic/.github/blob/main/SUPPORT.md) says what to include.
- **For a security problem,** don't put any details in an issue.
  [Tell us privately](SECURITY.md).

Issues are public. Leave out passwords, keys, customer data, and the names of
private sites and repositories.

If you've tried the change in your own fork, you're welcome to link to it. Depending on the
change, that can be a useful example. I won't merge it, so describe what it does in the
issue too. If an AI agent helped, say so, and check what it wrote.

I read every suggestion. Thank you for your interest, and for taking the time to help
make this project better. As a solo developer, I can't build every feature or promise a
timeline.

The [shared contributing page](https://github.com/RocketsAreNostalgic/.github/blob/main/CONTRIBUTING.md)
explains what happens next, and how we sometimes invite someone to work with us.

The rest of this page is for maintainers, their agents, and people we've invited.
Read the shared page first. This one adds what's particular to this project.

## Set up and check

Set up the project on your computer, then run its checks to make sure your change hasn't
broken anything.

You need PHP 8.2 or newer, Composer, Node.js 24.21.0 or a newer 24.x, and the pnpm version
named in `package.json`.

```sh
composer install
composer check
```

On a Mac, set PHP's `memory_limit` to `1G` in `php.ini`, and use the real path of your
temporary folder, or two of the tests fail:

```sh
TMPDIR="$(cd "$TMPDIR" && pwd -P)" composer check
```

Both this and `pnpm check` need a network connection, because they look up known security
problems in our dependencies. If you change JavaScript or a workflow, also run:

```sh
pnpm install --frozen-lockfile
pnpm check
```

If you change how updates are found or installed, run the WordPress tests too. They need
a disposable WordPress copy and MySQL. [Testing](docs/testing.md) covers setting them up,
the commands for smaller checks, and what the tests don't prove.

## Rules for changes

- **Add a focused test** when you change how releases are fetched or checked, how archives
  are handled, a WordPress hook, or the release workflow.
- **Don't edit `src/Dependency/` by hand.** Those files are copied from
  [`ran/updater-support`](https://github.com/RocketsAreNostalgic/ran-updater-support), and
  `composer check` fails if they differ. Change them there, update the version here, and
  run `composer sync:updater-support`.
- **Update the content fingerprint.** If you change `bootstrap.php`, `runtime.php`, or any
  PHP in `src/`, `package_revision` in `runtime-copy.json` has to change too. No command
  does it yet, but `composer check` fails if it's wrong, and shows the right value as
  the expected one.
- **Test namespace.** Tests go in `RAN\WPReleaseUpdater\V1\Tests`.

These rules are the same in every RAN Booster package:

- **Names.** Use `snake_case` for our own methods, properties, parameters, and
  variables, including in tests. Keep the original spelling for names that belong to
  WordPress, PHP, or another package.
- **Exceptions.** When a check is wrong, make an exception for that one line, name the
  exact rule, and give a reason. Don't turn a rule off for a whole file.
- **Types.** PHPStan checks types at level 8. Don't add a baseline (a list of errors to
  ignore), and don't loosen a type or remove a safety check just to make it pass.
- **Secrets.** Never commit passwords, tokens, private site or repository names, logs,
  `vendor/`, or release ZIPs. Treat anything pushed to GitHub as public for good.

Never commit signed download links or raw replies from Git hosts either.

## Commits and releases

Only the owner decides when something is merged. A passing check or a good review
isn't permission.

Use **Squash and merge** by default. Use a merge commit only when the separate
commits are worth keeping. Rebase merging is turned off.

Release pull requests work either way here, so squash those too.

Write the title as a [Conventional Commit](https://www.conventionalcommits.org/),
such as `fix(discovery): skip a draft release`. When you squash, the title becomes the commit message, and
Release Please (our release tool) uses it to pick the next version and write the
release notes. If you keep the separate commits, each one needs a title like that.

Only `feat`, `fix`, `perf`, `revert`, or a breaking change marked with `!` creates a
release. `deps` doesn't here, so use `fix` or `feat` when you update the copied files.
