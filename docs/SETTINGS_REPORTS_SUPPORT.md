# Settings, departments, Reports, Support, theme and icons

**Deploying:** run `database/migrations/2026_12_22_departments_support_audit.sql` on staging, then live. It is safe to run more than once. It adds:

- `users.department`;
- the `support_tickets` and `support_ticket_replies` tables;
- the `audit_log` table.

If the CRM already had a `support_tickets` table from the earlier Contact Support form, also run `database/migrations/2026_12_23_upgrade_old_support_tickets.sql`. The first update leaves an existing table as it is; this one adds the missing columns and keeps the old tickets. Both are safe to run more than once, so running both everywhere is fine.

Until it runs, the pages still work: the Department column and filters are hidden, Support says it isn't set up yet, and nothing is written to the audit log.

## Settings (bosses only)

- **Users tab**
  - Add, edit, deactivate and delete users. Edit covers email, role, department and an optional new password.
  - Filter by role, department and status, or search by name or email.
  - Safeguards: you can't demote, deactivate or delete yourself, and the last active boss can't be removed.
- **Departments:** Management, Recruitment, Mentor or Developer. They are shown as coloured pills and avatars, with a count per department.
- **System tab**, switches saved in `config/data/settings.json`:
  - **Maintenance mode:** everyone except bosses sees a "closed for maintenance" page.
  - **Allow staff exports:** staff can export their own contacts and reports. Bosses can always export everything.
  - **Show who is online:** shows or hides "Staff Online Now" on the dashboard and in Settings.
- **Security tab**
  - The audit log switch, plus the last 15 sign-ins and the last 20 Settings changes.
  - The old fake switches (email/SMS notifications, 2FA, auto-assign and others) were removed, because nothing used them.

## Reports

- Filters: dates, staff member, department, course, package and guarantee.
- KPI cards, then charts: monthly enrolments vs placements, courses, and the workflow funnel.
- A sortable staff performance table.
- "Needs attention" lists: deadlines in the next 14 days, no contact, and stuck for more than 21 days.
- Every table exports to Excel through `pages/ReportsExport.php`.
- Staff only ever see their own contacts.
- Dates filter by enrolment date; the placement trend line uses the placement date.

## Support

- Tickets are saved in the CRM. Staff raise tickets and follow their own.
- Bosses get an inbox where they can filter, reply and set the status: Open, In progress, Resolved or Closed.
- If the person who raised a ticket replies after it was resolved, it reopens.
- The API is `actions/process_support.php`.

## Light and dark mode

- The sun/moon button in the top bar switches themes. The choice is saved on that computer; the first visit follows the Windows setting.
- `includes/ui.php` (`crm_head_assets()`) loads the theme on every page.
- Shared dark styles live in `assets/css/theme.css`; page-specific dark styles live at the end of each page's stylesheet.

## Icons

- The old Bootstrap Icons CDN is replaced by local Lucide icons in `assets/css/icons.css`. The markup is unchanged (`<i class="bi bi-NAME">`).
- To add an icon, map its Bootstrap name to a Lucide name in `tools/icons/map.json`, then run:

```bash
npm i --no-save lucide-static@1.94.0 && node tools/icons/build.js
```

## Login

- Removed: the HubSpot and Microsoft buttons, the "Keep me signed in" box (it did nothing), and the dead footer links.
- Wrong-password messages now show.
- The field is labelled Username, and the show-password button works.
