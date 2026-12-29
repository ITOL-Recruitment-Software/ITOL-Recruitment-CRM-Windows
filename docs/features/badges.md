# Streaks, badges and targets

Settings → **Targets & badges** (`settings.php?tab=badges`, boss only). Code: `includes/badges.php` (working out), `includes/badges_ui.php` (markup), `actions/badges_seen.php`, `assets/js/badges.js`, `assets/css/badges.css`, artwork in `assets/img/badges/`. Tables: `badge_settings`, `advisor_targets`, `advisor_badges` (created automatically, or by `database/migrations/2027_01_05_badges.sql`).

**Off until the boss turns it on.** While off, the dashboard and Reports look exactly as before. Everything is worked out from notes, tasks and students already in the CRM, which are only read.

## What advisors see

- A **My progress** card at the top of the Dashboard tab, for anyone with students assigned or a target:
  - all badges, earned ones in colour (with "×3" for monthly badges earned more than once) and locked ones greyed out, with their progress on hover ("Locked: 12 of 20 days");
  - **Notes streak** (and their best), **Follow-up streak**, and this month's placements against their target, with a progress bar.
- When they earn a badge, a **New badge!** pop-up the next time they open the dashboard, and an alert (type `badge_earned`, which they can switch off in alert preferences). **Nice!** closes it for good.
- The first time someone is checked, badges they already deserve from past work are recorded quietly, without a pop-up or alert.

## Streaks

Both count **working days only**: weekends and bank holidays (`includes/bank_holidays.php`) neither break nor add to them. Today never breaks a streak, because the day isn't over.

- **Notes streak:** working days in a row on which they wrote a note (`notes.created_by`). The boss can choose to ignore notes under 2, 3, 5 or 10 words, so blank or one-word notes don't count.
- **Follow-up streak:** working days in a row on which every task on their list due that day was done on time (completed on or before the due date). Days with no tasks due are skipped.

## Badges

| Badge | Earned when | How often |
|---|---|---|
| First placement | A student assigned to them is Placed | Once |
| Target met | Their placements this month (by placement date) reach their monthly target. Last month is also checked. | Every month |
| Quick responder | 10 new students in a row got a first note within 24 hours of being added | Once |
| Note keeper (bronze, silver, gold) | A notes streak of 5, 20 or 50 working days | Once each |
| Clean slate | Every task due in a whole month (one that has ended, with at least one task) was done on time | Every month |
| Fast placer | A student placed within 60 days of their start date | Once |

The boss can untick any badge: it is no longer awarded and is hidden everywhere. Badges already earned stay stored.

## Settings → Targets & badges

- **Turn on streaks and badges**.
- **Staff can see each other's badges**: off, staff see only their own row in Reports. Bosses and managers always see the whole team.
- **Short notes**: every note counts, or ignore notes under N words.
- **Badges**: tick the ones to award.
- **Monthly placement targets** for each advisor (users with students assigned). Blank or 0 = no target.

Changes are written to the audit log (`badges.settings`, `badges.target`).

## Reports

When badges are on, Reports has a **Team targets and badges** table (`#badges`): each advisor's placements this month, target, notes streak (and best), follow-up streak and earned badges.

## Database

| Table | Columns | Notes |
|---|---|---|
| `badge_settings` | `name` (key), `value`, `updated_by`, `updated_at` | `enabled`, `team_visible`, `min_note_words`, `off` (badges turned off, comma-separated). No rows = off. |
| `advisor_targets` | `username` (key), `monthly_target`, `updated_by`, `updated_at` | |
| `advisor_badges` | `username`, `badge`, `period` (`''` or `YYYY-MM`), `earned_at`, `seen_at` | Key: username, badge, period. A `_started` row marks that the advisor has been checked once. |

Rollback (removes targets and earned badges only): `DROP TABLE advisor_badges, advisor_targets, badge_settings;`
