# Contributing

**Tell us what you need, and we'll take it from there.** We don't take pull requests from
outside the project, so GitHub won't let you open one.

That's no judgment on your work. I'm the only reviewer, and this code runs on other
people's websites, so I need to understand every line before I publish it. Large pull
requests are hard for one person to check properly. AI tools can help, but a pull request
can also hide instructions meant to mislead them. It's safer for me to build the change
myself, from your description.

[Open an issue](https://github.com/RocketsAreNostalgic/ran-booster-github-provider/issues/new/choose) instead:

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

You need PHP 8.3 or newer, Composer, and Node.js 24.21.0. Node only runs the release
scripts and their tests.

```sh
composer install
composer check
```

On a Mac, run `brew install bash gnu-sed` before the next step, and put both ahead of the
built-in ones in your `PATH`. With the Mac's own Bash, `composer check:host` can pass
without running every check.

Then test against Booster. Use a separate copy, at the exact commit named in the
`host-contract` job in [CI](.github/workflows/ci.yml):

```sh
export RAN_BOOSTER_CORE_PATH=/path/to/ran-booster
git -C "$RAN_BOOSTER_CORE_PATH" fetch origin <commit from ci.yml>
git -C "$RAN_BOOSTER_CORE_PATH" checkout --detach <commit from ci.yml>
composer check:host
```

That checks this package against Booster's interfaces, runs PHPStan (which checks
PHP types), and runs the main tests. It doesn't prove the package works on a
WordPress site.

| To check | Run |
| --- | --- |
| PHP syntax | `composer lint:syntax` |
| Coding standards | `composer standards` |
| Coding standards, fixing what it can | `composer standards:fix` |
| Only the tests that don't need Booster | `composer test` |
| Only types (needs Booster) | `composer analyze` |

## Rules for changes

- **Stay independent.** Booster includes this package, not the other way around. Don't
  make it depend on the whole Booster plugin, and don't use Booster's private classes.
- **No special treatment.** Use the same interfaces any other provider gets. Don't add
  a shortcut that works only because this one is ours.
- **No frontend tools.** This package has no JavaScript or CSS for a browser, so don't
  add pnpm, ESLint, or similar.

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

## Commits and releases

Only the owner decides when something is merged. A passing check or a good review
isn't permission.

Use **Squash and merge** by default. Use a merge commit only when the separate
commits are worth keeping. Rebase merging is turned off.

Release pull requests work either way here, so squash those too.

Write the title as a [Conventional Commit](https://www.conventionalcommits.org/),
such as `fix(releases): handle a missing asset`. When you squash, the title becomes the commit message, and
Release Please (our release tool) uses it to pick the next version and write the
release notes. If you keep the separate commits, each one needs a title like that.

If you change anything in `src/`, or what the package requires in `composer.json`, use
`feat`, `fix`, `perf`, or `revert`, or mark a breaking change with `!`. Those are the
types that create a release, and CI fails without one. See [Releasing](RELEASING.md).
