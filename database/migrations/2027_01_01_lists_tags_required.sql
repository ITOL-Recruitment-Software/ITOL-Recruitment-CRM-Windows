-- Lists, tags, note types and required details.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_01_lists_tags_required.sql
--
-- The CRM also does this by itself the first time the tables are needed
-- (crm_lists_ensure(), tags_ensure(), note_types_ensure(), req_ensure());
-- this file is for a manual run. Safe to run more than once; works on MySQL
-- and MariaDB. Nothing existing is changed or deleted: it only creates four
-- new tables. The contacts and notes tables are not touched.
--
--   crm_list_items       courses, packages, companies, tags and note types managed in Settings.
--                        Empty for course/package/company means "the CRM's usual list".
--   contact_tags         which student has which tag
--   note_type_links      the type of a note (notes without a row have no type)
--   crm_required_fields  what must be filled in to save a student, or before Placed (empty = nothing extra)
--
-- Rollback (deletes the lists, tags, note types and rules; students and notes are kept):
--   DROP TABLE crm_required_fields, note_type_links, contact_tags, crm_list_items;

CREATE TABLE IF NOT EXISTS crm_list_items (
    id         INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
    list_key   VARCHAR(20)  NOT NULL,
    value      VARCHAR(80)  NOT NULL,
    colour     VARCHAR(12)  NOT NULL DEFAULT '',
    sort_order INT          NOT NULL DEFAULT 0,
    active     TINYINT(1)   NOT NULL DEFAULT 1,
    created_by VARCHAR(50)  NOT NULL DEFAULT '',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_crm_list_items (list_key, value),
    KEY idx_crm_list_items_order (list_key, active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contact_tags (
    contact_id INT         NOT NULL,
    tag_id     INT         NOT NULL,
    added_by   VARCHAR(50) NOT NULL DEFAULT '',
    added_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (contact_id, tag_id),
    KEY idx_contact_tags_tag (tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS note_type_links (
    note_id INT NOT NULL PRIMARY KEY,
    type_id INT NOT NULL,
    KEY idx_note_type_links_type (type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS crm_required_fields (
    field_key  VARCHAR(40) NOT NULL,
    stage      VARCHAR(10) NOT NULL,
    updated_by VARCHAR(50) NOT NULL DEFAULT '',
    updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (field_key, stage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
