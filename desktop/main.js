const { app, BrowserWindow, dialog, shell } = require("electron");

let mainWindow;

// Keep the PHP application and database on the secured ITOL server.
const CRM_URL = process.env.ITOL_CRM_URL || "https://crm.itonlinelearning.com";
const crmOrigin = new URL(CRM_URL).origin;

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

  mainWindow.once("ready-to-show", () => mainWindow.show());
  mainWindow.on("closed", () => {
    mainWindow = null;
  });

  await mainWindow.loadURL(CRM_URL);
}

app.whenReady().then(async () => {
  try {
    if (!CRM_URL.startsWith("https://")) {
      throw new Error("The CRM address must use HTTPS.");
    }
    await createWindow();
  } catch (error) {
    dialog.showErrorBox(
      "ITOL Recruitment CRM could not connect",
      error.message + "\n\nCheck your internet connection and confirm the CRM server is available."
    );
    app.quit();
  }

  app.on("activate", async () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      await createWindow();
    }
  });
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") app.quit();
});
