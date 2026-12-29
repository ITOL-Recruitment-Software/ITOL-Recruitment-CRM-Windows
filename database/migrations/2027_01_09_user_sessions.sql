-- Sessions and devices (includes/user_sessions.php): every sign-in with its
-- device and address (Sign-in & security → Where you're signed in, Recent
-- sign-ins, Sign out everywhere else), and "Keep me signed in" tokens.
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_09_user_sessions.sql
--
-- Safe to run more than once. Only creates two new tables; nothing existing is
-- changed. (The CRM also creates them at the next sign-in.) "Keep me signed
-- in" stays off until a boss turns it on in Settings → Security.
--
-- Rollback (forgets sign-in history and remembered sign-ins):
--   DROP TABLE user_remember_tokens, user_sessions;

CREATE TABLE IF NOT EXISTS user_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    sid_hash CHAR(64) NOT NULL,
    device VARCHAR(80) NOT NULL DEFAULT '',
    device_key CHAR(64) NOT NULL DEFAULT '',
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    ip_address VARCHAR(45) NULL DEFAULT NULL,
    method VARCHAR(20) NOT NULL DEFAULT 'password',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at DATETIME NULL DEFAULT NULL,
    ended_reason VARCHAR(30) NULL DEFAULT NULL,
    KEY idx_user_sessions_user (username, ended_at, last_seen_at),
    KEY idx_user_sessions_device (username, device_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_remember_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    selector CHAR(24) NOT NULL,
    validator_hash CHAR(64) NOT NULL,
    session_id INT NULL DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_remember_selector (selector),
    KEY idx_user_remember_user (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
