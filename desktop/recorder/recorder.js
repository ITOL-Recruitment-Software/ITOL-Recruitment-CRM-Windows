"use strict";

/**
 * Help → Record a problem: record the CRM window for up to 2 minutes, let the
 * user watch it back and say what went wrong, then send it to support as a
 * new ticket with the recording and the app's recent log attached.
 *
 * - Only the CRM window is recorded (no other windows, no sound), and a
 *   "Recording" bar with a timer and Stop stays on top while it runs.
 * - Nothing leaves the computer until the user presses Send.
 * - The upload goes to the CRM's own support API with the user's CRM sign-in
 *   (actions/support_token.php, then actions/process_support.php create +
 *   attach_start / attach_chunk / attach_finish), in pieces.
 *
 * The pure helpers below are tested in tests/desktop/recorder.test.js.
 */

const path = require("node:path");

const MAX_SECONDS = 120;
const MAX_VIDEO_BYTES = 60 * 1024 * 1024;   // matches SA_MAX_BYTES on the server
const MAX_LOG_BYTES = 400 * 1024;            // server allows 512 KB
const CHUNK_BYTES = 1536 * 1024;             // below PHP's default 2 MB upload limit
const DESCRIPTION_MIN = 10;
const DESCRIPTION_MAX = 4000;
const VIDEO_TYPES = new Set(["video/webm", "video/mp4"]);

/** Check what the recorder window sends. Returns { ok, error, value }. */
function checkSendRequest(req) {
  if (!req || typeof req !== "object") return { ok: false, error: "Nothing to send." };
  const description = typeof req.description === "string" ? req.description.trim() : "";
  if (description.length < DESCRIPTION_MIN) {
    return { ok: false, error: `Say what went wrong in at least ${DESCRIPTION_MIN} characters.` };
  }
  if (description.length > DESCRIPTION_MAX) {
    return { ok: false, error: `Keep the description to ${DESCRIPTION_MAX} characters or fewer.` };
  }
  const mime = String(req.mime || "").split(";")[0].trim().toLowerCase();
  if (!VIDEO_TYPES.has(mime)) return { ok: false, error: "The recording is not a video." };
  const video = req.video;
  const size = video?.byteLength ?? 0;
  if (!(video instanceof ArrayBuffer || ArrayBuffer.isView(video)) || size === 0) {
    return { ok: false, error: "The recording is empty. Record again." };
  }
  if (size > MAX_VIDEO_BYTES) return { ok: false, error: "The recording is too large to send." };
  const duration = Math.max(0, Math.min(MAX_SECONDS + 5, Math.round(Number(req.duration) || 0)));
  return { ok: true, value: { description, mime, video: Buffer.from(ArrayBuffer.isView(video) ? video.buffer.slice(video.byteOffset, video.byteOffset + size) : video), duration, includeLog: req.includeLog !== false } };
}

/** Path and query of a CRM page (what the ticket shows as "From ..."), or "". */
function pagePath(url, crmOrigin) {
  try {
    const u = new URL(url);
    if (u.origin !== crmOrigin) return "";
    return (u.pathname + u.search).slice(0, 255);
  } catch {
    return "";
  }
}

/** The new ticket's fields. */
function buildTicket({ description, pageUrl, appVersion, platform, duration }) {
  const firstLine = description.split(/\r?\n/)[0].trim();
  const short = firstLine.length > 70 ? `${firstLine.slice(0, 69).trimEnd()}…` : firstLine;
  const len = duration ? ` (${Math.floor(duration / 60)}:${String(duration % 60).padStart(2, "0")})` : "";
  const footer = `\n\n—\nSent with a screen recording${len} from the Windows app ${appVersion} (${platform}).`;
  return {
    subject: `Recorded problem: ${short}`.slice(0, 150),
    category: "bug",
    priority: "normal",
    message: (description + footer).slice(0, 5000),
    page_url: pageUrl || "",
  };
}

