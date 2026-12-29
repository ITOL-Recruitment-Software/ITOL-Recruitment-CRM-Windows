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
- Keyboard: **F5** reloads the CRM (File menu), **Ctrl+R** / **Ctrl+Shift+R** reload / force-reload, **Alt+Left** / **Alt+Right** back / forward, **Ctrl+=** / **Ctrl+-** / **Ctrl+0** zoom the CRM page, **F11** full screen (hides the title bar), **Ctrl+Shift+Alt+D** the developer debug window ([debug-window.md](debug-window.md)).
- **Help → Check for updates…** and **Help → About**.
- Window size, position and maximised state are saved in `%APPDATA%\ITOL Recruitment CRM\window-state.json`.
- Activity, JavaScript errors and failed requests are logged to `%APPDATA%\ITOL Recruitment CRM\logs\itol-crm.log` ([debug-window.md](debug-window.md#log-file)).
- The installer registers the `itol-crm://` link scheme, so a browser page can hand a CRM page to the app (used by [desktop-only mode](desktop-only.md)).

## Title bar and window themes

The window has its own title bar instead of the plain Windows one. From left to right it shows:
- the ITOL logo;
- the **File / View / Window / Help** menus;
- **back**, **forward** and **reload**;
- the current CRM page name;
- the **Theme** button.

Windows still draws its own minimise / maximise / close buttons on the right, in the theme's colours. Double-clicking the empty part of the bar maximises or restores the window, and you can drag the bar to move the window. A thin line under the bar shows when a page is loading.

### Window themes

Pick one from the **Theme** button in the title bar, or **View → Theme**. The choice is saved on that computer in `%APPDATA%\ITOL Recruitment CRM\window-theme.json`. A theme colours the title bar, the window buttons, the window background and the splash screen. The CRM pages keep their own light/dark mode.

| Theme | Look |
|---|---|
| **ITOL Teal** (default) | Deep navy with the ITOL teal accent |
| **Midnight** | Near-black with a soft violet accent |
| **Cloud** | Light and bright, for daytime work |
| **Forest** | Calm deep green with a mint accent |
| **Ember** | Warm charcoal with a sunset orange accent |

**To add or change a theme**, edit `THEMES` in `desktop/themes.js`.
- Colours used by Windows (`bar`, `text`, `window`) must be `#rrggbb`.
- `tests/desktop/themes.test.js` checks the colours and that the title text is readable (contrast at least 4.5:1). Update the expected list there when you add a theme.

### How it works

- The window's own web contents is the title bar: `desktop/titlebar.html`, `titlebar.css` and `titlebar.js`. Its preload is `titlebar-preload.js`, which exposes `window.itolTitleBar`.
- The CRM is shown underneath in a separate view (`crmView` in `desktop/main.js`). The CRM pages only get `window.itolDesktop`; they can't use the title bar's bridge, and the title bar's IPC only accepts calls from `titlebar.html`.
- Title bar height: `TITLEBAR_HEIGHT` (36px) in `desktop/main.js`.
- The menus in the title bar open the normal application menu, so keyboard shortcuts still work. Zoom and developer tools act on the CRM page.

## Documents, Paint and Settings

Three buttons in the title bar, next to Reload. Each opens a menu.

### Documents: PDF and Word reader

- **Open PDF or Word document…** (Ctrl+O). You can pick several files at once.
- **Recent documents** lists the last 8 files opened this way. **Clear recent documents** empties the list.
- **From the CRM:** clicking a PDF or Word file in the CRM, such as a CV, opens it in the reader instead of downloading it. Settings → **Open PDF and Word files from the CRM in the app** turns this off. These files are kept in a temporary folder that is emptied when the app closes, and they're never added to Recent documents.

| | PDF reader | Word reader |
|---|---|---|
| Built on | Mozilla PDF.js (the reader in Firefox) | docx-preview |
| Reading | Pages, thumbnails, outline, zoom, rotate, presentation mode | Pages as in Word, zoom (Ctrl+= / Ctrl+- / Ctrl+0 fits the width) |
| Find | Ctrl+F, with highlight all and match case | Ctrl+F, Enter / Shift+Enter for the next or previous match |
| Notes | Highlight, text, freehand drawing and pictures, saved into the PDF with Save | — |
| Other | Print, Save | Print, Save a copy, Open in Word |

- The Word reader shows `.docx` files. For an older `.doc` file it offers **Open in Word**.
- Very unusual Word layouts can look slightly different from Word. **Open in Word** is always there.

### Paint

- **New drawing** (Ctrl+Shift+N), **Draw on this page** (Ctrl+Shift+D: a picture of the CRM page that's open now, to mark up and send), and **Open a picture to draw on…**.
- **Tools:** pen, highlighter, eraser, line, arrow, rectangle, circle (filled or outline; hold Shift for a square or circle), text, fill and pick colour.
  - Keys: P, H, E, L, A, R, C, T, F, I.
- **Colours and size:** 12 colours plus a custom colour, and a size slider.
- **Editing:** undo / redo (Ctrl+Z / Ctrl+Y, last 25 steps), clear, zoom.
- **Pictures in and out:** paste a picture (Ctrl+V), copy the drawing (Ctrl+C) to paste into Outlook, Teams or Word, and save it as PNG or JPEG (Ctrl+S).

### Settings

| Item | What it does |
|---|---|
| Window theme | The five themes (see above) |
| Page zoom | Zoom the CRM page in or out, or back to actual size |
| Start with Windows | Opens the app when you sign in to Windows (installed app only) |
| Desktop notifications | Pop-ups for new alerts. Off: alerts still show in the CRM and the tray. |
| Keep running in the tray when the window is closed | Closing the window hides it; the app keeps checking for alerts. **Quit** in the tray menu really closes it. Off by default (closing quits, as before). |
| Open PDF and Word files from the CRM in the app | See Documents |
| Check for updates…, About | As in the Help menu (which also has Record a problem…) |

Saved per computer in `%APPDATA%\ITOL Recruitment CRM\app-settings.json` (`desktop/app-settings.js`).

### How it works (developers)

- **Where the tools load from:** the tool windows load from the app's own `itol-tools://app/` address (`desktop/tools/protocol.js`). CRM pages can't read it, and the tool windows can't open any other address; links inside a document open in the browser.
- **How documents reach the readers:** the readers never see file paths. The main process gives each opened document a random token (`/doc/<token>`), which is forgotten when its window closes.
- **The bridge:** tool pages get Node through nothing but `window.itolTools` (`desktop/tools/tools-preload.js`): document info, find, save/copy/paste picture, open in Word, save a copy.
- **Where the libraries come from:**
  - **PDF.js** is downloaded by `npm install` / `npm ci` (`postinstall` → `tools/fetch-pdfjs.js`) into the git-ignored `desktop/vendor/pdfjs/`. It's pinned to one version and checked against its SHA-256. To update it, change `VERSION` and `SHA256` in that script.
  - **docx-preview** and **jszip** are normal npm dependencies, served from `node_modules`.
- **Licences:** PDF.js and docx-preview are Apache-2.0, and jszip is MIT. Their licence files ship with the app.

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

## Tray icon and alert pop-ups

- An **ITOL icon in the notification area** (system tray). It gets a **red dot** when there are unread alerts, the taskbar button gets a red dot too, and hovering shows the count.
- **Click** the icon to bring the CRM to the front. **Right-click** for: Open CRM, the **latest 5 alerts** (unread ones marked ●; click to open), **Pause alerts for 1 hour** (or Resume, showing until when), **Keep running in the tray when the window is closed**, and **Quit**.
- **New alerts** pop up. They look like the CRM's Notifications list (same card, colours, and the CRM's light or dark mode):
  - when the CRM window is in front, inside the page, top right;
  - when it isn't (minimised, behind other windows or in the tray), in the bottom-right corner of the screen, on top of other apps.

  Up to three at a time, for 12 seconds (longer while the mouse is over them), with:
  - **Open student** (or **Open** for other alerts): opens the page in the app and marks the alert read;
  - **Snooze 1 hour**: hides it; it pops up again in an hour if it is still unread;
  - **Mark as read**, and × to just close it.
- Everything goes through the CRM's own alerts: the page's Alerts bell (`assets/js/notifications.js`) sends the tray its unread count and latest alerts, and marks alerts read when the tray or pop-up asks. Nothing is stored in the app, and the pop-up only ever sends back an alert's number; the app looks the alert up itself.
- With **Keep running in the tray** on, the page keeps checking every minute while the window is hidden.
- Alert pop-ups respect **Desktop notifications** (Settings) and **Pause alerts**. With an older CRM that doesn't send tray updates, the icon just opens the app and the older Windows notifications are used.
- Code: `desktop/tray.js` (checks, menu, snoozes, red dot; tested in `tests/desktop/tray.test.js`), `desktop/alerts/` (the pop-up window: `alerts-window.js`, `popup.html`, `popup.js`, `popup.css`, `popup-preload.js`), wired up in `setupTray()` in `desktop/main.js`.

## Record a problem

**Help → Record a problem…** lets staff show support what went wrong:

1. A small **Record a problem** bar opens on top of the CRM. It says what will happen: only the CRM window is recorded, for up to 2 minutes, with no sound, and nothing is sent until they press Send.
2. **Start recording**: the bar turns red and shows **Recording 0:12 / 2:00** with **Stop** and **Discard**. It stops by itself at 2 minutes.
3. They watch the recording back, write **What went wrong?** (required), and choose whether to include the app's recent log (ticked; the logger already hides personal details). **Send to support**, **Record again** or **Discard**.
4. The app creates a support ticket ("Recorded problem: …", category Something isn't working, with the page they were on, app version and Windows version) and uploads the recording and log to it, showing progress. **Open the ticket** goes to it in the CRM.

How it works (developers):

- `desktop/recorder/recorder.js` opens the window and does the sending; `recorder.html`, `recorder-ui.js`, `recorder.css`, `recorder-preload.js` are the window. Tested in `tests/desktop/recorder.test.js`.
- The recorder runs in its own session (`itol-recorder`), sandboxed, with a strict CSP; its screen capture can only ever get the main window (`getMediaSourceId()`), and its own window is hidden from capture.
- Sending uses the CRM sign-in already in the app: `actions/support_token.php` for the form token, then `actions/process_support.php` (`create`, `attach_start`, `attach_chunk` in 1.5 MB pieces, `attach_finish`). If the CRM is older and doesn't know about recordings, the user is told to ask an admin to update it.
- The CRM side is described in [features/support.md](features/support.md).

## The CRM bridge (`window.itolDesktop`)

`desktop/crm-preload.js` gives CRM pages a small API, which they feature-detect (`if (window.itolDesktop)`):

| Call | Does |
|---|---|
| `notify(title, body, url)` | Shows a Windows notification; clicking it opens `url` in the app. Used by `assets/js/notifications.js`. |
| `tray.update({unread, items})`, `tray.onAction(cb)` | Send the bell's unread count and latest 5 alerts to the tray; get back `{op: 'read', id}` when the tray or pop-up marks one read |
| `alerts.show(items)` | Show new alerts in the app's pop-up (newer apps; `notify` is used otherwise) |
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
| `desktop/tray.js`, `desktop/alerts/` | Tray icon, its menu, snoozes and the alert pop-up window |
| `desktop/recorder/` | Help → Record a problem |
| `desktop/crm-preload.js` | `window.itolDesktop` |
| `desktop/splash.html` | Splash screen (coloured by the window theme) |
| `desktop/app-settings.js` | The Settings menu's saved choices and recent documents |
| `desktop/tools/` | PDF / Word reader and Paint: `tools.js` (windows, menus' actions, CRM file hand-off), `protocol.js` (the `itol-tools://` address), `tools-preload.js`, `word.*`, `paint.*`, `tools.css` |
| `tools/fetch-pdfjs.js` | Downloads PDF.js into `desktop/vendor/pdfjs/` (runs on `npm install`) |
| `desktop/themes.js` | The five window themes; load and save the chosen one |
| `desktop/titlebar.html`, `titlebar.css`, `titlebar.js`, `titlebar-preload.js` | The custom title bar and its locked-down bridge |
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
