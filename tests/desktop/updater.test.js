"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { EventEmitter } = require("node:events");
const { createUpdater, friendlyError, FIRST_CHECK_DELAY_MS, CHECK_INTERVAL_MS } = require("../../desktop/updater.js");

function setup({ enabled = true, response = 1 } = {}) {
  const autoUpdater = new EventEmitter();
  autoUpdater.checks = 0;
  autoUpdater.installs = [];
  autoUpdater.checkForUpdates = async () => { autoUpdater.checks++; };
  autoUpdater.quitAndInstall = (...args) => autoUpdater.installs.push(args);
  const messages = [];
  const statuses = [];
  const events = [];
  const timers = { timeouts: [], intervals: [],
    setTimeout(fn, ms) { this.timeouts.push({ fn, ms }); return this.timeouts.length; },
    setInterval(fn, ms) { this.intervals.push({ fn, ms }); return this.intervals.length; },
    clearTimeout() {}, clearInterval() {} };
  let installed = 0;
  const updater = createUpdater({
    autoUpdater: enabled ? autoUpdater : null,
    logger: { event: (...a) => events.push(a) },
    showMessage: async (o) => { messages.push(o); return { response: typeof response === "function" ? response(o) : response }; },
    currentVersion: "1.0.1",
    enabled,
    onStatus: (s) => statuses.push(s),
    beforeInstall: () => { installed++; },
    timers,
  });
  return { updater, autoUpdater, messages, statuses, events, timers, get installed() { return installed; } };
}

const tick = () => new Promise((r) => setImmediate(r));

test("configures electron-updater for safe background downloads", () => {
  const { autoUpdater } = setup();
  assert.equal(autoUpdater.autoDownload, true);
  assert.equal(autoUpdater.autoInstallOnAppQuit, true);
  assert.equal(autoUpdater.allowPrerelease, false);
  assert.equal(autoUpdater.allowDowngrade, false);
});

test("start schedules a first check and a periodic check", () => {
  const { updater, timers, autoUpdater } = setup();
  updater.start();
  assert.equal(timers.timeouts[0].ms, FIRST_CHECK_DELAY_MS);
  assert.equal(timers.intervals[0].ms, CHECK_INTERVAL_MS);
  timers.timeouts[0].fn();
  assert.equal(autoUpdater.checks, 1);
});

test("disabled updater never checks and explains a manual check", async () => {
  const { updater, timers, messages } = setup({ enabled: false });
  updater.start();
  assert.equal(timers.timeouts.length, 0);
  assert.equal(updater.getStatus().state, "disabled");
  await updater.check({ manual: true });
  assert.match(messages[0].message, /not available/);
});

test("download flow reports status and asks to restart once", async () => {
  const { updater, autoUpdater, messages, statuses } = setup({ response: 1 });
  autoUpdater.emit("checking-for-update");
  autoUpdater.emit("update-available", { version: "1.1.0" });
  autoUpdater.emit("download-progress", { percent: 42.4 });
  autoUpdater.emit("download-progress", { percent: 42.4 });
  autoUpdater.emit("update-downloaded", { version: "1.1.0" });
  await tick();
  assert.deepEqual(statuses.map((s) => s.state), ["checking", "downloading", "downloading", "ready"]);
  assert.equal(statuses[2].percent, 42);
  assert.equal(updater.getStatus().version, "1.1.0");
  assert.equal(messages.length, 1);
  assert.match(messages[0].message, /1\.1\.0/);
  assert.equal(autoUpdater.installs.length, 0, "Later does not install");
  autoUpdater.emit("update-downloaded", { version: "1.1.0" });
  await tick();
  assert.equal(messages.length, 1, "not asked twice for the same version");
});

test("Restart now quits and installs", async () => {
  const s = setup({ response: 0 });
  s.autoUpdater.emit("update-downloaded", { version: "1.1.0" });
  await tick();
  assert.deepEqual(s.autoUpdater.installs, [[false, true]]);
  assert.equal(s.installed, 1);
});

test("installNow only works when an update is ready", () => {
  const s = setup();
  assert.equal(s.updater.installNow(), false);
  assert.equal(s.autoUpdater.installs.length, 0);
});

test("manual check reports up to date and errors; automatic checks stay quiet", async () => {
  const s = setup();
  await s.updater.check();
  s.autoUpdater.emit("update-not-available", {});
  await tick();
  assert.equal(s.messages.length, 0);

  await s.updater.check({ manual: true });
  s.autoUpdater.emit("update-not-available", {});
  await tick();
  assert.match(s.messages[0].message, /latest version/);

  await s.updater.check({ manual: true });
  s.autoUpdater.emit("error", new Error("getaddrinfo ENOTFOUND github.com"));
  await tick();
  assert.match(s.messages[1].detail, /No connection/);
  assert.equal(s.updater.getStatus().state, "error");
});

test("manual check while ready shows the restart prompt again", async () => {
  const s = setup({ response: 1 });
  s.autoUpdater.emit("update-downloaded", { version: "2.0.0" });
  await tick();
  await s.updater.check({ manual: true });
  await tick();
  assert.equal(s.messages.length, 2);
  assert.equal(s.autoUpdater.checks, 0);
});

test("friendlyError maps common failures", () => {
  assert.match(friendlyError("net::ERR_INTERNET_DISCONNECTED"), /No connection/);
  assert.match(friendlyError("HttpError: 404 latest.yml"), /No published update/);
  assert.match(friendlyError("sha512 checksum mismatch"), /damaged/);
  assert.match(friendlyError("New version is not signed by the application owner: publisherName"), /signature/);
  assert.match(friendlyError("weird"), /Something went wrong/);
});
