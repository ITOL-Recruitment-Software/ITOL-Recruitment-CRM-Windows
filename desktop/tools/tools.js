"use strict";

/**
 * The app's own tools, opened from the title bar (Documents, Paint):
 *  - PDF reader  (PDF.js: search, thumbnails, zoom, print, notes/highlights/drawing saved into the PDF)
 *  - Word reader (docx-preview: pages, zoom, find, print, open in Word, save a copy)
 *  - Paint       (pen, highlighter, shapes, text, fill, eraser, undo; open/paste an image or the current CRM page)
 *
 * Every tool window loads only from itol-tools:// (protocol.js), has no Node
 * access, can't navigate anywhere else, and talks to this file through
 * tools-preload.js. Pages never see file paths: only tokens.
 */

const { app, BrowserWindow, dialog, shell, clipboard, nativeImage, ipcMain, protocol } = require("electron");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const { ORIGIN, createDocRegistry, docKind, handleScheme } = require("./protocol.js");

const TOOLS_DIR = __dirname;
const PDFJS_DIR = path.join(__dirname, "..", "vendor", "pdfjs");
const MAX_IMAGE_BYTES = 40 * 1024 * 1024; // data URLs from Paint
const DOC_FILTERS = [
  { name: "PDF and Word documents", extensions: ["pdf", "docx", "doc"] },
  { name: "PDF", extensions: ["pdf"] },
  { name: "Word", extensions: ["docx", "doc"] },
];

// Library files for the Word reader. Looked up by path (docx-preview's
// package "exports" hide its dist folder from require.resolve); the same
// relative path works from the source folder and inside the installed app.asar.
const NODE_MODULES = path.join(__dirname, "..", "..", "node_modules");
function vendorFiles() {
  const out = {};
  const add = (name, rel) => {
    const file = path.join(NODE_MODULES, rel);
    if (fs.existsSync(file)) out[name] = file; // missing: the Word reader says so
  };
  add("jszip.min.js", "jszip/dist/jszip.min.js");
  add("docx-preview.min.js", "docx-preview/dist/docx-preview.min.js");
  return out;
}

