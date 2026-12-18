/**
 * Vercel function: the newest published release of the Windows app.
 *
 *   GET /api/latest            -> JSON { version, fileName, size, publishedAt, downloadUrl, sha256 }
 *   GET /api/latest?download=1 -> 302 redirect to the .exe   (also served at /download)
 *
 * Reads GitHub's "latest release", which ignores drafts and pre-releases, so a
 * build is offered here only after someone has tested it and published its
 * release (docs/RELEASING.md).
 *
 * Optional environment variables (Vercel project settings):
 *   GITHUB_REPO   owner/name   (default below)
 *   GITHUB_TOKEN  read-only token; raises GitHub's rate limit, needed if the repo becomes private
 */
"use strict";

const DEFAULT_REPO = "ITOL-Recruitment-Software/ITOL-Recruitment-CRM-Windows";
const INSTALLER = /^ITOL-Recruitment-CRM-Setup-.*\.exe$/i;

async function fetchLatestRelease({ repo = DEFAULT_REPO, token, fetchImpl = fetch } = {}) {
  const headers = { Accept: "application/vnd.github+json", "User-Agent": "itol-crm-download-site" };
  if (token) headers.Authorization = `Bearer ${token}`;

  const res = await fetchImpl(`https://api.github.com/repos/${repo}/releases/latest`, { headers });
  if (res.status === 404) return null; // no published release yet
  if (!res.ok) throw new Error(`GitHub answered ${res.status}`);

  const release = await res.json();
  const assets = Array.isArray(release.assets) ? release.assets : [];
  const exe = assets.find((a) => INSTALLER.test(a.name));
  if (!exe) return null;

  // SHA256SUMS.txt is small; read the line for this installer if it is attached.
  let sha256 = null;
  const sums = assets.find((a) => a.name === "SHA256SUMS.txt");
  if (sums) {
    try {
      const sumsRes = await fetchImpl(sums.browser_download_url, { headers: { "User-Agent": headers["User-Agent"] } });
      if (sumsRes.ok) {
        const line = (await sumsRes.text()).split(/\r?\n/).find((l) => l.trim().endsWith(exe.name));
        const hash = line && line.trim().split(/\s+/)[0];
        if (hash && /^[0-9a-f]{64}$/i.test(hash)) sha256 = hash.toLowerCase();
      }
    } catch {
      // The checksum is a nice extra; the download still works without it.
    }
  }

  return {
    version: String(release.tag_name || "").replace(/^v/, ""),
    fileName: exe.name,
    size: exe.size,
    publishedAt: release.published_at,
    downloadUrl: exe.browser_download_url,
    sha256,
  };
}

function send(res, status, body, extraHeaders = {}) {
  res.statusCode = status;
  for (const [k, v] of Object.entries(extraHeaders)) res.setHeader(k, v);
  res.setHeader("Content-Type", "application/json; charset=utf-8");
  res.end(JSON.stringify(body));
}

async function handler(req, res) {
  const wantsDownload = new URL(req.url, "http://localhost").searchParams.get("download") === "1";
  let latest;
  try {
    latest = await fetchLatestRelease({ repo: process.env.GITHUB_REPO || DEFAULT_REPO, token: process.env.GITHUB_TOKEN });
  } catch (error) {
    console.error("Could not read the latest release:", error.message);
    return send(res, 502, { error: "The download is temporarily unavailable. Please try again later." }, { "Cache-Control": "no-store" });
  }

  if (!latest) {
    return send(res, 404, { error: "No version of the app has been published yet." }, { "Cache-Control": "public, s-maxage=60" });
  }

  // Cache at Vercel's edge for 5 minutes, so a new release shows up quickly
  // without calling GitHub on every visit.
  const cache = { "Cache-Control": "public, max-age=0, s-maxage=300, stale-while-revalidate=600" };
  if (wantsDownload) {
    res.statusCode = 302;
    res.setHeader("Location", latest.downloadUrl);
    res.setHeader("Cache-Control", cache["Cache-Control"]);
    return res.end();
  }
  return send(res, 200, latest, cache);
}

module.exports = handler;
module.exports.fetchLatestRelease = fetchLatestRelease;
