"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const tray = require("../../desktop/tray.js");
const { normalize } = require("../../desktop/app-settings.js");

const CRM = "https://crm.itonlinelearning.com/";
const alert = (id, extra = {}) => ({ id, title: `Alert ${id}`, body: "Body", url: `contact_preview.php?id=${id}`, unread: true, ...extra });

test("tray state keeps up to five valid alerts with CRM links only", () => {
  const s = tray.sanitizeTrayState({
    unread: "7",
    items: [alert(1), alert(1), { id: "x", title: "bad id" }, { id: 2, title: "" }, alert(3, { url: "https://evil.example/" }), alert(4), alert(5), alert(6), alert(7), alert(8)],
  }, CRM);
  assert.equal(s.unread, 7);
  assert.deepEqual(s.items.map((a) => a.id), [1, 3, 4, 5, 6]);
  assert.equal(s.items[0].url, "https://crm.itonlinelearning.com/pages/contact_preview.php?id=1");
  assert.equal(s.items[0].isStudent, true);
  assert.equal(s.items[1].url, null, "links off the CRM are dropped");
  assert.equal(s.items[1].isStudent, false);
});

test("tray state from junk is empty", () => {
  for (const junk of [null, "x", 5, { unread: -3, items: "no" }]) {
    assert.deepEqual(tray.sanitizeTrayState(junk, CRM), { unread: 0, items: [] });
  }
});

test("pop-up gets unread alerts only, at most three, newest last", () => {
  const list = tray.sanitizePopupAlerts([alert(1), alert(2, { unread: false }), alert(3), alert(4), alert(5)], CRM);
  assert.deepEqual(list.map((a) => a.id), [3, 4, 5]);
  assert.deepEqual(tray.sanitizePopupAlerts("nope", CRM), []);
});

test("pause and tooltip", () => {
  const now = new Date(2026, 11, 29, 13, 5).getTime();
  assert.equal(tray.isPaused(now + 1000, now), true);
  assert.equal(tray.isPaused(0, now), false);
  assert.equal(tray.tooltipText(0, 0, now), "ITOL Recruitment CRM");
  assert.equal(tray.tooltipText(1, 0, now), "ITOL Recruitment CRM – 1 unread alert");
  assert.equal(tray.tooltipText(250, now + tray.PAUSE_MS, now), "ITOL Recruitment CRM – 99+ unread alerts (alerts paused until 14:05)");
});

test("tray menu: open, latest alerts, pause or resume, keep running, quit", () => {
  const calls = [];
  const actions = {
    openCrm: () => calls.push("open"), openAlert: (id) => calls.push(`alert ${id}`), pause: () => calls.push("pause"),
    resume: () => calls.push("resume"), setCloseToTray: (on) => calls.push(`tray ${on}`), quit: () => calls.push("quit"),
  };
  const state = tray.sanitizeTrayState({ unread: 2, items: [alert(9), alert(8, { unread: false })] }, CRM);
  const now = Date.now();
  const menu = tray.trayMenuTemplate({ state, pausedUntil: 0, closeToTray: false, now }, actions);
  const labels = menu.map((m) => m.label || m.type);
  assert.deepEqual(labels, ["Open CRM", "separator", "Latest alerts (2 unread)", "● Alert 9", "Alert 8", "separator", "Pause alerts for 1 hour",
    "Keep running in the tray when the window is closed", "separator", "Quit"]);
  menu[3].click();
  menu[6].click();
  menu[7].click({ checked: true });
  menu[9].click();
  assert.deepEqual(calls, ["alert 9", "pause", "tray true", "quit"]);
  const paused = tray.trayMenuTemplate({ state: { unread: 0, items: [] }, pausedUntil: now + 60000, closeToTray: true, now }, actions);
  assert.match(paused.find((m) => /Resume/.test(m.label || "")).label, /^Resume alerts \(paused until \d\d:\d\d\)$/);
  assert.ok(paused.some((m) => m.label === "No alerts yet"));
  assert.equal(paused.find((m) => m.type === "checkbox").checked, true);
});

