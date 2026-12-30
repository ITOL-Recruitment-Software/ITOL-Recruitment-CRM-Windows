# Overview: what the CRM does

The ITOL Recruitment CRM is where the recruitment team keeps track of students (called **contacts** in the CRM) from enrolment to job placement. Each student is assigned to a recruitment advisor, who works through a set of workflow steps with them (welcome email, CV, calls, LinkedIn, mock interview…) until they are placed in a job or their deadline passes.

The CRM runs in a web browser at `crm.itonlinelearning.com`, or in the ITOL Recruitment CRM Windows app, which shows the same CRM in its own window.

## Main features

| Feature | What it is for |
|---|---|
| **Dashboard** | The home page after signing in: today's tasks, the week ahead, things that need attention, headline numbers and charts. |
| **Contacts** | The list of students, with search and filters, and separate tabs for students with and without a placement guarantee. Bosses add new students here. |
| **Student page** (contact preview) | Everything about one student: details, dates, guarantee status, placement, workflow progress, notes, files, notices sent. |
| **ATS System** | Checks a student's CV against a job advert and produces a report with a verdict, gaps, coaching tips and interview questions. |
| **Reports** | Team numbers over a date range: enrolments, placements, courses, workflow funnel, staff performance and lists that need attention. Exports to Excel. |
| **Tasks** | Each person's to-do list. Bosses can give tasks to anyone. |
| **Calendar** | Deadlines, start dates, placements, task due dates and UK bank holidays on a month or agenda view. |
| **News** | Job-market and further-education news, plus useful links for candidates. |
| **Notifications** | The bell at the top of every page: new tasks, deadlines coming up, placements, support replies. Pops up in Windows when using the app. |
| **Support** | Staff raise support tickets; bosses answer them. |
| **Settings** (bosses only) | Users, departments, CRM-wide switches (maintenance mode, staff exports, who's online), and the security log. |

## Roles

Every user has a role in `users.role`: **staff**, **manager**, **boss** or **developer**. The CRM mostly distinguishes **boss** from everyone else, and limits **staff** to the students assigned to them.

What each role can actually do, as the code stands on 22 December 2026:

| Area | Staff | Manager | Developer | Boss |
|---|---|---|---|---|
| Sign in, Dashboard | Own students' numbers | Own students' numbers | Own students' numbers | Whole team, plus staff leaderboard |
| Contacts list | Own students only | **Everyone's** students, but no Filters button | **Everyone's** students, but no Filters button | Everyone's, can filter by advisor |
| Add New Contact, Edit Contact | No | No | No | Yes |
| Open a student's page | Any student, if they have the link (see Notes) | Any | Any | Any |
| Change a student's status, workflow, notes, files, socials, notices | Own students only | Any student | Any student | Any student |
| Guarantee refund given (Guarantee tab) | No | No | No | Yes |
| Export contacts / reports | Only if Settings → *Allow staff exports* is on, and only their own | Same as staff | Same as staff | Always, everything |
| ATS System | Own students | Everyone | Everyone | Everyone |
| Reports | Own students | Own students | Own students | Whole team, filter by staff and department |
| Tasks | Own list, can only assign to themselves | Same as staff | Same as staff | Everyone's tasks, can assign to anyone |
| Calendar | Own students and tasks | Same as staff | Same as staff | Everyone, or one chosen staff member |
| Support | Own tickets | Own tickets | Own tickets | Inbox of all tickets, reply, set status |
| Notifications | Own | Own | Own | Own, plus weekly team summaries |
| Settings | No | No | No | Yes |
| Use the CRM during maintenance mode | No | No | No | Yes |
| Server checks in the desktop debug window | No | No | Yes | No |

**Notes on roles (inconsistencies found in the debug review, not yet decided):**

- **Managers are treated differently on different pages.** On Contacts, ATS and the student-page actions they act like bosses (see and change everyone). On the Dashboard, Reports, Tasks, Calendar and exports they act like staff (own students only). Edit Contact and Add New Contact are bosses only. See [DEBUG_REVIEW_2026-12-22.md](DEBUG_REVIEW_2026-12-22.md).
- **Developers** are treated like managers almost everywhere. The only extra is the server diagnostics in the desktop app's debug window. The Settings page cannot give or keep the developer role; it is set in the database (see [how-to.md](how-to.md#give-someone-the-developer-role)).
- **Any signed-in user can open any student's page and download their files** if they have the link. Lists, ATS and exports are limited to the user's own students. Whether to limit the student page too is an open decision.
- Some older actions read the role saved in the session at sign-in, while the pages read it fresh from the database. After changing someone's role, ask them to sign out and in again. See [security.md](security.md#roles-and-where-they-are-checked).
- Role names are compared in lower case almost everywhere, but `pages/contacts.php` and `pages/contact_preview.php` compare them exactly (`'boss'`, `'staff'`). Keep roles stored in lower case (Settings does this).

## Glossary

| Term | Meaning in the CRM | Where it is stored |
|---|---|---|
| **Contact** / **student** / **candidate** | A person on an ITOL course whom the team helps into work. The pages say "contact"; reports and notifications say "student"; the ATS says "candidate". Same thing. | `contacts` table |
| **Advisor** / **assigned user** | The staff member responsible for a student. Staff only see their own students. | `contacts.assigned_user` (a username) |
| **Profile ID** | The student's ID from the training system. Required when adding a contact. | `contacts.profile_id` |
| **Enrolled date** | When the student enrolled on the course. Reports filter by this date. | `contacts.enrolled_date` |
| **Start date** | When the student started. Used for "new contacts this month", the guarantee clock and the Contacts date filter. | `contacts.start_date` |
| **Deadline** | The date by which the student should be placed. Everywhere the CRM says "deadline" it means `end_date`. | `contacts.end_date` |
| **Deadline reached** | A flag set when the deadline has passed. It is set when someone opens the Reports page (for the students in that view), and when a student's page is opened on the deadline day. It also makes the student inactive. | `contacts.deadline_reached` |
| **Placed** | The student has started a job. Switching *Placed* on asks for the placement date. | `contacts.placed_transitioned = 'Placed'`, `contacts.placement_date` |
| **Not placed** | Anything other than `'Placed'`. In the data this can be empty, `NULL`, `'Pending'` (switched off again) or `'Not Placed'`. | `contacts.placed_transitioned` |
| **Active / inactive** | Whether the advisor is still working with the student. A student becomes inactive automatically when placed, opted out, a defaulter, marked *No Contact*, or past their deadline. | `contacts.active` |
| **Opted out** | The student no longer wants help. | `contacts.opted_out` |
| **Defaulter** | The student stopped paying. | `contacts.defaulter` |
| **No Contact** | The advisor can't reach the student. | `contacts.NoContact` |
| **Guarantee** | Students on a guaranteed package get a refund if they aren't placed within 12 months of their start date. The student page shows "N months remaining", "Eligible for refund", "Refund given" or "Placed – No refund". | `contacts.guaranteed` (1/0), `contacts.refund_given` |
| **No-guarantee student** | A student enrolled without a guarantee. The CRM records why (missed payment, failed exam, other reason) and how long they took to pass the course. | `contacts.Exams_Passed_Date`, `Payment_Missed`, `Faild_Exam`, `Guarantee_Other_Reason` |
| **Time taken** | For no-guarantee students: exam passed date minus enrolled date, in months and days. Calculated, never stored. | [features/contacts.md](features/contacts.md#no-guarantee-tracking) |
| **Package** | What the student bought: Placement, Amazon, WorkShop or CV. | `contacts.package` |
| **Course** | The course code, such as BA, CIPD, Coding, Data, AI_Engineer, PRINCE2. | `contacts.course` |
| **R&R received** | Whether the student's "R&R" has been received (a flag set when the contact is added; also a workflow step). The abbreviation isn't expanded anywhere in the code. | `contacts.rr_received` |
| **Notices** | 1st, 2nd and 3rd notices sent to the student (ticked on the student page). | `contacts.first_notice`, `second_notice`, `third_notice` |
| **Workflow steps** | The ten standard steps for each student: Welcome Email, R&R Received, Intro Call, CV Done, 2nd Call, CV Tailoring Call, 3rd Call, LinkedIn, Job Links, Mock Interview. Each is complete or incomplete. Created the first time the student's page is opened. | `workflow` table |
| **Stage** | On Reports: the first workflow step that isn't complete yet. | calculated in `includes/reports_data.php` |
| **Stalled** / **no progress** | An active student with no workflow step complete. Shown on the dashboard and in weekly notifications. | calculated |
| **Stuck** | On Reports: an active, not placed, not opted-out student whose workflow hasn't changed for 21 days or more. | calculated (`RP_STUCK_DAYS`) |
| **ATS** | Applicant Tracking System: the software employers use to filter CVs. The CRM's **ATS System** page checks a CV against a job advert the way such software would. | [features/ats.md](features/ats.md) |
| **Weekly notice** | A message from the bosses. The dashboard code can still save one (bosses only) but no longer shows a form or the notice; see [features/dashboard.md](features/dashboard.md#known-limits-and-notes). | `weekly_quotes` table |
| **Department** | A staff member's team: Management, Recruitment, Mentor or Developer. | `users.department` |
| **Maintenance mode** | A Settings switch that closes the CRM to everyone except bosses. | `config/data/settings.local.json` |
| **Desktop-only mode** | A server setting that makes the CRM refuse web browsers and open only in the Windows app. | `config/.env`, [desktop-only.md](desktop-only.md) |
