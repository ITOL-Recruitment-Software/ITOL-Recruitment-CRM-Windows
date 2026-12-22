const { app, BrowserWindow, Menu, Notification, dialog, ipcMain, shell, screen, session } = require("electron");
const fs = require("node:fs");
const path = require("node:path");
const { DiagnosticLogger, sanitizeUrl } = require("./debug/logger.js");
const { PinGuard, loadRecord, hashPin } = require("./debug/pin.js");
const { createDebugController } = require("./debug/debug-window.js");
const { APP_KEY_HEADER, PROTOCOL, loadAppKey, findProtocolLink, crmUrlFromProtocolLink } = require("./app-access.js");
const { createUpdater } = require("./updater.js");
const { sanitizeNotification, createRateLimiter } = require("./notify.js");

const DEFAULT_CRM_URL = "https://crm.itonlinelearning.com";
const APP_TITLE = "ITOL Recruitment CRM";
const APP_ICON = path.join(__dirname, "assets", process.platform === "win32" ? "icon.ico" : "icon.png");

// Protocols the CRM may hand off to the operating system. Anything else
// (file:, ms-*, search-ms:, custom handlers) is blocked to avoid launching
// local programs from remote content.
const EXTERNAL_PROTOCOLS = new Set(["https:", "mailto:"]);

// Permissions the CRM page may use. Everything else (camera, microphone,
// geolocation, MIDI, HID, serial, etc.) is denied.
const ALLOWED_PERMISSIONS = new Set(["clipboard-sanitized-write", "fullscreen", "notifications"]);

// Uploaded files with these extensions open in an app window (Chromium can
// display them); other uploaded files (docx, xlsx, zip, ...) are downloaded.
const VIEWABLE_EXTENSIONS = new Set(["", ".php", ".html", ".htm", ".pdf", ".png", ".jpg", ".jpeg", ".gif", ".bmp", ".txt"]);

// Chromium error codes that are not real load failures.
const ERR_ABORTED = -3;

/**
 * Parse the configured CRM address without throwing, so a bad ITOL_CRM_URL
 * shows an error dialog instead of crashing the app during start-up.
 */
function resolveCrmConfig() {
  const raw = (process.env.ITOL_CRM_URL || DEFAULT_CRM_URL).trim();
  try {
    const parsed = new URL(raw);
    if (parsed.protocol !== "https:") {
      return { error: `The CRM address must use HTTPS.\n\nConfigured address: ${raw}` };
    }
    return { url: parsed.href, origin: parsed.origin };
  } catch {
    return { error: `The CRM address is not a valid URL.\n\nConfigured address: ${raw}` };
  }
}

const crmConfig = resolveCrmConfig();
const CRM_URL = crmConfig.url;
const crmOrigin = crmConfig.origin;
const WINDOW_STATE_PATH = path.join(app.getPath("userData"), "window-state.json");

// Diagnostics: recent events/console/network for the developer debug window,
// plus a rotating log file in the user-data folder (logs/itol-crm.log).
const logger = new DiagnosticLogger({ dir: path.join(app.getPath("userData"), "logs") });
let debugController = null;
let updater = null;

let mainWindow = null;
let splashWindow = null;
let isQuitting = false;
let loadErrorDialogOpen = false;
let crmLoadInProgress = false; // loadCrm() reports its own failures

// CRM page to open first when the app was started from an itol-crm:// link
// (the browser's "use the desktop app" page). Otherwise the CRM home page.
let startUrl = (crmConfig.url && crmUrlFromProtocolLink(findProtocolLink(process.argv), crmConfig.url)) || CRM_URL;

app.setAppUserModelId("com.itolrecruitment.crm");

// itol-crm:// links open this app. The installer registers the scheme too;
// in development (npm start) it is registered against the local Electron.
if (process.defaultApp && process.argv.length >= 2) {
  app.setAsDefaultProtocolClient(PROTOCOL, process.execPath, [path.resolve(process.argv[1])]);
} else {
  app.setAsDefaultProtocolClient(PROTOCOL);
}

