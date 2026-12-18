const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { loadAppKey, isValidAppKey, findProtocolLink, crmUrlFromProtocolLink } = require("../../desktop/app-access.js");

const CRM = "https://crm.example.com/";
const KEY = "k".repeat(40);
const tmpFile = (content) => {
  const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "itol-key-")), "app-key.json");
  if (content !== undefined) fs.writeFileSync(file, content);
  return file;
};

test("app key format", () => {
  assert.equal(isValidAppKey(KEY), true);
  for (const bad of ["short", "a".repeat(31), "has space " + KEY, "", null, 123]) assert.equal(isValidAppKey(bad), false);
});

test("release builds use only the key file", () => {
  assert.equal(loadAppKey({ file: tmpFile(JSON.stringify({ key: KEY })), isPackaged: true, env: {} }), KEY);
  assert.equal(loadAppKey({ file: tmpFile(), isPackaged: true, env: { ITOL_APP_KEY: KEY } }), null);
  assert.equal(loadAppKey({ file: tmpFile("not json"), isPackaged: true, env: {} }), null);
});

test("development builds may use ITOL_APP_KEY", () => {
  assert.equal(loadAppKey({ file: tmpFile(), isPackaged: false, env: { ITOL_APP_KEY: ` ${KEY} ` } }), KEY);
  assert.equal(loadAppKey({ file: tmpFile(), isPackaged: false, env: { ITOL_APP_KEY: "short" } }), null);
});

test("finds the itol-crm link on the command line", () => {
  assert.equal(findProtocolLink(["app.exe", "--flag", "itol-crm://open?path=%2Fx"]), "itol-crm://open?path=%2Fx");
  assert.equal(findProtocolLink(["app.exe"]), null);
  assert.equal(findProtocolLink(undefined), null);
});

test("links open only pages on the CRM site", () => {
  const open = (p) => crmUrlFromProtocolLink(`itol-crm://open?path=${encodeURIComponent(p)}`, CRM);
  assert.equal(open("/pages/contacts.php?id=5"), "https://crm.example.com/pages/contacts.php?id=5");
  for (const evil of ["//evil.com/x", "https://evil.com/", "\\\\evil.com", "/\\evil.com", "pages/x.php", "javascript:alert(1)"]) {
    assert.equal(open(evil), CRM, evil);
  }
  assert.equal(crmUrlFromProtocolLink("itol-crm://open", CRM), CRM);
  assert.equal(crmUrlFromProtocolLink("https://crm.example.com/x", CRM), null);
  assert.equal(crmUrlFromProtocolLink("not a url", CRM), null);
});
