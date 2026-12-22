/**
 * Automatic updates for the Windows app.
 *
 * Uses electron-updater with the GitHub Releases of this repository (the
 * `publish` setting in package.json). Only PUBLISHED releases are offered:
 * the tag build makes a draft, and a person publishes it after testing
 * (docs/RELEASING.md), so untested builds never reach staff.
 *
 * Flow: check shortly after start-up and every few hours -> download in the
 * background -> ask "Restart now / Later". "Later" installs the update the
 * next time the app is closed. Help > Check for updates runs a check on demand
 * and reports the result.
 *
 * Everything the module needs is passed in, so it can be tested without
 * Electron (tests/desktop/updater.test.js).
 */
"use strict";

const FIRST_CHECK_DELAY_MS = 15 * 1000;
const CHECK_INTERVAL_MS = 4 * 60 * 60 * 1000;

/**
 * @param {object} options
 * @param {import("events").EventEmitter & {checkForUpdates: Function, quitAndInstall: Function}} options.autoUpdater
 * @param {{event: Function}} options.logger
 * @param {(options: object) => Promise<{response: number}>} options.showMessage
 * @param {string} options.currentVersion
 * @param {boolean} options.enabled          false in development (npm start) and unsupported builds
 * @param {(status: object) => void} [options.onStatus]  status changes, e.g. for the CRM page
 * @param {() => void} [options.beforeInstall]           called before quitting to install
 * @param {{setTimeout: Function, setInterval: Function, clearTimeout: Function, clearInterval: Function}} [options.timers]
 */
