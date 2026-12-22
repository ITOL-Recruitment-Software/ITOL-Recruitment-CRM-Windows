"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const rn = require("../../tools/release-notes.js");

const pr = (number, title, merged_at, extra = {}) => ({ number, title, merged_at, base: { ref: "main" }, labels: [], body: "", ...extra });

test("selects PRs merged into main after the last release, oldest first, without duplicates", () => {
  const prs = [
    [pr(3, "Third", "2026-12-21T10:00:00Z"), pr(1, "Old", "2026-12-01T00:00:00Z")],
    [pr(2, "Second", "2026-12-20T10:00:00Z"), pr(3, "Third", "2026-12-21T10:00:00Z")],
    [pr(4, "Not merged", null), pr(5, "Other base", "2026-12-21T11:00:00Z", { base: { ref: "dev" } })],
    [pr(6, "Release v1.1.0", "2026-12-22T00:00:00Z"), pr(7, "Hidden", "2026-12-22T00:00:00Z", { labels: [{ name: "skip-release-notes" }] })],
  ];
  assert.deepEqual(rn.selectMergedPrs(prs, "2026-12-18T13:50:58Z").map((p) => p.number), [2, 3]);
});

test("categorizes fixes by title or label", () => {
  assert.equal(rn.categorize(pr(1, "Fix dashboard 500 error")), "fix");
  assert.equal(rn.categorize(pr(1, "Fixes support tickets")), "fix");
  assert.equal(rn.categorize(pr(1, "Dashboard redesign", "", { labels: [{ name: "bug" }] })), "fix");
  assert.equal(rn.categorize(pr(1, "Add Tasks page")), "feature");
  assert.equal(rn.categorize(pr(1, "Prefix handling")), "feature");
});

test("reads a Release notes section from the description", () => {
  assert.equal(rn.releaseNoteFromBody("## What\nstuff\n\n## Release notes\n- Staff can now add tasks.\n\n## Tests\nok"), "Staff can now add tasks.");
  assert.equal(rn.releaseNoteFromBody("### Release notes\r\nPlacement dates are saved.\r\n"), "Placement dates are saved.");
  assert.equal(rn.releaseNoteFromBody("## Release notes\nnone\n"), null);
  assert.equal(rn.releaseNoteFromBody("## Release notes\n<!-- write here -->\n"), null);
  assert.equal(rn.releaseNoteFromBody("no section"), null);
});

test("builds grouped sections with links", () => {
  const s = rn.buildSection({
    prs: [pr(43, "Dashboard redesign", "x"), pr(44, "Fix dashboard 500 error", "y", { body: "## Release notes\nThe dashboard loads again." })],
    repo: "o/r", version: "v1.1.0", previous: "v1.0.0", generatedAt: "2026-12-22T10:00:00Z",
  });
  assert.ok(s.startsWith(rn.START) && s.endsWith(rn.END));
  assert.match(s, /\*\*New and improved\*\*\n\n- Dashboard redesign \(\[#43\]\(https:\/\/github.com\/o\/r\/pull\/43\)\)/);
  assert.match(s, /\*\*Fixes\*\*\n\n- The dashboard loads again\. \(\[#44\]/);
  assert.match(s, /compare\/v1\.0\.0\.\.\.v1\.1\.0/);
  assert.match(rn.buildSection({ prs: [], previous: "v1.0.0" }), /Nothing has been merged since v1\.0\.0/);
});

test("merge keeps human text and replaces only the generated part", () => {
  const first = rn.mergeIntoNotes("## ITOL 1.0.1\n\nHand written.\n\n### Checksum\n\nSee SHA256SUMS.txt.\n", `${rn.START}\nA\n${rn.END}`, "v1.0.1");
  assert.match(first, /Hand written\.\n\n<!-- auto-release-notes:start -->\nA\n<!-- auto-release-notes:end -->\n\n### Checksum/);
  const second = rn.mergeIntoNotes(first, `${rn.START}\nB\n${rn.END}`, "v1.0.1");
  assert.ok(second.includes("Hand written.") && second.includes("\nB\n") && !second.includes("\nA\n"));
  assert.equal(second.split(rn.START).length, 2);
  const fresh = rn.mergeIntoNotes("", `${rn.START}\nC\n${rn.END}`, "v1.2.0");
  assert.match(fresh, /^## ITOL Recruitment CRM 1\.2\.0/);
  assert.ok(fresh.includes("### For staff"));
});

test("CLI writes the file and is idempotent", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "rn-"));
  const prsFile = path.join(dir, "prs.json");
  fs.writeFileSync(prsFile, JSON.stringify([pr(10, "Add notifications", "2026-12-22T10:00:00Z")]));
  const log = console.log; const out = []; console.log = (m) => out.push(m);
  try {
    const args = ["--prs", prsFile, "--version", "v1.1.0", "--since", "2026-12-18T00:00:00Z", "--previous", "v1.0.0", "--repo", "o/r", "--dir", dir];
    assert.equal(rn.main(args), 0);
    const text = fs.readFileSync(path.join(dir, "v1.1.0.md"), "utf8");
    assert.match(text, /Add notifications/);
    assert.equal(rn.main(args), 0);
    assert.match(out[1], /no changes/);
    assert.equal(rn.main(["--prs", prsFile, "--version", "1.1"]), 2);
  } finally {
    console.log = log;
  }
});
