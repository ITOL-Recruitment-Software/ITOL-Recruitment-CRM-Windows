"use strict";

/**
 * Bridge for the custom title bar (desktop/titlebar.html) only.
 * The CRM pages use crm-preload.js instead and never see this.
 */
const { contextBridge, ipcRenderer } = require("electron");

const MENUS = new Set(["File", "View", "Window", "Help", "Documents", "Paint", "Settings"]);
const NAV = new Set(["back", "forward", "reload"]);
const clamp = (n) => (Number.isFinite(n) ? Math.max(0, Math.min(10000, Math.round(n))) : 0);

contextBridge.exposeInMainWorld("itolTitleBar", {
  openMenu: (name, x, y) => (MENUS.has(name) ? ipcRenderer.invoke("itol-tb:menu", name, clamp(x), clamp(y)) : Promise.resolve()),
  openThemeMenu: (x, y) => ipcRenderer.invoke("itol-tb:theme-menu", clamp(x), clamp(y)),
  nav: (action) => { if (NAV.has(action)) ipcRenderer.send("itol-tb:nav", action); },
  toggleMaximize: () => ipcRenderer.send("itol-tb:maximize"),
  ready: () => ipcRenderer.send("itol-tb:ready"),
  onState: (callback) => {
    if (typeof callback !== "function") return;
    ipcRenderer.on("itol-tb:state", (_event, state) => callback(state));
  },
});
