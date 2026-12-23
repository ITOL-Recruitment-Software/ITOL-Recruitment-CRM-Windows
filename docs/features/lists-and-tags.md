# Lists, tags, note types and required details

Settings → **Lists & tags** (`settings.php?tab=lists`, boss only) lets the boss shape four things without code changes. Nothing changes for anyone until the boss changes something here.

| What | Where it shows | Stored in |
| --- | --- | --- |
| **Courses, packages, companies** | Choices on New contact, Edit contact and the Contacts filters. A course can have a colour, which colours its rows in Contacts | `crm_list_items` (list `course`, `package`, `company`) |
| **Tags** | Chips on the student page and in the Contacts Name column; Contacts filter; Tags column in exports | `crm_list_items` (list `tag`) + `contact_tags` |
| **Note types** | A Type choice in the Add note popup, a chip on each note, and **Notes by type** in Reports | `crm_list_items` (list `note_type`) + `note_type_links` |
| **Required details** | What must be filled in to save a student, and before marking them Placed | `crm_required_fields` |

Code: `includes/crm_lists.php`, `includes/tags.php`, `includes/note_types.php`, `includes/required_fields.php`, `actions/contact_tags.php`, `assets/js/contact-tags.js`, `assets/css/crm-lists.css`.

## Courses, packages and companies

- Until the boss changes one of these lists, it is exactly the CRM's usual list (`CRM_DEFAULT_COURSES`, `CRM_DEFAULT_PACKAGES`, `CRM_DEFAULT_COMPANIES`), read from code. The first change (add, hide, reorder or colour) copies the defaults into `crm_list_items` and then applies the change.
- Students store the name itself (`contacts.course`, `contacts.package`, `contacts.company`), so names **can't be renamed**: a rename would no longer match the students who have it. Hide the old name and add the new one instead. Nothing is ever deleted.
- A hidden choice stays on the students who have it. Edit contact always offers the student's current value, marked "(no longer in the list)" when it isn't listed, so saving never changes it by itself. (Before this, a value not in the fixed list was silently replaced with the first choice on save.)
- **Course colours:** a course with a colour tints its rows in every Contacts table (light and dark mode). Courses without one keep the usual row colours (`getCourseColorClass()`).

## Tags

- The boss adds tags (name up to 40 characters, optional colour), renames, reorders and hides them. Each shows how many students have it.
- **Who can tag:** the boss, managers and developers on any student; staff on their own students. On the student page, click **Tags** under the badges, tick the tags and save; the chips update without reloading.
- **Bulk (boss):** select students in Contacts and choose **Tag** in the selection bar to add or remove one tag on all of them.
- **Filter:** Contacts → Filters → Tag. Exports follow the filter and add a Tags column.
- A hidden tag stays on students but isn't shown or offered. Saving a student's tags never removes a hidden one.
- Deleting a student puts their tags in the recycle bin with them; restoring brings them back. Merging duplicates gives the kept record every tag the others had.
- Every change is in the audit log (`tag.set`, `tag.bulk_add`, `tag.bulk_remove`).

## Note types

- The boss sets the types (for example Call, Email sent, Interview feedback, Complaint), each with a colour. They can be renamed, reordered and hidden.
- The Add note popup on the student page gets an optional **Type**. The note is saved as before (`notes` is not changed); its type goes in `note_type_links`. Notes written before, or without a type, have none.
- **Reports → Notes by type** counts notes per type for the students the report's filters cover, within the report's dates (by note date), with a This month column and each type's share. It appears once note types exist.

## Required details

Two columns of ticks, one row per detail (email, phone, course, package, company, start and deadline dates, job title, address, LinkedIn, GitHub, portfolio, and every custom field):

- **To save:** checked when adding a student (New contact), saving Edit contact, and changing a detail in place on the student page (it can be changed, not emptied). Required details get a `*`. Required custom fields get a box in the New contact popup automatically. New contact has no Job title or Address box, so those two are checked from Edit contact on.
- **Before Placed:** checked when switching Placed on, together with everything required to save. The placement popup lists what is missing first, and the server refuses with "Before marking as placed, fill in …".
- A custom field for some courses only is required only for students on those courses. Hidden custom fields are never required.
- Nothing is required until the boss ticks something. Name, surname, profile ID and assigned user are always required to add a student, as before.

## Database

Four new tables, created automatically the first time they are needed (or by `database/migrations/2027_01_01_lists_tags_required.sql`). No existing table or row is changed. Rollback: drop the four tables; students and notes are kept.

| Table | Columns |
| --- | --- |
| `crm_list_items` | `id`, `list_key` (course, package, company, tag, note_type), `value`, `colour`, `sort_order`, `active`, `created_by`, `created_at`; unique (`list_key`, `value`) |
| `contact_tags` | `contact_id`, `tag_id`, `added_by`, `added_at`; primary key (`contact_id`, `tag_id`) |
| `note_type_links` | `note_id` (primary key), `type_id` |
| `crm_required_fields` | `field_key` (`contact:<column>` or `cf:<id>`), `stage` (save, placed), `updated_by`, `updated_at` |

Colours are fixed names (`CRM_LIST_COLOURS`: teal, blue, indigo, purple, pink, red, orange, amber, green, grey), styled for light and dark mode in `assets/css/crm-lists.css`.

## Tests

`php tests/lists-tags/lists_tags_test.php` (also run in CI).
