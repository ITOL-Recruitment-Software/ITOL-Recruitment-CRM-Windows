-- Duplicate finder: pairs of contacts the boss marked as "Not duplicates"
-- (Contacts → Duplicates). The CRM also creates this table itself the first
-- time it's needed (includes/contact_duplicates.php: dup_ensure), so running
-- this by hand is optional. Safe to run more than once.
-- Rollback: DROP TABLE contact_duplicate_ignores;  (hidden pairs show again)

CREATE TABLE IF NOT EXISTS contact_duplicate_ignores (
    contact_a  INT         NOT NULL,   -- the lower contact id of the pair
    contact_b  INT         NOT NULL,   -- the higher contact id
    ignored_by VARCHAR(50) NOT NULL DEFAULT '',
    ignored_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (contact_a, contact_b)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
