# Calendar

`pages/calendar.php`: deadlines, starts, placements, tasks and bank holidays on one calendar.

## What users see

- **Month** view (Monday first) and **Agenda** view. Previous/next month and Today.
- Five event types, each of which can be shown or hidden; the choice is remembered in the browser:

| Type | From | Rule |
|---|---|---|
| Bank holiday | GOV.UK (England and Wales) | All |
| Deadline | `contacts.end_date` | Active students who aren't placed |
| Start | `contacts.start_date` | All students |
| Placement | `contacts.placement_date` | Placed students; shows placed company and job title if recorded |
| Task due | `tasks.due_date` | All tasks (if the `tasks` table exists) |

- Deadlines and tasks are coloured by how close they are (`cal_deadline_tone()`, `cal_task_tone()`).
- Click a day to see its events and **add a task** for that date (opens `tasks.php?new=1&due=…`).

## Who sees what

The role is read from the database.

- **Bosses:** everyone's students and tasks, or one staff member picked from a list.
- **Everyone else:** only their own students (`contacts.assigned_user`) and their own tasks (`tasks.assigned_to`).

## Bank holidays

`includes/bank_holidays.php` reads `https://www.gov.uk/bank-holidays.json` (England and Wales), with a 3-second timeout, and caches it for a day in `<system temp>/abs_dash_cache/bank_holidays.json`. If GOV.UK can't be reached it uses the built-in list in `crm_bank_holidays_fallback()` (2026–2027). The dashboard's week ahead uses the same list.

**Before the end of 2027**, add the 2028 dates to `crm_bank_holidays_fallback()`, or the fallback will have no future dates.

## Files

| File | Role |
|---|---|
| `pages/calendar.php` | Page and scripts |
| `includes/calendar.php` | Pure helpers (`cal_event_types()`, `cal_month_grid()`, tones, grouping) and `cal_load_events()` (the queries) |
| `includes/bank_holidays.php` | Bank holidays |
| `assets/css/calendar.css` | Styles |
| `tests/calendar/calendar_test.php` | Tests |

## Common edits

| To change… | Edit |
|---|---|
| Event types, labels, icons, order | `cal_event_types()` in `includes/calendar.php` |
| Which students count for an event | The SQL in `cal_load_events()` |
| Colour thresholds | `cal_deadline_tone()`, `cal_task_tone()` |
| Bank holiday fallback list | `crm_bank_holidays_fallback()` |
