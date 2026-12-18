#!/usr/bin/env node

import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const FULL_SHA = /^[a-f0-9]{40}$/;
const TITLE = /^([a-z][a-z0-9-]*)(?:\([^)]+\))?(!)?:\s+\S/;
const PACKAGE_VERSION_FILE = "src/GitHubProvider.php";
const PACKAGE_VERSION_LINE = /^(\tpublic const PACKAGE_VERSION = ')([^']+)('; \/\/ x-release-please-version)$/gm;
const RELEASE_VERSION = /^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/;

function objectRecord(value, label) {
  if (value === null || typeof value !== "object" || Array.isArray(value)) {
    throw new Error(`${label} must be a JSON object`);
  }
  return value;
}

function canonicalRecord(value) {
  return Object.fromEntries(
    Object.entries(value).sort(([left], [right]) => left.localeCompare(right)),
  );
}

export function productionRequirements(composer) {
  const document = objectRecord(composer, "composer.json");
  return canonicalRecord(objectRecord(document.require ?? {}, "composer.json require"));
}

export function visibleReleaseTypes(config) {
  const document = objectRecord(config, "release-please-config.json");
  const packages = objectRecord(document.packages, "release-please-config.json packages");
  const root = objectRecord(packages["."], "release-please-config.json root package");
  const sections = root["changelog-sections"];
  if (!Array.isArray(sections) || sections.length === 0) {
    throw new Error("release-please-config.json must declare changelog-sections");
  }

  const types = new Set();
  for (const section of sections) {
    const entry = objectRecord(section, "release-please changelog section");
    if (entry.hidden === true) continue;
    if (typeof entry.type !== "string" || entry.type.length === 0) {
      throw new Error("visible release-please changelog sections must declare a type");
    }
    types.add(entry.type);
  }
  if (types.size === 0) {
    throw new Error("release-please-config.json declares no visible release-driving types");
  }
  return types;
}

export function classifyTitle(title) {
  if (typeof title !== "string") throw new Error("pull request title is required");
  const match = title.match(TITLE);
  if (!match) throw new Error("pull request title must use Conventional Commit syntax");
  return { type: match[1], breaking: match[2] === "!" };
}

export function productionRequirementsChanged(baseComposer, headComposer) {
  return JSON.stringify(productionRequirements(baseComposer))
    !== JSON.stringify(productionRequirements(headComposer));
}

export function isReleasePleaseVersionBumpOnly({ baseSource, headSource, manifestVersion }) {
  if (
    typeof baseSource !== "string"
    || typeof headSource !== "string"
    || typeof manifestVersion !== "string"
    || !RELEASE_VERSION.test(manifestVersion)
  ) {
    return false;
  }

  const baseMatches = [...baseSource.matchAll(PACKAGE_VERSION_LINE)];
  const headMatches = [...headSource.matchAll(PACKAGE_VERSION_LINE)];
  if (baseMatches.length !== 1 || headMatches.length !== 1) {
    return false;
  }
  if (headMatches[0][2] !== manifestVersion || baseMatches[0][2] === headMatches[0][2]) {
    return false;
  }

  const normalize = (source) => source.replace(PACKAGE_VERSION_LINE, "$1<VERSION>$3");
  return normalize(baseSource) === normalize(headSource);
}

export function releaseSignificantChange({ baseComposer, headComposer, paths, versionBumpOnlyPaths = [] }) {
  if (!Array.isArray(paths)) throw new Error("changed paths must be a list");
  const exempt = new Set(versionBumpOnlyPaths);
  return productionRequirementsChanged(baseComposer, headComposer)
    || paths.some((path) => typeof path === "string" && path.startsWith("src/") && !exempt.has(path));
}

export function assertReleaseClassification({ baseComposer, headComposer, releaseConfig, paths, title, versionBumpOnlyPaths = [] }) {
  if (!releaseSignificantChange({ baseComposer, headComposer, paths, versionBumpOnlyPaths })) {
    return { required: false, classification: null };
  }

  const classification = classifyTitle(title);
  const visible = visibleReleaseTypes(releaseConfig);
  if (!classification.breaking && !visible.has(classification.type)) {
    throw new Error(
      `release-significant provider changes require one of ${[...visible].join(", ")} or an explicit breaking ! classification; ${classification.type}: is hidden`,
    );
  }
  return { required: true, classification };
}

function git(root, args) {
  return execFileSync("git", args, {
    cwd: root,
    encoding: "utf8",
    stdio: ["ignore", "pipe", "pipe"],
  }).trim();
}

function readJson(path) {
  return JSON.parse(readFileSync(path, "utf8"));
}

function mergeBase(root, baseSha, headSha) {
  const sha = git(root, ["merge-base", baseSha, headSha]);
  if (!FULL_SHA.test(sha)) {
    throw new Error("pull request base and head do not have a canonical merge base");
  }
  return sha;
}

function readComposerAt(root, sha) {
  return JSON.parse(git(root, ["show", `${sha}:composer.json`]));
}

function readFileAt(root, sha, path) {
  try {
    return execFileSync("git", ["show", `${sha}:${path}`], {
      cwd: root,
      encoding: "utf8",
      stdio: ["ignore", "pipe", "pipe"],
    });
  } catch {
    return null;
  }
}

function readOptionalJsonAt(root, sha, path) {
  const raw = readFileAt(root, sha, path);
  if (raw === null) {
    return null;
  }
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

function versionBumpOnlyPaths(root, baseSha, headSha, paths, { isReleasePleasePr, title }) {
  if (
    isReleasePleasePr !== true
    || !paths.includes(PACKAGE_VERSION_FILE)
    || !paths.includes(".release-please-manifest.json")
  ) {
    return [];
  }
  const manifest = readOptionalJsonAt(root, headSha, ".release-please-manifest.json");
  const manifestVersion = manifest && typeof manifest === "object" && !Array.isArray(manifest) ? manifest["."] : null;
  if (typeof manifestVersion !== "string" || title !== `chore(main): release ${manifestVersion}`) {
    return [];
  }
  const baseSource = readFileAt(root, baseSha, PACKAGE_VERSION_FILE);
  const headSource = readFileAt(root, headSha, PACKAGE_VERSION_FILE);
  if (isReleasePleaseVersionBumpOnly({ baseSource, headSource, manifestVersion })) {
    return [PACKAGE_VERSION_FILE];
  }
  return [];
}

function changedPaths(root, baseSha, headSha) {
  return git(root, ["diff", "--name-only", baseSha, headSha])
    .split("\n")
    .filter(Boolean)
    .sort();
}

export function runCli(root = process.cwd(), env = process.env) {
  const baseSha = env.RAN_RELEASE_BASE_SHA;
  const headSha = env.RAN_RELEASE_HEAD_SHA;
  const title = env.RAN_RELEASE_PR_TITLE;
  const isReleasePleasePr = env.RAN_RELEASE_PLEASE_PR === "true";
  if (!FULL_SHA.test(baseSha ?? "") || !FULL_SHA.test(headSha ?? "")) {
    throw new Error("exact pull request base and head SHAs are required");
  }

  const checkoutSha = git(root, ["rev-parse", "HEAD"]);
  if (checkoutSha !== headSha) {
    throw new Error(`checked out revision ${checkoutSha} does not match pull request head ${headSha}`);
  }

  const classificationBaseSha = mergeBase(root, baseSha, headSha);
  const paths = changedPaths(root, classificationBaseSha, headSha);
  const result = assertReleaseClassification({
    baseComposer: readComposerAt(root, classificationBaseSha),
    headComposer: readJson(`${root}/composer.json`),
    releaseConfig: readJson(`${root}/release-please-config.json`),
    paths,
    title,
    versionBumpOnlyPaths: versionBumpOnlyPaths(root, classificationBaseSha, headSha, paths, { isReleasePleasePr, title }),
  });

  if (result.required) {
    console.log(`release-significant provider change; ${result.classification.type}${result.classification.breaking ? "!" : ""}: is release-driving`);
  } else {
    console.log("no release-significant provider source or production requirement change");
  }
  return result;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  try {
    runCli();
  } catch (error) {
    console.error(error instanceof Error ? error.message : error);
    process.exitCode = 1;
  }
}
