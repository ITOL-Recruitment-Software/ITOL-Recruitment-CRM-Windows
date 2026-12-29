"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const rec = require("../../desktop/recorder/recorder.js");

const CRM = "https://crm.itonlinelearning.com";
const dir = path.join(__dirname, "../../desktop/recorder");

test("send requests are checked before anything leaves the computer", () => {
  const video = new Uint8Array([0x1a, 0x45, 0xdf, 0xa3]).buffer;
  const ok = rec.checkSendRequest({ video, mime: "video/webm;codecs=vp9", duration: 12.4, description: "  Save button shows an error  ", includeLog: true });
  assert.equal(ok.ok, true);
  assert.equal(ok.value.mime, "video/webm");
  assert.equal(ok.value.duration, 12);
  assert.equal(ok.value.description, "Save button shows an error");
  assert.ok(Buffer.isBuffer(ok.value.video) && ok.value.video.length === 4);
  assert.equal(rec.checkSendRequest({ video, mime: "video/webm", description: "short" }).ok, false);
  assert.equal(rec.checkSendRequest({ video, mime: "video/webm", description: "x".repeat(4001) }).ok, false);
  assert.equal(rec.checkSendRequest({ video, mime: "text/html", description: "long enough text" }).ok, false);
  assert.equal(rec.checkSendRequest({ video: new ArrayBuffer(0), mime: "video/webm", description: "long enough text" }).ok, false);
  assert.equal(rec.checkSendRequest({ video: "not bytes", mime: "video/webm", description: "long enough text" }).ok, false);
  assert.equal(rec.checkSendRequest({ video: new ArrayBuffer(rec.MAX_VIDEO_BYTES + 1), mime: "video/webm", description: "long enough text" }).ok, false);
  assert.equal(rec.checkSendRequest(null).ok, false);
  assert.equal(rec.checkSendRequest({ video, mime: "video/webm", description: "long enough text", includeLog: false }).value.includeLog, false);
});

test("the ticket says what happened, where, and on which app", () => {
  assert.equal(rec.pagePath(`${CRM}/pages/contact_preview.php?id=5`, CRM), "/pages/contact_preview.php?id=5");
  assert.equal(rec.pagePath("https://evil.example/pages/x.php", CRM), "");
  assert.equal(rec.pagePath("not a url", CRM), "");
  const t = rec.buildTicket({ description: "Saving a note fails\nTwice today", pageUrl: "/pages/x.php", appVersion: "1.0.4", platform: "win32 10.0", duration: 75 });
  assert.equal(t.subject, "Recorded problem: Saving a note fails");
  assert.equal(t.category, "bug");
  assert.equal(t.page_url, "/pages/x.php");
  assert.match(t.message, /^Saving a note fails\nTwice today\n\n—\nSent with a screen recording \(1:15\) from the Windows app 1\.0\.4 \(win32 10\.0\)\.$/);
  const long = rec.buildTicket({ description: "a".repeat(200), pageUrl: "", appVersion: "1", platform: "x" });
  assert.ok(long.subject.length <= 150 && long.subject.endsWith("…"));
});

test("the log lists app events, page errors and failed requests, and stays small", () => {
  const snap = {
    events: [{ time: "T1", level: "info", source: "app", message: "Started\nline two" }],
    console: [{ time: "T2", level: "error", message: "Boom", url: "https://crm/x.js", line: 3 }, { time: "T3", level: "info", message: "chatty" }],
    network: [{ time: "T4", method: "GET", url: "https://crm/a", status: 500 }, { time: "T5", method: "GET", url: "https://crm/b", status: 200 }, { time: "T6", method: "GET", url: "https://crm/c", error: "net::ERR_FAILED" }],
  };
  const text = rec.formatLog(snap, { appVersion: "1.0.4", electronVersion: "45", platform: "win32", now: new Date("2026-12-29T10:00:00Z") });
  assert.match(text, /^ITOL Recruitment CRM for Windows 1\.0\.4 \(Electron 45, win32\)\nLog taken 2026-12-29T10:00:00\.000Z/);
  assert.match(text, /T1 INFO \[app\] Started line two/);
  assert.match(text, /T2 ERROR Boom \(https:\/\/crm\/x\.js:3\)/);
  assert.doesNotMatch(text, /chatty/);
  assert.match(text, /GET https:\/\/crm\/a → 500/);
  assert.doesNotMatch(text, /crm\/b/);
  assert.match(text, /crm\/c → net::ERR_FAILED/);
  const big = { events: Array.from({ length: 200 }, (_, i) => ({ time: `T${i}`, level: "info", source: "app", message: "x".repeat(499) })), console: Array.from({ length: 100 }, () => ({ level: "error", message: "y".repeat(499) })), network: [] };
  const cut = rec.formatLog(big, { appVersion: "1", electronVersion: "45", platform: "x" });
  assert.ok(Buffer.byteLength(cut) <= rec.MAX_LOG_BYTES);
  assert.match(cut, /^ITOL Recruitment CRM for Windows/);
  assert.equal(rec.formatLog(null, {}).includes("== App events =="), true);
});

