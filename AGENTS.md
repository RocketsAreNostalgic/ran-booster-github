# AGENTS.md

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-booster-github` if it has to be
  absolute. To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## Project contract and architecture boundary

This repository is the first-party GitHub provider package for RAN Booster. It is a Composer
**library**, not a WordPress plugin. Booster bundles an immutable released version as its
first-party GitHub distribution; preserve the package boundary and established behavior rather than
treating bundled status as permission for host-specific shortcuts or unrelated feature rewrites.

- The supported baseline follows the Booster host: PHP 8.3+ and WordPress 7.0+. Keep
  `composer.json`, `.phpcs.xml`, PHPStan, CI, and documentation aligned when that contract changes.
- Production package code must not depend on the whole `ran/booster` Composer package or import
  Booster private Admin/Internal/Logging/Secrets/Storage/WordPress namespaces. Booster owns
  provider contracts and host orchestration; this package implements the GitHub side. Test-only CI
  checks out an exact certified Booster revision to prove the host contract.
- The package may depend on explicit host-neutral shared libraries (`rocketsarenostalgic/updater-support`
  supplies the reviewed repository-relative path primitive). Core owns host policy and final
  release-artifact custody.

## RAN quality profile

The repository profile is `php-library`. Each PHP matrix job provisions once, runs the complete
independent baseline before introducing exact certified Core, then runs the host aggregate.
`.github/workflows/ci.yml` and `scripts/ci-quality-phase.sh` own this sequence and its drift
controls (preserving `quality-php-library-v2.yml` at immutable
`788f783d2998994f7aab9691710911ed1bd762c9`). The Example-owned consumer proof additionally tests
the exact package candidate in disposable WordPress; see `RELEASING.md#example-consumer-proof`.

For package conventions, prefer the sibling Booster support libraries
(`rocketsarenostalgic/updater-support`, `rocketsarenostalgic/wp-branch-updater`,
`rocketsarenostalgic/wp-release-updater`) and do not copy plugin-only runtime, archive, or frontend
machinery into this library. There is no maintained JS/TS/CSS frontend source; Node **24.21.0** is
required solely for release-control and classification scripts/tests (do not add pnpm, ESLint,
Prettier, or Stylelint merely for symmetry).

PHP quality derives from `rocketsarenostalgic/coding-standards` through `RANWordPressLibrary`, with support range,
namespace/prefix, and extraction-specific exceptions kept local. The ordinary host-independent
local gate requires PHP 8.3+ with Composer and Node 24.21.0:

```sh
composer install --no-interaction --prefer-dist --no-progress
composer check
```

Use `composer standards:fix` for PHPCBF and `composer test` for the host-independent foundation and
release-control tests. `composer check` covers strict Composer validation, PHP syntax,
PHPCS/WPCS/PHPCompatibility, foundation tests, and release workflow/classification contracts. For a
local host-backed pass against the certified Booster checkout pinned in `.github/workflows/ci.yml`
(Provider API 17 and `RepositoryWebhookLifecycle` v4):

```sh
export RAN_BOOSTER_CORE_PATH=/path/to/ran-booster
test "$(git -C "$RAN_BOOSTER_CORE_PATH" rev-parse HEAD)" = \
  "$(sed -n 's/^ *RAN_BOOSTER_HOST_SHA: \([0-9a-f]\{40\}\)$/\1/p' .github/workflows/ci.yml | sort -u)" &&
  composer check:host
```

`composer check:host` aggregates `test:host-contract`, `analyze`, `test:analysis-coverage`, and
`test:implementation`. Do not make host-independent `composer check` depend implicitly on an
unverified local Booster checkout. Preserve the full PHP 8.3/8.5 matrix and terminal `quality`
fan-in; source-host proofs do not claim installed-site or UI acceptance.

- **PHPStan level 8 & coverage guards:** `composer analyze` blocks at level 8 across both
  root-discovered production and development profiles (production excludes `tests/Booster`,
  `tests/Support`, `tests/fixtures`, host-contract/discovery helpers, scripts, dependencies, and
  caches; development excludes only `src`, dependencies, and caches). Certified Core is scanned for
  development types without executing the bounded runtime loader. Effective selection must match
  independent recursive discovery; retained annotations are limited to the three exact locked-PHPStan
  API warning annotations in the coverage helper and the declaration-local `return.unusedType`
  exception on the `wp_http_validate_url` fixture.
- **PHPCS/WPCS suppression policy:** Both `MethodNameInvalid` and `RANOwnedMethods` stay active.
  Every block disable, lowered severity, narrowed checker argument, rule include/exclude pattern,
  or command-only selector is rejected; retained allowances are exact-diagnostic, occurrence-local,
  and carry non-empty reasons. Exception and guard changes require independent review — passing
  checks alone do not authorize exemptions.

## Review, worktree, and merge discipline

- **Worktree & checkout hygiene:** Do not create unrequested clones, extra worktrees, or
  stacked/accumulator branches; report unexpected local worktrees or branches without reusing,
  switching to, or deleting them. A PR reviewer may use one temporary `git worktree add --detach`
  outside this repository and any WordPress site tree (no commits or branches) and must remove it
  when done.
- **Review and owner-only merges:** Review evidence is revision-specific. Every inline finding and
  review-summary finding must receive an explicit disposition and resolution before merge. **Agents
  never merge without explicit owner authorization** for that specific PR (including Release Please
  PRs). Prefer **Squash and merge** for ordinary PRs; never rebase-merge; Release Please PRs follow
  the repository's approved merge policy in `RELEASING.md`.
- **Conventional Commits & classification:** Changes under `src/` or to production Composer
  requirements are release-significant and must use a visible release-driving type (`feat`, `fix`,
  `perf`, `revert`) or explicit breaking `!`; PR-title edits rerun the required classification
  gate, evaluated over merge-base-to-head changes.
- **Release Please (Profile A):** The local `release-please.yml` is a thin caller pinned to the
  shared organisation Profile A workflow in `RocketsAreNostalgic/.github`. Release Please owns
  version/changelog/release-PR/tag/release lifecycle; `CI` supports input-free `workflow_dispatch`
  solely so shared Profile A can qualify a unique canonical bot-owned Release Please PR head when
  `GITHUB_TOKEN` suppresses ordinary PR events. Do not manually create/move tags, bypass failed
  checks, or reintroduce local publisher/replay/lifecycle state. See `RELEASING.md`.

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

## Agent/tooling boundary

Do not invoke Blacksmith [code]smith or Autofix/AI-agent features. Blacksmith may be used only as
ordinary GitHub Actions runner infrastructure when a reviewed workflow selects it. Diagnose CI from
GitHub Actions evidence directly.

AI tools are tools, not authors: never add Co-Authored-By, Generated with, or any AI/model/agent
attribution to commits, PRs, issues, reviews, release notes, or docs.
