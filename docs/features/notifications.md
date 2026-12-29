# Notifications

**Alerts** at the top of every page (it used to be a bell), the **Notifications** page (`pages/notifications.php`) and Windows pop-ups in the desktop app.

**Deploying:** run `database/migrations/2026_12_25_notifications.sql` on staging, then live. It creates the `notifications` and `notification_prefs` tables and is safe to run more than once. Until it runs, the bell says notifications aren't set up yet and everything else works as before.

## What users see

- **Alerts** is at the top of every page and shows the number of unread notifications. It opens the latest 8: click one to open it, or choose **Mark all read** or **View all**. It checks for new ones every minute while the page is open.
- **Notifications** in the sidebar opens the full list:
  - tabs: All, Unread, Students, Tasks, Support and Messages;
  - grouped into Today, Yesterday and Earlier;
  - mark read or remove each one, or clear everything already read.
- **Preferences:** each type can be switched off.
- **New notifications pop up** with Open student (or Open), Snooze 1 hour and Mark as read, styled like the dropdown. In the CRM page they appear top right while you're looking at it (in a browser too). In the Windows app, when the window isn't in front, they pop up in the corner of the screen instead, up to 5 a minute. Snoozed ones come back after an hour if still unread. Code: `announce()` and `popShow()` in `assets/js/notifications.js`, styles `.nb-pop` in `assets/css/notify-bell.css`. A tray icon shows a red dot for unread alerts and lists the latest five (see [desktop-app.md](../desktop-app.md#tray-icon-and-alert-pop-ups)). Older versions of the app show plain Windows notifications instead.

## What creates a notification

| When | Who is told |
|---|---|
| A task is given to someone, or reassigned | The person it is now assigned to |
| A task someone gave you is completed | The person who gave it |
| Your task is due today or overdue | You (once per task and date) |
| One of your students has a deadline in the next 7 days and isn't placed | Their advisor (once per student and deadline) |
| Your students have made no progress | You, as one summary a week |
| A student is marked as placed | Their advisor and the bosses, except the person who did it |
| A support ticket gets a reply | The other side (the ticket's owner, or the bosses) |
| A support ticket's status changes | The ticket's owner |
| Bosses only | One weekly team summary each for deadlines and stalled students |

- Nobody is told about their own actions.
- Time-based reminders are checked when the user opens the CRM, at most every 15 minutes. No cron job is needed.
- A removed reminder doesn't come back.
- Read notifications are deleted after 180 days.

## Types

Defined in `notify_types()` in `includes/notifications.php`. Each type belongs to a category, which decides the tab it appears under, and can be switched off by each user in Preferences.

| Type | Category (tab) | Label in Preferences |
|---|---|---|
| `student_deadline` | Students | Student deadlines |
| `student_placed` | Students | Students placed |
| `student_stalled` | Students | Students with no progress |
| `student_date` | Students | Date reminders (custom date fields, see [workflow-and-messages.md](workflow-and-messages.md)) |
| `task_assigned` | Tasks | Tasks given to me |
| `task_completed` | Tasks | Tasks I gave are done |
| `task_due` | Tasks | Tasks due today |
| `task_overdue` | Tasks | Overdue tasks |
| `support_reply` | Support | Support replies |
| `support_status` | Support | Support ticket updates |
| `badge_earned` | System (shown under All) | Badges earned (only when Targets & badges is on, see [badges.md](badges.md)) |
| `message` | Messages | Team messages (reserved, "coming in 2027"; never produced) |
| `system` | System (no tab of its own; shown under All) | CRM updates (nothing produces it yet) |

## Where each notification is made

| Type | Made in |
|---|---|
| `task_assigned`, `task_completed` | `tasks_notify()` in `actions/process_tasks.php` |
| `support_reply`, `support_status` | `support_notify()` in `actions/process_support.php` |
| `student_placed` | `notify_student_placed()` in `includes/notifications.php`, called from `actions/update_contact_field.php` |
| `student_deadline`, `student_stalled`, `student_date`, `task_due`, `task_overdue` | `notify_sweep()` in `includes/notifications.php`, run by `actions/process_notifications.php` when the bell first loads, at most every 15 minutes per user (`NOTIFY_SWEEP_EVERY`) |

Settings (constants at the top of `includes/notifications.php`): bell size 8 (`NOTIFY_BELL_SIZE`), page size 30, deadline window 7 days (`NOTIFY_DEADLINE_DAYS`), overdue reminders for 30 days (`NOTIFY_OVERDUE_DAYS`), dismissed reminders kept 45 days, read notifications deleted after 180 days (`NOTIFY_KEEP_DAYS`).

To add a new type, see [how-to.md](../how-to.md#add-a-notification-type).

## Messaging (2027)

Team messaging isn't built yet. The Messages tab shows a "coming in 2027" card. The `message` type is already reserved, so messaging can create notifications without changing the bell or the page.

## For developers

- **Creating notifications:** `includes/notifications.php` provides `notify()`, `notify_many()` and `notify_bosses()`. `notify()` never throws and does nothing if the table is missing, so it's safe to call from any action.
- **API:** `actions/process_notifications.php` is a JSON POST endpoint, checked with CSRF. Users can only read or change their own notifications.
- **Front end:** `assets/js/notifications.js` (the bell, polling and the desktop pop-ups), `assets/css/notify-bell.css` and `assets/css/notifications.css`.
- **Tests:** `php tests/notifications/notifications_test.php`, which also runs in CI.
- **Windows pop-ups:** `assets/js/notifications.js` calls `window.itolDesktop.notify(title, body, url)` when the page is inside the Windows app. The app checks each one in `desktop/notify.js` (link must stay on the CRM, at most 5 a minute) and shows it; clicking opens the link in the app. See [desktop-app.md](../desktop-app.md#the-crm-bridge-windowitoldesktop).
- **Files:** `pages/notifications.php` (page, preferences), `actions/process_notifications.php` (API), `includes/notifications.php` (everything else, including `crm_notification_bell()`).

## Who sees what

Everyone sees and changes only their own notifications; every query is limited to the signed-in username, and ids that aren't theirs answer 403. Bosses also get the weekly team summaries.
