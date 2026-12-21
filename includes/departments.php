<?php
/**
 * Staff departments (users.department) and small schema checks.
 * Added by database/migrations/2026_12_22_departments_support_audit.sql.
 */

if (!function_exists('crm_departments')) {
    /** The departments a user can belong to, in display order. */
    function crm_departments(): array
    {
        return ['Management', 'Recruitment', 'Mentor', 'Developer'];
    }

    /** The department name as stored, or null when blank or unknown. */
    function crm_department_or_null(?string $value): ?string
    {
        $value = trim((string) $value);
        foreach (crm_departments() as $d) {
            if (strcasecmp($d, $value) === 0) {
                return $d;
            }
        }
        return null;
    }

    /** True when $table has $column. Cached per request; false if the check fails. */
    function crm_column_exists(mysqli $conn, string $table, string $column): bool
    {
        static $cache = [];
        $key = strtolower($table . '.' . $column);
        if (!array_key_exists($key, $cache)) {
            $ok = false;
            try {
                $stmt = $conn->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                if ($stmt) {
                    $stmt->bind_param('ss', $table, $column);
                    $stmt->execute();
                    $ok = (int) $stmt->get_result()->fetch_row()[0] > 0;
                    $stmt->close();
                }
            } catch (Throwable $e) {
                $ok = false;
            }
            $cache[$key] = $ok;
        }
        return $cache[$key];
    }

    /** True when $table exists. Cached per request. */
    function crm_table_exists(mysqli $conn, string $table): bool
    {
        static $cache = [];
        $key = strtolower($table);
        if (!array_key_exists($key, $cache)) {
            $ok = false;
            try {
                $stmt = $conn->prepare(
                    'SELECT COUNT(*) FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                if ($stmt) {
                    $stmt->bind_param('s', $table);
                    $stmt->execute();
                    $ok = (int) $stmt->get_result()->fetch_row()[0] > 0;
                    $stmt->close();
                }
            } catch (Throwable $e) {
                $ok = false;
            }
            $cache[$key] = $ok;
        }
        return $cache[$key];
    }
}
