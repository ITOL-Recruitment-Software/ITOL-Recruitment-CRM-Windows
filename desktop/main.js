const { app, BrowserWindow, WebContentsView, Menu, Notification, Tray, nativeImage, dialog, ipcMain, shell, screen, session, protocol, desktopCapturer } = require("electron");
const fs = require("node:fs");
const path = require("node:path");
const { DiagnosticLogger, sanitizeUrl } = require("./debug/logger.js");
const { PinGuard, loadRecord, hashPin } = require("./debug/pin.js");
const { createDebugController } = require("./debug/debug-window.js");
const { APP_KEY_HEADER, PROTOCOL, loadAppKey, findProtocolLink, crmUrlFromProtocolLink } = require("./app-access.js");
const { createUpdater } = require("./updater.js");
const { sanitizeNotification, createRateLimiter } = require("./notify.js");
const { THEMES, getTheme, isThemeId, loadThemeId, saveThemeId, publicTheme } = require("./themes.js");
const { loadSettings, saveSettings, withRecent } = require("./app-settings.js");
const { registerScheme, ORIGIN: TOOLS_ORIGIN } = require("./tools/protocol.js");
const { createTools } = require("./tools/tools.js");
const { sanitizeTrayState, sanitizePopupAlerts, sanitizeTheme, isPaused, tooltipText, trayMenuTemplate, createSnoozes, addDot, dotBitmap, PAUSE_MS } = require("./tray.js");
const { createAlertPopup } = require("./alerts/alerts-window.js");
const { createRecorder } = require("./recorder/recorder.js");

// The app's own tools (PDF / Word reader, Paint) load from itol-tools://; it
// must be registered before the app is ready.
registerScheme(protocol);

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
const THEME_PATH = path.join(app.getPath("userData"), "window-theme.json");
const SETTINGS_PATH = path.join(app.getPath("userData"), "app-settings.json");
let appSettings = loadSettings(SETTINGS_PATH);
let tools = null; // desktop/tools/tools.js

// The window has its own title bar (desktop/titlebar.html, in the window's own
// web contents) with the CRM shown underneath it in a separate view (crmView).
const TITLEBAR_HEIGHT = 36;
let themeId = loadThemeId(THEME_PATH);

// Diagnostics: recent events/console/network for the developer debug window,
// plus a rotating log file in the user-data folder (logs/itol-crm.log).
const logger = new DiagnosticLogger({ dir: path.join(app.getPath("userData"), "logs") });
let debugController = null;
let updater = null;

let mainWindow = null;
let crmView = null; // the CRM pages; mainWindow.webContents is the title bar
let titleBarReady = false;
let splashWindow = null;
let isQuitting = false;
// Tray icon and alert pop-ups (desktop/tray.js, desktop/alerts/)
let tray = null;
let trayImages = null;
let trayState = { unread: 0, items: [] };
let alertsPausedUntil = 0;
let alertPopup = null;
let recorder = null;
let trayHintShown = false;
const snoozes = createSnoozes();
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

/** The web contents showing the CRM, or null once the window is gone. */
function crmContents() {
  if (!mainWindow || mainWindow.isDestroyed() || !crmView) return null;
  const wc = crmView.webContents;
  return wc && !wc.isDestroyed() ? wc : null;
}

