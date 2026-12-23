# Custom fields

Extra details on every student that the boss sets up in Settings, without code changes: for example visa status, a visa expiry date or a preferred location.

## What users see

### Settings → Custom fields (boss only)

`settings.php?tab=fields`

- **Add field:** a name (up to 80 characters), a type, an optional hint shown under the field, and **Staff can edit** (ticked by default; untick for a boss-only field).
- **Types:** **Text box** (up to 500 characters), **Date** (a date picker), **Dropdown** (2 to 30 choices, one per line), **Yes / No**, and since v1.0.4 **Long text** (several lines, up to 1,000 characters), **Number** (whole or decimal; `1,250.50` is stored as `1250.5`), **Email** (checked; a mailto link), **Phone** (digits, spaces, `+ ( ) - .`; a tel link), **Web link** (`https://` is added if missing; only http and https; opens in a new tab) and **Tick several** (2 to 30 choices; a student can have any number of them).
- **Section** (optional): fields with the same section are grouped under that heading in the More details card. The box suggests sections already in use. Fields without a section show first, at the top of the card, when they come first in the order.
- **Where it shows** (folded away, all off by default):
  - **Courses:** tick courses to show the field only for students on them; none ticked = every course. A field that already has a value on a student still shows on that student, so nothing filled in disappears.
  - **Column in Contacts:** a column in the All contacts table, after Status (up to 6 fields).
  - **Ask in New contact:** a box in the New contact popup, under **More details** (a course-only field appears when one of its courses is picked).
  - **Counts on the dashboard:** for Dropdown, Tick several and Yes/No fields, a "Students by detail" card on the dashboard with how many students have each choice, each a link to Contacts filtered on it.
- **Edit:** change the name, hint, choices and who can edit. The type can't be changed once the field exists, so stored values always fit it. Removing a dropdown choice keeps the value on students who already have it, shown as "(old choice)" when editing until someone picks another.
- **Order:** the ▲ ▼ buttons move a field up or down. Fields show in this order everywhere.
- **Hide / Show:** a hidden field disappears from student pages, filters and exports, but what was filled in is kept, and showing it again brings it all back. There's no delete, so nothing can be lost by accident.
- The list shows how many students have each field filled in.
- At most 50 fields.
- Adding, changing, hiding and showing a field are written to the audit log (`field.create`, `field.update`, `field.hide`, `field.show`) when the audit log is on.

### More details card

On the student page (`contact_preview.php`, left column above GitHub) and on Edit contact (right column). Bosses see a **Manage fields** link to Settings; when there are no fields, bosses see a pointer to Settings and everyone else sees no card.

- Each field shows its value (or "Not set"), the hint, and **Changed 23 Dec, 11:04 by katy** (the year is added for older changes).
- **Edit** (or **Add**) opens the field in place. **Enter** or **Save** stores it straight away, **Esc** or **Cancel** puts it back. Clearing the box and saving clears the value. The row flashes green when saved; errors show under the field.
- On Edit contact each field saves on its own, separately from **Save changes**, and Enter in a field never submits the main form.
- Boss-only fields carry a **Boss only** tag.
- The edit box is white with black text in both light and dark mode.
- Fields are grouped under their **section** headings, and only the fields for the student's course show (plus any already filled in).
- Web links, emails and phone numbers are clickable; Tick several values show as chips.
- **History** (next to "Changed …") lists every change to that field on this student, newest first: old value → new value, when and by whom. Changes are recorded from v1.0.4 on; saving the same value again isn't recorded. Staff can see the history of their own students only.

### Contacts: columns, filter, New contact, bulk edit, export

- **Columns:** fields set to **Column in Contacts** show after Status in the All contacts table ("—" when empty).
- **New contact:** fields set to **Ask in New contact** appear in a **More details** section of the popup. Values are checked before the contact is saved (a bad value names the field), then saved with the contact and recorded in the history.
- **Set field (bulk edit, boss only):** select students with the tick boxes, then **Set field** in the bar at the bottom. Pick a field and a value (empty clears it). Students who already have that value are left alone; every change is recorded in the history, and the whole edit is one audit-log entry (`field.bulk`). Up to 500 students at once.

- The **All Contacts** tab's Filters panel has **Custom field** and **Custom field value**. The value box follows the field type: "contains" for text, long text, email, phone and web link; "equals" for a number; a date picker; the choices of a Dropdown or Tick several (a student matches if they have that choice); or Yes/No. Query string: `cf_field=<id>&cf_value=<value>`. The active filter shows as a chip, e.g. "Visa status: Applied".
- **Export** includes one column per shown field, after the usual columns, in Settings order. Dates are written as `2027-03-31` so Excel can sort them; Yes/No as Yes/No. The Contacts filter is passed to the export.

