# Deploying the CRM (PHP) to the live server

The live CRM is on cPanel hosting (Apache, PHP 8.1 through the `ea-php81` handler set in `.htaccess`) at `crm.itonlinelearning.com`. The repository folder is the site's document root: `.htaccess` points error pages at `/pages/errors/…` and `index.html` redirects to `pages/Login.php`.

The Windows app and the download website are released separately: see [ci-and-releases.md](ci-and-releases.md) and [download-website.md](download-website.md). A PHP change goes live as soon as its files are on the server; the Windows app picks it up on the next page load.

## Before you deploy

1. The change is merged into `main` through an approved pull request, and **CI result** is green. With the automatic deploy turned on (Option C), the rest of this list and the order of work below happen by themselves, except running migrations.
2. Note the commit you are deploying (`git log -1 --format=%h`) and the one currently live, so you can go back.
3. **Back up** the database (cPanel → Backup, or phpMyAdmin → Export) and the server files, including `actions/uploads/` and `config/`.
4. Deploy to a staging copy first if you have one, and click through the pages you changed.

## Order of work

1. **Run new migrations first.** Check `database/migrations/` for files added since the last deployment and run them in date order ([database.md → Migrations](database.md#migrations)). They are safe to repeat. Running them first means new code never meets a missing table. The newer features also cope with a missing table ("not set up yet"), but older code does not.
2. **Put the files on the server** (one of the ways below).
3. **Check** the pages you changed, while signed in as a boss and as a staff member. Then look at the error log (below) for new entries.
4. If you changed CSS or JavaScript, there is nothing to clear: pages add `?v=<file modified time>` to their own assets. Ask users to press F5 if something looks stale.

### Option A: git pull on the server

If the cPanel account uses **Git Version Control** (or SSH) with a clone of the repository, pull `main` there. This is the safest way, because it brings every new file.

### Option B: upload files

Upload changed and **new** files with cPanel File Manager or SFTP, keeping the folder structure. Most live 500 errors so far came from a page being uploaded without the new `includes/` file it needs. When uploading by hand:

- Get the full list of changed and added files for the range you are deploying:
  ```bash
  git diff --name-status <live commit> <new commit>
  ```
  `A` lines are new files: these are the ones most often forgotten.
- Upload `includes/` and `assets/` before `pages/` and `actions/`.
- Delete files marked `D` from the server too.

### Option C: automatic deploy (GitHub Action)

`.github/workflows/deploy-live.yml` puts every merge live by itself. When **CI** passes on a new commit on `main`, it signs in to the server through the **cPanel API** (HTTPS on port 2083, the way cPanel's File Manager works), over SSH (SFTP) or over FTP, and runs `tools/deploy-live.sh`, which:

- checks the target folder is the CRM (it has `pages/` and `includes/`), and stops otherwise;

- reads `.deploy-sha` in the CRM folder on the server: the commit that is live now;
- uploads only the files that changed since then, `includes/`, `assets/`, `middleware/` and `config/` first, and deletes the files that were deleted in git;
- then writes the new commit to `.deploy-sha`. If anything fails, `.deploy-sha` stays as it was, and the next run (or **Re-run jobs**) sends the same files again.

It never runs database migrations. If an update adds a file in `database/migrations/`, nothing is uploaded and the run fails with the list of files. Back up the database, run them in phpMyAdmin (in date order), then open **Actions → Deploy to live → Run workflow**, tick **I have run this update's database migrations on live** and run it.

It never uploads or deletes `config/.env`, `config/data/settings.json`, `config/data/settings.local.json`, `config/data/ivy_learned.json`, `actions/uploads/` (except its `.htaccess`), or the parts of the repository that aren't the CRM: `.github/`, `desktop/`, `website/`, `tests/`, `tools/`, `docs/`, `database/`, `design/`, `README.md`, `LICENSE`, `package.json` and `package-lock.json`. Files on the server that aren't in git, such as `error_log`, are never touched.

Until the secrets below exist, the workflow does nothing (the run says "Automatic deploy is off"), so deploying by hand still works.

#### Turning it on with the cPanel API (recommended)

This uses the same secure connection as the cPanel web page (port 2083), so it works when the host blocks SSH and FTP's data connection, as ours does.

1. **GitHub → the repository → Settings → Secrets and variables → Actions → Secrets:** add
   - `CPANEL_HOST`: the server's name: `topazgradient.dedicated.co.za` (the name on its certificate);
   - `CPANEL_USERNAME`: the **cPanel user name** (cPanel's home page, General Information), not an email address;
   - `CPANEL_PASSWORD`: the cPanel password. Or, if the host offers **Security → Manage API Tokens**, create a token and save it as `CPANEL_API_TOKEN` instead (better: it can be revoked on its own and given an expiry date). If both are set, the token is used.
2. On the **Variables** tab: `DEPLOY_DIR` (required), the CRM's **Document Root** from cPanel → **Domains**, as seen from the home folder, for example `public_html`. Optional: `CPANEL_PORT` if not 2083.
3. With the password, cPanel **Two-Factor Authentication** must stay off for that user: with it on, only a token works, and the run says so.
4. When you change the cPanel password, update the `CPANEL_PASSWORD` secret too.

With a password, the deploy signs in the way the cPanel page does (`/login/?login_only=1`) and uses that session for the rest of the run. This works on servers that refuse a password sent straight to the API. If the server doesn't offer that sign-in, the password is sent with each call instead. Spaces and a trailing line break pasted into the secrets are ignored, and the user name is used in lower case.

If the sign-in fails, the run says why:

| The run says | What to do |
|---|---|
| the user name or password is wrong | Sign in at `https://<CPANEL_HOST>:2083` with exactly the same details. The user name is **General Information → Current User**, and the password is the cPanel one, not an FTP account's. Paste the password into the secret again. |
| blocking sign-ins after too many failed tries (cPHulk) | Wait for the block to end, often 15 minutes or more, or ask the host to lift it. Then fix the password and run again. |
| two-factor sign-in is on | Use `CPANEL_API_TOKEN`, or the SSH or FTP method. |
| looks like an FTP or email account | `CPANEL_USERNAME` contains `@`. Use the cPanel user name. |

The cPanel API is used before SSH and FTP when its secrets are set.

#### Turning it on with SSH

SSH uses a single encrypted connection (port 22), so hosting firewalls that block FTP's separate data connection don't affect it, but some hosts only allow SSH from approved addresses.

1. **cPanel → SSH Access → Manage SSH Keys → Generate a New Key.** Name it `github-deploy`, key type RSA 4096 (or Ed25519). A passphrase is optional; if you set one, you'll save it as a secret too.
2. In the **Public Keys** list, click **Manage** next to the key, then **Authorize**.
3. In the **Private Keys** list, click **View/Download** next to the key and copy the whole private key, including the `-----BEGIN … PRIVATE KEY-----` and `-----END … PRIVATE KEY-----` lines.
4. **GitHub → the repository → Settings → Secrets and variables → Actions → Secrets:** add
   - `SSH_PRIVATE_KEY`: the private key from step 3;
   - `SSH_PASSPHRASE`: only if the key has one;
   - `SSH_HOST`: the server's name, for example the hostname from cPanel → **Server Information**;
   - `SSH_USERNAME`: the **cPanel user name** (shown on cPanel's home page, General Information), not an email address.
5. On the **Variables** tab of the same page:
   - `DEPLOY_DIR` (required): the CRM's **Document Root** from cPanel → **Domains**, as seen from the home folder, for example `public_html`;
   - `SSH_PORT`: only if the host uses a port other than 22;
   - `SSH_KNOWN_HOSTS`: optional. Every run prints the server's SSH host key; save those lines here to pin it, so the deploy refuses to connect if the server's key ever changes.

The key gives the deploy the same access as the cPanel user. Delete or deauthorize it in **SSH Access** to stop it at once. GitHub never shows secrets again after they are saved, and the deploy deletes its copy of the key after each run.

#### Turning it on with FTP

Use this only if SSH isn't available. Some hosts block FTP's data connection for GitHub's servers; the run then says "Signing in works, but the FTP data connection … can't be opened".

1. **cPanel → FTP Accounts:** create an account (for example `deploy`) whose **Directory** is the CRM's folder (the document root of `crm.itonlinelearning.com`). Giving it only that folder means it can't reach anything else on the hosting.
2. **GitHub → the repository → Settings → Secrets and variables → Actions → Secrets:** add
   - `FTP_SERVER`: the server's name. If the run says the certificate doesn't match, it prints the right name to use. Host name only: no `ftp://`, no folder, no spaces;
   - `FTP_USERNAME`: the full account name, for example `deploy@itonlinelearning.com`;
   - `FTP_PASSWORD`: its password.
3. Optional, on the **Variables** tab of the same page:
   - `FTP_REMOTE_DIR`: the CRM's folder as that FTP account sees it. Leave it out when the account's directory is the CRM folder (the default is `/`).
   - `FTP_PROTOCOL`: `ftps` (the default: FTP with TLS, so the password and files are encrypted) or `ftp` only if the host has no TLS.
   - `FTP_SSL_VERIFY`: `no` only if the certificate can't be checked at all. Better: set `FTP_SERVER` to the name the run prints.

If more than one set of secrets is set, the cPanel API is used first, then SSH, then FTP.

#### First deploy

The server has no `.deploy-sha` yet, so the automatic run stops and asks for this step.

1. Back up the server files and the database, and run any migrations the live database is missing.
2. **Actions → Deploy to live → Run workflow**, tick **Dry run** first to see the list, then run it again with **First deploy** ticked. It uploads every CRM file from `main` (never the files listed above).
3. From then on, every merge goes live by itself after CI.

Every run's summary page lists the files it sent and deleted. To see what a run would do without changing anything, run it by hand with **Dry run** ticked.

To turn it off, delete the `CPANEL_PASSWORD` / `CPANEL_API_TOKEN` (or `SSH_PRIVATE_KEY`, `FTP_PASSWORD`) secret, or disable the workflow under **Actions**. To roll back, revert the pull request on GitHub (**Revert** on the merged PR, then merge the revert PR): the automatic deploy puts the old files back like any other update. If you roll back by hand instead (Option A or B), delete `.deploy-sha` on the server afterwards: the automatic deploy then stops until you run a new **First deploy**.

### Never overwrite on the server

| Path | Why |
|---|---|
| `config/.env` | Live database password and keys. Not in git. |
| `config/data/settings.local.json` | The live Settings switches (maintenance mode, staff exports, who's online, audit log and so on). It is only on the server (in `.gitignore`), so a `git pull` or an upload never touches it. It is made by itself the first time the CRM runs with this change, from the old `config/data/settings.json`. Back it up with the server files. |
| `actions/uploads/` | Candidate files (personal data). Only `actions/uploads/.htaccess` comes from git. |
| `error_log` files | Server logs |
| `.deploy-sha` | The commit that is live, written by the automatic deploy (Option C). |

### Files added in recent releases

If the live server was last updated before these changes, these files must exist there (in addition to the changed ones):

| Change | New files the code needs |
|---|---|
| Settings, departments, Reports, Support, dark mode, icons | `includes/app_settings.php`, `includes/departments.php`, `includes/reports_data.php`, `includes/support.php`, `includes/ui.php`, `pages/ReportsExport.php`, `assets/css/icons.css`, `assets/css/theme.css`, `assets/css/support.css`, `assets/js/theme.js`, migration `2026_12_22_…` |
| Support upgrade | migration `2026_12_23_…` |
| Dashboard redesign, Tasks, Calendar, News | `includes/nav.php`, `includes/tasks.php`, `includes/calendar.php`, `includes/bank_holidays.php`, `includes/news.php`, `actions/process_tasks.php`, `pages/tasks.php`, `pages/calendar.php`, `pages/news.php`, `assets/css/home.css`, `tasks.css`, `calendar.css`, `news.css`, migration `2026_12_24_tasks.sql` |
| Notifications | `includes/notifications.php`, `actions/process_notifications.php`, `pages/notifications.php`, `assets/js/notifications.js`, `assets/css/notifications.css`, `assets/css/notify-bell.css`, `assets/img/ProfileLogo.jpg`, migration `2026_12_25_notifications.sql` |
| GitHub students | `includes/github.php`, `actions/github_profile.php`, `assets/css/github.css`, `assets/js/github.js`. `pages/contacts.php` and `pages/contact_preview.php` load `includes/github.php`, so uploading those pages without it breaks both. |

`includes/ui.php` loads `includes/notifications.php`, `nav.php`, `app_settings.php` and `profile_modal.php` on every page, so if any of those is missing **every** page fails.

The desktop debug window's **Server** tab ([debug-window.md](debug-window.md)) checks for required files and for retired files that should have been deleted.

## Rollback

1. Put back the previous commit's files: `git checkout <previous commit>` on the server (option A), or re-upload the files from that commit (option B). Remove files that the new release added if they cause trouble; files that nothing loads are harmless.
2. Migrations normally don't need undoing: they only add tables and columns, and older code ignores them. Each migration's header has its rollback SQL if you really need it (it deletes the data in those tables).
3. Restore the database backup only if data was damaged, and only after copying anything entered since the backup.
4. Check Settings after rolling back. Code from before `settings.local.json` reads the old `config/data/settings.json` instead, so the switches may show older values until you go forward again.

## Logs: where to look when something breaks

| Log | Where |
|---|---|
| PHP errors | cPanel writes an `error_log` file in the folder of the script that failed: `error_log` (root), `pages/error_log`, `actions/error_log`, `includes/error_log`, `api/error_log`. Open them in File Manager. They can't be read from the web (`.htaccess`). cPanel → Metrics → Errors shows the latest Apache errors too. |
| Last lines of those logs | Desktop app debug window → **Server** tab (developer role) |
| Sign-ins | `login_logs` table, or Settings → Security |
| Settings changes | `audit_log` table, or Settings → Security |
| Windows app | `%APPDATA%\ITOL Recruitment CRM\logs\itol-crm.log` on the user's PC ([debug-window.md](debug-window.md#log-file)) |

Code writes its own messages with `error_log()`, for example "Dashboard widgets failed: …", "CRM DB connection failed: …", "[CSRF] Rejected …", "notify_sweep: …".

Keep `display_errors` **off** on live (users would see paths and SQL) and `APP_DEBUG=false` in `config/.env`.

## .htaccess rules

Root `.htaccess`:

| Rule | Purpose |
|---|---|
| `Options -Indexes` | No folder listings |
| `<FilesMatch "^\.env">` deny | `.env` files can't be downloaded |
| `<FilesMatch "^(error_log|php_errors?\.log)$">` deny | Logs can't be read from the web |
| `<Files ".deploy-sha">` deny | The live commit (automatic deploy) can't be read from the web |
| `RedirectMatch 302 … /download/windows/app` | The Windows installer link (newest published GitHub Release). Handled by Apache, so desktop-only mode never blocks it. |
| `ErrorDocument 400…503` | Branded error pages in `pages/errors/`. If the CRM ever moves into a subfolder, change these paths (there's a commented example). |
| Force HTTPS (commented out) | Uncomment on a server where HTTPS isn't already forced |
| cPanel PHP handler block | Sets PHP 8.1. Managed by cPanel's MultiPHP Manager; don't edit by hand. |

`config/data/.htaccess` denies all direct access to the Settings files.

`actions/uploads/.htaccess` denies all direct access to uploaded files (they are served only through `actions/download_file.php` to signed-in users), blocks server-side scripts, and forces HTML/SVG/XML to download. Never delete it.

## Folder permissions

| Path | Needs | Why |
|---|---|---|
| `actions/uploads/` | Writable by PHP | `actions/add_file.php` creates `contact_<id>/` folders (0755) and saves files there |
| `config/data/` | Writable by PHP | Settings saves `settings.local.json`; otherwise Settings says "Could not save: the server can't write to config/data/" |
| PHP's temp folder | Writable | News and bank-holiday caches (`abs_dash_cache/`), sessions |
| Everything else | Readable (files 644, folders 755 is the cPanel norm) | |

PHP upload limits: the CRM accepts files up to 500 MB (`$maxSize` in `actions/add_file.php`), but PHP's `upload_max_filesize` and `post_max_size` (cPanel → MultiPHP INI Editor) set the real limit. The Server tab of the debug window shows the current values.

## The live 500 error on the dashboard (December 2026)

For the record, the earlier `GET /pages/Boss_dashboard.php 500`:

- The dashboard runs with `declare(strict_types=1)`, so an empty database value passed to a string function (a student with no start date or advisor, a note with no text) stopped the page. Fixed in the debug review ([DEBUG_REVIEW_2026-12-22.md](DEBUG_REVIEW_2026-12-22.md)).
- Pages had also been uploaded without the new `includes/` files they needed. The dashboard now loads its optional helpers only if the files exist and logs "Dashboard: includes/… is missing on the server" instead of failing.

If it happens again, see [troubleshooting.md](troubleshooting.md#a-page-shows-a-500-error-or-a-blank-page).
