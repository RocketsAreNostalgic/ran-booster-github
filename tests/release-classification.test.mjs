import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";

import {
  assertReleaseClassification,
  classifyTitle,
  isReleasePleaseVersionBumpOnly,
  productionRequirementsChanged,
  releaseSignificantChange,
  runCli,
  visibleReleaseTypes,
} from "../scripts/release-classification.mjs";

const releaseConfig = {
  packages: {
    ".": {
      "changelog-sections": [
        { type: "feat", section: "Features" },
        { type: "fix", section: "Bug Fixes" },
        { type: "perf", section: "Performance" },
        { type: "revert", section: "Reverts" },
        { type: "refactor", section: "Code Refactoring", hidden: true },
        { type: "chore", section: "Miscellaneous Chores", hidden: true },
      ],
    },
  },
};

const baseComposer = {
  require: {
    php: "^8.2",
    "rocketsarenostalgic/updater-support": "0.1.0-beta.3",
  },
  "require-dev": { "phpstan/phpstan": "^2.1" },
};

function git(root, args) {
  return execFileSync("git", args, {
    cwd: root,
    encoding: "utf8",
    stdio: ["ignore", "pipe", "pipe"],
  }).trim();
}

function writeJson(path, value) {
  writeFileSync(path, `${JSON.stringify(value, null, 2)}\n`, "utf8");
}

test("derives provider-visible release-driving types", () => {
  assert.deepEqual([...visibleReleaseTypes(releaseConfig)], ["feat", "fix", "perf", "revert"]);
});

test("parses scoped and breaking Conventional Commit titles", () => {
  assert.deepEqual(classifyTitle("fix(release): tighten publisher"), { type: "fix", breaking: false });
  assert.deepEqual(classifyTitle("refactor!: replace provider contract"), { type: "refactor", breaking: true });
});

test("production requirement comparison ignores key order and require-dev", () => {
  assert.equal(productionRequirementsChanged(baseComposer, {
    ...baseComposer,
    require: { "rocketsarenostalgic/updater-support": "0.1.0-beta.3", php: "^8.2" },
    "require-dev": { "phpstan/phpstan": "^3.0" },
  }), false);
  assert.equal(productionRequirementsChanged(baseComposer, {
    ...baseComposer,
    require: { ...baseComposer.require, "ran/wp-release-updater": "0.1.0-beta.4" },
  }), true);
});

test("provider source and production requirements are release-significant", () => {
  assert.equal(releaseSignificantChange({ baseComposer, headComposer: baseComposer, paths: ["src/GitHubProvider.php"] }), true);
  assert.equal(releaseSignificantChange({
    baseComposer,
    headComposer: { ...baseComposer, require: { ...baseComposer.require, php: "^8.3" } },
    paths: ["composer.json"],
  }), true);
  assert.equal(releaseSignificantChange({ baseComposer, headComposer: baseComposer, paths: ["README.md"] }), false);
});

test("release-significant changes reject hidden squash classifications", () => {
  assert.throws(() => assertReleaseClassification({
    baseComposer,
    headComposer: baseComposer,
    releaseConfig,
    paths: ["src/GitHubProvider.php"],
    title: "refactor: adjust provider runtime",
  }), /release-significant provider changes require/);
});

test("visible or explicit breaking classifications admit release-significant changes", () => {
  assert.equal(assertReleaseClassification({
    baseComposer,
    headComposer: baseComposer,
    releaseConfig,
    paths: ["src/GitHubProvider.php"],
    title: "fix(provider): preserve runtime behavior",
  }).classification.type, "fix");
  assert.equal(assertReleaseClassification({
    baseComposer,
    headComposer: baseComposer,
    releaseConfig,
    paths: ["src/GitHubProvider.php"],
    title: "refactor!: replace provider contract",
  }).classification.breaking, true);
});

test("documentation-only changes do not require a release-driving title", () => {
  assert.deepEqual(assertReleaseClassification({
    baseComposer,
    headComposer: baseComposer,
    releaseConfig,
    paths: ["README.md"],
    title: "Update docs",
  }), { required: false, classification: null });
});

