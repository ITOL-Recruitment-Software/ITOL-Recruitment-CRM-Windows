<?php
/** CV versions: file names, line comparison and wiring. Run: php tests/cv-versions/cv_versions_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/cv_versions.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};
$root = dirname(__DIR__, 2);
$src = static fn(string $rel): string => (string) file_get_contents($root . '/' . $rel);

// ── File names ──────────────────────────────────────────────────
$check(cv_is_cv_name('anything.pdf') && cv_is_cv_name('x.DOCX') && cv_is_cv_name('x.doc') && cv_is_cv_name('x.txt'), 'CV file types');
$check(!cv_is_cv_name('photo.jpg') && !cv_is_cv_name('cv.zip') && !cv_is_cv_name('noext'), 'other types are not CVs');
$check(cv_looks_like_cv('Ben_Okafor_CV_2026.pdf') && cv_looks_like_cv('my-resume.docx') && cv_looks_like_cv('Curriculum Vitae.txt'), 'names that look like a CV');
$check(!cv_looks_like_cv('portfolio.txt') && !cv_looks_like_cv('cvs-list.jpg') && !cv_looks_like_cv('CV.png'), 'names that do not');
$check(cv_can_compare('a.pdf') && cv_can_compare('a.docx') && cv_can_compare('a.txt') && !cv_can_compare('a.doc'), 'old .doc cannot be compared');

// ── Line comparison ─────────────────────────────────────────────
$check(cv_diff_lines("a\nb\nc", "a\nb\nc") === [['same', 'a'], ['same', 'b'], ['same', 'c']], 'identical');
$check(cv_diff_lines("a\nb\nc", "a\nx\nc") === [['same', 'a'], ['del', 'b'], ['add', 'x'], ['same', 'c']], 'changed line');
$check(cv_diff_lines("a\n\n  b  \r\n", "a\nb\nc") === [['same', 'a'], ['same', 'b'], ['add', 'c']], 'blank lines and spaces ignored, added line');
$check(cv_diff_lines('', "a") === [['add', 'a']] && cv_diff_lines("a", '') === [['del', 'a']], 'empty sides');

// ── Wiring ──────────────────────────────────────────────────────
$inc = $src('includes/cv_versions.php');
$check(str_contains($inc, 'CREATE TABLE IF NOT EXISTS cv_versions') && str_contains($inc, 'CREATE TABLE IF NOT EXISTS ats_report_cv'), 'tables created when needed');
$check(!preg_match('/\b(ALTER|DROP|TRUNCATE)\b/i', $inc) && !preg_match('/(UPDATE|DELETE FROM)\s+(files|ats_reports|contacts)\b/i', $inc), 'never changes files, ATS reports or students');
$mig = $src('database/migrations/2027_01_04_cv_versions.sql');
$check(substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 2 && !preg_match('/^\s*(ALTER|DROP|UPDATE|DELETE|INSERT)/mi', $mig), 'migration only adds two tables');
$act = $src('actions/cv_versions.php');
$check(str_contains($act, 'CsrfToken::verify') && str_contains($act, "'staff'") && str_contains($act, 'assigned_user'), 'action: CSRF and staff only on their own students');
$check(str_contains($src('actions/add_file.php'), "\$_POST['is_cv']") && str_contains($src('actions/add_file.php'), 'cv_mark('), 'upload can add a CV version');
$check(str_contains($src('actions/delete_file.php'), 'cv_forget_file('), 'deleting a file forgets its CV version');
$check(str_contains($src('actions/ats_report_save.php'), 'cv_link_report(') && str_contains($src('actions/ats_contacts.php'), 'cv_report_versions('), 'ATS reports record and show the CV version');
$page = $src('pages/contact_preview.php');
$check(str_contains($page, 'id="cvVersions"') && str_contains($page, 'id="fileIsCv"') && str_contains($page, 'cv-versions.js'), 'student page: CV card and upload tick box');
$cmp = $src('pages/cv_compare.php');
$check(str_contains($cmp, "abort(403") && str_contains($cmp, "abort(404"), 'compare page checks access');
foreach (['assets/js/cv-versions.js', 'assets/js/cv-compare.js'] as $js) {
    $check(!str_contains($src($js), 'innerHTML'), "$js builds the page with DOM calls only");
}
$check(str_contains($src('assets/js/ats.js'), 'is_current') && str_contains($src('assets/js/ats.js'), 'file_id: state.cvFileId'), 'ATS check prefers the current CV and saves its file');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
