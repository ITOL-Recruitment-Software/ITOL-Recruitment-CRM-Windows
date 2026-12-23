# Contacts

The list of students (`pages/contacts.php`). Clicking a row opens the student's page ([contact-preview.md](contact-preview.md)).

## What users see

### Tabs

| Tab | Lists | Sorted by |
|---|---|---|
| **All Contacts** (`?tab=contacts`, default) | Every student in the user's scope | Start date, newest first |
| **Guarantee Students** (`?tab=guarantee`) | Students with `guaranteed = 1`, with Guarantee Status ("N months remaining", "Eligible for refund"…) and Refund Given. Bosses can change Refund Given from a drop-down. | Start date, oldest first |
| **No-Guarantee Students** (`?tab=no_guarantee`) | Students with `guaranteed = 0`, with Enrolled, Exam Passed, Time Taken, Payment Missed, Failed Exam, Other Reason. See [No-guarantee tracking](#no-guarantee-tracking). | Enrolled date, newest first |
| **GitHub students** (`?tab=github`) | Students on Data Analysis, Coding and AI Engineering, shown as cards with their GitHub activity and languages; see [github.md](github.md) | Name |

Each tab shows a count. Rows are coloured by course (`getCourseColorClass()`).

### Search and filters

- **Search** matches profile ID, name, surname, email and phone.
- **Course** drop-down next to the search box.
- **Filters** button (bosses and staff only, see Notes) opens the advanced panel:

| Filter | Query string | Tabs |
|---|---|---|
| Assigned user | `assigned_user` | All three; **bosses only** |
| Status: active, inactive, opted out, defaulter, no contact | `status_filter` | All Contacts |
| Placement: placed, placed with no date, not placed | `placed_filter` (`placed`, `placed_no_date`, `not_placed`) | All three |
| Package | `package_filter` | All three |
| Start date from / to | `date_from`, `date_to` | All Contacts, Guarantee (start date); No-Guarantee (enrolled date) |
| Refund given | `refund_filter` (`yes`, `no`) | Guarantee |
| Course completed, payment missed, failed exam | `ng_completed`, `ng_payment_missed`, `ng_failed_exam` (`yes`, `no`) | No-Guarantee |
| Custom field and value ([custom-fields.md](custom-fields.md#contacts-filter-and-export)) | `cf_field`, `cf_value` | All Contacts |
| Tag ([lists-and-tags.md](lists-and-tags.md#tags)) | `tag_filter` | All Contacts |

Active filters appear as chips that can be removed one by one. Links from other pages use these parameters, e.g. the dashboard's `contacts.php?placed_filter=placed_no_date`.

### Export

The **Export** button downloads the current tab with its filters as an Excel file (`.xls`, an HTML table Excel can open) through `pages/ExportContacts.php`: `Contacts_<date>.xls`, `Guarantee_Students_<date>.xls` or `No_Guarantee_Students_<date>.xls` (includes time taken in days).

- Bosses can always export, and get everything that matches the filters.
- Everyone else sees the button only when Settings → **Allow staff exports** is on (`crm_can_export()`), and the export is always limited to their own students.

### Add New Contact (bosses only)

The **+ New Contact** button (or `contacts.php?new=1`) opens a popup (the shared `.crm-modal`, `#contactModal`) in sections:

- **Student:** first name, surname, email, phone.
- **Course and package:** profile ID, course, package, company, assigned user, certificate.
- **Dates and guarantee:** start date, deadline (set to a year after the start date), guarantee.
- **No-guarantee details:** shown only when Guarantee is No.
- **Social profiles:** LinkedIn, GitHub, portfolio.

Details:

- The fields are white with black text in both themes (`.ac-modal` rules in the page's `<style>`).
- Missing required fields are outlined in red, and errors show at the top of the popup instead of a browser alert.

It posts to `actions/save_contact.php`, which:

- allows **bosses only** (it checks the role in the session);
- requires name, surname, profile ID and assigned user; checks the email and the dates;
- stores empty start and deadline dates as `NULL`;
- saves the no-guarantee details when the columns exist;
- answers JSON; the page reloads on success.

The Assigned User list contains every user who isn't a boss or developer.

### Select and delete contacts (bosses only)

- **Selecting:** the All Contacts, Guarantee and No-Guarantee tables have a checkbox column. The header box selects every row on the page.
- **Bulk delete:** with rows ticked, a bar at the bottom of the screen shows the count with **Clear** and **Delete**.
- **One contact:** each row also has its own **Delete** button.
- **Confirmation:** a popup lists the names before anything is deleted.

Deleting moves the contacts to the **Recycle bin**. `actions/delete_contacts.php` (POST, CSRF token, role read from the database, at most 500 at a time) calls `contact_delete_many()` in `includes/contact_delete.php`. In one transaction, for each contact it:

- saves the contact's row and its notes, calls, emails, links, workflow steps, ATS reports and file records as JSON in a `contact_bin` row (with who deleted it and when);
- removes those rows from their tables, so no other page shows the contact;
- keeps tasks, clearing their `contact_id` (the bin remembers which tasks to link again);
- deletes alerts about the contact (they don't come back).

After the transaction:

- the uploaded files are moved to `actions/uploads/.bin/<key>/`, which the uploads folder's `.htaccess` keeps private;
- the delete is written to `audit_log`.

### Recycle bin (bosses only)

`contacts.php?tab=bin`, shown as the **Recycle bin** tab with a count.

- **What it shows:** each deleted contact with who deleted it, when, and how many days are left. Records removed by a merge say **Merged into #id**, with a link to the kept contact.
- **Restore:** puts the contact back with the **same id**, so old links still work. Its records and files come back too, and its tasks are linked again. A contact is skipped (and stays in the bin) if its id is somehow in use again.
- **Delete forever:** removes the entry and its files.
- **Selecting:** tick several entries to restore or delete them together. Every action is confirmed in a popup and written to `audit_log`.
- **After 30 days** (`CONTACT_BIN_DAYS`), entries are removed for good. There's no scheduled job: `contact_bin_purge_expired()` runs whenever a boss opens the Contacts page or deletes contacts.
- **Table:** `contact_bin` is created automatically (`contact_bin_ensure()`); `database/migrations/2026_12_28_contact_bin.sql` is the same table for a manual run.

Actions: `actions/contact_bin.php` (POST, CSRF token, role from the database, `op` = `restore` or `purge`). Script: `assets/js/contact-bin.js`.

### Duplicates (bosses only)

`contacts.php?tab=duplicates`, shown as the **Duplicates** tab with the number of groups (amber when any are likely duplicates). Code: `includes/contact_duplicates.php`.

- **What counts as a match:**
  - **Likely duplicate:** the same email (capitals and spaces ignored), phone number (spaces, brackets and dashes ignored; `+44` and `0044` read as `0`; the last 10 digits compared) or profile ID (capitals and spaces ignored).
  - **Possible duplicate:** only the same first name and surname.
  - **Not a match:** blanks, invalid emails, phone numbers under 7 digits or made of one repeated digit, and placeholder profile IDs (`n/a`, `-`, `0`, `none`, `tbc`, `unknown`). A value shared by more than 25 contacts (`DUP_MAX_BUCKET`) is treated as a placeholder too, e.g. an office email.
- **Groups:** contacts linked by any match form one group, even through different details: A and B share an email, B and C share a phone, so A, B and C are one group. Likely groups come first, then the newest.
- **Each group** shows why it matched, and each contact's profile ID, email, phone, course, assigned user, date added and how much is linked to it (notes, files, calls, emails, job links, tasks, ATS reports).
- **Not duplicates:** hides the group for good. The pairs are saved in `contact_duplicate_ignores`. A new contact that matches still shows up, with the others.
- **Merge…** opens a comparison:
  - **Choosing the record to keep:** pick it at the top. The default is the one with the most linked to it, then the oldest. Its id stays, so links to it keep working.
  - **Choosing the details:** only the details that differ are listed (differences in capitals alone don't count). By default the kept record's value is used, a blank is filled from another record, and a yes/no detail (Guaranteed, Opted out, notices and so on) is Yes if any record says Yes; Active follows the kept record. Changing the kept record updates these defaults, except for any detail picked by hand.
  - **Merging:** in one transaction (`dup_merge()`), the kept record gets the chosen details, and every note, call, email, job link, file, task, ATS report and alert of the others moves to it. Workflow steps done on any record are marked done. Custom field values fill the kept record's blanks, using the newest value. The other records then go to the recycle bin marked as merged (`merged_into` in the bin data).
  - **Afterwards:** the boss lands on the kept contact's page with a "Merged" notice. The merge is written to `audit_log` (`merge_contacts`), and so is "Not duplicates" (`ignore_duplicates`).
- **Undoing a merge:** restoring a merged record from the recycle bin brings back its own details, but not its notes and files, which stay on the kept contact. It then shows up in Duplicates again.
- **Limits:** 2 to 10 contacts per merge (`DUP_MAX_MERGE`).

Actions: `actions/contact_duplicates.php` (POST, CSRF token, role from the database, `op` = `merge` or `ignore`). Script and styles: `assets/js/contact-duplicates.js`, `assets/css/contact-duplicates.css`.

## Who can use it

| Role | Sees | Filters button | Add / Edit | Export |
|---|---|---|---|---|
| Staff | Own students | Yes (no Assigned user filter) | No | Only with *Allow staff exports*, own students |
| Manager, Developer | **All** students | No | No | Only with *Allow staff exports*, own students |
| Boss | All students | Yes, including Assigned user | Yes, and delete | Always, everything |

## Files

| File | Role |
|---|---|
| `pages/contacts.php` | Queries (sections numbered `// 5. Filter inputs` to `// 9. Helpers`), tabs, filters, tables, Add form, scripts |
| `pages/ExportContacts.php` | Export (same filters) |
| `actions/save_contact.php` | Creates a contact |
| `actions/delete_contacts.php`, `includes/contact_delete.php` | Moves selected contacts and their records to the recycle bin; restore and purge |
| `actions/contact_bin.php`, `assets/js/contact-bin.js` | Recycle bin: restore or delete forever |
| `includes/contact_duplicates.php`, `actions/contact_duplicates.php`, `assets/js/contact-duplicates.js` | Duplicates tab: finding, merging, "Not duplicates" |
| `assets/js/contact-select.js` | Row checkboxes, the selection bar and the delete popup |
| `actions/update_refund.php` | Refund Given (bosses; role read from the database) |
| `includes/no_guarantee.php` | No-guarantee list query (`ng_list_query()`), validation, duration |
| `assets/js/no-guarantee.js` | Shows/hides the no-guarantee fields and the live "time taken" |
| `assets/css/contact.css` | Styles; course row colours are in a `<style>` block in the page |
| `pages/create_contact.php` | Retired: redirects to `contacts.php?new=1` (refuses POST with 410) |

## Common edits

| To change… | Edit |
|---|---|
| The course list | `$courses` in `pages/contacts.php` **and** in `pages/editContact.php`; add a colour in `getCourseColorClass()` and the `.course-…` CSS in the page. See [how-to.md](../how-to.md#add-or-rename-a-course-or-package). |
| The package list | `$packages` in both files |
| Default company for new contacts | `'Career Smarter'` in `actions/save_contact.php` |
| Who appears in Assigned User | The `SELECT username FROM users WHERE LOWER(role) NOT IN ('developer','boss')` query (`// 8. Users dropdown`) |
| A new filter | Read it in section 5, add the SQL to each tab's query, add the control to each filter panel, add it to the chips list and the export link, and to `pages/ExportContacts.php` |

## No-guarantee tracking

For students enrolled **without a guarantee**, the CRM records why the guarantee doesn't apply and how long they took to finish the course (issues #10–#16 of the ITOL-Recruitment-CRM repository).

### Where it appears

- **Add New Contact:** when Guarantee is **No**, a *No-guarantee details* section appears: Enrolled Date, Exam Passed Date, Payment Missed, Failed Exam and Other Reason, with the time taken as soon as both dates are filled in. When Guarantee is **Yes** the section is hidden and its inputs aren't sent.
- **Edit Contact:** a *No-Guarantee Details* card with the same fields, using the Enrolled Date from the Dates card. Changing Guarantee to **Yes** and saving clears them.
- **Student page:** a *No-Guarantee Details* card showing the dates, time taken ("3 months, 12 days", plus the number of days), missed payment, failed exam and other reason.
- **No-Guarantee Students tab** and its export (above). If the database columns haven't been added yet, the tab still lists the students; the tracking columns are blank and their filters are ignored.

### Rules

- Only the exam date and the reason are optional. Payment Missed and Failed Exam default to No.
- The exam passed date can't be before the enrolled date or in the future.
- Other Reason has a 50-character limit (`NG_OTHER_REASON_MAX`).
- Guaranteed students have `NULL` in all four columns.

### Time taken

Time taken = Exam Passed Date − Enrolled Date, counted as whole calendar months from the enrolment date, then the remaining days. When a month has no matching day, the month ends on its last day (31 Jan + 1 month = 28 Feb). Under one month it is shown in weeks and days.

It is calculated when shown, never stored, so it is always right after a date changes. The same rule is in PHP (`ng_course_duration()` in `includes/no_guarantee.php`) and in the browser (`courseDuration()` in `assets/js/no-guarantee.js`). Both are tested against the same cases in `tests/no-guarantee/durations.json`. If you change the rule, change both and add cases there.

### Database

| Column | Type | Meaning |
|---|---|---|
| `enrolled_date` | DATE | Existing column, reused |
| `Exams_Passed_Date` | DATE NULL | Date the final exam was passed |
| `Payment_Missed` | TINYINT(1) NULL | 1 = missed a payment |
| `Faild_Exam` | TINYINT(1) NULL | 1 = failed an exam (spelling matches the live column) |
| `Guarantee_Other_Reason` | VARCHAR(50) NULL | Any other reason |

The column names are constants in `includes/no_guarantee.php` (`NG_COL_EXAM_PASSED` and friends), so they are written in one place. Migration: `database/migrations/2026_12_21_add_no_guarantee_fields.sql` adds any that are missing; on live it changes nothing. Until the columns exist, contacts are still created and edited as before, the details aren't saved, and the PHP error log says which columns are missing (`ng_columns_ready()`).

To find placed students with no placement date, use the Placement filter **Placed – no date**.

## Known limits and notes

- Role checks on this page compare the raw role text (`'boss'`, `'staff'`) without lower-casing. A role stored as `Boss` would be treated as neither.
- Managers and developers see every student but get no Filters panel, because the panel is shown only to `boss` and `staff`. See [overview.md → Roles](../overview.md#roles).
- `actions/save_contact.php` checks the role saved in the session at sign-in, not the database.
- The page loads every matching row (no paging). With many thousands of students it will get slow.
