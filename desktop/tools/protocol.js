"use strict";

/**
 * The itol-tools:// address the app's own tools load from (PDF reader, Word
 * reader, Paint). Nothing here is reachable from the CRM pages or the web.
 *
 *   itol-tools://app/tools/<page>     desktop/tools/*.html|css|js
 *   itol-tools://app/pdfjs/<path>     desktop/vendor/pdfjs (PDF.js, see tools/fetch-pdfjs.js)
 *   itol-tools://app/vendor/<name>    whitelisted library files (Word reader)
 *   itol-tools://app/doc/<token>      a document the person chose to open
 *
 * Documents are only reachable by an unguessable token that the main process
 * hands out when the person opens a file (or a CRM file download finishes);
 * the pages never see or send file paths.
 */

const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");

const SCHEME = "itol-tools";
const HOST = "app";
const ORIGIN = `${SCHEME}://${HOST}`;

const TYPES = {
  ".html": "text/html; charset=utf-8",
  ".css": "text/css; charset=utf-8",
  ".js": "text/javascript; charset=utf-8",
  ".mjs": "text/javascript; charset=utf-8",
  ".json": "application/json; charset=utf-8",
  ".ftl": "text/plain; charset=utf-8",
  ".svg": "image/svg+xml",
  ".png": "image/png",
  ".gif": "image/gif",
  ".wasm": "application/wasm",
  ".bcmap": "application/octet-stream",
  ".pfb": "application/octet-stream",
  ".ttf": "font/ttf",
  ".otf": "font/otf",
  ".icc": "application/octet-stream",
  ".pdf": "application/pdf",
  ".docx": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  ".doc": "application/msword",
};

// Pages of our own: no remote code, no plugins, no framing.
const CSP = [
  "default-src 'self'",
  "script-src 'self' 'wasm-unsafe-eval'",
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data: blob:",
  "font-src 'self' data: blob:",
  "connect-src 'self' data: blob:",
  "worker-src 'self' blob:",
  "media-src 'self' blob:",
  "object-src 'none'",
  "base-uri 'none'",
  "form-action 'none'",
  "frame-ancestors 'none'",
].join("; ");

/** Call before app is ready. */
function registerScheme(protocol) {
  protocol.registerSchemesAsPrivileged([
    { scheme: SCHEME, privileges: { standard: true, secure: true, supportFetchAPI: true, stream: true } },
  ]);
}

/** Documents opened this session: token -> { path, name, kind }. */
function createDocRegistry() {
  const byToken = new Map();
  return {
    add(filePath, extra = {}) {
      const token = crypto.randomBytes(16).toString("hex");
      byToken.set(token, { path: filePath, name: path.basename(filePath), kind: docKind(filePath), ...extra });
      return token;
    },
    get(token) {
      return typeof token === "string" && /^[0-9a-f]{32}$/.test(token) ? byToken.get(token) || null : null;
    },
    delete(token) { byToken.delete(token); },
    entries() { return [...byToken.values()]; },
  };
}

/** "pdf", "docx", "doc" or "" from a file name. */
function docKind(name) {
  const ext = path.extname(String(name || "")).toLowerCase();
  return ext === ".pdf" ? "pdf" : ext === ".docx" ? "docx" : ext === ".doc" ? "doc" : "";
}

/** A file inside `root`, or null when the path would leave it. */
function inside(root, rel) {
  if (typeof rel !== "string" || rel.includes("\0")) return null;
  const full = path.resolve(root, "." + path.posix.sep + rel);
  const base = path.resolve(root) + path.sep;
  return full.startsWith(base) ? full : null;
}

/**
 * Work out what an itol-tools:// URL refers to.
 * Returns { file, type, html } | { doc } | null.
 */
function resolveRequest(rawUrl, { toolsDir, pdfjsDir, vendor = {}, docs }) {
  let url;
  try { url = new URL(rawUrl); } catch { return null; }
  if (url.protocol !== SCHEME + ":" || url.host !== HOST) return null;
  let p;
  try { p = decodeURIComponent(url.pathname); } catch { return null; }

  let m;
  if ((m = /^\/tools\/([a-z0-9-]+\.(?:html|css|js))$/.exec(p))) {
    const file = inside(toolsDir, m[1]);
    return file ? { file, type: TYPES[path.extname(file)], html: file.endsWith(".html") } : null;
  }
  if ((m = /^\/pdfjs\/(.+)$/.exec(p))) {
    const file = inside(pdfjsDir, m[1]);
    const type = file && TYPES[path.extname(file).toLowerCase()];
    return file && type ? { file, type, html: file.endsWith(".html") } : null;
  }
  if ((m = /^\/vendor\/([a-z0-9.-]+)$/.exec(p))) {
    const file = Object.prototype.hasOwnProperty.call(vendor, m[1]) ? vendor[m[1]] : null;
    return file ? { file, type: TYPES[path.extname(file).toLowerCase()] || "application/octet-stream", html: false } : null;
  }
  if ((m = /^\/doc\/([0-9a-f]{32})$/.exec(p))) {
    const doc = docs && docs.get(m[1]);
    return doc ? { doc } : null;
  }
  return null;
}

/** Serve itol-tools:// with protocol.handle (Electron 25+). */
function handleScheme(protocol, options) {
  protocol.handle(SCHEME, async (request) => {
    const target = resolveRequest(request.url, options);
    if (!target) return new Response("Not found", { status: 404 });
    try {
      if (target.doc) {
        const data = await fs.promises.readFile(target.doc.path);
        return new Response(data, {
          headers: {
            "Content-Type": TYPES[path.extname(target.doc.path).toLowerCase()] || "application/octet-stream",
            "Cache-Control": "no-store",
            "X-Content-Type-Options": "nosniff",
          },
        });
      }
      const data = await fs.promises.readFile(target.file);
      const headers = { "Content-Type": target.type, "X-Content-Type-Options": "nosniff" };
      if (target.html) headers["Content-Security-Policy"] = CSP;
      return new Response(data, { headers });
    } catch {
      return new Response("Not found", { status: 404 });
    }
  });
}

module.exports = { SCHEME, HOST, ORIGIN, CSP, registerScheme, createDocRegistry, docKind, resolveRequest, handleScheme, inside };
