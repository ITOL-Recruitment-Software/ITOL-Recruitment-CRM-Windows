"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { DEFAULTS, MAX_RECENT, normalize, loadSettings, saveSettings, withRecent, isDocPath } = require("../../desktop/app-settings.js");

const abs = (name) => path.join(os.tmpdir(), "docs", name);

test("defaults: notifications and opening CRM files in the app on, Start with Windows and keep in tray off", () => {
  assert.deepEqual(normalize({}), { startWithWindows: false, notifications: true, openFilesInApp: true, closeToTray: false, recent: [] });
  assert.deepEqual(normalize(null), normalize({}));
  assert.deepEqual(normalize([1, 2]), normalize({}));
  assert.equal(DEFAULTS.notifications, true);
});

test("only booleans are accepted for switches", () => {
  const s = normalize({ startWithWindows: "yes", notifications: 0, openFilesInApp: false, extra: 1 });
  assert.equal(s.startWithWindows, false);
  assert.equal(s.notifications, true);
  assert.equal(s.openFilesInApp, false);
  assert.equal("extra" in s, false);
});

test("recent documents: absolute PDF/Word paths only, no duplicates, newest first, capped", () => {
  assert.equal(isDocPath(abs("cv.docx")), true);
  assert.equal(isDocPath(abs("cv.DOC")), true);
  assert.equal(isDocPath("relative/cv.pdf"), false);
  assert.equal(isDocPath(abs("tool.exe")), false);
  assert.equal(isDocPath(abs("a\0.pdf")), false);
  let s = normalize({});
  s = withRecent(s, abs("a.pdf"));
  s = withRecent(s, abs("b.docx"));
  s = withRecent(s, abs("A.PDF"));
  assert.deepEqual(s.recent, [abs("A.PDF"), abs("b.docx")]);
  for (let i = 0; i < 20; i++) s = withRecent(s, abs(`f${i}.pdf`));
  assert.equal(s.recent.length, MAX_RECENT);
  assert.equal(s.recent[0], abs("f19.pdf"));
  assert.deepEqual(withRecent(s, "nope.txt"), s);
});

test("saved settings survive a restart; a damaged file falls back to defaults", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "itol-settings-"));
  const file = path.join(dir, "sub", "app-settings.json");
  assert.deepEqual(loadSettings(file), normalize({}));
  saveSettings(file, { notifications: false, recent: [abs("x.pdf")] });
  assert.deepEqual(loadSettings(file), { startWithWindows: false, notifications: false, openFilesInApp: true, closeToTray: false, recent: [abs("x.pdf")] });
  fs.writeFileSync(file, "{broken");
  assert.deepEqual(loadSettings(file), normalize({}));
  fs.rmSync(dir, { recursive: true, force: true });
});
