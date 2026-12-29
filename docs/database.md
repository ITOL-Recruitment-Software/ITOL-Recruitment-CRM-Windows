# Database

The CRM uses one MySQL/MariaDB database (utf8mb4), reached through `$conn` from `config/config.php`. There is no ORM: every query is written in the PHP file that uses it.

Columns below come from the migrations in `database/migrations/` and from the SQL in the code, checked against the test database. **The live database may differ in small ways** (extra columns, different defaults). When in doubt, run `SHOW CREATE TABLE <name>` on live before writing a migration.

## Tables at a glance

| Table | What it holds | Created by | Used by |
|---|---|---|---|
| `contacts` | Students | Before migrations (baseline); no-guarantee columns by `2026_12_21` | Almost everything |
| `users` | Staff accounts | Baseline (also `CREATE TABLE IF NOT EXISTS` in `pages/Login.php`); `department` by `2026_12_22` | Sign-in, every page, Settings |
| `workflow` | The ten workflow steps per student | Baseline | Student page, dashboard, Reports, notifications |
| `notes` | Notes on a student | Baseline | Student page, dashboard |
| `files` | Uploaded files on a student | Baseline | Student page, ATS |
| `calls`, `emails`, `links` | Call, email and job-link history | Baseline | Read by the student page's timeline and cards; **nothing in the code writes to them** |
| `login_logs` | Every sign-in attempt | Baseline / `pages/Login.php` | Sign-in lockout, Settings → Security |
| `weekly_quotes` | The weekly notice on the dashboard | Baseline | Dashboard |
| `ats_reports` | Saved ATS reports | `2026_12_17` | ATS |
| `support_tickets`, `support_ticket_replies` | Support tickets | `2026_12_22`, upgraded by `2026_12_23` | Support |
| `audit_log` | Settings changes; contact deletes, restores and purges | `2026_12_22` | Settings |
| `tasks` | Tasks | `2026_12_24` | Tasks, dashboard, Calendar, notifications |
| `notifications`, `notification_prefs` | Notifications and per-user switches | `2026_12_25` | The bell, Notifications page |
| `contact_bin` | Deleted contacts (recycle bin, 30 days), with their records as JSON | Created by `includes/contact_delete.php`; same as `2026_12_28` | Contacts → Recycle bin |
| `contact_duplicate_ignores` | Pairs of contacts marked "Not duplicates" | Created by `includes/contact_duplicates.php`; same as `2026_12_30` | Contacts → Duplicates |
| `custom_fields`, `custom_field_values` | Custom fields set up in Settings, and each student's values | Created by `includes/custom_fields.php`; same as `2026_12_29` | Settings → Custom fields, student page, Edit contact, Contacts filter, export |
| `crm_list_items`, `contact_tags`, `note_type_links`, `crm_required_fields` | Lists (courses, packages, companies, tags, note types), each student's tags, each note's type, required details | Created by `includes/crm_lists.php`, `tags.php`, `note_types.php`, `required_fields.php`; same as `2027_01_01` | Settings → Lists & tags, Contacts, student page, Edit contact, Reports |
| `workflow_step_templates`, `message_templates`, `custom_field_reminders` | Workflow steps (empty = the usual 10), message templates, reminders on custom date fields | Created by `includes/workflow_steps.php`, `message_templates.php`, `date_reminders.php`; same as `2027_01_02` | Settings → Workflow & messages and Custom fields, student page, notifications |
| `dashboard_layouts`, `dashboard_cards` | Dashboard blocks per role (no row = standard), custom dashboard cards | Created by `includes/dashboard_cards.php`; same as `2027_01_03` | Settings → Dashboard, Dashboard |
| `cv_versions`, `ats_report_cv` | Which uploaded files are a student's CVs (version, current), and which CV each ATS report scored | Created by `includes/cv_versions.php`; same as `2027_01_04` | Student page → CV versions, ATS check |
| `badge_settings`, `advisor_targets`, `advisor_badges` | Streaks and badges settings, monthly placement targets, badges earned | Created by `includes/badges.php`; same as `2027_01_05` | Settings → Targets & badges, Dashboard, Reports |
| `support_attachments` | Screen recordings and app logs sent with support tickets from the Windows app (the files are in `actions/uploads/support/`) | Created by `includes/support_attachments.php`; same as `2027_01_06` | Support |
| `user_two_factor`, `user_backup_codes`, `two_factor_settings` | Two-step sign-in: each person's authenticator key (on or still being set up, last code step used), their backup codes (hashed; used ones dated), and who must use it (`none`, `bosses`, `everyone`) | Created by `includes/two_factor.php`; same as `2027_01_08` | Sign-in, Sign-in & security, Settings → Security |
| `user_sessions`, `user_remember_tokens` | Every sign-in (device, IP address, how, last active, when and why it ended), and Keep me signed in tokens (validator hashed, 30 days) | Created by `includes/user_sessions.php` at sign-in; same as `2027_01_09` | Sign-in, every request (session check), Sign-in & security |