// Only one copy of the app may run; a second launch focuses the first.
const hasSingleInstanceLock = app.requestSingleInstanceLock();
if (!hasSingleInstanceLock) {
  app.quit();
} else {
  app.on("second-instance", (_event, argv) => {
    if (!mainWindow || mainWindow.isDestroyed()) return;
    if (mainWindow.isMinimized()) mainWindow.restore();
    mainWindow.show();
    mainWindow.focus();
    openProtocolLink(findProtocolLink(argv));
  });
}

// macOS delivers links this way (Windows uses the command line above).
app.on("open-url", (event, link) => {
  event.preventDefault();
  if (mainWindow && !mainWindow.isDestroyed()) {
    openProtocolLink(link);
  } else if (crmConfig.url) {
    startUrl = crmUrlFromProtocolLink(link, crmConfig.url) || startUrl;
  }
});

/** Open the CRM page named by an itol-crm:// link in the main window. */
function openProtocolLink(link) {
  if (!link || !crmConfig.url || !mainWindow || mainWindow.isDestroyed()) return;
  const target = crmUrlFromProtocolLink(link, crmConfig.url);
  if (!target) return;
  logger.event("info", "navigation", `Opened from a browser link: ${sanitizeUrl(target)}`);
  mainWindow.webContents.loadURL(target).catch(() => {});
}

function isCrmUrl(url) {
  try {
    return new URL(url).origin === crmOrigin;
  } catch {
    return false;
  }
}

function isViewableInApp(url) {
  try {
    return VIEWABLE_EXTENSIONS.has(path.posix.extname(new URL(url).pathname).toLowerCase());
  } catch {
    return false;
  }
}

function openExternalSafely(url) {
  try {
    const target = new URL(url);
    if (EXTERNAL_PROTOCOLS.has(target.protocol)) {
      logger.event("info", "navigation", `Opened in the default browser: ${sanitizeUrl(target.href)}`);
      shell.openExternal(target.href).catch((error) => {
        logger.event("error", "navigation", `Unable to open external link: ${error.message}`);
      });
    } else {
      logger.event("warning", "navigation", `Blocked a link with an unsupported protocol: ${target.protocol}`);
    }
  } catch {
    // Ignore malformed or unsupported external URLs.
  }
}

function readWindowState() {
  const fallback = { width: 1440, height: 920, isMaximized: false };
  try {
    const saved = JSON.parse(fs.readFileSync(WINDOW_STATE_PATH, "utf8"));
    if (!Number.isFinite(saved.width) || !Number.isFinite(saved.height)) return fallback;

    const width = Math.max(1100, Math.min(saved.width, 2400));
    const height = Math.max(720, Math.min(saved.height, 1600));
    const hasPosition = Number.isFinite(saved.x) && Number.isFinite(saved.y);

    const visible = hasPosition && screen.getAllDisplays().some((display) => {
      const area = display.workArea;
      return saved.x < area.x + area.width &&
        saved.x + width > area.x &&
        saved.y < area.y + area.height &&
        saved.y + height > area.y;
    });

    return {
      width,
      height,
      isMaximized: saved.isMaximized === true,
      ...(visible ? { x: saved.x, y: saved.y } : {})
    };
  } catch {
    return fallback;
  }
}

function saveWindowState() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  try {
    // getNormalBounds() returns the restored size even while minimised,
    // maximised or full screen, so the saved state is always usable.
    const state = { ...mainWindow.getNormalBounds(), isMaximized: mainWindow.isMaximized() };
    fs.mkdirSync(path.dirname(WINDOW_STATE_PATH), { recursive: true });
    fs.writeFileSync(WINDOW_STATE_PATH, JSON.stringify(state, null, 2));
  } catch (error) {
    console.error("Unable to save window state:", error);
  }
}

