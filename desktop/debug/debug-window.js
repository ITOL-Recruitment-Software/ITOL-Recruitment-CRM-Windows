"use strict";

/**
 * Developer debug window (main process side).
 *
 * Opened with Ctrl+Shift+Alt+D from the CRM window. Everything except
 * "status" and "unlock" requires the 4-digit PIN, and the check is done here
 * in the main process, never in the window itself. The window locks again
 * when it is closed or after 15 minutes without use.
 *
 * The window runs sandboxed with context isolation; its preload only exposes
 * the itolDebug API below. Actions are limited to the CRM window and the CRM
 * site; nothing here can run commands or read files.
 */

const path = require("node:path");
const fs = require("node:fs");
const { BrowserWindow, ipcMain, dialog, shell, clipboard, net, session, app } = require("electron");
const diagnostics = require("./diagnostics.js");

const IDLE_LOCK_MS = 15 * 60 * 1000;
const CHANNEL = "itol-debug:";

function stamp() {
  return new Date().toISOString().replace(/[:T]/g, "-").slice(0, 16);
}

function createDebugController({ logger, pinGuard, getMainWindow, getCrmContents, crmUrl, isCrmUrl, appIcon, loadCrm }) {
  let win = null;
  let unlockedUntil = 0;
  let pending = [];
  let flushTimer = null;
  let lastConnectivity = null;

  const isUnlocked = () => Date.now() < unlockedUntil;
  const touch = () => { unlockedUntil = Date.now() + IDLE_LOCK_MS; };
  const ses = () => session.defaultSession;
  const crmContents = () => {
    // The CRM is in its own view under the title bar (desktop/main.js).
    if (typeof getCrmContents === "function") return getCrmContents();
    const mw = getMainWindow();
    return mw && !mw.isDestroyed() ? mw.webContents : null;
  };

  function send(channel, payload) {
    if (win && !win.isDestroyed()) win.webContents.send(CHANNEL + channel, payload);
  }

  function lock(reason) {
    if (unlockedUntil) logger.event("info", "debug", `Debug window locked${reason ? ` (${reason})` : ""}`);
    unlockedUntil = 0;
    pending = [];
    send("locked", { reason: reason || "" });
  }

  // Live log stream to the window, batched, only while unlocked.
  logger.subscribe((item) => {
    if (!win || !isUnlocked()) return;
    pending.push(item);
    if (pending.length > 500) pending.splice(0, pending.length - 500);
    if (!flushTimer) {
      flushTimer = setTimeout(() => {
        flushTimer = null;
        const batch = pending;
        pending = [];
        if (isUnlocked()) send("entries", batch);
      }, 400);
    }
  });

  const idleTimer = setInterval(() => {
    if (unlockedUntil && !isUnlocked()) lock("inactive for 15 minutes");
  }, 30 * 1000);
  idleTimer.unref?.();

  function open() {
    if (win && !win.isDestroyed()) {
      if (win.isMinimized()) win.restore();
      win.show();
      win.focus();
      return win;
    }
    logger.event("info", "debug", "Debug window opened");
    win = new BrowserWindow({
      width: 1280,
      height: 840,
      minWidth: 920,
      minHeight: 600,
      title: "ITOL CRM – Developer debug",
      icon: appIcon,
      backgroundColor: "#0f172a",
      autoHideMenuBar: true,
      show: false,
      webPreferences: {
        preload: path.join(__dirname, "preload.js"),
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        webviewTag: false,
        devTools: !app.isPackaged,
        spellcheck: false,
      },
    });
    win.setMenu(null);
    win.once("ready-to-show", () => win?.show());
    win.on("closed", () => {
      win = null;
      lock("window closed");
    });
    win.loadFile(path.join(__dirname, "debug.html")).catch((error) => {
      logger.event("error", "debug", `Debug window failed to load: ${error.message}`);
    });
    return win;
  }

  async function confirm(message, detail) {
    const result = await dialog.showMessageBox(win, {
      type: "warning",
      buttons: ["Continue", "Cancel"],
      defaultId: 1,
      cancelId: 1,
      noLink: true,
      title: "Developer debug",
      message,
      detail,
    });
    return result.response === 0;
  }

  async function saveFile(defaultName, filters, data) {
    const { canceled, filePath } = await dialog.showSaveDialog(win, {
      defaultPath: path.join(app.getPath("documents"), defaultName),
      filters,
    });
    if (canceled || !filePath) return { ok: false, message: "Cancelled" };
    fs.writeFileSync(filePath, data);
    logger.event("info", "debug", `Saved ${path.basename(filePath)}`);
    return { ok: true, message: `Saved to ${filePath}` };
  }

  async function buildReport() {
    const wc = crmContents();
    const [system, page] = await Promise.all([
      diagnostics.systemInfo({ app, crmUrl, logger }),
      diagnostics.pageInfo({ webContents: wc, ses: ses(), crmUrl }),
    ]);
    return {
      report: "ITOL Recruitment CRM – desktop diagnostics",
      generatedAt: new Date().toISOString(),
      note: "No passwords, cookie values or page content are included. Query values with sensitive names and email addresses are masked.",
      system,
      page,
      connectivity: lastConnectivity,
      logs: logger.snapshot(),
      logFileTail: logger.readFileTail(100 * 1024),
    };
  }

  const actions = {
    async devtools() {
      const wc = crmContents();
      if (!wc) return { ok: false, message: "The CRM window is not open." };
      wc.openDevTools({ mode: "detach", activate: true });
      return { ok: true, message: "DevTools opened for the CRM window." };
    },
    async reload() {
      crmContents()?.reload();
      return { ok: true, message: "CRM page reloaded." };
    },
    async hardReload() {
      crmContents()?.reloadIgnoringCache();
      return { ok: true, message: "CRM page reloaded without cache." };
    },
    async home() {
      loadCrm();
      return { ok: true, message: "Loading the CRM home page." };
    },
    async goto(target) {
      const wc = crmContents();
      if (!wc) return { ok: false, message: "The CRM window is not open." };
      let url;
      try {
        url = new URL(String(target || ""), crmUrl).href;
      } catch {
        return { ok: false, message: "Not a valid address." };
      }
      if (!isCrmUrl(url)) return { ok: false, message: "Only pages on the CRM site can be opened here." };
      wc.loadURL(url).catch(() => {});
      return { ok: true, message: `Opening ${url}` };
    },
    async zoomReset() {
      crmContents()?.setZoomFactor(1);
      return { ok: true, message: "Zoom reset to 100%." };
    },
    async clearCache() {
      await ses().clearCache();
      return { ok: true, message: "HTTP cache cleared. Reload the CRM page to fetch fresh files." };
    },
    async clearCookies() {
      if (!(await confirm("Clear cookies?", "This logs the user out of the CRM in this app."))) return { ok: false, message: "Cancelled" };
      await ses().clearStorageData({ storages: ["cookies"] });
      loadCrm();
      return { ok: true, message: "Cookies cleared; the CRM was reloaded." };
    },
    async clearAllData() {
      if (!(await confirm("Clear all CRM data in this app?", "Clears the cache, cookies, local storage, IndexedDB and service workers, then reloads the CRM. The user is logged out. Nothing on the server is changed."))) {
        return { ok: false, message: "Cancelled" };
      }
      await ses().clearCache();
      await ses().clearStorageData();
      loadCrm();
      return { ok: true, message: "All app data cleared; the CRM was reloaded." };
    },
    async screenshot() {
      const wc = crmContents();
      if (!wc) return { ok: false, message: "The CRM window is not open." };
      const image = await wc.capturePage();
      return saveFile(`itol-crm-screenshot-${stamp()}.png`, [{ name: "PNG image", extensions: ["png"] }], image.toPNG());
    },
    async exportReport() {
      const report = await buildReport();
      return saveFile(`itol-crm-diagnostics-${stamp()}.json`, [{ name: "JSON", extensions: ["json"] }], JSON.stringify(report, null, 2));
    },
    async openLogsFolder() {
      const error = await shell.openPath(logger.dir);
      return error ? { ok: false, message: error } : { ok: true, message: "Logs folder opened." };
    },
    async copy(text) {
      clipboard.writeText(String(text ?? "").slice(0, 200000));
      return { ok: true, message: "Copied to the clipboard." };
    },
    async clearView(kind) {
      logger.clear(["events", "console", "network", "all"].includes(kind) ? kind : "all");
      return { ok: true, message: "Cleared." };
    },
    async focusCrm() {
      const mw = getMainWindow();
      if (mw && !mw.isDestroyed()) { mw.show(); mw.focus(); }
      return { ok: true, message: "" };
    },
  };

  // ── IPC ───────────────────────────────────────────────────────────────
  function handle(name, fn, { needsUnlock = true } = {}) {
    ipcMain.handle(CHANNEL + name, async (event, ...args) => {
      // Only the debug window's own page may call these.
      const frameUrl = event.senderFrame?.url || "";
      if (!win || win.isDestroyed() || event.sender.id !== win.webContents.id || !frameUrl.startsWith("file:") || !frameUrl.endsWith("/debug.html")) {
        throw new Error("Not allowed");
      }
      if (needsUnlock) {
        if (!isUnlocked()) throw new Error("LOCKED");
        touch();
      }
      return fn(...args);
    });
  }

  handle("status", async () => ({ pin: pinGuard.status(), unlocked: isUnlocked(), idleLockMinutes: IDLE_LOCK_MS / 60000 }), { needsUnlock: false });
  handle("unlock", async (pin) => {
    const result = await pinGuard.attempt(typeof pin === "string" ? pin : "");
    if (result.ok) {
      touch();
      logger.event("warning", "debug", "Debug window unlocked with the PIN");
    } else if (result.reason === "wrong" || result.reason === "locked") {
      logger.event("warning", "debug", result.status.locked
        ? `Wrong debug PIN – debug window locked for ${Math.ceil(result.status.lockedForMs / 60000)} min`
        : `Wrong debug PIN (${result.status.attemptsLeft} attempts left)`);
    }
    return { ok: result.ok, reason: result.reason || null, status: result.status };
  }, { needsUnlock: false });
  handle("lock", async () => { lock("locked by the developer"); return true; });
  handle("snapshot", async () => logger.snapshot());
  handle("logFile", async () => logger.readFileTail());
  handle("system", async () => diagnostics.systemInfo({ app, crmUrl, logger }));
  handle("page", async () => diagnostics.pageInfo({ webContents: crmContents(), ses: ses(), crmUrl }));
  handle("connectivity", async () => {
    lastConnectivity = await diagnostics.connectivity({ crmUrl, ses: ses(), net });
    logger.event(lastConnectivity.ok ? "info" : "warning", "debug", `Connection check ${lastConnectivity.ok ? "passed" : "found problems"}`);
    return lastConnectivity;
  });
  handle("server", async () => {
    try {
      return await diagnostics.serverDiagnostics({ crmUrl, ses: ses() });
    } catch (error) {
      return { ok: false, status: 0, error: `Could not reach the server: ${error.message}` };
    }
  });
  handle("action", async (name, arg) => {
    const fn = Object.prototype.hasOwnProperty.call(actions, name) ? actions[name] : null;
    if (!fn) return { ok: false, message: "Unknown action" };
    if (!["copy", "focusCrm"].includes(name)) logger.event("info", "debug", `Action: ${name}${name === "goto" ? ` ${String(arg).slice(0, 200)}` : ""}`);
    try {
      return await fn(arg);
    } catch (error) {
      logger.event("error", "debug", `Action ${name} failed: ${error.message}`);
      return { ok: false, message: error.message };
    }
  });

  return { open, lock, isOpen: () => Boolean(win && !win.isDestroyed()) };
}

module.exports = { createDebugController, IDLE_LOCK_MS };
