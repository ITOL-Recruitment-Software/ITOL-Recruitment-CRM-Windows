-- Two-step sign-in (includes/two_factor.php): authenticator-app codes and
-- backup codes, and the team rule for who must use it.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_08_two_factor.sql
--
-- Safe to run more than once. Only creates three new tables; nothing
-- existing is changed. Two-step sign-in stays off for everyone until a person
-- turns it on, or a boss requires it in Settings → Security. (The CRM also
-- creates these tables the first time someone sets it up.)
--
-- Rollback (turns two-step sign-in off for everyone):
--   DROP TABLE user_backup_codes, user_two_factor, two_factor_settings;

CREATE TABLE IF NOT EXISTS user_two_factor (
    username VARCHAR(50) NOT NULL PRIMARY KEY,
    secret VARCHAR(64) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    last_step BIGINT NOT NULL DEFAULT 0,
    enabled_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_backup_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user_backup_codes_user (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS two_factor_settings (
    id TINYINT NOT NULL PRIMARY KEY,
    required_for VARCHAR(20) NOT NULL DEFAULT 'none',
    updated_by VARCHAR(50) NULL DEFAULT NULL,
    updated_at DATETIME NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
