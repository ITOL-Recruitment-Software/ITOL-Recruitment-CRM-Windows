"use strict";

/**
 * Diagnostics used by the developer debug window: system information,
 * step-by-step connection checks to the CRM server, details of the CRM page
 * and the server-side diagnostics endpoint.
 *
 * Nothing here changes data. Cookie and storage values are never read, only
 * their names and metadata.
 */

const dns = require("node:dns").promises;
const os = require("node:os");
const tls = require("node:tls");
const { sanitizeUrl } = require("./logger.js");

const elapsed = (start) => Math.round(performance.now() - start);

async function timed(name, fn) {
  const start = performance.now();
  try {
    const detail = await fn();
    return { name, ok: detail?.ok !== false, ms: elapsed(start), detail: detail?.text ?? detail ?? "" };
  } catch (error) {
    return { name, ok: false, ms: elapsed(start), detail: error?.message || String(error) };
  }
}

/** App, Electron and Windows details. */
async function systemInfo({ app, crmUrl, logger }) {
  let memory = null;
  try {
    const info = await process.getProcessMemoryInfo();
    memory = { privateMB: Math.round(info.private / 1024), residentMB: Math.round((info.residentSet || 0) / 1024) };
  } catch {
    // not available on every platform
  }
  const metrics = (app.getAppMetrics?.() || []).map((m) => ({
    type: m.type,
    pid: m.pid,
    cpu: Math.round((m.cpu?.percentCPUUsage || 0) * 10) / 10,
    memoryMB: Math.round((m.memory?.workingSetSize || 0) / 1024),
  }));
  return {
    app: {
      name: app.getName(),
      version: app.getVersion(),
      packaged: app.isPackaged,
      locale: app.getLocale(),
      uptimeMin: Math.round(process.uptime() / 60),
      crmUrl,
      userData: app.getPath("userData"),
      logFile: logger?.file || null,
    },
    versions: {
      electron: process.versions.electron,
      chrome: process.versions.chrome,
      node: process.versions.node,
      v8: process.versions.v8,
    },
    system: {
      platform: `${os.type()} ${os.release()}`,
      arch: os.arch(),
      cpu: `${os.cpus()[0]?.model || "unknown"} × ${os.cpus().length}`,
      memoryGB: `${(os.freemem() / 1024 ** 3).toFixed(1)} free of ${(os.totalmem() / 1024 ** 3).toFixed(1)}`,
      osUptimeH: Math.round(os.uptime() / 3600),
      hostname: os.hostname(),
    },
    mainProcessMemory: memory,
    processes: metrics,
  };
}

/** TLS handshake and certificate details for the CRM host. */
function tlsCheck(host, port) {
  return new Promise((resolve, reject) => {
    const socket = tls.connect({ host, port, servername: host, timeout: 10000 }, () => {
      const cert = socket.getPeerCertificate();
      const validTo = cert?.valid_to ? new Date(cert.valid_to) : null;
      const daysLeft = validTo ? Math.floor((validTo - Date.now()) / 86400000) : null;
      const result = {
        ok: socket.authorized && (daysLeft === null || daysLeft > 0),
        text: [
          socket.authorized ? "Certificate trusted" : `Certificate NOT trusted: ${socket.authorizationError}`,
          `protocol ${socket.getProtocol()}`,
          cert?.subject?.CN ? `for ${cert.subject.CN}` : "",
          cert?.issuer ? `issued by ${cert.issuer.O || cert.issuer.CN}` : "",
          validTo ? `expires ${validTo.toISOString().slice(0, 10)} (${daysLeft} days)` : "",
        ].filter(Boolean).join(" · "),
        daysLeft,
      };
      socket.end();
      resolve(result);
    });
    socket.on("timeout", () => { socket.destroy(); reject(new Error("TLS handshake timed out after 10 s")); });
    socket.on("error", reject);
  });
}

async function httpCheck(ses, url) {
  const res = await ses.fetch(url, { redirect: "manual", cache: "no-store" });
  const location = res.headers.get("location");
  const server = res.headers.get("server");
  return {
    ok: res.status < 500,
    text: `HTTP ${res.status}${location ? ` → ${sanitizeUrl(new URL(location, url).href)}` : ""}${server ? ` · server: ${server}` : ""}`,
  };
}

