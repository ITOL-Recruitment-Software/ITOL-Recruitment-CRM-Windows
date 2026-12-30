# How to: common small changes

Each recipe gives the files to edit and what to search for in them. After any change: run `php -l` on the PHP files you touched, run the tests for that area ([setup-local.md](setup-local.md#running-the-tests)), try it locally as a boss and as a staff member, then open a pull request and deploy ([deployment.md](deployment.md)).

## Add or rename a course or package

Courses and packages are fixed lists in the page code, not database tables.

1. `pages/contacts.php`: search for `$courses  = [` and `$packages = [`. Add or rename the value.
2. `pages/editContact.php`: the same two arrays (the course list there starts with `'None'`). Keep both files identical.
3. Row colour (optional): in `pages/contacts.php`, add the course to the `$map` in `getCourseColorClass()` and a matching `.course-…{background-color:…}` rule in the `<style>` block near it.
4. If the course is a tech course for the GitHub students tab, add it in `includes/github.php` (`github_course_labels()`, `github_course_db_values()`, `github_course_code()`).
5. **Renaming** an existing course: the old name is stored on every student's record. Update them too, after a backup:
   ```sql
   UPDATE contacts SET course = 'New name' WHERE course = 'Old name';
   ```
   Reports and the dashboard group by the stored text, so skipping this splits the numbers.

## Add a staff user or reset a password

As a boss: **Settings → Users → Add user** (username, email, password of 8+ characters, role, department). To reset a password: **Edit** on their row, type a new password, save. Tell them through a safe channel and ask them to change it in **My Profile**.

To move a leaver's students to someone else, change **Assigned User** on each student (Edit Contact), or after a backup:

```sql
UPDATE contacts SET assigned_user = 'newadvisor' WHERE assigned_user = 'leaver';
UPDATE tasks SET assigned_to = 'newadvisor' WHERE assigned_to = 'leaver' AND status <> 'done';
```

## Give someone the developer role

Settings only offers Staff, Manager and Boss. In phpMyAdmin (or MySQL):

```sql
UPDATE users SET role = 'developer' WHERE username = 'their.username';
```

They must sign out and in again. Don't edit a developer's row in Settings afterwards: saving would require choosing one of the three roles.

## Add a page to the sidebar

1. Create `pages/your_page.php` by copying a simple, current page such as `pages/news.php` (it has the session check, timeout, rate limit, config, `includes/ui.php`, the top bar, `render_profile_modal()` and `crm_sidebar()`).
2. In `includes/nav.php`, add a line to `crm_nav_items()`: `['your_page.php', 'bi-ICON', 'Label', false]`. The last value `true` makes it bosses-only in the menu. **The page must check the role itself too**, for example `if ($role !== 'boss') abort(403);`.
3. If the page belongs under another menu item (like the student page under Contacts), add it to `$sections` in `crm_nav_active()`.
4. Pick an icon that already exists in `tools/icons/map.json`, or add one (below).
5. Put its styles in `assets/css/your_page.css`, with dark-mode rules at the end under `[data-theme="dark"]`, and link it with `crm_asset_url('css/your_page.css')`.

## Change the workflow steps

**Add, hide, reorder or limit a step to some courses:** Settings → Workflow & messages, no code needed. Students keep their progress. See [features/workflow-and-messages.md](features/workflow-and-messages.md).

To change the usual ten steps in code (used until the boss changes them in Settings, and by Reports and the dashboard), they are written in three places, and existing students already have rows with the old names.

1. `includes/workflow_steps.php`: `CRM_DEFAULT_WORKFLOW_STEPS`. Used by the student page while nothing is stored in Settings.
2. `includes/reports_data.php`: `rp_stages()`. Reports' pipeline and "stage".
3. `pages/Boss_dashboard.php`: the `ORDER BY FIELD(w.step_name, …)` list in the workflow completion query.
4. Existing data:
   - **Rename** a step: `UPDATE workflow SET step_name = 'New' WHERE step_name = 'Old';`
   - **Add** a step: existing students won't get it automatically (rows are only created when a student has none). Insert it for them:
     ```sql
     INSERT INTO workflow (contact_id, step_name, status)
     SELECT c.id, 'New step', 'incomplete' FROM contacts c
     WHERE EXISTS (SELECT 1 FROM workflow w WHERE w.contact_id = c.id)
       AND NOT EXISTS (SELECT 1 FROM workflow w WHERE w.contact_id = c.id AND w.step_name = 'New step');
     ```
   - **Remove** a step: delete its rows, or leave them (they would still count in the dashboard's percentages).
5. Run `php tests/reports/reports_test.php`.

## Add a notification type

1. `includes/notifications.php`, `notify_types()`: add `'your_type' => ['label' => …, 'icon' => 'bi-…', 'category' => 'students'|'tasks'|'support'|'messages'|'system', 'description' => …, 'available' => true]`. The category decides the tab. Users can switch it off in Preferences automatically.
2. Where the event happens (usually an action in `actions/`), require `includes/notifications.php` and call:
   ```php
   notify($conn, $recipientUsername, 'your_type', 'Short title', 'Optional body',
          'contact_preview.php?id=' . $contactId, $contactId, $actorUsername);
   ```
   Use `notify_many()` for several people and `notify_bosses($conn)` to get the bosses' usernames. `notify()` never throws, does nothing if the table is missing, skips the person who caused it, and respects preferences. The URL is relative to `pages/`.
3. For a reminder that must only be sent once, pass a `dedupe_key` (last argument), for example `'mytype:' . $id . ':' . $date`.
4. For a time-based reminder, add it to `notify_sweep()`.
5. Add a test to `tests/notifications/notifications_test.php` if you added pure logic, and list the type in [features/notifications.md](features/notifications.md#types).

The column `type` is `VARCHAR(30)`, so keep type names short. No migration is needed.

## Add or change an icon

Icons are written as `<i class="bi bi-NAME" aria-hidden="true"></i>` and drawn from local Lucide SVGs. Only use them in the navigation and on icon-only buttons (with an `aria-label`); see [architecture.md → Icons](architecture.md#icons).

1. Find a Lucide icon at lucide.dev.
2. Add `"NAME": "lucide-name"` to `tools/icons/map.json` (`NAME` is what you'll use after `bi-`; add `:fill` after the Lucide name for a solid shape). To use your own SVG, put it in `tools/icons/extra/NAME.svg`.
3. Rebuild:
   ```bash
   npm i --no-save lucide-static@1.94.0
   node tools/icons/build.js
   ```
4. Commit `tools/icons/map.json` and the regenerated `assets/css/icons.css` (never edit that file by hand).

To remove an icon from the set, delete its line from `map.json` and rebuild; first search the code for `bi-NAME` to be sure nothing uses it. Use icons sparingly: on navigation, status and buttons without text, not beside every label.

## Run a database migration

1. Back up the database (cPanel → Backup, or phpMyAdmin → Export).
2. Run on staging first, then live, either:
   - `mysql -u <user> -p <database> < database/migrations/<file>.sql`, or
   - phpMyAdmin → select the CRM database → **SQL** tab → paste the file's contents → **Go**.
3. Run the files in date order. Each one is safe to run again.
4. Check the page that needed it no longer says "not set up yet".

See [database.md → Migrations](database.md#migrations) for what each one does.

## Change the job boards or useful links

- Dashboard job boards: `$job_sites` in `pages/Boss_dashboard.php`. Each entry: `[url, short label, colour, monogram letters, full name]`.
- News page useful links: `$usefulLinks` in `pages/news.php`. Each entry: `[url, icon, label, description]`.

## Change support categories, task priorities or departments

| List | Function | File |
|---|---|---|
| Support categories / priorities / statuses | `support_categories()`, `support_priorities()`, `support_statuses()` | `includes/support.php` |
| Task priorities / statuses | `tasks_priorities()`, `tasks_priority_rank()`, `tasks_statuses()` | `includes/tasks.php` |
| Departments | `crm_departments()` | `includes/departments.php` |
| Calendar event types | `cal_event_types()` | `includes/calendar.php` |

The keys (left side) are stored in the database; change only the labels (right side) for existing items, or update the stored data too. Run the matching test in `tests/`.

## Turn a CRM-wide switch on or off

Settings → System (maintenance mode, staff exports, who's online) or Security (audit log). Without access to Settings, edit `config/data/settings.local.json` on the server. See [features/settings.md](features/settings.md).

## Change the session timeout or sign-in lockout

- Timeout: `$timeout = 7200;` (seconds) near the top of each page in `pages/`. It is repeated in every page; change them all.
- Lockout: `$max_failed_attempts` and `$lockout_minutes` in `pages/Login.php`.

## Release the Windows app

Follow [ci-and-releases.md → Releasing](ci-and-releases.md#releasing-the-windows-app): bump the version in a pull request with release notes, tag `vX.Y.Z`, test the draft installer, publish.

## Check the docs' links

From the repository root:

```bash
python3 - <<'EOF'
import os, re, pathlib
bad = 0
for md in pathlib.Path('docs').rglob('*.md'):
    for target in re.findall(r'\]\(([^)#\s]+\.md)(?:#[^)]*)?\)', md.read_text()):
        if not target.startswith('http') and not (md.parent / target).resolve().exists():
            print(f'{md}: broken link {target}'); bad += 1
for root, _, files in os.walk('.'):
    if any(p in root for p in ('node_modules', 'vendor', '.git')): continue
    for f in files:
        p = os.path.join(root, f)
        try: text = open(p, encoding='utf-8').read()
        except Exception: continue
        for ref in set(re.findall(r'docs/[A-Za-z0-9_./-]+\.md', text)):
            if not os.path.exists(ref):
                print(f'{p}: mentions missing {ref}'); bad += 1
print('OK' if bad == 0 else f'{bad} problem(s)')
EOF
```
