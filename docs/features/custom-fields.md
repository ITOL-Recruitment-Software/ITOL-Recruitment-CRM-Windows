# Custom fields

Extra details on every student that the boss sets up in Settings, without code changes: for example visa status, a visa expiry date or a preferred location.

## What users see

### Settings → Custom fields (boss only)

`settings.php?tab=fields`

- **Add field:** a name (up to 80 characters), a type, an optional hint shown under the field, and **Staff can edit** (ticked by default; untick for a boss-only field).
- **Types:** **Text box** (up to 500 characters), **Date** (a date picker), **Dropdown** (2 to 30 choices, one per line) and **Yes / No**.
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

### Contacts filter and export

- The **All Contacts** tab's Filters panel has **Custom field** and **Custom field value**. The value box follows the field type: text "contains", a date picker, the dropdown's choices, or Yes/No. Query string: `cf_field=<id>&cf_value=<value>`. The active filter shows as a chip, e.g. "Visa status: Applied".
- **Export** includes one column per shown field, after the usual columns, in Settings order. Dates are written as `2027-03-31` so Excel can sort them; Yes/No as Yes/No. The Contacts filter is passed to the export.

## Who can use it

| | Boss | Manager / developer | Staff |
|---|---|---|---|
| Manage fields in Settings | Yes | No (Settings is boss only) | No |
| See the More details card | Yes | Yes | Yes, on the students they can open |
| Change a "Staff can edit" field | Yes | Yes | Only on students assigned to them |
| Change a boss-only field | Yes | No | No |

`cf_can_edit()` decides, both for showing the Edit button and in `actions/custom_fields.php`, which reads the role from the database and refuses hidden fields.

## Deleting and restoring students

Values are kept with the student in the Recycle bin (`custom_field_values` is in `CONTACT_DELETE_CHILD_TABLES`) and come back on restore with who changed them and when. Deleting forever removes them.

## Database

Two tables, created automatically the first time they're needed (`cf_ensure()`), or by hand with `database/migrations/2026_12_29_custom_fields.sql`. The `contacts` table isn't changed.

- `custom_fields`: `id`, `label`, `type` (`text`, `date`, `select`, `yesno`), `options` (JSON list of choices), `help`, `staff_can_edit`, `sort_order`, `active` (0 = hidden), `created_by`, `created_at`, `updated_at`.
- `custom_field_values`: `contact_id`, `field_id`, `value` (dates `YYYY-MM-DD`, Yes/No `1`/`0`), `updated_by`, `updated_at`. One row per student and field (primary key `contact_id, field_id`). An empty value is stored as an empty string with who cleared it and when.

## Files

| File | What it does |
|---|---|
| `includes/custom_fields.php` | Tables, field list, values, checks (`cf_normalise_value`, `cf_clean_definition`), who can edit, filter SQL |
| `includes/custom_fields_ui.php` | The More details card (`cf_render_card()`) |
| `actions/custom_fields.php` | Saves one value (POST, CSRF token); answers JSON |
| `assets/js/custom-fields.js`, `assets/css/custom-fields.css` | In-place editing and the card's look |
| `pages/settings.php` | The Custom fields tab (`cf_save`, `cf_move`, `cf_toggle`) |
| `pages/contacts.php`, `pages/ExportContacts.php` | Filter and export columns |
| `tests/custom-fields/custom_fields_test.php` | Unit tests (run in CI) |

## Common edits

- **Change a limit:** the `CF_MAX_*` constants at the top of `includes/custom_fields.php`.
- **Add a type:** add it to `CF_TYPES`, then handle it in `cf_normalise_value()`, `cf_display()`, the input in `assets/js/custom-fields.js` (`input()`) and the Contacts filter script at the bottom of `pages/contacts.php`.