function buildApplicationMenu() {
  const viewMenu = [
    { role: "reload", accelerator: "CmdOrCtrl+R" },
    { role: "forceReload", accelerator: "CmdOrCtrl+Shift+R" },
    { type: "separator" },
    { role: "resetZoom" },
    { role: "zoomIn", accelerator: "CmdOrCtrl+=" },
    { role: "zoomOut" },
    { type: "separator" },
    { role: "togglefullscreen", accelerator: "F11" }
  ];

  if (!app.isPackaged) {
    viewMenu.push({ type: "separator" }, { role: "toggleDevTools", accelerator: "Ctrl+Shift+I" });
  }

  const template = [
    {
      label: "File",
      submenu: [
        // F5 here; Ctrl+R belongs to View > Reload (previously both used Ctrl+R).
        { label: "Reload CRM", accelerator: "F5", click: () => reloadCrm() },
        { type: "separator" },
        { role: "close" },
        { role: "quit" }
      ]
    },
    { label: "View", submenu: viewMenu },
    {
      label: "Window",
      submenu: [
        { role: "minimize" },
        { role: "zoom" },
        { type: "separator" },
        { role: "front" }
      ]
    },
    {
      label: "Help",
      submenu: [
        // No "Open in Browser" item: the CRM can be set to refuse browsers
        // (see docs/DESKTOP_ONLY.md).
        { label: "Check for updates…", click: () => updater?.check({ manual: true }) },
        { type: "separator" },
        {
          label: "About ITOL Recruitment CRM",
          click: () => showMessage({
            type: "info",
            title: "About ITOL Recruitment CRM",
            message: APP_TITLE,
            icon: APP_ICON,
            detail: `Windows desktop application\nVersion ${app.getVersion()}\n\nThe CRM runs securely on the ITOL server.`
          })
        }
      ]
    }
  ];

  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

/**
 * Show a message box attached to the main window only when it is visible;
 * a modal attached to a hidden window can end up invisible on Windows.
 */
function showMessage(options) {
  const parent = mainWindow && !mainWindow.isDestroyed() && mainWindow.isVisible() ? mainWindow : undefined;
  return parent ? dialog.showMessageBox(parent, options) : dialog.showMessageBox(options);
}

function closeSplash() {
  if (splashWindow && !splashWindow.isDestroyed()) splashWindow.close();
  splashWindow = null;
}

function createSplashWindow() {
  splashWindow = new BrowserWindow({
    width: 460,
    height: 300,
    resizable: false,
    minimizable: false,
    maximizable: false,
    show: false,
    frame: false,
    transparent: false,
    backgroundColor: "#101820",
    title: APP_TITLE,
    icon: APP_ICON,
    alwaysOnTop: true,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true
    }
  });

  splashWindow.on("closed", () => {
    splashWindow = null;
  });
  const splash = splashWindow;
  splash.loadFile(path.join(__dirname, "splash.html")).catch((error) => {
    // Expected when the CRM is ready before the splash finishes loading.
    if (!splash.isDestroyed()) console.error("Unable to load splash screen:", error);
  });
  splashWindow.once("ready-to-show", () => splashWindow?.show());
}

function reloadCrm() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  const current = mainWindow.webContents.getURL();
  // After a failed load the page URL may be empty or a non-CRM address.
  if (isCrmUrl(current)) {
    mainWindow.webContents.reload();
  } else {
    loadCrm();
  }
}

/**
 * Load the CRM, offering Retry / Close until it succeeds or the user gives up.
 * Never rejects, so a repeated failure cannot leave an unhandled promise.
 */
async function loadCrm() {
  if (crmLoadInProgress) return false;
  crmLoadInProgress = true;
  try {
    return await loadCrmUntilDone();
  } finally {
    crmLoadInProgress = false;
  }
}

async function loadCrmUntilDone() {
  while (mainWindow && !mainWindow.isDestroyed()) {
    try {
      const url = startUrl;
      startUrl = CRM_URL; // only the first load follows a browser link
      await mainWindow.loadURL(url);
      return true;
    } catch (error) {
      if (error && error.errno === ERR_ABORTED) {
        // Interrupted by a redirect or another navigation, not a failure.
        return true;
      }
      logger.event("error", "load", `Could not open the CRM: ${error?.message || error}`, { code: error?.code, errno: error?.errno });
      closeSplash();
      if (mainWindow && !mainWindow.isDestroyed() && !mainWindow.isVisible()) mainWindow.show();
      const retry = await askToRetry(error);
      if (!retry) {
        isQuitting = true;
        app.quit();
        return false;
      }
    }
  }
  return false;
}

