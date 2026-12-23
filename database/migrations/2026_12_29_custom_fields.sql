-- Custom fields (Settings → Custom fields). The CRM also creates these tables
-- itself the first time they're needed (includes/custom_fields.php: cf_ensure),
-- so running this by hand is optional. Safe to run more than once.

CREATE TABLE IF NOT EXISTS custom_fields (
    id             INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
    label          VARCHAR(80)  NOT NULL,
    type           VARCHAR(10)  NOT NULL DEFAULT 'text',   -- text, date, select, yesno
    options        TEXT         NULL,                      -- JSON list of choices (dropdowns)
    help           VARCHAR(200) NOT NULL DEFAULT '',
    staff_can_edit TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order     INT          NOT NULL DEFAULT 0,
    active         TINYINT(1)   NOT NULL DEFAULT 1,        -- 0 = hidden (values kept)
    created_by     VARCHAR(50)  NOT NULL DEFAULT '',
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_custom_fields_order (active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS custom_field_values (
    contact_id INT           NOT NULL,
    field_id   INT           NOT NULL,
    value      VARCHAR(1000) NOT NULL DEFAULT '',  -- dates as YYYY-MM-DD, Yes/No as 1/0
    updated_by VARCHAR(50)   NOT NULL DEFAULT '',
    updated_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (contact_id, field_id),
    KEY idx_custom_field_values_field (field_id, value(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
