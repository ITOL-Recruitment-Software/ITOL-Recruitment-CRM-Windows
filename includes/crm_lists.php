<?php
/**
 * Lists the boss manages in Settings → Lists & tags.
 *
 * One table, crm_list_items, holds five lists:
 * - course, package, company: the choices on New contact, Edit contact and
 *   the Contacts filters. Until the boss changes one, it is exactly the list
 *   the CRM always had (CRM_DEFAULT_LISTS), read from code, not the database.
 *   The first change copies the defaults into the table, then applies it.
 *   Students store the name itself (contacts.course etc.), so these can be
 *   added, hidden, reordered and coloured, but not renamed: a rename would
 *   no longer match the students who have it. A hidden choice stays on the
 *   students who have it, and shows as "(hidden)" on Edit contact.
 * - tag, note_type: labels for students (includes/tags.php) and for notes
 *   (includes/note_types.php). Students and notes point at the item id, so
 *   these can be renamed. They start empty.
 *
 * Colours are a fixed set of names (CRM_LIST_COLOURS), styled for light and
 * dark mode in assets/css/crm-lists.css (.crm-chip--<colour>, .row-tint--<colour>).
 *
 * The table is created automatically (crm_lists_ensure()); the same SQL is in
 * database/migrations/2027_01_01_lists_tags_required.sql. Nothing existing is changed.
 */

const CRM_DEFAULT_COURSES = ['BA', 'CIPD', 'Coding', 'CSS', 'Cyber', 'Data', 'DMI', 'IT', 'AI_Engineer', 'NEBOSH', 'PFQ PM', 'PM', 'PM Workshop', 'PRINCE2', 'CYSA', 'WSD'];
const CRM_DEFAULT_PACKAGES = ['Placement', 'Amazon', 'WorkShop', 'CV'];
const CRM_DEFAULT_COMPANIES = ['Career Smarter', 'ITOL Recruit', 'ITonlinelearning'];

const CRM_DEFAULT_LISTS = [
    'course'  => CRM_DEFAULT_COURSES,
    'package' => CRM_DEFAULT_PACKAGES,
    'company' => CRM_DEFAULT_COMPANIES,
];
const CRM_LISTS = [
    'course'    => ['label' => 'Courses',    'one' => 'course',    'rename' => false, 'max' => 60],
    'package'   => ['label' => 'Packages',   'one' => 'package',   'rename' => false, 'max' => 60],
    'company'   => ['label' => 'Companies',  'one' => 'company',   'rename' => false, 'max' => 60],
    'tag'       => ['label' => 'Tags',       'one' => 'tag',       'rename' => true,  'max' => 40],
    'note_type' => ['label' => 'Note types', 'one' => 'note type', 'rename' => true,  'max' => 40],
];
const CRM_LIST_COLOURS = [
    'teal' => 'Teal', 'blue' => 'Blue', 'indigo' => 'Indigo', 'purple' => 'Purple', 'pink' => 'Pink',
    'red' => 'Red', 'orange' => 'Orange', 'amber' => 'Amber', 'green' => 'Green', 'slate' => 'Grey',
];
const CRM_LIST_MAX_ITEMS = 100;

function crm_lists_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = "CREATE TABLE IF NOT EXISTS crm_list_items (
        id         INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
        list_key   VARCHAR(20)  NOT NULL,
        value      VARCHAR(80)  NOT NULL,
        colour     VARCHAR(12)  NOT NULL DEFAULT '',
        sort_order INT          NOT NULL DEFAULT 0,
        active     TINYINT(1)   NOT NULL DEFAULT 1,
        created_by VARCHAR(50)  NOT NULL DEFAULT '',
        created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_crm_list_items (list_key, value),
        KEY idx_crm_list_items_order (list_key, active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('lists: ' . $conn->error);
    }
    $done = true;
}

function crm_lists_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    if (!preg_match('/^\s*SELECT\b/i', $sql)) {
        // A write: lists read earlier in this request are read again.
        $GLOBALS['crm_list_generation'] = ($GLOBALS['crm_list_generation'] ?? 0) + 1;
    }
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('lists: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('lists: ' . $error);
    }
    return $stmt;
}

/** The default items of a list, shaped like stored ones (id 0). */
function crm_list_defaults(string $key): array
{
    $out = [];
    foreach (CRM_DEFAULT_LISTS[$key] ?? [] as $i => $value) {
        $out[] = ['id' => 0, 'list_key' => $key, 'value' => $value, 'colour' => '', 'sort_order' => ($i + 1) * 10, 'active' => true];
    }
    return $out;
}

/**
 * Items of a list in order. Course, package and company fall back to the
 * defaults while nothing is stored (or if the database can't be read).
 *
 * @return array<int, array{id:int, list_key:string, value:string, colour:string, sort_order:int, active:bool}>
 */
