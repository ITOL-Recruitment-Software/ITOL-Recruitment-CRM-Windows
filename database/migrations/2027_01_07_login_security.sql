-- Sign-in protection per computer: records the IP address of each sign-in
-- attempt, so the sign-in page can also stop repeated failures from one
-- computer (30 in 15 minutes), not just per username (includes/auth_security.php).
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_07_login_security.sql
--
-- Safe to run more than once; works on MySQL and MariaDB. Nothing existing is
-- changed or deleted: it adds one empty column (NULL for every existing row)
-- and an index to login_logs. Until it runs, the CRM works as before and
-- simply doesn't check per computer.
--
-- Rollback: ALTER TABLE login_logs DROP INDEX idx_login_logs_ip, DROP COLUMN ip_address;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_logs' AND COLUMN_NAME = 'ip_address');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE login_logs ADD COLUMN ip_address VARCHAR(45) NULL DEFAULT NULL',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @has_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_logs' AND INDEX_NAME = 'idx_login_logs_ip');
SET @sql := IF(@has_idx = 0,
    'ALTER TABLE login_logs ADD INDEX idx_login_logs_ip (ip_address, created_at)',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
