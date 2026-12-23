<?php
declare(strict_types=1);

// =============================================
// Save Contact – ITOL Recruit
// =============================================
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');

session_start();

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/custom_fields.php';
require_once __DIR__ . '/../includes/required_fields.php';

function sendJsonResponse(int $statusCode, array $data): void
{
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// 1. Auth – boss only
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'boss') {
    sendJsonResponse(403, [
        'success' => false,
        'message' => 'Unauthorized. Boss access is required.'
    ]);
}

// 2. Method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(405, [
        'success' => false,
        'message' => 'Invalid request method.'
    ]);
}

// 3. CSRF
$submittedToken = $_POST['csrf_token']
    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
    ?? null;

try {
    CsrfToken::verify($submittedToken);
} catch (Throwable $e) {
    error_log('Save contact CSRF failed: ' . $e->getMessage());
    sendJsonResponse(403, [
        'success' => false,
        'message' => 'Your session may have expired. Refresh the page and try again.'
    ]);
}

// 4. DB connection
if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('Save contact: no database connection');
    sendJsonResponse(500, [
        'success' => false,
        'message' => 'Database connection unavailable.'
    ]);
}

// 5. Collect + sanitise
$profile_id   = trim((string)($_POST['profile_id']   ?? ''));
$name         = trim((string)($_POST['name']         ?? ''));
$surname      = trim((string)($_POST['surname']      ?? ''));
$company      = trim((string)($_POST['company']      ?? 'Career Smarter'));
$phone        = trim((string)($_POST['phone']        ?? ''));
$email        = trim((string)($_POST['email']        ?? ''));
$enrolled_date= trim((string)($_POST['enrolled_date']?? date('Y-m-d')));
$start_date   = trim((string)($_POST['start_date']   ?? ''));
$end_date     = trim((string)($_POST['end_date']     ?? ''));
$package      = trim((string)($_POST['package']      ?? ''));
$assigned_user= trim((string)($_POST['assigned_user']?? ''));
$course       = trim((string)($_POST['course']       ?? 'None'));
$linkedin     = trim((string)($_POST['linkedin']     ?? ''));
$github       = trim((string)($_POST['github']       ?? ''));
$portfolio    = trim((string)($_POST['portfolio']    ?? ''));

// Flags – keep as integers 0/1
$rr_received         = (($_POST['rr_received']         ?? '0') === '1') ? 1 : 0;
// Guarantee is always stored as 1 (Yes) or 0 (No).
$guaranteed          = (($_POST['guaranteed']          ?? '0') === '1' || ($_POST['guaranteed'] ?? '') === 'yes') ? 1 : 0;
$certificate         = (($_POST['certificate']         ?? '0') === '1' || ($_POST['certificate'] ?? '') === 'yes') ? 1 : 0;

// placed_transitioned is a STRING in your DB ('Placed' or empty)
$placed_transitioned = '';   // new contacts are never placed yet

// 6. Validation
if ($name === '' || $surname === '') {
    sendJsonResponse(422, ['success' => false, 'message' => 'Name and surname are required.']);
}
if ($profile_id === '') {
    sendJsonResponse(422, ['success' => false, 'message' => 'Profile ID is required.']);
}
if ($assigned_user === '') {
    sendJsonResponse(422, ['success' => false, 'message' => 'Assigned user is required.']);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendJsonResponse(422, ['success' => false, 'message' => 'Invalid email address.']);
}

$validDate = static function (string $date): bool {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
};

if (!$validDate($enrolled_date)) {
    sendJsonResponse(422, ['success' => false, 'message' => 'Invalid enrolled date.']);
}
if ($start_date !== '' && !$validDate($start_date)) {
    sendJsonResponse(422, ['success' => false, 'message' => 'Invalid start date.']);
}
if ($end_date !== '' && !$validDate($end_date)) {
    sendJsonResponse(422, ['success' => false, 'message' => 'Invalid deadline date.']);
}

// No-guarantee details (issues #10–#13): only for guarantee = No.
// Guaranteed contacts get NULL in these columns.
$noGuarantee = ng_values_from_input($guaranteed === 1, $enrolled_date, $_POST);
if ($noGuarantee['error'] !== null) {
    sendJsonResponse(422, ['success' => false, 'message' => $noGuarantee['error']]);
}
// Before the migration has run, contacts are saved exactly as before.
$saveNoGuarantee = ng_columns_ready($conn);

// Custom fields filled in on the New contact popup (cf[field id]). Checked
// before the contact is saved; with none posted, nothing here runs.
$customValues = [];
// Required details (Settings → Lists & tags). With nothing ticked, this changes nothing.
$reqRules = req_rules($conn);
$reqCfIds = req_required_cf_ids($reqRules);
if (!empty($_POST['cf']) && is_array($_POST['cf'])) {
    try {
        [$customValues, $cfError] = cf_values_from_create_form(cf_fields($conn), $_POST['cf'], $course, $reqCfIds);
    } catch (Throwable $e) {
        error_log('Save contact: custom fields: ' . $e->getMessage());
        [$customValues, $cfError] = [[], ''];
    }
    if ($cfError !== '') {
        sendJsonResponse(422, ['success' => false, 'message' => $cfError]);
    }
}