test("snoozed alerts come back after the snooze", () => {
  let t = 1000;
  const s = tray.createSnoozes(() => t);
  s.snooze(5);
  s.snooze(6, 10);
  s.snooze("bad");
  assert.equal(s.size, 2);
  assert.deepEqual(s.due(), []);
  t += 10;
  assert.deepEqual(s.due(), [6]);
  assert.equal(s.has(5), true);
  s.forget(5);
  t += tray.SNOOZE_MS;
  assert.deepEqual(s.due(), []);
});

test("red dot drawn in the top-right corner", () => {
  const size = 32;
  const img = Buffer.alloc(size * size * 4, 0x80);
  const out = tray.addDot(img, size);
  const px = (x, y) => [...out.subarray((y * size + x) * 4, (y * size + x) * 4 + 4)];
  assert.deepEqual(px(26, 6), [0x26, 0x26, 0xdc, 0xff], "dot centre is red");
  assert.deepEqual(px(2, 30), [0x80, 0x80, 0x80, 0x80], "rest of the icon untouched");
  assert.equal(img[0], 0x80, "input not changed");
  assert.equal(tray.dotBitmap(16).length, 16 * 16 * 4);
});

test("keep running in the tray is off by default", () => {
  assert.equal(normalize({}).closeToTray, false);
  assert.equal(normalize({ closeToTray: true }).closeToTray, true);
  assert.equal(normalize({ closeToTray: "yes" }).closeToTray, false);
});

test("pop-up page builds its content without innerHTML and checks its sender", () => {
  const dir = path.join(__dirname, "../../desktop/alerts");
  assert.ok(!fs.readFileSync(path.join(dir, "popup.js"), "utf8").includes("innerHTML"));
  assert.match(fs.readFileSync(path.join(dir, "popup.html"), "utf8"), /Content-Security-Policy" content="default-src 'none'; script-src 'self'/);
  const win = fs.readFileSync(path.join(dir, "alerts-window.js"), "utf8");
  assert.match(win, /sandbox: true/);
  assert.match(win, /event\.sender === win\.webContents/);
});

test("pop-ups look like the CRM's alerts and follow its light or dark mode", () => {
  const a = tray.sanitizeAlert({ id: 3, title: "T", url: "contact_preview.php?id=1", meta: "Just now\u0007 ·  Date\nreminders" }, CRM);
  assert.equal(a.meta, "Just now · Date reminders");
  assert.equal(tray.sanitizeAlert({ id: 4, title: "T", meta: "x".repeat(200) }, CRM).meta.length, 80);
  assert.equal(tray.sanitizeTheme("dark"), "dark");
  assert.equal(tray.sanitizeTheme("light"), "light");
  assert.equal(tray.sanitizeTheme("<script>"), "");
  const css = fs.readFileSync(path.join(__dirname, "../../desktop/alerts/popup.css"), "utf8");
  assert.match(css, /border-radius: 16px/);
  assert.match(css, /html\[data-theme="dark"\] \.panel/);
  const html = fs.readFileSync(path.join(__dirname, "../../desktop/alerts/popup.html"), "utf8");
  assert.match(html, />Notifications</);
});

test("the app's pop-up is only used when the CRM window isn't in front; otherwise the page shows it", () => {
  const main = fs.readFileSync(path.join(__dirname, "../../desktop/main.js"), "utf8");
  assert.match(main, /mainWindow\.isVisible\(\) && !mainWindow\.isMinimized\(\) && mainWindow\.isFocused\(\)\) return "page"/);
  const page = fs.readFileSync(path.join(__dirname, "../../assets/js/notifications.js"), "utf8");
  assert.match(page, /if \(where === 'page'\) popShow\(fresh\)/);
  assert.match(page, /class: 'nb-pop'/);
  assert.doesNotMatch(page, /innerHTML/);
  const css = fs.readFileSync(path.join(__dirname, "../../assets/css/notify-bell.css"), "utf8");
  assert.match(css, /html\[data-theme="dark"\] \.nb-pop \{/);
});
