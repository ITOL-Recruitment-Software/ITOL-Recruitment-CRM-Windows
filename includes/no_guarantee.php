<?php
/**
 * No-guarantee student tracking (ITOL-Recruitment-CRM issues #10–#16).
 *
 * Students without a guarantee (contacts.guaranteed = 0) can have extra
 * details recorded: the date they passed their final exam, whether they
 * missed a payment or failed an exam, and another reason. The time taken to
 * complete the course is worked out from enrolled_date to Exams_Passed_Date.
 *
 * Column names match the live database (issue #11), including the spelling
 * of Faild_Exam. The migration database/migrations/2026_12_21_add_no_guarantee_fields.sql
 * adds any that are missing.
 *
 * The duration is calculated when shown, not stored, so it can never go
 * stale when a date changes. The Course_Completed_Time column is not used.
 */

declare(strict_types=1);

const NG_COL_EXAM_PASSED  = 'Exams_Passed_Date';
const NG_COL_PAY_MISSED   = 'Payment_Missed';
const NG_COL_FAILED_EXAM  = 'Faild_Exam';
const NG_COL_OTHER_REASON = 'Guarantee_Other_Reason';
const NG_OTHER_REASON_MAX = 50; // VARCHAR(50)

/** True if $value is a real calendar date written as YYYY-MM-DD. */
function ng_valid_date(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

/**
 * Validate the no-guarantee part of a contact form.
 *
 * @param bool        $guaranteed   the contact's guarantee setting (after parsing)
 * @param string|null $enrolledDate the contact's enrolled date (YYYY-MM-DD or empty)
 * @param array       $input        the submitted form fields ($_POST)
 * @return array{values: array<string, int|string|null>, error: ?string}
 *         values: column => value to save. Guaranteed contacts get NULL in every
 *         column, so no stale no-guarantee details stay on their record.
 */
function ng_values_from_input(bool $guaranteed, ?string $enrolledDate, array $input): array
{
    $values = [
        NG_COL_EXAM_PASSED  => null,
        NG_COL_PAY_MISSED   => null,
        NG_COL_FAILED_EXAM  => null,
        NG_COL_OTHER_REASON => null,
    ];
    if ($guaranteed) {
        return ['values' => $values, 'error' => null];
    }

    $examPassed = trim((string) ($input['exams_passed_date'] ?? ''));
    if ($examPassed !== '') {
        if (!ng_valid_date($examPassed)) {
            return ['values' => $values, 'error' => 'Invalid exam passed date.'];
        }
        if ($enrolledDate !== null && $enrolledDate !== '' && ng_valid_date($enrolledDate) && $examPassed < $enrolledDate) {
            return ['values' => $values, 'error' => 'The exam passed date cannot be before the enrolled date.'];
        }
        if ($examPassed > date('Y-m-d')) {
            return ['values' => $values, 'error' => 'The exam passed date cannot be in the future.'];
        }
        $values[NG_COL_EXAM_PASSED] = $examPassed;
    }

    foreach (['payment_missed' => NG_COL_PAY_MISSED, 'failed_exam' => NG_COL_FAILED_EXAM] as $field => $column) {
        $raw = (string) ($input[$field] ?? '0');
        if (!in_array($raw, ['0', '1'], true)) {
            return ['values' => $values, 'error' => 'Invalid value for ' . str_replace('_', ' ', $field) . '.'];
        }
        $values[$column] = (int) $raw;
    }

    $reason = trim((string) ($input['guarantee_other_reason'] ?? ''));
    if (mb_strlen($reason) > NG_OTHER_REASON_MAX) {
        return ['values' => $values, 'error' => 'Other reason must be ' . NG_OTHER_REASON_MAX . ' characters or fewer.'];
    }
    $values[NG_COL_OTHER_REASON] = $reason === '' ? null : $reason;

    return ['values' => $values, 'error' => null];
}

/**
 * Time taken to complete the course, from enrolment to passing the final exam.
 *
 * @return array{days: int, label: string}|null  null when a date is missing,
 *         invalid, or the exam date is before the enrolment date
 */
function ng_course_duration(?string $enrolledDate, ?string $examPassedDate): ?array
{
    if ($enrolledDate === null || $examPassedDate === null) {
        return null;
    }
    $enrolledDate = substr(trim($enrolledDate), 0, 10);
    $examPassedDate = substr(trim($examPassedDate), 0, 10);
    if (!ng_valid_date($enrolledDate) || !ng_valid_date($examPassedDate)) {
        return null;
    }
    $start = new DateTimeImmutable($enrolledDate);
    $end   = new DateTimeImmutable($examPassedDate);
    if ($end < $start) {
        return null;
    }

    $days = (int) $start->diff($end)->days;

    // Whole calendar months from the enrolment date. A month that has no such
    // day ends on its last day (31 Jan + 1 month = 28 Feb). The same rule is
    // used in assets/js/no-guarantee.js.
    $addMonths = static function (DateTimeImmutable $date, int $months): DateTimeImmutable {
        $y = (int) $date->format('Y');
        $m = (int) $date->format('n') + $months;
        $y += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $d = min((int) $date->format('j'), cal_days_in_month_safe($y, $m));
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d));
    };
    $months = ((int) $end->format('Y') - (int) $start->format('Y')) * 12 + ((int) $end->format('n') - (int) $start->format('n'));
    while ($months > 0 && $addMonths($start, $months) > $end) {
        $months--;
    }
    $restDays = (int) $addMonths($start, $months)->diff($end)->days;

    $plural = static fn (int $n, string $unit): string => $n . ' ' . $unit . ($n === 1 ? '' : 's');
    if ($days < 7) {
        $label = $plural($days, 'day');
    } elseif ($months === 0) {
        $label = $plural(intdiv($days, 7), 'week') . ($days % 7 ? ', ' . $plural($days % 7, 'day') : '');
    } else {
        $parts = [];
        if (intdiv($months, 12)) $parts[] = $plural(intdiv($months, 12), 'year');
        if ($months % 12) $parts[] = $plural($months % 12, 'month');
        if ($restDays) $parts[] = $plural($restDays, 'day');
        $label = implode(', ', $parts);
    }

    return ['days' => $days, 'label' => $label];
}

