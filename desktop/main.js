const { app, BrowserWindow, Menu, dialog, shell, screen, session } = require("electron");
const fs = require("node:fs");
const path = require("node:path");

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

let mainWindow = null;
let splashWindow = null;
let isQuitting = false;
let loadErrorDialogOpen = false;
let crmLoadInProgress = false; // loadCrm() reports its own failures

app.setAppUserModelId("com.itolrecruitment.crm");

// Only one copy of the app may run; a second launch focuses the first.
const hasSingleInstanceLock = app.requestSingleInstanceLock();
if (!hasSingleInstanceLock) {
  app.quit();
} else {
  app.on("second-instance", () => {
    if (!mainWindow || mainWindow.isDestroyed()) return;
    if (mainWindow.isMinimized()) mainWindow.restore();
    mainWindow.show();
    mainWindow.focus();
  });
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
      shell.openExternal(target.href).catch((error) => {
        console.error("Unable to open external link:", error);
      });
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
        {
          label: "Open ITOL CRM in Browser",
          click: () => openExternalSafely(CRM_URL)
        },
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
      await mainWindow.loadURL(CRM_URL);
      return true;
    } catch (error) {
      if (error && error.errno === ERR_ABORTED) {
        // Interrupted by a redirect or another navigation, not a failure.
        return true;
      }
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
    if (url.startsWith("file:") && contents.getURL().startsWith("file:")) return; // splash screen
    if (isCrmUrl(url)) return;
    event.preventDefault();
    openExternalSafely(url);
  };

  contents.on("will-navigate", (event, legacyUrl) => guardNavigation(event, event.url ?? legacyUrl));
  contents.on("will-redirect", (event, legacyUrl, _isInPlace, legacyIsMainFrame) => {
    const url = event.url ?? legacyUrl;
    const isMainFrame = event.isMainFrame ?? legacyIsMainFrame;
    if (isMainFrame) guardNavigation(event, url);
  });
  contents.on("will-attach-webview", (event) => event.preventDefault());
}

function configureSessionSecurity() {
  const ses = session.defaultSession;
  ses.setPermissionRequestHandler((contents, permission, callback, details) => {
    const origin = details?.requestingUrl || contents?.getURL() || "";
    callback(ALLOWED_PERMISSIONS.has(permission) && isCrmUrl(origin));
  });
  ses.setPermissionCheckHandler((contents, permission, requestingOrigin) => {
    return ALLOWED_PERMISSIONS.has(permission) && isCrmUrl(requestingOrigin);
  });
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
      webviewTag: false
    }
  });

  // Keep the application name in the title bar rather than each page title.
  mainWindow.on("page-title-updated", (event) => event.preventDefault());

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

async function startApp() {
  if (crmConfig.error) {
    dialog.showErrorBox("Invalid CRM address", crmConfig.error);
    app.quit();
    return;
  }

  configureSessionSecurity();
  buildApplicationMenu();
  createSplashWindow();
  await createWindow();

  app.on("activate", () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createSplashWindow();
      createWindow().catch(handleFatalError);
    }
  });
}

function handleFatalError(error) {
  console.error("Fatal start-up error:", error);
  closeSplash();
  dialog.showErrorBox("ITOL Recruitment CRM", `The application could not start.\n\n${error?.stack || error}`);
  isQuitting = true;
  app.quit();
}

app.on("web-contents-created", (_event, contents) => hardenWebContents(contents));

if (hasSingleInstanceLock) {
  app.whenReady().then(startApp).catch(handleFatalError);
}

app.on("before-quit", () => {
  isQuitting = true;
  saveWindowState();
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin" || isQuitting) app.quit();
});
