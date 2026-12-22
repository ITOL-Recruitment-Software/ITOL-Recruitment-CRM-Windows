-- Tasks repair: for databases that already had an older `tasks` table.
--
-- 2026_12_24_tasks.sql uses CREATE TABLE IF NOT EXISTS, so on a database that
-- already had a `tasks` table with a different layout (e.g. task_title,
-- task_description) it did nothing, and the Tasks page, the dashboard's
-- "My tasks", and the Calendar's task dates could not load.
--
-- What this does:
--   1. If `tasks` exists but is missing any column the code needs, it is
--      RENAMED (not deleted) to tasks_legacy_YYYYMMDDHHMMSS, keeping its data.
--   2. Creates the new `tasks` table if it is missing.
-- If `tasks` already has the new layout, nothing changes.
-- Safe to run more than once.
--
-- Run once on the CRM database (phpMyAdmin → SQL tab, or):
--   mysql -u <user> -p <database> < database/migrations/2026_12_27_tasks_repair.sql
--
-- Rollback: DROP TABLE tasks; RENAME TABLE tasks_legacy_<date> TO tasks;

SET @tasks_exists := (
    SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks'
);
SET @tasks_new_cols := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks'
       AND COLUMN_NAME IN ('id', 'title', 'notes', 'assigned_to', 'created_by', 'contact_id', 'due_date',
                           'priority', 'status', 'completed_at', 'created_at', 'updated_at')
);
SET @tasks_rename := IF(
    @tasks_exists = 1 AND @tasks_new_cols < 12,
    CONCAT('RENAME TABLE tasks TO tasks_legacy_', DATE_FORMAT(NOW(), '%Y%m%d%H%i%s')),
    'DO 0'
);
PREPARE tasks_stmt FROM @tasks_rename;
EXECUTE tasks_stmt;
DEALLOCATE PREPARE tasks_stmt;

CREATE TABLE IF NOT EXISTS tasks (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    title         VARCHAR(200) NOT NULL,
    notes         TEXT         NULL,
    assigned_to   VARCHAR(50)  NOT NULL,
    created_by    VARCHAR(50)  NOT NULL,
    contact_id    INT          NULL,
    due_date      DATE         NULL,
    priority      VARCHAR(10)  NOT NULL DEFAULT 'normal',
    status        VARCHAR(20)  NOT NULL DEFAULT 'todo',
    completed_at  DATETIME     NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_tasks_assigned (assigned_to, status),
    KEY idx_tasks_due (due_date),
    KEY idx_tasks_contact (contact_id)
);
