-- Tasks: team to-dos shown on the Tasks page, the dashboard and the Calendar.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_24_tasks.sql
--
-- Safe to run more than once: creates the table only if it is missing.
-- Until it runs, the Tasks page says it isn't set up yet, and the dashboard
-- and Calendar simply show no tasks.
--
--   assigned_to   username the task is for (everyone has their own list;
--                 bosses can give tasks to anyone)
--   created_by    username who made it
--   contact_id    optional student the task is about (contacts.id)
--   priority      low | normal | high | urgent
--   status        todo | in_progress | done
--
-- Rollback: DROP TABLE tasks;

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
