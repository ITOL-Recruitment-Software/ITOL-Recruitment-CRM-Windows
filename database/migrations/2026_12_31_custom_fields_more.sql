-- Custom fields: sections, more types, history and where fields show.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_31_custom_fields_more.sql
--
-- The CRM also does this by itself the first time a page with custom fields
-- opens (cf_ensure() in includes/custom_fields.php); this file is for a manual run.
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing is
-- changed or deleted: it adds five columns to custom_fields, each only if
-- missing and each with a default that keeps today's behaviour, and one table.
--
--   custom_fields.section       VARCHAR(60)  heading in the "More details" card ('' = none)
--   custom_fields.courses       TEXT NULL    JSON list of courses it shows for (NULL = every course)
--   custom_fields.show_in_list  TINYINT(1)   1 = a column in the Contacts table
--   custom_fields.on_create     TINYINT(1)   1 = a box in the New contact popup
--   custom_fields.on_dashboard  TINYINT(1)   1 = counts per choice on the dashboard
--   custom_field_history        every change to a value: old, new, who and when
--
-- New field types (long text, number, email, phone, web link, tick several)
-- need no database change: they use the existing type and value columns.
--
-- Rollback (deletes the new settings and the change history; values are kept):
--   ALTER TABLE custom_fields DROP COLUMN section, DROP COLUMN courses,
--     DROP COLUMN show_in_list, DROP COLUMN on_create, DROP COLUMN on_dashboard;
--   DROP TABLE custom_field_history;

SET @db := DATABASE();

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'custom_fields' AND COLUMN_NAME = 'section') = 0,
    'ALTER TABLE custom_fields ADD COLUMN section VARCHAR(60) NOT NULL DEFAULT ''''', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'custom_fields' AND COLUMN_NAME = 'courses') = 0,
    'ALTER TABLE custom_fields ADD COLUMN courses TEXT NULL', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'custom_fields' AND COLUMN_NAME = 'show_in_list') = 0,
    'ALTER TABLE custom_fields ADD COLUMN show_in_list TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'custom_fields' AND COLUMN_NAME = 'on_create') = 0,
    'ALTER TABLE custom_fields ADD COLUMN on_create TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'custom_fields' AND COLUMN_NAME = 'on_dashboard') = 0,
    'ALTER TABLE custom_fields ADD COLUMN on_dashboard TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS custom_field_history (
    id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
    contact_id INT           NOT NULL,
    field_id   INT           NOT NULL,
    old_value  VARCHAR(1000) NOT NULL DEFAULT '',
    new_value  VARCHAR(1000) NOT NULL DEFAULT '',
    changed_by VARCHAR(50)   NOT NULL DEFAULT '',
    changed_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_custom_field_history (contact_id, field_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
