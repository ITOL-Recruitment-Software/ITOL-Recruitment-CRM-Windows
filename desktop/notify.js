/**
 * Checks for Windows notifications requested by the CRM page
 * (window.itolDesktop.notify, see crm-preload.js). Pure functions, tested in
 * tests/desktop/notify.test.js.
 */
"use strict";

const MAX_TITLE = 120;
const MAX_BODY = 300;

function clean(text, max) {
  const flat = String(text ?? "").replace(/[\u0000-\u001f\u007f]+/g, " ").replace(/\s+/g, " ").trim();
  return flat.length > max ? `${flat.slice(0, max - 1)}…` : flat;
}

/**
 * Validate a notification from the page. The link must stay on the CRM:
 * a relative link ("pages/tasks.php", "/pages/x.php?id=1") or a full URL on
 * the CRM's origin. Anything else is dropped (the notification still shows).
 *
 * @returns {{title: string, body: string, url: string|null}|null}
 */
function sanitizeNotification(payload, crmUrl) {
  if (!payload || typeof payload !== "object") return null;
  const title = clean(payload.title, MAX_TITLE);
  if (!title) return null;
  const body = clean(payload.body, MAX_BODY);
  let url = null;
  const raw = String(payload.url ?? "").trim();
  if (raw) {
    try {
      const base = new URL(crmUrl);
      // Relative links are resolved against the CRM's pages folder, as the page sees them.
      const target = new URL(raw, new URL("pages/", base.origin + "/"));
      if (target.origin === base.origin && (target.protocol === "https:" || target.protocol === "http:")) url = target.href;
    } catch {
      url = null;
    }
  }
  return { title, body, url };
}

/** At most `max` calls per `windowMs`; protects against a page flooding the desktop. */
function createRateLimiter(max = 5, windowMs = 60 * 1000, now = () => Date.now()) {
  const times = [];
  return function allow() {
    const t = now();
    while (times.length && t - times[0] >= windowMs) times.shift();
    if (times.length >= max) return false;
    times.push(t);
    return true;
  };
}

module.exports = { sanitizeNotification, createRateLimiter, MAX_TITLE, MAX_BODY };
