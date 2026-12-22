"use strict";

/**
 * Bridge for the app's own tool pages (Word reader, Paint) only.
 * Exposes window.itolTools; the pages never get Node or file paths.
 */
const { contextBridge, ipcRenderer } = require("electron");

const token = (t) => (typeof t === "string" && /^[0-9a-f]{32}$/.test(t) ? t : "");

contextBridge.exposeInMainWorld("itolTools", {
  docInfo: (t) => ipcRenderer.invoke("itol-tools:doc-info", token(t)),
  theme: () => ipcRenderer.invoke("itol-tools:theme"),
  onTheme: (cb) => { if (typeof cb === "function") ipcRenderer.on("itol-tools:theme-changed", (_e, t) => cb(t)); },
  openInWord: (t) => ipcRenderer.invoke("itol-tools:open-in-word", token(t)),
  saveCopy: (t) => ipcRenderer.invoke("itol-tools:save-copy", token(t)),
  openDocument: () => ipcRenderer.invoke("itol-tools:open-document"),
  find: (text, forward) => ipcRenderer.send("itol-tools:find", String(text || "").slice(0, 200), forward !== false),
  stopFind: () => ipcRenderer.send("itol-tools:stop-find"),
  onFound: (cb) => { if (typeof cb === "function") ipcRenderer.on("itol-tools:found", (_e, r) => cb(r)); },
  paintImage: () => ipcRenderer.invoke("itol-tools:paint-image"),
  saveImage: (dataUrl) => ipcRenderer.invoke("itol-tools:save-image", String(dataUrl || "")),
  copyImage: (dataUrl) => ipcRenderer.invoke("itol-tools:copy-image", String(dataUrl || "")),
  pasteImage: () => ipcRenderer.invoke("itol-tools:paste-image"),
});