Tables referenced by old, unused code and **not** created anywhere: `applications` (`actions/save_application.php`, `atsSystem/apply.php`), `crm_ai_chat` (`api/gemini-chat.php`), `user_activity_log` (`system/log_activity.php`).

Every newer feature checks that its table exists (`crm_table_exists()`, `tasks_ready()`, `notify_ready()`, `support_schema_ready()`, `ats_reports_table_exists()`, `ng_columns_ready()`) and shows "not set up yet" instead of failing when the migration hasn't run.

## Columns

### contacts

| Column | Type | Meaning |
|---|---|---|
| `id` | INT, primary key | Contact id used in every link (`contact_preview.php?id=…`) |
| `profile_id` | VARCHAR(50) | Student ID from the training system. Required on create. Searchable. |
| `name`, `surname` | VARCHAR(100) | Required on create |
| `company` | VARCHAR(100) | Defaults to "Career Smarter" on create if not sent |
| `phone`, `email`, `address` | | Contact details |
| `job_title` | VARCHAR(100) | Editable on Edit Contact. (A comment in `includes/ats.php` says this column doesn't exist; it does in the test database.) |
| `enrolled_date` | DATE | Enrolment. Reports filter by it. Start of "time taken" for no-guarantee students. |
| `start_date` | DATE | Start. Contacts date filter, dashboard "new this month", guarantee clock, Calendar "Start" events. |
| `end_date` | DATE | **The deadline** |
| `rr_received` | TINYINT(1) | R&R received flag (set on create) |
| `package` | VARCHAR(50) | Placement, Amazon, WorkShop or CV |
| `course` | VARCHAR(50) | Course code (see [how-to.md](how-to.md#add-or-rename-a-course-or-package)) |
| `certificate` | VARCHAR(10) | Saved as `1`/`0` from the Add form |
| `assigned_user` | VARCHAR(50) | Advisor's username. Drives staff scoping everywhere. |
| `guaranteed` | TINYINT(1) | 1 = guarantee, 0 = no guarantee |
| `refund_given` | TINYINT(1) | Guarantee refund paid (bosses set it on the Guarantee tab) |
| `placed_transitioned` | VARCHAR(20) | `'Placed'` when placed. Otherwise `''`, `NULL`, `'Pending'` (switched off) or `'Not Placed'`. Always test for `= 'Placed'` / `<> 'Placed'`. |
| `placement_date` | DATE | Set when marked placed; kept if un-placed |
| `placed_company`, `placed_job_title` | VARCHAR(100) | Shown on the Calendar placement events; not edited by any current form |
| `active` | TINYINT(1) | 1 = being worked with. Set to 0 automatically (see below). |
| `opted_out`, `defaulter`, `NoContact` | TINYINT(1) | Status switches on the student page |
| `deadline_reached` | TINYINT(1) | Deadline passed (see below) |
| `first_notice`, `second_notice`, `third_notice` | TINYINT(1) | Notices sent |
| `linkedin`, `github`, `portfolio` | VARCHAR(255) | Social links |
| `created_at` | DATETIME | When the row was added. Reports' "stuck" list falls back to it. |
| `Exams_Passed_Date` | DATE NULL | No-guarantee: final exam passed (`2026_12_21`) |
| `Payment_Missed` | TINYINT(1) NULL | No-guarantee: missed a payment |
| `Faild_Exam` | TINYINT(1) NULL | No-guarantee: failed an exam. The spelling matches the live column; don't "fix" it. |
| `Guarantee_Other_Reason` | VARCHAR(50) NULL | No-guarantee: other reason |
| `Course_Completed_Time` | | Exists on live according to the no-guarantee issue; not used (time taken is calculated). |

**Automatic changes to `contacts`** (worth knowing before you trust a number):

- Every dashboard load sets `active = 0` for any contact that is placed, opted out, a defaulter, No Contact or `deadline_reached = 1`. A second query in the same place is meant to re-activate contacts but never changes anything (it only matches rows that are already active).
- Opening a student's page sets `active = 0` if they are placed, opted out, a defaulter or No Contact, and sets `deadline_reached = 1, active = 0` if today is exactly their `end_date`.
- Opening **Reports** sets `deadline_reached = 1, active = 0` for every contact in the user's scope whose `end_date` is today or earlier, and `deadline_reached = 0` where the deadline is later or empty.
- Nothing switches `active` back to 1 except the *Active* switch on the student page.

### users

| Column | Type | Meaning |
|---|---|---|
| `id` | INT | |
| `username` | VARCHAR(50) | Sign-in name. Used as the key everywhere else (`contacts.assigned_user`, `tasks.assigned_to`, `notifications.username`…), so renaming a user means updating those too. |
| `email` | VARCHAR(100) | Editable in My Profile and Settings |
| `password` | VARCHAR(255) | `password_hash()` hash |
| `role` | VARCHAR(20) (ENUM in the `Login.php` fallback) | `staff`, `manager`, `boss` or `developer`, lower case |
| `active` | TINYINT(1) | 0 = can't sign in |
| `profile_pic` | VARCHAR(255) | Picture URL (My Profile); default `assets/img/ProfileLogo.jpg` |
| `last_login_time`, `last_ip_address`, `last_page_visited` | | Updated on most page loads; used for "Staff Online Now" (last 15 minutes) |
| `department` | VARCHAR(30) NULL | Management, Recruitment, Mentor or Developer (`2026_12_22`) |
| `created_at` | DATETIME | |

### workflow

| Column | Meaning |
|---|---|
| `contact_id` | The student |
| `step_name` | One of the ten step names. They are matched by text, so renaming a step needs a data update too (see [how-to.md](how-to.md#change-the-workflow-steps)). |
| `status` | `complete` or `incomplete` (Reports also accepts `completed`, `done`, `yes` and treats `in progress`, `pending`, `started` as in progress) |
| `updated_at` | Read by Reports' "stuck" list. **No code sets it**: `actions/update_workflow.php` only changes `status`. It only has a value if the live column has `ON UPDATE CURRENT_TIMESTAMP`. In the test database it hasn't, so every student would count as stuck since `contacts.created_at`. Check live. |

Rows are created (all `incomplete`) the first time someone opens the student's page.

### notes, files, calls, emails, links

| Table | Columns | Notes |
|---|---|---|
| `notes` | `id`, `contact_id`, `title`, `content`, `date`, `created_by` | `actions/update_note.php` inserts `contact_id, title, content, created_by` only. `date` is therefore only filled if the live column has a default; the dashboard's Recent Notes and the timeline sort by it. Check live. |
| `files` | `id`, `contact_id`, `file_name`, `file_path`, `file_size`, `uploaded_at` | `file_path` is relative to `actions/` (`uploads/contact_<id>/<time>_<name>`). Older rows may be relative to the web root; `includes/uploads.php` handles both. `actions/add_file.php` writes `file_size`; that column is missing from the test database, so check it exists before deploying uploads to a new server. |
| `calls` | `id`, `contact_id`, `notes`, `call_date` | Read-only in the CRM |
| `emails` | `id`, `contact_id`, `subject`, `body`, `email_date` | Read-only in the CRM |
| `links` | `id`, `contact_id`, `url`, `created_at` | Read-only in the CRM (shown as "Job Links") |

### login_logs, weekly_quotes, audit_log

| Table | Columns | Notes |
|---|---|---|
| `login_logs` | `id`, `username_attempted`, `status` (`success`, `failed`, `failed_2fa`, `inactive`, `locked_out`, `ip_locked`), `created_at`, `ip_address` (added by `2027_01_07`; NULL on older rows) | Five failures (wrong passwords or wrong two-step codes) in 15 minutes locks the username out; 30 from one IP address locks that computer out. Last 15 shown in Settings → Security. |
| `weekly_quotes` | `id`, `quote`, `author`, `updated_at` | The dashboard shows the newest row. Bosses' edits update row `id = 1` (or insert the first row). |
| `audit_log` | `id`, `username`, `action`, `details`, `ip_address`, `created_at` | Actions: `user.create`, `user.update`, `user.activate`, `user.deactivate`, `user.delete`, `settings.update` |

### ats_reports

`id`, `contact_id`, `job_title`, `employer`, `overall_score`, `verdict`, `ai_used`, `engine_version`, `report_json` (MEDIUMTEXT), `created_by`, `created_at`. The CV itself is not stored. See [features/ats.md](features/ats.md).

### support_tickets, support_ticket_replies

- `support_tickets`: `id`, `username`, `subject` (150), `category` (`technical`, `account`, `bug`, `data`, `feature`, `other`), `priority` (`low`, `normal`, `high`, `urgent`), `message`, `status` (`open`, `in_progress`, `resolved`, `closed`), `page_url`, `created_at`, `updated_at`.
- `support_ticket_replies`: `id`, `ticket_id`, `username`, `message`, `created_at`.
- `support_attachments`: `id`, `ticket_id`, `username` (uploader), `file_name`, `stored_name` (random name in `actions/uploads/support/`), `mime` (`video/webm`, `video/mp4`, `text/plain`), `size_bytes`, `expected_bytes`, `duration_sec`, `complete` (0 while uploading; unfinished uploads are removed after a day), `created_at`.

### tasks

`id`, `title` (200), `notes`, `assigned_to`, `created_by`, `contact_id` (optional student), `due_date`, `priority` (`low`, `normal`, `high`, `urgent`), `status` (`todo`, `in_progress`, `done`), `completed_at`, `created_at`, `updated_at`.

### notifications, notification_prefs

- `notifications`: `id`, `username` (recipient), `type`, `title`, `body`, `url` (relative to `pages/`), `contact_id`, `actor`, `dedupe_key` (unique per user, so reminders aren't repeated), `read_at`, `dismissed_at`, `created_at`.
- `notification_prefs`: `username`, `type`, `enabled`, `updated_at`. No row means the type is on.

Types: see [features/notifications.md](features/notifications.md#types).

### custom_fields, custom_field_values

See [features/custom-fields.md](features/custom-fields.md#database).

## Migrations

Run them in this order, on staging first, then live. Each is written to be safe to run more than once.

```bash
mysql -u <user> -p <database> < database/migrations/<file>.sql
```

On cPanel you can also paste the file into phpMyAdmin's SQL tab with the CRM database selected.

| # | File | What it does | Safe to repeat | Rollback (deletes data) |
|---|---|---|---|---|
| 1 | `2026_12_17_create_ats_reports.sql` | Creates `ats_reports` | Yes (`IF NOT EXISTS`) | `DROP TABLE ats_reports;` |
| 2 | `2026_12_21_add_no_guarantee_fields.sql` | Adds `Exams_Passed_Date`, `Payment_Missed`, `Faild_Exam`, `Guarantee_Other_Reason` to `contacts` if missing (live already has them) | Yes (checks `information_schema`) | `ALTER TABLE contacts DROP COLUMN …` (see file) |
| 3 | `2026_12_22_departments_support_audit.sql` | Adds `users.department`; creates `support_tickets`, `support_ticket_replies`, `audit_log` | Yes | See file |
| 4 | `2026_12_23_upgrade_old_support_tickets.sql` | Upgrades an older `support_tickets` table: adds missing columns, turns ENUMs into VARCHAR, widens columns, maps unknown statuses to `open`, creates `support_ticket_replies` if missing | Yes. Changes nothing on an up-to-date table. | None needed |
| 5 | `2026_12_24_tasks.sql` | Creates `tasks` | Yes | `DROP TABLE tasks;` |
| 6 | `2026_12_25_notifications.sql` | Creates `notifications` and `notification_prefs` | Yes | `DROP TABLE notification_prefs; DROP TABLE notifications;` |
| 7 | `2026_12_27_tasks_repair.sql` | Only for a database that already had an **older `tasks` table** (e.g. `task_title`, `task_description`), which migration 5 skips. Renames that table to `tasks_legacy_YYYYMMDDHHMMSS` (data kept) and creates the new `tasks`. | Yes. Changes nothing when `tasks` already has the new layout. | `DROP TABLE tasks; RENAME TABLE tasks_legacy_<date> TO tasks;` |
| 8 | `2026_12_28_contact_bin.sql` | Creates `contact_bin` (the CRM also creates it itself) | Yes | `DROP TABLE contact_bin;` |
| 9 | `2026_12_29_custom_fields.sql` | Creates `custom_fields` and `custom_field_values` (the CRM also creates them itself) | Yes | `DROP TABLE custom_field_values; DROP TABLE custom_fields;` |
| 10 | `2026_12_30_contact_duplicate_ignores.sql` | Creates `contact_duplicate_ignores` (the CRM also creates it itself) | Yes | `DROP TABLE contact_duplicate_ignores;` (hidden pairs show again) |
| 11–16 | `2026_12_31_custom_fields_more.sql` to `2027_01_06_support_attachments.sql` | New tables (and new `custom_fields` columns with defaults) for custom-field extras, lists and tags, workflow and messages, dashboard cards, CV versions, badges and support recordings (see the table above and each file) | Yes | See each file |
| 17 | `2027_01_07_login_security.sql` | Adds `login_logs.ip_address` (NULL for old rows) and an index, for the lockout per computer | Yes (checks `information_schema`) | See file |
| 18 | `2027_01_08_two_factor.sql` | Creates `user_two_factor`, `user_backup_codes`, `two_factor_settings` (the CRM also creates them itself) | Yes | See file (turns two-step sign-in off for everyone) |
| 19 | `2027_01_09_user_sessions.sql` | Creates `user_sessions`, `user_remember_tokens` (the CRM also creates them at sign-in) | Yes | See file (forgets sign-in history and remembered sign-ins) |

Writing a new migration: name it `YYYY_MM_DD_short_name.sql`, start with a comment saying what it does, how to run it and how to roll it back, and make it idempotent. For new columns copy the `information_schema` pattern from migration 2; for new tables use `CREATE TABLE IF NOT EXISTS`. Then make the code check for the column or table (`crm_column_exists()` / `crm_table_exists()` in `includes/departments.php`) so the CRM keeps working before the migration runs. Add the table to this page.

## Useful queries

```sql
-- Placed students with no placement date
SELECT id, profile_id, name, surname, assigned_user
FROM contacts
WHERE placed_transitioned = 'Placed' AND placement_date IS NULL
ORDER BY surname;

-- How many students each advisor has, and how many are active
SELECT assigned_user, COUNT(*) AS total, SUM(active = 1) AS active
FROM contacts GROUP BY assigned_user ORDER BY total DESC;

-- Which tables and columns exist (compare live with this page)
SHOW TABLES;
SHOW CREATE TABLE contacts;
```

## Baseline schema for a new database

For a local or staging copy only. These are the tables the migrations assume already exist, reconstructed from the test database (with `files.file_size` added, because the upload code writes it). Run this first, then every migration in order. Don't run it on live.

```sql
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `profile_pic` varchar(255) DEFAULT NULL,
  `role` varchar(20) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `last_login_time` datetime DEFAULT NULL,
  `last_ip_address` varchar(64) DEFAULT NULL,
  `last_page_visited` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `active` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `contacts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `profile_id` varchar(50) DEFAULT NULL,
  `name` varchar(100) DEFAULT NULL,
  `surname` varchar(100) DEFAULT NULL,
  `company` varchar(100) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `enrolled_date` date DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `rr_received` tinyint(1) DEFAULT 0,
  `package` varchar(50) DEFAULT NULL,
  `assigned_user` varchar(50) DEFAULT NULL,
  `placed_transitioned` varchar(20) DEFAULT '',
  `guaranteed` tinyint(1) DEFAULT 0,
  `course` varchar(50) DEFAULT NULL,
  `certificate` varchar(10) DEFAULT NULL,
  `linkedin` varchar(255) DEFAULT NULL,
  `github` varchar(255) DEFAULT NULL,
  `portfolio` varchar(255) DEFAULT NULL,
  `active` tinyint(1) DEFAULT 1,
  `address` varchar(255) DEFAULT NULL,
  `job_title` varchar(100) DEFAULT NULL,
  `deadline_reached` tinyint(1) DEFAULT 0,
  `opted_out` tinyint(1) DEFAULT 0,
  `defaulter` tinyint(1) DEFAULT 0,
  `NoContact` tinyint(1) DEFAULT 0,
  `refund_given` tinyint(1) DEFAULT 0,
  `placement_date` date DEFAULT NULL,
  `placed_company` varchar(100) DEFAULT NULL,
  `placed_job_title` varchar(100) DEFAULT NULL,
  `first_notice` tinyint(1) DEFAULT 0,
  `second_notice` tinyint(1) DEFAULT 0,
  `third_notice` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `content` text DEFAULT NULL,
  `date` datetime DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `files` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `file_name` varchar(255) DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `file_size` bigint(20) DEFAULT NULL,
  `uploaded_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `workflow` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `step_name` varchar(100) DEFAULT NULL,
  `status` varchar(20) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `calls` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `call_date` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `emails` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `body` text DEFAULT NULL,
  `email_date` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `contact_id` int(11) DEFAULT NULL,
  `url` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `login_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username_attempted` varchar(50) DEFAULT NULL,
  `status` varchar(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `weekly_quotes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `quote` text DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Notes:

- On live, `notes.date` and `workflow.updated_at` may have defaults that these definitions lack (see the notes above). For a local copy you may want `date DATETIME DEFAULT CURRENT_TIMESTAMP` on `notes` and `updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` on `workflow`, so notes sort and Reports' "stuck" list behave as intended. Check what live has before relying on either.
- `pages/Login.php` creates a smaller `users` table (with `role` as an ENUM) if none exists. Create `users` from this baseline first to avoid that.
