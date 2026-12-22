/* Paint: drawing on a canvas. Talks to the app only through window.itolTools. */
(function () {
  "use strict";
  const api = window.itolTools;
  const $ = (id) => document.getElementById(id);
  const canvas = $("canvas");
  const overlay = $("overlay");
  const ctx = canvas.getContext("2d", { willReadFrequently: true });
  const octx = overlay.getContext("2d");
  const wrap = $("canvasWrap");
  const stage = $("stage");

  const COLOURS = ["#000000", "#ffffff", "#6b7280", "#e11d48", "#f97316", "#facc15",
                   "#22c55e", "#00b2a9", "#3b82f6", "#8b5cf6", "#ec4899", "#92400e"];
  const MAX_HISTORY = 25;
  const state = { tool: "pen", colour: "#e11d48", size: 6, filled: false, zoom: 1 };
  const history = [];
  const future = [];
  let drawing = null; // current stroke / shape
  let textEntry = null;

  // ── Helpers ─────────────────────────────────────────────
  function status(msg) { $("status").textContent = msg || ""; }

  function applyTheme(t) {
    document.documentElement.classList.toggle("dark", Boolean(t && t.dark));
    if (t && t.accent) document.documentElement.style.setProperty("--accent", t.accent);
  }

  function snapshot() {
    history.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
    if (history.length > MAX_HISTORY) history.shift();
    future.length = 0;
    updateUndo();
  }
  function updateUndo() {
    $("undoBtn").disabled = history.length === 0;
    $("redoBtn").disabled = future.length === 0;
  }
  function restore(img) {
    if (img.width !== canvas.width || img.height !== canvas.height) resize(img.width, img.height, false);
    ctx.putImageData(img, 0, 0);
  }
  function undo() {
    if (!history.length) return;
    future.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
    restore(history.pop());
    updateUndo();
  }
  function redo() {
    if (!future.length) return;
    history.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
    restore(future.pop());
    updateUndo();
  }

  function resize(w, h, white = true) {
    canvas.width = overlay.width = w;
    canvas.height = overlay.height = h;
    if (white) { ctx.fillStyle = "#ffffff"; ctx.fillRect(0, 0, w, h); }
    setZoom(state.zoom);
  }

  function setZoom(z) {
    state.zoom = Math.min(4, Math.max(0.1, Math.round(z * 100) / 100));
    wrap.style.width = Math.round(canvas.width * state.zoom) + "px";
    wrap.style.height = Math.round(canvas.height * state.zoom) + "px";
    $("zoomFit").textContent = Math.round(state.zoom * 100) + "%";
  }
  function fit() {
    const w = stage.clientWidth - 48, h = stage.clientHeight - 48;
    setZoom(Math.min(1, w / canvas.width, h / canvas.height));
  }

  function newDrawing() {
    snapshot();
    const w = Math.max(800, Math.round((stage.clientWidth - 48) / 10) * 10);
    const h = Math.max(600, Math.round((stage.clientHeight - 48) / 10) * 10);
    resize(w, h);
    setZoom(1);
    status("New drawing " + w + " × " + h);
  }

  function loadImage(src, label) {
    return new Promise((resolve) => {
      const img = new Image();
      img.onload = () => {
        snapshot();
        resize(img.naturalWidth, img.naturalHeight);
        ctx.drawImage(img, 0, 0);
        fit();
        status(label || ("Picture " + img.naturalWidth + " × " + img.naturalHeight));
        resolve(true);
      };
      img.onerror = () => { status("That picture couldn't be opened."); resolve(false); };
      img.src = src;
    });
  }

  function point(e) {
    const r = overlay.getBoundingClientRect();
    return { x: (e.clientX - r.left) * (canvas.width / r.width), y: (e.clientY - r.top) * (canvas.height / r.height) };
  }

  function style(c) {
    c.lineCap = "round";
    c.lineJoin = "round";
    c.lineWidth = state.size;
    c.strokeStyle = state.colour;
    c.fillStyle = state.colour;
    c.globalAlpha = 1;
    c.globalCompositeOperation = "source-over";
    if (state.tool === "marker") { c.globalAlpha = 0.35; c.lineWidth = state.size * 3; c.lineCap = "square"; }
    if (state.tool === "eraser") { c.strokeStyle = "#ffffff"; c.lineWidth = state.size * 2; }
  }

  function drawShape(c, s, a, b) {
    c.beginPath();
    if (s === "line" || s === "arrow") {
      c.moveTo(a.x, a.y);
      c.lineTo(b.x, b.y);
      c.stroke();
      if (s === "arrow") {
        const ang = Math.atan2(b.y - a.y, b.x - a.x);
        const len = Math.max(12, state.size * 3.5);
        c.beginPath();
        c.moveTo(b.x, b.y);
        c.lineTo(b.x - len * Math.cos(ang - Math.PI / 7), b.y - len * Math.sin(ang - Math.PI / 7));
        c.lineTo(b.x - len * Math.cos(ang + Math.PI / 7), b.y - len * Math.sin(ang + Math.PI / 7));
        c.closePath();
        c.fill();
      }
      return;
    }
    if (s === "rect") c.rect(Math.min(a.x, b.x), Math.min(a.y, b.y), Math.abs(b.x - a.x), Math.abs(b.y - a.y));
    if (s === "ellipse") c.ellipse((a.x + b.x) / 2, (a.y + b.y) / 2, Math.abs(b.x - a.x) / 2, Math.abs(b.y - a.y) / 2, 0, 0, Math.PI * 2);
    if (state.filled) c.fill(); else c.stroke();
  }

  // Scanline flood fill, with a little tolerance for anti-aliased edges.
  function floodFill(x0, y0) {
    x0 = Math.floor(x0); y0 = Math.floor(y0);
    const w = canvas.width, h = canvas.height;
    if (x0 < 0 || y0 < 0 || x0 >= w || y0 >= h) return;
    const img = ctx.getImageData(0, 0, w, h);
    const d = img.data;
    const i0 = (y0 * w + x0) * 4;
    const target = [d[i0], d[i0 + 1], d[i0 + 2], d[i0 + 3]];
    const n = parseInt(state.colour.slice(1), 16);
    const fill = [(n >> 16) & 255, (n >> 8) & 255, n & 255, 255];
    const tol = 40;
    const same = (i) => Math.abs(d[i] - target[0]) <= tol && Math.abs(d[i + 1] - target[1]) <= tol
      && Math.abs(d[i + 2] - target[2]) <= tol && Math.abs(d[i + 3] - target[3]) <= tol;
    if (fill.every((v, k) => Math.abs(v - target[k]) <= 2)) return;
    const seen = new Uint8Array(w * h);
    const stack = [[x0, y0]];
    while (stack.length) {
      let [x, y] = stack.pop();
      while (x >= 0 && !seen[y * w + x] && same((y * w + x) * 4)) x--;
      x++;
      let up = false, down = false;
      while (x < w && !seen[y * w + x] && same((y * w + x) * 4)) {
        const p = y * w + x, i = p * 4;
        seen[p] = 1;
        d[i] = fill[0]; d[i + 1] = fill[1]; d[i + 2] = fill[2]; d[i + 3] = 255;
        if (y > 0) {
          const ok = !seen[p - w] && same(i - w * 4);
          if (ok && !up) { stack.push([x, y - 1]); up = true; } else if (!ok) up = false;
        }
        if (y < h - 1) {
          const ok = !seen[p + w] && same(i + w * 4);
          if (ok && !down) { stack.push([x, y + 1]); down = true; } else if (!ok) down = false;
        }
        x++;
      }
    }
    ctx.putImageData(img, 0, 0);
  }

  function pickColour(p) {
    const d = ctx.getImageData(Math.floor(p.x), Math.floor(p.y), 1, 1).data;
    setColour("#" + [d[0], d[1], d[2]].map((v) => v.toString(16).padStart(2, "0")).join(""));
    setTool("pen");
  }

  // ── Text ────────────────────────────────────────────────
  function fontPx() { return Math.round(12 + state.size * 2); }
  function startText(p) {
    commitText();
    const el = document.createElement("div");
    el.className = "text-entry";
    el.contentEditable = "plaintext-only";
    el.setAttribute("role", "textbox");
    el.setAttribute("aria-label", "Text to add");
    el.style.left = (p.x * state.zoom) + "px";
    el.style.top = (p.y * state.zoom) + "px";
    el.style.fontSize = (fontPx() * state.zoom) + "px";
    el.style.color = state.colour;
    wrap.appendChild(el);
    textEntry = { el, p, colour: state.colour, px: fontPx() };
    setTimeout(() => el.focus(), 0);
    el.addEventListener("keydown", (e) => {
      if (e.key === "Escape") { e.preventDefault(); el.remove(); textEntry = null; }
      if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); commitText(); }
    });
    status("Type, then press Enter. Shift+Enter for a new line, Esc to cancel.");
  }
  function commitText() {
    if (!textEntry) return;
    const { el, p, colour, px } = textEntry;
    textEntry = null;
    const text = el.innerText.replace(/\s+$/, "");
    el.remove();
    if (!text) return;
    snapshot();
    ctx.save();
    ctx.globalAlpha = 1;
    ctx.fillStyle = colour;
    ctx.textBaseline = "top";
    ctx.font = `${px}px "Segoe UI", Inter, system-ui, sans-serif`;
    text.split("\n").forEach((line, i) => ctx.fillText(line, p.x + 2, p.y + i * px * 1.2));
    ctx.restore();
    status("");
  }

  // ── Pointer ─────────────────────────────────────────────
  overlay.addEventListener("pointerdown", (e) => {
    if (e.button !== 0) return;
    const p = point(e);
    if (state.tool === "text") { startText(p); return; }
    commitText();
    if (state.tool === "fill") { snapshot(); floodFill(p.x, p.y); return; }
    if (state.tool === "picker") { pickColour(p); return; }
    overlay.setPointerCapture(e.pointerId);
    snapshot();
    drawing = { start: p, last: p, points: [p] };
    if (["pen", "marker", "eraser"].includes(state.tool)) {
      // Strokes are drawn on the overlay, then merged, so the highlighter doesn't darken where it overlaps itself.
      style(octx);
      octx.globalAlpha = 1;
      octx.beginPath();
      octx.moveTo(p.x, p.y);
      octx.lineTo(p.x + 0.01, p.y);
      octx.stroke();
    }
  });
  overlay.addEventListener("pointermove", (e) => {
    if (!drawing) return;
    const p = point(e);
    if (["pen", "marker", "eraser"].includes(state.tool)) {
      drawing.points.push(p);
      octx.clearRect(0, 0, overlay.width, overlay.height);
      style(octx);
      octx.globalAlpha = 1;
      octx.beginPath();
      drawing.points.forEach((q, i) => (i ? octx.lineTo(q.x, q.y) : octx.moveTo(q.x, q.y)));
      octx.stroke();
      if (state.tool === "marker") overlay.style.opacity = "0.35";
    } else {
      let q = p;
      if (e.shiftKey && (state.tool === "rect" || state.tool === "ellipse")) {
        const s = Math.max(Math.abs(p.x - drawing.start.x), Math.abs(p.y - drawing.start.y));
        q = { x: drawing.start.x + Math.sign(p.x - drawing.start.x) * s, y: drawing.start.y + Math.sign(p.y - drawing.start.y) * s };
      }
      drawing.last = q;
      octx.clearRect(0, 0, overlay.width, overlay.height);
      style(octx);
      drawShape(octx, state.tool, drawing.start, q);
    }
  });
  function endStroke() {
    if (!drawing) return;
    if (["pen", "marker", "eraser"].includes(state.tool)) {
      ctx.save();
      ctx.globalAlpha = state.tool === "marker" ? 0.35 : 1;
      ctx.drawImage(overlay, 0, 0);
      ctx.restore();
    } else {
      style(ctx);
      drawShape(ctx, state.tool, drawing.start, drawing.last);
    }
    overlay.style.opacity = "";
    octx.clearRect(0, 0, overlay.width, overlay.height);
    drawing = null;
  }
  overlay.addEventListener("pointerup", endStroke);
  overlay.addEventListener("pointercancel", endStroke);

  // ── Controls ────────────────────────────────────────────
  function setTool(t) {
    commitText();
    state.tool = t;
    document.querySelectorAll("[data-tool]").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.tool === t)));
    overlay.style.cursor = t === "text" ? "text" : t === "fill" || t === "picker" ? "copy" : "crosshair";
  }
  function setColour(c) {
    state.colour = c;
    $("colorInput").value = c;
    document.querySelectorAll(".swatch").forEach((s) => s.setAttribute("aria-pressed", String(s.dataset.colour === c)));
  }

  COLOURS.forEach((c) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "swatch";
    b.dataset.colour = c;
    b.style.background = c;
    b.setAttribute("aria-label", "Colour " + c);
    b.addEventListener("click", () => setColour(c));
    $("swatches").appendChild(b);
  });
  document.querySelectorAll("[data-tool]").forEach((b) => b.addEventListener("click", () => setTool(b.dataset.tool)));
  $("colorInput").addEventListener("input", (e) => setColour(e.target.value));
  $("sizeInput").addEventListener("input", (e) => { state.size = Number(e.target.value); $("sizeValue").textContent = e.target.value; });
  $("fillShapes").addEventListener("change", (e) => { state.filled = e.target.checked; });

  $("undoBtn").addEventListener("click", undo);
  $("redoBtn").addEventListener("click", redo);
  $("clearBtn").addEventListener("click", () => { snapshot(); ctx.fillStyle = "#ffffff"; ctx.fillRect(0, 0, canvas.width, canvas.height); });
  $("newBtn").addEventListener("click", newDrawing);
  $("openBtn").addEventListener("click", () => $("fileInput").click());
  $("fileInput").addEventListener("change", (e) => {
    const f = e.target.files && e.target.files[0];
    if (!f) return;
    const r = new FileReader();
    r.onload = () => loadImage(r.result, f.name);
    r.readAsDataURL(f);
    e.target.value = "";
  });
  async function paste() {
    const img = api && (await api.pasteImage());
    if (img) loadImage(img, "Pasted picture"); else status("There's no picture to paste.");
  }
  $("pasteBtn").addEventListener("click", paste);
  async function copy() {
    commitText();
    const ok = api && (await api.copyImage(canvas.toDataURL("image/png")));
    status(ok ? "Copied. Paste it into an email, Teams or Word." : "The picture couldn't be copied.");
  }
  async function save() {
    commitText();
    const ok = api && (await api.saveImage(canvas.toDataURL("image/png")));
    if (ok) status("Saved.");
  }
  $("copyBtn").addEventListener("click", copy);
  $("saveBtn").addEventListener("click", save);
  $("zoomIn").addEventListener("click", () => setZoom(state.zoom + 0.1));
  $("zoomOut").addEventListener("click", () => setZoom(state.zoom - 0.1));
  $("zoomFit").addEventListener("click", fit);

  const KEYS = { p: "pen", h: "marker", e: "eraser", l: "line", a: "arrow", r: "rect", c: "ellipse", t: "text", f: "fill", i: "picker" };
  document.addEventListener("keydown", (e) => {
    if (textEntry && e.target === textEntry.el) return;
    if (e.target.matches && e.target.matches("input")) return;
    const k = e.key.toLowerCase();
    if (e.ctrlKey) {
      if (k === "z" && !e.shiftKey) { e.preventDefault(); undo(); }
      else if (k === "y" || (k === "z" && e.shiftKey)) { e.preventDefault(); redo(); }
      else if (k === "s") { e.preventDefault(); save(); }
      else if (k === "c") { e.preventDefault(); copy(); }
      else if (k === "v") { e.preventDefault(); paste(); }
      else if (k === "o") { e.preventDefault(); $("fileInput").click(); }
      else if (k === "n") { e.preventDefault(); newDrawing(); }
      else if (k === "=" || k === "+") { e.preventDefault(); setZoom(state.zoom + 0.1); }
      else if (k === "-") { e.preventDefault(); setZoom(state.zoom - 0.1); }
      else if (k === "0") { e.preventDefault(); fit(); }
      return;
    }
    if (KEYS[k] && !e.altKey) setTool(KEYS[k]);
  });

  // ── Start ───────────────────────────────────────────────
  async function start() {
    setTool("pen");
    setColour(state.colour);
    if (api) {
      applyTheme(await api.theme());
      api.onTheme(applyTheme);
    }
    const initial = api && (await api.paintImage());
    if (initial) {
      await loadImage(initial, "Draw on the picture, then Save or Copy it.");
      history.length = 0;
      updateUndo();
    } else {
      const w = Math.max(800, Math.round((stage.clientWidth - 48) / 10) * 10);
      const h = Math.max(600, Math.round((stage.clientHeight - 48) / 10) * 10);
      resize(w, h);
      setZoom(1);
    }
  }
  start();
})();
