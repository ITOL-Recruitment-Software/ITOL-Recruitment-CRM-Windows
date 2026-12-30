# ITOL Recruitment CRM: project documentation

This folder is the source of truth for the whole project. When you need to change something, start here: find the page for the area, check which files are involved, then make the change.

## What the project is

| Part | What it is | Where |
|---|---|---|
| **The CRM** | A PHP 8.1 web application (mysqli, no framework) that the recruitment team uses to manage students (contacts), their workflow, placements, tasks and reports. Hosted on cPanel/Apache at `crm.itonlinelearning.com`. | `pages/`, `actions/`, `includes/`, `middleware/`, `config/`, `assets/`, `database/` |
| **The Windows app** | An Electron desktop app that opens the live CRM in its own window, adds Windows notifications, automatic updates, a hidden developer debug window and optional desktop-only access. | `desktop/`, `package.json` (`build`) |
| **The download website** | A one-page Vercel site where staff download the latest Windows installer. | `website/` |
| **Automation** | GitHub Actions for checks, installer builds and release notes. | `.github/`, `tools/` |

## Map of the docs

### Start here

| Doc | What it covers |
|---|---|
| [overview.md](overview.md) | What the CRM does, in plain English. Roles, what each can see and do, and a glossary. Good for non-technical readers. |
| [how-to.md](how-to.md) | Step-by-step recipes for the common small changes. |
| [troubleshooting.md](troubleshooting.md) | Symptoms, causes and fixes: 500 errors, "not set up yet" messages, missing charts, app problems. |

### How it is built

| Doc | What it covers |
|---|---|
| [architecture.md](architecture.md) | Folder-by-folder map, how a page request works, shared modules in `includes/`, front-end assets, icons, caches. |
| [database.md](database.md) | Every table and column the code uses, which feature uses it, and the migrations in order. |
| [security.md](security.md) | Sign-in, roles, CSRF, staff scoping, uploads, headers, desktop-only key, open decisions. |
| [setup-local.md](setup-local.md) | Running the CRM on your own PC, every `config/.env` key, running the tests. |
| [deployment.md](deployment.md) | Putting PHP changes live on cPanel, migrations first, rollback, logs, `.htaccess`, permissions. |

### Features (one page each)

| Doc | Feature |
|---|---|
| [features/dashboard.md](features/dashboard.md) | Dashboard (home page): welcome strip, cards, my tasks, week ahead, charts, leaderboard, weekly notice |
| [features/contacts.md](features/contacts.md) | Contacts list: tabs, filters, export, Add New Contact, delete and recycle bin, duplicates and merging, no-guarantee tracking |
| [features/contact-preview.md](features/contact-preview.md) | A student's page: status switches, placement date, workflow, notes, files, socials, notices |
| [features/edit-contact.md](features/edit-contact.md) | Edit Contact form (bosses only) |
| [features/ats.md](features/ats.md) | ATS CV Checker |
| [features/reports.md](features/reports.md) | Reports and Excel exports |
| [features/tasks.md](features/tasks.md) | Tasks |
| [features/calendar.md](features/calendar.md) | Calendar and bank holidays |
| [features/news.md](features/news.md) | News page and useful links |
| [features/notifications.md](features/notifications.md) | The bell, the Notifications page, preferences, Windows pop-ups |
| [features/settings.md](features/settings.md) | Settings: users, departments, system switches, security and audit log |
| [features/support.md](features/support.md) | Support tickets |
| [features/login-and-security.md](features/login-and-security.md) | Sign-in, sign-out, lockout, session timeout, My Profile |
| [features/festive-themes.md](features/festive-themes.md) | Christmas and New Year themes: snow, lights, sparkles, festive greetings, on/off switches |
| [features/github.md](features/github.md) | GitHub students tab and GitHub card |
| [features/lists-and-tags.md](features/lists-and-tags.md) | Lists & tags: course/package/company lists, tags, note types, required details |
| [features/dashboard-cards.md](features/dashboard-cards.md) | Dashboard layout per role and custom cards |
| [features/badges.md](features/badges.md) | Streaks, badges and monthly targets for advisors (off until turned on) |
| [features/ivy.md](features/ivy.md) | Ivy, the assistant: who needs attention, why, a next step, learned from the CRM's own history (off until turned on) |
| [features/cv-versions.md](features/cv-versions.md) | CV versions on the student page, compare two CVs, which CV each ATS check scored |
| [features/workflow-and-messages.md](features/workflow-and-messages.md) | Workflow steps per course, message templates with fill-ins, date reminders |
| [features/custom-fields.md](features/custom-fields.md) | Custom fields: set up in Settings, filled in on the student page, filter and export |

