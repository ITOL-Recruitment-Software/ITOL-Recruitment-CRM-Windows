/* Developer debug window – renderer. Uses only window.itolDebug (preload).
   All data is inserted as text (textContent), never as HTML. */
(function () {
  "use strict";

  const api = window.itolDebug;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

  const store = { events: [], console: [], network: [], counters: { consoleErrors: 0, networkErrors: 0 } };
  const MAX = { events: 1000, console: 1000, network: 600 };
  let currentTab = "overview";
  let lastId = 0; // entries up to this id are already in the store (from the snapshot)
  let renderTimer = null;
  let unsubscribe = [];

  // ── helpers ────────────────────────────────────────────────────────────
  function el(tag, attrs, ...children) {
    const n = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k === "class") n.className = v;
      else if (k === "text") n.textContent = v;
      else if (k.startsWith("on")) n.addEventListener(k.slice(2), v);
      else n.setAttribute(k, v === true ? "" : String(v));
    }
    for (const c of children.flat()) {
      if (c === null || c === undefined || c === false) continue;
      n.appendChild(typeof c === "string" || typeof c === "number" ? document.createTextNode(String(c)) : c);
    }
    return n;
  }
  const time = (iso) => { const d = new Date(iso); return isNaN(d) ? "" : d.toLocaleTimeString("en-GB") + "." + String(d.getMilliseconds()).padStart(3, "0"); };
  const kv = (obj) => el("dl", { class: "kv" }, ...Object.entries(obj || {}).flatMap(([k, v]) => [el("dt", { text: k }), el("dd", { text: v === null || v === undefined || v === "" ? "–" : typeof v === "object" ? JSON.stringify(v) : String(v) })]));
  const empty = (text) => el("div", { class: "empty", text });

  function toast(msg, ok = true) {
    if (!msg) return;
    const t = $("#toast");
    t.textContent = msg;
    t.className = "show" + (ok ? "" : " err");
    clearTimeout(toast.t);
    toast.t = setTimeout(() => { t.className = ""; }, 3500);
  }

  async function guarded(fn) {
    try {
      return await fn();
    } catch (err) {
      if (String(err && err.message).includes("LOCKED")) { showLock("Locked. Enter the code again."); return null; }
      toast(String(err && err.message || err).replace(/^Error invoking remote method '[^']+': (Error: )?/, ""), false);
      return null;
    }
  }

  // ── PIN lock ───────────────────────────────────────────────────────────
  let pin = "";
  let lockTimer = null;

  function renderDots() {
    $$("#pin-dots span").forEach((s, i) => s.classList.toggle("filled", i < pin.length));
  }

  function setKeypadEnabled(on) {
    $$("#keypad button").forEach((b) => { b.disabled = !on; });
  }

  async function refreshLockStatus() {
    const s = await api.status();
    clearInterval(lockTimer);
    if (!s.pin.configured) {
      $("#lock-sub").textContent = "Debug access is not set up in this build.";
      $("#lock-msg").textContent = "Set the ITOL_DEBUG_PIN secret and rebuild the app (see docs/DEBUG.md).";
      setKeypadEnabled(false);
      return s;
    }
    if (s.pin.locked) {
      setKeypadEnabled(false);
      const until = Date.now() + s.pin.lockedForMs;
      const tick = () => {
        const left = Math.max(0, until - Date.now());
        if (left <= 0) { clearInterval(lockTimer); $("#lock-msg").textContent = ""; setKeypadEnabled(true); return; }
        const m = Math.floor(left / 60000), sec = Math.floor((left % 60000) / 1000);
        $("#lock-msg").textContent = `Too many wrong codes. Try again in ${m}:${String(sec).padStart(2, "0")}.`;
      };
      tick();
      lockTimer = setInterval(tick, 1000);
    } else {
      setKeypadEnabled(true);
    }
    return s;
  }

  function showLock(message) {
    for (const u of unsubscribe) u();
    unsubscribe = [];
    store.events = []; store.console = []; store.network = [];
    $("#app").hidden = true;
    $("#lock").hidden = false;
    pin = "";
    renderDots();
    $("#lock-msg").className = "lock-msg";
    $("#lock-msg").textContent = message || "";
    refreshLockStatus().then(() => $("#pin-input").focus());
  }

  async function submitPin() {
    setKeypadEnabled(false);
    const res = await api.unlock(pin);
    pin = "";
    renderDots();
    if (res.ok) {
      $("#lock-msg").className = "lock-msg ok";
      $("#lock-msg").textContent = "Unlocked";
      await openApp();
      return;
    }
    $("#pin-dots").classList.remove("shake");
    void $("#pin-dots").offsetWidth;
    $("#pin-dots").classList.add("shake");
    const msgs = {
      wrong: `Wrong code. ${res.status.attemptsLeft} attempt${res.status.attemptsLeft === 1 ? "" : "s"} left before a lockout.`,
      format: "Enter 4 digits.",
      busy: "Please wait…",
      not_configured: "Debug access is not set up in this build.",
    };
    await refreshLockStatus();
    if (res.reason !== "locked") $("#lock-msg").textContent = msgs[res.reason] || "Not unlocked.";
    $("#pin-input").focus();
  }

  function pressKey(key) {
    if (key === "clear") pin = "";
    else if (key === "back") pin = pin.slice(0, -1);
    else if (/^\d$/.test(key) && pin.length < 4) pin += key;
    renderDots();
    if (pin.length === 4) submitPin();
  }

  $("#keypad").addEventListener("click", (e) => {
    const b = e.target.closest("button");
    if (b && !b.disabled) pressKey(b.dataset.key);
    $("#pin-input").focus();
  });
  document.addEventListener("keydown", (e) => {
    if ($("#lock").hidden) return;
    if ($$("#keypad button")[0].disabled) return;
    if (/^\d$/.test(e.key)) { e.preventDefault(); pressKey(e.key); }
    else if (e.key === "Backspace") { e.preventDefault(); pressKey("back"); }
    else if (e.key === "Escape") { e.preventDefault(); pressKey("clear"); }
  });

  // ── App ────────────────────────────────────────────────────────────────
  async function openApp() {
    const snap = await guarded(() => api.snapshot());
    if (!snap) return;
    store.events = snap.events; store.console = snap.console; store.network = snap.network; store.counters = snap.counters;
    lastId = Math.max(0, ...snap.events.map((e) => e.id), ...snap.console.map((e) => e.id), ...snap.network.map((e) => e.id));
    $("#logfile-path").textContent = snap.logFile || "";
    $("#lock").hidden = true;
    $("#app").hidden = false;
    unsubscribe.push(api.onEntries(onEntries));
    unsubscribe.push(api.onLocked((p) => showLock(p && p.reason ? `Locked (${p.reason}).` : "Locked.")));
    selectTab(currentTab);
    updateCounts();
    refreshOverview();
  }

  function onEntries(batch) {
    for (const { kind, entry } of batch) {
      if (entry.id <= lastId) continue; // already shown from the snapshot
      lastId = entry.id;
      const key = kind === "event" ? "events" : kind;
      if ($(`#${key}-pause`) && $(`#${key}-pause`).checked) continue;
      store[key].push(entry);
      if (store[key].length > MAX[key]) store[key].splice(0, store[key].length - MAX[key]);
      if (kind === "console" && entry.level === "error") store.counters.consoleErrors += 1;
      if (kind === "network" && entry.failed) store.counters.networkErrors += 1;
    }
    scheduleRender();
  }

  function scheduleRender() {
    if (renderTimer) return;
    renderTimer = setTimeout(() => {
      renderTimer = null;
      updateCounts();
      if (currentTab === "console") renderConsole();
      if (currentTab === "network") renderNetwork();
      if (currentTab === "events") renderEvents();
      if (currentTab === "overview") renderProblems();
    }, 250);
  }

  function updateCounts() {
    $("#count-console").textContent = store.console.length;
    $("#count-network").textContent = store.network.length;
    $("#count-events").textContent = store.events.length;
    const ce = store.counters.consoleErrors, ne = store.counters.networkErrors;
    $("#chip-console").textContent = `${ce} JS error${ce === 1 ? "" : "s"}`;
    $("#chip-console").className = "chip " + (ce ? "err" : "ok");
    $("#chip-network").textContent = `${ne} failed request${ne === 1 ? "" : "s"}`;
    $("#chip-network").className = "chip " + (ne ? "warn" : "ok");
  }

  function selectTab(name) {
    currentTab = name;
    $$(".tabs button").forEach((b) => { const on = b.dataset.tab === name; b.classList.toggle("active", on); b.setAttribute("aria-selected", on ? "true" : "false"); });
    $$("[data-panel]").forEach((p) => { p.hidden = p.dataset.panel !== name; });
    if (name === "console") renderConsole();
    if (name === "network") renderNetwork();
    if (name === "events") renderEvents();
    if (name === "logfile") loadLogFile();
    if (name === "overview") refreshOverview();
  }
  $$(".tabs button").forEach((b) => b.addEventListener("click", () => selectTab(b.dataset.tab)));

  const LEVEL_RANK = { debug: 0, info: 1, warning: 2, error: 3 };
  function levelOk(level, filter) {
    if (filter === "all") return true;
    if (filter === "error") return level === "error";
    return LEVEL_RANK[level] >= LEVEL_RANK[filter];
  }

  function renderRows(tbodyId, rows, makeRow, emptyText) {
    const body = $(tbodyId);
    const shown = rows.slice(-500).reverse();
    body.replaceChildren(...(shown.length ? shown.map(makeRow) : [el("tr", {}, el("td", { colspan: "6", class: "empty", text: emptyText }))]));
  }

  function renderConsole() {
    const lv = $("#console-level").value, q = $("#console-search").value.toLowerCase();
    const rows = store.console.filter((e) => levelOk(e.level, lv) && (!q || (e.message + e.source).toLowerCase().includes(q)));
    renderRows("#console-body", rows, (e) => el("tr", { class: "lvl-" + e.level },
      el("td", { text: time(e.time) }), el("td", {}, el("span", { class: "lvl " + e.level, text: e.level })),
      el("td", { text: e.message }), el("td", { text: e.source ? `${e.source.split("/").slice(-2).join("/")}:${e.line ?? ""}` : (e.page || "") })),
    "No console messages from the CRM page yet.");
  }

  function renderNetwork() {
    const f = $("#network-filter").value, t = $("#network-type").value, q = $("#network-search").value.toLowerCase();
    const types = { xhr: ["xhr", "fetch"], other: null };
    const rows = store.network.filter((e) =>
      (f === "all" || (f === "failed" && e.failed) || (f === "slow" && e.ms >= 1000)) &&
      (t === "all" || (types[t] ? types[t].includes(e.type) : t === "other" ? !["mainFrame", "subFrame", "xhr", "fetch", "script", "stylesheet", "image"].includes(e.type) : e.type === t)) &&
      (!q || e.url.toLowerCase().includes(q)));
    renderRows("#network-body", rows, (e) => {
      const st = e.error ? "st-err" : e.status >= 500 ? "st-err" : e.status >= 400 ? "st-warn" : "st-ok";
      return el("tr", { class: e.failed ? "lvl-" + (e.error || e.status >= 500 ? "error" : "warning") : "" },
        el("td", { text: time(e.time) }), el("td", { text: e.method }),
        el("td", {}, el("span", { class: st, text: e.error || (e.status ?? "–") + (e.fromCache ? " (cache)" : "") })),
        el("td", { text: e.type }), el("td", { class: "num", text: e.ms ?? "" }), el("td", { text: e.url }));
    }, "No requests recorded yet.");
  }

  function renderEvents() {
    const lv = $("#events-level").value, q = $("#events-search").value.toLowerCase();
    const rows = store.events.filter((e) => levelOk(e.level, lv) && (!q || (e.message + e.source).toLowerCase().includes(q)));
    renderRows("#events-body", rows, (e) => el("tr", { class: "lvl-" + e.level },
      el("td", { text: time(e.time) }), el("td", {}, el("span", { class: "lvl " + e.level, text: e.level })),
      el("td", { text: e.source }),
      el("td", {}, e.message, e.data !== undefined ? el("span", { class: "data", text: JSON.stringify(e.data) }) : null)),
    "No events yet.");
  }

  ["console-level", "console-search", "network-filter", "network-type", "network-search", "events-level", "events-search"].forEach((id) =>
    $("#" + id).addEventListener("input", () => { if (id.startsWith("console")) renderConsole(); else if (id.startsWith("network")) renderNetwork(); else renderEvents(); }));

  $$("[data-clear]").forEach((b) => b.addEventListener("click", async () => {
    const kind = b.dataset.clear;
    await guarded(() => api.action("clearView", kind));
    store[kind] = [];
    scheduleRender();
  }));
  $$("[data-copy]").forEach((b) => b.addEventListener("click", async () => {
    const kind = b.dataset.copy;
    const lines = store[kind].map((e) => kind === "network"
      ? `${e.time}\t${e.method}\t${e.error || e.status}\t${e.type}\t${e.ms ?? ""}ms\t${e.url}`
      : `${e.time}\t${e.level}\t${e.source || ""}\t${e.message}${e.line ? `:${e.line}` : ""}`);
    const res = await guarded(() => api.action("copy", lines.join("\n")));
    if (res) toast(`${lines.length} lines copied`);
  }));

  // Overview
  async function refreshOverview() {
    const [page, system] = await Promise.all([guarded(() => api.page()), guarded(() => api.system())]);
    if (page) {
      const chip = $("#chip-page");
      if (!page.available) { chip.textContent = "CRM: window closed"; chip.className = "chip err"; }
      else { chip.textContent = page.crashed ? "CRM: crashed" : page.loading ? "CRM: loading…" : "CRM: " + (page.url.replace(/^https?:\/\/[^/]+/, "") || "/"); chip.className = "chip " + (page.crashed ? "err" : "ok"); }
      const t = page.page && page.page.timing;
      $("#ov-page").replaceChildren(page.available ? kv({
        URL: page.url, Title: page.title, Loading: page.loading ? "yes" : "no", Crashed: page.crashed ? "YES" : "no", Zoom: page.zoomPercent + "%",
        "Server response": t ? t.ttfbMs + " ms" : null, "DOM ready": t ? t.domReadyMs + " ms" : null, "Fully loaded": t ? t.loadMs + " ms" : null,
        Resources: page.page && page.page.resources !== undefined ? `${page.page.resources} (${page.page.resourcesKB} KB)` : null,
        "JS memory": page.page && page.page.jsHeapMB ? page.page.jsHeapMB + " MB" : null,
        "DOM elements": page.page ? page.page.domNodes : null,
        "Slowest files": page.page && page.page.slowest ? page.page.slowest.map((s) => `${s.ms} ms ${s.name}`).join("\n") : null,
        "Page error": page.page && page.page.error ? page.page.error : null,
      }) : empty("The CRM window is not open."));
      $("#ov-cookies").replaceChildren(page.cookies && page.cookies.length
        ? el("ul", { class: "list" }, ...page.cookies.map((c) => el("li", { text: `${c.name} · ${c.domain}${c.path} · ${c.secure ? "Secure" : "NOT secure"} · ${c.httpOnly ? "HttpOnly" : "readable by JS"} · SameSite=${c.sameSite} · ${c.session ? "session" : "expires " + (c.expires || "").slice(0, 16)}` })))
        : empty("No cookies for the CRM site (not logged in?)."));
    }
    if (system) {
      $("#top-version").textContent = `v${system.app.version} · Electron ${system.versions.electron}`;
      $("#ov-system").replaceChildren(kv({
        "App version": system.app.version + (system.app.packaged ? "" : " (development)"),
        "CRM address": system.app.crmUrl,
        Electron: system.versions.electron, Chrome: system.versions.chrome, Node: system.versions.node,
        Windows: system.system.platform + " " + system.system.arch, CPU: system.system.cpu, Memory: system.system.memoryGB + " GB",
        "App running": system.app.uptimeMin + " min",
        "App processes": system.processes.map((p) => `${p.type} ${p.memoryMB} MB ${p.cpu}%`).join(", "),
        "Data folder": system.app.userData, "Log file": system.app.logFile,
      }));
    }
    renderProblems();
  }

  function renderProblems() {
    const problems = [
      ...store.events.filter((e) => (e.level === "error" || e.level === "warning") && e.source !== "debug").map((e) => ({ time: e.time, text: `${e.source}: ${e.message}`, level: e.level })),
      ...store.console.filter((e) => e.level === "error").map((e) => ({ time: e.time, text: `JS: ${e.message}`, level: "error" })),
      ...store.network.filter((e) => e.failed).map((e) => ({ time: e.time, text: `${e.method} ${e.error || e.status} ${e.url}`, level: e.error || e.status >= 500 ? "error" : "warning" })),
    ].sort((a, b) => (a.time < b.time ? 1 : -1)).slice(0, 12);
    $("#ov-problems").replaceChildren(problems.length
      ? el("ul", { class: "list" }, ...problems.map((p) => el("li", {}, el("span", { class: "lvl " + p.level, text: p.level + " " }), el("span", { class: "muted", text: time(p.time) + " " }), p.text)))
      : empty("No problems recorded since the app started."));
  }
  $("#btn-refresh-overview").addEventListener("click", refreshOverview);

  // Connection
  $("#btn-connectivity").addEventListener("click", async () => {
    const btn = $("#btn-connectivity");
    btn.disabled = true; btn.textContent = "Checking…";
    const res = await guarded(() => api.connectivity());
    btn.disabled = false; btn.textContent = "Run connection check";
    if (!res) return;
    $("#connection-result").replaceChildren(
      el("div", { class: "summary " + (res.ok ? "ok" : "fail"), text: res.ok ? "All connection steps passed." : "Problems found – the first failed step is usually the cause." }),
      ...res.steps.map((s) => el("div", { class: "step " + (s.ok ? "ok" : "fail") },
        el("span", { class: "mark", text: s.ok ? "✓" : "✗" }), el("strong", { text: s.name }), el("span", { class: "ms", text: s.ms + " ms" }), el("span", { class: "detail", text: s.detail }))));
  });

  // Server
  const stepRow = (c) => el("div", { class: "step " + (c.status === "error" ? "fail" : c.status === "warning" ? "warn" : "ok") },
    el("span", { class: "mark", text: c.status === "ok" ? "✓" : c.status === "warning" ? "!" : "✗" }),
    el("strong", { text: (c.group ? c.group + " · " : "") + c.name }), el("span", { class: "ms", text: c.status }), el("span", { class: "detail", text: c.detail || "" }));
  $("#btn-server").addEventListener("click", async () => {
    const btn = $("#btn-server");
    btn.disabled = true; btn.textContent = "Checking…";
    const res = await guarded(() => api.server());
    btn.disabled = false; btn.textContent = "Run server check";
    if (!res) return;
    const out = $("#server-result");
    if (!res.ok) { out.replaceChildren(el("div", { class: "summary fail", text: res.error })); return; }
    const d = res.data;
    const checks = d.checks || [];
    const bad = checks.filter((c) => c.status === "error"), warn = checks.filter((c) => c.status === "warning");
    const groups = [...new Set(checks.map((c) => c.group))];
    out.replaceChildren(
      el("div", { class: "summary " + (bad.length ? "fail" : "ok"), text: `${checks.length - bad.length - warn.length} passed · ${warn.length} warnings · ${bad.length} errors · server answered in ${res.ms} ms` }),
      el("div", { class: "steps" }, ...(bad.length + warn.length
        ? [el("h3", { class: "muted", text: "Problems" }), ...bad.concat(warn).map(stepRow)]
        : [el("p", { class: "muted", text: "No problems found." })])),
      el("details", { class: "passed" }, el("summary", { text: `Show ${checks.length - bad.length - warn.length} passed checks` }),
        el("div", { class: "steps" }, ...groups.flatMap((g) => [
          el("h3", { class: "muted", text: g }),
          ...checks.filter((c) => c.group === g && c.status === "ok").map(stepRow),
        ]))),
      el("div", { class: "server-grid" },
        ...Object.entries(d.sections || {}).map(([title, obj]) => el("div", { class: "card" }, el("h2", { text: title }), kv(obj))),
        ...(d.logs || []).map((l) => el("div", { class: "card" }, el("h2", { text: `PHP errors: ${l.file}` }), el("p", { class: "muted small", text: `${l.size} · last ${l.lines.length} lines` }), el("pre", { class: "pre", text: l.lines.join("\n") || "(empty)" })))));
  });

  // Tools
  $$("[data-action]").forEach((b) => b.addEventListener("click", async () => {
    b.disabled = true;
    const res = await guarded(() => api.action(b.dataset.action));
    b.disabled = false;
    if (res) toast(res.message, res.ok);
  }));
  $("#goto-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const res = await guarded(() => api.action("goto", $("#goto-path").value.trim()));
    if (res) toast(res.message, res.ok);
  });
  $("#btn-focus-crm").addEventListener("click", () => guarded(() => api.action("focusCrm")));
  $("#btn-lock").addEventListener("click", async () => { await guarded(() => api.lock()); showLock("Locked."); });

  // Log file
  async function loadLogFile() {
    const text = await guarded(() => api.logFile());
    if (text === null) return;
    $("#logfile").textContent = text || "(the log file is empty)";
    $("#logfile").scrollTop = $("#logfile").scrollHeight;
  }
  $("#btn-logfile").addEventListener("click", loadLogFile);
  $("#btn-logfile-copy").addEventListener("click", async () => { const r = await guarded(() => api.action("copy", $("#logfile").textContent)); if (r) toast("Log copied"); });

  // Start
  api.status().then((s) => (s.unlocked ? openApp() : showLock("")));
}());