/**
 * The app's recent log as text: app events, console warnings and errors, and
 * failed requests. The logger has already hidden personal data.
 */
function formatLog(snapshot, { appVersion, electronVersion, platform, now = new Date() } = {}) {
  const lines = [
    `ITOL Recruitment CRM for Windows ${appVersion} (Electron ${electronVersion}, ${platform})`,
    `Log taken ${now.toISOString()}`,
    "",
    "== App events ==",
  ];
  const one = (s) => String(s ?? "").replace(/[\r\n]+/g, " ").slice(0, 500);
  for (const e of (snapshot?.events || []).slice(-200)) {
    lines.push(`${e.time} ${String(e.level).toUpperCase()} [${one(e.source)}] ${one(e.message)}`);
  }
  lines.push("", "== Page warnings and errors ==");
  for (const c of (snapshot?.console || []).filter((x) => x.level === "error" || x.level === "warning").slice(-100)) {
    lines.push(`${c.time} ${String(c.level).toUpperCase()} ${one(c.message)} (${one(c.url || c.source)}${c.line ? `:${c.line}` : ""})`);
  }
  lines.push("", "== Failed requests ==");
  for (const n of (snapshot?.network || []).filter((x) => x.error || Number(x.status) >= 400).slice(-100)) {
    lines.push(`${n.time} ${one(n.method)} ${one(n.url)} → ${n.error ? one(n.error) : n.status}`);
  }
  let text = lines.join("\n") + "\n";
  while (Buffer.byteLength(text, "utf8") > MAX_LOG_BYTES) {
    // Keep the header and the newest lines.
    const cut = lines.splice(4, Math.max(1, Math.floor((lines.length - 4) / 4)));
    if (!cut.length) break;
    text = lines.join("\n") + "\n";
  }
  return text;
}

/** Start offsets of each piece of a file of `size` bytes. */
function chunkOffsets(size, chunk = CHUNK_BYTES) {
  const out = [];
  for (let at = 0; at < size; at += chunk) out.push(at);
  return out;
}

/** Friendly message for a failed request. */
function uploadError(status, body) {
  if (status === 401) return "Your CRM session has ended. Sign in to the CRM again, then press Send.";
  if (status === 404) return "This CRM can't take recordings yet. Ask an admin to update the CRM.";
  if (status === 413) return "The server refused a piece of the recording as too large. Ask an admin to check the upload limit.";
  if (body && typeof body.message === "string" && body.message) return body.message;
  return `The CRM didn't accept the recording (error ${status || "network"}). Try again in a moment.`;
}

/**
 * Send the recording: make the ticket, then upload the video and the log.
 * `fetch` is the CRM session's fetch (session.defaultSession.fetch), so the
 * user's sign-in cookie and the desktop key go with every request.
 * Returns { ticketId }. Throws Error(message for the user).
 */
