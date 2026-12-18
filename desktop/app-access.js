/**
 * Desktop-only access: the app key sent to the CRM server, and the
 * itol-crm:// link that lets the browser hand a CRM page to the installed app.
 *
 * Kept free of Electron imports so it can be unit tested with node --test.
 */
"use strict";

const fs = require("node:fs");

// Header the server checks (includes/desktop_only.php). Sent only to the CRM origin.
const APP_KEY_HEADER = "X-ITOL-Desktop-Key";

// Custom link scheme registered by the installer, e.g.
// itol-crm://open?path=%2Fpages%2Fcontacts.php
const PROTOCOL = "itol-crm";

const MIN_KEY_LENGTH = 32;

function isValidAppKey(key) {
  return typeof key === "string" && key.length >= MIN_KEY_LENGTH && key.length <= 256 && /^[\x21-\x7e]+$/.test(key);
}

/**
 * Release builds read only desktop/app-key.json (written at build time from
 * the ITOL_APP_KEY secret). Development builds (npm start) may use the
 * ITOL_APP_KEY environment variable instead. Returns null when there is no key.
 */
function loadAppKey({ file, isPackaged, env = process.env }) {
  try {
    const { key } = JSON.parse(fs.readFileSync(file, "utf8"));
    if (isValidAppKey(key)) return key;
  } catch {
    // Missing or unreadable file: fall through.
  }
  if (!isPackaged) {
    const devKey = (env.ITOL_APP_KEY || "").trim();
    if (isValidAppKey(devKey)) return devKey;
  }
  return null;
}

/** The itol-crm:// link in a command line (Windows passes it as an argument), or null. */
function findProtocolLink(argv) {
  if (!Array.isArray(argv)) return null;
  return argv.find((arg) => typeof arg === "string" && arg.toLowerCase().startsWith(`${PROTOCOL}:`)) || null;
}

/**
 * Turn an itol-crm:// link into a CRM address. Only a path on the CRM site is
 * accepted; anything that would leave the CRM falls back to the CRM home page.
 * Returns null for links that are not itol-crm:// links.
 */
function crmUrlFromProtocolLink(link, crmUrl) {
  let parsed;
  try {
    parsed = new URL(link);
  } catch {
    return null;
  }
  if (parsed.protocol !== `${PROTOCOL}:`) return null;

  const home = new URL(crmUrl);
  const requested = parsed.searchParams.get("path");
  // Must be a plain absolute path: "/pages/x.php", never "//host" or "https://...".
  if (!requested || !requested.startsWith("/") || requested.startsWith("//") || requested.includes("\\")) {
    return home.href;
  }
  try {
    const target = new URL(requested, home.origin);
    return target.origin === home.origin ? target.href : home.href;
  } catch {
    return home.href;
  }
}

module.exports = {
  APP_KEY_HEADER,
  PROTOCOL,
  MIN_KEY_LENGTH,
  isValidAppKey,
  loadAppKey,
  findProtocolLink,
  crmUrlFromProtocolLink,
};
