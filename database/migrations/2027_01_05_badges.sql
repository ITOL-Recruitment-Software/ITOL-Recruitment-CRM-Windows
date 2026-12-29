-- Streaks, badges and monthly targets for advisors (Settings → Targets & badges).
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2027_01_05_badges.sql
--
-- The CRM also does this by itself the first time the boss opens Settings →
-- Targets & badges (badge_ensure() in includes/badges.php); this file is for a
-- manual run. Safe to run more than once; works on MySQL and MariaDB. Nothing
-- existing is changed or deleted: it only creates three new tables. Streaks and
-- badges are worked out from notes, tasks and students, which are only read.
-- Badges stay off until the boss turns them on.
--
--   badge_settings   on/off, team view, short notes rule, badges turned off
--   advisor_targets  each advisor's monthly placement target
--   advisor_badges   badges earned (and whether the pop-up has been seen)
--
-- Rollback (removes targets and earned badges only):
--   DROP TABLE advisor_badges, advisor_targets, badge_settings;

CREATE TABLE IF NOT EXISTS badge_settings (
    name       VARCHAR(40)  NOT NULL PRIMARY KEY,
    value      VARCHAR(255) NOT NULL DEFAULT '',
    updated_by VARCHAR(50)  NOT NULL DEFAULT '',
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS advisor_targets (
    username       VARCHAR(50) NOT NULL PRIMARY KEY,
    monthly_target INT         NOT NULL DEFAULT 0,
    updated_by     VARCHAR(50) NOT NULL DEFAULT '',
    updated_at     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS advisor_badges (
    username  VARCHAR(50) NOT NULL,
    badge     VARCHAR(30) NOT NULL,
    period    VARCHAR(7)  NOT NULL DEFAULT '',
    earned_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    seen_at   DATETIME    NULL DEFAULT NULL,
    PRIMARY KEY (username, badge, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