function crm_list_items(?mysqli $conn, string $key, bool $includeHidden = false): array
{
    static $cache = [];
    if (!isset(CRM_LISTS[$key])) {
        return [];
    }
    $all = null;
    if ($conn !== null) {
        // The generation changes on every write, so a change is seen at once.
        $cacheKey = spl_object_id($conn) . ':' . $key . ':' . ($GLOBALS['crm_list_generation'] ?? 0);
        if (!isset($cache[$cacheKey])) {
            try {
                crm_lists_ensure($conn);
                $stmt = crm_lists_exec($conn, 'SELECT id, list_key, value, colour, sort_order, active FROM crm_list_items WHERE list_key = ? ORDER BY sort_order, id', 's', [$key]);
                $cache[$cacheKey] = array_map(static fn(array $r): array => [
                    'id' => (int) $r['id'], 'list_key' => (string) $r['list_key'], 'value' => (string) $r['value'],
                    'colour' => isset(CRM_LIST_COLOURS[$r['colour']]) ? (string) $r['colour'] : '',
                    'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active'],
                ], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
                $stmt->close();
            } catch (Throwable $e) {
                error_log('lists: ' . $e->getMessage());
                $cache[$cacheKey] = null;
            }
        }
        $all = $cache[$cacheKey];
    }
    if (!$all) {
        $all = crm_list_defaults($key);
    }
    return $includeHidden ? $all : array_values(array_filter($all, static fn($i) => $i['active']));
}

/** Read a list again, bypassing the per-request cache. */
function crm_list_items_fresh(mysqli $conn, string $key, bool $includeHidden = false): array
{
    crm_lists_ensure($conn);
    $stmt = crm_lists_exec($conn, 'SELECT id, list_key, value, colour, sort_order, active FROM crm_list_items WHERE list_key = ? ORDER BY sort_order, id', 's', [$key]);
    $rows = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'list_key' => (string) $r['list_key'], 'value' => (string) $r['value'],
        'colour' => isset(CRM_LIST_COLOURS[$r['colour']]) ? (string) $r['colour'] : '',
        'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active'],
    ], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    $stmt->close();
    if (!$rows) {
        $rows = crm_list_defaults($key);
    }
    return $includeHidden ? $rows : array_values(array_filter($rows, static fn($i) => $i['active']));
}

/** Just the names (shown choices). */
function crm_list_values(?mysqli $conn, string $key): array
{
    return array_column(crm_list_items($conn, $key), 'value');
}

/** Courses to choose from. */
function crm_courses(?mysqli $conn = null): array
{
    return crm_list_values($conn, 'course');
}

/** value => colour for a list (only items with a colour). */
function crm_list_colours(?mysqli $conn, string $key): array
{
    $out = [];
    foreach (crm_list_items($conn, $key, true) as $item) {
        if ($item['colour'] !== '') {
            $out[$item['value']] = $item['colour'];
        }
    }
    return $out;
}

/**
 * Choices for a select on Edit contact: the shown items, plus the current
 * value if it is hidden or not in the list (so it is never lost on save).
 *
 * @return array<int, array{value:string, label:string}>
 */
function crm_list_choices_with(?mysqli $conn, string $key, string $current): array
{
    $out = [];
    foreach (crm_list_items($conn, $key) as $item) {
        $out[] = ['value' => $item['value'], 'label' => $item['value']];
    }
    if ($current !== '' && !in_array($current, array_column($out, 'value'), true)) {
        $out[] = ['value' => $current, 'label' => $current . ' (no longer in the list)'];
    }
    return $out;
}

/** Copy the defaults into the table the first time a default list is changed. */
function crm_list_seed(mysqli $conn, string $key, string $username): void
{
    crm_lists_ensure($conn);
    $stmt = crm_lists_exec($conn, 'SELECT COUNT(*) FROM crm_list_items WHERE list_key = ?', 's', [$key]);
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($count > 0) {
        return;
    }
    foreach (crm_list_defaults($key) as $item) {
        crm_lists_exec(
            $conn,
            'INSERT IGNORE INTO crm_list_items (list_key, value, sort_order, created_by) VALUES (?, ?, ?, ?)',
            'ssis',
            [$key, $item['value'], $item['sort_order'], $username]
        )->close();
    }
}

/**
 * Check a name and colour typed in Settings.
 *
 * @return array{0: ?array{value:string, colour:string}, 1: string}
 */
function crm_list_clean(string $key, array $in): array
{
    if (!isset(CRM_LISTS[$key])) {
        return [null, 'Unknown list.'];
    }
    $value = trim(preg_replace('/\s+/u', ' ', (string) ($in['value'] ?? '')) ?? '');
    $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    $colour = (string) ($in['colour'] ?? '');
    $max = CRM_LISTS[$key]['max'];
    if ($value === '') {
        return [null, 'Type a name.'];
    }
    if (mb_strlen($value) > $max) {
        return [null, 'Keep the name to ' . $max . ' characters.'];
    }
    if ($colour !== '' && !isset(CRM_LIST_COLOURS[$colour])) {
        return [null, 'Pick one of the colours.'];
    }
    return [['value' => $value, 'colour' => $colour], ''];
}

