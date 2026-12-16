const { app, BrowserWindow, Menu, dialog, shell, screen } = require("electron");
const fs = require("node:fs");
const path = require("node:path");

const CRM_URL = process.env.ITOL_CRM_URL || "https://crm.itonlinelearning.com";
const crmOrigin = new URL(CRM_URL).origin;
const WINDOW_STATE_PATH = path.join(app.getPath("userData"), "window-state.json");

let mainWindow = null;
let splashWindow = null;
let isQuitting = false;

app.setAppUserModelId("com.itolrecruitment.crm");

function readWindowState() {
  const fallback = { width: 1440, height: 920 };
  try {
    const saved = JSON.parse(fs.readFileSync(WINDOW_STATE_PATH, "utf8"));
    if (!Number.isFinite(saved.width) || !Number.isFinite(saved.height)) return fallback;

    const displays = screen.getAllDisplays();
    const visible = displays.some((display) => {
      const area = display.workArea;
      const left = saved.x ?? area.x;
      const top = saved.y ?? area.y;
      return left < area.x + area.width &&
        left + saved.width > area.x &&
        top < area.y + area.height &&
        top + saved.height > area.y;
    });

    return {
      width: Math.max(1100, Math.min(saved.width, 2400)),
      height: Math.max(720, Math.min(saved.height, 1600)),
      ...(visible && Number.isFinite(saved.x) && Number.isFinite(saved.y)
        ? { x: saved.x, y: saved.y }
        : {})
    };
  } catch {
    return fallback;
  }
}

function saveWindowState() {
  if (!mainWindow || mainWindow.isDestroyed() || mainWindow.isMinimized() || mainWindow.isFullScreen()) return;
  try {
    fs.mkdirSync(path.dirname(WINDOW_STATE_PATH), { recursive: true });
    fs.writeFileSync(WINDOW_STATE_PATH, JSON.stringify(mainWindow.getBounds(), null, 2));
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
        { label: "Reload CRM", accelerator: "CmdOrCtrl+R", click: () => mainWindow?.webContents.reload() },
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
          click: () => shell.openExternal(CRM_URL)
        },
        {
          label: "About ITOL Recruitment CRM",
          click: () => dialog.showMessageBox(mainWindow, {
            type: "info",
            title: "About ITOL Recruitment CRM",
            message: "ITOL Recruitment CRM",
            detail: `Windows desktop application\\nVersion ${app.getVersion()}\\n\\nThe CRM runs securely on the ITOL server.`
          })
        }
      ]
    }
  ];

  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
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
    title: "ITOL Recruitment CRM",
    alwaysOnTop: true
  });

  splashWindow.loadFile(path.join(__dirname, "splash.html"));
  splashWindow.once("ready-to-show", () => splashWindow?.show());
}

async function createWindow() {
  const savedBounds = readWindowState();
  mainWindow = new BrowserWindow({
    ...savedBounds,
    minWidth: 1100,
    minHeight: 720,
    show: false,
    backgroundColor: "#101820",
    title: "ITOL Recruitment CRM",
    autoHideMenuBar: false,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webviewTag: false
    }
  });

  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    try {
      const target = new URL(url);
      if (target.protocol === "https:" || target.protocol === "mailto:") {
        shell.openExternal(url);
      }
    } catch {
      // Ignore malformed or unsupported external URLs.
    }
    return { action: "deny" };
  });

  mainWindow.webContents.on("will-navigate", (event, url) => {
    try {
      if (new URL(url).origin !== crmOrigin) {
        event.preventDefault();
        shell.openExternal(url);
      }
    } catch {
      event.preventDefault();
    }
  });

  mainWindow.once("ready-to-show", () => {
    if (splashWindow && !splashWindow.isDestroyed()) splashWindow.close();
    mainWindow?.show();
  });

  mainWindow.on("close", saveWindowState);
  mainWindow.on("closed", () => {
    mainWindow = null;
  });

  try {
    await mainWindow.loadURL(CRM_URL);
  } catch (error) {
    if (splashWindow && !splashWindow.isDestroyed()) splashWindow.close();
    const result = await dialog.showMessageBox(mainWindow, {
      type: "error",
      title: "Unable to connect to ITOL CRM",
      message: "The ITOL Recruitment CRM could not be opened.",
      detail: `${error.message}\\n\\nCheck your internet connection and confirm the CRM server is available.`,
      buttons: ["Retry", "Close"],
      defaultId: 0,
      cancelId: 1
    });
    if (result.response === 0 && mainWindow && !mainWindow.isDestroyed()) {
      await mainWindow.loadURL(CRM_URL);
      return;
    }
    isQuitting = true;
    app.quit();
  }
}

app.whenReady().then(async () => {
  if (!CRM_URL.startsWith("https://")) {
    dialog.showErrorBox("Secure connection required", "The CRM address must use HTTPS.");
    app.quit();
    return;
  }

  buildApplicationMenu();
  createSplashWindow();
  await createWindow();

  app.on("activate", async () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createSplashWindow();
      await createWindow();
    }
  });
});

app.on("before-quit", () => {
  isQuitting = true;
  saveWindowState();
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin" || isQuitting) app.quit();
});
