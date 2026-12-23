-- Dashboard layout per role and custom dashboard cards.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_03_dashboard_cards.sql
--
-- The CRM also does this by itself the first time the tables are needed
-- (dash_ensure() in includes/dashboard_cards.php); this file is for a manual run.
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing is
-- changed or deleted: it only creates two new tables.
--
--   dashboard_layouts  which Dashboard blocks each role sees, in order. No row = the standard dashboard.
--   dashboard_cards    custom cards counting students by a custom field
--
-- Rollback (the dashboard goes back to the standard layout):
--   DROP TABLE dashboard_cards, dashboard_layouts;

CREATE TABLE IF NOT EXISTS dashboard_layouts (
    role       VARCHAR(30)   NOT NULL PRIMARY KEY,
    sections   VARCHAR(1000) NOT NULL DEFAULT '',
    updated_by VARCHAR(50)   NOT NULL DEFAULT '',
    updated_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dashboard_cards (
    id            INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title         VARCHAR(60)  NOT NULL,
    field_id      INT          NOT NULL,
    rule          VARCHAR(20)  NOT NULL,
    value         VARCHAR(200) NOT NULL DEFAULT '',
    include_inactive TINYINT(1) NOT NULL DEFAULT 0,
    colour        VARCHAR(20)  NOT NULL DEFAULT 'teal',
    roles         VARCHAR(300) NOT NULL DEFAULT '',
    sort_order    INT          NOT NULL DEFAULT 0,
    active        TINYINT(1)   NOT NULL DEFAULT 1,
    created_by    VARCHAR(50)  NOT NULL DEFAULT '',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by    VARCHAR(50)  NOT NULL DEFAULT '',
    updated_at    DATETIME     NULL DEFAULT NULL,
    KEY idx_dashboard_cards_order (active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