/** Days in a month without needing PHP's calendar extension. */
function cal_days_in_month_safe(int $year, int $month): int
{
    return (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
}

/**
 * Whether the contacts table has all the no-guarantee columns. Until the
 * migration has run, the forms keep working exactly as before and the new
 * fields are not saved (a warning is written to the PHP error log).
 */
function ng_columns_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $needed = array_map('strtolower', [NG_COL_EXAM_PASSED, NG_COL_PAY_MISSED, NG_COL_FAILED_EXAM, NG_COL_OTHER_REASON]);
    $found = [];
    try {
        $res = $conn->query('SHOW COLUMNS FROM contacts');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $found[] = strtolower((string) $row['Field']);
            }
            $res->free();
        }
    } catch (Throwable $e) {
        error_log('No-guarantee: could not read contacts columns: ' . $e->getMessage());
    }
    $missing = array_diff($needed, $found);
    if ($missing) {
        error_log('No-guarantee fields are not saved: contacts table is missing ' . implode(', ', $missing)
            . '. Run database/migrations/2026_12_21_add_no_guarantee_fields.sql.');
    }
    return $ready = !$missing;
}

/** Read a no-guarantee column from a contacts row, whatever its letter case. */
function ng_row_value(array $contact, string $column)
{
    if (array_key_exists($column, $contact)) {
        return $contact[$column];
    }
    foreach ($contact as $key => $value) {
        if (strcasecmp((string) $key, $column) === 0) {
            return $value;
        }
    }
    return null;
}

/**
 * Query for the "No-Guarantee Students" list (Contacts page and its Excel
 * export). Same filters as the Guarantee Students tab, plus the
 * no-guarantee ones: ng_completed (yes/no), ng_payment_missed (yes/no),
 * ng_failed_exam (yes/no). The no-guarantee filters are ignored until the
 * migration has added the columns, so the list still works before then.
 *
 * @param array $f filters: assigned_user (already restricted for staff by the
 *                 caller), search, course_filter, package_filter, placed_filter,
 *                 date_from, date_to (enrolled date), ng_completed,
 *                 ng_payment_missed, ng_failed_exam
 * @return array{sql: string, types: string, params: array}
 */
function ng_list_query(array $f, bool $columnsReady): array
{
    $sql = 'SELECT * FROM contacts WHERE (guaranteed = 0 OR guaranteed IS NULL)';
    $types = '';
    $params = [];
    $add = static function (string $clause, string $type = '', $value = null) use (&$sql, &$types, &$params): void {
        $sql .= ' AND ' . $clause;
        if ($type !== '') { $types .= $type; $params[] = $value; }
    };

    if (($f['assigned_user'] ?? '') !== '') $add('assigned_user = ?', 's', $f['assigned_user']);
    if (($f['search'] ?? '') !== '') {
        $sql .= ' AND (profile_id LIKE ? OR name LIKE ? OR surname LIKE ? OR email LIKE ? OR phone LIKE ?)';
        $types .= 'sssss';
        array_push($params, ...array_fill(0, 5, '%' . $f['search'] . '%'));
    }
    if (($f['course_filter'] ?? '') !== '')  $add('course = ?', 's', $f['course_filter']);
    if (($f['package_filter'] ?? '') !== '') $add('package = ?', 's', $f['package_filter']);
    if (($f['placed_filter'] ?? '') === 'placed')     $add("placed_transitioned = 'Placed'");
    if (($f['placed_filter'] ?? '') === 'placed_no_date') $add("placed_transitioned = 'Placed' AND placement_date IS NULL");
    if (($f['placed_filter'] ?? '') === 'not_placed') $add("(placed_transitioned IS NULL OR placed_transitioned <> 'Placed')");
    if (($f['date_from'] ?? '') !== '' && ng_valid_date($f['date_from'])) $add('enrolled_date >= ?', 's', $f['date_from']);
    if (($f['date_to'] ?? '') !== '' && ng_valid_date($f['date_to']))     $add('enrolled_date <= ?', 's', $f['date_to']);

    if ($columnsReady) {
        $completed = $f['ng_completed'] ?? '';
        if ($completed === 'yes') $add(NG_COL_EXAM_PASSED . ' IS NOT NULL');
        if ($completed === 'no')  $add(NG_COL_EXAM_PASSED . ' IS NULL');
        foreach (['ng_payment_missed' => NG_COL_PAY_MISSED, 'ng_failed_exam' => NG_COL_FAILED_EXAM] as $key => $column) {
            if (($f[$key] ?? '') === 'yes') $add("$column = 1");
            if (($f[$key] ?? '') === 'no')  $add("($column = 0 OR $column IS NULL)");
        }
    }

    $sql .= ' ORDER BY enrolled_date DESC, id DESC';
    return ['sql' => $sql, 'types' => $types, 'params' => $params];
}
