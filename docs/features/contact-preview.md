# Student page (contact preview)

One student's page: `pages/contact_preview.php?id=<contact id>`. Opened from Contacts, the dashboard, the Calendar, Tasks and notifications.

## What users see

### Top bar

- Name, and badges for package, advisor, guarantee status, deadline and "Placed".
- **Status switches:** Active, Opted Out, Placed, Defaulter, No Contact. Each saves straight away through `actions/update_contact_field.php` (`action: toggle_status`).
- Buttons: **Notes** (add a note), **Back** (Contacts), **ATS check** (opens the ATS with this student selected), **Edit** (bosses only, opens [Edit Contact](edit-contact.md)).

### Badges

| Badge | Rule (in the PHP at the top of the page) |
|---|---|
| Deadline | From `end_date`: "N days overdue" (red), "Due today", "N days left" (amber up to 30 days, green after), or "No deadline" |
| Guarantee | Only for guaranteed students, counted from `start_date`: "N months remaining" for the first 12 months, then "Eligible for refund" or "Refund given"; "Placed – No refund" once placed; "Guaranteed" if there's no start date. Others: "Not guaranteed". |

### Cards

| Card | Shows | Changes through |
|---|---|---|
| **Contact Information** | Email, phone, company, address and social icons (LinkedIn, GitHub, portfolio). The social links popup edits them. | `actions/update_socials.php` (must be valid URLs or blank) |
| **Dates, Package & Guarantee** | Enrolled, start and deadline dates, package, course, guarantee | Edit Contact |
| **No-Guarantee Details** | For students without a guarantee: exam passed date, time taken, payment missed, failed exam, other reason ([contacts.md](contacts.md#no-guarantee-tracking)) | Edit Contact (bosses see an Edit button on the card) |
| **Placement Details** | Placement date with **Change date** (or **Add date** if missing), placed company and job title | `actions/update_contact_field.php` (`action: update_placement`) |
| **Workflow Progress** | The workflow steps for the student's course (the usual ten unless changed in Settings → Workflow & messages), each ticked or not | `actions/update_workflow.php` |
| **Activity Timeline** | Notes, calls, emails and job links, newest first | |
| **Notices Sent** | 1st, 2nd and 3rd notice tick boxes | `actions/update_notices.php` |
| **Uploaded Files** | Files with open/download and delete; **Upload** popup with a **This is a CV** tick box; a "CV v2" label or **Mark as CV** button | `actions/add_file.php`, `actions/download_file.php`, `actions/delete_file.php` |
| **Recent Notes** | Notes with Edit and Delete (taller box, scrolls) | `actions/update_note.php`, `actions/delete_note.php` |
| **Calls**, **Emails**, **Job Links** | History from the `calls`, `emails` and `links` tables (read-only: nothing in the CRM adds to them) | |
| **Tags** | Chips under the badges; **Tags** opens a popup to tick them (boss, managers, developers; staff on their own students). See [lists-and-tags.md](lists-and-tags.md#tags) | `actions/contact_tags.php` |
| **More details** | Custom fields set up in Settings, each with when and by whom it was last changed; see [custom-fields.md](custom-fields.md) | `actions/custom_fields.php`, edited in place |
| **CV versions** | Every CV, newest first, with the current one, best ATS score, ATS check, Make current, Remove and Compare; see [cv-versions.md](cv-versions.md) | `actions/cv_versions.php`, `pages/cv_compare.php` |
| **GitHub** | Profile link, contribution grid, streaks, languages and recent repositories for students with a GitHub link, or an Add GitHub link prompt for tech students; see [github.md](github.md) | `actions/github_profile.php` (read only) |

### Marking a student as placed

Switching **Placed** on opens a popup asking for the placement date (default today). Nothing is saved until the user confirms. The date must be a full date between 2000-01-01 and one year from today. The server then sets `placed_transitioned = 'Placed'` and `placement_date` (the chosen date, else the one already saved, else today), and sends a `student_placed` notification to the advisor (if someone else did it) and the bosses.

Switching Placed off sets `placed_transitioned = 'Pending'` and **keeps** the date, so switching it on again restores it.

Before December 2026 the page saved "Placed" without a date (the date box was hidden and called code that didn't exist, and the CSRF check on `actions/update_contact_field.php` was switched off; both were fixed), so older placed students may have none. Find them with Contacts → Placement → **Placed – no date**, or the dashboard's "placed with no date" link.

### Files

- Allowed types: pdf, jpg, jpeg, png, gif, bmp, tif, tiff, doc, docx, xls, xlsx, ppt, pptx, odt, ods, odp, rtf, txt, csv, json, mdb, accdb, zip, rar (`$allowedTypes` in `actions/add_file.php`). HTML, HTM and XML were removed because they could run scripts.
- Up to 500 MB, subject to PHP's own upload limits.
- Saved as `actions/uploads/contact_<id>/<timestamp>_<clean name>`.
- `actions/download_file.php` serves them to signed-in users only. PDFs, images and text open in the browser (`CRM_UPLOAD_INLINE_TYPES` in `includes/uploads.php`); everything else downloads.
- Deleting a file removes the database row and the file on disk.

### Notes

Notes are plain text up to 5,000 characters. `created_by` is the signed-in user.

**Edit** on a note opens the note box filled in. You can change the type, title and text. The note keeps its original date and author. The same people who can delete a note can edit it: staff for students assigned to them, everyone else for any student. `actions/update_note.php` edits when it is sent a `note_id`, and only if the note belongs to that student.

## Who can use it

- **Opening the page:** any signed-in user, for any student, if they have the link (the lists only show staff their own students). This is an open decision from the debug review.
- **Changing things** (switches, placement date, workflow, notes, files, socials, notices): staff only for students assigned to them; managers, developers and bosses for any student. These actions read the role from the **session**, set at sign-in.
- **Downloading files:** any signed-in user (`actions/download_file.php` has no ownership check, matching the page).
- **Edit button:** bosses.

## Things the page changes just by being opened

- If the student has no workflow rows yet, it creates their steps (all incomplete).
- **Message** (when there are message templates for the student's course) opens them filled in for the student, to copy or open in email. See [workflow-and-messages.md](workflow-and-messages.md).
- If today is exactly the student's `end_date`, it sets `deadline_reached = 1, active = 0`.
- If the student is placed, opted out, a defaulter or No Contact, it sets `active = 0`.

## Files

| File | Role |
|---|---|
| `pages/contact_preview.php` | Page, queries at the top, modals (`placementModal`, `socialModal`, `noteModal`, `fileModal`) and scripts at the bottom |
| `assets/css/contact.css` | Styles |
| `actions/update_contact_field.php` | `toggle_status` (whitelist: active, opted_out, placed_transitioned, defaulter, NoContact), `update_field` (job_title, address, phone, email, company, course), `update_placement`. Takes a JSON body. |
| `actions/update_workflow.php` | Step status `complete` / `incomplete` |
| `actions/update_note.php`, `actions/delete_note.php` | Notes |
| `actions/add_file.php`, `actions/delete_file.php`, `actions/download_file.php`, `includes/uploads.php` | Files |
| `actions/update_socials.php` | Social links |
| `actions/update_notices.php` | Notices (whitelist: first_notice, second_notice, third_notice) |
| `includes/notifications.php` | `notify_student_placed()` |
| `includes/no_guarantee.php` | No-guarantee card values |

## Common edits

| To change… | Edit |
|---|---|
| The workflow steps | Settings → Workflow & messages. See [how-to.md](../how-to.md#change-the-workflow-steps) |
| Allowed upload types or size | `$allowedTypes` and `$maxSize` in `actions/add_file.php` |
| Which files open in the browser | `CRM_UPLOAD_INLINE_TYPES` in `includes/uploads.php` (keep HTML and SVG out) |
| The deadline badge thresholds | The `Deadline helpers` block (`$diff <= 30`) |
| The guarantee period (12 months) | The `Guarantee eligibility` block (`$months >= 12`) |
| Placement date limits | `placement_date_or_error()` in `actions/update_contact_field.php` |

## Known limits and notes

- The social icons use Font Awesome from a CDN, while the rest of the CRM uses the local icon set.
- New notes don't set `notes.date` (see [database.md](../database.md#notes-files-calls-emails-links)); check that the live column has a default, or the timeline can't sort them.
- `actions/update_workflow.php` doesn't set `workflow.updated_at`, which Reports' "stuck" list relies on.
- `placed_company` and `placed_job_title` are shown but no current form edits them.
