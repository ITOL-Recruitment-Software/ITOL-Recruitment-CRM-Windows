"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { THEMES, DEFAULT_THEME_ID, getTheme, isThemeId, loadThemeId, saveThemeId, publicTheme } = require("../../desktop/themes.js");

const HEX = /^#[0-9a-f]{6}$/i;
const COLOUR = /^(#[0-9a-f]{6}|rgba\(\s*\d+,\s*\d+,\s*\d+,\s*0?\.\d+\s*\))$/i;

test("there are exactly five themes with unique ids and names", () => {
  assert.equal(THEMES.length, 5);
  assert.equal(new Set(THEMES.map((t) => t.id)).size, 5);
  assert.equal(new Set(THEMES.map((t) => t.name)).size, 5);
  assert.deepEqual(THEMES.map((t) => t.id), ["itol", "midnight", "cloud", "forest", "ember"]);
});

test("every theme has valid colours (hex where Windows needs them)", () => {
  for (const t of THEMES) {
    for (const key of ["bar", "text", "muted", "accent", "accent2", "window"]) {
      assert.match(t[key], HEX, `${t.id}.${key}`);
    }
    for (const key of ["hover", "border"]) assert.match(t[key], COLOUR, `${t.id}.${key}`);
    assert.equal(typeof t.dark, "boolean");
    assert.ok(t.description.length > 5);
  }
});

function luminance(hex) {
  const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
    .map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}
function contrast(a, b) {
  const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
  return (x + 0.05) / (y + 0.05);
}

test("title bar text is readable on every theme (WCAG AA, 4.5:1)", () => {
  for (const t of THEMES) {
    assert.ok(contrast(t.text, t.bar) >= 4.5, `${t.id}: text ${contrast(t.text, t.bar).toFixed(2)}`);
    assert.ok(contrast(t.muted, t.bar) >= 3, `${t.id}: muted ${contrast(t.muted, t.bar).toFixed(2)}`);
  }
});

test("getTheme falls back to the default for unknown ids", () => {
  assert.equal(DEFAULT_THEME_ID, "itol");
  assert.equal(getTheme("forest").id, "forest");
  assert.equal(getTheme("nope").id, "itol");
  assert.equal(getTheme(undefined).id, "itol");
  assert.equal(getTheme({ id: "forest" }).id, "itol");
  assert.equal(isThemeId("ember"), true);
  assert.equal(isThemeId("__proto__"), false);
  assert.equal(isThemeId(1), false);
});

test("the saved theme survives a restart and bad files fall back to the default", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "itol-theme-"));
  const file = path.join(dir, "sub", "window-theme.json");
  assert.equal(loadThemeId(file), "itol", "missing file");
  assert.equal(saveThemeId(file, "cloud"), true);
  assert.equal(loadThemeId(file), "cloud");
  assert.equal(saveThemeId(file, "rainbow"), false, "unknown id refused");
  assert.equal(loadThemeId(file), "cloud", "unchanged after a refused save");
  fs.writeFileSync(file, "{not json");
  assert.equal(loadThemeId(file), "itol", "broken file");
  fs.writeFileSync(file, JSON.stringify({ theme: "<script>" }));
  assert.equal(loadThemeId(file), "itol", "unknown saved id");
  fs.rmSync(dir, { recursive: true, force: true });
});

test("publicTheme only exposes colours and names", () => {
  const p = publicTheme(getTheme("midnight"));
  assert.deepEqual(Object.keys(p).sort(), ["accent", "accent2", "bar", "border", "dark", "description", "hover", "id", "muted", "name", "text", "window"]);
});
