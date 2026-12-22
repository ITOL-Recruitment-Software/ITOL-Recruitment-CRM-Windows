/* Word reader: shows a .docx with docx-preview. Talks to the app only through window.itolTools. */
(function () {
  "use strict";
  const api = window.itolTools;
  const token = new URLSearchParams(location.search).get("doc") || "";
  const $ = (id) => document.getElementById(id);
  const pages = $("pages");
  const state = $("state");
  let zoom = 1;

  function applyTheme(t) {
    document.documentElement.classList.toggle("dark", Boolean(t && t.dark));
    if (t && t.accent) document.documentElement.style.setProperty("--accent", t.accent);
  }

  function showState(title, text, withWord) {
    state.hidden = false;
    pages.hidden = true;
    state.innerHTML = "";
    const h = document.createElement("h1");
    h.textContent = title;
    const p = document.createElement("p");
    p.textContent = text;
    state.append(h, p);
    if (withWord) {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "btn btn--primary";
      b.textContent = "Open in Word";
      b.addEventListener("click", () => api.openInWord(token));
      state.append(b);
    }
  }

  function setZoom(z) {
    zoom = Math.min(3, Math.max(0.3, Math.round(z * 100) / 100));
    pages.style.zoom = String(zoom);
    $("zoomFit").textContent = Math.round(zoom * 100) + "%";
  }

  function fitWidth() {
    const page = pages.querySelector("section.docx");
    if (!page) return setZoom(1);
    const avail = $("docWrap").clientWidth - 48;
    setZoom(Math.min(1.5, avail / page.offsetWidth));
  }

  async function load() {
    if (!api) return showState("Can't open the document", "The reader isn't connected to the app.");
    applyTheme(await api.theme());
    api.onTheme(applyTheme);
    const info = await api.docInfo(token);
    if (!info) return showState("Can't open the document", "It may have been closed. Open it again from Documents.");
    document.title = info.name + " – Word reader";
    $("docName").textContent = info.name;
    $("docName").title = info.name;
    if (info.kind === "doc") {
      $("printBtn").disabled = true;
      return showState("Older Word file (.doc)", "This reader shows .docx files. Open this one in Word, or save it there as .docx.", true);
    }
    if (!window.docx || !window.JSZip) return showState("Can't open the document", "The Word reader is missing from this installation.");
    try {
      const res = await fetch("/doc/" + token);
      if (!res.ok) throw new Error("HTTP " + res.status);
      const data = await res.arrayBuffer();
      await window.docx.renderAsync(data, pages, null, {
        className: "docx",
        inWrapper: true,
        ignoreWidth: false,
        ignoreHeight: false,
        breakPages: true,
        renderHeaders: true,
        renderFooters: true,
        renderFootnotes: true,
        renderEndnotes: true,
        renderComments: false,
        useBase64URL: true,
        experimental: true,
      });
      state.hidden = true;
      pages.hidden = false;
      fitWidth();
      $("docWrap").focus();
    } catch (error) {
      showState("This document couldn't be shown", "It may be damaged or use features the reader doesn't support. You can still open it in Word.", true);
    }
  }

  // Toolbar
  $("zoomIn").addEventListener("click", () => setZoom(zoom + 0.1));
  $("zoomOut").addEventListener("click", () => setZoom(zoom - 0.1));
  $("zoomFit").addEventListener("click", fitWidth);
  $("printBtn").addEventListener("click", () => window.print());
  $("openWord").addEventListener("click", () => api.openInWord(token));
  $("saveCopy").addEventListener("click", () => api.saveCopy(token));
  $("openOther").addEventListener("click", () => api.openDocument());

  const findBox = $("findBox");
  const find = (forward) => api.find(findBox.value.trim(), forward);
  findBox.addEventListener("input", () => { if (!findBox.value.trim()) { api.find(""); $("findCount").textContent = ""; } });
  findBox.addEventListener("keydown", (e) => {
    if (e.key === "Enter") { e.preventDefault(); find(!e.shiftKey); }
    if (e.key === "Escape") { findBox.value = ""; api.find(""); $("findCount").textContent = ""; }
  });
  $("findNext").addEventListener("click", () => find(true));
  $("findPrev").addEventListener("click", () => find(false));
  if (api) {
    api.onFound((r) => { $("findCount").textContent = r.total ? `${r.active} of ${r.total}` : "No matches"; });
  }

  document.addEventListener("keydown", (e) => {
    if (!e.ctrlKey) return;
    const k = e.key.toLowerCase();
    if (k === "f") { e.preventDefault(); findBox.focus(); findBox.select(); }
    else if (k === "p") { e.preventDefault(); window.print(); }
    else if (k === "o") { e.preventDefault(); api.openDocument(); }
    else if (k === "=" || k === "+") { e.preventDefault(); setZoom(zoom + 0.1); }
    else if (k === "-") { e.preventDefault(); setZoom(zoom - 0.1); }
    else if (k === "0") { e.preventDefault(); fitWidth(); }
  });
  window.addEventListener("resize", () => { /* keep zoom; Fit re-fits on click */ });

  load();
})();
