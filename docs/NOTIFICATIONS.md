# Notifications

**Deploying:** run `database/migrations/2026_12_25_notifications.sql` on staging, then live. It creates the `notifications` and `notification_prefs` tables and is safe to run more than once. Until it runs, the bell says notifications aren't set up yet and everything else works as before.

## What users see

- **The bell** is at the top of every page and shows the number of unread notifications. It opens the latest 8: click one to open it, or choose **Mark all read** or **View all**. It checks for new ones every minute while the page is open.
- **Notifications** in the sidebar opens the full list:
  - tabs: All, Unread, Students, Tasks, Support and Messages;
  - grouped into Today, Yesterday and Earlier;
  - mark read or remove each one, or clear everything already read.
- **Preferences:** each type can be switched off.
- **In the Windows app,** new notifications also pop up as Windows notifications, up to 5 a minute. Clicking one opens the right page in the app.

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

## Messaging (2027)

Team messaging isn't built yet. The Messages tab shows a "coming in 2027" card. The `message` type is already reserved, so messaging can create notifications without changing the bell or the page.

## For developers

- **Creating notifications:** `includes/notifications.php` provides `notify()`, `notify_many()` and `notify_bosses()`. `notify()` never throws and does nothing if the table is missing, so it's safe to call from any action.
- **API:** `actions/process_notifications.php` is a JSON POST endpoint, checked with CSRF. Users can only read or change their own notifications.
- **Front end:** `assets/js/notifications.js` (the bell, polling and the desktop pop-ups), `assets/css/notify-bell.css` and `assets/css/notifications.css`.
- **Tests:** `php tests/notifications/notifications_test.php`, which also runs in CI.