async function sendToSupport({ fetch, crmOrigin, ticket, video, mime, duration, log, onProgress = () => {} }) {
  const call = async (url, init) => {
    let res;
    try {
      res = await fetch(url, { credentials: "include", cache: "no-store", redirect: "manual", ...init });
    } catch {
      throw new Error("The CRM couldn't be reached. Check your connection and try again.");
    }
    let body = null;
    try {
      body = await res.json();
    } catch {
      body = null;
    }
    if (!res.ok || !body || body.success === false) throw new Error(uploadError(res.status, body));
    return body;
  };
  const api = `${crmOrigin}/actions/process_support.php`;

  const tokenBody = await call(`${crmOrigin}/actions/support_token.php`, { method: "GET" });
  const token = String(tokenBody.csrf_token || "");
  const post = (fields, file) => {
    const form = new FormData();
    form.set("csrf_token", token);
    for (const [k, v] of Object.entries(fields)) form.set(k, String(v));
    if (file) form.set("chunk", new Blob([file]), "chunk");
    return call(api, { method: "POST", body: form, headers: { "X-Requested-With": "XMLHttpRequest" } });
  };

  const total = video.length + (log ? Buffer.byteLength(log, "utf8") : 0);
  let sent = 0;
  onProgress({ stage: "ticket", sent, total });
  const created = await post({ action: "create", ...ticket });
  const ticketId = Number(created.ticket_id);

  const upload = async (bytes, fileName, type, extra = {}) => {
    const start = await post({ action: "attach_start", ticket_id: ticketId, file_name: fileName, mime: type, size: bytes.length, ...extra });
    const id = Number(start.attachment_id);
    for (const at of chunkOffsets(bytes.length)) {
      const piece = bytes.subarray(at, Math.min(at + CHUNK_BYTES, bytes.length));
      await post({ action: "attach_chunk", attachment_id: id, offset: at }, piece);
      sent += piece.length;
      onProgress({ stage: "upload", sent, total });
    }
    await post({ action: "attach_finish", attachment_id: id });
  };

  const stamp = new Date().toISOString().slice(0, 16).replace("T", " ").replace(":", ".");
  await upload(video, `Screen recording ${stamp}.${mime === "video/mp4" ? "mp4" : "webm"}`, mime, { duration });
  if (log) {
    try {
      await upload(Buffer.from(log, "utf8"), `App log ${stamp}.txt`, "text/plain");
    } catch {
      // The recording is what matters; a missing log isn't worth failing for.
    }
  }
  onProgress({ stage: "done", sent: total, total });
  return { ticketId };
}

/**
 * Open the recorder window (one at a time).
 * deps: { BrowserWindow, ipcMain, desktopCapturer, session, parent, icon,
 *         crmOrigin, currentUrl(), appVersion, platform, logSnapshot(),
 *         fetch, openTicket(url), logger }
 */
