"use strict";

/**
 * 4-digit PIN lock for the developer debug window.
 *
 * - The PIN itself is never stored: only a salted scrypt hash, generated at
 *   build time from the ITOL_DEBUG_PIN secret (tools/make-debug-pin.js) into
 *   desktop/debug/pin.json. A build without that file has the debug window
 *   switched off.
 * - Wrong attempts are counted on disk, so restarting the app does not reset
 *   them. Every 5 wrong PINs lock the window, starting at 5 minutes and
 *   doubling each time up to 24 hours.
 *
 * A 4-digit PIN is a convenience lock, not strong security (10,000
 * combinations). It stops casual access in the app; what it protects is
 * limited to what any browser's developer tools would show the same user,
 * and server diagnostics additionally need a CRM login with the developer
 * role.
 *
 * No Electron imports, so it can be unit-tested with Node.
 */

const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");

const SCRYPT = { N: 1 << 15, r: 8, p: 1, keylen: 32 };
const MAX_FAILURES = 5;
const BASE_LOCK_MS = 5 * 60 * 1000;
const MAX_LOCK_MS = 24 * 60 * 60 * 1000;
const FAILURE_DELAY_MS = 600;

function isValidPinFormat(pin) {
  return typeof pin === "string" && /^\d{4}$/.test(pin);
}

function scryptAsync(pin, salt, params) {
  return new Promise((resolve, reject) => {
    crypto.scrypt(pin, salt, params.keylen, { N: params.N, r: params.r, p: params.p, maxmem: 128 * params.N * params.r * 2 }, (err, key) => {
      if (err) reject(err);
      else resolve(key);
    });
  });
}

/** Create the stored record for a PIN. */
async function hashPin(pin, salt = crypto.randomBytes(16)) {
  if (!isValidPinFormat(pin)) throw new Error("The debug PIN must be exactly 4 digits.");
  const key = await scryptAsync(pin, salt, SCRYPT);
  return {
    version: 1,
    algorithm: "scrypt",
    N: SCRYPT.N,
    r: SCRYPT.r,
    p: SCRYPT.p,
    keylen: SCRYPT.keylen,
    salt: salt.toString("base64"),
    hash: key.toString("base64"),
  };
}

function isValidRecord(record) {
  return Boolean(record) && record.version === 1 && record.algorithm === "scrypt" &&
    typeof record.salt === "string" && typeof record.hash === "string" &&
    Number.isInteger(record.N) && Number.isInteger(record.r) && Number.isInteger(record.p) && Number.isInteger(record.keylen);
}

async function verifyPin(pin, record) {
  if (!isValidPinFormat(pin) || !isValidRecord(record)) return false;
  const expected = Buffer.from(record.hash, "base64");
  const actual = await scryptAsync(pin, Buffer.from(record.salt, "base64"), record);
  return expected.length === actual.length && crypto.timingSafeEqual(expected, actual);
}

/** Load the PIN record from a JSON file; null if missing or invalid. */
function loadRecord(file) {
  try {
    const record = JSON.parse(fs.readFileSync(file, "utf8"));
    return isValidRecord(record) ? record : null;
  } catch {
    return null;
  }
}

class PinGuard {
  /**
   * @param {object} options
   * @param {object|null} options.record     hash record (null = debug disabled)
   * @param {string}      options.statePath  where failed attempts are saved
   * @param {Function}    [options.now]      clock (for tests)
   * @param {number}      [options.failureDelayMs]
   */
  constructor({ record, statePath, now = () => Date.now(), failureDelayMs = FAILURE_DELAY_MS }) {
    this.record = isValidRecord(record) ? record : null;
    this.statePath = statePath;
    this.now = now;
    this.failureDelayMs = failureDelayMs;
    this.busy = false;
    this.state = this.readState();
  }

  get configured() {
    return this.record !== null;
  }

  readState() {
    try {
      const s = JSON.parse(fs.readFileSync(this.statePath, "utf8"));
      return {
        failures: Number.isInteger(s.failures) ? s.failures : 0,
        lockouts: Number.isInteger(s.lockouts) ? s.lockouts : 0,
        lockedUntil: Number.isFinite(s.lockedUntil) ? s.lockedUntil : 0,
      };
    } catch {
      return { failures: 0, lockouts: 0, lockedUntil: 0 };
    }
  }

  saveState() {
    try {
      fs.mkdirSync(path.dirname(this.statePath), { recursive: true });
      fs.writeFileSync(this.statePath, JSON.stringify(this.state));
    } catch {
      // If the state cannot be saved, lockout still applies for this run.
    }
  }

  status() {
    const lockedFor = Math.max(0, this.state.lockedUntil - this.now());
    return {
      configured: this.configured,
      locked: lockedFor > 0,
      lockedForMs: lockedFor,
      attemptsLeft: MAX_FAILURES - this.state.failures,
    };
  }

  /**
   * Check a PIN. Resolves { ok, status, reason } where reason is one of
   * 'not_configured', 'locked', 'format', 'busy', 'wrong'.
   */
  async attempt(pin) {
    if (!this.configured) return { ok: false, reason: "not_configured", status: this.status() };
    if (this.status().locked) return { ok: false, reason: "locked", status: this.status() };
    if (!isValidPinFormat(pin)) return { ok: false, reason: "format", status: this.status() };
    if (this.busy) return { ok: false, reason: "busy", status: this.status() };

    this.busy = true;
    try {
      const ok = await verifyPin(pin, this.record);
      if (ok) {
        this.state = { failures: 0, lockouts: 0, lockedUntil: 0 };
        this.saveState();
        return { ok: true, status: this.status() };
      }
      this.state.failures += 1;
      if (this.state.failures >= MAX_FAILURES) {
        this.state.lockouts += 1;
        this.state.failures = 0;
        this.state.lockedUntil = this.now() + Math.min(MAX_LOCK_MS, BASE_LOCK_MS * 2 ** (this.state.lockouts - 1));
      }
      this.saveState();
      if (this.failureDelayMs > 0) await new Promise((r) => setTimeout(r, this.failureDelayMs));
      return { ok: false, reason: this.status().locked ? "locked" : "wrong", status: this.status() };
    } finally {
      this.busy = false;
    }
  }
}

module.exports = { PinGuard, hashPin, verifyPin, loadRecord, isValidPinFormat, MAX_FAILURES, BASE_LOCK_MS, MAX_LOCK_MS };