async function askToRetry(error) {
  loadErrorDialogOpen = true;
  try {
    const result = await showMessage({
      type: "error",
      title: "Unable to connect to ITOL CRM",
      message: "The ITOL Recruitment CRM could not be opened.",
      detail: `${error?.message || error}\n\nCheck your internet connection and confirm the CRM server is available.`,
      buttons: ["Retry", "Close"],
      defaultId: 0,
      cancelId: 1,
      noLink: true
    });
    return result.response === 0;
  } finally {
    loadErrorDialogOpen = false;
  }
}

/**
 * Navigation, pop-up and webview rules applied to every web contents the app
 * creates (main window, splash, and any same-origin child windows).
 */
function hardenWebContents(contents) {
  contents.setWindowOpenHandler(({ url }) => {
    if (isCrmUrl(url) && !isViewableInApp(url)) {
      // Download with the CRM login session instead of opening an empty window.
      contents.downloadURL(url);
      return { action: "deny" };
    }
    if (isCrmUrl(url)) {
      // CRM pages and uploaded files open in an app window that shares the
      // login session, instead of a browser where the user is not signed in.
      return {
        action: "allow",
        overrideBrowserWindowOptions: {
          width: 1200,
          height: 860,
          minWidth: 600,
          minHeight: 400,
          autoHideMenuBar: true,
          icon: APP_ICON,
          backgroundColor: "#ffffff",
          webPreferences: {
            contextIsolation: true,
            nodeIntegration: false,
            sandbox: true,
            webviewTag: false
          }
        }
      };
    }
    openExternalSafely(url);
    return { action: "deny" };
  });

  const guardNavigation = (event, url) => {
    if (url.startsWith("file:") && contents.getURL().startsWith("file:")) return; // splash / debug window
    if (isCrmUrl(url)) return;
    event.preventDefault();
    logger.event("warning", "navigation", `Blocked navigation away from the CRM to ${sanitizeUrl(url)}`);
    openExternalSafely(url);
  };

  contents.on("will-navigate", (event, legacyUrl) => guardNavigation(event, event.url ?? legacyUrl));
  contents.on("will-redirect", (event, legacyUrl, _isInPlace, legacyIsMainFrame) => {
    const url = event.url ?? legacyUrl;
    const isMainFrame = event.isMainFrame ?? legacyIsMainFrame;
    if (isMainFrame) guardNavigation(event, url);
  });
  contents.on("will-attach-webview", (event) => event.preventDefault());

  // Console messages from CRM pages (main window and CRM child windows).
  contents.on("console-message", (event, legacyLevel, legacyMessage, legacyLine, legacySource) => {
    const pageUrl = contents.getURL();
    if (!isCrmUrl(pageUrl)) return;
    logger.consoleMessage({
      level: event.level ?? legacyLevel,
      message: event.message ?? legacyMessage,
      line: event.lineNumber ?? legacyLine,
      source: event.sourceId ?? legacySource,
      url: pageUrl,
    });
  });
}

function configureSessionSecurity() {
  const ses = session.defaultSession;

  // Desktop-only access: prove to the CRM server that this request comes from
  // the app. The key goes only to the CRM site, never to other sites.
  const appKey = loadAppKey({ file: path.join(__dirname, "app-key.json"), isPackaged: app.isPackaged });
  if (appKey) {
    ses.webRequest.onBeforeSendHeaders({ urls: [`${crmOrigin}/*`] }, (details, callback) => {
      const headers = details.requestHeaders;
      if (isCrmUrl(details.url)) headers[APP_KEY_HEADER] = appKey;
      callback({ requestHeaders: headers });
    });
    logger.event("info", "app", "Desktop app key configured");
  } else {
    logger.event("warning", "app", "No desktop app key in this build: a CRM set to desktop-only will refuse this app");
  }
  ses.setPermissionRequestHandler((contents, permission, callback, details) => {
    const origin = details?.requestingUrl || contents?.getURL() || "";
    const allowed = ALLOWED_PERMISSIONS.has(permission) && isCrmUrl(origin);
    if (!allowed) logger.event("warning", "permission", `Denied "${permission}" for ${sanitizeUrl(origin)}`);
    callback(allowed);
  });
  ses.setPermissionCheckHandler((contents, permission, requestingOrigin) => {
    return ALLOWED_PERMISSIONS.has(permission) && isCrmUrl(requestingOrigin);
  });
}

