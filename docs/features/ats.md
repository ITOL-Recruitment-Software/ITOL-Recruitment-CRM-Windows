# ATS CV Checker

`pages/ATS_dashboard.php` (**ATS System** in the menu). Every role can use it.

The ATS CV Checker (**ATS System** in the CRM menu) compares a candidate's CV with a job advert. It gives the advisor a verdict, the evidence behind it, a coaching plan, a message for the candidate and interview questions.

The report supports the advisor's judgement; it doesn't replace it. It only reads the text of the CV and the advert, so experience described in other words can be missed.

## For advisors

### 1. Candidate & CV

- Search for the candidate by name or email. Staff only see candidates assigned to them; managers, developers and bosses see everyone (`ats_load_contact()` in `includes/ats.php`).
- The student's **current CV** ([CV versions](cv-versions.md)) loads automatically. Without one, the CV-looking file most recently uploaded to their record (PDF, Word `.docx` or `.txt`) loads. Pick another file from the list, drop a file in, or paste the text.
- **Check the CV text box.** A scanned PDF has no text: paste the CV text instead. Old `.doc` files can't be read; save them as `.docx` or PDF.
- You can check a CV without linking a candidate, but then the report can only be printed, not saved.
- From a candidate's record, **ATS check** opens the checker with the candidate already selected.

### 2. Job

- Enter the job title and employer, and paste the **whole** advert, including the requirements or person specification.
- The line under the advert shows how many essential, desirable and duty lines were found. If it finds no essential lines, paste more of the advert.
- **Add AI insights** appears only if AI has been set up (see below).

### 3. Report

| Part | What it tells you |
|---|---|
| Score and verdict | **Shortlist**, **Coach first** or **Not ready for this role**, with the next action and a confidence level |
| Breakdown | Requirements 45%, Skills 20%, Experience 15%, Qualifications 10%, CV quality 10% |
| Overview | Why this verdict, points to check, strengths with CV evidence, concerns, experience and gaps, skills, qualifications |
| Requirements | Every line of the advert marked **Met**, **Partly** or **Missing**, with the matching CV line. Filter to the missing ones |
| Coaching | A prioritised plan, an editable message for the candidate (copy, or open in email), and ATS keywords |
| Interview prep | Questions to probe partly-met and missing criteria, neutral questions about gaps, and a strength question |
| CV quality | 16 checks for UK CVs, including personal data that shouldn't be there (date of birth, marital status, NI number) |
| AI insights | Only if AI was used: a summary that understands synonyms, stronger bullet examples, and an alternative candidate message |

**Save to candidate record** keeps the report on the candidate's record. Previous checks are listed in step 1 and can be reopened. **Print / PDF** prints every section.

How to read it:
- "Missing" means the CV doesn't *show* it. Ask the candidate: the experience often exists but isn't on the CV.
- Employment gaps are flagged with neutral questions. Gaps often have good reasons (study, caring, health). Never assume.
- Only advise adding skills and experience the candidate really has.
- Don't ask about or record age, health, family plans, religion or other protected characteristics.

## For administrators

### Database (required for saving reports)

Saving needs one new table. Review it, then run it on **staging first**, then on production:

```bash
mysql -u <user> -p <database> < database/migrations/2026_12_17_create_ats_reports.sql
```

It only creates `ats_reports`; it doesn't change existing tables or rows. Until it's run, the checker still works but shows "Saving is not set up yet".

The table stores the job title, employer, advert text, scores and the report, which quotes short CV lines as evidence. It doesn't store the CV; that stays in the candidate's files. Saved reports are personal data: include them in the CRM's retention and subject-access processes.

Rollback: `DROP TABLE ats_reports;` (this deletes all saved reports).

### AI insights (optional)

AI is **off** unless `config/.env` contains an OpenRouter key:

```ini
OPENROUTER_API_KEY=sk-or-...
# optional:
ATS_AI_MODEL=openrouter/free
ATS_AI_DATA_COLLECTION=deny
```

- The key stays on the server (`actions/ats_ai.php`); the browser never sees it.
- Before the CV is sent, the server removes the candidate's name, email addresses, phone numbers, links, postcodes, NI numbers and dates of birth.
- `ATS_AI_DATA_COLLECTION=deny` (the default) tells OpenRouter to use only providers that don't store or train on prompts. Some free models have no such provider. If AI then fails, choose a paid model for `ATS_AI_MODEL` rather than switching to `allow`.
- Each user is limited to 10 AI checks per 10 minutes.
- Using an external AI service to process candidate CVs should be covered by the organisation's privacy notice and data processing records (UK GDPR).

### Files

| File | Purpose |
|---|---|
| `pages/ATS_dashboard.php` | Page and layout |
| `assets/js/ats-engine.js` | Analysis engine (runs in the browser; unit-tested) |
| `assets/js/ats.js` | Page behaviour |
| `assets/css/ats.css` | Styles, including print |
| `actions/ats_contacts.php` | Candidate search, CV files, previous reports |
| `actions/ats_report_save.php`, `actions/ats_report_get.php` | Save and load reports |
| `actions/ats_ai.php` | Optional AI insights |
| `includes/ats.php` | Shared login, access and JSON helpers |
| `tests/ats/` | Engine tests (`npm test`) |

The engine version saved with each report is `ATS_ENGINE_VERSION` in `includes/ats.php`.

The PDF and Word readers load from cdnjs (pdf.js 3.11.174, mammoth 1.6.0), so the CRM pages need internet access to read PDF and `.docx` files. Pasting text always works.

## Common edits

| To change… | Edit |
|---|---|
| Score weights, verdict thresholds, skills and qualification lists | `assets/js/ats-engine.js`; run `npm test` afterwards, and bump `ATS_ENGINE_VERSION` in `includes/ats.php` if reports would change |
| The 16 CV-quality checks | `assets/js/ats-engine.js` |
| The AI rate limit (10 per 10 minutes) | The `Rate limit` block at the top of `actions/ats_ai.php` |
| What is removed from a CV before it is sent to AI | `actions/ats_ai.php` |
| The AI model or data policy | `ATS_AI_MODEL`, `ATS_AI_DATA_COLLECTION` in `config/.env` ([setup-local.md](../setup-local.md#every-setting-the-code-reads)) |

## Known limits and notes

- The ATS page has its own copy of the session and role checks at the top; the JSON endpoints use `includes/ats.php`.
- A comment in `includes/ats.php` says the `contacts` table has no `job_title` column; it does in the test database. The ATS uses `SELECT *`, so it works either way.
