# App-wide debug review, 22 December 2026

How the app was checked:

- Every page was loaded as a boss, as a staff member and signed out, and the PHP error log was read after each run.
- Each page's tabs, popups and filters were clicked through in a browser.
- Every action and API endpoint was checked for sign-in, CSRF protection, staff limits and unsafe SQL or HTML.
- The app was also checked without the optional tables, and for PHP 8.1 compatibility.

## Fixed

| Severity | Where | Problem |
|---|---|---|
| High | `pages/Boss_dashboard.php` | The page runs in strict mode, so an empty field crashed it with a 500 error. Examples: a student with no start date or no assigned advisor, or a note with no text. **This is the most likely cause of the live dashboard error.** |
| High | `pages/contact_preview.php` | The same crash for a file with no name or a note with no text. The delete-file button's text is now escaped properly. |
| High | `pages/Boss_dashboard.php`, `pages/ATS_dashboard.php` | Users with the Manager or Developer role saw "Access denied" or were sent back to the login page. |
| High | `actions/update_workflow.php` | Staff could change workflow steps on other advisors' students. |
| Medium | `actions/add_file.php` | Staff could upload files to other advisors' students. |
| Medium | `pages/create_contact.php` | No CSRF check. |
| Medium | `actions/uploads/.htaccess` | Uploaded CVs could be opened by direct link without signing in. They are now served only through the download page, which needs a sign-in. |
| Low | `.htaccess` | cPanel `error_log` files could be read from the web. |
| Low | `pages/Boss_dashboard.php` | Staff could change the weekly notice. It's now bosses only. |
| Low | `pages/contacts.php`, `pages/ExportContacts.php` | A changed link such as `?search[]=x` caused a 500 error. Removed several PHP warnings. |
| Low | All pages | The default profile picture was missing (`assets/img/ProfileLogo.jpg`). |
| Low | `middleware/Middleware.php`, `actions/save_application.php`, `api/gemini-chat.php` | Wrong function name or file path: each would have crashed if called. |

## Decisions for the team (not changed)

- **Staff can open any student's page and files** if they have the link. The lists, ATS and exports are already limited to their own students. Should the student page and file downloads be limited too?
- **The Manager role is inconsistent:**
  - on Contacts and ATS, managers see everyone and can edit anything;
  - on the dashboard, they see only their own students;
  - Edit Contact is bosses only.
- **The dashboard updates the contacts table on every load.** One of the two queries does nothing.
- **Unused old files that could be deleted:**
  - `process/process_support.php`;
  - `atsSystem/apply.php`, which is public, accepts uploads and depends on a table that doesn't exist;
  - `Show.php`, `partials/task_table.php` and `system/log_activity.php`.
- **Login and logout have no CSRF protection.** The risk is low.
