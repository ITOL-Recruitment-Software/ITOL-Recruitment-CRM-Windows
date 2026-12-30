# Troubleshooting

Start with the symptom. Where to find logs is in [deployment.md → Logs](deployment.md#logs-where-to-look-when-something-breaks). The dated record of the last full check of the app is [DEBUG_REVIEW_2026-12-22.md](DEBUG_REVIEW_2026-12-22.md).

## The CRM (server)

### A page shows a 500 error or a blank page

1. Open the PHP `error_log` in the page's folder (`pages/error_log` for a page, `actions/error_log` for a button that fails) in cPanel File Manager, or use the desktop debug window's **Server** tab. Look at the newest lines.
2. Match the message:

| Message in the log | Cause | Fix |
|---|---|---|
| `Failed opening required '…/includes/xyz.php'` | A file wasn't uploaded | Upload it. See the list of new files in [deployment.md](deployment.md#files-added-in-recent-releases). If it's `ui.php`, `nav.php`, `notifications.php`, `app_settings.php` or `profile_modal.php`, every page fails. |
| `TypeError: …(): Argument #1 … must be of type string, null given` | A page with `declare(strict_types=1)` got an empty database value | Wrap the value: `(string) ($row['col'] ?? '')`. This was the December 2026 dashboard error. |
| `Call to undefined function str_contains()` or similar | The server is on PHP older than 8.1 | Set PHP 8.1 in cPanel → MultiPHP Manager |
| `Unknown column …` or `Table … doesn't exist` (as an exception) | A migration hasn't run and `APP_DEBUG=true` makes mysqli throw | Run the migration ([database.md](database.md#migrations)); keep `APP_DEBUG=false` on live |
| `Dashboard widgets failed: …` | Only the dashboard's home widgets failed; the rest of the page loads | Read the message after the colon |

3. If there is nothing in any log, check that `log_errors` is on (debug window → Server → PHP).

### "Service temporarily unavailable. Please try again later." (503)

The CRM couldn't connect to the database. The log says `CRM DB connection failed: …`. Check `config/.env` (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`), that the file exists on the server, and that MySQL is running (cPanel).

### "The CRM is closed for maintenance"

Maintenance mode is on. A boss can sign in and turn it off in Settings → System. If no boss can sign in, edit `config/data/settings.local.json` on the server and set `"maintenance_mode": false`.

### "Desktop app required" in a browser

Desktop-only mode is on (`DESKTOP_APP_ONLY=true`). Use the Windows app, or see [desktop-only.md](desktop-only.md) to turn it off.

### "Invalid or missing CSRF token" / "Your session token has expired"

The page was open longer than the session (2 hours without activity), or the user signed in again in another tab. Refresh the page and try again.

### A page jumps to the 404 page after lots of clicks

Most pages allow 100 page loads a minute per user (`rate_limit_`). Wait a minute.

### "… aren't set up yet — ask an admin to run the database update"

| Message on | Migration to run |
|---|---|
| Tasks page (and no tasks on the dashboard or Calendar) | `2026_12_24_tasks.sql` |
| Tasks page: "The tasks table needs updating" | `2026_12_27_tasks_repair.sql` (an older `tasks` table was in the way) |
| Notifications page / the bell | `2026_12_25_notifications.sql` |
| Support page | `2026_12_22_departments_support_audit.sql` |
| ATS: "Saving is not set up yet" | `2026_12_17_create_ats_reports.sql` |
| Settings has no Department column | `2026_12_22_departments_support_audit.sql` |

See [database.md → Migrations](database.md#migrations).

### Support says "Something went wrong on our side"

The database has the **old** `support_tickets` table from the earlier Contact Support form, which `2026_12_22_…` left unchanged. Run `database/migrations/2026_12_23_upgrade_old_support_tickets.sql`. It keeps the old tickets.

### Charts are missing (dashboard or Reports)

The charts use Chart.js from `cdn.jsdelivr.net`. If that address is blocked or the PC is offline, the boxes stay empty. Check the browser console (or the debug window's **Console** tab) for a failed request or a JavaScript error. Placements also only appear in charts if they have a placement date: see [features/contact-preview.md](features/contact-preview.md#marking-a-student-as-placed).

### News is empty

- The server couldn't reach the news sources (freenewsapi.ai, Google News, FE News). The page says so after a Refresh. Try again later.
- PHP's temp folder isn't writable, so nothing is cached.
- Refresh only works when the saved copy is at least 5 minutes old.
- The dashboard headlines only read the cache; open the News page once to fill it.

### Bank holidays are missing from the Calendar

GOV.UK couldn't be reached and the built-in list (`crm_bank_holidays_fallback()` in `includes/bank_holidays.php`) has no dates for that year. Add them.

### A user can't sign in

- Check Settings → Security → Recent sign-ins (or `login_logs`): `inactive` means the account is deactivated; `locked_out` means 5 failed attempts in 15 minutes (wait, or delete their recent failed rows); `failed` means a wrong username or password.
- Reset the password in Settings → Users → Edit.

### A role change doesn't seem to apply

Some actions use the role saved at sign-in. Ask the person to sign out and in again ([security.md](security.md#roles-and-where-they-are-checked)).

### A staff member can't see a student

Staff only see students whose `contacts.assigned_user` is exactly their username. Check the student's Assigned User (Edit Contact).

### File uploads fail

| Message | Cause |
|---|---|
| "Upload error code: 1" or "2" | The file is bigger than PHP's `upload_max_filesize` / `post_max_size` (cPanel → MultiPHP INI Editor) |
| "Invalid file type" | The extension isn't in `$allowedTypes` (`actions/add_file.php`) |
| "Failed to create upload directory" / "Failed to move uploaded file" | `actions/uploads/` isn't writable by PHP |
| "Database error" | Check `actions/error_log`; on a new server the `files.file_size` column may be missing ([database.md](database.md#notes-files-calls-emails-links)) |

Opening an uploaded file by its direct address gives 403: that's intended. Files open through the student page's links (`actions/download_file.php`).

### Settings: "Could not save: the server can't write to config/data/"

Make `config/data/` writable by PHP ([deployment.md](deployment.md#folder-permissions)).

### Numbers change without anyone editing students

Opening the dashboard, a student's page or Reports updates `active` and `deadline_reached` automatically ([database.md](database.md#contacts)).

## The Windows app

### The app can't connect

- The app shows **Retry** / **Close**. Check the PC's internet connection and that the CRM opens in a browser.
- Open the debug window (**Ctrl+Shift+Alt+D**) → **Connection**: it tests network, proxy, DNS, the TLS certificate (including expiry) and the CRM pages step by step.
- An expired or invalid certificate on the server stops the app, which only uses HTTPS.
- With desktop-only mode on, an app built **without** the right key (old build, or `ITOL_APP_KEY` missing at build time) gets the block page or 403. Install the current build; check the key matches `DESKTOP_APP_KEY` on the server.

### "Update check failed"

| Message | Meaning |
|---|---|
| No connection to the update server | The PC can't reach GitHub |
| No published update was found | No published release has `latest.yml` (for example only drafts exist) |
| The download was damaged | It will download again |
| The update's digital signature could not be verified | Signed builds: the new installer's signature didn't match, so it wasn't installed |

Apps on 1.0.0 never update by themselves; install the new version by hand once. See [desktop-app.md](desktop-app.md#automatic-updates).

### Windows notifications don't appear

- The notifications migration must have run (the bell works in the browser).
- Windows settings: notifications for ITOL Recruitment CRM, and Focus Assist / Do not disturb.
- At most 5 pop-ups a minute are shown; the bell still lists them all.

### "Debug access is not set up in this build"

The build had no `ITOL_DEBUG_PIN` secret. Add it and rebuild ([debug-window.md](debug-window.md#setting-the-code)).

### Windows SmartScreen warns about the installer

The installer isn't code-signed. See [ci-and-releases.md → Code signing](ci-and-releases.md#code-signing).

### Where the app's own log is

`%APPDATA%\ITOL Recruitment CRM\logs\itol-crm.log` on the user's PC. Ask the user to send it, or use the debug window's **Tools → Export diagnostics report**.
