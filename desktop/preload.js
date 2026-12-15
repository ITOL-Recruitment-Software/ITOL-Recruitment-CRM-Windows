const { contextBridge } = require("electron");

contextBridge.exposeInMainWorld("itolDesktop", {
  platform: process.platform,
  appName: "ITOL Recruitment CRM",
  isDesktop: true
});
