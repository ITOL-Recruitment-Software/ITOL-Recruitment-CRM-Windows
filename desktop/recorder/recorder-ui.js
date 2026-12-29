"use strict";

// The Record a problem window (desktop/recorder/recorder.html): record the CRM
// window, play it back, then send it with a description. Built with DOM calls
// only (no HTML strings). The app decides which window is recorded.
(function () {
  const MAX_SECONDS = 120;
  const api = window.itolRecorder;
  const $ = (id) => document.getElementById(id);
  const views = ["viewReady", "viewRecording", "viewReview", "viewSent"];

  let recorder = null;
  let stream = null;
  let chunks = [];
  let blob = null;
  let mime = "video/webm";
  let started = 0;
  let seconds = 0;
  let timer = null;
  let previewUrl = "";
  let ticketId = 0;
  let sending = false;
  let discarding = false;

  function show(id) {
    for (const v of views) $(v).hidden = v !== id;
  }

  function fmt(s) {
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
  }

  function setError(el, msg) {
    el.textContent = msg || "";
    el.hidden = !msg;
  }

  function pickType() {
    const options = ["video/webm;codecs=vp9", "video/webm;codecs=vp8", "video/webm", "video/mp4"];
    return options.find((t) => window.MediaRecorder && MediaRecorder.isTypeSupported(t)) || "";
  }

  function stopStream() {
    if (stream) stream.getTracks().forEach((t) => t.stop());
    stream = null;
  }

  function clearPreview() {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = "";
    $("preview").removeAttribute("src");
    blob = null;
  }

  async function start() {
    setError($("readyError"), "");
    $("btnStart").disabled = true;
    clearPreview();
    try {
      stream = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: 15 }, audio: false });
    } catch {
      $("btnStart").disabled = false;
      setError($("readyError"), "The CRM window couldn't be recorded. Make sure it's open, then try again.");
      return;
    }
    const type = pickType();
    chunks = [];
    discarding = false;
    try {
      recorder = new MediaRecorder(stream, { ...(type ? { mimeType: type } : {}), videoBitsPerSecond: 1200000 });
    } catch {
      stopStream();
      $("btnStart").disabled = false;
      setError($("readyError"), "Recording isn't supported on this computer.");
      return;
    }
    mime = (recorder.mimeType || type || "video/webm").split(";")[0];
    recorder.ondataavailable = (e) => { if (e.data && e.data.size) chunks.push(e.data); };
    recorder.onstop = finished;
    // If the CRM window goes away, stop.
    stream.getVideoTracks()[0]?.addEventListener("ended", stop);
    recorder.start(1000);
    started = Date.now();
    seconds = 0;
    $("elapsed").textContent = "0:00";
    $("meterFill").style.width = "0%";
    show("viewRecording");
    api.state("recording");
    timer = setInterval(tick, 500);
    $("btnStart").disabled = false;
  }

  function tick() {
    seconds = Math.min(MAX_SECONDS, Math.floor((Date.now() - started) / 1000));
    $("elapsed").textContent = fmt(seconds);
    $("meterFill").style.width = `${Math.round((seconds / MAX_SECONDS) * 100)}%`;
    if (seconds >= MAX_SECONDS) stop();
  }

  function stop() {
    clearInterval(timer);
    timer = null;
    if (recorder && recorder.state !== "inactive") recorder.stop();
    stopStream();
  }

  function finished() {
    recorder = null;
    if (discarding) {
      chunks = [];
      show("viewReady");
      api.state("ready");
      return;
    }
    seconds = Math.max(1, Math.round((Date.now() - started) / 1000));
    seconds = Math.min(seconds, MAX_SECONDS);
    blob = new Blob(chunks, { type: mime });
    chunks = [];
    previewUrl = URL.createObjectURL(blob);
    $("preview").src = previewUrl;
    $("recInfo").textContent = `${fmt(seconds)} · ${(blob.size / 1048576).toFixed(1)} MB · only you can see this until you press Send.`;
    setError($("reviewError"), "");
    $("progress").hidden = true;
    show("viewReview");
    api.state("review");
    $("desc").focus();
  }

  async function send() {
    if (sending || !blob) return;
    const description = $("desc").value.trim();
    if (description.length < 10) {
      setError($("reviewError"), "Say what went wrong in at least 10 characters.");
      $("desc").focus();
      return;
    }
    sending = true;
    setError($("reviewError"), "");
    for (const id of ["btnSend", "btnAgain", "btnDiscard"]) $(id).disabled = true;
    $("desc").disabled = true;
    $("progress").hidden = false;
    progress({ stage: "ticket", sent: 0, total: blob.size });
    const res = await api.send({
      video: await blob.arrayBuffer(),
      mime,
      duration: seconds,
      description,
      includeLog: $("incLog").checked,
    });
    sending = false;
    for (const id of ["btnSend", "btnAgain", "btnDiscard"]) $(id).disabled = false;
    $("desc").disabled = false;
    if (!res || !res.ok) {
      $("progress").hidden = true;
      setError($("reviewError"), (res && res.error) || "The recording couldn't be sent. Try again.");
      return;
    }
    ticketId = res.ticketId;
    clearPreview();
    $("sentText").textContent = `Your recording is ticket #${ticketId}. You'll see the answer under Support → My tickets.`;
    show("viewSent");
    api.state("sent");
  }

  function progress(p) {
    const pct = p.total ? Math.round((p.sent / p.total) * 100) : 0;
    $("progressFill").style.width = `${pct}%`;
    $("progressText").textContent = p.stage === "ticket" ? "Creating the ticket…" : p.stage === "done" ? "Done" : `Sending… ${pct}%`;
  }

  api.onProgress(progress);
  $("desc").addEventListener("input", () => setError($("reviewError"), ""));
  $("btnStart").addEventListener("click", start);
  $("btnCancel").addEventListener("click", () => api.close());
  $("btnStop").addEventListener("click", stop);
  $("btnAbort").addEventListener("click", () => { discarding = true; stop(); });
  $("btnSend").addEventListener("click", send);
  $("btnAgain").addEventListener("click", () => { clearPreview(); show("viewReady"); api.state("ready"); start(); });
  $("btnDiscard").addEventListener("click", () => { clearPreview(); api.close(); });
  $("btnOpenTicket").addEventListener("click", () => api.openTicket(ticketId));
  $("btnClose").addEventListener("click", () => api.close());
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && !$("viewRecording").hidden) stop(); });
  show("viewReady");
})();
