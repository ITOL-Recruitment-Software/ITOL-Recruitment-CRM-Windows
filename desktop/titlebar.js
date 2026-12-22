/* Custom title bar behaviour. Talks to the main process only through window.itolTitleBar (titlebar-preload.js). */
(function () {
  "use strict";
  const api = window.itolTitleBar;
  if (!api) return;
  const root = document.documentElement;
  const title = document.getElementById("pageTitle");
  const progress = document.getElementById("progress");
  const themeBtn = document.getElementById("themeBtn");
  const themeName = document.getElementById("themeName");
  const reloadBtn = document.querySelector('[data-nav="reload"]');
  const back = document.querySelector('[data-nav="back"]');
  const forward = document.querySelector('[data-nav="forward"]');

  function applyTheme(t) {
    if (!t) return;
    for (const key of ["bar", "text", "muted", "accent", "accent2", "hover", "border"]) {
      root.style.setProperty("--" + key, t[key]);
    }
    themeName.textContent = t.name;
    themeBtn.setAttribute("aria-label", "Window theme: " + t.name);
  }

  function anchor(el) {
    const r = el.getBoundingClientRect();
    return { x: Math.round(r.left), y: Math.round(r.bottom + 2) };
  }

  async function popup(el, open) {
    el.setAttribute("aria-expanded", "true");
    try { await open(anchor(el)); } finally { el.setAttribute("aria-expanded", "false"); }
  }

  document.querySelectorAll("[data-menu]").forEach((btn) => {
    btn.setAttribute("aria-haspopup", "menu");
    btn.setAttribute("aria-expanded", "false");
    btn.addEventListener("click", () => popup(btn, (p) => api.openMenu(btn.dataset.menu, p.x, p.y)));
  });
  themeBtn.setAttribute("aria-expanded", "false");
  // The theme menu lines up with the right edge of its button (it sits near the window buttons).
  themeBtn.addEventListener("click", () => popup(themeBtn, (p) => {
    const r = themeBtn.getBoundingClientRect();
    return api.openThemeMenu(Math.max(0, Math.round(r.right - 180)), p.y);
  }));
  document.querySelectorAll("[data-nav]").forEach((btn) => {
    btn.addEventListener("click", () => api.nav(btn.dataset.nav));
  });
  // Double-click the empty bar to maximise / restore, like a normal title bar.
  document.getElementById("tb").addEventListener("dblclick", (e) => {
    if (!e.target.closest("button")) api.toggleMaximize();
  });

  api.onState((s) => {
    if (s.theme) applyTheme(s.theme);
    if (typeof s.title === "string") title.textContent = s.title;
    if (typeof s.loading === "boolean") {
      progress.classList.toggle("is-on", s.loading);
      reloadBtn.classList.toggle("is-spinning", s.loading);
    }
    if (typeof s.canGoBack === "boolean") back.disabled = !s.canGoBack;
    if (typeof s.canGoForward === "boolean") forward.disabled = !s.canGoForward;
    if (typeof s.focused === "boolean") document.body.classList.toggle("blurred", !s.focused);
  });
  api.ready();
})();
