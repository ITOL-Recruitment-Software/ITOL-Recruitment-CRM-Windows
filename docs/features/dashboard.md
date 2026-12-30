# Dashboard

The first page after signing in, for every role. The file is still called `pages/Boss_dashboard.php` for historical reasons.

## What users see

From top to bottom:

| Section | What it shows | Who |
|---|---|---|
| **Greeting (tab bar, right)** | Today's date, a greeting and a one-line summary (tasks due, deadlines this week, next bank holiday; in December also "N days until Christmas"). On Christmas Eve/Day, Boxing Day, New Year's Eve and 1–2 Jan the greeting is festive (see [festive-themes.md](festive-themes.md)). Under 900px wide it moves under the tabs. | Everyone |
| **Top bar** | The shared bar on every page (`crm_top_nav()`, see [architecture.md](../architecture.md#shared-modules-in-includes)): Dashboard, ATS check, Calendar and New contact as text links, the current page underlined; then Alerts, Light/Dark mode and the account menu. Under 960px wide the links hide (they're in the sidebar too). | Everyone |
| **My progress** | Badges, notes and follow-up streaks, and this month's target; a pop-up for new badges (see [badges.md](badges.md)) | Advisors, only when the boss has turned on Targets & badges |
| **Custom cards** | Cards the boss made in Settings → Dashboard, such as "Visa expiring this month", with a count and the first five students (see [dashboard-cards.md](dashboard-cards.md)) | Roles the card is for; only when there are cards |
| **Summary cards** | Active students (→ Contacts), Placed (→ Reports), Deadlines in 14 days (→ Calendar), My open tasks (→ Tasks; shows "Added this month" instead if the `tasks` table is missing) | Everyone |
| **My tasks** | The user's next six open tasks with priority and due label ("Today", "3 days late") | Everyone (empty with a hint if the `tasks` table is missing) |
| **Coming up this week** | Deadlines, tasks and bank holidays in the next 7 days (up to 8) | Everyone |
| **Needs attention** | Links: students with no workflow steps done, active students with no notes, placed students with no placement date | Everyone |
| **UK job boards** | Job sites as small buttons (open in a new tab) | Everyone |
| **Job market headlines** | Top three stories from the News cache; "See all" opens News | Everyone |
| **Overview tab** | Numbers in three groups: *Students* (Total, Active, Inactive, Added this month), *Outcomes* (Placed, Placement rate = placed ÷ total, Deadlines hit) and *Watch list* (Opted out, Defaulters, No contact); most link to Contacts with the matching filter. Then charts (Chart.js): placements and new students over the last 6 months, and students by status, course and package | Everyone |
| **Pipeline tab** | Workflow progress: the overall percentage, then each step with "done of total" and a bar (red under 40%, amber under 75%, green above), and the 1st/2nd/3rd notices sent. On the right: deadlines in the next 14 days and recently placed students | Everyone |
| **Activity tab** | The latest notes (student, note type, who wrote it and when), each with a **Delete** button (asks first; uses `actions/delete_note.php`, so staff can only delete notes on their own students). On the right: who is online now (when Settings → *Show who is online* is on; developers left out) and the newest students | Everyone |
| **Team tab** | Team totals (advisors, students, active, placed, placement rate) and the advisor leaderboard: the top 10 advisors by placements, then active students, with each advisor's placement rate | Bosses only |

**Layout of the Dashboard tab:** Key numbers run across the top. Below them is a main column (Ivy: needs attention when [Ivy](ivy.md) is on, My progress, My tasks, Custom cards, Students by detail) and, on the right, a rail (Coming up this week, Needs attention, UK job boards, Job market headlines). Under 1180px wide the rail moves under the main column. `dash_columns()` in `includes/dashboard_cards.php` decides which column a block goes in (`DASH_RAIL`).

The boss can hide and reorder the Dashboard tab's blocks per role in Settings → Dashboard. With nothing set, the order is as in the table above, with custom cards after Coming up this week. See [dashboard-cards.md](dashboard-cards.md).

**Scope:** bosses see the whole team's numbers. Everyone else (staff, managers, developers) sees only the students assigned to them. In the code this is `$isBoss`, `$whereC` and `$whereJ` (search for `SCOPING CLAUSES`).

## Files

| File | Role |
|---|---|
| `pages/Boss_dashboard.php` | Everything: queries at the top (blocks marked `STATS BLOCK 1…4` and `HOME WIDGETS`), HTML below, chart scripts at the end |
| `assets/css/dashboard.css` | Shared layout (also used by most other pages) |
| `assets/css/home.css` | The Dashboard tab's layout (numbers, main column, rail) and the Overview, Pipeline, Activity and Team tabs (`dt-` classes) |
| `assets/vendor/chartjs/` | Chart.js 4 (MIT), kept in the repository so the charts work without a CDN |
| `includes/bank_holidays.php`, `includes/news.php`, `includes/departments.php` | Optional helpers: loaded only if present, so a missing file empties a widget instead of breaking the page |
| `includes/app_settings.php` | `crm_setting('show_online_status')` |

## Data it reads and writes

- Reads `contacts`, `workflow`, `notes`, `users`, `tasks` (if present), the news cache and bank holidays.
- **Writes on every load:**
  - `users.last_login_time`, `last_ip_address`, `last_page_visited` for the current user;
  - `contacts.active = 0` for every placed, opted-out, defaulter, No Contact or deadline-reached contact (search for `$updateSql`). A second query (`$updateContactIfZero`) was meant to re-activate contacts but its condition only matches rows that are already active, so it never changes anything.
- The home widgets are inside a `try { … } catch (Throwable $e)` block: if anything fails there, the error is logged as "Dashboard widgets failed: …" and the widgets show empty, but the rest of the page still loads.

## Common edits

| To change… | Edit |
|---|---|
| The job boards in the strip | The `$job_sites` array: `[url, short label, colour, monogram, full name]` |
| Which numbers the Overview tab shows | The `$ovGroups` array at the top of the Overview tab; numbers come from `$stats` (`STATS BLOCK 1`) |
| Which blocks show, per role | Settings → Dashboard (no code). To add a block: capture it into `$dashBlocks` and add it to `DASH_SECTIONS` in `includes/dashboard_cards.php` |
| How many days "Deadlines" looks ahead | `INTERVAL 14 DAY` in the `$deadlineSoon` query |
| How long someone counts as "online" | `INTERVAL 15 MINUTE` in the `$onlineUsers` query |
| How many tasks show in My tasks | `count($myTasks) < 6` |
| The week-ahead length | `$weekEndYmd = date('Y-m-d', strtotime('+7 days'))` |
| The workflow step order in the completion chart | The `ORDER BY FIELD(w.step_name, …)` list (keep it the same as the step list on the student page; see [how-to.md](../how-to.md#change-the-workflow-steps)) |
| The colours or layout | `assets/css/home.css` and `assets/css/dashboard.css`; dark mode rules at the end of each |

After editing, sign in as a boss **and** as a staff member, because the two see different queries.

## Known limits and notes

- The page runs with `declare(strict_types=1)`. Wrap database values in `(string)` or `?? ''` before passing them to string functions: an empty value otherwise causes a 500 error (this caused the December 2026 live error).
- Several queries build SQL with `$conn->real_escape_string($username)` instead of prepared statements (`$whereC`). It is escaped, but new queries should use prepared statements.
- **Weekly notice:** the page still has a handler for bosses to save a weekly notice (`update_quote`, table `weekly_quotes`) and reads the latest one into `$quote`, but there is no form or display for it on the page. Either add them back or remove the handler.
- Because the dashboard changes `contacts.active` on load, numbers can change after someone simply opens it.
- History: the December 2026 redesign removed the Candidate resources and Quick links boxes; the useful links moved to the [News page](news.md).