/** Open the CRM page named by an itol-crm:// link in the main window. */
function openProtocolLink(link) {
  if (!link || !crmConfig.url || !mainWindow || mainWindow.isDestroyed()) return;
  const target = crmUrlFromProtocolLink(link, crmConfig.url);
  if (!target) return;
  logger.event("info", "navigation", `Opened from a browser link: ${sanitizeUrl(target)}`);
  crmContents()?.loadURL(target).catch(() => {});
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

/** Change the app settings (Settings menu) and save them. `fn` gets and returns a settings object. */
function updateSettings(fn) {
  const next = fn({ ...appSettings, recent: [...appSettings.recent] }) || appSettings;
  const added = next.recentAdd;
  delete next.recentAdd;
  appSettings = saveSettings(SETTINGS_PATH, added ? withRecent(next, added) : next);
  buildApplicationMenu();
  return appSettings;
}

/** "Start with Windows" only means something in the installed Windows app. */
function canStartWithWindows() {
  return process.platform === "win32" && app.isPackaged;
}

function setStartWithWindows(on) {
  updateSettings((s) => ({ ...s, startWithWindows: on }));
  if (canStartWithWindows()) {
    try {
      app.setLoginItemSettings({ openAtLogin: on });
    } catch (error) {
      logger.event("warning", "app", `Couldn't change Start with Windows: ${error.message}`);
    }
  }
  logger.event("info", "app", `Start with Windows: ${on ? "on" : "off"}`);
}

function zoomCrm(step) {
  const wc = crmContents();
  if (!wc) return;
  if (step === 0) wc.setZoomLevel(0);
  else wc.setZoomLevel(Math.max(-3, Math.min(4, wc.getZoomLevel() + step)));
  buildApplicationMenu();
}

function zoomLabel() {
  const wc = crmContents();
  const pct = wc ? Math.round(Math.pow(1.2, wc.getZoomLevel()) * 100) : 100;
  return `Page zoom: ${pct}%`;
}

/** Title bar "Documents" menu. */
function documentsMenuItems() {
  const recent = appSettings.recent.map((p) => ({ label: path.basename(p), sublabel: path.dirname(p), click: () => tools?.openDocument(p) }));
  return [
    { label: "Open PDF or Word document…", accelerator: "CmdOrCtrl+O", click: () => tools?.pickDocument() },
    { type: "separator" },
    { label: "Recent documents", enabled: recent.length > 0, submenu: recent.length ? recent : [{ label: "None yet", enabled: false }] },
    { label: "Clear recent documents", enabled: recent.length > 0, click: () => updateSettings((s) => ({ ...s, recent: [] })) },
  ];
}

/** Title bar "Paint" menu. */
function paintMenuItems() {
  return [
    { label: "New drawing", accelerator: "CmdOrCtrl+Shift+N", click: () => tools?.openPaint() },
    { label: "Draw on this page", accelerator: "CmdOrCtrl+Shift+D", click: () => tools?.paintCurrentPage() },
    { label: "Open a picture to draw on…", click: () => tools?.pickImageForPaint() },
  ];
}

/** Title bar "Settings" menu. */
function settingsMenuItems() {
  return [
    { label: "Window theme", submenu: themeMenuItems() },
    {
      label: zoomLabel(),
      submenu: [
        { label: "Zoom in", click: () => zoomCrm(0.5) },
        { label: "Zoom out", click: () => zoomCrm(-0.5) },
        { label: "Actual size", click: () => zoomCrm(0) },
      ],
    },
    { type: "separator" },
    {
      label: "Start with Windows",
      type: "checkbox",
      checked: appSettings.startWithWindows,
      enabled: canStartWithWindows(),
      sublabel: canStartWithWindows() ? undefined : "In the installed app only",
      click: (item) => setStartWithWindows(item.checked),
    },
    {
      label: "Desktop notifications",
      type: "checkbox",
      checked: appSettings.notifications,
      click: (item) => updateSettings((s) => ({ ...s, notifications: item.checked })),
    },
    {
      label: "Keep running in the tray when the window is closed",
      type: "checkbox",
      checked: appSettings.closeToTray,
      click: (item) => setCloseToTray(item.checked),
    },
    {
      label: "Open PDF and Word files from the CRM in the app",
      type: "checkbox",
      checked: appSettings.openFilesInApp,
      click: (item) => updateSettings((s) => ({ ...s, openFilesInApp: item.checked })),
    },
    { type: "separator" },
    { label: "Check for updates…", click: () => updater?.check({ manual: true }) },
    {
      label: "About ITOL Recruitment CRM",
      click: () => showMessage({
        type: "info",
        title: "About ITOL Recruitment CRM",
        message: APP_TITLE,
        icon: APP_ICON,
        detail: `Windows desktop application\nVersion ${app.getVersion()}\n\nThe CRM runs securely on the ITOL server.`
      })
    },
  ];
}

/** PDF / Word reader and Paint (desktop/tools/). */
function setupTools() {
  tools = createTools({
    logger,
    getTheme: () => publicTheme(getTheme(themeId)),
    getSettings: () => appSettings,
    updateSettings,
    openExternalSafely,
    appIcon: APP_ICON,
    getCrmContents: crmContents,
    getMainWindow: () => mainWindow,
    isCrmUrl,
  });
  tools.registerProtocol();
  tools.setupIpc();
  session.defaultSession.on("will-download", (_event, item) => tools.onDownload(item));
}

function buildApplicationMenu() {
  const viewMenu = [
    {
      label: "Back",
      accelerator: "Alt+Left",
      click: () => { const h = crmContents()?.navigationHistory; if (h?.canGoBack()) h.goBack(); }
    },
    {
      label: "Forward",
      accelerator: "Alt+Right",
      click: () => { const h = crmContents()?.navigationHistory; if (h?.canGoForward()) h.goForward(); }
    },
    { type: "separator" },
    { label: "Reload", accelerator: "CmdOrCtrl+R", click: () => reloadCrm() },
    { label: "Force reload", accelerator: "CmdOrCtrl+Shift+R", click: () => crmContents()?.reloadIgnoringCache() },
    { type: "separator" },
    // Zoom acts on the CRM page, not the title bar.
    { label: "Actual size", accelerator: "CmdOrCtrl+0", click: () => crmContents()?.setZoomLevel(0) },
    { label: "Zoom in", accelerator: "CmdOrCtrl+=", click: () => { const wc = crmContents(); if (wc) wc.setZoomLevel(Math.min(wc.getZoomLevel() + 0.5, 4)); } },
    { label: "Zoom out", accelerator: "CmdOrCtrl+-", click: () => { const wc = crmContents(); if (wc) wc.setZoomLevel(Math.max(wc.getZoomLevel() - 0.5, -3)); } },
    { type: "separator" },
    { label: "Theme", submenu: themeMenuItems() },
    { type: "separator" },
    { role: "togglefullscreen", accelerator: "F11" }
  ];

  if (!app.isPackaged) {
    viewMenu.push({ type: "separator" }, { label: "Developer tools", accelerator: "Ctrl+Shift+I", click: () => crmContents()?.toggleDevTools() });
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
    // Shown as buttons in the title bar, next to Reload.
    { label: "Documents", submenu: documentsMenuItems() },
    { label: "Paint", submenu: paintMenuItems() },
    { label: "Settings", submenu: settingsMenuItems() },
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
        { label: "Record a problem…", click: () => openRecorder() },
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

/** The splash screen in the colours of the chosen window theme. */
function splashThemeCss(t) {
  return `body{background:${t.window};color:${t.text}}p{color:${t.muted}}.foot{color:${t.muted}}`
    + `.track{background:${t.border}}.track::after{background:linear-gradient(90deg,${t.accent},${t.accent2})}`;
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
    backgroundColor: getTheme(themeId).window,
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
  splash.webContents.on("dom-ready", () => {
    if (!splash.isDestroyed()) splash.webContents.insertCSS(splashThemeCss(getTheme(themeId))).catch(() => {});
  });
  splash.loadFile(path.join(__dirname, "splash.html")).catch((error) => {
    // Expected when the CRM is ready before the splash finishes loading.
    if (!splash.isDestroyed()) console.error("Unable to load splash screen:", error);
  });
  splashWindow.once("ready-to-show", () => splashWindow?.show());
}

function reloadCrm() {
  const wc = crmContents();
  if (!wc) return;
  const current = wc.getURL();
  // After a failed load the page URL may be empty or a non-CRM address.
  if (isCrmUrl(current)) {
    wc.reload();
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
      const wc = crmContents();
      if (!wc) return false;
      await wc.loadURL(url);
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
    // PDF and Word files from the CRM open in the app's reader (Settings menu).
    if (tools?.openCrmFile(contents, url)) return { action: "deny" };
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
    if (contents.getURL().startsWith(TOOLS_ORIGIN + "/")) return; // tool windows guard themselves (tools.js)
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
    getCrmContents: crmContents,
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

const CRM_WEB_PREFERENCES = Object.freeze({
  contextIsolation: true,
  nodeIntegration: false,
  sandbox: true,
  webviewTag: false,
  // window.itolDesktop: Windows notifications and update status for the CRM pages
  preload: path.join(__dirname, "crm-preload.js")
});

/** Windows draws its own minimise / maximise / close buttons over our title bar in these colours. */
function titleBarOverlayFor(theme) {
  return { color: theme.bar, symbolColor: theme.text, height: TITLEBAR_HEIGHT };
}

/** Put the CRM under the title bar (or over the whole window in full screen). */
function layoutViews() {
  if (!mainWindow || mainWindow.isDestroyed() || !crmView) return;
  const { width, height } = mainWindow.getContentBounds();
  const top = mainWindow.isFullScreen() ? 0 : TITLEBAR_HEIGHT;
  crmView.setBounds({ x: 0, y: top, width, height: Math.max(0, height - top) });
}

/** Send the title bar what it shows: theme, page title, loading, back/forward. */
function sendTitleBarState(extra = {}) {
  if (!titleBarReady || !mainWindow || mainWindow.isDestroyed()) return;
  const wc = crmContents();
  const history = wc?.navigationHistory;
  mainWindow.webContents.send("itol-tb:state", {
    theme: publicTheme(getTheme(themeId)),
    title: wc ? (wc.getTitle() || "").replace(/\s+/g, " ").trim().slice(0, 140) : "",
    loading: wc ? wc.isLoading() : false,
    canGoBack: Boolean(history?.canGoBack()),
    canGoForward: Boolean(history?.canGoForward()),
    focused: mainWindow.isFocused(),
    ...extra
  });
}

/** Change the window theme everywhere and remember it. */
function setTheme(id) {
  if (!isThemeId(id)) return;
  themeId = id;
  saveThemeId(THEME_PATH, id);
  const theme = getTheme(id);
  logger.event("info", "app", `Window theme: ${theme.name}`);
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.setBackgroundColor(theme.window);
    if (typeof mainWindow.setTitleBarOverlay === "function") {
      try { mainWindow.setTitleBarOverlay(titleBarOverlayFor(theme)); } catch { /* not supported on this system */ }
    }
  }
  buildApplicationMenu();
  sendTitleBarState();
  tools?.broadcastTheme();
}

function themeMenuItems() {
  return THEMES.map((t) => ({
    label: t.name,
    type: "radio",
    checked: t.id === themeId,
    click: () => setTheme(t.id)
  }));
}

/** Messages from the title bar page only. */
function isTitleBarSender(event) {
  if (!mainWindow || mainWindow.isDestroyed() || event.sender !== mainWindow.webContents) return false;
  const frameUrl = event.senderFrame?.url || event.sender.getURL();
  return frameUrl.startsWith("file:") && frameUrl.endsWith("/titlebar.html");
}

function setupTitleBarBridge() {
  ipcMain.handle("itol-tb:menu", (event, name, x, y) => {
    if (!isTitleBarSender(event)) return;
    buildApplicationMenu(); // fresh labels (page zoom, recent documents)
    const item = Menu.getApplicationMenu()?.items.find((i) => i.label === name);
    if (!item?.submenu) return;
    return new Promise((resolve) => item.submenu.popup({ window: mainWindow, x, y, callback: resolve }));
  });
  ipcMain.handle("itol-tb:theme-menu", (event, x, y) => {
    if (!isTitleBarSender(event)) return;
    return new Promise((resolve) => Menu.buildFromTemplate(themeMenuItems()).popup({ window: mainWindow, x, y, callback: resolve }));
  });
  ipcMain.on("itol-tb:nav", (event, action) => {
    if (!isTitleBarSender(event)) return;
    const history = crmContents()?.navigationHistory;
    if (action === "back" && history?.canGoBack()) history.goBack();
    else if (action === "forward" && history?.canGoForward()) history.goForward();
    else if (action === "reload") reloadCrm();
  });
  ipcMain.on("itol-tb:maximize", (event) => {
    if (!isTitleBarSender(event)) return;
    if (mainWindow.isMaximized()) mainWindow.unmaximize(); else mainWindow.maximize();
  });
  ipcMain.on("itol-tb:ready", (event) => {
    if (!isTitleBarSender(event)) return;
    titleBarReady = true;
    sendTitleBarState();
  });
}

async function createWindow() {
  const { isMaximized, ...savedBounds } = readWindowState();
  const theme = getTheme(themeId);
  titleBarReady = false;
  mainWindow = new BrowserWindow({
    ...savedBounds,
    minWidth: 1100,
    minHeight: 720,
    show: false,
    backgroundColor: theme.window,
    title: APP_TITLE,
    icon: APP_ICON,
    // Our own title bar (titlebar.html); Windows still draws the window buttons.
    titleBarStyle: "hidden",
    titleBarOverlay: titleBarOverlayFor(theme),
    autoHideMenuBar: true,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webviewTag: false,
      preload: path.join(__dirname, "titlebar-preload.js")
    }
  });
  // The menu lives in the title bar; its keyboard shortcuts still work.
  mainWindow.setMenuBarVisibility(false);

  crmView = new WebContentsView({ webPreferences: { ...CRM_WEB_PREFERENCES } });
  crmView.setBackgroundColor("#ffffff");
  mainWindow.contentView.addChildView(crmView);
  layoutViews();
  const crm = crmView.webContents;

  for (const evt of ["resize", "maximize", "unmaximize", "enter-full-screen", "leave-full-screen", "restore"]) {
    mainWindow.on(evt, layoutViews);
  }
  mainWindow.on("focus", () => { sendTitleBarState(); crmContents()?.focus(); });
  mainWindow.on("blur", () => sendTitleBarState());
  crm.on("page-title-updated", () => sendTitleBarState());
  crm.on("did-start-loading", () => sendTitleBarState({ loading: true }));
  crm.on("did-stop-loading", () => sendTitleBarState({ loading: false }));
  crm.on("did-navigate", () => sendTitleBarState());
  crm.on("did-navigate-in-page", () => sendTitleBarState());

  mainWindow.loadFile(path.join(__dirname, "titlebar.html")).catch((error) => {
    logger.event("error", "app", `Title bar failed to load: ${error?.message || error}`);
  });

  // Keep the application name in the title bar rather than each page title.
  mainWindow.on("page-title-updated", (event) => event.preventDefault());

  // Hidden shortcut for the developer debug window (PIN protected).
  crm.on("before-input-event", (event, input) => {
    if (isDebugShortcut(input) && debugController) {
      event.preventDefault();
      debugController.open();
    }
  });

  // Page loads, failures and hangs for the debug window and log file.
  const navStarted = new Map();
  crm.on("did-start-navigation", (event, legacyUrl, _inPlace, legacyMainFrame) => {
    const isMainFrame = event.isMainFrame ?? legacyMainFrame;
    if (isMainFrame && !(event.isSameDocument)) navStarted.set("main", { url: event.url ?? legacyUrl, at: performance.now() });
  });
  crm.on("did-finish-load", () => {
    const nav = navStarted.get("main");
    const url = crm.getURL() || "";
    logger.event("info", "page", `Loaded ${sanitizeUrl(url)}`, nav ? { ms: Math.round(performance.now() - nav.at) } : undefined);
  });
  crm.on("did-fail-load", (_event, errorCode, errorDescription, validatedURL, isMainFrame) => {
    if (errorCode === ERR_ABORTED) return;
    logger.event(isMainFrame ? "error" : "warning", "page", `${isMainFrame ? "Page" : "Frame"} failed to load: ${errorDescription} (${errorCode}) ${sanitizeUrl(validatedURL)}`);
  });
  crm.on("render-process-gone", (_event, details) => {
    if (details.reason !== "clean-exit") logger.event("error", "page", `CRM page process ended: ${details.reason}`, { exitCode: details.exitCode });
  });
  mainWindow.on("unresponsive", () => logger.event("error", "page", "The CRM window stopped responding"));
  mainWindow.on("responsive", () => logger.event("info", "page", "The CRM window is responding again"));

  // Show the window once the first CRM page has drawn (the splash covers the wait).
  const showMain = () => {
    closeSplash();
    if (!mainWindow || mainWindow.isDestroyed() || mainWindow.isVisible()) return;
    if (isMaximized) mainWindow.maximize();
    mainWindow.show();
    crmContents()?.focus();
  };
  crm.once("did-finish-load", showMain);
  crm.once("did-fail-load", (_event, errorCode, _desc, _url, isMainFrame) => {
    if (isMainFrame && errorCode !== ERR_ABORTED) showMain();
  });

  // Loss of connection after start-up: offer to retry instead of leaving a blank page.
  crm.on("did-fail-load", async (_event, errorCode, errorDescription, validatedURL, isMainFrame) => {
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
        crm.loadURL(isCrmUrl(validatedURL) ? validatedURL : CRM_URL).catch(() => {});
      }
    } finally {
      loadErrorDialogOpen = false;
    }
  });

  crm.on("render-process-gone", async (_event, details) => {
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

  mainWindow.on("close", (event) => {
    saveWindowState();
    if (appSettings.closeToTray && tray && !isQuitting) {
      // Keep running in the tray (Settings menu or tray menu); Quit really quits.
      event.preventDefault();
      mainWindow.hide();
      if (!trayHintShown && process.platform === "win32") {
        trayHintShown = true;
        try {
          tray.displayBalloon({ iconType: "info", title: APP_TITLE, content: "Still running here, so you keep getting alerts. Right-click the icon and choose Quit to close it." });
        } catch {
          // balloons are optional
        }
      }
    }
  });
  mainWindow.on("closed", () => {
    // The pop-up and recorder must not keep the app running once the main window is gone.
    alertPopup?.destroy();
    recorder?.destroy();
    mainWindow = null;
    crmView = null;
    titleBarReady = false;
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
      crmContents()?.send("itol:update-status", status);
    },
    beforeInstall: () => {
      isQuitting = true;
      saveWindowState();
    }
  });
}

/** Bring the main window to the front, optionally opening a CRM link in it. */
/**
 * Help → Record a problem (desktop/recorder/): record the CRM window and send
 * it to support as a ticket. Needs a signed-in CRM page in the main window.
 */
function setupRecorder() {
  recorder = createRecorder({
    BrowserWindow,
    ipcMain,
    desktopCapturer,
    session,
    parent: () => mainWindow,
    icon: APP_ICON,
    crmOrigin,
    currentUrl: () => crmContents()?.getURL() || "",
    appVersion: app.getVersion(),
    platform: `${process.platform} ${process.getSystemVersion?.() || ""}`.trim(),
    logSnapshot: () => logger.snapshot(),
    fetch: (url, init) => session.defaultSession.fetch(url, init),
    openTicket: (url) => showMainWindow(url),
    logger,
  });
}

function openRecorder() {
  if (!mainWindow || mainWindow.isDestroyed() || !isCrmUrl(crmContents()?.getURL() || "")) {
    showMessage({
      type: "info",
      title: "Record a problem",
      message: "Open the CRM first",
      detail: "Sign in to the CRM in the main window, go to the page with the problem, then choose Help → Record a problem.",
      icon: APP_ICON,
    });
    return;
  }
  if (mainWindow.isMinimized()) mainWindow.restore();
  mainWindow.show();
  recorder?.open();
}

function showMainWindow(url) {
  if (!mainWindow || mainWindow.isDestroyed()) {
    if (url) startUrl = url;
    createSplashWindow();
    createWindow().catch(handleFatalError);
    return;
  }
  if (mainWindow.isMinimized()) mainWindow.restore();
  mainWindow.show();
  mainWindow.focus();
  if (url && isCrmUrl(url)) crmContents()?.loadURL(url).catch(() => {});
}

/** Ask the CRM page to do something with an alert (the page has the login and CSRF token). */
function sendTrayAction(op, id) {
  crmContents()?.send("itol:tray-action", { op, id });
}

function setCloseToTray(on) {
  updateSettings((s) => ({ ...s, closeToTray: Boolean(on) }));
  refreshTray();
  logger.event("info", "app", `Keep running in the tray: ${on ? "on" : "off"}`);
}

function setAlertsPaused(on) {
  alertsPausedUntil = on ? Date.now() + PAUSE_MS : 0;
  refreshTray();
}

/** An action from the pop-up or the tray menu on one alert. */
function alertAction(op, alert) {
  if (op === "open") {
    snoozes.forget(alert.id);
    showMainWindow(alert.url || CRM_URL);
    sendTrayAction("read", alert.id);
  } else if (op === "read") {
    snoozes.forget(alert.id);
    sendTrayAction("read", alert.id);
  } else if (op === "snooze") {
    snoozes.snooze(alert.id);
  }
}

function makeTrayImages() {
  const size = 32;
  const base = nativeImage.createFromPath(path.join(__dirname, "assets", "icon.png")).resize({ width: size, height: size, quality: "best" });
  const plain = nativeImage.createFromBitmap(base.toBitmap(), { width: size, height: size, scaleFactor: 2 });
  const dot = nativeImage.createFromBitmap(addDot(base.toBitmap(), size), { width: size, height: size, scaleFactor: 2 });
  const overlay = nativeImage.createFromBitmap(dotBitmap(16), { width: 16, height: 16 });
  return { plain, dot, overlay };
}

function refreshTray() {
  if (!tray || tray.isDestroyed()) return;
  const unread = trayState.unread;
  tray.setImage(unread > 0 ? trayImages.dot : trayImages.plain);
  tray.setToolTip(tooltipText(unread, alertsPausedUntil));
  tray.setContextMenu(Menu.buildFromTemplate(trayMenuTemplate(
    { state: trayState, pausedUntil: alertsPausedUntil, closeToTray: appSettings.closeToTray },
    {
      openCrm: () => showMainWindow(),
      openAlert: (id) => {
        const alert = trayState.items.find((a) => a.id === id);
        if (alert) alertAction("open", alert);
      },
      pause: () => setAlertsPaused(true),
      resume: () => setAlertsPaused(false),
      setCloseToTray,
      quit: () => {
        isQuitting = true;
        app.quit();
      },
    }
  )));
  if (process.platform === "win32" && mainWindow && !mainWindow.isDestroyed()) {
    try {
      mainWindow.setOverlayIcon(unread > 0 ? trayImages.overlay : null, unread > 0 ? `${unread} unread alerts` : "");
    } catch {
      // the overlay is optional
    }
  }
}

function setupTray() {
  try {
    trayImages = makeTrayImages();
    tray = new Tray(trayImages.plain);
    tray.on("click", () => showMainWindow());
    tray.on("double-click", () => showMainWindow());
    refreshTray();
  } catch (error) {
    tray = null;
    logger.event("warning", "app", `Tray icon unavailable: ${error.message}`);
  }
  alertPopup = createAlertPopup({ BrowserWindow, screen, ipcMain, icon: APP_ICON, onAction: alertAction });
  // Snoozed alerts come back after an hour if they are still unread.
  setInterval(() => {
    const due = snoozes.due();
    if (!due.length || isPaused(alertsPausedUntil) || !appSettings.notifications) return;
    const back = trayState.items.filter((a) => a.unread && due.includes(a.id));
    if (back.length) alertPopup.show(back);
  }, 30 * 1000).unref?.();
}

/** True only for calls from the main window while it shows a CRM page. */
function isTrustedSender(event) {
  const wc = crmContents();
  if (!wc || event.sender !== wc) return false;
  const frameUrl = event.senderFrame?.url || event.sender.getURL();
  return isCrmUrl(frameUrl);
}

/** IPC behind window.itolDesktop (desktop/crm-preload.js). */
function setupDesktopBridge() {
  const allowNotification = createRateLimiter(5, 60 * 1000);

  ipcMain.handle("itol:notify", (event, payload) => {
    if (!isTrustedSender(event) || !Notification.isSupported() || !appSettings.notifications) return false;
    const note = sanitizeNotification(payload, CRM_URL);
    if (!note || !allowNotification()) return false;
    const toast = new Notification({ title: note.title, body: note.body, icon: APP_ICON, silent: false });
    toast.on("click", () => {
      if (!mainWindow || mainWindow.isDestroyed()) return;
      if (mainWindow.isMinimized()) mainWindow.restore();
      mainWindow.show();
      mainWindow.focus();
      if (note.url) crmContents()?.loadURL(note.url).catch(() => {});
    });
    toast.show();
    return true;
  });

  // The Alerts bell's state, for the tray icon and menu.
  ipcMain.on("itol:tray-update", (event, payload) => {
    if (!isTrustedSender(event)) return;
    trayState = sanitizeTrayState(payload, CRM_URL);
    const stillUnread = new Set(trayState.items.filter((a) => a.unread).map((a) => a.id));
    // Alerts read elsewhere leave the pop-up (only those the page told us about).
    alertPopup?.remove(trayState.items.filter((a) => !stillUnread.has(a.id)).map((a) => a.id));
    refreshTray();
  });

  // New alerts: the pop-up with Open, Snooze 1 hour and Mark as read.
  const allowPopup = createRateLimiter(5, 60 * 1000);
  // Returns "page" when the CRM window is in front (the page shows its own
  // pop-up), true when the app's pop-up was shown, false when not.
  ipcMain.handle("itol:alerts-show", (event, payload, opts) => {
    if (!isTrustedSender(event)) return false;
    if (mainWindow && !mainWindow.isDestroyed() && mainWindow.isVisible() && !mainWindow.isMinimized() && mainWindow.isFocused()) return "page";
    if (!appSettings.notifications || isPaused(alertsPausedUntil) || !alertPopup) return false;
    const list = sanitizePopupAlerts(payload, CRM_URL).filter((a) => !snoozes.has(a.id));
    if (!list.length || !allowPopup()) return false;
    alertPopup.show(list, sanitizeTheme(opts?.theme));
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
  setupTools();
  await setupDebugWindow();
  setupUpdater();
  setupDesktopBridge();
  setupTitleBarBridge();
  setupTray();
  setupRecorder();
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

app.on("will-quit", () => tools?.cleanUp());

app.on("before-quit", () => {
  alertPopup?.destroy();
  recorder?.destroy();
  if (tray && !tray.isDestroyed()) tray.destroy();
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin" || isQuitting) app.quit();
});