/** A safe file name for a download saved to the temp folder. */
function safeFileName(name) {
  const base = path.basename(String(name || "document")).replace(/[<>:"/\\|?*\x00-\x1f]/g, "_").slice(-120);
  return base || "document";
}

function createTools(opts) {
  const { logger, getTheme, getSettings, updateSettings, openExternalSafely, appIcon, getCrmContents, getMainWindow, isCrmUrl } = opts;
  const docs = createDocRegistry();
  const windows = new Set(); // tool windows
  const paintImages = new WeakMap(); // webContents -> data URL waiting for Paint
  const pendingCrmFiles = new Set(); // CRM file URLs to open in a reader once downloaded
  const tempDir = path.join(app.getPath("temp"), "itol-crm-files");

  function registerProtocol() {
    handleScheme(protocol, { toolsDir: TOOLS_DIR, pdfjsDir: PDFJS_DIR, vendor: vendorFiles(), docs });
  }

  function isToolSender(event) {
    const wc = event.sender;
    if (![...windows].some((w) => !w.isDestroyed() && w.webContents === wc)) return false;
    const url = event.senderFrame?.url || wc.getURL();
    return url.startsWith(ORIGIN + "/tools/");
  }

  function lockDown(win) {
    const wc = win.webContents;
    wc.setWindowOpenHandler(({ url }) => {
      openExternalSafely(url); // links inside a PDF or Word file open in the browser
      return { action: "deny" };
    });
    const guard = (event, url) => {
      if (String(url).startsWith(ORIGIN + "/")) return;
      event.preventDefault();
      openExternalSafely(url);
    };
    wc.on("will-navigate", (event, legacyUrl) => guard(event, event.url ?? legacyUrl));
    wc.on("will-redirect", (event, legacyUrl) => guard(event, event.url ?? legacyUrl));
    wc.on("will-attach-webview", (event) => event.preventDefault());
    wc.session.setPermissionRequestHandler((contents, permission, callback) => {
      const ok = windows.has(BrowserWindow.fromWebContents(contents)) && ["clipboard-sanitized-write", "fullscreen"].includes(permission);
      callback(ok);
    });
  }

  function newToolWindow({ title, width = 1100, height = 820, preload = true }) {
    const theme = getTheme();
    const parent = getMainWindow();
    const bounds = parent && !parent.isDestroyed() ? parent.getBounds() : null;
    const win = new BrowserWindow({
      width,
      height,
      x: bounds ? bounds.x + 40 + (windows.size % 6) * 24 : undefined,
      y: bounds ? bounds.y + 40 + (windows.size % 6) * 24 : undefined,
      minWidth: 640,
      minHeight: 480,
      title,
      icon: appIcon,
      show: false,
      autoHideMenuBar: true,
      backgroundColor: theme.dark ? "#1f2430" : "#f3f5f8",
      webPreferences: {
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        webviewTag: false,
        spellcheck: false,
        preload: preload ? path.join(__dirname, "tools-preload.js") : undefined,
      },
    });
    windows.add(win);
    win.on("closed", () => windows.delete(win));
    win.setMenuBarVisibility(false);
    lockDown(win);
    // Find results (Word reader) go back to the page.
    win.webContents.on("found-in-page", (_e, result) => {
      win.webContents.send("itol-tools:found", { active: result.activeMatchOrdinal, total: result.matches });
    });
    win.once("ready-to-show", () => win.show());
    return win;
  }

  function showError(message, detail) {
    const parent = getMainWindow();
    const options = { type: "warning", title: "ITOL Recruitment CRM", message, detail, buttons: ["OK"] };
    return parent && !parent.isDestroyed() ? dialog.showMessageBox(parent, options) : dialog.showMessageBox(options);
  }

  /** Open a PDF or Word file from disk in the matching reader. */
  function openDocument(filePath, { fromCrm = false } = {}) {
    const kind = docKind(filePath);
    if (!kind) {
      showError("This file can't be opened here.", "The reader opens PDF (.pdf) and Word (.docx, .doc) files.");
      return null;
    }
    if (!fs.existsSync(filePath)) {
      showError("The file couldn't be found.", filePath);
      if (!fromCrm) updateSettings((s) => ({ ...s, recent: s.recent.filter((p) => p !== filePath) }));
      return null;
    }
    if (!fromCrm) updateSettings((s) => ({ ...s, recentAdd: filePath }));
    const token = docs.add(filePath, { fromCrm });
    const name = path.basename(filePath);
    logger.event("info", "tools", `Opened ${kind.toUpperCase()} in the reader${fromCrm ? " (from the CRM)" : ""}`);

    if (kind === "pdf") {
      const win = newToolWindow({ title: name, preload: false });
      // Show the file name, not the PDF's internal title.
      win.on("page-title-updated", (event) => { event.preventDefault(); win.setTitle(`${name} – PDF reader`); });
      const file = encodeURIComponent(`/doc/${token}`);
      // #locale keeps PDF.js on the English text bundled with the app.
      win.loadURL(`${ORIGIN}/pdfjs/web/viewer.html?file=${file}#locale=en-GB`);
      win.on("closed", () => docs.delete(token));
      return win;
    }
    const win = newToolWindow({ title: name });
    win.loadURL(`${ORIGIN}/tools/word.html?doc=${token}`);
    win.on("closed", () => docs.delete(token));
    return win;
  }

  async function pickDocument() {
    const parent = getMainWindow();
    const result = await dialog.showOpenDialog(parent && !parent.isDestroyed() ? parent : undefined, {
      title: "Open a PDF or Word document",
      properties: ["openFile", "multiSelections"],
      filters: DOC_FILTERS,
    });
    if (result.canceled) return;
    for (const p of result.filePaths.slice(0, 10)) openDocument(p);
  }

  function openPaint({ image = null, title = "Paint" } = {}) {
    const win = newToolWindow({ title, width: 1280, height: 860 });
    if (image) paintImages.set(win.webContents, image);
    win.loadURL(`${ORIGIN}/tools/paint.html`);
    return win;
  }

  /** Paint with a picture of the CRM page that's open now. */
  async function paintCurrentPage() {
    const wc = getCrmContents();
    if (!wc) return openPaint();
    try {
      const img = await wc.capturePage();
      return openPaint({ image: img.toDataURL(), title: "Paint – CRM page" });
    } catch (error) {
      logger.event("warning", "tools", `Couldn't capture the CRM page: ${error.message}`);
      return openPaint();
    }
  }

  async function pickImageForPaint() {
    const parent = getMainWindow();
    const result = await dialog.showOpenDialog(parent && !parent.isDestroyed() ? parent : undefined, {
      title: "Open a picture to draw on",
      properties: ["openFile"],
      filters: [{ name: "Pictures", extensions: ["png", "jpg", "jpeg", "gif", "bmp", "webp"] }],
    });
    if (result.canceled || !result.filePaths[0]) return;
    const img = nativeImage.createFromPath(result.filePaths[0]);
    if (img.isEmpty()) return showError("That picture couldn't be opened.");
    openPaint({ image: img.toDataURL(), title: `Paint – ${path.basename(result.filePaths[0])}` });
  }

  // ── CRM files: open PDF / Word links in the reader instead of a download ──
  function wantsReader(url) {
    if (!getSettings().openFilesInApp || !isCrmUrl(url)) return false;
    try { return docKind(new URL(url).pathname) !== ""; } catch { return false; }
  }

  /** Called from the CRM's window-open handler. True when the reader takes the file. */
  function openCrmFile(contents, url) {
    if (!wantsReader(url)) return false;
    pendingCrmFiles.add(url);
    contents.downloadURL(url);
    return true;
  }

  /** session "will-download": take over downloads started by openCrmFile. */
  function onDownload(item) {
    const url = item.getURL();
    if (!pendingCrmFiles.has(url)) return false;
    pendingCrmFiles.delete(url);
    fs.mkdirSync(tempDir, { recursive: true });
    const dest = path.join(tempDir, crypto.randomBytes(4).toString("hex") + "-" + safeFileName(item.getFilename()));
    item.setSavePath(dest);
    item.once("done", (_e, state) => {
      if (state === "completed") openDocument(dest, { fromCrm: true });
      else showError("The file couldn't be downloaded from the CRM.", `Download ${state}.`);
    });
    return true;
  }

  function cleanUp() {
    try { fs.rmSync(tempDir, { recursive: true, force: true }); } catch { /* in use */ }
  }

  // ── IPC from tool pages ──
  function dataUrlImage(dataUrl) {
    if (typeof dataUrl !== "string" || dataUrl.length > MAX_IMAGE_BYTES || !dataUrl.startsWith("data:image/png;base64,")) return null;
    const img = nativeImage.createFromDataURL(dataUrl);
    return img.isEmpty() ? null : img;
  }

  function setupIpc() {
    ipcMain.handle("itol-tools:doc-info", (event, token) => {
      if (!isToolSender(event)) return null;
      const doc = docs.get(token);
      return doc ? { name: doc.name, kind: doc.kind, fromCrm: Boolean(doc.fromCrm) } : null;
    });
    ipcMain.handle("itol-tools:theme", (event) => (isToolSender(event) ? getTheme() : null));
    ipcMain.handle("itol-tools:open-in-word", async (event, token) => {
      if (!isToolSender(event)) return false;
      const doc = docs.get(token);
      if (!doc || (doc.kind !== "docx" && doc.kind !== "doc")) return false;
      const err = await shell.openPath(doc.path);
      return err === "";
    });
    ipcMain.handle("itol-tools:save-copy", async (event, token) => {
      if (!isToolSender(event)) return false;
      const doc = docs.get(token);
      if (!doc) return false;
      const win = BrowserWindow.fromWebContents(event.sender);
      const name = doc.fromCrm ? doc.name.replace(/^[0-9a-f]{8}-/, "") : doc.name;
      const res = await dialog.showSaveDialog(win, { title: "Save a copy", defaultPath: path.join(app.getPath("documents"), name) });
      if (res.canceled || !res.filePath) return false;
      await fs.promises.copyFile(doc.path, res.filePath);
      return true;
    });
    ipcMain.handle("itol-tools:open-document", (event) => (isToolSender(event) ? pickDocument() : undefined));
    ipcMain.on("itol-tools:find", (event, text, forward) => {
      if (!isToolSender(event)) return;
      const q = String(text || "").slice(0, 200);
      if (q) event.sender.findInPage(q, { forward: forward !== false, findNext: true });
      else event.sender.stopFindInPage("clearSelection");
    });
    ipcMain.on("itol-tools:stop-find", (event) => {
      if (isToolSender(event)) event.sender.stopFindInPage("keepSelection");
    });
    ipcMain.handle("itol-tools:paint-image", (event) => {
      if (!isToolSender(event)) return null;
      const img = paintImages.get(event.sender) || null;
      paintImages.delete(event.sender);
      return img;
    });
    ipcMain.handle("itol-tools:save-image", async (event, dataUrl) => {
      if (!isToolSender(event)) return false;
      const img = dataUrlImage(dataUrl);
      if (!img) return false;
      const win = BrowserWindow.fromWebContents(event.sender);
      const stamp = new Date().toISOString().slice(0, 16).replace(/[-:T]/g, "");
      const res = await dialog.showSaveDialog(win, {
        title: "Save picture",
        defaultPath: path.join(app.getPath("pictures"), `Drawing ${stamp}.png`),
        filters: [{ name: "PNG picture", extensions: ["png"] }, { name: "JPEG picture", extensions: ["jpg", "jpeg"] }],
      });
      if (res.canceled || !res.filePath) return false;
      const jpg = /\.jpe?g$/i.test(res.filePath);
      await fs.promises.writeFile(res.filePath, jpg ? img.toJPEG(92) : img.toPNG());
      logger.event("info", "tools", "Saved a Paint picture");
      return true;
    });
    ipcMain.handle("itol-tools:copy-image", (event, dataUrl) => {
      if (!isToolSender(event)) return false;
      const img = dataUrlImage(dataUrl);
      if (!img) return false;
      clipboard.writeImage(img);
      return true;
    });
    ipcMain.handle("itol-tools:paste-image", (event) => {
      if (!isToolSender(event)) return null;
      const img = clipboard.readImage();
      return img.isEmpty() ? null : img.toDataURL();
    });
  }

  function broadcastTheme() {
    const t = getTheme();
    for (const w of windows) if (!w.isDestroyed()) w.webContents.send("itol-tools:theme-changed", t);
  }

  return {
    registerProtocol,
    setupIpc,
    openDocument,
    pickDocument,
    openPaint,
    paintCurrentPage,
    pickImageForPaint,
    openCrmFile,
    onDownload,
    cleanUp,
    broadcastTheme,
    wantsReader,
  };
}

module.exports = { createTools, safeFileName, DOC_FILTERS };
