"use strict";

/**
 * Desktop app settings, saved per computer in
 * %APPDATA%\ITOL Recruitment CRM\app-settings.json (the title bar's
 * Settings menu). Anything unknown or of the wrong type falls back to the
 * default, so a damaged file can't break the app.
 */

const fs = require("node:fs");
const path = require("node:path");

const MAX_RECENT = 8;
const DOC_EXTENSIONS = new Set([".pdf", ".docx", ".doc"]);

const DEFAULTS = Object.freeze({
  startWithWindows: false,
  notifications: true,
  openFilesInApp: true, // PDF and Word files from the CRM open in the app's reader
  closeToTray: false, // closing the window keeps the app running in the tray
  recent: Object.freeze([]), // recently opened documents (full paths), newest first
});

function isDocPath(p) {
  return typeof p === "string"
    && p.length > 0
    && p.length < 1024
    && path.isAbsolute(p)
    && !p.includes("\0")
    && DOC_EXTENSIONS.has(path.extname(p).toLowerCase());
}

/** Return a clean settings object from anything (parsed JSON, partial updates). */
function normalize(input) {
  const src = input && typeof input === "object" && !Array.isArray(input) ? input : {};
  const out = { ...DEFAULTS, recent: [] };
  for (const key of ["startWithWindows", "notifications", "openFilesInApp", "closeToTray"]) {
    if (typeof src[key] === "boolean") out[key] = src[key];
  }
  if (Array.isArray(src.recent)) {
    const seen = new Set();
    for (const p of src.recent) {
      if (!isDocPath(p)) continue;
      const k = p.toLowerCase();
      if (seen.has(k)) continue;
      seen.add(k);
      out.recent.push(p);
      if (out.recent.length >= MAX_RECENT) break;
    }
  }
  return out;
}

function loadSettings(file) {
  try {
    return normalize(JSON.parse(fs.readFileSync(file, "utf8")));
  } catch {
    return normalize({});
  }
}

function saveSettings(file, settings) {
  const clean = normalize(settings);
  try {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, JSON.stringify(clean, null, 2));
    return clean;
  } catch {
    return clean;
  }
}

/** The recent list with `p` moved to the front. */
function withRecent(settings, p) {
  if (!isDocPath(p)) return normalize(settings);
  const rest = (settings.recent || []).filter((x) => String(x).toLowerCase() !== p.toLowerCase());
  return normalize({ ...settings, recent: [p, ...rest] });
}

module.exports = { DEFAULTS, MAX_RECENT, normalize, loadSettings, saveSettings, withRecent, isDocPath };
