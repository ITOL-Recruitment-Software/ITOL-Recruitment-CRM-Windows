# Support tickets

`pages/support.php`, opened from **Contact Support** at the bottom of the sidebar.

**Deploying:** needs `database/migrations/2026_12_22_departments_support_audit.sql`. If the database already had a `support_tickets` table from the old Contact Support form, also run `2026_12_23_upgrade_old_support_tickets.sql` (it adds the missing columns and keeps old tickets). Both are safe to run everywhere. Until then the page says "Support tickets aren't set up yet".

## What users see

**Everyone except bosses:**

- **New ticket:** subject (3–150 characters), category, priority, message (10–5,000 characters). The page they came from is saved with it.
- **My tickets:** their own tickets with status, and the conversation. They can reply. Replying to a resolved or closed ticket reopens it.

**Bosses:**

- An **inbox** of every ticket, filtered by status (active, all, open, in progress, resolved, closed), category and search.
- Open a ticket to read it, reply, and set its status.

| Lists | Values |
|---|---|
| Categories | Technical issue, Account or login, Something isn't working, Contacts or data, Feature request, Other |
| Priorities | Low, Normal, High, Urgent |
| Statuses | Open, In progress, Resolved, Closed |

Notifications: a reply notifies the other side (the ticket owner, or all bosses when the owner replied), and a status change notifies the owner ([notifications.md](notifications.md)).

## Who can do what

Checked on the server in `actions/process_support.php`, with the role read from the database:

- A boss sees every ticket, can reply to any ticket and change its status.
- Everyone else sees and replies to their own tickets only, and can't change the status.
- Someone else's ticket answers 403 "not found or not yours".

## Files

| File | Role |
|---|---|
| `pages/support.php` | Page (staff and boss views) |
| `actions/process_support.php` | JSON API: `create`, `list`, `get`, `reply`, `status` |
| `includes/support.php` | Lists, labels, limits (`SUPPORT_*`), validation, permissions, queries |
| `assets/css/support.css` | Styles |
| `tests/support/support_test.php` | Tests |
| `process/process_support.php` | The old form handler; unused |

## Common edits

| To change… | Edit in `includes/support.php` |
|---|---|
| Categories | `support_categories()` (keys are stored in the database; keep old keys if tickets use them) |
| Priorities, statuses | `support_priorities()`, `support_statuses()` |
| Length limits | `SUPPORT_SUBJECT_MIN/MAX`, `SUPPORT_MESSAGE_MIN/MAX`, `SUPPORT_REPLY_MAX` |
| Reopen rule | `support_status_after_reply()` |

If the page says "Something went wrong on our side", see [troubleshooting.md](../troubleshooting.md#support-says-something-went-wrong-on-our-side).
