# Download website

A one-page site, hosted on Vercel, where staff download the latest Windows installer for the ITOL Recruitment CRM.

- `/`: download page with the version, size, release date and SHA-256 checksum.
- `/download`: goes straight to the latest `.exe`. Use this link in emails and on the CRM's "Desktop app required" page.
- `/api/latest`: the same information as JSON.

The CRM server has its own short link too: **crm.itonlinelearning.com/download/windows/app** goes to the same latest installer without going through Vercel (see `.htaccess`).

"Latest" means the newest **published** GitHub Release of this repository. Drafts and pre-releases are ignored, so a build appears here only after it has been tested and its release published (see [docs/RELEASING.md](../docs/RELEASING.md)). The site never stores the installer itself: `/download` redirects to the file on GitHub.

## Setting it up on Vercel

1. In Vercel, choose **Add New → Project** and import this repository.
2. Set **Root Directory** to `website`. Leave **Framework Preset** as **Other**, with no build command. `vercel.json` sets the rest.
3. Click **Deploy**. Add your own domain under **Settings → Domains** if you want one, for example `download.itonlinelearning.com`.

Optional environment variables (**Settings → Environment Variables**):

| Name | Use |
|---|---|
| `GITHUB_TOKEN` | A fine-grained token with read-only **Contents** access to this repository. Not needed while the repository is public; required if it becomes private. |
| `GITHUB_REPO` | Only if the repository moves. Default: `ITOL-Recruitment-Software/ITOL-Recruitment-CRM-Windows`. |

Vercel caches the answer for 5 minutes, so a newly published release appears within about 5 minutes.

## Files

| File | Purpose |
|---|---|
| `public/index.html`, `style.css`, `script.js` | The page (no external fonts or scripts) |
| `api/latest.js` | Looks up the latest release on GitHub; `/download` redirects to its `.exe` |
| `vercel.json` | Output folder, `/download` route, security headers |

Tests: `npm test` in the repository root (`tests/website/`).
