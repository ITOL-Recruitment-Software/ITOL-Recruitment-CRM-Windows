"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { sanitizeNotification, createRateLimiter, MAX_TITLE, MAX_BODY } = require("../../desktop/notify.js");

const CRM = "https://crm.itonlinelearning.com/";

test("keeps CRM links, resolving relative ones against pages/", () => {
  assert.equal(sanitizeNotification({ title: "T", url: "tasks.php" }, CRM).url, "https://crm.itonlinelearning.com/pages/tasks.php");
  assert.equal(sanitizeNotification({ title: "T", url: "contact_preview.php?id=4" }, CRM).url, "https://crm.itonlinelearning.com/pages/contact_preview.php?id=4");
  assert.equal(sanitizeNotification({ title: "T", url: "/pages/calendar.php" }, CRM).url, "https://crm.itonlinelearning.com/pages/calendar.php");
  assert.equal(sanitizeNotification({ title: "T", url: "https://crm.itonlinelearning.com/pages/news.php" }, CRM).url, "https://crm.itonlinelearning.com/pages/news.php");
});

test("drops links that leave the CRM", () => {
  for (const url of ["https://evil.example/x", "//evil.example/x", "javascript:alert(1)", "file:///C:/Windows/system32/calc.exe", "ms-settings:"]) {
    const note = sanitizeNotification({ title: "T", body: "B", url }, CRM);
    assert.equal(note.url, null, url);
    assert.equal(note.title, "T");
  }
});

test("needs a title; cleans and shortens text", () => {
  assert.equal(sanitizeNotification(null, CRM), null);
  assert.equal(sanitizeNotification({ title: "   " }, CRM), null);
  const n = sanitizeNotification({ title: "a\n\tb" + "x".repeat(500), body: "y".repeat(900) }, CRM);
  assert.ok(n.title.startsWith("a b"));
  assert.equal(n.title.length, MAX_TITLE);
  assert.equal(n.body.length, MAX_BODY);
  assert.equal(n.url, null);
});

test("rate limiter allows max per window", () => {
  let t = 0;
  const allow = createRateLimiter(2, 1000, () => t);
  assert.equal(allow(), true);
  assert.equal(allow(), true);
  assert.equal(allow(), false);
  t = 1000;
  assert.equal(allow(), true);
});
