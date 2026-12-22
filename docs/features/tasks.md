# Tasks

`pages/tasks.php`: everyone's to-do list.

**Deploying:** needs `database/migrations/2026_12_24_tasks.sql` (creates `tasks`; safe to repeat). Until it runs, the Tasks page says it isn't set up yet and the dashboard and Calendar show no tasks.

If the database **already had an older `tasks` table** (columns like `task_title`, `task_description`), that migration skips it and the Tasks page used to fail with "Something went wrong on our side" and an empty *Assigned to* list. The page now says "The tasks table needs updating" (bosses also see the missing columns). Fix: run `database/migrations/2026_12_27_tasks_repair.sql` once. It renames the old table to `tasks_legacy_<date>` (nothing is deleted) and creates the new one. The check is `crm_tasks_ready()` in `includes/departments.php`, used by the Tasks page, `actions/process_tasks.php`, the dashboard, the Calendar and notifications. If tasks still fail to load, bosses see the database error under "Tasks couldn't be loaded".

## What users see

- Open tasks grouped by when they are due: **Overdue**, **Today**, **This week**, **Later**, **No due date**. Done tasks are on their own view, grouped by when they were completed.
- Views: **My tasks** and **Done** for everyone; bosses also have **All tasks** and can filter by assignee.
- Filters: priority, search; sort by due date, priority or newest.
- A task has a title (up to 200 characters), notes (up to 5,000), who it is for, an optional linked student, a due date, a priority (Low, Normal, High, Urgent) and a status (To do, In progress, Done).
- Links from other pages:
  - `tasks.php?new=1` opens the New task popup;
  - `tasks.php?contact_id=N` opens it with that student filled in;
  - `tasks.php?due=YYYY-MM-DD` opens it with that due date.
  These combine. The dashboard, Calendar ("add a task for this day") and the student page use them.

## Who can do what

All checked again on the server in `actions/process_tasks.php`; the role comes from the database.

| | Boss | Everyone else |
|---|---|---|
| See tasks | All | Only tasks assigned to them |
| Assign to | Any active user | Only themselves |
| Link a student | Any student | Only their own students (`contacts.assigned_user`); a student a boss already linked may stay |
| Edit, change status, delete | Any task | Their own tasks |

Someone else's task answers 403 "not found or not yours".

## Notifications

| Event | Who is told | Type |
|---|---|---|
| A task is given to someone, or reassigned | The new assignee (unless they did it) | `task_assigned` |
| A task someone gave you is completed | The person who created it | `task_completed` |
| Your task is due today / overdue (up to 30 days) | You, once per task and date | `task_due`, `task_overdue` |

The due/overdue reminders are made by the notifications sweep ([notifications.md](notifications.md#what-creates-a-notification)).

## Files

| File | Role |
|---|---|
| `pages/tasks.php` | Page, popup, list rendering (JavaScript in the page) |
| `actions/process_tasks.php` | JSON API: `list`, `create`, `update`, `status`, `delete`, `contacts_search` |
| `includes/tasks.php` | Whitelists, labels, validation, permission rules, due buckets, sorting, queries. Everything above the "Database helpers" line is pure and tested. |
| `assets/css/tasks.css` | Styles |
| `tests/tasks/tasks_test.php` | Tests |

## Common edits

| To change… | Edit in `includes/tasks.php` |
|---|---|
| Priorities or their order | `tasks_priorities()` and `tasks_priority_rank()` (the dashboard also orders by `FIELD(t.priority, 'urgent', 'high', 'normal', 'low')`) |
| Statuses | `tasks_statuses()`; `done` is special (sets `completed_at`) |
| Due groups | `tasks_buckets()`, `tasks_due_bucket()` |
| Sort options | `tasks_sorts()`, `tasks_sort()` |
| Title / notes limits | `TASKS_TITLE_MAX`, `TASKS_NOTES_MAX` |
| Who appears in "assign to" | `tasks_assignable_users()` (active users) |

Run `php tests/tasks/tasks_test.php` afterwards.
