"use strict";

/**
 * The alert pop-up window: a small frameless window in the bottom-right
 * corner, above other windows, that doesn't take focus. Shows up to three new
 * CRM alerts with Open (student), Snooze 1 hour and Mark as read, and hides
 * itself after a while unless the mouse is over it.
 *
 * createAlertPopup({ BrowserWindow, screen, ipcMain, icon, onAction })
 *   .show(alerts)      add alerts (from desktop/tray.js sanitizePopupAlerts)
 *   .remove(ids)       drop alerts that were read elsewhere
 *   .get(id)           an alert being shown
 *   .destroy()
 * onAction(op, alert) is called for "open", "snooze" and "read"; "dismiss"
 * just closes that card.
 */

const path = require("node:path");
const { MAX_POPUP_ITEMS } = require("../tray.js");

const WIDTH = 404; // the CRM panel is 380 wide, plus room for its shadow
const MARGIN = 12;
const SHOW_MS = 12000;

function createAlertPopup({ BrowserWindow, screen, ipcMain, icon, onAction }) {
  let win = null;
  let ready = false;
  let alerts = [];
  let hideTimer = null;
  let hovering = false;
  let height = 160;
  let theme = "";

  function place() {
    if (!win || win.isDestroyed()) return;
    const area = screen.getPrimaryDisplay().workArea;
    const h = Math.max(60, Math.min(height, area.height - 2 * MARGIN));
    win.setBounds({ x: area.x + area.width - WIDTH - MARGIN, y: area.y + area.height - h - MARGIN, width: WIDTH, height: h });
  }

  function hide() {
    clearTimeout(hideTimer);
    alerts = [];
    if (win && !win.isDestroyed()) win.hide();
  }

  function startTimer() {
    clearTimeout(hideTimer);
    if (!hovering) hideTimer = setTimeout(hide, SHOW_MS);
  }

  function send() {
    if (!win || win.isDestroyed() || !ready) return;
    if (!alerts.length) {
      hide();
      return;
    }
    win.webContents.send("itol-alerts:show", { alerts, theme });
    place();
    if (!win.isVisible()) win.showInactive();
    startTimer();
  }

  function create() {
    win = new BrowserWindow({
      width: WIDTH,
      height,
      show: false,
      frame: false,
      resizable: false,
      movable: false,
      minimizable: false,
      maximizable: false,
      fullscreenable: false,
      skipTaskbar: true,
      alwaysOnTop: true,
      focusable: process.platform !== "linux", // Linux window managers may steal focus otherwise
      transparent: true,
      backgroundColor: "#00000000",
      hasShadow: false,
      icon,
      title: "ITOL CRM alerts",
      webPreferences: {
        preload: path.join(__dirname, "popup-preload.js"),
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        webviewTag: false,
        spellcheck: false,
        devTools: false,
      },
    });
    win.setAlwaysOnTop(true, "pop-up-menu");
    win.setMenu(null);
    win.webContents.once("did-finish-load", () => {
      ready = true;
      send();
    });
    win.on("closed", () => {
      win = null;
      ready = false;
    });
    win.loadFile(path.join(__dirname, "popup.html")).catch(() => {});
  }

  const fromPopup = (event) => Boolean(win && !win.isDestroyed() && event.sender === win.webContents);

  ipcMain.on("itol-alerts:act", (event, op, id) => {
    if (!fromPopup(event)) return;
    const alert = alerts.find((a) => a.id === Number(id));
    if (!alert) return;
    alerts = alerts.filter((a) => a !== alert);
    if (op !== "dismiss" && ["open", "snooze", "read"].includes(op)) {
      try {
        onAction(op, alert);
      } catch {
        // a failed action must not break the pop-up
      }
    }
    send();
  });
  ipcMain.on("itol-alerts:size", (event, h) => {
    if (!fromPopup(event) || !Number.isFinite(h)) return;
    height = Math.round(h);
    place();
  });
  ipcMain.on("itol-alerts:hover", (event, on) => {
    if (!fromPopup(event)) return;
    hovering = Boolean(on);
    if (hovering) clearTimeout(hideTimer);
    else startTimer();
  });

  return {
    show(list, newTheme) {
      if (!Array.isArray(list) || !list.length) return;
      if (newTheme !== undefined) theme = newTheme;
      const ids = new Set(list.map((a) => a.id));
      alerts = [...alerts.filter((a) => !ids.has(a.id)), ...list].slice(-MAX_POPUP_ITEMS);
      if (!win || win.isDestroyed()) create();
      send();
    },
    remove(ids) {
      const drop = new Set(ids);
      const before = alerts.length;
      alerts = alerts.filter((a) => !drop.has(a.id));
      if (alerts.length !== before) send();
    },
    get(id) {
      return alerts.find((a) => a.id === id) || null;
    },
    get visible() {
      return Boolean(win && !win.isDestroyed() && win.isVisible());
    },
    destroy() {
      clearTimeout(hideTimer);
      if (win && !win.isDestroyed()) win.destroy();
      win = null;
    },
  };
}

module.exports = { createAlertPopup };
