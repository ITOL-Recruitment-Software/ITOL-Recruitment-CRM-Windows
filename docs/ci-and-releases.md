# CI, releases and the Windows installer

This page covers the GitHub Actions workflows, the repository secrets, the automatic release notes, and the full procedure for releasing (and rolling back) the Windows app. It replaces `docs/RELEASING.md`, which now points here.

Deploying PHP changes to the live CRM is a separate process: see [deployment.md](deployment.md).

## Workflows

| Workflow | File | Runs on | Does |
|---|---|---|---|
| **CI** | `.github/workflows/ci.yml` | Every pull request, every push to `main`, manual | PHP and JavaScript checks and tests (below) |
| **Build Windows Desktop Installer** | `.github/workflows/windows-desktop.yml` | Pull requests and pushes to `main` that change `package.json`, `package-lock.json`, `desktop/**`, `tools/**` or the workflow; tags `v*`; manual | Builds the installer; on a tag, creates a **draft** GitHub Release |
| **Update release notes** | `.github/workflows/release-notes.yml` | Every pull request merged into `main`; manual | Rewrites the "What's changed" part of the next version's notes |
| **Deploy to live** | `.github/workflows/deploy-live.yml` | After **CI** passes on a push to `main`; manual | Uploads the changed CRM files to the live server through the cPanel API, SSH or FTP (`tools/deploy-live.sh`). Off until one set of deploy secrets is added. See [deployment.md](deployment.md#option-c-automatic-deploy-github-action) |

Vercel deploys the download website by itself; there is no workflow for it ([download-website.md](download-website.md)).

### CI checks (ci.yml)

| Job | Steps |
|---|---|
| **PHP syntax check** (PHP 8.1 and 8.3) | `php -l` on every tracked `.php` file; then the PHP unit tests in `tests/` (no-guarantee, reports, support, tasks, calendar, notifications, and GitHub once that feature is merged) |
| **Desktop source check** (Node 22) | `node --check` on `desktop/main.js` and the shared/ATS scripts in `assets/js/`; `npm test`; `package.json` and `package-lock.json` are valid JSON |
| **CI result** | Fails if either job failed or was cancelled. This is the single check to mark as required in branch protection. |

When you add a PHP test file or a front-end script, add it to `ci.yml` too.

### Installer build (windows-desktop.yml)

On `windows-latest`, with Node 22:

1. `npm ci`, then `npm run check`.
2. On a tag: fail if the tag doesn't equal `v` + the `package.json` version.
3. `tools/make-debug-pin.js` turns the `ITOL_DEBUG_PIN` secret into `desktop/debug/pin.json` (warning and no debug window if missing).
4. `tools/make-app-key.js` turns the `ITOL_APP_KEY` secret into `desktop/app-key.json` (warning if missing: that build can't open a desktop-only CRM).
5. Code signing if `WIN_CSC_LINK` is set; otherwise an unsigned build with a warning.
6. `npm run build:win -- --publish never`; fail if `release/latest.yml` is missing.
7. `SHA256SUMS.txt`, signature status report, and upload of the `.exe`, `.blockmap`, `latest.yml` and checksums as the workflow artifact (kept 90 days for tags, 14 otherwise).
8. **draft-release** job (tags only): adds the fixed-name copy `ITOL-Recruitment-CRM-Setup.exe`, then creates (or updates) a **draft** GitHub Release with all the files and the text from `.github/release-notes/<tag>.md`.

## Secrets

Repository secrets (GitHub → **Settings → Secrets and variables → Actions**). Only the names are listed here; never write the values anywhere else.

| Secret | Used by | Purpose | If missing |
|---|---|---|---|
| `ITOL_DEBUG_PIN` | Installer build | 4-digit code for the developer debug window ([debug-window.md](debug-window.md#setting-the-code)) | Debug window disabled in that build |
| `ITOL_APP_KEY` | Installer build | Desktop key, same value as `DESKTOP_APP_KEY` on the server ([desktop-only.md](desktop-only.md)) | Build can't open a desktop-only CRM |
| `WIN_CSC_LINK` | Installer build | Code-signing certificate (`.pfx` as base64) | Unsigned installer (SmartScreen warning) |
| `WIN_CSC_KEY_PASSWORD` | Installer build | Certificate password | |

`GITHUB_TOKEN` (`github.token`) is provided by GitHub automatically; the release workflows use it to create releases and push the notes. The download website's `GITHUB_TOKEN` is a separate setting in Vercel.

## Pull requests

`.github/pull_request_template.md` asks for:

- **What changed**;
- **Release notes**: one line for staff, used in the next release's notes. Write `none` to leave the pull request out (or add the `skip-release-notes` label); leave it empty to use the title;
- **Testing**: how it was tested.

## Release notes

One file per version in `.github/release-notes/`, named after the tag: `v1.0.1.md`, `v1.1.0.md`. The installer build uses it as the GitHub Release text (and replaces the text of an existing release with it).

Write for staff and managers first (what changed for them, what they need to do), with technical detail under its own heading at the end.

### Updated automatically after every merge

The **Update release notes** workflow runs after every pull request merged into `main`. It rewrites the **What's changed** section of the next version's file, between `<!-- auto-release-notes:start -->` and `<!-- auto-release-notes:end -->`, with every pull request merged since the last release tag, grouped into **New and improved** and **Fixes**, each linked.

- **Which file:** the version in `package.json`, e.g. `v1.1.0.md`. If that version is already tagged, the next patch version gets the notes instead, until someone bumps `package.json`. A missing file is created.
- **Wording:** a pull request's `## Release notes` section, else its title. Titles starting with "Fix" go under Fixes. Version pull requests ("Release v1.2.3") are left out.
- **Your own text is kept:** anything outside the markers stays as written, such as the **For staff** summary. Write that summary before tagging.
- **Commit:** "Update release notes for vX.Y.Z" (no `[skip ci]`: a tag on a commit that says `[skip ci]` never builds), committed under the name of the person who merged the pull request (or ran the workflow), so no bot account appears among the contributors.
- **Run it by hand:** Actions → Update release notes → Run workflow.

The generator is `tools/release-notes.js`, tested in `tests/release-notes/`. `.github/release-notes/README.md` has a short version of this section.

## Releasing the Windows app

This covers the **Windows desktop installer** only. Nothing is published automatically: every release is built by GitHub Actions, tested by a person, and then distributed by hand.

### 1. Before a release

- All changes for the release are merged into `main` through approved pull requests.
- The **CI result** check and the **Build Windows Desktop Installer** workflow are green on `main`.
- The Phase 1 and Phase 2 items on the roadmap (#20) for this release are closed.

### 2. Choose the version number

Use `MAJOR.MINOR.PATCH`:

| Change | Example |
|---|---|
| Bug fixes only | 1.0.0 → 1.0.1 |
| New features, backwards compatible | 1.0.1 → 1.1.0 |
| Change that needs users or IT to do something (new server address, new Windows requirement) | 1.1.0 → 2.0.0 |

### 3. Bump the version (pull request)

```powershell
git checkout -b release/v1.1.0 main
npm version 1.1.0 --no-git-tag-version   # updates package.json and package-lock.json
# write the release notes: .github/release-notes/v1.1.0.md
git add -A
git commit -m "Release v1.1.0"
git push -u origin release/v1.1.0
```

Write the release notes in `.github/release-notes/v1.1.0.md` (see [Release notes](#release-notes) above): what changed for staff first, technical detail after. The **What's changed** list of merged pull requests is already there: the Update release notes workflow keeps it current after every merge. The release build uses this file as the GitHub Release text.

Open a pull request into `main`, list the changes since the last release in the description, and get it approved and merged.

### 4. Tag the release

After the version pull request is merged:

```powershell
git checkout main
git pull
git tag v1.1.0
git push origin v1.1.0
```

The tag starts the **Build Windows Desktop Installer** workflow. It fails if the tag doesn't match `package.json`.

Tag from the command line, not from **Releases → Draft a new release → Create new tag**. A release you publish yourself has no installer attached, and it becomes the "latest" release, so the website's download link breaks until the build is attached. The tag build makes the draft release for you.

If no build starts (Actions shows no run for the tag), check that the version pull request was merged and that the tagged commit's message doesn't contain `[skip ci]`. The workflow artifact contains:

- `ITOL-Recruitment-CRM-Setup-1.1.0.exe`
- `SHA256SUMS.txt`

Tag builds are kept for 90 days.

### 5. Test the installer (required)

Download the artifact and test on **Windows 10** and **Windows 11** (64-bit), each on a clean user profile if possible:

- [ ] The checksum matches `SHA256SUMS.txt` (`Get-FileHash .\ITOL-Recruitment-CRM-Setup-1.1.0.exe`)
- [ ] The installer shows ITOL as the publisher (signed builds) and the ITOL icon
- [ ] Installs to the chosen folder; desktop and Start menu shortcuts work
- [ ] The splash screen shows, then the CRM login page loads over HTTPS
- [ ] Log in with a **test account** and open contacts, a contact page and reports. Don't change production records.
- [ ] Uploaded files: a PDF opens in the app and a Word file downloads
- [ ] External links open in the default browser
- [ ] Disconnect the network: the error dialog appears and Retry works after reconnecting
- [ ] Opening the app a second time focuses the existing window
- [ ] Window size and position are remembered after closing and reopening
- [ ] Uninstall removes the app and its shortcuts
- [ ] Upgrading over the previous version keeps working

If any check fails, don't distribute the installer. Open an issue, fix it through a pull request, and release a new patch version.

### 6. Distribute

- The tag build has already created a **draft** GitHub Release with the `.exe` and `SHA256SUMS.txt` attached. Its text comes from `.github/release-notes/<tag>.md`. Open it under **Releases**, check it, and click **Publish release**.
- Publishing also sends it as an automatic update, within about 4 hours, to every installed app version that has automatic updates. Apps download it in the background and ask staff to restart ([desktop-app.md](desktop-app.md#automatic-updates)). This is another reason to finish step 5 first.
- Publishing also makes it the download at **crm.itonlinelearning.com/download/windows/app** (a redirect in `.htaccess` to the release's fixed-name copy, `ITOL-Recruitment-CRM-Setup.exe`), straight away.
- Publishing makes it the download on the website (`website/`, hosted on Vercel) within about 5 minutes. Drafts and pre-releases are never offered there, so don't publish until step 5 has passed.
- Share the installer through the agreed internal channel (for example IT's software deployment tool or a shared drive). Don't send it as an email attachment.
- Keep the previous release's installer available.

### 7. Roll back

The desktop app only displays the CRM from the server and keeps no business data on the PC, so rolling back is safe:

1. Uninstall the faulty version, or install the previous one over it.
2. Install the previous release's `.exe` from its GitHub Release, or the previous tag's workflow artifact.
3. Open an issue that describes the fault, and mark the faulty GitHub Release as not recommended.

The user's saved window size and position (`%APPDATA%\ITOL Recruitment CRM\window-state.json`) is compatible across versions.

Installed apps never downgrade by themselves. To move everyone back, publish a new patch version built from the older code (for example 1.1.1 containing 1.1.0's code); to stop a bad update spreading, mark its release as a pre-release or delete it ([desktop-app.md](desktop-app.md#stopping-or-rolling-back-an-update)).

### Publisher name

The app's publisher is **Darren van der velde**.
- `author.name` in `package.json` becomes the Windows *Company* in the `.exe` file details and the *Publisher* in Settings → Apps / Programs and Features.
- `build.copyright` adds "Copyright © 2026 Darren van der velde". Write the year out: electron-builder can't expand `${...}` placeholders here, and the build fails if you use one.
- `tests/desktop/publisher.test.js` checks both.

This does **not** remove the blue SmartScreen "Unknown publisher" warning. Only signing the installer with a code-signing certificate does that (below). The certificate must be issued to the publisher name you want Windows to show: an individual certificate in your own name, or an organisation certificate in the company's name. If that name differs from `author.name`, change `author.name` to match.

Don't set `build.win.publisherName` until **every** release is signed with that certificate. With it set, automatic updates refuse any installer whose signature doesn't match that name, so an unsigned release would stop staff from updating. The publisher test checks it is unset.

### Code signing

Unsigned installers trigger a Windows SmartScreen warning ("Windows protected your PC", "Unknown publisher"). To sign:

1. Buy an **OV or EV code-signing certificate** issued to the publisher name (see above). EV certificates build SmartScreen trust immediately. Most certificates are now issued on a hardware token or a cloud signing service; check that the provider supports signing from CI.
2. For a `.pfx` certificate, add two repository secrets (Settings → Secrets and variables → Actions):
   - `WIN_CSC_LINK`: the `.pfx` file as base64 (`[Convert]::ToBase64String([IO.File]::ReadAllBytes("cert.pfx"))`)
   - `WIN_CSC_KEY_PASSWORD`: the `.pfx` password
3. The next build signs automatically; the "Report signature status" step shows `Valid`.
4. For a cloud signing service (for example Azure Trusted Signing), configure electron-builder's `win.azureSignOptions` instead. Make that change in a separate pull request.

Never commit a certificate or password to the repository.


## Versioning

`package.json` `version` is the app version; tags are `v` + that version. The CRM's PHP code has no version number of its own; it is identified by its commit.
