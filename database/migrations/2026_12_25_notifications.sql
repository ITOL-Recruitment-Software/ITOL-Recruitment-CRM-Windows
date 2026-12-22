-- Notifications centre: the bell in the top bar and pages/notifications.php.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_25_notifications.sql
--
-- Safe to run more than once: creates the tables only if they are missing.
-- Until it runs, the bell stays quiet, the Notifications page says it isn't
-- set up yet, and tasks, support and placements carry on as before (the
-- producers skip notifying when the table is missing).
--
-- notifications
--   username     who the notification is for (users.username)
--   type         task_assigned | task_completed | task_due | task_overdue |
--                student_deadline | student_placed | student_stalled |
--                support_reply | support_status | system |
--                message (reserved for team messaging, 2027)
--   title, body  plain text (escaped when shown)
--   url          relative CRM link, e.g. contact_preview.php?id=4 (pages/ folder)
--   contact_id   optional student (contacts.id)
--   actor        username who caused it (NULL for reminders the CRM creates)
--   dedupe_key   optional; the same key is only ever stored once per user,
--                so reminders (deadlines, overdue tasks) are not repeated
--   read_at      NULL until read
--   dismissed_at set when the user deletes a reminder that has a dedupe_key:
--                the row is hidden but kept (for a while) so the reminder
--                isn't created again
--
-- notification_prefs
--   One row per user and type they have changed; no row = on.
--
-- Rollback: DROP TABLE notification_prefs; DROP TABLE notifications;

CREATE TABLE IF NOT EXISTS notifications (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    username    VARCHAR(50)  NOT NULL,
    type        VARCHAR(30)  NOT NULL,
    title       VARCHAR(190) NOT NULL,
    body        VARCHAR(500) NULL,
    url         VARCHAR(255) NULL,
    contact_id  INT          NULL,
    actor       VARCHAR(50)  NULL,
    dedupe_key  VARCHAR(190) NULL,
    read_at     DATETIME     NULL,
    dismissed_at DATETIME    NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_notifications_dedupe (username, dedupe_key),
    KEY idx_notifications_inbox (username, read_at, created_at),
    KEY idx_notifications_user_created (username, created_at)
);

CREATE TABLE IF NOT EXISTS notification_prefs (
    username    VARCHAR(50) NOT NULL,
    type        VARCHAR(30) NOT NULL,
    enabled     TINYINT(1)  NOT NULL DEFAULT 1,
    updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (username, type)
);
