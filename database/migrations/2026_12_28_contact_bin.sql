-- Recycle bin for deleted contacts (Contacts → Recycle bin).
-- Optional: includes/contact_delete.php creates this table itself the first
-- time the Contacts page is opened by a boss (CREATE TABLE IF NOT EXISTS).
-- Run it by hand only if the CRM's database user can't create tables:
--   mysql -u <user> -p <database> < database/migrations/2026_12_28_contact_bin.sql
--
-- Safe to run more than once. It only creates a new table; no existing table
-- or row is changed.
--
-- Each row is one deleted contact: its contacts row and its notes, calls,
-- emails, links, workflow steps, ATS reports and file records, saved as JSON
-- in `data`. Its uploaded files are moved to actions/uploads/.bin/<files_key>/.
-- Rows older than 30 days are removed (with their files) automatically.

CREATE TABLE IF NOT EXISTS contact_bin (
    id            INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
    contact_id    INT          NOT NULL,
    full_name     VARCHAR(255) NOT NULL DEFAULT '',
    profile_id    VARCHAR(100) NOT NULL DEFAULT '',
    course        VARCHAR(100) NOT NULL DEFAULT '',
    assigned_user VARCHAR(100) NOT NULL DEFAULT '',
    deleted_by    VARCHAR(50)  NOT NULL DEFAULT '',
    deleted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    files_key     CHAR(16)     NOT NULL,
    data          LONGTEXT     NOT NULL,
    KEY idx_contact_bin_deleted (deleted_at),
    KEY idx_contact_bin_contact (contact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
