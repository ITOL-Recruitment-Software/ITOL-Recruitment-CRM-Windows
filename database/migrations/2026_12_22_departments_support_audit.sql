-- Departments, support tickets and the settings audit log.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_22_departments_support_audit.sql
--
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing
-- is changed or deleted: it adds one column and three tables, each only if
-- missing.
--
--   users.department         VARCHAR(30) NULL   Management, Recruitment, Mentor or Developer
--   support_tickets          tickets from Contact Support
--   support_ticket_replies   replies on a ticket (staff and boss)
--   audit_log                user-management and settings changes made in Settings
--
-- Until this runs, the CRM keeps working: Settings hides the Department
-- column and asks for this migration, and Support says tickets can't be saved yet.
--
-- Rollback (deletes the stored departments, tickets and audit entries):
--   ALTER TABLE users DROP COLUMN department;
--   DROP TABLE support_ticket_replies, support_tickets, audit_log;

SET @db := DATABASE();

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'department') = 0,
    'ALTER TABLE users ADD COLUMN department VARCHAR(30) NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS support_tickets (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    username    VARCHAR(50)  NOT NULL,
    subject     VARCHAR(150) NOT NULL,
    category    VARCHAR(20)  NOT NULL,
    priority    VARCHAR(10)  NOT NULL DEFAULT 'normal',
    message     TEXT         NOT NULL,
    status      VARCHAR(20)  NOT NULL DEFAULT 'open',
    page_url    VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_support_user (username),
    KEY idx_support_status (status)
);

CREATE TABLE IF NOT EXISTS support_ticket_replies (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id   INT          NOT NULL,
    username    VARCHAR(50)  NOT NULL,
    message     TEXT         NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reply_ticket (ticket_id)
);

CREATE TABLE IF NOT EXISTS audit_log (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    username    VARCHAR(50)  NOT NULL,
    action      VARCHAR(50)  NOT NULL,
    details     VARCHAR(255) NULL,
    ip_address  VARCHAR(45)  NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_created (created_at)
);
