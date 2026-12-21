# Dashboard, Tasks, Calendar, News and placement dates

**Deploying:** run `database/migrations/2026_12_24_tasks.sql` on staging, then live. It creates the `tasks` table and is safe to run more than once. Until it runs, the Tasks page says it isn't set up yet and the dashboard and Calendar leave tasks out.

No other database change is needed.

## Navigation

The sidebar is built once in `includes/nav.php` (`crm_sidebar()`) and used by every page: Dashboard, Tasks, Calendar, Contacts, ATS System, Reports, News and Settings. Settings is shown to bosses only.

## Dashboard

- The Candidate resources and Quick links boxes have been removed. The useful links moved to the News page.
- **Welcome strip:** today's date, a greeting, a one-line summary, and quick buttons for New task, New contact, ATS check and Calendar.
- **Summary cards:** each card opens the matching list.
- **My tasks:** your next open tasks, with priority and due date.
- **Coming up this week:** deadlines, tasks and bank holidays for the next 7 days.
- **Needs attention:** links to stalled students, students with no notes, and placed students with no placement date.
- **Job market headlines:** the top three stories. "See all" opens the News page.

## Tasks (`pages/tasks.php`)

- Everyone has their own task list. Bosses can assign tasks to any staff member and see everyone's tasks. Staff only see tasks assigned to them.
- A task has a title, notes, due date, priority (low, normal or high), status (to do, in progress or done) and an optional linked student.
- Useful links:
  - `tasks.php?new=1` opens the new-task form;
  - `&due=YYYY-MM-DD` pre-fills the due date;
  - `?contact_id=N` links the task to a student.

## Calendar (`pages/calendar.php`)

- Month and agenda views. Each type of event can be shown or hidden, and the choice is remembered.
- **Events shown:**
  - UK bank holidays (England and Wales);
  - student deadlines (`end_date`, active students who aren't placed);
  - start dates;
  - placement dates;
  - task due dates.
- Click a day to see its events and add a task for that date.
- Staff only see their own students and tasks. Bosses see everyone, or can pick one staff member.
- **Bank holidays:** taken from gov.uk and cached for a day, with a built-in list for 2026–2027 if gov.uk can't be reached.

## News (`pages/news.php`)

- Job market and further education news from several sources, with search and source filters.
- The news is cached for 30 minutes. Refresh fetches it again, but no more than once every 5 minutes.
- The useful links from the old dashboard box are listed on the right.

## Placement dates

**What was wrong:** switching a student to Placed only saved "Placed" and never saved a placement date. The page had a date box, but it was hidden and called code that didn't exist. As a result, placed students were missing from the placement chart, the Reports trend and the Calendar.

**What changed:**

- Switching Placed on opens a popup that asks for the placement date. It defaults to today, and nothing is saved until you confirm.
- The Placement Details card shows the date, with a **Change date** button. If the date is missing it shows **Add date** instead.
- The date must be between 2000 and one year from today, and only placed students can have one.
- Switching Placed off keeps the date.
- The security token check on `actions/update_contact_field.php` is switched back on.

**Students placed before this fix:** to find them, use Contacts → Placement → **Placed – no date**, or the dashboard's "placed with no date" link. Or run:

```sql
SELECT id, profile_id, name, surname, assigned_user
FROM contacts
WHERE placed_transitioned = 'Placed' AND placement_date IS NULL
ORDER BY surname;
```

## Tests

- `php tests/tasks/tasks_test.php`
- `php tests/calendar/calendar_test.php`

Both run in CI.
