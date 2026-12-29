"use strict";

/**
 * Tray icon and alert pop-ups: the pure parts (no Electron), tested in
 * tests/desktop/tray.test.js. desktop/main.js wires them to the Tray, the
 * pop-up window (desktop/alerts/) and the CRM page (crm-preload.js).
 *
 * The CRM page sends what its Alerts bell shows (unread count and the latest
 * alerts); nothing here talks to the server.
 */

const { sanitizeNotification } = require("./notify.js");

const MAX_TRAY_ITEMS = 5;
const MAX_POPUP_ITEMS = 3;
const SNOOZE_MS = 60 * 60 * 1000;
const PAUSE_MS = 60 * 60 * 1000;

function toId(value) {
  const n = Number(value);
  return Number.isInteger(n) && n > 0 && n < 2 ** 31 ? n : 0;
}

/** One alert from the page: {id, title, body, url (CRM only), unread, isStudent}. Null if unusable. */
function sanitizeAlert(raw, crmUrl) {
  if (!raw || typeof raw !== "object") return null;
  const id = toId(raw.id);
  const note = sanitizeNotification(raw, crmUrl);
  if (!id || !note) return null;
  let isStudent = false;
  try {
    isStudent = Boolean(note.url) && /\/contact_preview\.php$/i.test(new URL(note.url).pathname);
  } catch {
    isStudent = false;
  }
  return {
    id,
    title: note.title,
    body: note.body,
    url: note.url,
    unread: raw.unread !== false,
    isStudent,
    meta: cleanLine(raw.meta, 80),
  };
}

/** One line of plain text: no control characters, at most `max` characters. */
function cleanLine(value, max) {
  const s = String(value ?? "").replace(/[\u0000-\u001f\u007f]+/g, " ").replace(/\s+/g, " ").trim();
  return s.length > max ? `${s.slice(0, max - 1)}…` : s;
}

/** The CRM's light or dark mode for the pop-up ("" = follow Windows). */
function sanitizeTheme(value) {
  return value === "dark" || value === "light" ? value : "";
}

/** The bell's state from the page: {unread, items[≤5]}. */
function sanitizeTrayState(payload, crmUrl) {
  const src = payload && typeof payload === "object" ? payload : {};
  const unread = Math.max(0, Math.min(99999, Math.floor(Number(src.unread) || 0)));
  const items = [];
  const seen = new Set();
  for (const raw of Array.isArray(src.items) ? src.items : []) {
    const a = sanitizeAlert(raw, crmUrl);
    if (!a || seen.has(a.id)) continue;
    seen.add(a.id);
    items.push(a);
    if (items.length >= MAX_TRAY_ITEMS) break;
  }
  return { unread, items };
}

/** New alerts for the pop-up: unread ones only, at most three, newest last. */
function sanitizePopupAlerts(payload, crmUrl) {
  const list = Array.isArray(payload) ? payload : [];
  const out = [];
  const seen = new Set();
  for (const raw of list) {
    const a = sanitizeAlert(raw, crmUrl);
    if (a && a.unread && !seen.has(a.id)) {
      seen.add(a.id);
      out.push(a);
    }
  }
  return out.slice(-MAX_POPUP_ITEMS);
}

function isPaused(pausedUntil, now = Date.now()) {
  return Number(pausedUntil) > now;
}

function clock(ms) {
  const d = new Date(ms);
  return `${String(d.getHours()).padStart(2, "0")}:${String(d.getMinutes()).padStart(2, "0")}`;
}

function tooltipText(unread, pausedUntil, now = Date.now()) {
  let text = "ITOL Recruitment CRM";
  if (unread > 0) text += ` – ${unread > 99 ? "99+" : unread} unread alert${unread === 1 ? "" : "s"}`;
  if (isPaused(pausedUntil, now)) text += ` (alerts paused until ${clock(pausedUntil)})`;
  return text;
}

function shorten(text, max) {
  const s = String(text || "");
  return s.length > max ? `${s.slice(0, max - 1)}…` : s;
}

/**
 * The tray's right-click menu. `actions`: openCrm, openAlert(id), pause(),
 * resume(), setCloseToTray(bool), quit().
 */
function trayMenuTemplate({ state, pausedUntil, closeToTray, now = Date.now() }, actions) {
  const items = state.items.map((a) => ({
    label: `${a.unread ? "● " : ""}${shorten(a.title, 60)}`,
    sublabel: a.body ? shorten(a.body, 80) : undefined,
    click: () => actions.openAlert(a.id),
  }));
  const paused = isPaused(pausedUntil, now);
  return [
    { label: "Open CRM", click: actions.openCrm },
    { type: "separator" },
    { label: state.unread ? `Latest alerts (${state.unread} unread)` : "Latest alerts", enabled: false },
    ...(items.length ? items : [{ label: "No alerts yet", enabled: false }]),
    { type: "separator" },
    paused
      ? { label: `Resume alerts (paused until ${clock(pausedUntil)})`, click: actions.resume }
      : { label: "Pause alerts for 1 hour", click: actions.pause },
    {
      label: "Keep running in the tray when the window is closed",
      type: "checkbox",
      checked: Boolean(closeToTray),
      click: (item) => actions.setCloseToTray(Boolean(item.checked)),
    },
    { type: "separator" },
    { label: "Quit", click: actions.quit },
  ];
}

/** Snoozed alerts: id => time to show again. */
function createSnoozes(now = () => Date.now()) {
  const map = new Map();
  return {
    snooze(id, ms = SNOOZE_MS) {
      const n = toId(id);
      if (n) map.set(n, now() + ms);
    },
    forget(id) {
      map.delete(toId(id));
    },
    /** Ids whose snooze is over (removed from the list). */
    due() {
      const t = now();
      const out = [];
      for (const [id, at] of map) {
        if (at <= t) {
          out.push(id);
          map.delete(id);
        }
      }
      return out;
    },
    has(id) {
      return map.has(toId(id));
    },
    get size() {
      return map.size;
    },
  };
}

/**
 * Draw a red dot (unread) into the top-right corner of a square BGRA bitmap
 * (nativeImage.toBitmap()). Returns a new buffer.
 */
function addDot(bitmap, size) {
  const out = Buffer.from(bitmap);
  const r = Math.max(3, Math.round(size * 0.16));
  const cx = size - r - 1;
  const cy = r + 1;
  for (let y = 0; y < size; y++) {
    for (let x = 0; x < size; x++) {
      const d = Math.hypot(x + 0.5 - cx, y + 0.5 - cy);
      if (d > r + 1) continue;
      const i = (y * size + x) * 4;
      if (d <= r - 0.5) {
        out[i] = 0x26; out[i + 1] = 0x26; out[i + 2] = 0xdc; out[i + 3] = 0xff; // red (#dc2626)
      } else {
        out[i] = 0xff; out[i + 1] = 0xff; out[i + 2] = 0xff; out[i + 3] = 0xff; // white ring
      }
    }
  }
  return out;
}

/** A plain red dot (taskbar overlay). */
function dotBitmap(size) {
  return addDot(Buffer.alloc(size * size * 4), size);
}

module.exports = {
  MAX_TRAY_ITEMS, MAX_POPUP_ITEMS, SNOOZE_MS, PAUSE_MS,
  sanitizeAlert, sanitizeTrayState, sanitizePopupAlerts, sanitizeTheme, isPaused, tooltipText, trayMenuTemplate, createSnoozes, addDot, dotBitmap,
};
