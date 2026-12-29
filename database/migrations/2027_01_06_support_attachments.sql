-- Files attached to support tickets: screen recordings (and the app log) sent
-- from the Windows app's Help → Record a problem.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_06_support_attachments.sql
--
-- The CRM also does this by itself the first time someone sends a recording
-- (sa_ensure() in includes/support_attachments.php); this file is for a manual
-- run. Safe to run more than once; works on MySQL and MariaDB. Nothing existing
-- is changed or deleted: it only creates one new table. The files themselves
-- are kept in actions/uploads/support/, which is never served directly.
--
--   support_attachments  one row per file: ticket, uploader, name, type, size,
--                        and whether the upload finished (complete = 1)

CREATE TABLE IF NOT EXISTS support_attachments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT NOT NULL,
    username VARCHAR(50) NOT NULL,
    file_name VARCHAR(150) NOT NULL,
    stored_name VARCHAR(80) NOT NULL,
    mime VARCHAR(40) NOT NULL,
    size_bytes INT NOT NULL DEFAULT 0,
    expected_bytes INT NOT NULL DEFAULT 0,
    duration_sec INT NULL DEFAULT NULL,
    complete TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_support_attachments_ticket (ticket_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
