# The Windows desktop app

**ITOL Recruitment CRM for Windows** is an Electron app that shows the live CRM (`https://crm.itonlinelearning.com`) in its own window. It adds a Windows menu, a splash screen, remembered window size, Windows notifications, automatic updates, a hidden developer debug window and, optionally, desktop-only access.

The app contains **no CRM code and no data**. The PHP CRM, the database and uploaded files stay on the server; no database password or candidate file is packaged into the installer. Rolling back or reinstalling the app is therefore always safe.

`desktop/README.md` has a shorter version of this page for people browsing the `desktop/` folder.

## Behaviour

- Only one copy runs; opening it again brings the existing window forward.
- If the CRM can't be reached at start-up, the app offers **Retry** or **Close**. If the connection drops later, **Retry** or **Dismiss**.
- CRM links that open a new window stay in the app and share the sign-in. Uploaded files Chromium can show (PDF, images, text) open in an app window; others (Word, Excel, zip…) download (`VIEWABLE_EXTENSIONS` in `desktop/main.js`).
- Links to other websites open in the default browser. Only `https:` and `mailto:` links are handed to Windows (`EXTERNAL_PROTOCOLS`); `file:`, `ms-*`, `search-ms:` and the like are blocked.
- The CRM page may use clipboard writes, full screen and notifications (`ALLOWED_PERMISSIONS`). Camera, microphone, location and other device permissions are denied.
- Keyboard: **F5** reloads the CRM (File menu), **Ctrl+R** / **Ctrl+Shift+R** reload / force-reload, **F11** full screen, **Ctrl+Shift+Alt+D** the developer debug window ([debug-window.md](debug-window.md)).
- **Help → Check for updates…** and **Help → About**.
- Window size, position and maximised state are saved in `%APPDATA%\ITOL Recruitment CRM\window-state.json`.
- Activity, JavaScript errors and failed requests are logged to `%APPDATA%\ITOL Recruitment CRM\logs\itol-crm.log` ([debug-window.md](debug-window.md#log-file)).
- The installer registers the `itol-crm://` link scheme, so a browser page can hand a CRM page to the app (used by [desktop-only mode](desktop-only.md)).

## Automatic updates

From version 1.0.1 the installed app keeps itself up to date.

### How it works for staff

1. About 15 seconds after the app opens, and every 4 hours after that, it checks for a newer version (`FIRST_CHECK_DELAY_MS`, `CHECK_INTERVAL_MS` in `desktop/updater.js`).
2. If there is one, it downloads in the background while they keep working.
3. When the download finishes, a message asks them to **Restart now** or choose **Later**. Later installs the update the next time they close the app.
4. **Help → Check for updates…** checks straight away. It says "You have the latest version" or reports the problem in plain words ("No connection to the update server", "No published update was found", and so on: `friendlyError()`).

Staff on 1.0.0, which has no automatic updates, need to install the new version once by hand from **crm.itonlinelearning.com/download/windows/app**. After that, updates are automatic.

### Where updates come from

- Updates come from the **published** GitHub Releases of this repository (`build.publish` in `package.json`).
- A tag build only creates a **draft** release, and apps never see drafts. An update reaches staff only after someone has tested the installer and clicked **Publish release** ([ci-and-releases.md](ci-and-releases.md#5-test-the-installer-required), steps 5 and 6).
- Each release includes `latest.yml` (version, file name and SHA-512) and the installer's `.blockmap`. The build fails if `latest.yml` is missing.
- The app checks the download against the SHA-512 in `latest.yml` and never installs an older version (`allowDowngrade = false`, `allowPrerelease = false`). Signed builds also check the publisher's signature.

### Stopping or rolling back an update

Apps never downgrade on their own. To roll back, publish a new patch version built from the older code, for example 1.1.1 containing 1.1.0's code. To stop an update from spreading, edit the GitHub Release and mark it as a **pre-release** or delete it; apps that haven't downloaded it yet won't see it.

### When updates are off

In development (`npm start`), and in builds where electron-updater can't load. Update activity is logged under "update" in the app log and the debug window.

## The CRM bridge (`window.itolDesktop`)

`desktop/crm-preload.js` gives CRM pages a small API, which they feature-detect (`if (window.itolDesktop)`):

| Call | Does |
|---|---|
| `notify(title, body, url)` | Shows a Windows notification; clicking it opens `url` in the app. Used by `assets/js/notifications.js`. |
| `appInfo()` | App and Electron versions |
| `update.status()`, `update.check()`, `update.install()`, `update.onStatus(cb)` | Update status and actions |

The main process accepts these calls only from the main window while it shows a CRM page. `desktop/notify.js` checks each notification: the link must stay on the CRM, title and body are shortened (120 / 300 characters), and at most 5 notifications a minute are shown.

## Files

| File | Role |
|---|---|
| `desktop/main.js` | App start, window, menus, CRM address, link and download handling, permissions, desktop key header, IPC |
| `desktop/app-access.js` | Desktop key loading and `itol-crm://` links ([desktop-only.md](desktop-only.md)) |
| `desktop/updater.js` | Update check, download and prompt (electron-updater) |
| `desktop/notify.js` | Notification checks |
| `desktop/crm-preload.js` | `window.itolDesktop` |
| `desktop/splash.html` | Splash screen |
| `desktop/assets/` | Icons and logo |
| `desktop/debug/` | Developer debug window ([debug-window.md](debug-window.md)) |
| `package.json` → `build` | electron-builder settings: app id, product name, files to package, `itol-crm` protocol, NSIS installer options, GitHub publish target |
| `tests/desktop/` | Unit tests (`npm test`) |

Generated at build time and git-ignored: `desktop/debug/pin.json` (debug PIN hash) and `desktop/app-key.json` (desktop key).

## Development

Requirements: Windows 10 or later (64-bit), Node.js 22 or later, access to a CRM over HTTPS.

```powershell
npm ci
npm start
```

| Environment variable (development only) | Use |
|---|---|
| `ITOL_CRM_URL` | Use another CRM address, e.g. a staging server. Must be HTTPS; a bad address shows an error instead of crashing. |
| `ITOL_DEBUG_PIN` | A 4-digit code for the debug window in `npm start` (release builds ignore it) |
| `ITOL_APP_KEY` | The desktop key in `npm start` (release builds ignore it) |

```powershell
$env:ITOL_CRM_URL = "https://your-staging-host.example"
npm start
```

`npm run check` syntax-checks every desktop file. `npm test` runs the unit tests.

## Building the installer

```powershell
npm run build:win     # NSIS installer in release/
npm run build:dir     # unpacked app, for a quick look
```

Release builds are made by GitHub Actions, not on a PC: see [ci-and-releases.md](ci-and-releases.md).

## Deployment requirements

- The CRM host must be reachable from staff PCs, with a valid TLS certificate.
- Sign-in, roles, database access and files remain enforced by the PHP CRM.
- Test the deployed CRM in the app before distributing an installer.
