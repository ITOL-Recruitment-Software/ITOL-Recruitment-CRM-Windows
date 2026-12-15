const { app, BrowserWindow, dialog, shell } = require("electron");
const path = require("node:path");
const fs = require("node:fs");
const { startPhpServer, stopPhpServer } = require("./php-server");

let mainWindow;
let server;
let isQuitting = false;

const crmRoot = app.isPackaged
  ? path.join(process.resourcesPath, "crm")
  : path.resolve(__dirname, "..");

const userConfigDirectory = path.join(app.getPath("userData"), "config");
const userEnvFile = path.join(userConfigDirectory, ".env");

fs.mkdirSync(userConfigDirectory, { recursive: true });
if (!fs.existsSync(userEnvFile)) {
  fs.copyFileSync(path.join(crmRoot, "config", ".env.example"), userEnvFile);
}
process.env.ITOL_CRM_ENV_FILE = userEnvFile;

async function createWindow() {
  mainWindow = new BrowserWindow({
    width: 1440,
    height: 920,
    minWidth: 1100,
    minHeight: 720,
    show: false,
    backgroundColor: "#101820",
    title: "ITOL Recruitment CRM",
    autoHideMenuBar: true,
    webPreferences: {
      preload: path.join(__dirname, "preload.js"),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true
    }
  });

  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    if (url.startsWith("https://") || url.startsWith("mailto:")) {
      shell.openExternal(url);
    }
    return { action: "deny" };
  });

  mainWindow.webContents.on("will-navigate", (event, url) => {
    if (!url.startsWith(server.url)) {
      event.preventDefault();
    }
  });

  mainWindow.once("ready-to-show", () => mainWindow.show());
  mainWindow.on("closed", () => {
    mainWindow = null;
  });

  await mainWindow.loadURL(server.url + "/pages/Login.php");
}

app.whenReady().then(async () => {
  try {
    server = await startPhpServer(crmRoot);
    await createWindow();
  } catch (error) {
    dialog.showErrorBox(
      "ITOL Recruitment CRM could not start",
      error.message + "\n\nCheck that PHP 8.0 or later is installed, or configure the bundled PHP runtime."
    );
    app.quit();
  }

  app.on("activate", async () => {
    if (BrowserWindow.getAllWindows().length === 0 && server) {
      await createWindow();
    }
  });
});

app.on("before-quit", async (event) => {
  if (isQuitting) return;
  event.preventDefault();
  isQuitting = true;
  try {
    await stopPhpServer(server);
  } finally {
    app.quit();
  }
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") app.quit();
});
