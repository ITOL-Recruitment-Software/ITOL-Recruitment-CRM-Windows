# ITOL Recruitment CRM for Windows

The Windows application is a secure Electron desktop client for the existing ITOL Recruitment CRM, with a native Windows application menu, branded startup splash screen, and remembered window dimensions and position.

## Architecture

- The existing PHP CRM remains hosted on the secured ITOL web server.
- The existing MySQL/MariaDB database remains server-side.
- The desktop application opens the CRM over HTTPS.
- Candidate CVs, attachments, authentication and business data remain under the existing server-side controls.
- No database password or candidate file collection is packaged into the Windows installer.

This avoids distributing database credentials to employee computers and creating separate local copies of recruitment records.

## Development

Requirements:

- Windows 10 or later (64-bit)
- Node.js 22 or later
- Access to the deployed ITOL CRM over HTTPS

Run:

```powershell
npm ci
npm start
```

The default CRM address is `https://crm.itonlinelearning.com`.

To use a different test server during development:

```powershell
$env:ITOL_CRM_URL = "https://your-crm-host.example"
npm start
```

The application rejects non-HTTPS or malformed CRM addresses with an error message instead of crashing.

## Desktop behaviour

- Only one copy of the app runs; opening it again brings the existing window forward.
- If the CRM cannot be reached at start-up, the app offers **Retry** or **Close**. If the connection drops later, it offers **Retry** or **Dismiss**.
- CRM links that open a new window stay inside the app and share the login session. Uploaded files that Chromium cannot display (Word, Excel, zip, etc.) are downloaded instead.
- Links to other websites open in the default browser. Only `https:` and `mailto:` links are handed to Windows; other protocols (`file:`, `ms-*`, `search-ms:` and similar) are blocked.
- The CRM page can use clipboard writes, full screen and notifications. Camera, microphone, location and other device permissions are denied.
- Keyboard: **F5** reloads the CRM (File menu), **Ctrl+R** / **Ctrl+Shift+R** reload / force-reload (View menu), **F11** toggles full screen.
- Window size, position and maximised state are remembered.
- A tray icon shows a red dot for unread alerts and lists the latest five; new alerts pop up with Open student, Snooze 1 hour and Mark as read. Closing the window can keep the app in the tray (Settings, off by default). See `docs/desktop-app.md`.
- **Help → Record a problem** records the CRM window (up to 2 minutes, no sound) and, after the user watches it back and describes the problem, sends it to support as a ticket with the app's recent log.

## Build the Windows installer

```powershell
npm run build:win
```

The NSIS installer is written to `release/`. GitHub Actions can also build it through the **Build Windows Desktop Installer** workflow. The generated installer is published as a workflow artifact.

## Desktop-only access

The CRM server can refuse web browsers and accept only this app. Browsers then show a page that opens the installed app through an `itol-crm://` link. The app needs the `ITOL_APP_KEY` secret at build time. See [docs/DESKTOP_ONLY.md](../docs/DESKTOP_ONLY.md).

## Developer debug window

Press **Ctrl+Shift+Alt+D** in the CRM window and enter the 4-digit developer code. The window shows live console errors, network requests, app events, connection and server checks, and tools. It is disabled unless the build has the `ITOL_DEBUG_PIN` secret. See [docs/DEBUG.md](../docs/DEBUG.md).

## Releases

See [docs/RELEASING.md](../docs/RELEASING.md) for versioning, tagging, installer testing, code signing and rollback.

## Deployment requirements

- The CRM host must be reachable from employee computers.
- The server must use a valid TLS certificate.
- Authentication, role permissions, database access and file storage remain enforced by the PHP application.
- Test the deployed CRM in Electron before distributing the installer.
