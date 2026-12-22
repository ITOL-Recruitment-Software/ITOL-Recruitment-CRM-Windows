#!/usr/bin/env node
/**
 * Keeps the next release's notes up to date with every merged pull request.
 *
 * Run by .github/workflows/release-notes.yml after each pull request is merged
 * into main (and by hand with workflow_dispatch). It rewrites ONLY the part of
 * .github/release-notes/<version>.md between the markers
 *
 *   <!-- auto-release-notes:start -->  ...  <!-- auto-release-notes:end -->
 *
 * so text written by people (the "For staff" summary) is kept. If the file
 * doesn't exist it is created with a short heading.
 *
 * Each merged pull request becomes one line, grouped into "New and improved"
 * and "Fixes". A pull request can give its own wording with a
 * "## Release notes" section in its description; otherwise its title is used.
 * Pull requests labelled `skip-release-notes`, and version pull requests
 * ("Release v1.2.3"), are left out.
 *
 * Usage:
 *   node tools/release-notes.js --prs prs.json --version v1.1.0 --since 2026-12-18T13:50:58Z \
 *        --repo owner/name [--previous v1.0.0] [--dir .github/release-notes]
 *
 * prs.json: the GitHub "list pull requests" API response (one array, or an
 * array of pages).
 */
"use strict";

const fs = require("node:fs");
const path = require("node:path");

const START = "<!-- auto-release-notes:start -->";
const END = "<!-- auto-release-notes:end -->";
const SKIP_LABEL = "skip-release-notes";

/** Flatten pages, keep pull requests merged into main after `since`, oldest first. */
function selectMergedPrs(prs, since, base = "main") {
  const list = (Array.isArray(prs) ? prs : []).flat();
  const after = since ? Date.parse(since) : 0;
  const seen = new Set();
  return list
    .filter((pr) => pr && pr.merged_at && (!pr.base || !pr.base.ref || pr.base.ref === base))
    .filter((pr) => Date.parse(pr.merged_at) > after)
    .filter((pr) => !seen.has(pr.number) && seen.add(pr.number))
    .filter((pr) => !(pr.labels || []).some((l) => (l?.name || l) === SKIP_LABEL))
    .filter((pr) => !/^release\s+v?\d+\.\d+\.\d+/i.test(String(pr.title || "").trim()))
    .sort((a, b) => Date.parse(a.merged_at) - Date.parse(b.merged_at) || a.number - b.number);
}

/** "fix" if the title or labels say it's a bug fix, otherwise "feature". */
function categorize(pr) {
  const labels = (pr.labels || []).map((l) => String(l?.name || l).toLowerCase());
  if (labels.some((l) => l === "bug" || l === "fix")) return "fix";
  if (labels.some((l) => l === "enhancement" || l === "feature")) return "feature";
  return /^\s*(fix(es|ed)?|bug ?fix|hotfix|correct|repair|resolve)\b/i.test(String(pr.title || "")) ? "fix" : "feature";
}

/**
 * The text a pull request asks for in a "## Release notes" (or "### Release notes")
 * section of its description, as one line; null if there is none or it says "none".
 */
