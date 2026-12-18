#!/usr/bin/env node
/**
 * Build step: write the ITOL_APP_KEY secret to desktop/app-key.json so the
 * packaged app can prove to the CRM server that requests come from the
 * desktop app (header X-ITOL-Desktop-Key). The key is never printed.
 *
 *   ITOL_APP_KEY=... node tools/make-app-key.js
 *
 * The same value goes in the server's config/.env as DESKTOP_APP_KEY.
 * Without ITOL_APP_KEY the file is removed, and a CRM set to desktop-only
 * (DESKTOP_APP_ONLY=true) will refuse this build.
 */
"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { isValidAppKey, MIN_KEY_LENGTH } = require("../desktop/app-access.js");

const OUT = path.join(__dirname, "..", "desktop", "app-key.json");

const key = (process.env.ITOL_APP_KEY || "").trim();
if (!key) {
  if (fs.existsSync(OUT)) fs.unlinkSync(OUT);
  console.log("ITOL_APP_KEY is not set: this build has no desktop app key.");
  process.exit(0);
}
if (!isValidAppKey(key)) {
  console.error(`ITOL_APP_KEY must be ${MIN_KEY_LENGTH} to 256 printable characters with no spaces.`);
  process.exit(1);
}
fs.writeFileSync(OUT, JSON.stringify({ key }) + "\n");
console.log("Desktop app key written to desktop/app-key.json (key not shown).");