/**
 * Record network requests, downloads and process problems for the debug
 * window and log file. Bodies, headers and cookies are never recorded.
 */
function configureDiagnostics() {
  const ses = session.defaultSession;
  const started = new Map();
  const isWeb = (url) => url.startsWith("https:") || url.startsWith("http:");

  ses.webRequest.onSendHeaders({ urls: ["<all_urls>"] }, (details) => {
    if (isWeb(details.url)) started.set(details.id, performance.now());
  });
  const finish = (details, error) => {
    if (!isWeb(details.url)) return;
    const start = started.get(details.id);
    started.delete(details.id);
    logger.request({
      method: details.method,
      url: details.url,
      resourceType: details.webContentsId ? details.resourceType : "app",
      status: details.statusCode,
      fromCache: details.fromCache,
      ms: start === undefined ? undefined : performance.now() - start,
      error,
      ip: details.ip,
    });
  };
  ses.webRequest.onCompleted({ urls: ["<all_urls>"] }, (details) => finish(details));
  ses.webRequest.onErrorOccurred({ urls: ["<all_urls>"] }, (details) => {
    if (details.error === "net::ERR_ABORTED") { started.delete(details.id); return; }
    finish(details, details.error);
  });

  ses.on("will-download", (_event, item) => {
    const name = item.getFilename();
    logger.event("info", "download", `Download started: ${name} (${Math.round(item.getTotalBytes() / 1024)} KB)`);
    item.once("done", (_e, state) => {
      logger.event(state === "completed" ? "info" : "warning", "download", `Download ${state}: ${name}`);
    });
  });

  app.on("child-process-gone", (_event, details) => {
    logger.event(details.reason === "clean-exit" ? "info" : "error", "process", `${details.type} process ended: ${details.reason}`, { exitCode: details.exitCode, name: details.name });
  });
  app.on("certificate-error", (_event, _contents, url, error) => {
    // Logged only; Electron still rejects the certificate.
    logger.event("error", "security", `Certificate error for ${sanitizeUrl(url)}: ${error}`);
  });
  process.on("uncaughtExceptionMonitor", (error) => {
    logger.event("error", "app", `Uncaught exception: ${error?.stack || error}`);
  });
  process.on("unhandledRejection", (reason) => {
    logger.event("error", "app", `Unhandled promise rejection: ${reason?.stack || reason}`);
  });
}

/** Developer debug window: Ctrl+Shift+Alt+D, unlocked with the 4-digit PIN. */
async function setupDebugWindow() {
  // Release builds: only the hash generated at build time (desktop/debug/pin.json).
  // Development (npm start): ITOL_DEBUG_PIN may be set instead.
  let record = loadRecord(path.join(__dirname, "debug", "pin.json"));
  if (!record && !app.isPackaged && process.env.ITOL_DEBUG_PIN) {
    try {
      record = await hashPin(process.env.ITOL_DEBUG_PIN.trim());
    } catch (error) {
      logger.event("warning", "debug", `ITOL_DEBUG_PIN ignored: ${error.message}`);
    }
  }
  const pinGuard = new PinGuard({ record, statePath: path.join(app.getPath("userData"), "debug-lock.json") });
  debugController = createDebugController({
    logger,
    pinGuard,
    getMainWindow: () => mainWindow,
    crmUrl: CRM_URL,
    isCrmUrl,
    appIcon: APP_ICON,
    loadCrm,
  });
  logger.event("info", "debug", pinGuard.configured ? "Developer debug window available (Ctrl+Shift+Alt+D)" : "Developer debug window disabled: no PIN configured in this build");
}

function isDebugShortcut(input) {
  return input.type === "keyDown" && input.control && input.shift && input.alt && !input.meta && String(input.key).toLowerCase() === "d";
}