test("pieces cover the whole file and stay under the server's upload limit", () => {
  assert.deepEqual(rec.chunkOffsets(0), []);
  assert.deepEqual(rec.chunkOffsets(10, 4), [0, 4, 8]);
  assert.equal(rec.chunkOffsets(rec.CHUNK_BYTES * 2 + 1).length, 3);
  assert.ok(rec.CHUNK_BYTES < 2 * 1024 * 1024);
});

test("errors are explained in plain words", () => {
  assert.match(rec.uploadError(401), /Sign in to the CRM again/);
  assert.match(rec.uploadError(404), /can't take recordings yet/);
  assert.equal(rec.uploadError(422, { message: "That file is not a video." }), "That file is not a video.");
  assert.match(rec.uploadError(0), /error network/);
});

test("sending makes the ticket, then uploads the video and log in order", async () => {
  const calls = [];
  const files = {};
  let nextAttachment = 10;
  const fakeFetch = async (url, init) => {
    assert.equal(init.credentials, "include");
    const reply = (status, body) => ({ ok: status < 400, status, json: async () => body });
    if (url.endsWith("/actions/support_token.php")) {
      calls.push("token");
      return reply(200, { success: true, csrf_token: "tok" });
    }
    assert.equal(url, `${CRM}/actions/process_support.php`);
    const form = init.body;
    assert.equal(form.get("csrf_token"), "tok");
    const action = form.get("action");
    calls.push(action);
    if (action === "create") return reply(201, { success: true, ticket_id: 42 });
    if (action === "attach_start") {
      const id = nextAttachment++;
      files[id] = { mime: form.get("mime"), size: Number(form.get("size")), name: form.get("file_name"), got: [] };
      return reply(201, { success: true, attachment_id: id });
    }
    if (action === "attach_chunk") {
      const f = files[form.get("attachment_id")];
      const piece = Buffer.from(await form.get("chunk").arrayBuffer());
      assert.equal(Number(form.get("offset")), f.got.reduce((n, b) => n + b.length, 0));
      f.got.push(piece);
      return reply(200, { success: true });
    }
    if (action === "attach_finish") return reply(200, { success: true });
    return reply(400, { success: false });
  };
  const video = Buffer.alloc(rec.CHUNK_BYTES + 100, 7);
  const progress = [];
  const out = await rec.sendToSupport({ fetch: fakeFetch, crmOrigin: CRM, ticket: { subject: "s", category: "bug", priority: "normal", message: "m", page_url: "" }, video, mime: "video/webm", duration: 9, log: "log text", onProgress: (p) => progress.push(p.stage) });
  assert.deepEqual(out, { ticketId: 42 });
  assert.deepEqual(calls, ["token", "create", "attach_start", "attach_chunk", "attach_chunk", "attach_finish", "attach_start", "attach_chunk", "attach_finish"]);
  assert.equal(files[10].mime, "video/webm");
  assert.match(files[10].name, /^Screen recording .*\.webm$/);
  assert.ok(Buffer.concat(files[10].got).equals(video));
  assert.equal(files[11].mime, "text/plain");
  assert.equal(Buffer.concat(files[11].got).toString(), "log text");
  assert.equal(progress[0], "ticket");
  assert.equal(progress.at(-1), "done");
});

test("a signed-out user or an older CRM gets a clear message", async () => {
  const status = (code) => async () => ({ ok: false, status: code, json: async () => { throw new Error("not json"); } });
  const args = { crmOrigin: CRM, ticket: {}, video: Buffer.from([1]), mime: "video/webm", duration: 1, log: "" };
  await assert.rejects(rec.sendToSupport({ ...args, fetch: status(401) }), /Sign in to the CRM again/);
  await assert.rejects(rec.sendToSupport({ ...args, fetch: status(404) }), /can't take recordings yet/);
  await assert.rejects(rec.sendToSupport({ ...args, fetch: async () => { throw new Error("offline"); } }), /couldn't be reached/);
});

test("the recorder window is locked down", () => {
  const html = fs.readFileSync(path.join(dir, "recorder.html"), "utf8");
  assert.match(html, /Content-Security-Policy" content="default-src 'none'; script-src 'self'; style-src 'self'; media-src blob:/);
  const ui = fs.readFileSync(path.join(dir, "recorder-ui.js"), "utf8");
  assert.doesNotMatch(ui, /innerHTML/);
  assert.match(ui, /audio: false/);
  assert.match(ui, /MAX_SECONDS = 120/);
  const main = fs.readFileSync(path.join(dir, "recorder.js"), "utf8");
  assert.match(main, /sandbox: true/);
  assert.match(main, /contextIsolation: true/);
  assert.match(main, /event\.sender === win\.webContents/);
  assert.match(main, /getMediaSourceId\(\)/);
  assert.match(main, /setContentProtection\(true\)/);
  const appMain = fs.readFileSync(path.join(__dirname, "../../desktop/main.js"), "utf8");
  assert.match(appMain, /label: "Record a problem…"/);
});
