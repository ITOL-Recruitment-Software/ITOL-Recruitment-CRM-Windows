# Automatic updates for the Windows app

From the version that includes this change, the installed app keeps itself up to date.

## How it works for staff

1. About 15 seconds after the app opens, and every 4 hours after that, it checks for a newer version.
2. If there is one, it downloads in the background while they keep working.
3. When the download finishes, a message asks them to **Restart now** or choose **Later**. Later installs the update the next time they close the app.
4. **Help → Check for updates…** checks straight away. It says "You have the latest version" or reports the problem.

Staff on 1.0.0, which has no automatic updates, need to install the new version once by hand from **crm.itonlinelearning.com/download/windows/app**. After that, updates are automatic.

## Where updates come from

- Updates come from the **published** GitHub Releases of this repository (`build.publish` in `package.json`).
- A tag build only creates a **draft** release, and apps never see drafts. An update reaches staff only after someone has tested the installer and clicked **Publish release** (docs/RELEASING.md, steps 5 and 6).
- **Files the app reads:** each release now includes `latest.yml` (version, file name and SHA-512) and the installer's `.blockmap`. The workflow fails if `latest.yml` is missing.
- **Checks on the download:** the app checks the downloaded file against the SHA-512 in `latest.yml` and never installs an older version. Signed builds also check the publisher's signature.

## Rolling back

Apps never downgrade on their own. To roll back, publish a new patch version built from the older code, for example 1.1.1 containing 1.1.0's code. To stop an update from spreading, edit the GitHub Release and mark it as a **pre-release** or delete it. Apps that haven't downloaded it yet won't see it.

## For developers

| File | Role |
|---|---|
| `desktop/updater.js` | Check, download and prompt flow, built on electron-updater. Tests: `tests/desktop/updater.test.js` |
| `desktop/crm-preload.js` | `window.itolDesktop` for the CRM pages: `notify(title, body, url)`, `appInfo()`, `update.status()`, `update.check()`, `update.install()` and `update.onStatus(cb)` |
| `desktop/notify.js` | Checks Windows notifications from the CRM. Links must stay on the CRM, and there is a limit of 5 a minute. Tests: `tests/desktop/notify.test.js` |

- **Who can call the bridge:** the main process accepts calls only from the main window while it shows a CRM page.
- **When updates are off:** in development (`npm start`), and in builds where electron-updater can't load.
- **Update log:** activity goes to the app log (`logs/itol-crm.log`) and the developer debug window, under "update".
