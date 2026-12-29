<?php
/**
 * Compare two CV versions of a student side by side (includes/cv_versions.php).
 *
 * GET id (student), a and b (file ids, older first). The text is read in the
 * browser, like the ATS check (pdf.js, mammoth), and compared line by line by
 * assets/js/cv-compare.js. Nothing is saved.
 *
 * Staff only see their own students (same rule as the ATS check).
 */
declare(strict_types=1);
session_start([
    'cookie_httponly' => true,
    'cookie_secure'   => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);
$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit;
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();
$username = (string) $_SESSION['username'];

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/cv_versions.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}
$csrfToken = CsrfToken::generate();
session_write_close();

$userData = [];
$s = $conn->prepare('SELECT username, email, profile_pic, role FROM users WHERE username=?');
if ($s) {
    $s->bind_param('s', $username);
    $s->execute();
    $userData = $s->get_result()->fetch_assoc() ?: [];
    $s->close();
}
$role = strtolower(trim((string) ($userData['role'] ?? 'staff')));
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

$contactId = (int) ($_GET['id'] ?? 0);
$s = $conn->prepare('SELECT id, name, surname, assigned_user FROM contacts WHERE id = ?');
$s->bind_param('i', $contactId);
$s->execute();
$contact = $s->get_result()->fetch_assoc();
$s->close();
if (!$contact) {
    abort(404, 'Student not found.');
}
if ($role === 'staff' && (string) $contact['assigned_user'] !== $username) {
    abort(403, 'This student is not assigned to you.');
}

$cvs = [];
try {
    foreach (cv_list($conn, $contactId) as $cv) {
        $cvs[$cv['file_id']] = $cv;
    }
} catch (Throwable $e) {
    error_log('cv_compare: ' . $e->getMessage());
}
$a = $cvs[(int) ($_GET['a'] ?? 0)] ?? null;
$b = $cvs[(int) ($_GET['b'] ?? 0)] ?? null;
$problem = '';
if (!$a || !$b || $a['file_id'] === $b['file_id']) {
    $problem = 'Choose two different CVs of this student to compare.';
} elseif (!cv_can_compare($a['name']) || !cv_can_compare($b['name'])) {
    $problem = 'Old Word .doc files can\'t be read in the browser. Save the CV as .docx or PDF and upload it again.';
}
if ($a && $b && $a['version'] > $b['version']) {
    [$a, $b] = [$b, $a]; // older on the left
}
$studentName = trim((string) $contact['name'] . ' ' . (string) $contact['surname']);
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$side = static fn(array $cv): array => [
    'id' => $cv['file_id'], 'version' => $cv['version'], 'name' => $cv['name'],
    'url' => '../actions/download_file.php?id=' . $cv['file_id'], 'score' => $cv['best_score'],
];
$config = $problem === '' ? ['old' => $side($a), 'new' => $side($b), 'pdfWorkerSrc' => 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js'] : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Compare CVs · <?= $e($studentName) ?> | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/cv-compare.css') ?>">
<?= crm_head_assets() ?>
</head>
<body>

<?= crm_top_nav(['username' => $username, 'profile_pic' => $profile_pic, 'home' => 'Boss_dashboard.php']) ?>
<?php render_profile_modal($userData); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content cvc-page">
    <div class="cvc-head">
        <div>
            <a href="contact_preview.php?id=<?= (int) $contactId ?>" class="cvc-back">&larr; <?= $e($studentName !== '' ? $studentName : 'Student') ?></a>
            <h1>Compare CVs</h1>
            <?php if (!$problem): ?>
            <p class="cvc-sub">Version <?= (int) $a['version'] ?> on the left, version <?= (int) $b['version'] ?> on the right. Lines only in the older CV are red; lines only in the newer one are green.</p>
            <?php endif; ?>
        </div>
        <?php if (!$problem): ?>
        <label class="cvc-toggle"><input type="checkbox" id="cvcChangesOnly"> Show changes only</label>
        <?php endif; ?>
    </div>

    <?php if ($problem): ?>
        <div class="cvc-card"><p class="cvc-msg"><?= $e($problem) ?></p></div>
    <?php else: ?>
    <div class="cvc-summary" id="cvcSummary" role="status">Reading both CVs…</div>
    <div class="cvc-grid">
        <?php foreach (['old' => $a, 'new' => $b] as $k => $cv): ?>
        <section class="cvc-card">
            <header class="cvc-card__head">
                <span class="cvc-ver<?= $cv['is_current'] ? ' is-current' : '' ?>">v<?= (int) $cv['version'] ?></span>
                <div class="cvc-card__title">
                    <a href="../actions/download_file.php?id=<?= (int) $cv['file_id'] ?>" target="_blank" rel="noopener noreferrer"><?= $e($cv['name']) ?></a>
                    <span><?= $e(date('j M Y', strtotime($cv['uploaded_at'] ?? $cv['added_at']))) ?><?= $cv['is_current'] ? ' · Current' : '' ?><?= $cv['best_score'] !== null ? ' · Best ATS ' . (int) $cv['best_score'] : '' ?></span>
                </div>
            </header>
            <ol class="cvc-lines" id="cvc-<?= $k ?>" aria-label="Version <?= (int) $cv['version'] ?> text"></ol>
        </section>
        <?php endforeach; ?>
    </div>
    <script type="application/json" id="cvcConfig"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
</div>
</main>

<script>
(function () {
  window.toggleProfileMenu = function () {
    var d = document.getElementById('profileDropdown');
    if (d) d.classList.toggle('show');
  };
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.profile-menu-container')) {
      var d = document.getElementById('profileDropdown');
      if (d) d.classList.remove('show');
    }
  });
})();
</script>
<?php if (!$problem): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" defer></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js" defer></script>
<script src="<?= crm_asset_url('js/cv-compare.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