test("CLI verifies exact base/head and changed source paths", () => {
  const root = mkdtempSync(join(tmpdir(), "provider-release-classification-"));
  try {
    git(root, ["init", "--initial-branch=main"]);
    git(root, ["config", "user.name", "Release Test"]);
    git(root, ["config", "user.email", "release@example.invalid"]);
    writeJson(join(root, "composer.json"), baseComposer);
    writeJson(join(root, "release-please-config.json"), releaseConfig);
    writeFileSync(join(root, "README.md"), "base\n");
    git(root, ["add", "."]);
    git(root, ["commit", "-m", "chore: base"]);
    const baseSha = git(root, ["rev-parse", "HEAD"]);

    execFileSync("mkdir", ["-p", join(root, "src")]);
    writeFileSync(join(root, "src", "GitHubProvider.php"), "<?php\n");
    git(root, ["add", "src/GitHubProvider.php"]);
    git(root, ["commit", "-m", "fix: provider"]);
    const headSha = git(root, ["rev-parse", "HEAD"]);

    const result = runCli(root, {
      RAN_RELEASE_BASE_SHA: baseSha,
      RAN_RELEASE_HEAD_SHA: headSha,
      RAN_RELEASE_PR_TITLE: "fix(provider): add provider source",
    });
    assert.equal(result.required, true);

    assert.throws(() => runCli(root, {
      RAN_RELEASE_BASE_SHA: baseSha,
      RAN_RELEASE_HEAD_SHA: baseSha,
      RAN_RELEASE_PR_TITLE: "fix(provider): add provider source",
    }), /does not match pull request head/);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("CLI classifies only merge-base-to-head changes when the base branch advances", () => {
  const root = mkdtempSync(join(tmpdir(), "provider-release-classification-stale-base-"));
  try {
    git(root, ["init", "--initial-branch=main"]);
    git(root, ["config", "user.name", "Release Test"]);
    git(root, ["config", "user.email", "release@example.invalid"]);
    writeJson(join(root, "composer.json"), baseComposer);
    writeJson(join(root, "release-please-config.json"), releaseConfig);
    writeFileSync(join(root, "README.md"), "base\n");
    git(root, ["add", "."]);
    git(root, ["commit", "-m", "chore: base"]);
    git(root, ["branch", "feature"]);

    execFileSync("mkdir", ["-p", join(root, "src")]);
    writeFileSync(join(root, "src", "BaseOnly.php"), "<?php\n");
    writeJson(join(root, "composer.json"), {
      ...baseComposer,
      require: { ...baseComposer.require, php: "^8.3" },
    });
    git(root, ["add", "src/BaseOnly.php", "composer.json"]);
    git(root, ["commit", "-m", "feat: advance main only"]);
    const advancedBaseSha = git(root, ["rev-parse", "HEAD"]);

    git(root, ["checkout", "feature"]);
    writeFileSync(join(root, "README.md"), "feature docs\n");
    git(root, ["add", "README.md"]);
    git(root, ["commit", "-m", "docs: update feature docs"]);
    const headSha = git(root, ["rev-parse", "HEAD"]);

    const result = runCli(root, {
      RAN_RELEASE_BASE_SHA: advancedBaseSha,
      RAN_RELEASE_HEAD_SHA: headSha,
      RAN_RELEASE_PR_TITLE: "Update docs",
    });
    assert.deepEqual(result, { required: false, classification: null });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("CLI admits Release Please PACKAGE_VERSION bump in src/GitHubProvider.php but rejects extra code edits or manifest mismatch", () => {
  const baseProvider = "<?php\nfinal class GitHubProvider {\n\tpublic const PACKAGE_VERSION = '1.0.0-beta.39'; // x-release-please-version\n}\n";
  const bumpedProvider = "<?php\nfinal class GitHubProvider {\n\tpublic const PACKAGE_VERSION = '1.0.0-beta.40'; // x-release-please-version\n}\n";
  const dirtyProvider = "<?php\nfinal class GitHubProvider {\n\tpublic const PACKAGE_VERSION = '1.0.0-beta.40'; // x-release-please-version\n\tpublic const EXTRA = 1;\n}\n";

  assert.equal(isReleasePleaseVersionBumpOnly({ baseSource: baseProvider, headSource: bumpedProvider, manifestVersion: "1.0.0-beta.40" }), true);
  assert.equal(isReleasePleaseVersionBumpOnly({ baseSource: baseProvider, headSource: dirtyProvider, manifestVersion: "1.0.0-beta.40" }), false);
  assert.equal(isReleasePleaseVersionBumpOnly({ baseSource: baseProvider, headSource: bumpedProvider, manifestVersion: "1.0.0-beta.39" }), false);

  const root = mkdtempSync(join(tmpdir(), "provider-release-classification-version-bump-"));
  try {
    git(root, ["init", "--initial-branch=main"]);
    git(root, ["config", "user.name", "Release Test"]);
    git(root, ["config", "user.email", "release@example.invalid"]);
    execFileSync("mkdir", ["-p", join(root, "src")]);
    writeJson(join(root, "composer.json"), baseComposer);
    writeJson(join(root, "release-please-config.json"), releaseConfig);
    writeJson(join(root, ".release-please-manifest.json"), { ".": "1.0.0-beta.39" });
    writeFileSync(join(root, "src", "GitHubProvider.php"), baseProvider);
    git(root, ["add", "."]);
    git(root, ["commit", "-m", "chore: base"]);
    const baseSha = git(root, ["rev-parse", "HEAD"]);

    // Verified Release Please PR with matching title and manifest passes without driving another release.
    writeJson(join(root, ".release-please-manifest.json"), { ".": "1.0.0-beta.40" });
    writeFileSync(join(root, "src", "GitHubProvider.php"), bumpedProvider);
    git(root, ["add", "."]);
    git(root, ["commit", "-m", "chore(main): release 1.0.0-beta.40"]);
    const cleanBumpSha = git(root, ["rev-parse", "HEAD"]);
    assert.deepEqual(
      runCli(root, {
        RAN_RELEASE_BASE_SHA: baseSha,
        RAN_RELEASE_HEAD_SHA: cleanBumpSha,
        RAN_RELEASE_PR_TITLE: "chore(main): release 1.0.0-beta.40",
        RAN_RELEASE_PLEASE_PR: "true",
      }),
      { required: false, classification: null },
    );

    // Ordinary PR (RAN_RELEASE_PLEASE_PR unset or false) fails closed even if manifest and PACKAGE_VERSION match.
    for (const ordinaryEnv of [
      { RAN_RELEASE_PR_TITLE: "chore: bump version" },
      { RAN_RELEASE_PR_TITLE: "docs: bump version", RAN_RELEASE_PLEASE_PR: "false" },
      { RAN_RELEASE_PR_TITLE: "chore(main): release 1.0.0-beta.40", RAN_RELEASE_PLEASE_PR: "false" },
    ]) {
      assert.throws(
        () => runCli(root, {
          RAN_RELEASE_BASE_SHA: baseSha,
          RAN_RELEASE_HEAD_SHA: cleanBumpSha,
          ...ordinaryEnv,
        }),
        /release-significant provider changes require/,
      );
    }

    // Even when RAN_RELEASE_PLEASE_PR is true, a non-release title fails closed.
    assert.throws(
      () => runCli(root, {
        RAN_RELEASE_BASE_SHA: baseSha,
        RAN_RELEASE_HEAD_SHA: cleanBumpSha,
        RAN_RELEASE_PR_TITLE: "chore: unexpected title",
        RAN_RELEASE_PLEASE_PR: "true",
      }),
      /release-significant provider changes require/,
    );

    // Mismatched manifest fails closed on chore title even for Release Please PRs.
    writeJson(join(root, ".release-please-manifest.json"), { ".": "1.0.0-beta.41" });
    git(root, ["add", ".release-please-manifest.json"]);
    git(root, ["commit", "-m", "chore: mismatch manifest"]);
    const mismatchSha = git(root, ["rev-parse", "HEAD"]);
    assert.throws(
      () => runCli(root, {
        RAN_RELEASE_BASE_SHA: baseSha,
        RAN_RELEASE_HEAD_SHA: mismatchSha,
        RAN_RELEASE_PR_TITLE: "chore(main): release 1.0.0-beta.41",
        RAN_RELEASE_PLEASE_PR: "true",
      }),
      /release-significant provider changes require/,
    );

    // Any extra code edit alongside version bump fails closed even for Release Please PRs.
    writeJson(join(root, ".release-please-manifest.json"), { ".": "1.0.0-beta.40" });
    writeFileSync(join(root, "src", "GitHubProvider.php"), dirtyProvider);
    git(root, ["add", "."]);
    git(root, ["commit", "-m", "chore: sneak code edit"]);
    const dirtySha = git(root, ["rev-parse", "HEAD"]);
    assert.throws(
      () => runCli(root, {
        RAN_RELEASE_BASE_SHA: baseSha,
        RAN_RELEASE_HEAD_SHA: dirtySha,
        RAN_RELEASE_PR_TITLE: "chore(main): release 1.0.0-beta.40",
        RAN_RELEASE_PLEASE_PR: "true",
      }),
      /release-significant provider changes require/,
    );
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});