function createRecorder(deps) {
  let win = null;
  let recording = false;
  const partition = "itol-recorder";

  const recSession = deps.session.fromPartition(partition, { cache: false });
  // Only the recorder page may capture, and only the CRM window.
  recSession.setPermissionRequestHandler((contents, permission, callback) => {
    callback(Boolean(win && contents === win.webContents && (permission === "media" || permission === "display-capture")));
  });
  recSession.setPermissionCheckHandler((contents, permission) => {
    return Boolean(win && contents === win.webContents && (permission === "media" || permission === "display-capture"));
  });
  recSession.setDisplayMediaRequestHandler(async (request, callback) => {
    try {
      if (!win || request.frame?.top !== win.webContents.mainFrame || !deps.parent() || deps.parent().isDestroyed()) {
        callback({});
        return;
      }
      const id = deps.parent().getMediaSourceId();
      const sources = await deps.desktopCapturer.getSources({ types: ["window"], thumbnailSize: { width: 0, height: 0 } });
      const source = sources.find((s) => s.id === id) || { id, name: "ITOL Recruitment CRM" };
      callback({ video: source });
    } catch (error) {
      deps.logger?.event("warning", "recorder", `Couldn't start the recording: ${error.message}`);
      callback({});
    }
  });
  recSession.webRequest.onBeforeRequest((details, callback) => {
    // The recorder page only loads its own files.
    callback({ cancel: !/^(file|blob|data|devtools):/.test(details.url) });
  });

  const fromRecorder = (event) => Boolean(win && !win.isDestroyed() && event.sender === win.webContents);

  deps.ipcMain.handle("itol-recorder:state", (event, state) => {
    if (!fromRecorder(event)) return false;
    recording = state === "recording";
    if (state === "review") {
      win.setAlwaysOnTop(false);
      win.setResizable(true);
      win.setBounds(reviewBounds(), true);
    }
    return true;
  });

  deps.ipcMain.handle("itol-recorder:send", async (event, req) => {
    if (!fromRecorder(event)) return { ok: false, error: "Not allowed." };
    const checked = checkSendRequest(req);
    if (!checked.ok) return checked;
    const v = checked.value;
    const ticket = buildTicket({
      description: v.description,
      pageUrl: pagePath(deps.currentUrl(), deps.crmOrigin),
      appVersion: deps.appVersion,
      platform: deps.platform,
      duration: v.duration,
    });
    const log = v.includeLog ? formatLog(deps.logSnapshot(), { appVersion: deps.appVersion, electronVersion: process.versions.electron, platform: deps.platform }) : "";
    try {
      const result = await sendToSupport({
        fetch: deps.fetch,
        crmOrigin: deps.crmOrigin,
        ticket,
        video: v.video,
        mime: v.mime,
        duration: v.duration,
        log,
        onProgress: (p) => { if (win && !win.isDestroyed()) win.webContents.send("itol-recorder:progress", p); },
      });
      deps.logger?.event("info", "recorder", `Recording sent as ticket #${result.ticketId}`);
      return { ok: true, ticketId: result.ticketId };
    } catch (error) {
      deps.logger?.event("warning", "recorder", `Recording not sent: ${error.message}`);
      return { ok: false, error: error.message };
    }
  });

  deps.ipcMain.handle("itol-recorder:open-ticket", (event, id) => {
    if (!fromRecorder(event)) return false;
    const n = Number(id);
    if (!Number.isInteger(n) || n <= 0) return false;
    deps.openTicket(`${deps.crmOrigin}/pages/support.php?ticket=${n}`);
    win.close();
    return true;
  });

  deps.ipcMain.handle("itol-recorder:close", (event) => {
    if (fromRecorder(event)) win.close();
    return true;
  });

  function barBounds() {
    const p = deps.parent();
    const b = p && !p.isDestroyed() ? p.getBounds() : { x: 100, y: 100, width: 1200 };
    const width = 440;
    return { x: Math.round(b.x + (b.width - width) / 2), y: b.y + 48, width, height: 132 };
  }

  function reviewBounds() {
    const p = deps.parent();
    const b = p && !p.isDestroyed() ? p.getBounds() : { x: 100, y: 100, width: 1200, height: 800 };
    const width = 680;
    const height = Math.min(660, Math.max(480, b.height - 80));
    return { x: Math.round(b.x + (b.width - width) / 2), y: Math.round(b.y + Math.max(20, (b.height - height) / 2)), width, height };
  }

  function open() {
    if (win && !win.isDestroyed()) {
      win.show();
      win.focus();
      return win;
    }
    win = new deps.BrowserWindow({
      ...barBounds(),
      title: "Record a problem",
      icon: deps.icon,
      parent: undefined,
      alwaysOnTop: true,
      resizable: false,
      minimizable: false,
      maximizable: false,
      fullscreenable: false,
      autoHideMenuBar: true,
      show: false,
      webPreferences: {
        partition,
        preload: path.join(__dirname, "recorder-preload.js"),
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        spellcheck: true,
      },
    });
    win.setMenu(null);
    win.setAlwaysOnTop(true, "floating");
    // The recording must never be shared with other windows or sites.
    win.setContentProtection(true);
    win.webContents.setWindowOpenHandler(() => ({ action: "deny" }));
    win.webContents.on("will-navigate", (e) => e.preventDefault());
    win.on("closed", () => {
      // Closing the window stops the recording and throws it away.
      win = null;
      recording = false;
    });
    win.once("ready-to-show", () => win?.show());
    win.loadFile(path.join(__dirname, "recorder.html"));
    return win;
  }

  return {
    open,
    get window() { return win; },
    get recording() { return recording; },
    destroy() { if (win && !win.isDestroyed()) win.destroy(); },
  };
}

module.exports = {
  MAX_SECONDS,
  MAX_VIDEO_BYTES,
  MAX_LOG_BYTES,
  CHUNK_BYTES,
  checkSendRequest,
  pagePath,
  buildTicket,
  formatLog,
  chunkOffsets,
  uploadError,
  sendToSupport,
  createRecorder,
};