/** Step-by-step connection check: online, proxy, DNS, TLS, HTTP. */
async function connectivity({ crmUrl, ses, net }) {
  const url = new URL(crmUrl);
  const port = Number(url.port || 443);
  const steps = [];
  steps.push(await timed("Network available", async () => ({ ok: net.isOnline(), text: net.isOnline() ? "Windows reports a network connection" : "Windows reports no network connection" })));
  steps.push(await timed("Proxy", async () => ({ ok: true, text: await ses.resolveProxy(url.href) })));
  steps.push(await timed(`DNS lookup ${url.hostname}`, async () => {
    const addresses = await dns.lookup(url.hostname, { all: true });
    return { ok: addresses.length > 0, text: addresses.map((a) => a.address).join(", ") };
  }));
  steps.push(await timed(`Secure connection (TLS) ${url.hostname}:${port}`, () => tlsCheck(url.hostname, port)));
  steps.push(await timed("CRM home page", () => httpCheck(ses, url.href)));
  steps.push(await timed("CRM login page", () => httpCheck(ses, new URL("pages/Login.php", url.href).href)));
  return { at: new Date().toISOString(), ok: steps.every((s) => s.ok), steps };
}

/** Information about the CRM page currently open in the main window. */
async function pageInfo({ webContents, ses, crmUrl }) {
  if (!webContents || webContents.isDestroyed()) return { available: false };
  const info = {
    available: true,
    url: sanitizeUrl(webContents.getURL()),
    title: webContents.getTitle(),
    loading: webContents.isLoading(),
    crashed: webContents.isCrashed(),
    zoomPercent: Math.round(webContents.getZoomFactor() * 100),
    audible: webContents.isCurrentlyAudible(),
  };
  try {
    // Read-only snippet run in the page: timings and storage sizes, no values.
    info.page = await webContents.executeJavaScript(`(() => {
      const nav = performance.getEntriesByType('navigation')[0];
      const res = performance.getEntriesByType('resource');
      return {
        timing: nav ? {
          ttfbMs: Math.round(nav.responseStart - nav.requestStart),
          domReadyMs: Math.round(nav.domContentLoadedEventEnd - nav.startTime),
          loadMs: Math.round(nav.loadEventEnd - nav.startTime),
          transferKB: Math.round((nav.transferSize || 0) / 1024),
        } : null,
        resources: res.length,
        resourcesKB: Math.round(res.reduce((s, r) => s + (r.transferSize || 0), 0) / 1024),
        slowest: res.slice().sort((a, b) => b.duration - a.duration).slice(0, 5).map(r => ({ name: r.name.split('?')[0].slice(-120), ms: Math.round(r.duration) })),
        localStorageKeys: (() => { try { return localStorage.length; } catch { return null; } })(),
        sessionStorageKeys: (() => { try { return sessionStorage.length; } catch { return null; } })(),
        jsHeapMB: performance.memory ? Math.round(performance.memory.usedJSHeapSize / 1048576) : null,
        domNodes: document.getElementsByTagName('*').length,
        online: navigator.onLine,
      };
    })()`, false);
  } catch (error) {
    info.page = { error: error.message };
  }
  try {
    const cookies = await ses.cookies.get({ url: crmUrl });
    info.cookies = cookies.map((c) => ({
      name: c.name,
      domain: c.domain,
      path: c.path,
      secure: c.secure,
      httpOnly: c.httpOnly,
      sameSite: c.sameSite,
      session: c.session,
      expires: c.expirationDate ? new Date(c.expirationDate * 1000).toISOString() : null,
    }));
  } catch {
    info.cookies = [];
  }
  return info;
}

/**
 * Server-side diagnostics from actions/dev_diagnostics.php. Uses the CRM
 * login session; the server only answers for users with the developer role.
 */
async function serverDiagnostics({ crmUrl, ses }) {
  const url = new URL("actions/dev_diagnostics.php", crmUrl).href;
  const start = performance.now();
  const res = await ses.fetch(url, {
    cache: "no-store",
    headers: { Accept: "application/json", "X-ITOL-Debug": "1" },
  });
  const ms = elapsed(start);
  let body = null;
  try {
    body = await res.json();
  } catch {
    // not JSON (old server without the endpoint, PHP error page, login page)
  }
  if (res.status === 404) return { ok: false, status: 404, ms, error: "The server does not have actions/dev_diagnostics.php yet. Deploy it to enable server checks." };
  if (res.status === 401) return { ok: false, status: 401, ms, error: "Log in to the CRM in the main window first." };
  if (res.status === 403) return { ok: false, status: 403, ms, error: "The CRM account you are logged in with does not have the developer role." };
  if (!res.ok || !body) return { ok: false, status: res.status, ms, error: `Unexpected response from the server (HTTP ${res.status}).` };
  return { ok: true, status: res.status, ms, data: body };
}

module.exports = { systemInfo, connectivity, pageInfo, serverDiagnostics };
