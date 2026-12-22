# Running the CRM locally

You need a copy of the CRM running on your own PC to try changes before they go live. Never point a local copy at the live database.

## What you need

| Tool | Version | For |
|---|---|---|
| PHP | 8.1 or later (live runs 8.1, see `.htaccess`) with `mysqli`, `mbstring`, `curl`, `json`, `openssl`, `fileinfo`, `session` | The CRM |
| MariaDB or MySQL | Any current version | The database |
| Node.js | 22 or later | Tests, the Windows app, the icon build |
| Composer | Optional | `vendor/` (PHPMailer, not used by the code at the moment) |

## 1. Get the code and packages

```bash
git clone <repository URL>
cd ITOL-Recruitment-CRM-Windows
npm ci                 # Node packages for tests and the Windows app
composer install       # optional
```

## 2. Create a database

The repository has no single "create everything" script: the original tables were made on the live server before the migrations folder existed. To build a local database:

1. Create an empty database and a user for it.
2. Run the baseline table definitions in [database.md → Baseline schema](database.md#baseline-schema-for-a-new-database). They are reconstructed from the code and the test database, so they may differ slightly from live.
3. Run every file in `database/migrations/` in date order (see [database.md → Migrations](database.md#migrations)). They are all safe to run more than once.

```bash
mysql -u <user> -p <database> < database/migrations/2026_12_17_create_ats_reports.sql
# … and so on, in order
```

`pages/Login.php` also creates the `users` and `login_logs` tables if they are missing, but with fewer columns than the rest of the CRM needs, so use the baseline schema instead.

### Create your first user

There is no sign-up page. Make a password hash and insert a boss account:

```bash
php -r 'echo password_hash("choose-a-local-password", PASSWORD_DEFAULT), PHP_EOL;'
```

```sql
INSERT INTO users (username, email, role, password, active)
VALUES ('localboss', 'localboss@example.test', 'boss', '<the hash>', 1);
```

After that, add other users from **Settings → Users**.

## 3. Configure `config/.env`

Copy `config/.env.example` to `config/.env` and fill in your local values. `config/.env` is git-ignored; never commit it.

`config/config.php` reads the file line by line (`NAME=value`, `#` for comments, quotes are stripped) and puts each value in `$_ENV` and `getenv()`. If the file isn't there it also looks in an older location outside the web folder (see `$legacyEnvFile` in `config/config.php`). You can point it at another file with a real environment variable `ITOL_CRM_ENV_FILE`.

### Every setting the code reads

| Key | Default | Read by | Meaning |
|---|---|---|---|
| `APP_DEBUG` | `false` | `config/config.php`, `actions/dev_diagnostics.php` | `true` makes mysqli throw exceptions and shows the database connection error on screen. Keep `false` on live. |
| `DB_HOST` | `localhost` | `config/config.php` | Database server |
| `DB_USER` | empty | `config/config.php` | Database user |
| `DB_PASS` | empty | `config/config.php` | Database password |
| `DB_NAME` | empty | `config/config.php` | Database name |
| `DESKTOP_APP_ONLY` | `false` | `includes/desktop_only.php` | `true` refuses anything but the Windows app. See [desktop-only.md](desktop-only.md). |
| `DESKTOP_APP_KEY` | empty | `includes/desktop_only.php` | The key the app must send (32+ characters). Same value as the `ITOL_APP_KEY` GitHub secret. |
| `DESKTOP_APP_ALLOW_PATHS` | empty | `includes/desktop_only.php` | Comma-separated scripts browsers may still open, e.g. `atsSystem/apply.php`. |
| `DESKTOP_APP_CONTACT` | empty | `includes/desktop_only.php` | Text or email shown on the "Desktop app required" page. |
| `OPENROUTER_API_KEY` | empty | `actions/ats_ai.php` | Turns on ATS AI insights. Off when empty. |
| `ATS_AI_MODEL` | `openrouter/free` | `actions/ats_ai.php` | Model used for AI insights. |
| `ATS_AI_DATA_COLLECTION` | `deny` | `actions/ats_ai.php` | `deny` uses only providers that don't store or train on prompts. Only `allow` changes it. |
| `OPENROUTER_BASE_URL` | `https://openrouter.ai/api/v1` | `actions/ats_ai.php` | API address. Rarely changed. |
| `ADZUNA_APP_ID`, `ADZUNA_APP_KEY`, `THEMUSE_API_KEY`, `USAJOBS_API_KEY`, `USAJOBS_EMAIL`, `JOOBLE_API_KEY` | empty | `config/config.php`, `api/jobs.php` | Job-board API keys for `api/jobs.php`, which no page uses at the moment. |
| `ABS_PROXY_URL` | empty | `api/jobs.php` | Optional outgoing proxy for `api/jobs.php`. |
| `TRUSTED_PROXY_IP` | empty | `api/jobs.php` | If requests arrive through this proxy, `api/jobs.php` trusts its forwarded-IP headers. |
| `ABS_CORS_ORIGIN` | `*` | `api/jobs.php` | CORS origin for `api/jobs.php`. Read **before** `config/.env` is loaded, so it only works as a real server environment variable. |
| `GITHUB_TOKEN` | empty | `includes/github.php` | Optional read-only GitHub token for the GitHub students feature (higher API limit). See [features/github.md](features/github.md). |
| `GEMINI_API_KEY` | empty | `api/gemini-chat.php` | Key for the unused Gemini chat endpoint. |
| `ITOL_CRM_ENV_FILE` | `config/.env` | `config/config.php` | Real environment variable (not a line in `.env`): path of the settings file. |


The Windows app and the download website have their own settings: see [desktop-app.md](desktop-app.md#development) and [download-website.md](download-website.md#settings).

## 4. Run it

From the repository root:

```bash
php -S localhost:8000
```

Open `http://localhost:8000/pages/Login.php` and sign in with the user you created.

Notes:

- Use `localhost`, not an IP address. The dashboard sets its session cookie as secure, and browsers only accept secure cookies over plain HTTP for `localhost`.
- The built-in server ignores `.htaccess`, so error pages, the download redirect and the upload-folder protection don't apply locally. Test those on staging.
- News, bank holidays, charts, fonts and the ATS file readers fetch from the internet. Without internet the pages still load; those parts are empty or fall back.

To try the Windows app against your local copy, see [desktop-app.md → Development](desktop-app.md#development). The app only accepts HTTPS addresses, so you need a local HTTPS server or a staging copy.

## Running the tests

None of the tests need a database.

```bash
# PHP unit tests (the same ones CI runs)
php tests/no-guarantee/no_guarantee_test.php
php tests/reports/reports_test.php
php tests/support/support_test.php
php tests/tasks/tasks_test.php
php tests/calendar/calendar_test.php
php tests/notifications/notifications_test.php
php tests/github/github_test.php            # GitHub students feature

# JavaScript tests: ATS engine, no-guarantee durations, desktop app modules,
# release-notes generator, download website
npm test
```

Each PHP test prints its results and exits non-zero on failure. `npm test` runs `node --test "tests/**/*.test.js"`.

Syntax-check a PHP file you changed with `php -l path/to/file.php`. CI lints every PHP file on PHP 8.1 and 8.3 ([ci-and-releases.md](ci-and-releases.md#ci-checks-ciyml)).

| Test folder | What it covers |
|---|---|
| `tests/no-guarantee/` | `includes/no_guarantee.php` and `assets/js/no-guarantee.js` against the same cases (`durations.json`) |
| `tests/reports/` | Pure helpers in `includes/reports_data.php` |
| `tests/support/` | Validation and permissions in `includes/support.php` |
| `tests/tasks/` | Validation, permissions and buckets in `includes/tasks.php` |
| `tests/calendar/` | `includes/calendar.php` |
| `tests/notifications/` | Pure helpers in `includes/notifications.php` |
| `tests/github/` | Pure helpers in `includes/github.php` |
| `tests/ats/` | `assets/js/ats-engine.js` with a sample CV and job advert |
| `tests/desktop/` | `app-access.js`, `debug/logger.js`, `notify.js`, `debug/pin.js`, `updater.js` |
| `tests/release-notes/` | `tools/release-notes.js` |
| `tests/website/` | `website/api/latest.js` |
