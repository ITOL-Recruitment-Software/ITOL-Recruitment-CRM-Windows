# Download website

A one-page site, hosted on Vercel, where staff download the latest Windows installer. Its files are in `website/` (`website/README.md` has a short version of this page).

## What it serves

| Address | What it does |
|---|---|
| `/` | Download page with the version, size, release date and SHA-256 checksum |
| `/download` | Goes straight to the latest `.exe` (a rewrite to `/api/latest?download=1`, which answers with a 302 redirect). Use this link in emails and on the CRM's "Desktop app required" page. |
| `/api/latest` | The same information as JSON: `version`, `fileName`, `size`, `publishedAt`, `downloadUrl`, `sha256` |

"Latest" means the newest **published** GitHub Release of this repository. GitHub's "latest release" ignores drafts and pre-releases, so a build appears here only after it has been tested and its release published ([ci-and-releases.md](ci-and-releases.md#6-distribute)). The site never stores the installer: `/download` redirects to the file on GitHub. Vercel caches the answer for 5 minutes, so a newly published release appears within about 5 minutes.

### The CRM's own download link

**crm.itonlinelearning.com/download/windows/app** goes to the same installer without Vercel. It is a `RedirectMatch` in the root `.htaccess` to `…/releases/latest/download/ITOL-Recruitment-CRM-Setup.exe`, a fixed-name copy of the installer that the release workflow attaches to every release. Apache handles it before PHP, so desktop-only mode never blocks it.

## Setting it up on Vercel

1. In Vercel, choose **Add New → Project** and import this repository.
2. Set **Root Directory** to `website`. Leave **Framework Preset** as **Other**, with no build command. `vercel.json` sets the rest.
3. Click **Deploy**. Add a domain under **Settings → Domains** if wanted, for example `download.itonlinelearning.com`.

Vercel redeploys automatically when `website/` changes on `main` (standard Vercel Git integration).

## Settings

Optional environment variables in Vercel (**Settings → Environment Variables**):

| Name | Use |
|---|---|
| `GITHUB_TOKEN` | A fine-grained token with read-only **Contents** access to this repository. Not needed while the repository is public; required if it becomes private. Also raises GitHub's rate limit. |
| `GITHUB_REPO` | Only if the repository moves. Default: `ITOL-Recruitment-Software/ITOL-Recruitment-CRM-Windows`. |

## Files

| File | Purpose |
|---|---|
| `website/public/index.html`, `style.css`, `script.js` | The page (no external fonts or scripts) |
| `website/api/latest.js` | Looks up the latest release on GitHub; finds the asset matching `ITOL-Recruitment-CRM-Setup-*.exe` |
| `website/vercel.json` | Output folder, `/download` rewrite, security headers (CSP, no framing, nosniff) |
| `website/public/icon.png`, `itol-logo.png` | Images |
| `tests/website/latest.test.js` | Tests (`npm test` in the repository root) |

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| The page says there is no release | No release has been **published** yet (drafts don't count), or the installer asset name doesn't match `ITOL-Recruitment-CRM-Setup-<version>.exe` |
| An old version is offered | Wait 5 minutes for the cache; check the new release isn't still a draft or marked pre-release |
| Errors after the repository went private | Add `GITHUB_TOKEN` in Vercel |
| `/download/windows/app` on the CRM gives 404 | The latest published release has no `ITOL-Recruitment-CRM-Setup.exe` (fixed-name copy) attached, or `.htaccess` on the server is out of date |