async function createWindow() {
  const { isMaximized, ...savedBounds } = readWindowState();
  mainWindow = new BrowserWindow({
    ...savedBounds,
    minWidth: 1100,
    minHeight: 720,
    show: false,
    backgroundColor: "#101820",
    title: APP_TITLE,
    icon: APP_ICON,
    autoHideMenuBar: false,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webviewTag: false,
      // window.itolDesktop: Windows notifications and update status for the CRM pages
      preload: path.join(__dirname, "crm-preload.js")
    }
  });

  // Keep the application name in the title bar rather than each page title.
  mainWindow.on("page-title-updated", (event) => event.preventDefault());

  // Hidden shortcut for the developer debug window (PIN protected).
  mainWindow.webContents.on("before-input-event", (event, input) => {
    if (isDebugShortcut(input) && debugController) {
      event.preventDefault();
      debugController.open();
    }
  });

  // Page loads, failures and hangs for the debug window and log file.
  const navStarted = new Map();
  mainWindow.webContents.on("did-start-navigation", (event, legacyUrl, _inPlace, legacyMainFrame) => {
    const isMainFrame = event.isMainFrame ?? legacyMainFrame;
    if (isMainFrame && !(event.isSameDocument)) navStarted.set("main", { url: event.url ?? legacyUrl, at: performance.now() });
  });
  mainWindow.webContents.on("did-finish-load", () => {
    const nav = navStarted.get("main");
    const url = mainWindow?.webContents.getURL() || "";
    logger.event("info", "page", `Loaded ${sanitizeUrl(url)}`, nav ? { ms: Math.round(performance.now() - nav.at) } : undefined);
  });
  mainWindow.webContents.on("did-fail-load", (_event, errorCode, errorDescription, validatedURL, isMainFrame) => {
    if (errorCode === ERR_ABORTED) return;
    logger.event(isMainFrame ? "error" : "warning", "page", `${isMainFrame ? "Page" : "Frame"} failed to load: ${errorDescription} (${errorCode}) ${sanitizeUrl(validatedURL)}`);
  });
  mainWindow.webContents.on("render-process-gone", (_event, details) => {
    if (details.reason !== "clean-exit") logger.event("error", "page", `CRM page process ended: ${details.reason}`, { exitCode: details.exitCode });
  });
  mainWindow.on("unresponsive", () => logger.event("error", "page", "The CRM window stopped responding"));
  mainWindow.on("responsive", () => logger.event("info", "page", "The CRM window is responding again"));

  mainWindow.once("ready-to-show", () => {
    closeSplash();
    if (!mainWindow || mainWindow.isDestroyed()) return;
    if (isMaximized) mainWindow.maximize();
    mainWindow.show();
  });

  // Loss of connection after start-up: offer to retry instead of leaving a blank page.
  mainWindow.webContents.on("did-fail-load", async (_event, errorCode, errorDescription, validatedURL, isMainFrame) => {
    if (!isMainFrame || errorCode === ERR_ABORTED || loadErrorDialogOpen || crmLoadInProgress) return;
    if (!mainWindow || mainWindow.isDestroyed() || !mainWindow.isVisible()) return; // start-up is handled by loadCrm()
    loadErrorDialogOpen = true;
    try {
      const result = await showMessage({
        type: "warning",
        title: "Connection problem",
        message: "This CRM page could not be loaded.",
        detail: `${errorDescription} (${errorCode})\n${validatedURL}\n\nCheck your internet connection, then try again.`,
        buttons: ["Retry", "Dismiss"],
        defaultId: 0,
        cancelId: 1,
        noLink: true
      });
      if (result.response === 0 && mainWindow && !mainWindow.isDestroyed()) {
        mainWindow.webContents.loadURL(isCrmUrl(validatedURL) ? validatedURL : CRM_URL).catch(() => {});
      }
    } finally {
      loadErrorDialogOpen = false;
    }
  });

  mainWindow.webContents.on("render-process-gone", async (_event, details) => {
    if (details.reason === "clean-exit" || isQuitting) return;
    if (!mainWindow || mainWindow.isDestroyed()) return;
    const result = await showMessage({
      type: "error",
      title: "ITOL CRM stopped responding",
      message: "The CRM page stopped unexpectedly.",
      detail: `Reason: ${details.reason}`,
      buttons: ["Reload", "Close"],
      defaultId: 0,
      cancelId: 1,
      noLink: true
    });
    if (result.response === 0 && mainWindow && !mainWindow.isDestroyed()) {
      loadCrm();
    } else {
      isQuitting = true;
      app.quit();
    }
  });

  mainWindow.on("close", saveWindowState);
  mainWindow.on("closed", () => {
    mainWindow = null;
  });

  await loadCrm();
}

