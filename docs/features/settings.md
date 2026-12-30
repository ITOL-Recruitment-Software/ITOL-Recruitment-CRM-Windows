# Settings

`pages/settings.php`: bosses only. Everyone else gets a 403 "Boss access only" page, and the Settings item isn't in their sidebar. The role is read from the database.

**Deploying:** the Department column, the Security tab's change history and the audit log need `database/migrations/2026_12_22_departments_support_audit.sql`. Until it runs, the Department column and filters are hidden and nothing is written to the audit log; everything else works.

All changes are normal form posts with a CSRF token. Each one saves, shows a message and redirects, so refreshing doesn't repeat it.

## Users tab

`settings.php?tab=users`

- List of users with role, department, status and last activity. Filter by role, department and status (active/inactive), or search by name or email (`role`, `dept`, `status`, `q` in the query string).
- **Add user:** username (3–50 characters), email, password (8+ characters), role, department. Username and email must be unique. The new user can sign in straight away.
- **Edit:** email, role, department and an optional new password.
- **Deactivate / activate:** an inactive user can't sign in.
- **Delete:** removes the account. Their students stay assigned to their username until you reassign them (Edit Contact).
- **Safeguards:** you can't remove your own boss role, deactivate yourself or delete yourself, and the last active boss can't be demoted, deactivated or deleted.
- Roles offered: **Staff**, **Manager**, **Boss** (`$roles` in the page). The **developer** role isn't offered: give it in the database ([how-to.md](../how-to.md#give-someone-the-developer-role)). Editing a developer in Settings asks you to choose one of the three roles, which would remove the developer role.

### Departments

Management, Recruitment, Mentor or Developer (`crm_departments()` in `includes/departments.php`). Shown as coloured pills and avatars, with a count per department. Used by the Users filter and the Reports department filter.

## Lists & tags tab

`settings.php?tab=lists`: courses, packages and companies offered in the CRM (with course colours), tags for students, note types, and which details are required to save a student or before marking them Placed. See [lists-and-tags.md](lists-and-tags.md).

## Workflow & messages tab

`settings.php?tab=workflow`: the workflow steps on the student page (add, hide, reorder, limit to courses) and message templates with fill-ins. See [workflow-and-messages.md](workflow-and-messages.md).

## Dashboard tab

`settings.php?tab=dashboard`: which Dashboard blocks each role sees and in what order, and custom cards that count students by a custom field (such as "Visa expiring this month"). See [dashboard-cards.md](dashboard-cards.md).

## Targets & badges tab

`settings.php?tab=badges`: turn streaks and badges on or off, whether staff see each other's badges, whether short notes count, which badges are awarded, and each advisor's monthly placement target. Off by default. See [badges.md](badges.md).

## Custom fields tab

`settings.php?tab=fields`: add, edit, reorder and hide the extra fields shown on every student. A date field can have a reminder N days before. See [custom-fields.md](custom-fields.md).

## System tab

`settings.php?tab=system`

Switches saved in `config/data/settings.local.json` (`includes/app_settings.php`). That file is only on the server (it's in `.gitignore`), so deploying never resets them:

| Switch | Key | Default | Effect |
|---|---|---|---|
| **Maintenance mode** | `maintenance_mode` | off | Everyone except bosses gets a 503 "The CRM is closed for maintenance" page on every CRM page (`crm_enforce_maintenance()`, run by `includes/ui.php`). Sign-in and sign-out stay open so a boss can still sign in. JSON actions that don't load `includes/ui.php` aren't blocked. |
| **Allow staff exports** | `allow_staff_exports` | off | Non-bosses can export their own contacts and reports (`crm_can_export()`). Bosses can always export everything. |
| **Show who is online** | `show_online_status` | on | Shows or hides "Staff Online Now" on the dashboard and in Settings |
| **Festive themes** | `festive_theme` | on | Christmas (1–27 Dec), New Year (28 Dec – 3 Jan) and Valentine's (7–14 Feb) looks for everyone. Off: nothing festive loads. See [festive-themes.md](festive-themes.md) |
| **Ivy** | `ivy_enabled` | off | Ivy on the dashboard and student pages. Learns only from this database, never connects to the internet. **What Ivy has learned** and **Relearn now** show under it. See [ivy.md](ivy.md) |

If the server can't write to `config/data/`, saving says "Could not save: the server can't write to config/data/". Fix the folder permissions ([deployment.md](../deployment.md#folder-permissions)).

The defaults are in `crm_settings_defaults()`. The old `config/data/settings.json` is still in the repository: the first time the new code runs on a server without `settings.local.json`, it copies `settings.json` to `settings.local.json` and never reads `settings.json` again. So a `git pull` or an upload of the whole `config/` folder no longer resets the switches. `config/data/.htaccess` stops browsers from opening either file.

## Security tab

`settings.php?tab=security`

- **Audit log** switch (`audit_log_enabled`, default on): records user changes and settings changes in `audit_log`. Turning the switch itself on or off is always recorded.
- **Recent sign-ins:** the last 15 rows of `login_logs` (success, failed, inactive, locked out).
- **Recent changes:** the last 20 rows of `audit_log` (`user.create`, `user.update`, `user.activate`, `user.deactivate`, `user.delete`, `settings.update`).

## Files

| File | Role |
|---|---|
| `pages/settings.php` | Page and all POST handlers (`create_user`, `update_user`, `toggle_active`, `delete_user`, `save_settings`) |
| `includes/app_settings.php` | Switch defaults, reading and saving, `crm_can_export()`, maintenance mode |
| `includes/departments.php` | Department list, column/table checks |
| `config/data/settings.local.json` | Saved switches (server only, not in git) |
| `config/data/settings.json` | Old file, read once to move the live values over |
| `assets/css/settings.css` | Styles |

## Common edits

| To change… | Edit |
|---|---|
| Add a new CRM-wide switch | Add it with its default to `crm_settings_defaults()`, add a `settings_switch(...)` call in the System or Security tab, add its key to the `$keys` list in the `save_settings` handler, and read it anywhere with `crm_setting('your_key')` |
| Departments | `crm_departments()`; then check the department colours in `assets/css/settings.css` |
| Roles offered | `$roles` in `pages/settings.php`. Remember that most pages only know `boss` and "not boss". |
| Password rules | The `strlen(...) < 8` checks in `create_user` and `update_user` (and in `actions/update_profile.php` for My Profile) |

## Known limits and notes

- The old fake switches (email/SMS notifications, 2FA, auto-assign and others) were removed in December 2026 because nothing used them.
- Deleting a user doesn't reassign their students or tasks.
