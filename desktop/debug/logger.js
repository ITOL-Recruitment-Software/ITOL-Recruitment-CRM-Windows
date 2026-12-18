"use strict";

/**
 * Diagnostic logger for the desktop app.
 *
 * Keeps recent entries in memory for the developer debug window and writes
 * events, warnings and errors to a small rotating log file in the app's
 * user-data folder (logs/itol-crm.log), so problems can be investigated after
 * they happen.
 *
 * Privacy: request and response bodies, cookies and headers are never
 * recorded. Query-string values with sensitive names (tokens, passwords,
 * keys, codes) are masked before anything is stored.
 *
 * No Electron imports, so it can be unit-tested with Node.
 */

const fs = require("node:fs");
const path = require("node:path");

const SENSITIVE_PARAM = /(token|csrf|pass|pwd|secret|key|auth|session|sid|code|otp|pin)/i;
const LEVELS = ["debug", "info", "warning", "error"];

/** Remove sensitive query values and fragments from a URL for logging. */
function sanitizeUrl(raw) {
  if (typeof raw !== "string" || raw === "") return "";
  let url;
  try {
    url = new URL(raw);
  } catch {
    return raw.slice(0, 300);
  }
  if (url.protocol === "data:") return "data:…";
  url.username = "";
  url.password = "";
  url.hash = "";
  for (const [name, value] of Array.from(url.searchParams.entries())) {
    url.searchParams.set(name, SENSITIVE_PARAM.test(name) ? "***" : value.slice(0, 80));
  }
  return url.toString().slice(0, 500);
}

/** Mask email addresses in free text (console messages, error text). */
function maskText(text) {
  return String(text ?? "")
    .replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, "[email]")
    .slice(0, 2000);
}

function normaliseLevel(level) {
  if (typeof level === "number") return LEVELS[Math.max(0, Math.min(3, level))];
  const l = String(level || "info").toLowerCase();
  if (l === "warn") return "warning";
  if (l === "verbose" || l === "log") return "info";
  return LEVELS.includes(l) ? l : "info";
}

class RingBuffer {
  constructor(size) {
    this.size = size;
    this.items = [];
  }
  push(item) {
    this.items.push(item);
    if (this.items.length > this.size) this.items.splice(0, this.items.length - this.size);
  }
  list() {
    return this.items.slice();
  }
  clear() {
    this.items = [];
  }
}

class DiagnosticLogger {
  /**
   * @param {object} options
   * @param {string} options.dir        folder for log files (created if needed)
   * @param {number} [options.maxBytes] rotate when the file reaches this size
   * @param {number} [options.keep]     rotated files to keep
   */
  constructor({ dir, maxBytes = 1024 * 1024, keep = 3 } = {}) {
    this.dir = dir;
    this.file = dir ? path.join(dir, "itol-crm.log") : null;
    this.maxBytes = maxBytes;
    this.keep = keep;
    this.seq = 0;
    this.events = new RingBuffer(1000);
    this.console = new RingBuffer(1000);
    this.network = new RingBuffer(600);
    this.listeners = new Set();
    this.counters = { events: 0, consoleErrors: 0, networkErrors: 0 };
  }

  /** Subscribe to new entries: fn({ kind: 'event'|'console'|'network', entry }). Returns an unsubscribe function. */
  subscribe(fn) {
    this.listeners.add(fn);
    return () => this.listeners.delete(fn);
  }

  emit(kind, entry) {
    for (const fn of this.listeners) {
      try {
        fn({ kind, entry });
      } catch {
        // a failing listener must never break logging
      }
    }
  }

  nextId() {
    this.seq += 1;
    return this.seq;
  }

  /** App/main-process event (load, crash, navigation blocked, ...). */
  event(level, source, message, data) {
    const entry = {
      id: this.nextId(),
      time: new Date().toISOString(),
      level: normaliseLevel(level),
      source: String(source || "app"),
      message: maskText(message),
      data: data === undefined ? undefined : safeData(data),
    };
    this.events.push(entry);
    this.counters.events += 1;
    this.writeFile(entry);
    this.emit("event", entry);
    return entry;
  }

