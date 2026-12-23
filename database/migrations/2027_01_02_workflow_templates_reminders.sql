-- Workflow steps, message templates and date reminders.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_02_workflow_templates_reminders.sql
--
-- The CRM also does this by itself the first time the tables are needed
-- (wf_ensure(), mt_ensure(), dr_ensure()); this file is for a manual run.
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing is
-- changed or deleted: it only creates three new tables. The workflow table
-- (each student's progress) is not touched.
--
--   workflow_step_templates  the steps on the student page. Empty means "the usual 10 steps".
--   message_templates        ready-made messages with fill-ins, copied from the student page
--   custom_field_reminders   alert N days before a date in a custom date field
--
-- Rollback (students keep their progress, notes and fields):
--   DROP TABLE custom_field_reminders, message_templates, workflow_step_templates;

CREATE TABLE IF NOT EXISTS workflow_step_templates (
    id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(60)   NOT NULL,
    courses    VARCHAR(1000) NOT NULL DEFAULT '',
    sort_order INT           NOT NULL DEFAULT 0,
    active     TINYINT(1)    NOT NULL DEFAULT 1,
    created_by VARCHAR(50)   NOT NULL DEFAULT '',
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_workflow_step_templates_name (name),
    KEY idx_workflow_step_templates_order (active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_templates (
    id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(80)   NOT NULL,
    subject    VARCHAR(200)  NOT NULL DEFAULT '',
    body       TEXT          NOT NULL,
    courses    VARCHAR(1000) NOT NULL DEFAULT '',
    sort_order INT           NOT NULL DEFAULT 0,
    active     TINYINT(1)    NOT NULL DEFAULT 1,
    created_by VARCHAR(50)   NOT NULL DEFAULT '',
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by VARCHAR(50)   NOT NULL DEFAULT '',
    updated_at DATETIME      NULL DEFAULT NULL,
    KEY idx_message_templates_order (active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS custom_field_reminders (
    field_id    INT         NOT NULL PRIMARY KEY,
    days_before INT         NOT NULL,
    notify_boss TINYINT(1)  NOT NULL DEFAULT 0,
    updated_by  VARCHAR(50) NOT NULL DEFAULT '',
    updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
