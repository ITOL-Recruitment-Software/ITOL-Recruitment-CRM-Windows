# Workflow steps, message templates and date reminders

Three things the boss sets up in Settings. Until they do, the CRM behaves exactly as before.

| Feature | Where it is set up | Where it shows | Code |
|---|---|---|---|
| Workflow steps | Settings → Workflow & messages | Student page, Workflow Progress | `includes/workflow_steps.php` |
| Message templates | Settings → Workflow & messages | Student page, **Message** button | `includes/message_templates.php`, `assets/js/message-templates.js` |
| Date reminders | Settings → Custom fields → Edit a date field → Reminder | The bell (Notifications) | `includes/date_reminders.php` |

Tables (created automatically, or by `database/migrations/2027_01_02_workflow_templates_reminders.sql`): `workflow_step_templates`, `message_templates`, `custom_field_reminders`. Nothing existing is changed.

## Workflow steps

- With nothing stored, every student has the CRM's usual 10 steps (`CRM_DEFAULT_WORKFLOW_STEPS`). The boss's first change copies them into `workflow_step_templates`, then applies the change.
- The boss can **add** a step, **hide** or **show** one, **move** it up or down, and limit it to some **courses** (none ticked = every course).
- **Progress is kept.** Each student's ticks stay in the existing `workflow` table, saved by step name. Settings never changes or deletes them. A hidden step's ticks come back if it is shown again.
- **No renaming**, because progress is saved by name. To rename, hide the old step and add the new one.
- The student page shows the steps for the student's course (`wf_step_names_for()`). The percentage counts the shown steps only.
- For a student opened for the first time, rows are created for their steps (as before, all incomplete). For a step added later, the row is created the first time someone ticks it (`actions/update_workflow.php`), and only if the student's course has that step.
- Reports' pipeline and the dashboard's step chart keep counting the usual 10 steps.
- Settings shows how many students have done each step.

## Message templates

- The boss writes templates: a name, an optional subject (for emails), the message, and optionally the courses it is for.
- Fill-ins are written in braces, and case and spacing don't matter: `{first name}`, `{surname}`, `{full name}`, `{course}`, `{package}`, `{company}`, `{profile id}`, `{email}`, `{phone}`, `{start date}`, `{deadline}`, `{advisor}` (the student's advisor), `{my name}` (whoever copies it), `{today}`, and any custom field by its name, such as `{Visa expiry}`. In the popup, the fill-in buttons insert at the cursor.
- Settings warns when a template uses a fill-in that doesn't exist; it is left as typed.
- On the student page (only if there are templates for that course), **Message** opens the templates already filled in. The text can be edited, then:
  - **Copy message** copies the message.
  - **Open in email** opens the email app with the subject and message (only if the student has an email address).
- A fill-in with no value for the student is left blank, and the popup says so.
- The CRM sends nothing itself, and nothing is saved when a message is copied.

## Date reminders

- In Settings → Custom fields, editing a **date** field shows **Reminder**: "Alert the advisor N days before the date" (1–365, empty = off), and **Tell bosses too**.
- Each advisor gets an alert in the bell for each of their **active** students whose date is between today and N days ahead, such as "Visa expiry in 12 days: Ben Okafor". The link opens the student.
- With **Tell bosses too**, bosses get the alert for every student, with the advisor's name.
- There is one alert per student and date. If the date changes, a new one arrives.
- Alerts are made by the reminder sweep (`notify_sweep()`, at most every 15 minutes per user). Each user can switch them off in Notifications → Preferences under **Date reminders** (`student_date`).
- A field that is hidden or no longer a date field stops reminding. At most 50 alerts are made per field per sweep.

## Permissions

Only the boss can open Settings. Message and workflow ticking on the student page follow the existing rules: staff only for their own students, and managers, developers and bosses for any student.

## Tests

`php tests/workflow-messages/workflow_messages_test.php` (in CI).