function releaseNoteFromBody(body) {
  const all = String(body || "").replace(/\r\n/g, "\n").replace(/<!--[\s\S]*?-->/g, "").split("\n");
  const at = all.findIndex((l) => /^#{2,3}\s*release notes?\s*$/i.test(l.trim()));
  if (at === -1) return null;
  const section = [];
  for (const line of all.slice(at + 1)) {
    if (/^#{1,3}\s/.test(line.trim())) break;
    section.push(line);
  }
  const lines = section
    .map((l) => l.replace(/^\s*[-*]\s+/, "").trim())
    .filter(Boolean);
  if (!lines.length || /^(none|n\/a|-)$/i.test(lines[0])) return null;
  return lines.join(" ");
}

/** Keep notes to one safe Markdown line. */
function oneLine(text, max = 300) {
  const flat = String(text || "").replace(/\s+/g, " ").trim();
  return flat.length > max ? `${flat.slice(0, max - 1)}…` : flat;
}

function prLine(pr, repo) {
  const text = oneLine(releaseNoteFromBody(pr.body) || pr.title);
  const link = repo ? `[#${pr.number}](https://github.com/${repo}/pull/${pr.number})` : `#${pr.number}`;
  return `- ${text} (${link})`;
}

/** The generated section (between and including the markers). */
function buildSection({ prs, repo, version, previous, generatedAt }) {
  const features = prs.filter((pr) => categorize(pr) === "feature");
  const fixes = prs.filter((pr) => categorize(pr) === "fix");
  const lines = [START, "", "### What's changed", ""];
  if (!prs.length) {
    lines.push(`Nothing has been merged since ${previous || "the last release"} yet.`, "");
  } else {
    lines.push(`${prs.length} pull request${prs.length === 1 ? "" : "s"} merged since ${previous || "the last release"}. This list updates itself after every merge.`, "");
    if (features.length) lines.push("**New and improved**", "", ...features.map((pr) => prLine(pr, repo)), "");
    if (fixes.length) lines.push("**Fixes**", "", ...fixes.map((pr) => prLine(pr, repo)), "");
  }
  if (repo && previous && version) {
    lines.push(`Full list of code changes: https://github.com/${repo}/compare/${previous}...${version}`, "");
  }
  lines.push(`<sub>Updated automatically ${String(generatedAt || "").slice(0, 10)}.</sub>`, "", END);
  return lines.join("\n");
}

/** Put the section into the notes file text, keeping everything people wrote. */
function mergeIntoNotes(existing, section, version) {
  const text = String(existing || "").replace(/\r\n/g, "\n");
  if (!text.trim()) {
    const number = String(version || "").replace(/^v/, "");
    return [
      `## ITOL Recruitment CRM ${number}`,
      "",
      "### For staff",
      "",
      "<!-- Write a short summary for staff here before tagging the release. -->",
      "",
      section,
      "",
    ].join("\n");
  }
  const start = text.indexOf(START);
  const end = text.indexOf(END);
  if (start !== -1 && end > start) {
    return text.slice(0, start) + section + text.slice(end + END.length);
  }
  // No markers yet: add the section before a closing "### Checksum" heading, or at the end.
  const checksum = text.search(/^###\s+Checksum\b/m);
  if (checksum !== -1) return `${text.slice(0, checksum)}${section}\n\n${text.slice(checksum)}`;
  return `${text.replace(/\s*$/, "")}\n\n${section}\n`;
}

function parseArgs(argv) {
  const args = {};
  for (let i = 0; i < argv.length; i++) {
    const key = argv[i];
    if (!key.startsWith("--")) continue;
    const value = argv[i + 1];
    // "--previous ''" (no earlier release) means "not given".
    if (value !== undefined && !value.startsWith("--")) {
      i++;
      if (value !== "") args[key.slice(2)] = value;
    }
  }
  return args;
}

function main(argv = process.argv.slice(2)) {
  const args = parseArgs(argv);
  if (!args.prs || !args.version || !/^v\d+\.\d+\.\d+$/.test(args.version)) {
    console.error("Usage: node tools/release-notes.js --prs prs.json --version vX.Y.Z [--since ISO] [--previous vX.Y.Z] [--repo owner/name] [--dir path]");
    return 2;
  }
  const prs = selectMergedPrs(JSON.parse(fs.readFileSync(args.prs, "utf8")), args.since || null);
  const dir = args.dir || path.join(".github", "release-notes");
  const file = path.join(dir, `${args.version}.md`);
  const existing = fs.existsSync(file) ? fs.readFileSync(file, "utf8") : "";
  const section = buildSection({
    prs,
    repo: args.repo || null,
    version: args.version,
    previous: args.previous || null,
    generatedAt: new Date().toISOString(),
  });
  const updated = mergeIntoNotes(existing, section, args.version);
  // Ignore the date line when deciding whether anything changed.
  const withoutDate = (t) => t.replace(/<sub>Updated automatically [^<]*<\/sub>/, "");
  if (withoutDate(updated) === withoutDate(existing.replace(/\r\n/g, "\n"))) {
    console.log(`${file}: no changes (${prs.length} pull requests)`);
    return 0;
  }
  fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(file, updated);
  console.log(`${file}: updated with ${prs.length} pull requests`);
  return 0;
}

if (require.main === module) process.exitCode = main();

module.exports = { selectMergedPrs, categorize, releaseNoteFromBody, buildSection, mergeIntoNotes, main, START, END };
