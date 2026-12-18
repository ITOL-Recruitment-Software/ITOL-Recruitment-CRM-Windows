// Show the latest version under the download button. The button itself
// always works (it goes to /download), even if this script fails.
(async function () {
  const details = document.getElementById("details");
  const button = document.getElementById("download");

  const formatSize = (bytes) => (bytes / 1024 / 1024).toFixed(0) + " MB";
  const formatDate = (iso) => new Date(iso).toLocaleDateString(undefined, { day: "numeric", month: "long", year: "numeric" });

  try {
    const res = await fetch("/api/latest", { headers: { Accept: "application/json" } });
    const data = await res.json();
    if (!res.ok) {
      details.textContent = data.error || "The download is not available right now.";
      button.classList.add("disabled");
      button.setAttribute("aria-disabled", "true");
      button.removeAttribute("href");
      return;
    }
    details.textContent = `Version ${data.version} · ${formatSize(data.size)} · released ${formatDate(data.publishedAt)}`;
    if (data.sha256) {
      document.getElementById("checksum-file").textContent = data.fileName;
      document.getElementById("checksum-value").textContent = data.sha256;
      document.getElementById("checksum").hidden = false;
    }
  } catch {
    details.textContent = "";
  }
})();
