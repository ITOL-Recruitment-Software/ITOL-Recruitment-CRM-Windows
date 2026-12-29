# Security

How the CRM protects accounts and student data, where each protection lives in the code, and what is still open. The CRM holds personal data (contact details, CVs), so treat changes here with care and test them as both a boss and a staff member.

## Sign-in and sessions

- Passwords are stored with `password_hash()` and checked with `password_verify()` (`pages/Login.php`). Minimum 8 characters when set in Settings or My Profile.
- Lockout: 5 failed attempts per username in 15 minutes, and 30 failed attempts from one computer (IP address) in 15 minutes once `login_logs.ip_address` exists (migration `2027_01_07`). Every attempt is logged in `login_logs`. Limits are in `includes/auth_security.php`.
- The sign-in form carries a CSRF token, so other websites can't submit it.
- **Two-step sign-in** (optional; a boss can require it for bosses or everyone in Settings → Security): after the password, a 6-digit code from an authenticator app (TOTP, RFC 6238) or a single-use backup code. Until the code is right the session holds only a pending sign-in (5 minutes, 5 tries); wrong codes count towards the username lockout; a code can't be used twice; backup codes are stored hashed. Someone who must use it and hasn't set it up can only reach the set-up page until they have. Details in [features/login-and-security.md](features/login-and-security.md#two-step-sign-in).
- Deactivated users (`users.active = 0`) can't sign in, and **are signed out straight away** if they already are: `crm_session_guard()` (`includes/auth_security.php`, run by `config/config.php` on every request) checks the user still exists and is active. Pages are sent to the sign-in page ("Your session has ended"), and actions answer 401.
- The same check copies the role from the database into the session on every request, so promoting or demoting someone applies on their next click everywhere.
- The session id and the CSRF token are renewed at sign-in. Pages end the session after 2 hours without activity.
- Sign out removes the session on the server and the cookie in the browser.
- Each person can see where they're signed in and sign out other devices (Sign-in & security). A sign-in from a new browser or device sends them a notification.
- "Keep me signed in for 30 days" is **off** until a boss turns it on (Settings → Security). The cookie is HTTP-only and stored hashed, is replaced each time it's used, and skips the two-step code on that device. See [features/login-and-security.md](features/login-and-security.md#sessions-and-devices).
- Cookie flags vary by page (see [features/login-and-security.md](features/login-and-security.md#staying-signed-in)).

## Roles and where they are checked

Roles are in `users.role`: `staff`, `manager`, `boss`, `developer`. What each can do is summarised in [overview.md → Roles](overview.md#roles).

**Where the role comes from matters:**

| Reads the role from the **database** (changes apply immediately) | Reads the role from the **session** (set at sign-in; changes apply after signing in again) |
|---|---|
| All pages; `actions/process_tasks.php`, `process_support.php`, `process_notifications.php`, `ats_*.php` (via `includes/ats.php`), `update_refund.php`, `dev_diagnostics.php`, `github_profile.php`; `crm_enforce_maintenance()` | `actions/save_contact.php`, `update_contact_field.php`, `update_workflow.php`, `update_note.php`, `delete_note.php`, `add_file.php`, `delete_file.php`, `update_socials.php`, `update_notices.php` |

The session role is refreshed from the database on every request by `crm_session_guard()`, so both columns see a role change on the user's next click, and a deactivated user is signed out at once.

### Staff scoping

Staff are limited to students where `contacts.assigned_user` is their username:

| Limited for staff | Not limited |
|---|---|
| Contacts lists and exports, ATS (search, files, reports), all student-page **changes**, Tasks student links, Calendar, Reports, dashboard numbers, GitHub data | **Opening** a student's page (`pages/contact_preview.php`) and **downloading** their files (`actions/download_file.php`): any signed-in user, with the link |

The checks compare against exactly `'staff'`. Managers and developers pass them, which is why managers can change any student (see the inconsistency in [overview.md](overview.md#roles)).

## CSRF protection

- `middleware/CsrfToken.php`: one random token per session (`$_SESSION['_csrf_token']`). `CsrfToken::generate()` / `get()` returns it, `field()` prints a hidden input, `validate($token)` compares with `hash_equals()`, `verify()` / `requireValid()` stop the request with 403 if it's wrong, `rotate()` makes a new one.
- Every page puts the token in its forms and its JavaScript. Every state-changing action checks it, from the `csrf_token` POST field or the `X-CSRF-Token` header (or the JSON body in `update_contact_field.php`).
- `middleware/Middleware.php` offers `Middleware::run()` as a generic guard, but nothing uses it at the moment.
- Not protected: sign-in and sign-out (low risk).

## SQL and output

- Queries use prepared statements with bound values. Where a column name has to be inserted (status switches, notices, `update_field`), it comes from a fixed whitelist.
- A few older dashboard queries build SQL with `real_escape_string()`; new code should use prepared statements.
- Output is escaped with `htmlspecialchars()`. Notifications, tasks and tickets are stored as plain text and escaped when shown.
- With `APP_DEBUG=false`, database errors are logged, not shown.

## Uploaded files

- Upload allowed only for signed-in users, with a CSRF token, and (for staff) only on their own students.
- Extension whitelist in `actions/add_file.php`; HTML, HTM and XML are refused. Names are cleaned and prefixed with a timestamp.
- Files live in `actions/uploads/contact_<id>/`. `actions/uploads/.htaccess` denies all direct web access, blocks scripts and forces risky types to download. Files are served only through `actions/download_file.php`, which resolves paths with `crm_upload_physical_path()` so they can't point outside the uploads folders, and sends `X-Content-Type-Options: nosniff`.
- Only PDFs, images and text are shown inline (`CRM_UPLOAD_INLINE_TYPES`).
- The uploads folder is git-ignored and must be included in server backups. CVs are personal data: include them in retention and subject-access processes.

## HTTP headers

- `pages/Boss_dashboard.php` sends a full set: `X-Frame-Options: DENY`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security`, cross-origin policies and `Cache-Control: no-store`.
- JSON actions send `X-Content-Type-Options: nosniff`.
- **Other pages send none of these.** Adding them once, for example in `config/config.php` or `.htaccess` (`Header set …`), would cover every page. Check the Windows app and the ATS file readers still work afterwards.
- The download website sets its own headers in `website/vercel.json`.

## Server files

- `config/.env` holds the database password and keys. It is git-ignored, and `.htaccess` denies `.env` files.
- `error_log` files are denied by `.htaccess`.
- `display_errors` must be off on live.

## Desktop-only key

When `DESKTOP_APP_ONLY=true`, the server refuses requests without the `X-ITOL-Desktop-Key` header matching `DESKTOP_APP_KEY`. It is a strong deterrent, not a guarantee: the key is inside every installed app. Change it to cut off a lost PC. Details: [desktop-only.md](desktop-only.md#limits).

## Windows app

- Loads only the HTTPS CRM address; refuses non-HTTPS addresses.
- Sends the desktop key only to the CRM's origin.
- Hands only `https:` and `mailto:` links to Windows; denies camera, microphone, location and similar permissions.
- The bridge to CRM pages (`window.itolDesktop`) accepts calls only from the CRM's own pages; notifications must link to the CRM.
- The debug window is PIN-protected with lockout, sandboxed, and its server check needs the developer role. It never records request bodies, headers or cookie values. See [debug-window.md](debug-window.md#privacy-and-safety).
- Updates are only installed from published GitHub Releases, checked against SHA-512, never downgraded. Signed builds also check the publisher.

## External services

| Service | What is sent | Where configured |
|---|---|---|
| OpenRouter (ATS AI insights, optional) | CV and job text with names, contact details, links, postcodes, NI numbers and dates of birth removed | `OPENROUTER_API_KEY` |
| GitHub API (GitHub students) | Student GitHub usernames | optional `GITHUB_TOKEN` |
| GOV.UK, news feeds | Nothing personal | |
| Google Fonts, jsDelivr (Chart.js), cdnjs (pdf.js, mammoth, Font Awesome) | Loaded by the browser; reveals that a CRM page was opened | page `<head>` |

Using an external AI service for candidate CVs should be covered by the privacy notice and data processing records (UK GDPR).

## Open decisions (from the debug review)

From [DEBUG_REVIEW_2026-12-22.md](DEBUG_REVIEW_2026-12-22.md), still to be decided by the team:

1. Should staff be stopped from opening other advisors' student pages and files by link?
2. What should the **manager** role be allowed to do? It is currently boss-like on Contacts, ATS and student-page changes, staff-like elsewhere.
3. Delete the unused old files: `process/process_support.php`, `atsSystem/apply.php` (public, accepts uploads, depends on a missing table), `Show.php`, `partials/task_table.php`, `system/log_activity.php`. Also unused: `actions/save_application.php`, `api/gemini-chat.php`, `api/jobs.php` (check with the team first).
4. Sign-out is a plain link (GET), so another site could sign someone out. Low risk; sign-in has CSRF protection.

Found while writing these docs:

5. ~~Make the older actions read the role from the database~~: done by `crm_session_guard()`.
6. Send the security headers from every page, not only the dashboard.
7. ~~Decide whether deactivating a user should end their current session~~: it does now.
