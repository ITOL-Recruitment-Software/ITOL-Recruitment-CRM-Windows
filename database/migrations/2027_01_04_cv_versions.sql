-- CV versions: which uploaded files are a student's CVs, and which CV each ATS check scored.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_04_cv_versions.sql
--
-- The CRM also does this by itself the first time the tables are needed
-- (cv_ensure() in includes/cv_versions.php); this file is for a manual run.
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing is
-- changed or deleted: it only creates two new tables. The files and
-- ats_reports tables are not touched.
--
--   cv_versions    an uploaded file marked as a CV: its version number and whether it is the current CV
--   ats_report_cv  which file an ATS report scored (reports saved from now on)
--
-- Rollback (files and ATS reports stay as they are):
--   DROP TABLE ats_report_cv, cv_versions;

CREATE TABLE IF NOT EXISTS cv_versions (
    file_id    INT         NOT NULL PRIMARY KEY,
    contact_id INT         NOT NULL,
    version    INT         NOT NULL,
    is_current TINYINT(1)  NOT NULL DEFAULT 0,
    added_by   VARCHAR(50) NOT NULL DEFAULT '',
    added_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cv_versions_contact (contact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ats_report_cv (
    report_id INT NOT NULL PRIMARY KEY,
    file_id   INT NOT NULL,
    KEY idx_ats_report_cv_file (file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
