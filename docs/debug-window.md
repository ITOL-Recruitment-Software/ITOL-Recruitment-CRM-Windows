# Developer debug window

(Formerly `docs/DEBUG.md`, which now points here.)

The Windows app has a hidden, PIN-protected debug window for investigating problems in production: what the CRM page is doing, what failed, and whether the server is healthy.

## Opening it

1. In the CRM window, press **Ctrl + Shift + Alt + D**. There's no menu item, so ordinary users won't come across it.
2. Enter the **4-digit developer code**.
3. The window locks again when you close it, when you click **Lock**, or after **15 minutes** without use.

Wrong codes: after 5 wrong codes the window locks for 5 minutes, then 10, 20 and so on, up to 24 hours. The count is saved on the PC, so restarting the app doesn't reset it. Every unlock and every wrong code is written to the log.

## Setting the code

The code isn't stored in the repository or the app. The build stores only a salted scrypt hash.

1. In GitHub, go to **Settings → Secrets and variables → Actions → New repository secret**.
2. Name: `ITOL_DEBUG_PIN`. Value: your 4-digit code. Obvious codes such as `0000` or `1234` are refused.
3. Run the **Build Windows Desktop Installer** workflow. The build creates `desktop/debug/pin.json` (the hash) and packages it.
4. To change the code, update the secret and rebuild.

Without the secret, the build still works but the debug window shows "Debug access is not set up in this build."

For local development (`npm start`), you can instead run `set ITOL_DEBUG_PIN=xxxx` first. Release builds ignore this variable.

Never share the code in chat, email or tickets, and never commit `desktop/debug/pin.json`; it's git-ignored.

## What it shows

| Tab | Use it for |
|---|---|
| **Overview** | The CRM page's address, load timings, slowest files, memory, DOM size and recent problems. Also app/Electron/Windows versions, data folder, log file, and cookie names and flags (never values) |
| **Console** | Live `console` messages and JavaScript errors from CRM pages, with file and line. Filter, search, pause, copy |
| **Network** | Every request the CRM makes: method, status, type, time. Filter to failed or slow (over 1 s) |
| **Events** | App events: page loads, load failures, crashes and hangs, blocked links, denied permissions, downloads, certificate errors |
| **Connection** | Step-by-step check: network → proxy → DNS → TLS certificate (trust, expiry) → CRM home page → login page, with timings |
| **Server** | Server health from `actions/dev_diagnostics.php` (see below) |
| **Tools** | Open DevTools on the CRM window, reload (with or without cache), open a CRM page, reset zoom, take a screenshot, **export a diagnostics report**, open the logs folder, clear the cache, cookies or all app data |
| **Log file** | The end of `logs/itol-crm.log` |

**Server checks** need you to be logged in to the CRM, in the main window, with an account whose role is **developer** (to give someone that role, see [how-to.md](how-to.md#give-someone-the-developer-role)). Other accounts get "does not have the developer role". The server check covers:
- **Deployment:** required files are present, retired files (such as `preview_login.php`) are gone, and when files last changed.
- **PHP:** version, extensions, `display_errors`, error logging, limits.
- **Database:** connection time, the expected tables, and row counts.
- **Storage:** the uploads and session folders are writable, and free disk space.
- **Configuration:** HTTPS, `APP_DEBUG`, whether ATS AI is configured, session cookie flags.
- **PHP errors:** the last 80 lines of up to 4 PHP error logs.

## Log file

The app always writes events, JavaScript errors and failed requests to:

```
%APPDATA%\ITOL Recruitment CRM\logs\itol-crm.log
```

The log is 1 MB, with 3 older copies kept. So when a user reports a problem, you can look at the log (or ask them for it) even if the debug window wasn't open at the time.

## Privacy and safety

- It never records request or response bodies, headers or cookie values. Query values with sensitive names (tokens, passwords, keys, codes) are shown as `***`, and email addresses as `[email]`.
- The debug window runs sandboxed, with no access to Node or files. The CRM page can't see or call the debug window. Every action is checked in the app's main process, and only while unlocked.
- **Open a CRM page** accepts only addresses on the CRM site.
- **Clearing data** asks for confirmation and only affects this PC. Nothing on the server is changed by the debug window. The server check only reads.
- A 4-digit code is a convenience lock, not strong security. The real protections are the lockout, the server's developer-role check, and the fact that the window can't do more than a browser's own developer tools could for the same user.

## Files

| File | Purpose |
|---|---|
| `desktop/debug/debug-window.js` | Window, PIN unlock, IPC, tools |
| `desktop/debug/preload.js` | The `itolDebug` API given to the window |
| `desktop/debug/debug.html`, `debug.css`, `debug.js` | Interface |
| `desktop/debug/logger.js` | In-memory logs and the log file |
| `desktop/debug/pin.js` | PIN hash and lockout |
| `desktop/debug/diagnostics.js` | System, connection, page and server checks |
| `tools/make-debug-pin.js` | Build step: secret → `pin.json` |
| `actions/dev_diagnostics.php` | Server diagnostics (developer role only) |
| `tests/desktop/` | Unit tests (`npm test`) |
