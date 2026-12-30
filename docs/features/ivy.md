# Ivy

Ivy is the CRM's assistant. It points out the students who need a look, says why, and suggests one next step. On a student's page it also gives a short summary, the roles past students on the same course were placed in, and a check-in message to adapt.

Ivy is **off** until a boss turns it on in **Settings → System → Ivy**.

## Where Ivy gets its information

- Ivy only uses this CRM's own database. **It never connects to the internet**, and it sends nothing anywhere. Nothing is sent to an AI service.
- Ivy **learns from your history**: it relearns from the database every 6 hours, or straight away with **Relearn now** in Settings. It learns:
  - **When a student has "gone quiet".** Ivy looks at the gaps between notes for students your team went on to place. It uses the gap that 80% of those were no longer than, kept between 7 and 45 days. This needs notes on at least 10 placed students. Until then Ivy uses 14 days, and Settings says so.
  - **The usual time to placement on each course:** the median number of days from start to placement. A course needs at least 5 placed students with both dates.
  - **The roles students on each course were placed in**, from the placed job title. Only job titles and counts are kept.
- What Ivy learned is saved as a few numbers in `config/data/ivy_learned.json`. This file is only on the server: it isn't in git, browsers can't open it, and the automatic deploy never touches it. It contains no names or notes. Deleting it is safe, because Ivy relearns.
- Ivy only reads from the database: it adds no tables and changes no records. It only reads note **dates**, never their text.

## What it checks

Ivy checks students who aren't placed or opted out, and who are active or whose deadline passed in the last 30 days.

| Label | When |
|---|---|
| Deadline passed | The end date has passed (high) |
| Deadline soon | Deadline in 14 days or less (high if 7 or less) |
| Overdue tasks | Open tasks for the student with a due date before today |
| Gone quiet | Longer than the learned gap since the last note (high if more than double) |
| No notes yet | No notes at all, more than 7 days after the start |
| Marked No contact | The No Contact switch is on |
| Behind usual pace | More than 25% longer since the start than the course's usual time to placement |
| No CV | No file that looks like a CV, and no CV version |
| Missed payment, Failed exam | The no-guarantee details are set |

Each label adds to the student's priority: high 30, medium 15, low 5, plus up to 14 more the closer the deadline is. The dashboard lists the most pressing students first. Hover over a label to see the reason.

The **next step** comes from the most pressing label. If nothing is flagged, it is the student's next workflow step.

## Where it shows

- **Dashboard → Ivy: needs attention:** the 8 most pressing students. Bosses see everyone, and everyone else sees their own students. Bosses can move or hide the block for each role in Settings → Dashboard.
- **Student page → Ivy panel** (above Contact Information):
  - the summary;
  - what needs attention and the next step;
  - **Roles to look at**;
  - **Draft a check-in message**, which you can copy and adapt. Ivy never sends anything.

Ivy's suggestions support the advisor's judgement and don't replace it.

## For developers

- `includes/ivy.php`:
  - `ivy_learn()` learns and `ivy_assess()` checks a student. Both are pure functions, tested in `tests/ivy/ivy_test.php`.
  - `ivy_model()` caches what was learned.
  - `ivy_students()` reads the database.
  - `ivy_attention()` is for the dashboard and `ivy_for_contact()` for the student page.
- The values are set as constants at the top of the file, for example `IVY_QUIET_STANDARD`, `IVY_MIN_STUDENTS` and `IVY_PACE_FACTOR`.
- The test fails if `includes/ivy.php` ever contains a network call.
- The logo files are in `design/ivy/`. The copies the CRM uses are in `assets/img/ivy/`.
