# Reports

`pages/reports.php`: team numbers for a chosen period, with Excel exports.

## What users see

| Section | Shows |
|---|---|
| **Filters** | From/to dates, staff member and department (bosses only), course, package, guarantee (yes/no). Active filters are shown as chips. |
| **KPI cards** | Total, active, placed, opted out, no contact, defaulters, deadlines and placement rate for the filtered students |
| **Enrolments vs placements** | Monthly chart (Chart.js). Enrolments by `enrolled_date`; the placements line uses `placement_date`. At most 60 months (`RP_MAX_MONTHS`). |
| **Courses** | Students and placements per course |
| **Workflow pipeline** | How many students completed each of the ten workflow steps, with conversion from step to step |
| **Staff performance** (bosses) / **Your performance** (others) | Sortable table per advisor |
| **Notes by type** (`reports.php#note-types`) | Shown once note types exist (Settings → Lists & tags). Notes per type for the students the filters cover, within the chosen dates (by note date), with a This month column and each type's share. Notes without a type count as No type. See [lists-and-tags.md](lists-and-tags.md#note-types). |
| **Needs attention** (`reports.php#attention`) | Three lists: deadlines in the next 14 days (`RP_DEADLINE_DAYS`, active and not placed), active students marked No Contact, and students **stuck** for 21+ days (`RP_STUCK_DAYS`). Each list shows up to 200 rows (`RP_LIST_LIMIT`). |

Every table has an **Export** link to `pages/ReportsExport.php?table=<staff|courses|deadlines|nocontact|stuck>&<filters>`, which downloads `Report_<Name>_<date>.xls` with no row limit.

Date filters apply to `enrolled_date`.

## Who can use it

| Role | Sees | Exports |
|---|---|---|
| Boss | Everyone; can filter by staff and department | Always |
| Staff, manager, developer | Only their own students (`scope_user` in `rp_parse_filters()`) | Only if Settings → *Allow staff exports* is on |

## Files

| File | Role |
|---|---|
| `pages/reports.php` | Page and charts |
| `pages/ReportsExport.php` | Excel export |
| `includes/reports_data.php` | Everything else: filters (`rp_parse_filters()`, `rp_where()`), queries (`rp_kpis()`, `rp_monthly()`, `rp_pipeline()`, `rp_courses()`, `rp_staff()`, `rp_deadlines()`, `rp_nocontact()`, `rp_stuck()`), constants, export tables |
| `assets/css/reports.css` | Styles |
| `tests/reports/reports_test.php` | Tests for the pure helpers |

## Data it reads and writes

- Reads `contacts`, `workflow`, `users` (departments).
- **Writes on every load:** for the students in the user's scope, `deadline_reached = 1, active = 0` where `end_date` is today or earlier, and `deadline_reached = 0` where it is later or empty. Search for `DEADLINE STATUS UPDATE` in `pages/reports.php`.

## Common edits

| To change… | Edit |
|---|---|
| "Stuck" threshold, deadline window, list length, chart months | The constants at the top of `includes/reports_data.php` |
| Workflow stages and what counts as complete | `rp_stages()`, `rp_complete_statuses()`, `rp_inprogress_statuses()` |
| A new export | Add it to `rp_export_tables()` and handle it in `pages/ReportsExport.php` |
| Departments in the filter | `crm_departments()` in `includes/departments.php` |

Run `php tests/reports/reports_test.php` after changing `includes/reports_data.php`.

## Known limits and notes

- **No contact list:** it lists students with `active = 1 AND NoContact = 1`, but marking a student No Contact makes them inactive (the student page and the dashboard both do this). In practice the list is usually empty. Decide whether it should include inactive students.
- **Stuck list:** it uses the newest `workflow.updated_at` per student, which the CRM never sets itself (see [database.md](../database.md#workflow)). Unless the live column updates automatically, every active student counts as stuck from their `created_at`.
- Opening Reports changes `deadline_reached` and `active`, so the dashboard's numbers can change after someone opens Reports.