  /** Console message from a CRM page. */
  consoleMessage({ level, message, source, line, url }) {
    const entry = {
      id: this.nextId(),
      time: new Date().toISOString(),
      level: normaliseLevel(level),
      message: maskText(message),
      source: sanitizeUrl(source || ""),
      line: Number.isFinite(line) ? line : null,
      page: sanitizeUrl(url || ""),
    };
    this.console.push(entry);
    if (entry.level === "error") {
      this.counters.consoleErrors += 1;
      this.writeFile({ ...entry, source: "console", message: `${entry.message} (${entry.source}:${entry.line ?? "?"})` });
    }
    this.emit("console", entry);
    return entry;
  }

  /** Completed or failed network request made by a CRM page. */
  request({ method, url, resourceType, status, fromCache, ms, error, ip }) {
    const failed = Boolean(error) || (Number(status) >= 400);
    const entry = {
      id: this.nextId(),
      time: new Date().toISOString(),
      method: String(method || "GET"),
      url: sanitizeUrl(url),
      type: String(resourceType || "other"),
      status: Number.isFinite(status) ? status : null,
      fromCache: Boolean(fromCache),
      ms: Number.isFinite(ms) ? Math.round(ms) : null,
      error: error ? String(error) : null,
      ip: ip || null,
      failed,
    };
    this.network.push(entry);
    if (failed) {
      this.counters.networkErrors += 1;
      this.writeFile({
        time: entry.time,
        level: Number(status) >= 500 || error ? "error" : "warning",
        source: "network",
        message: `${entry.method} ${entry.url} -> ${entry.error || entry.status}`,
      });
    }
    this.emit("network", entry);
    return entry;
  }

  snapshot() {
    return {
      events: this.events.list(),
      console: this.console.list(),
      network: this.network.list(),
      counters: { ...this.counters },
      logFile: this.file,
    };
  }

  clear(kind) {
    if (kind === "events" || kind === "all") this.events.clear();
    if (kind === "console" || kind === "all") this.console.clear();
    if (kind === "network" || kind === "all") this.network.clear();
  }

  /** Last part of the log file on disk (survives restarts). */
  readFileTail(maxBytes = 200 * 1024) {
    if (!this.file) return "";
    try {
      const stat = fs.statSync(this.file);
      const start = Math.max(0, stat.size - maxBytes);
      const fd = fs.openSync(this.file, "r");
      try {
        const buf = Buffer.alloc(stat.size - start);
        fs.readSync(fd, buf, 0, buf.length, start);
        return buf.toString("utf8");
      } finally {
        fs.closeSync(fd);
      }
    } catch {
      return "";
    }
  }

  writeFile(entry) {
    if (!this.file) return;
    try {
      fs.mkdirSync(this.dir, { recursive: true });
      this.rotateIfNeeded();
      const line = `${entry.time} [${String(entry.level || "info").toUpperCase()}] ${entry.source || "app"}: ${entry.message}` +
        (entry.data !== undefined ? ` ${JSON.stringify(entry.data)}` : "") + "\n";
      fs.appendFileSync(this.file, line, "utf8");
    } catch {
      // Logging must never crash the app (disk full, permissions, ...).
    }
  }

  rotateIfNeeded() {
    let size = 0;
    try {
      size = fs.statSync(this.file).size;
    } catch {
      return;
    }
    if (size < this.maxBytes) return;
    for (let i = this.keep - 1; i >= 1; i -= 1) {
      const from = `${this.file}.${i}`;
      if (fs.existsSync(from)) fs.renameSync(from, `${this.file}.${i + 1}`);
    }
    fs.renameSync(this.file, `${this.file}.1`);
    const oldest = `${this.file}.${this.keep + 1}`;
    if (fs.existsSync(oldest)) fs.unlinkSync(oldest);
  }
}

/** Make data JSON-safe, short and free of URLs with secrets. */
function safeData(data) {
  try {
    return JSON.parse(JSON.stringify(data, (key, value) => {
      if (typeof value === "string") {
        if (/^https?:\/\//i.test(value)) return sanitizeUrl(value);
        return maskText(value).slice(0, 500);
      }
      return value;
    }));
  } catch {
    return String(data).slice(0, 500);
  }
}

module.exports = { DiagnosticLogger, sanitizeUrl, maskText, normaliseLevel };
