-- ATS (CV vs job) reports saved to a candidate's contact record.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_17_create_ats_reports.sql
--
-- Safe to run more than once (IF NOT EXISTS). It only creates a new table;
-- no existing table or row is changed.
--
-- What is stored: the job title/employer, the job description, the scores,
-- the advisor-facing report (which quotes short CV lines as evidence) and
-- who ran it. The CV itself is NOT stored here; it stays in the contact's
-- uploaded files.
--
-- Rollback: DROP TABLE ats_reports;   (deletes all saved ATS reports)

CREATE TABLE IF NOT EXISTS ats_reports (
    id              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    contact_id      INT              NOT NULL,
    job_title       VARCHAR(255)     NOT NULL,
    employer        VARCHAR(255)     NULL,
    overall_score   TINYINT UNSIGNED NOT NULL,
    verdict         VARCHAR(32)      NOT NULL,
    ai_used         TINYINT(1)       NOT NULL DEFAULT 0,
    engine_version  VARCHAR(16)      NOT NULL,
    report_json     MEDIUMTEXT       NOT NULL,
    created_by      VARCHAR(50)      NOT NULL,
    created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ats_reports_contact (contact_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
