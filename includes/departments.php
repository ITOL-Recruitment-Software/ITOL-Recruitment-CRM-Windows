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

    /** Columns the Tasks feature needs (database/migrations/2026_12_24_tasks.sql). */
    function crm_tasks_columns(): array
    {
        return ['id', 'title', 'notes', 'assigned_to', 'created_by', 'contact_id', 'due_date',
                'priority', 'status', 'completed_at', 'created_at', 'updated_at'];
    }

    /** Required tasks columns missing from this database (all of them if the table is missing). */
    function crm_tasks_missing_columns(mysqli $conn): array
    {
        if (!crm_table_exists($conn, 'tasks')) {
            return crm_tasks_columns();
        }
        return array_values(array_filter(
            crm_tasks_columns(),
            static fn(string $c): bool => !crm_column_exists($conn, 'tasks', $c)
        ));
    }

    /**
     * True when the tasks table exists AND has the layout the code expects.
     * An older tasks table with different columns counts as not ready, so
     * pages show a clear message instead of failing.
     */
    function crm_tasks_ready(mysqli $conn): bool
    {
        return crm_table_exists($conn, 'tasks') && crm_tasks_missing_columns($conn) === [];
    }
}
