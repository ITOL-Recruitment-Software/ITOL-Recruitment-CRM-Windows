"use strict";

// Bridge for the Record a problem window (desktop/recorder/recorder.html).
// Only these calls reach the app; the main process checks each one comes
// from this window.
const { contextBridge, ipcRenderer } = require("electron");

contextBridge.exposeInMainWorld("itolRecorder", {
  state: (state) => ipcRenderer.invoke("itol-recorder:state", String(state)),
  send: (req) => ipcRenderer.invoke("itol-recorder:send", req),
  openTicket: (id) => ipcRenderer.invoke("itol-recorder:open-ticket", Number(id)),
  close: () => ipcRenderer.invoke("itol-recorder:close"),
  onProgress: (cb) => {
    ipcRenderer.removeAllListeners("itol-recorder:progress");
    ipcRenderer.on("itol-recorder:progress", (_event, p) => cb(p));
  },
});
