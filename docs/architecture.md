# Architecture

The CRM is plain PHP 8.1 with mysqli and no framework. Each page is one PHP file that checks the session, reads the database and prints HTML. Changes made from a page (ticking a box, saving a note) go to small JSON endpoints in `actions/`. Shared code lives in `includes/`.

## Folder map

| Folder / file | What is in it |
|---|---|
| `index.html` | Redirects to `pages/Login.php`. |
| `.htaccess` | Apache rules for the whole site: no directory listings, `.env` and `error_log` files denied, the `/download/windows/app` redirect, custom error pages, the cPanel PHP 8.1 handler. See [deployment.md](deployment.md#htaccess-rules). |
| `403.php`, `404.php`, `500.php` | Root-level copies that just include `pages/errors/<code>.php`. Pages redirect to `../404.php` when their rate limit is hit. |
| `pages/` | Every screen the user sees, one file per page, plus `pages/errors/` (branded error pages). See the table below. |
| `actions/` | JSON (and file-download) endpoints called by the pages with `fetch()`. Also `actions/uploads/`, where uploaded candidate files are stored. |
| `includes/` | Shared PHP modules: layout, sidebar, settings, notifications, tasks, reports data and so on. See [Shared modules](#shared-modules-in-includes). |
| `middleware/` | `CsrfToken.php` (CSRF tokens, used everywhere) and `Middleware.php` (a generic CSRF guard; not currently used by any page). |
| `config/` | `config.php` (bootstrap: constants, `.env`, desktop-only check, database connection), `.env.example`, and `data/settings.local.json` (the switches saved from Settings; server only, not in git; `data/settings.json` is the old copy it was moved from). The real `config/.env` is never committed. |
| `assets/css/`, `assets/js/`, `assets/img/` | Stylesheets, scripts and images. See [Front-end assets](#front-end-assets). |
| `database/migrations/` | SQL files to run on the database, in date order. See [database.md](database.md#migrations). |
| `api/` | `jobs.php` (a job-board scraper API) and `gemini-chat.php` (an AI chat endpoint). Neither is linked from any page at the moment. `gemini-chat.php` writes to a `crm_ai_chat` table that no migration creates. |
| `atsSystem/` | Old, unused prototype files (`apply.php`, `match.php`, `parser.php`). `apply.php` is public and depends on an `applications` table that doesn't exist. Listed for deletion in the debug review. The real ATS is `pages/ATS_dashboard.php`. |
| `process/process_support.php` | The old Contact Support form handler. Replaced by `actions/process_support.php`; unused. |
| `partials/task_table.php`, `system/log_activity.php`, `Show.php` | Unused leftovers (`Show.php` is empty). |
| `js/xlsx.full.min.js`, `scripts/` | Not loaded by any page. |
| `profileImages/` | Staff photos. Not referenced by the code; a user's picture is whatever URL is saved in `users.profile_pic`. |
| `tests/` | PHP and Node tests. See [setup-local.md](setup-local.md#running-the-tests). |
| `tools/` | Build helpers: icon builder, release-notes generator, debug PIN and app key steps, and `deploy-live.sh` (the automatic deploy through the cPanel API, SSH or FTP). |
| `desktop/` | The Electron Windows app. See [desktop-app.md](desktop-app.md). |
| `website/` | The Vercel download site. See [download-website.md](download-website.md). |
| `.github/` | Workflows, release notes, pull request template. See [ci-and-releases.md](ci-and-releases.md). |
| `assets/vendor/` | Small browser libraries kept in the repository, with their licence headers: `qrcode-generator` (MIT) draws the two-step sign-in QR code; `chartjs` (Chart.js 4.6.4, MIT) draws the Dashboard and Reports charts. |
| `vendor/`, `composer.json` | Composer packages (PHPMailer). Git-ignored. Nothing in the CRM loads `vendor/autoload.php` at the moment. |
| `package.json`, `node_modules/` | Node packages for the desktop app, the tests and the icon build. |

### Pages

| Page | Purpose | Doc |
|---|---|---|
| `pages/Login.php` | Sign-in | [login-and-security](features/login-and-security.md) |
| `pages/logout.php` | Sign-out | [login-and-security](features/login-and-security.md) |
| `pages/Boss_dashboard.php` | Dashboard for every role (the name is historical) | [dashboard](features/dashboard.md) |
| `pages/contacts.php` | Contacts list and Add New Contact | [contacts](features/contacts.md) |
| `pages/contact_preview.php` | One student's page | [contact-preview](features/contact-preview.md) |
| `pages/editContact.php` | Edit a student (bosses) | [edit-contact](features/edit-contact.md) |
| `pages/ExportContacts.php` | Contacts export (`.xls`) | [contacts](features/contacts.md#export) |
| `pages/ATS_dashboard.php` | ATS CV Checker | [ats](features/ats.md) |
| `pages/reports.php`, `pages/ReportsExport.php` | Reports and their exports | [reports](features/reports.md) |
| `pages/tasks.php` | Tasks | [tasks](features/tasks.md) |
| `pages/calendar.php` | Calendar | [calendar](features/calendar.md) |
| `pages/news.php` | News | [news](features/news.md) |
| `pages/notifications.php` | Notifications centre | [notifications](features/notifications.md) |
| `pages/support.php` | Support tickets | [support](features/support.md) |
| `pages/settings.php` | Settings (bosses) | [settings](features/settings.md) |
| `pages/create_contact.php` | Retired; redirects to the New contact popup (`contacts.php?new=1`) | [contacts](features/contacts.md) |
| `pages/errors/*.php` | Error pages 400, 401, 403, 404, 500, 503, `maintenance.php` and `desktop_app_required.php` | below |

### Actions (JSON endpoints)

| Endpoint | Called from | Does |
|---|---|---|
| `actions/save_contact.php` | Contacts → Add New Contact | Creates a contact (bosses only) |
| `actions/update_contact_field.php` | Student page | Status switches (active, opted out, placed, defaulter, no contact), placement date, a few single fields |
| `actions/update_workflow.php` | Student page | Marks a workflow step complete or incomplete |
| `actions/update_note.php`, `actions/delete_note.php` | Student page | Adds or deletes a note |
| `actions/add_file.php`, `actions/delete_file.php`, `actions/download_file.php` | Student page | Uploads, deletes and serves candidate files |
| `actions/update_socials.php` | Student page | Saves LinkedIn, GitHub and portfolio links |
| `actions/update_notices.php` | Student page | Ticks 1st/2nd/3rd notice |
| `actions/update_refund.php` | Contacts → Guarantee tab | Sets "refund given" (bosses only) |
| `actions/update_profile.php` | My Profile popup on every page | Changes the user's email, picture URL and password |
| `actions/process_tasks.php` | Tasks page | Task list/create/update/status/delete, student search |
| `actions/process_support.php` | Support page | Ticket create/list/get/reply/status |
| `actions/process_notifications.php` | The bell and the Notifications page | List, mark read, delete, preferences |
| `actions/ats_contacts.php`, `ats_report_save.php`, `ats_report_get.php`, `ats_ai.php` | ATS page | Candidate search and CV files, save/load reports, optional AI insights |
| `actions/github_profile.php` | Contacts → GitHub students tab, student page GitHub card | GitHub activity for a student (see [features/github.md](features/github.md)) |
| `actions/dev_diagnostics.php` | Desktop debug window | Read-only server health check (developer role) |
| `actions/save_application.php` | Nothing at the moment | Writes to an `applications` table that doesn't exist |

## How a page request works

Most pages follow the same pattern. Using `pages/tasks.php` as the example:

1. **Session.** `session_start()` (newer pages pass cookie options: HTTP-only, secure when on HTTPS, SameSite). If `$_SESSION['username']` is missing, redirect to `Login.php`.
2. **Timeout.** If `$_SESSION['LAST_ACTIVITY']` is more than 7200 seconds (2 hours) old, the session is destroyed and the user goes back to `Login.php`. Otherwise it is updated.
3. **Rate limit.** Most pages count requests per user in the session and stop at 100 a minute (HTTP 429 and a redirect to `../404.php`). Search for `rate_limit_` to find it.
4. **Bootstrap.** `require_once __DIR__ . '/../config/config.php'`:
   - defines `CRM_ROOT`, `CRM_BASE_URL`, `CRM_ASSETS_URL` and friends;
   - reads `config/.env` into `$_ENV` and `getenv()` (or the file named in `ITOL_CRM_ENV_FILE`);
   - runs `crm_enforce_desktop_app()` from `includes/desktop_only.php` (does nothing unless `DESKTOP_APP_ONLY=true`);
   - connects to MySQL as `$conn` (utf8mb4). On failure it logs the error and returns 503 "Service temporarily unavailable".
   - mysqli throws exceptions only when `APP_DEBUG=true`; otherwise errors are returned as `false` and code must check them.
5. **Layout and maintenance.** `require_once __DIR__ . '/../includes/ui.php'`, which loads `profile_modal.php`, `app_settings.php`, `nav.php` and `notifications.php`, then calls `crm_enforce_maintenance()`. In maintenance mode everyone except bosses gets a 503 "closed for maintenance" page.
6. **Role.** The page reads the user's row from `users` (`SELECT username, email, profile_pic, role …`). The role used for decisions comes from the database, not from the session, on all the newer pages. Some older actions still use `$_SESSION['role']`; see [security.md](security.md#roles-and-where-they-are-checked).
7. **Activity.** Most pages update `users.last_login_time`, `last_ip_address` and `last_page_visited`. "Staff Online Now" on the dashboard is anyone with `last_login_time` in the last 15 minutes.
8. **CSRF token.** `$csrfToken = CsrfToken::generate();` The token is printed into forms (`CsrfToken::field()` or a hidden `csrf_token` input) and into the page's JavaScript for `fetch()` calls.
9. **HTML.** In `<head>`: the Inter font, the page's own CSS (with `?v=<filemtime>` so browsers pick up changes) and `<?= crm_head_assets() ?>`. In the body: the shared top bar `<?= crm_top_nav(['username' => $username, 'profile_pic' => $profile_pic]) ?>` (includes/topnav.php), `render_profile_modal($userData)` (outside the header), `crm_sidebar()`, then the page content.

Pages that are not full screens skip parts of this: `ExportContacts.php` and `ReportsExport.php` output a file; `Login.php` loads `ui.php` for the theme but has no sidebar.

### The JSON action pattern

Every endpoint in `actions/` follows this shape. Copy an existing one (for a new endpoint, `actions/process_tasks.php` is the cleanest example):

1. `session_start()`; require `config/config.php` and `middleware/CsrfToken.php`.
2. Not signed in → 401 JSON `{success:false}`.
3. Not `POST` → 405.
4. CSRF: read `$_POST['csrf_token']` or the `X-CSRF-Token` header and check it with `CsrfToken::validate()`. `actions/update_contact_field.php` takes a JSON body and reads `csrf_token` from it.
5. Read the role (from `users` in the newer endpoints) and check the user may touch this record. For staff that means `contacts.assigned_user = <their username>`.
6. Do the work with prepared statements. Never put user input into SQL directly; column names come from whitelists.
7. Reply with JSON: `{"success": true, ...}` or `{"success": false, "error"|"message": "..."}`. The older endpoints use `error`, the newer ones `message`.

The newer endpoints (`process_tasks.php`, `process_support.php`, `process_notifications.php`) take an `action=` field and keep all the rules in the matching `includes/` file, where they are unit-tested.

### Error pages

`includes/abort.php` provides `abort(int $code, ?string $message)`, which shows the branded page from `includes/error_page.php` and stops. Use it in pages: `abort(403, 'Boss access only.')`. Allowed codes: 400, 401, 403, 404, 500, 503. Apache uses `pages/errors/<code>.php` for its own errors (see `.htaccess`). `pages/errors/maintenance.php` exists but maintenance mode uses `abort(503, …)` instead.

## Shared modules in includes/

| File | Public functions and constants | Used by |
|---|---|---|
| `ui.php` | `crm_asset_url($path)`, `crm_head_assets()`. Runs `crm_enforce_maintenance()` when loaded. | Every page |
| `topnav.php` | `crm_top_nav($options)` (the top bar: logo, text shortcuts, Alerts, Light/Dark mode, account menu; options `username`, `profile_pic`, `home`, `menu`), `crm_top_nav_links($home)` (the shortcuts), `crm_initials($name)`, `crm_has_own_photo($pic)` | Every signed-in page |
| `nav.php` | `crm_nav_items()` (the menu: file, icon, label, boss-only), `crm_nav_active($page)`, `crm_sidebar($role = null)` | Every page |
| `app_settings.php` | `crm_settings_defaults()`, `crm_settings_file()`, `crm_settings($reload)`, `crm_setting($key)`, `crm_save_settings($values)`, `crm_can_export($role)`, `crm_enforce_maintenance()` | Settings, exports, dashboard, maintenance |
| `profile_modal.php` | `crm_modal_assets()`, `render_profile_modal($userData)` | Every page with a profile menu |
| `abort.php`, `error_page.php` | `abort($code, $message)`; the error page template | Pages |
| `departments.php` | `crm_departments()`, `crm_department_or_null($value)`, `crm_column_exists($conn, $table, $column)`, `crm_table_exists($conn, $table)` | Settings, Reports, Calendar, Tasks, dashboard |
| `desktop_only.php` | `crm_enforce_desktop_app()`, `desktop_only_decision()` and helpers, `DESKTOP_APP_KEY_HEADER` | `config/config.php` |
| `notifications.php` | `notify()`, `notify_many()`, `notify_bosses()`, `notify_student_placed()`, `notify_sweep()`, `notify_maybe_sweep()`, `crm_notification_bell()`, the list/mark/delete/prefs functions, `notify_types()`, `notify_categories()`. Constants `NOTIFY_*`. | Every page (bell), Tasks, Support, placements |
| `tasks.php` | Whitelists (`tasks_priorities()`, `tasks_statuses()`), validation (`tasks_validate()`), permissions (`tasks_can_manage()`, `tasks_can_assign()`, `tasks_can_link_contact()`), due-date buckets, `tasks_list()` and other queries | Tasks page and API |
| `support.php` | `support_categories()`, `support_priorities()`, `support_statuses()`, `support_validate_ticket()`, `support_can_access()`, `support_status_after_reply()`, `support_list()`, `support_detail()`, `support_schema_ready()` | Support page and API |
| `calendar.php` | `cal_event_types()`, `cal_month_grid()`, `cal_load_events()` and other pure helpers | Calendar |
| `bank_holidays.php` | `crm_bank_holidays()`, `crm_upcoming_bank_holidays($limit)`, `crm_bank_holidays_fallback()` | Calendar, dashboard |
| `news.php` | `crm_job_news($ttl)`, `crm_job_news_cached()`, `crm_job_news_cache_file()` | News, dashboard |
| `reports_data.php` | Constants `RP_STUCK_DAYS`, `RP_DEADLINE_DAYS`, `RP_LIST_LIMIT`, `RP_MAX_MONTHS`; `rp_stages()`, `rp_parse_filters()`, `rp_where()`, `rp_kpis()`, `rp_monthly()`, `rp_pipeline()`, `rp_courses()`, `rp_staff()`, `rp_deadlines()`, `rp_nocontact()`, `rp_stuck()`, `rp_export_tables()` | Reports, Reports export |
| `no_guarantee.php` | Column constants `NG_COL_*`, `ng_values_from_input()`, `ng_course_duration()`, `ng_columns_ready()`, `ng_row_value()`, `ng_list_query()` | Contacts, Edit Contact, student page, export |
| `ats.php` | `ATS_ENGINE_VERSION`, `ats_json()`, `ats_require_login()`, `ats_require_post_csrf()`, `ats_load_contact()`, `ats_reports_table_exists()` | `actions/ats_*.php` |
| `uploads.php` | `CRM_UPLOAD_INLINE_TYPES`, `crm_upload_physical_path($storedPath)`, `crm_upload_is_inline($fileName)` | File download/delete |
| `github.php` | `github_username_from_url()`, `github_is_tech_course()`, `github_profile_summary()`, `github_profile_cached()`, `github_compact()` and pure helpers | GitHub students tab, student page, `actions/github_profile.php` |
| `paths.php` | `crm_asset()`, `crm_page()`, `crm_action()` | Optional helper; not used by current pages |

Most modules wrap their functions in `if (!function_exists(...))` so they can be included more than once.

## Front-end assets

### Loaded on every page by `crm_head_assets()`

| File | What it does |
|---|---|
| inline script | Sets `<html data-theme="light|dark">` before the page draws, from `localStorage['crm-theme']`, or the Windows/OS setting on first visit. |
| `assets/css/icons.css` | The icon set (generated, see below). |
| `assets/css/theme.css` | Shared dark-mode overrides. |
| `assets/css/topnav.css`, `assets/js/topnav.js` | The shared top bar's look, and opening/closing its account menu (click, click outside, Esc). |
| `assets/js/theme.js` | Adds the "Light mode" / "Dark mode" switch to the top bar (a floating sun/moon button on pages without it, such as Login) and saves the choice. Fires a `crm-theme-change` event so charts can redraw. |
| `assets/css/notify-bell.css`, `assets/js/notifications.js` | The notifications bell. |
| `assets/css/crm-modal.css`, `assets/js/crm-modal.js` | Shared popups: `CrmModal.open('id')`, `CrmModal.close('id')`, Esc and backdrop to close, focus handling. Also the My Profile popup (`openProfilePopup()`, `saveProfile()`). |

### Per-page stylesheets and scripts

| Page | CSS | JS |
|---|---|---|
| Dashboard | `dashboard.css`, `home.css`, Chart.js from `assets/vendor/chartjs` | inline |
| Contacts | `contact.css` | `no-guarantee.js`, inline |
| Student page | `contact.css`, `crm-modal.css`, Font Awesome 6 from cdnjs (social icons) | inline |
| Edit Contact | `dashboard.css` | `no-guarantee.js` |
| ATS | `dashboard.css`, `ats.css`; pdf.js and mammoth from cdnjs | `ats-engine.js`, `ats.js` |
| Reports | `reports.css`, Chart.js from `assets/vendor/chartjs` | inline |
| Tasks, Calendar, News, Notifications, Support, Settings | `dashboard.css` plus `tasks.css`, `calendar.css`, `news.css`, `notifications.css`, `support.css`, `settings.css` | inline |
| Login | `login.css` | inline |
| Error pages | `errors.css` | none |

Dark-mode rules for a page go at the end of that page's stylesheet, under `[data-theme="dark"]`. `job_board.css` and `ContactForm.css` are not loaded by any page.

The pages also load the Inter font from Google Fonts. The CRM therefore needs internet access for fonts, the ATS file readers and the student page's social icons.

### Icons

Pages use Bootstrap-Icons-style markup, `<i class="bi bi-gear"></i>`, but there is no icon font or CDN. `assets/css/icons.css` draws each icon from a local Lucide SVG as a CSS mask, so icons take the text colour and size.

- `tools/icons/map.json` maps each Bootstrap name to a Lucide name (`"gear": "settings"`; add `:fill` for a solid shape).
- `tools/icons/extra/` holds SVGs that take priority (LinkedIn and GitHub).
- `tools/icons/build.js` regenerates `assets/css/icons.css`. Never edit `icons.css` by hand.

**Where icons are used (December 2026 decision):** only in the sidebar navigation, the top-bar icon buttons (menu, bell, light/dark, festive) and controls whose only content is an icon (close ×, previous/next, refresh, edit/delete, password eye, social links). Those icon-only controls must have an `aria-label`. Don't put icons next to text in headings, buttons, badges, tabs, cards, notices or empty states. Some PHP arrays still carry icon names (e.g. notification types, calendar types, error pages) that are no longer shown.

How to add one: [how-to.md → Icons](how-to.md#add-or-change-an-icon).

## Caches and files written at run time

| What | Where | Lifetime |
|---|---|---|
| Job news | `<system temp>/abs_dash_cache/job_news.json` | 30 minutes; manual refresh at most every 5 minutes |
| Bank holidays | `<system temp>/abs_dash_cache/bank_holidays.json` | 1 day; built-in list if GOV.UK can't be reached |
| GitHub profile data | `<system temp>/abs_dash_cache/github/<username>.json` | 6 hours; a new fetch at most every 10 minutes per user ([features/github.md](features/github.md)) |
| `api/jobs.php` rate limits | `<system temp>/abs_rl/` | 60 seconds |
| CRM switches | `config/data/settings.local.json` (server only) | Until changed in Settings |
| What Ivy learned | `config/data/ivy_learned.json` (server only, numbers only) | 6 hours, or Settings → Relearn now ([features/ivy.md](features/ivy.md)) |
| Uploaded files | `actions/uploads/contact_<id>/` | Permanent |
| PHP sessions | PHP's session folder | PHP default |

`<system temp>` is whatever `sys_get_temp_dir()` returns on the server. Deleting those cache files is always safe; they are rebuilt on the next page load.

## The Windows app and the CRM

The Windows app (`desktop/`) shows the live CRM from the server. It doesn't contain the CRM code or any data. It adds:

- an `X-ITOL-Desktop-Key` header on requests to the CRM (for desktop-only mode);
- `window.itolDesktop` for the CRM pages (Windows notifications, the tray icon and alert pop-ups, app version, update status), used by `assets/js/notifications.js` when present.

See [desktop-app.md](desktop-app.md).
