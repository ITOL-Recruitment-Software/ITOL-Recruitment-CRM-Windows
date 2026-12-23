# Edit Contact

`pages/editContact.php?id=<contact id>`: the full form for a student's details. Opened with the **Edit** button on the student page or in the Contacts list.

## Who can use it

Bosses only. Everyone else is sent back to `contacts.php`. The role is read from the database.

## Layout

The same layout as the student page (`contact.css`):

- **Header card:** the student's name with profile ID, course, package and assigned user badges, plus **Back to contact** and **Save changes**.
- **Left column:** Personal information, Professional details, Course & package, Dates.
- **Lists:** course, package and company choices come from Settings → Lists & tags; the student's current value is always offered, so saving never changes it by itself. Details the boss made required show a `*` and are checked on save ([lists-and-tags.md](lists-and-tags.md#required-details)).
- **Right column:** No-guarantee details (only when Guarantee is No), More details (custom fields, each saved on its own as soon as it is changed; see [custom-fields.md](custom-fields.md)), Social profiles, and a Save card that stays in view while scrolling.

## What it edits

Name, surname, profile ID, company, phone, email, enrolled date, start date, deadline (`end_date`), guarantee, certificate, course, package, assigned user, LinkedIn, GitHub, portfolio, address, job title, and the [no-guarantee details](contacts.md#no-guarantee-tracking) (exam passed date, payment missed, failed exam, other reason).

On save it runs one `UPDATE contacts …` and goes back to the student page. Errors (for example an exam date before the enrolled date) show at the top of the form with what was typed kept.

- Guarantee is always stored as 1 or 0. Switching to **Yes** clears the no-guarantee details.
- The no-guarantee columns are only written if they exist (`ng_columns_ready()`).
- The Assigned User list has every user who isn't a boss or developer.
- Status switches, placement date, workflow, notes and files are changed on the student page, not here.

## Files

| File | Role |
|---|---|
| `pages/editContact.php` | Form and save handler (one file; the save code is near the top, under `Handle form submission`) |
| `includes/no_guarantee.php` | `ng_values_from_input()` validation |
| `assets/js/no-guarantee.js` | Shows the no-guarantee card when Guarantee is No; live time taken |
| `assets/css/contact.css` | Styles (shared with the student page); page-only rules are in the `<style>` block |

## Common edits

| To change… | Edit |
|---|---|
| Course or package lists | `$courses` (starts with `'None'`) and `$packages`; keep them the same as in `pages/contacts.php` |
| Add a field | Add it to `$fields`, to the `UPDATE` statement, to the `$types` string (one letter per value) and `$values`, and to the form HTML |

## Known limits and notes

- Empty date fields are saved as empty strings, not `NULL` (unlike Add New Contact). On a database in strict SQL mode an empty date could be refused; if saving fails with an empty date, this is the place to look.
- The CSRF check uses `CsrfToken::verify()`, which stops the request with a plain "Invalid or missing CSRF token." page rather than the friendly message the `try/catch` around it expects (it doesn't throw). This happens if the page was left open long enough for the session to expire.