if ($reqRules['save']) {
    // Only what the New contact popup asks for (it has no job title or address box).
    $onForm = array_merge(
        array_map(static fn($c) => 'contact:' . $c, ['email', 'phone', 'course', 'package', 'company', 'start_date', 'end_date', 'linkedin', 'github', 'portfolio']),
        array_map(static fn($id) => 'cf:' . $id, array_keys(cf_fields($conn)))
    );
    $missing = req_missing($reqRules, 'save', compact('email', 'phone', 'course', 'package', 'company', 'start_date', 'end_date', 'linkedin', 'github', 'portfolio'), $customValues, cf_fields($conn), $onForm);
    if ($missing) {
        sendJsonResponse(422, ['success' => false, 'message' => req_message($missing)]);
    }
}

// Convert empty dates to real SQL NULL
$start_date = $start_date === '' ? null : $start_date;
$end_date   = $end_date   === '' ? null : $end_date;

// 7. INSERT – note the correct type string and NULL handling
$sql = "
    INSERT INTO contacts (
        profile_id, name, surname, company, phone, email,
        enrolled_date, start_date, end_date,
        rr_received, package, assigned_user,
        placed_transitioned, guaranteed, course, certificate,
        linkedin, github, portfolio,
        active%s
    ) VALUES (
        ?, ?, ?, ?, ?, ?,
        ?, ?, ?,
        ?, ?, ?,
        ?, ?, ?, ?,
        ?, ?, ?,
        1%s
    )
";
$sql = $saveNoGuarantee
    ? sprintf($sql,
        ', ' . implode(', ', [NG_COL_EXAM_PASSED, NG_COL_PAY_MISSED, NG_COL_FAILED_EXAM, NG_COL_OTHER_REASON]),
        ', ?, ?, ?, ?')
    : sprintf($sql, '', '');

try {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('Save contact prepare failed: ' . $conn->error);
        sendJsonResponse(500, [
            'success' => false,
            'message' => 'Unable to prepare the contact record. ' . $conn->error
        ]);
    }

    // Type string explanation (19 placeholders):
    // ssssss   = profile_id, name, surname, company, phone, email
    // sss      = enrolled_date, start_date, end_date
    // i        = rr_received
    // ss       = package, assigned_user
    // s        = placed_transitioned   ← STRING
    // i        = guaranteed
    // s        = course
    // i        = certificate
    // sss      = linkedin, github, portfolio
    $types = 'sssssssssisssisssss';

    // mysqli sends a PHP null as SQL NULL, so empty dates and the
    // no-guarantee columns of guaranteed contacts are stored as NULL.
    $params = [
        $profile_id,
        $name,
        $surname,
        $company,
        $phone,
        $email,
        $enrolled_date,
        $start_date,
        $end_date,
        $rr_received,
        $package,
        $assigned_user,
        $placed_transitioned,
        $guaranteed,
        $course,
        $certificate,
        $linkedin,
        $github,
        $portfolio,
    ];
    if ($saveNoGuarantee) {
        // s = Exams_Passed_Date, i = Payment_Missed, i = Faild_Exam, s = Guarantee_Other_Reason
        $types .= 'siis';
        $ng = $noGuarantee['values'];
        array_push($params, $ng[NG_COL_EXAM_PASSED], $ng[NG_COL_PAY_MISSED], $ng[NG_COL_FAILED_EXAM], $ng[NG_COL_OTHER_REASON]);
    }
    $stmt->bind_param($types, ...$params);

    if (!$stmt->execute()) {
        error_log('Save contact execute failed: ' . $stmt->error);
        $stmt->close();
        sendJsonResponse(500, [
            'success' => false,
            'message' => 'Unable to save the contact: ' . $stmt->error
        ]);
    }

    $insertedId = (int)$stmt->insert_id;
    $stmt->close();

    // The contact is saved; a problem with its custom fields is logged, not shown as a failure.
    foreach ($customValues as $fieldId => $value) {
        try {
            cf_set_value($conn, (int) $fieldId, $insertedId, $value, (string) $_SESSION['username']);
        } catch (Throwable $e) {
            error_log('Save contact: custom field ' . $fieldId . ': ' . $e->getMessage());
        }
    }

    CsrfToken::rotate();

    sendJsonResponse(201, [
        'success' => true,
        'message' => 'Contact added successfully.',
        'id'      => $insertedId,
        'assigned_user' => $assigned_user
    ]);

} catch (Throwable $e) {
    error_log('Save contact exception: ' . $e->getMessage());
    sendJsonResponse(500, [
        'success' => false,
        'message' => 'Unexpected error: ' . $e->getMessage()
    ]);
}