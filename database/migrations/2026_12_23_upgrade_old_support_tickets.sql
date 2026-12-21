-- Upgrade an older support_tickets table to what the Support page needs.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_23_upgrade_old_support_tickets.sql
--
-- Why: the earlier Contact Support form (process/process_support.php) saved to a
-- support_tickets table with only username, subject, category and message.
-- 2026_12_22_departments_support_audit.sql uses CREATE TABLE IF NOT EXISTS, so
-- where that old table already existed it was left as it was, and the new
-- Support page failed with "Something went wrong on our side".
--
-- Safe to run more than once, and on a database where the table is already
-- up to date (then it changes nothing). Existing tickets are kept:
--   - adds any missing column: priority, status, page_url, created_at, updated_at;
--   - turns an ENUM category or status into VARCHAR so the new values fit
--     (existing values are kept as text);
--   - widens subject and category if they are shorter than the page needs;
--   - creates support_ticket_replies if it is missing.

SET @db := DATABASE();

-- Missing columns ---------------------------------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'priority') = 0,
    'ALTER TABLE support_tickets ADD COLUMN priority VARCHAR(10) NOT NULL DEFAULT ''normal''', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'status') = 0,
    'ALTER TABLE support_tickets ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT ''open''', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'page_url') = 0,
    'ALTER TABLE support_tickets ADD COLUMN page_url VARCHAR(255) NULL', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'created_at') = 0,
    'ALTER TABLE support_tickets ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'updated_at') = 0,
    'ALTER TABLE support_tickets ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Old tickets with no date yet get one, so they sort sensibly
UPDATE support_tickets SET updated_at = created_at WHERE updated_at < created_at;

-- ENUM or too-short columns become VARCHAR ---------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'status'
        AND (DATA_TYPE <> 'varchar' OR CHARACTER_MAXIMUM_LENGTH < 20)) > 0,
    'ALTER TABLE support_tickets MODIFY status VARCHAR(20) NOT NULL DEFAULT ''open''', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'category'
        AND (DATA_TYPE NOT IN ('varchar', 'text') OR CHARACTER_MAXIMUM_LENGTH < 20)) > 0,
    'ALTER TABLE support_tickets MODIFY category VARCHAR(50) NOT NULL', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'support_tickets' AND COLUMN_NAME = 'subject'
        AND (DATA_TYPE NOT IN ('varchar', 'text') OR CHARACTER_MAXIMUM_LENGTH < 150)) > 0,
    'ALTER TABLE support_tickets MODIFY subject VARCHAR(150) NOT NULL', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Old statuses the page doesn't know become "open" so they show in the inbox
UPDATE support_tickets SET status = LOWER(REPLACE(TRIM(status), ' ', '_'));
UPDATE support_tickets SET status = 'open'
 WHERE status NOT IN ('open', 'in_progress', 'resolved', 'closed');

-- Replies table -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS support_ticket_replies (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id   INT          NOT NULL,
    username    VARCHAR(50)  NOT NULL,
    message     TEXT         NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reply_ticket (ticket_id)
);
