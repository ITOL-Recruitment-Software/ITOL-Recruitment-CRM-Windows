# Support tickets

`pages/support.php`, opened from **Contact Support** at the bottom of the sidebar.

**Deploying:** needs `database/migrations/2026_12_22_departments_support_audit.sql` (and, for screen recordings, `2027_01_06_support_attachments.sql`, which the CRM also runs itself when the first recording arrives). If the database already had a `support_tickets` table from the old Contact Support form, also run `2026_12_23_upgrade_old_support_tickets.sql` (it adds the missing columns and keeps old tickets). Both are safe to run everywhere. Until then the page says "Support tickets aren't set up yet".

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

**Screen recordings (Windows app):** in the app, **Help → Record a problem** records the CRM window (up to 2 minutes, no sound), lets them watch it back and say what went wrong, then sends it as a new ticket (category "Something isn't working", with the page they were on). The recording and, if they leave it ticked, the app's recent log (personal details hidden) are attached. In the ticket, the recording plays in place and the log opens as text. Nothing is sent until they press **Send to support**. See [desktop-app.md](../desktop-app.md#record-a-problem).

Notifications: a reply notifies the other side (the ticket owner, or all bosses when the owner replied), and a status change notifies the owner ([notifications.md](notifications.md)).

## Who can do what

Checked on the server in `actions/process_support.php`, with the role read from the database:

- A boss sees every ticket, can reply to any ticket and change its status.
- Everyone else sees and replies to their own tickets only, and can't change the status.
- Someone else's ticket answers 403 "not found or not yours".
- Recordings: only the ticket's owner or a boss can attach to a ticket or watch its recordings; only the person who started an upload can add to it. Files must really be WebM / MP4 video (or UTF-8 text for the log), at most 60 MB (512 KB for a log). They are stored with random names in `actions/uploads/support/`, which is never served directly (`actions/uploads/.htaccess`), and are only sent by `actions/support_attachment.php`.

## Files

| File | Role |
|---|---|
| `pages/support.php` | Page (staff and boss views) |
| `actions/process_support.php` | JSON API: `create`, `list`, `get`, `reply`, `status`, and `attach_start` / `attach_chunk` / `attach_finish` (recordings, sent in pieces of up to 2 MB so the server's upload limit doesn't matter) |
| `includes/support_attachments.php` | Recordings: limits (`SA_*`), checks, storage, the `support_attachments` table |
| `actions/support_attachment.php` | Plays or downloads a recording (owner and bosses; supports seeking) |
| `actions/support_token.php` | The form token for the Windows app's recorder |
| `includes/support.php` | Lists, labels, limits (`SUPPORT_*`), validation, permissions, queries |
| `assets/css/support.css` | Styles |
| `tests/support/support_test.php`, `tests/support-attachments/support_attachments_test.php` | Tests |
| `process/process_support.php` | The old form handler; unused |

## Common edits

| To change… | Edit in `includes/support.php` |
|---|---|
| Categories | `support_categories()` (keys are stored in the database; keep old keys if tickets use them) |
| Priorities, statuses | `support_priorities()`, `support_statuses()` |
| Length limits | `SUPPORT_SUBJECT_MIN/MAX`, `SUPPORT_MESSAGE_MIN/MAX`, `SUPPORT_REPLY_MAX` |
| Recording size limit | `SA_MAX_BYTES` in `includes/support_attachments.php` and `MAX_VIDEO_BYTES` in `desktop/recorder/recorder.js` |
| Reopen rule | `support_status_after_reply()` |

If the page says "Something went wrong on our side", see [troubleshooting.md](../troubleshooting.md#support-says-something-went-wrong-on-our-side).
