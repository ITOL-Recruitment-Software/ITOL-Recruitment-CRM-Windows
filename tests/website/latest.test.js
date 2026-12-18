const test = require("node:test");
const assert = require("node:assert/strict");
const handler = require("../../website/api/latest.js");
const { fetchLatestRelease } = handler;

const EXE = "ITOL-Recruitment-CRM-Setup-1.2.0.exe";
const HASH = "a".repeat(64);
const release = {
  tag_name: "v1.2.0",
  published_at: "2026-12-18T10:00:00Z",
  assets: [
    { name: "SHA256SUMS.txt", browser_download_url: "https://dl/sums", size: 100 },
    { name: EXE, browser_download_url: "https://dl/exe", size: 90_000_000 },
  ],
};
const reply = (status, body) => ({ ok: status < 400, status, json: async () => body, text: async () => body });
const fakeGitHub = (latest, sums = `${HASH}  ${EXE}\r\n`) => async (url) => {
  if (url.endsWith("/releases/latest")) return latest;
  if (url === "https://dl/sums") return reply(200, sums);
  throw new Error("unexpected " + url);
};

test("finds the installer, version and checksum", async () => {
  const latest = await fetchLatestRelease({ fetchImpl: fakeGitHub(reply(200, release)) });
  assert.deepEqual(latest, {
    version: "1.2.0", fileName: EXE, size: 90_000_000, publishedAt: release.published_at,
    downloadUrl: "https://dl/exe", sha256: HASH,
  });
});

test("no published release, or no installer in it", async () => {
  assert.equal(await fetchLatestRelease({ fetchImpl: fakeGitHub(reply(404, {})) }), null);
  assert.equal(await fetchLatestRelease({ fetchImpl: fakeGitHub(reply(200, { ...release, assets: [] })) }), null);
});

test("works without a usable checksum file", async () => {
  const latest = await fetchLatestRelease({ fetchImpl: fakeGitHub(reply(200, release), "garbage") });
  assert.equal(latest.sha256, null);
  assert.equal(latest.downloadUrl, "https://dl/exe");
});

test("GitHub errors are reported, not hidden", async () => {
  await assert.rejects(fetchLatestRelease({ fetchImpl: fakeGitHub(reply(500, {})) }), /500/);
});

test("handler redirects /download and answers JSON", async (t) => {
  const realFetch = global.fetch;
  global.fetch = fakeGitHub(reply(200, release));
  t.after(() => { global.fetch = realFetch; });
  const call = async (url) => {
    const res = { headers: {}, statusCode: 0, body: "", setHeader(k, v) { this.headers[k] = v; }, end(b = "") { this.body = b; } };
    await handler({ url }, res);
    return res;
  };
  const dl = await call("/api/latest?download=1");
  assert.equal(dl.statusCode, 302);
  assert.equal(dl.headers.Location, "https://dl/exe");
  const info = await call("/api/latest");
  assert.equal(info.statusCode, 200);
  assert.equal(JSON.parse(info.body).version, "1.2.0");
});
