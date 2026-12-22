#!/usr/bin/env node
/**
 * Download Mozilla PDF.js (the PDF reader inside Firefox, Apache-2.0) into
 * desktop/vendor/pdfjs/ for the desktop app's PDF reader (desktop/tools/).
 *
 * Runs after `npm install` / `npm ci` (package.json "postinstall"). The
 * download is pinned to one version and checked against its SHA-256, so a
 * changed or tampered file stops the install. Only the files the reader
 * needs are kept (no source maps, debugger or sample PDF; English only).
 *
 * To update PDF.js: change VERSION and SHA256 below (sha256 of the release's
 * pdfjs-<version>-dist.zip), run `npm run fetch:pdfjs`, then test the reader.
 */
"use strict";

const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const zlib = require("node:zlib");

const VERSION = "6.5.438";
const SHA256 = "fcbe9ba21d9911843e3502adc178a7f549a524a4055f887bedc942e5490c6ba1";
const URL_ = `https://github.com/mozilla/pdf.js/releases/download/v${VERSION}/pdfjs-${VERSION}-dist.zip`;
const OUT = path.join(__dirname, "..", "desktop", "vendor", "pdfjs");
const STAMP = path.join(OUT, ".version");
const LOCALES = ["en-gb", "en-us"];

/** Which files from the zip to keep. */
function wanted(name) {
  if (name.endsWith("/") || name.endsWith(".map")) return false;
  if (name === "LICENSE") return true;
  if (["build/pdf.mjs", "build/pdf.worker.mjs", "build/pdf.sandbox.mjs"].includes(name)) return true;
  if (["web/viewer.html", "web/viewer.css", "web/viewer.mjs"].includes(name)) return true;
  if (/^web\/(images|cmaps|standard_fonts|wasm|iccs)\//.test(name)) return true;
  if (name === "web/locale/locale.json") return true;
  const m = /^web\/locale\/([^/]+)\//.exec(name);
  return Boolean(m && LOCALES.includes(m[1].toLowerCase()));
}

/** Minimal reader for a plain (non-zip64) zip archive. */
function* zipEntries(buf) {
  let eocd = -1;
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 65557); i--) {
    if (buf.readUInt32LE(i) === 0x06054b50) { eocd = i; break; }
  }
  if (eocd < 0) throw new Error("not a zip file");
  const count = buf.readUInt16LE(eocd + 10);
  let p = buf.readUInt32LE(eocd + 16);
  for (let n = 0; n < count; n++) {
    if (buf.readUInt32LE(p) !== 0x02014b50) throw new Error("bad zip directory");
    const method = buf.readUInt16LE(p + 10);
    const compSize = buf.readUInt32LE(p + 20);
    const size = buf.readUInt32LE(p + 24);
    const nameLen = buf.readUInt16LE(p + 28);
    const extraLen = buf.readUInt16LE(p + 30);
    const commentLen = buf.readUInt16LE(p + 32);
    const local = buf.readUInt32LE(p + 42);
    const name = buf.toString("utf8", p + 46, p + 46 + nameLen);
    p += 46 + nameLen + extraLen + commentLen;
    yield {
      name,
      read() {
        if (buf.readUInt32LE(local) !== 0x04034b50) throw new Error(`bad zip entry ${name}`);
        const start = local + 30 + buf.readUInt16LE(local + 26) + buf.readUInt16LE(local + 28);
        const raw = buf.subarray(start, start + compSize);
        const data = method === 0 ? raw : method === 8 ? zlib.inflateRawSync(raw) : null;
        if (!data || data.length !== size) throw new Error(`cannot unpack ${name}`);
        return data;
      },
    };
  }
}

/** Only English entries in locale.json, matching the files kept. */
function trimLocaleIndex(data) {
  const all = JSON.parse(data.toString("utf8"));
  const kept = {};
  for (const [lang, file] of Object.entries(all)) {
    if (LOCALES.some((l) => String(file).toLowerCase().startsWith(l + "/"))) kept[lang] = file;
  }
  return Buffer.from(JSON.stringify(kept));
}

async function main() {
  if (fs.existsSync(STAMP) && fs.readFileSync(STAMP, "utf8").trim() === VERSION) {
    console.log(`PDF.js ${VERSION} already in desktop/vendor/pdfjs`);
    return;
  }
  console.log(`Downloading PDF.js ${VERSION}…`);
  const res = await fetch(URL_);
  if (!res.ok) throw new Error(`download failed: HTTP ${res.status}`);
  const buf = Buffer.from(await res.arrayBuffer());
  const sum = crypto.createHash("sha256").update(buf).digest("hex");
  if (sum !== SHA256) throw new Error(`checksum mismatch: expected ${SHA256}, got ${sum}`);

  fs.rmSync(OUT, { recursive: true, force: true });
  let files = 0;
  for (const entry of zipEntries(buf)) {
    if (!wanted(entry.name)) continue;
    const dest = path.join(OUT, entry.name);
    if (!dest.startsWith(OUT + path.sep)) throw new Error(`unsafe path in zip: ${entry.name}`);
    let data = entry.read();
    if (entry.name === "web/locale/locale.json") data = trimLocaleIndex(data);
    fs.mkdirSync(path.dirname(dest), { recursive: true });
    fs.writeFileSync(dest, data);
    files++;
  }
  if (!fs.existsSync(path.join(OUT, "web", "viewer.html"))) throw new Error("viewer.html missing from the download");
  fs.writeFileSync(STAMP, VERSION);
  console.log(`PDF.js ${VERSION}: ${files} files in desktop/vendor/pdfjs`);
}

if (require.main === module) {
  main().catch((error) => {
    console.error(`PDF.js download failed: ${error.message}`);
    process.exit(1);
  });
}

module.exports = { wanted, zipEntries, trimLocaleIndex, VERSION, SHA256 };
