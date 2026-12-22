"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");
const { SCHEME, ORIGIN, CSP, createDocRegistry, docKind, resolveRequest, inside } = require("../../desktop/tools/protocol.js");
const { wanted, trimLocaleIndex } = require("../../tools/fetch-pdfjs.js");

const root = path.resolve("/srv/app");
const opts = (docs) => ({
  toolsDir: path.join(root, "tools"),
  pdfjsDir: path.join(root, "pdfjs"),
  vendor: { "jszip.min.js": path.join(root, "nm", "jszip.min.js") },
  docs,
});

test("the tools address is itol-tools://app", () => {
  assert.equal(SCHEME, "itol-tools");
  assert.equal(ORIGIN, "itol-tools://app");
  assert.match(CSP, /object-src 'none'/);
  assert.doesNotMatch(CSP, /'unsafe-eval'/); // wasm-unsafe-eval only
});

test("document kinds", () => {
  assert.equal(docKind("C:\\x\\CV.PDF"), "pdf");
  assert.equal(docKind("/x/cv.docx"), "docx");
  assert.equal(docKind("cv.doc"), "doc");
  assert.equal(docKind("cv.docm"), "");
  assert.equal(docKind(""), "");
});

test("tool pages and PDF.js files resolve inside their folders only", () => {
  const o = opts(createDocRegistry());
  const r = resolveRequest("itol-tools://app/tools/word.html", o);
  assert.equal(r.file, path.join(root, "tools", "word.html"));
  assert.equal(r.html, true);
  assert.match(r.type, /^text\/html/);
  assert.equal(resolveRequest("itol-tools://app/tools/tools.js", o).html, false);
  assert.equal(resolveRequest("itol-tools://app/tools/../main.js", o), null);
  assert.equal(resolveRequest("itol-tools://app/tools/%2e%2e%2fmain.js", o), null);
  assert.equal(resolveRequest("itol-tools://app/tools/protocol.test.js", o), null, "only simple names");
  assert.equal(resolveRequest("itol-tools://app/pdfjs/web/viewer.html", o).file, path.join(root, "pdfjs", "web", "viewer.html"));
  assert.equal(resolveRequest("itol-tools://app/pdfjs/build/pdf.worker.mjs", o).type, "text/javascript; charset=utf-8");
  assert.equal(resolveRequest("itol-tools://app/pdfjs/%2e%2e/%2e%2e/etc/passwd", o), null);
  assert.equal(resolveRequest("itol-tools://app/pdfjs/web/unknown.exe", o), null, "unknown types refused");
  assert.equal(resolveRequest("itol-tools://other/tools/word.html", o), null, "other host");
  assert.equal(resolveRequest("https://app/tools/word.html", o), null, "other scheme");
  assert.equal(resolveRequest("not a url", o), null);
});

test("library files only from the whitelist", () => {
  const o = opts(createDocRegistry());
  assert.equal(resolveRequest("itol-tools://app/vendor/jszip.min.js", o).file, path.join(root, "nm", "jszip.min.js"));
  assert.equal(resolveRequest("itol-tools://app/vendor/other.js", o), null);
  assert.equal(resolveRequest("itol-tools://app/vendor/constructor", o), null);
});

test("documents only by an unguessable token", () => {
  const docs = createDocRegistry();
  const token = docs.add(path.join(root, "x", "CV.docx"), { fromCrm: true });
  assert.match(token, /^[0-9a-f]{32}$/);
  assert.notEqual(docs.add(path.join(root, "x", "CV.docx")), token);
  const r = resolveRequest(`itol-tools://app/doc/${token}`, opts(docs));
  assert.equal(r.doc.name, "CV.docx");
  assert.equal(r.doc.kind, "docx");
  assert.equal(r.doc.fromCrm, true);
  assert.equal(resolveRequest("itol-tools://app/doc/" + "0".repeat(32), opts(docs)), null);
  assert.equal(resolveRequest("itol-tools://app/doc/../../x", opts(docs)), null);
  assert.equal(docs.get("not-a-token"), null);
  docs.delete(token);
  assert.equal(resolveRequest(`itol-tools://app/doc/${token}`, opts(docs)), null, "closed documents are gone");
});

test("inside() keeps paths in their folder", () => {
  assert.equal(inside(root, "a/b.js"), path.join(root, "a", "b.js"));
  assert.equal(inside(root, "../x"), null);
  assert.equal(inside(root, "a/../../x"), null);
  assert.equal(inside(root, "a\0b"), null);
});

test("PDF.js download keeps only what the reader needs", () => {
  assert.equal(wanted("web/viewer.html"), true);
  assert.equal(wanted("build/pdf.worker.mjs"), true);
  assert.equal(wanted("build/pdf.worker.mjs.map"), false);
  assert.equal(wanted("web/debugger.mjs"), false);
  assert.equal(wanted("web/compressed.tracemonkey-pldi-09.pdf"), false);
  assert.equal(wanted("web/cmaps/Adobe-Japan1-UCS2.bcmap"), true);
  assert.equal(wanted("web/locale/en-GB/viewer.ftl"), true);
  assert.equal(wanted("web/locale/fr/viewer.ftl"), false);
  assert.equal(wanted("LICENSE"), true);
  const idx = JSON.parse(trimLocaleIndex(Buffer.from(JSON.stringify({ "en-gb": "en-GB/viewer.ftl", fr: "fr/viewer.ftl", "en-us": "en-US/viewer.ftl" }))));
  assert.deepEqual(idx, { "en-gb": "en-GB/viewer.ftl", "en-us": "en-US/viewer.ftl" });
});
