"use strict";

/**
 * Preload for the developer debug window (sandboxed, context-isolated).
 * Exposes only the itolDebug API; every call is checked again in the main
 * process (PIN unlocked, sender is the debug window).
 */
const { contextBridge, ipcRenderer } = require("electron");

const call = (name, ...args) => ipcRenderer.invoke(`itol-debug:${name}`, ...args);
const listen = (name, callback) => {
  const handler = (_event, payload) => callback(payload);
  ipcRenderer.on(`itol-debug:${name}`, handler);
  return () => ipcRenderer.removeListener(`itol-debug:${name}`, handler);
};

contextBridge.exposeInMainWorld("itolDebug", {
  status: () => call("status"),
  unlock: (pin) => call("unlock", String(pin)),
  lock: () => call("lock"),
  snapshot: () => call("snapshot"),
  logFile: () => call("logFile"),
  system: () => call("system"),
  page: () => call("page"),
  connectivity: () => call("connectivity"),
  server: () => call("server"),
  action: (name, arg) => call("action", String(name), arg === undefined ? null : arg),
  onEntries: (callback) => listen("entries", callback),
  onLocked: (callback) => listen("locked", callback),
});
