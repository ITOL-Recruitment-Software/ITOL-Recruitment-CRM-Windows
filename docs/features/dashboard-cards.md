# Dashboard layout and custom cards

Settings → **Dashboard** (`settings.php?tab=dashboard`, boss only). Code: `includes/dashboard_cards.php`. Tables: `dashboard_layouts`, `dashboard_cards` (created automatically, or by `database/migrations/2027_01_03_dashboard_cards.sql`). Until the boss changes something, every role sees the standard dashboard, exactly as before.

## Layout per role

- Pick a role (Boss, Manager, Staff, Developer), then **Hide** or **Show** each block of the Dashboard tab and move it up or down.
- The blocks are: Key numbers, My tasks, Coming up this week (with the Needs attention links), Custom cards, Students by detail, UK job boards, and Job market headlines (`DASH_SECTIONS`).
- Key numbers always run across the top. Coming up this week (with Needs attention), UK job boards and Job market headlines go in the right-hand rail; the other blocks go in the main column. In each column the blocks keep the role's order.
- **Back to the standard layout** removes that role's layout.
- Only the Dashboard tab changes. Overview, Pipeline, Activity and Team stay as they are.
- A role with nothing stored, or one not in the list, sees the standard layout. Blocks added in a later version appear in their standard place.

## Custom cards

- A card counts students by a custom field and lists the first five, linking to each student. For example:
  - **Date fields:** date has passed, today, in the next 7/30/90 days, this month, next month. Students are listed with their date, soonest first.
  - **Choice fields** (dropdown, yes/no, tick several): is a given answer, with a "See all in Contacts" link that uses the Contacts custom field filter.
  - **Any field:** filled in, or not filled in. "Not filled in" only counts students on the courses the field is for.
- Each card has a title, a colour, the roles it shows to (none ticked = every role), and whether to include students who aren't active (off by default: active students only).
- Bosses count every student. Everyone else counts only the students assigned to them, like the rest of the dashboard.
- A card whose custom field is hidden or deleted stops showing.
- Cards can be edited, hidden and reordered. There can be at most 30.

## For developers

- In `pages/Boss_dashboard.php`, each block of the Dashboard tab is captured with `ob_start()` into `$dashBlocks[key]`. Then `dash_columns()` splits the blocks, in the order from `dash_sections_for()`, into the top row, the main column and the rail (`DASH_RAIL`). To add a block, capture it under a new key and add the key to `DASH_SECTIONS`.
- `dash_sections_for()` and `dash_cards_for_user()` never throw. On any problem the dashboard is standard and shows no cards.

Tests: `php tests/dashboard-cards/dashboard_cards_test.php` (in CI).
