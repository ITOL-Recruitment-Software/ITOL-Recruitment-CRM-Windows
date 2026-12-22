/**
 * Preload for the main CRM window: a small, fixed API on window.itolDesktop.
 *
 * The CRM pages feature-detect it (`if (window.itolDesktop) ...`) to:
 *   - show Windows notifications for new CRM notifications;
 *   - show the app version and update status, and restart to update.
 *
 * Only plain values cross the bridge, and the main process checks that every
 * call comes from the CRM's own address (desktop/main.js).
 */
"use strict";

const { contextBridge, ipcRenderer } = require("electron");

const listeners = new Set();
ipcRenderer.on("itol:update-status", (_event, status) => {
  for (const callback of listeners) {
    try {
      callback(status);
    } catch {
      // a page error must not break the other listeners
    }
  }
});

contextBridge.exposeInMainWorld("itolDesktop", {
  isDesktop: true,
  /** Show a Windows notification; clicking it opens `url` (a CRM link) in the app. */
  notify: (title, body, url) => ipcRenderer.invoke("itol:notify", {
    title: String(title ?? ""),
    body: String(body ?? ""),
    url: String(url ?? ""),
  }),
  appInfo: () => ipcRenderer.invoke("itol:app-info"),
  update: {
    status: () => ipcRenderer.invoke("itol:update-status"),
    check: () => ipcRenderer.invoke("itol:update-check"),
    install: () => ipcRenderer.invoke("itol:update-install"),
    /** Listen for status changes; returns a function that stops listening. */
    onStatus: (callback) => {
      if (typeof callback !== "function") return () => {};
      listeners.add(callback);
      return () => listeners.delete(callback);
    },
  },
});