/**
 * Automatic updates from published GitHub Releases (desktop/updater.js).
 * Off in development and when electron-updater can't be loaded.
 */
function setupUpdater() {
  let autoUpdater = null;
  if (app.isPackaged && process.platform === "win32") {
    try {
      ({ autoUpdater } = require("electron-updater"));
    } catch (error) {
      logger.event("warning", "update", `Automatic updates unavailable: ${error.message}`);
    }
  }
  updater = createUpdater({
    autoUpdater,
    logger,
    showMessage,
    currentVersion: app.getVersion(),
    enabled: Boolean(autoUpdater),
    onStatus: (status) => {
      if (mainWindow && !mainWindow.isDestroyed()) mainWindow.webContents.send("itol:update-status", status);
    },
    beforeInstall: () => {
      isQuitting = true;
      saveWindowState();
    }
  });
}

/** True only for calls from the main window while it shows a CRM page. */
function isTrustedSender(event) {
  if (!mainWindow || mainWindow.isDestroyed() || event.sender !== mainWindow.webContents) return false;
  const frameUrl = event.senderFrame?.url || event.sender.getURL();
  return isCrmUrl(frameUrl);
}

/** IPC behind window.itolDesktop (desktop/crm-preload.js). */
function setupDesktopBridge() {
  const allowNotification = createRateLimiter(5, 60 * 1000);

  ipcMain.handle("itol:notify", (event, payload) => {
    if (!isTrustedSender(event) || !Notification.isSupported()) return false;
    const note = sanitizeNotification(payload, CRM_URL);
    if (!note || !allowNotification()) return false;
    const toast = new Notification({ title: note.title, body: note.body, icon: APP_ICON, silent: false });
    toast.on("click", () => {
      if (!mainWindow || mainWindow.isDestroyed()) return;
      if (mainWindow.isMinimized()) mainWindow.restore();
      mainWindow.show();
      mainWindow.focus();
      if (note.url) mainWindow.webContents.loadURL(note.url).catch(() => {});
    });
    toast.show();
    return true;
  });

  ipcMain.handle("itol:app-info", (event) => {
    if (!isTrustedSender(event)) return null;
    return { version: app.getVersion(), platform: process.platform, packaged: app.isPackaged };
  });
  ipcMain.handle("itol:update-status", (event) => (isTrustedSender(event) ? updater?.getStatus() ?? null : null));
  ipcMain.handle("itol:update-check", (event) => {
    if (!isTrustedSender(event)) return false;
    updater?.check({ manual: true });
    return true;
  });
  ipcMain.handle("itol:update-install", (event) => (isTrustedSender(event) ? Boolean(updater?.installNow()) : false));
}

async function startApp() {
  if (crmConfig.error) {
    dialog.showErrorBox("Invalid CRM address", crmConfig.error);
    app.quit();
    return;
  }

  configureSessionSecurity();
  configureDiagnostics();
  await setupDebugWindow();
  setupUpdater();
  setupDesktopBridge();
  buildApplicationMenu();
  createSplashWindow();
  await createWindow();
  updater.start();

  app.on("activate", () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createSplashWindow();
      createWindow().catch(handleFatalError);
    }
  });
}

function handleFatalError(error) {
  console.error("Fatal start-up error:", error);
  logger.event("error", "app", `Fatal start-up error: ${error?.stack || error}`);
  closeSplash();
  dialog.showErrorBox("ITOL Recruitment CRM", `The application could not start.\n\n${error?.stack || error}`);
  isQuitting = true;
  app.quit();
}

app.on("web-contents-created", (_event, contents) => hardenWebContents(contents));

if (hasSingleInstanceLock) {
  logger.event("info", "app", `Starting ITOL Recruitment CRM ${app.getVersion()}`, {
    electron: process.versions.electron, chrome: process.versions.chrome, os: `${process.platform} ${process.getSystemVersion?.() || ""}`.trim(),
  });
  app.whenReady().then(startApp).catch(handleFatalError);
}

app.on("before-quit", () => {
  isQuitting = true;
  saveWindowState();
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin" || isQuitting) app.quit();
});
