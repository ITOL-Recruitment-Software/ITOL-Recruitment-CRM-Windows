"use strict";

/**
 * Preload for the alert pop-up (sandboxed, context-isolated). The page gets
 * the alerts to show, and can only send back an action on one of them by id:
 * the main process looks the alert up itself (desktop/alerts/alerts-window.js).
 */
const { contextBridge, ipcRenderer } = require("electron");

contextBridge.exposeInMainWorld("itolAlerts", {
  onShow: (callback) => {
    if (typeof callback !== "function") return;
    ipcRenderer.on("itol-alerts:show", (_event, payload) => callback(payload));
  },
  act: (op, id) => ipcRenderer.send("itol-alerts:act", String(op), Number(id)),
  size: (height) => ipcRenderer.send("itol-alerts:size", Number(height)),
  hover: (on) => ipcRenderer.send("itol-alerts:hover", Boolean(on)),
});