## Who can use it

| | Boss | Manager / developer | Staff |
|---|---|---|---|
| Manage fields in Settings | Yes | No (Settings is boss only) | No |
| See the More details card | Yes | Yes | Yes, on the students they can open |
| Change a "Staff can edit" field | Yes | Yes | Only on students assigned to them |
| Change a boss-only field | Yes | No | No |
| See a field's history | Yes | Yes | Only on students assigned to them |
| Set field on many students | Yes | No | No |
| Dashboard counts | All students | Their own students | Their own students |

`cf_can_edit()` decides, both for showing the Edit button and in `actions/custom_fields.php`, which reads the role from the database and refuses hidden fields.

## Deleting and restoring students

Values and their history are kept with the student in the Recycle bin (`custom_field_values` and `custom_field_history` are in `CONTACT_DELETE_CHILD_TABLES`) and come back on restore with who changed them and when. Deleting forever removes them. When duplicates are merged, the history of the merged records moves to the kept one (`DUP_MOVE_TABLES`).

## Database

Three tables, created automatically the first time they're needed (`cf_ensure()`), or by hand with `database/migrations/2026_12_29_custom_fields.sql` and `database/migrations/2026_12_31_custom_fields_more.sql`. The `contacts` table isn't changed.

- `custom_fields`: `id`, `label`, `type` (`text`, `date`, `select`, `yesno`, `longtext`, `number`, `email`, `phone`, `url`, `multi`), `options` (JSON list of choices), `help`, `staff_can_edit`, `sort_order`, `active` (0 = hidden), `created_by`, `created_at`, `updated_at`, and since v1.0.4 `section`, `courses` (JSON list; NULL = every course), `show_in_list`, `on_create`, `on_dashboard`.
- `custom_field_values`: `contact_id`, `field_id`, `value` (dates `YYYY-MM-DD`, Yes/No `1`/`0`, Tick several a JSON list such as `["Remote","London"]`), `updated_by`, `updated_at`. One row per student and field (primary key `contact_id, field_id`). An empty value is stored as an empty string with who cleared it and when.
- `custom_field_history`: `id`, `contact_id`, `field_id`, `old_value`, `new_value`, `changed_by`, `changed_at`. One row per change.

**Upgrading from v1.0.3 only adds.** `cf_ensure()` adds the five new `custom_fields` columns if they're missing (each defaults to off or empty, so existing fields behave exactly as before) and creates `custom_field_history`. No existing column, field or value is changed. The new types use the existing columns.

## Files

| File | What it does |
|---|---|
| `includes/custom_fields.php` | Tables, field list, values, checks (`cf_normalise_value`, `cf_clean_definition`), who can edit or see, sections and courses, history (`cf_history`), bulk edit (`cf_set_value_bulk`), New contact values, dashboard counts, filter SQL |
| `includes/custom_fields_ui.php` | The More details card (`cf_render_card()`) and the New contact boxes (`cf_render_create_inputs()`) |
| `includes/crm_lists.php` | The course list used by "Courses" |
| `actions/custom_fields.php` | Saves one value, `op=history`, `op=bulk` (boss); answers JSON |
| `assets/js/custom-fields.js`, `assets/css/custom-fields.css` | In-place editing, history and the card's look |
| `assets/js/contact-bulk-field.js` | The Set field popup on Contacts |
| `pages/settings.php` | The Custom fields tab (`cf_save`, `cf_move`, `cf_toggle`) |
| `pages/contacts.php`, `pages/ExportContacts.php` | Columns, filter, New contact boxes, Set field, and export columns |
| `actions/save_contact.php` | Saves the New contact boxes |
| `pages/Boss_dashboard.php`, `assets/css/home.css` | The "Students by detail" counts card |
| `tests/custom-fields/custom_fields_test.php` | Unit tests (run in CI) |

## Common edits

- **Change a limit:** the `CF_MAX_*` constants at the top of `includes/custom_fields.php`.
- **Add a type:** add it to `CF_TYPES` (and `CF_CHOICE_TYPES` or `CF_CONTAINS_TYPES` if it fits), then handle it in `cf_normalise_value()`, `cf_display()`, `cf_value_html()`, `cf_render_create_inputs()`, the input and `showValue()` in `assets/js/custom-fields.js` and the Contacts filter script at the bottom of `pages/contacts.php`.
- **More Contacts columns:** `CF_MAX_LIST_COLUMNS`.
