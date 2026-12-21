# No-guarantee student tracking

For students enrolled **without a guarantee**, the CRM records why the guarantee doesn't apply and how long they took to finish the course. This implements issues #10–#16 of the ITOL-Recruitment-CRM repository.

## What staff see

- **Add New Contact** (Contacts page): when **Guarantee** is **No**, a *No-guarantee details* section appears with Enrolled Date, Exam Passed Date, Payment Missed, Failed Exam and Other Reason. It shows the time taken as soon as both dates are filled in. When Guarantee is **Yes**, the section is hidden and the form works as before.
- **Edit Contact**: a *No-Guarantee Details* card with the same fields, using the Enrolled Date from the Dates card. Changing Guarantee to **Yes** and saving clears these details.
- **Contact preview**: a *No-Guarantee Details* card for students without a guarantee, showing the dates, the time taken (for example "3 months, 12 days", plus the number of days), any missed payment or failed exam, and the other reason.
- **Contacts page, No-Guarantee Students tab**: next to *Guarantee Students*. It lists every student without a guarantee, newest enrolment first, with Enrolled, Exam Passed, Time Taken, Payment Missed, Failed Exam and Other Reason. You can search, and filter by course, assigned user (boss only), course completed (exam passed or not), payment missed, failed exam, placement, package and enrolled date range. Clicking a row opens the contact preview. Staff see only their own students. **Export** (boss only) downloads the filtered list as `No_Guarantee_Students_<date>.xls`, including the time taken in days. If the database columns haven't been added yet, the tab still lists the students; the tracking columns stay blank and their filters are ignored.

Only the exam date and the reason are optional; Payment Missed and Failed Exam default to No. The exam passed date can't be before the enrolled date or in the future. Other Reason has a 50-character limit.

## Time taken to complete the course

Time taken = Exam Passed Date − Enrolled Date, counted as whole calendar months from the enrolment date, then the remaining days. When the month has no matching day, the month ends on its last day (31 Jan + 1 month = 28 Feb). Under one month it's shown in weeks and days.

It's calculated when shown, not stored, so it's always correct after a date changes. The same rule runs on the server (`includes/no_guarantee.php`) and in the browser for instant feedback (`assets/js/no-guarantee.js`). Both are tested against the same cases (`tests/no-guarantee/`).

## Database

| Column | Type | Meaning |
|---|---|---|
| `enrolled_date` | DATE | Existing column, reused |
| `Exams_Passed_Date` | DATE NULL | Date the final exam was passed |
| `Payment_Missed` | TINYINT(1) NULL | 1 = missed a payment |
| `Faild_Exam` | TINYINT(1) NULL | 1 = failed an exam (spelling matches the live column) |
| `Guarantee_Other_Reason` | VARCHAR(50) NULL | Any other reason |

These names match the columns already added to the live database (issue #11). Guaranteed students have NULL in all four. The existing `Course_Completed_Time` column isn't used, because the duration is calculated instead.

**Deploying:** run `database/migrations/2026_12_21_add_no_guarantee_fields.sql` on staging, then live. It adds only missing columns, so on the live database it should change nothing, and it's safe to run more than once. Until the columns exist, contacts are still created and edited as before, the new details aren't saved, and the PHP error log says which columns are missing.

## Files

| File | Purpose |
|---|---|
| `includes/no_guarantee.php` | Validation, column names, duration |
| `assets/js/no-guarantee.js` | Show/hide fields, live duration |
| `actions/save_contact.php` | Saves the details on create |
| `pages/contacts.php` | Add New Contact form |
| `pages/editContact.php` | Edit Contact form and saving |
| `pages/contact_preview.php` | Preview card |
| `database/migrations/2026_12_21_add_no_guarantee_fields.sql` | Adds missing columns |
| `tests/no-guarantee/` | PHP and JavaScript tests (run in CI) |

`pages/create_contact.php` is an older handler that the current form doesn't use; it hasn't been changed.