### Windows app, website and releases

| Doc | What it covers |
|---|---|
| [desktop-app.md](desktop-app.md) | The Windows app: behaviour, files, development, automatic updates, notifications bridge |
| [desktop-only.md](desktop-only.md) | Making the CRM open only in the Windows app |
| [debug-window.md](debug-window.md) | The PIN-protected developer debug window and the app log |
| [download-website.md](download-website.md) | The Vercel download site and the `/download/windows/app` link |
| [ci-and-releases.md](ci-and-releases.md) | GitHub Actions, secrets, release notes automation, versioning, the full release and rollback procedure |

### Records

| Doc | What it is |
|---|---|
| [DEBUG_REVIEW_2026-12-22.md](DEBUG_REVIEW_2026-12-22.md) | Dated record of the app-wide debug review: what was fixed and what is still for the team to decide |

The older files `APP_UPDATES.md`, `ATS.md`, `DASHBOARD_TASKS_CALENDAR.md`, `DEBUG.md`, `DESKTOP_ONLY.md`, `NOTIFICATIONS.md`, `NO_GUARANTEE.md`, `RELEASING.md` and `SETTINGS_REPORTS_SUPPORT.md` are kept as short pointers, because code comments and older release notes link to them. Their content now lives in the pages above.

## I want to…

| I want to… | Go to |
|---|---|
| Change a course name or add a course | [how-to.md → Courses and packages](how-to.md#add-or-rename-a-course-or-package) |
| Add a staff user, or reset someone's password | [how-to.md → Users](how-to.md#add-a-staff-user-or-reset-a-password) |
| Give someone the developer role | [how-to.md → Developer role](how-to.md#give-someone-the-developer-role) |
| Add a page to the sidebar | [how-to.md → Sidebar](how-to.md#add-a-page-to-the-sidebar) |
| Change something on the dashboard | [features/dashboard.md](features/dashboard.md#common-edits) |
| Change the workflow steps | [how-to.md → Workflow steps](how-to.md#change-the-workflow-steps) |
| Add a new kind of notification | [how-to.md → Notifications](how-to.md#add-a-notification-type) |
| Add or change an icon | [how-to.md → Icons](how-to.md#add-or-change-an-icon) |
| Run a database migration | [how-to.md → Migrations](how-to.md#run-a-database-migration) and [database.md](database.md#migrations) |
| Put PHP changes live | [deployment.md](deployment.md) |
| Release a new version of the Windows app | [ci-and-releases.md → Releasing](ci-and-releases.md#releasing-the-windows-app) |
| Roll back the CRM or the app | [deployment.md → Rollback](deployment.md#rollback) and [ci-and-releases.md → Roll back](ci-and-releases.md#7-roll-back) |
| Find out why a page shows a 500 error | [troubleshooting.md → 500 errors](troubleshooting.md#a-page-shows-a-500-error-or-a-blank-page) |
| Turn on desktop-only mode | [desktop-only.md → Turning it on](desktop-only.md#turning-it-on) |
| Put the CRM into maintenance mode | [features/settings.md → System tab](features/settings.md#system-tab) |
| Let staff export their own contacts | [features/settings.md → System tab](features/settings.md#system-tab) |
| Change the job boards or useful links | [how-to.md → Links](how-to.md#change-the-job-boards-or-useful-links) |
| Change the news sources | [features/news.md](features/news.md#common-edits) |
| Change the support categories, or task priorities | [how-to.md → Lists](how-to.md#change-support-categories-task-priorities-or-departments) |
| Run the tests | [setup-local.md → Tests](setup-local.md#running-the-tests) |
| Set up the CRM on my own PC | [setup-local.md](setup-local.md) |
| Open the developer debug window | [debug-window.md](debug-window.md#opening-it) |

## Keeping these docs right

- When you change behaviour, update the matching page in the same pull request.
- Point to code by file and by a string to search for (a function name, an array name), not by line number. Line numbers move.
- Never put passwords, keys, tokens or personal data in these docs.
- To check the links, run the small script in [how-to.md → Check the docs' links](how-to.md#check-the-docs-links).
