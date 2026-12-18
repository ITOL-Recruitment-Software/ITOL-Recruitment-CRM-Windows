const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { DiagnosticLogger, sanitizeUrl, maskText } = require("../../desktop/debug/logger.js");

test("sanitizeUrl masks sensitive query values and drops credentials and fragments", () => {
  const out = sanitizeUrl("https://user:pw@crm.example.com/pages/contact_preview.php?id=1001&csrf_token=abc&password=x&api_key=k#top");
  assert.equal(out, "https://crm.example.com/pages/contact_preview.php?id=1001&csrf_token=***&password=***&api_key=***");
  assert.equal(sanitizeUrl("data:image/png;base64,AAAA"), "data:…");
  assert.equal(sanitizeUrl(""), "");
});

test("maskText hides email addresses", () => {
  assert.equal(maskText("Failed for jane.doe@mail.co.uk today"), "Failed for [email] today");
});

test("keeps entries in memory, notifies subscribers and writes errors to the log file", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "itol-log-"));
  const log = new DiagnosticLogger({ dir });
  const seen = [];
  log.subscribe((e) => seen.push(e.kind));
  log.event("info", "app", "Started");
  log.consoleMessage({ level: "error", message: "Uncaught TypeError: x is undefined", source: "https://crm/x.js?token=1", line: 3, url: "https://crm/pages/a.php" });
  log.consoleMessage({ level: "info", message: "hello" });
  log.request({ method: "GET", url: "https://crm/api/x.php", status: 500, ms: 120 });
  log.request({ method: "GET", url: "https://crm/ok.css", status: 200, ms: 5 });
  const snap = log.snapshot();
  assert.equal(snap.events.length, 1);
  assert.equal(snap.console.length, 2);
  assert.equal(snap.network.length, 2);
  assert.equal(snap.counters.consoleErrors, 1);
  assert.equal(snap.counters.networkErrors, 1);
  assert.deepEqual(seen, ["event", "console", "console", "network", "network"]);
  const file = fs.readFileSync(path.join(dir, "itol-crm.log"), "utf8");
  assert.match(file, /\[INFO\] app: Started/);
  assert.match(file, /\[ERROR\] console: Uncaught TypeError/);
  assert.match(file, /\[ERROR\] network: GET https:\/\/crm\/api\/x\.php -> 500/);
  assert.doesNotMatch(file, /hello|ok\.css/, "info console and successful requests are not written to disk");
  assert.match(log.readFileTail(), /Started/);
});

test("rotates the log file and keeps a fixed number of old files", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "itol-log-"));
  const log = new DiagnosticLogger({ dir, maxBytes: 200, keep: 2 });
  for (let i = 0; i < 40; i += 1) log.event("info", "app", "line " + i + " " + "x".repeat(40));
  const files = fs.readdirSync(dir).sort();
  assert.deepEqual(files, ["itol-crm.log", "itol-crm.log.1", "itol-crm.log.2"]);
});

test("memory buffers are capped", () => {
  const log = new DiagnosticLogger({});
  for (let i = 0; i < 1500; i += 1) log.event("info", "app", "e" + i);
  assert.equal(log.snapshot().events.length, 1000);
  assert.equal(log.snapshot().events.at(-1).message, "e1499");
});
