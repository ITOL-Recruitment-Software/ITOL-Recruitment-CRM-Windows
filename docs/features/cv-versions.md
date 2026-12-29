# CV versions

Code: `includes/cv_versions.php`, `actions/cv_versions.php`, `pages/cv_compare.php`, `assets/js/cv-versions.js`, `assets/js/cv-compare.js`. Tables: `cv_versions`, `ats_report_cv` (created automatically, or by `database/migrations/2027_01_04_cv_versions.sql`). Files and ATS reports already in the CRM are not changed. Until someone marks a file as a CV, the student page and the ATS check work as before.

## On the student page

- **Upload File** has a **This is a CV** tick box. It is ticked for you when a PDF, Word or text file has "CV", "resume" or "curriculum" in its name. Ticked, the file becomes the student's newest CV version and their **current** CV.
- In **Uploaded Files**, a CV shows a "CV v2" label. A PDF, Word or text file that isn't a CV has a **Mark as CV** button.
- The **CV versions** card lists every CV, newest first: version, date, whether it is the current CV, and the best ATS score it got (with the number of checks).
  - **ATS check** opens the checker with that version loaded.
  - **Make current** chooses which CV the ATS check loads first.
  - **Remove** stops treating the file as a CV. The file stays on the student. Version numbers are not reused.
  - Tick two CVs and press **Compare** to see them side by side.
- If no CV is marked current, the newest one counts as current.
- Deleting a file also removes it from the CV versions.
- Who can change them: the same rule as files. Staff only for students assigned to them; managers, developers and bosses for any student.

## Compare

`cv_compare.php?id=<student>&a=<file>&b=<file>`. The older version is on the left. Lines only in the older CV are red and crossed out; lines only in the newer one are green. **Show changes only** hides the lines that are the same. The summary shows how many lines were added, removed and kept, and the change in best ATS score when both versions have been checked.

- The text is read in the browser, as in the ATS check: PDF with pdf.js, Word `.docx` with mammoth, plain text as it is. Old `.doc` files can't be compared, and a scanned PDF has no text.
- Lines are compared whole, ignoring extra spaces and blank lines (`cv_diff_lines()` in PHP and the same method in `cv-compare.js`). A reworded line shows as one removed and one added.
- Nothing is saved. Staff only see their own students.

## In the ATS check

- The checker loads the current CV first (or the one asked for with `&file_id=`), then a file that looks like a CV, then the newest file.
- The file list shows each version ("v3 (current) · Ben_CV.pdf").
- When a report is saved, the CRM records which file was scored, if the CV came from the student's files. Pasted or dropped-in text has no file. The saved checks list shows "CV v3", and the CV versions card shows the best score of each version. Reports saved before this feature show no version.

## Database

| Table | Columns | Notes |
|---|---|---|
| `cv_versions` | `file_id` (key), `contact_id`, `version`, `is_current`, `added_by`, `added_at` | One row per file marked as a CV. No row: not a CV. |
| `ats_report_cv` | `report_id` (key), `file_id` | Which file an ATS report scored. |

Rollback (files and ATS reports stay): `DROP TABLE ats_report_cv, cv_versions;`
