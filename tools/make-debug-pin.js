#!/usr/bin/env node
/**
 * Build step: turn the ITOL_DEBUG_PIN secret into desktop/debug/pin.json
 * (salted scrypt hash). The PIN itself is never written or printed.
 *
 *   ITOL_DEBUG_PIN=1234 node tools/make-debug-pin.js
 *
 * Without ITOL_DEBUG_PIN the file is removed and the debug window is
 * disabled in the build.
 */
"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { hashPin, isValidPinFormat } = require("../desktop/debug/pin.js");

const OUT = path.join(__dirname, "..", "desktop", "debug", "pin.json");

(async () => {
  const pin = (process.env.ITOL_DEBUG_PIN || "").trim();
  if (!pin) {
    if (fs.existsSync(OUT)) fs.unlinkSync(OUT);
    console.log("ITOL_DEBUG_PIN is not set: the developer debug window is disabled in this build.");
    return;
  }
  if (!isValidPinFormat(pin)) {
    console.error("ITOL_DEBUG_PIN must be exactly 4 digits.");
    process.exit(1);
  }
  if (/^(\d)\1{3}$/.test(pin) || ["1234", "0123", "4321", "2580", "1212", "6969"].includes(pin)) {
    console.error("ITOL_DEBUG_PIN is too easy to guess. Choose a less obvious 4-digit code.");
    process.exit(1);
  }
  fs.writeFileSync(OUT, JSON.stringify(await hashPin(pin), null, 2) + "\n");
  console.log("Developer debug PIN hash written to desktop/debug/pin.json (PIN not shown).");
})().catch((err) => {
  console.error("Could not create the debug PIN hash:", err.message);
  process.exit(1);
});
