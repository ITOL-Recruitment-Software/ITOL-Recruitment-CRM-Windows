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
const trayListeners = new Set();
ipcRenderer.on("itol:tray-action", (_event, action) => {
  for (const callback of trayListeners) {
    try {
      callback(action);
    } catch {
      // a page error must not break the other listeners
    }
  }
});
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
  /** Tray icon: the Alerts bell's unread count and latest alerts; actions chosen in the tray or pop-up come back. */
  tray: {
    update: (state) => ipcRenderer.send("itol:tray-update", {
      unread: Number(state?.unread) || 0,
      items: Array.isArray(state?.items) ? state.items.slice(0, 5).map((a) => ({
        id: Number(a?.id) || 0,
        title: String(a?.title ?? ""),
        body: String(a?.body ?? ""),
        url: String(a?.url ?? ""),
        meta: String(a?.meta ?? ""),
        unread: Boolean(a?.unread),
      })) : [],
    }),
    /** callback({op: "read"|"refresh", id}); returns a function that stops listening. */
    onAction: (callback) => {
      if (typeof callback !== "function") return () => {};
      trayListeners.add(callback);
      return () => trayListeners.delete(callback);
    },
  },
  /** New alerts for the pop-up with Open, Snooze 1 hour and Mark as read. */
  alerts: {
    show: (items, opts) => ipcRenderer.invoke("itol:alerts-show", Array.isArray(items) ? items.slice(0, 10).map((a) => ({
      id: Number(a?.id) || 0,
      title: String(a?.title ?? ""),
      body: String(a?.body ?? ""),
      url: String(a?.url ?? ""),
      meta: String(a?.meta ?? ""),
      unread: true,
    })) : [], { theme: String(opts?.theme ?? "") }),
  },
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