function createUpdater({ autoUpdater, logger, showMessage, currentVersion, enabled, onStatus, beforeInstall, timers = globalThis }) {
  let status = { state: enabled ? "idle" : "disabled", currentVersion, version: null, percent: null, error: null };
  let manualCheck = false;     // the user asked: report "up to date" and errors too
  let promptOpen = false;
  let promptedVersion = null;  // ask once per downloaded version
  let firstTimer = null;
  let intervalTimer = null;

  function setStatus(changes) {
    status = { ...status, ...changes };
    if (onStatus) {
      try {
        onStatus({ ...status });
      } catch (error) {
        logger.event("warning", "update", `Update status listener failed: ${error.message}`);
      }
    }
  }

  if (enabled) {
    autoUpdater.autoDownload = true;
    autoUpdater.autoInstallOnAppQuit = true;
    autoUpdater.allowPrerelease = false;
    autoUpdater.allowDowngrade = false;
    // electron-updater logs to console by default; route it to the app log.
    autoUpdater.logger = {
      info: (m) => logger.event("info", "update", String(m)),
      warn: (m) => logger.event("warning", "update", String(m)),
      error: (m) => logger.event("error", "update", String(m)),
      debug: () => {},
    };

    autoUpdater.on("checking-for-update", () => setStatus({ state: "checking", error: null }));

    autoUpdater.on("update-available", (info) => {
      logger.event("info", "update", `Update available: ${info?.version}`);
      setStatus({ state: "downloading", version: info?.version || null, percent: 0 });
    });

    autoUpdater.on("update-not-available", () => {
      setStatus({ state: "up-to-date", version: null, percent: null });
      if (manualCheck) {
        manualCheck = false;
        showMessage({
          type: "info",
          title: "No updates",
          message: "You have the latest version.",
          detail: `ITOL Recruitment CRM ${currentVersion}`,
        }).catch(() => {});
      }
    });

    autoUpdater.on("download-progress", (progress) => {
      const percent = Math.max(0, Math.min(100, Math.round(Number(progress?.percent) || 0)));
      if (percent !== status.percent) setStatus({ state: "downloading", percent });
    });

    autoUpdater.on("update-downloaded", (info) => {
      const version = info?.version || status.version;
      logger.event("info", "update", `Update ${version} downloaded`);
      setStatus({ state: "ready", version, percent: 100 });
      manualCheck = false;
      promptRestart(version);
    });

    autoUpdater.on("error", (error) => {
      const message = error?.message || String(error);
      logger.event("warning", "update", `Update check failed: ${message}`);
      setStatus({ state: "error", error: friendlyError(message) });
      if (manualCheck) {
        manualCheck = false;
        showMessage({
          type: "warning",
          title: "Update check failed",
          message: "Couldn't check for updates.",
          detail: `${friendlyError(message)}\n\nThe app keeps working; it will try again later.`,
        }).catch(() => {});
      }
    });
  }

  async function promptRestart(version) {
    if (promptOpen || promptedVersion === version) return;
    promptOpen = true;
    promptedVersion = version;
    try {
      const result = await showMessage({
        type: "info",
        title: "Update ready",
        message: `Version ${version} of ITOL Recruitment CRM is ready to install.`,
        detail: "Restart now to update. Any unsaved changes in the CRM will be lost.\n\nIf you choose Later, the update installs the next time you close the app.",
        buttons: ["Restart now", "Later"],
        defaultId: 0,
        cancelId: 1,
        noLink: true,
      });
      if (result?.response === 0) installNow();
    } catch (error) {
      logger.event("warning", "update", `Update prompt failed: ${error.message}`);
    } finally {
      promptOpen = false;
    }
  }

  function installNow() {
    if (status.state !== "ready") return false;
    logger.event("info", "update", `Restarting to install ${status.version}`);
    if (beforeInstall) beforeInstall();
    // isSilent=false shows the installer's progress; isForceRunAfter=true reopens the app.
    autoUpdater.quitAndInstall(false, true);
    return true;
  }

  async function check({ manual = false } = {}) {
    if (!enabled) {
      if (manual) {
        await showMessage({
          type: "info",
          title: "Updates",
          message: "Automatic updates are not available in this copy of the app.",
          detail: "Updates work in the installed app. Download the latest version from crm.itonlinelearning.com/download/windows/app.",
        }).catch(() => {});
      }
      return null;
    }
    if (status.state === "ready") {
      if (manual) {
        promptedVersion = null; // asked again on purpose: show the prompt again
        promptRestart(status.version);
      }
      return status.version;
    }
    if (status.state === "checking" || status.state === "downloading") {
      if (manual) {
        await showMessage({
          type: "info",
          title: "Updates",
          message: status.state === "downloading" ? `Downloading version ${status.version}…` : "Already checking for updates…",
          detail: "You'll be asked to restart when it's ready.",
        }).catch(() => {});
      }
      return null;
    }
    manualCheck = manual;
    try {
      await autoUpdater.checkForUpdates();
    } catch (error) {
      // The "error" event normally reports this; make sure a manual check hears about it.
      if (manualCheck) autoUpdater.emit("error", error);
    }
    return null;
  }

  function start() {
    if (!enabled) {
      logger.event("info", "update", "Automatic updates are off in this build");
      return;
    }
    firstTimer = timers.setTimeout(() => check(), FIRST_CHECK_DELAY_MS);
    intervalTimer = timers.setInterval(() => check(), CHECK_INTERVAL_MS);
  }

  function stop() {
    if (firstTimer) timers.clearTimeout(firstTimer);
    if (intervalTimer) timers.clearInterval(intervalTimer);
    firstTimer = intervalTimer = null;
  }

  return { start, stop, check, installNow, getStatus: () => ({ ...status }) };
}

/** Short, staff-friendly text for common update errors. */
function friendlyError(message) {
  const m = String(message || "");
  if (/ENOTFOUND|ECONNREFUSED|ETIMEDOUT|ECONNRESET|net::ERR_|getaddrinfo/i.test(m)) return "No connection to the update server.";
  if (/404|latest\.yml/i.test(m)) return "No published update was found.";
  if (/sha512|checksum/i.test(m)) return "The download was damaged; it will be downloaded again.";
  if (/signature|not signed|publisherName/i.test(m)) return "The update's digital signature could not be verified, so it was not installed.";
  return "Something went wrong while updating.";
}

module.exports = { createUpdater, friendlyError, FIRST_CHECK_DELAY_MS, CHECK_INTERVAL_MS };