/** Find an item by name (case-insensitive), hidden ones included. */
function crm_list_find(mysqli $conn, string $key, string $value): ?array
{
    foreach (crm_list_items_fresh($conn, $key, true) as $item) {
        if ($item['id'] > 0 && mb_strtolower($item['value']) === mb_strtolower($value)) {
            return $item;
        }
    }
    return null;
}

function crm_list_item(mysqli $conn, int $id): ?array
{
    crm_lists_ensure($conn);
    $stmt = crm_lists_exec($conn, 'SELECT id, list_key, value, colour, sort_order, active FROM crm_list_items WHERE id = ?', 'i', [$id]);
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$r) {
        return null;
    }
    return ['id' => (int) $r['id'], 'list_key' => (string) $r['list_key'], 'value' => (string) $r['value'],
        'colour' => (string) $r['colour'], 'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active']];
}

/**
 * Add an item at the end. A hidden item with the same name is shown again
 * instead (so nothing is duplicated). Returns the item id.
 */
function crm_list_add(mysqli $conn, string $key, string $value, string $colour, string $username): int
{
    crm_list_seed($conn, $key, $username);
    $existing = crm_list_find($conn, $key, $value);
    if ($existing) {
        if ($existing['active']) {
            throw new DomainException('"' . $existing['value'] . '" is already in the list.');
        }
        crm_lists_exec($conn, 'UPDATE crm_list_items SET active = 1, colour = ? WHERE id = ?', 'si', [$colour, $existing['id']])->close();
        return $existing['id'];
    }
    $stmt = crm_lists_exec($conn, 'SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM crm_list_items WHERE list_key = ?', 's', [$key]);
    [$count, $max] = array_map('intval', $stmt->get_result()->fetch_row());
    $stmt->close();
    if ($count >= CRM_LIST_MAX_ITEMS) {
        throw new LengthException('A list can have at most ' . CRM_LIST_MAX_ITEMS . ' items.');
    }
    $order = $max + 10;
    $stmt = crm_lists_exec(
        $conn,
        'INSERT INTO crm_list_items (list_key, value, colour, sort_order, created_by) VALUES (?, ?, ?, ?, ?)',
        'sssis',
        [$key, $value, $colour, $order, $username]
    );
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/** Change an item's colour, and its name when the list allows renaming. */
function crm_list_update(mysqli $conn, array $item, string $value, string $colour): void
{
    if (!CRM_LISTS[$item['list_key']]['rename'] || $value === $item['value']) {
        $value = $item['value'];
    } else {
        $clash = crm_list_find($conn, $item['list_key'], $value);
        if ($clash && $clash['id'] !== $item['id']) {
            throw new DomainException('"' . $clash['value'] . '" is already in the list.');
        }
    }
    crm_lists_exec($conn, 'UPDATE crm_list_items SET value = ?, colour = ? WHERE id = ?', 'ssi', [$value, $colour, $item['id']])->close();
}

function crm_list_set_active(mysqli $conn, int $id, bool $active): void
{
    $flag = $active ? 1 : 0;
    crm_lists_exec($conn, 'UPDATE crm_list_items SET active = ? WHERE id = ?', 'ii', [$flag, $id])->close();
}

/** Move an item one place up (-1) or down (+1). */
function crm_list_move(mysqli $conn, array $item, int $direction): void
{
    $ids = array_column(crm_list_items_fresh($conn, $item['list_key'], true), 'id');
    $pos = array_search($item['id'], $ids, true);
    $swap = $pos === false ? -1 : $pos + ($direction < 0 ? -1 : 1);
    if ($pos === false || $swap < 0 || $swap >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $conn->begin_transaction();
    try {
        foreach ($ids as $i => $id) {
            $order = ($i + 1) * 10;
            crm_lists_exec($conn, 'UPDATE crm_list_items SET sort_order = ? WHERE id = ?', 'ii', [$order, $id])->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** How many students use each course / package / company name. */
function crm_list_usage(mysqli $conn, string $key): array
{
    if (!in_array($key, ['course', 'package', 'company'], true)) {
        return [];
    }
    $res = $conn->query("SELECT `$key`, COUNT(*) FROM contacts WHERE `$key` IS NOT NULL AND `$key` <> '' GROUP BY `$key`");
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$value, $n]) {
        $out[(string) $value] = (int) $n;
    }
    return $out;
}

/** A coloured chip. */
function crm_chip(string $text, string $colour = '', string $extraClass = ''): string
{
    $colour = isset(CRM_LIST_COLOURS[$colour]) ? $colour : 'slate';
    return '<span class="crm-chip crm-chip--' . $colour . ($extraClass !== '' ? ' ' . htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') : '') . '">'
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
}
