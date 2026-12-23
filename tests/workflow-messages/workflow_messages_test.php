<?php
/** Workflow steps, message templates and date reminders. Run: php tests/workflow-messages/workflow_messages_test.php */
declare(strict_types=1);

if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/workflow_steps.php';
require __DIR__ . '/../../includes/message_templates.php';
require __DIR__ . '/../../includes/date_reminders.php';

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

// ── Workflow steps: with nothing stored, exactly today's 10 ─────
$check(CRM_DEFAULT_WORKFLOW_STEPS === ['Welcome Email', 'R&R Received', 'Intro Call', 'CV Done', '2nd Call', 'CV Tailoring Call', '3rd Call', 'LinkedIn', 'Job Links', 'Mock Interview'], 'the usual 10 steps, same names and order');
$check(wf_step_names_for(null, 'Data') === CRM_DEFAULT_WORKFLOW_STEPS, 'no database: the usual steps');
$check(count(wf_defaults()) === 10 && wf_defaults()[0]['id'] === 0 && wf_defaults()[0]['active'], 'defaults shaped like stored steps');
$check(wf_applies_to(['courses' => []], 'Cyber') && wf_applies_to(['courses' => ['Data']], 'Data') && !wf_applies_to(['courses' => ['Data']], 'Cyber') && !wf_applies_to(['courses' => ['Data']], null), 'step courses');
[$c, $e] = wf_clean(['name' => "  Portfolio   review ", 'courses' => ['Data', 'Nope', 5]], ['Data', 'BA']);
$check($c === ['name' => 'Portfolio review', 'courses' => ['Data']], 'step cleaned, unknown courses dropped');
$check(wf_clean(['name' => ''], [])[0] === null && wf_clean(['name' => str_repeat('a', 61)], [])[0] === null, 'empty and too long refused');
$check(wf_decode_courses('') === [] && wf_decode_courses('["A",1]') === ['A'] && wf_decode_courses('bad') === [], 'courses JSON decoded safely');

// Student page and saving progress
$pv = $src('pages/contact_preview.php');
$check(str_contains($pv, "wf_step_names_for(\$conn, (string) (\$contact['course'] ?? ''))"), 'student page uses the student\'s steps');
$check(!str_contains($pv, '"Welcome Email", "R&R Received"'), 'hard-coded steps removed from the student page');
$check(str_contains($pv, "json_encode(\$step_name, JSON_UNESCAPED_UNICODE), ENT_QUOTES"), 'step names passed to JS safely');
$uw = $src('actions/update_workflow.php');
$check(str_contains($uw, 'UPDATE workflow SET status = ? WHERE contact_id = ? AND step_name = ?'), 'existing progress update unchanged');
$check(str_contains($uw, 'wf_is_step_for($conn, $step_name, (string) $course)') && str_contains($uw, 'INSERT INTO workflow (contact_id, step_name, status)'), 'a new step is added only when the course has it');
$check(!preg_match('/DELETE\s+FROM\s+workflow\b/i', $src('includes/workflow_steps.php') . $uw), 'progress is never deleted');
$check(!preg_match('/\bUPDATE\s+workflow\s/i', $src('includes/workflow_steps.php')), 'step settings never change progress');

// ── Message templates ───────────────────────────────────────────
$contact = ['name' => 'Amira', 'surname' => 'Khan', 'course' => 'Data', 'package' => 'Placement', 'company' => '', 'profile_id' => 'P-1',
    'email' => 'a@example.com', 'phone' => '', 'start_date' => '2027-01-04', 'end_date' => null, 'assigned_user' => 'sarah'];
$fields = [
    1 => ['id' => 1, 'label' => 'Visa status', 'type' => 'select', 'options' => ['Granted', 'Pending']],
    2 => ['id' => 2, 'label' => 'Visa expiry', 'type' => 'date', 'options' => []],
    3 => ['id' => 3, 'label' => 'Course', 'type' => 'text', 'options' => []],
];
$vars = mt_vars($contact, 'boss', $fields, [1 => ['value' => 'Granted'], 2 => '2027-03-01', 3 => 'should not win'], '2026-12-23');
$check($vars['first name'] === 'Amira' && $vars['full name'] === 'Amira Khan' && $vars['advisor'] === 'sarah' && $vars['my name'] === 'boss', 'student values');
$check($vars['start date'] === '4 January 2027' && $vars['deadline'] === '' && $vars['today'] === '23 December 2026', 'dates written out, empty when missing');
$check($vars['visa status'] === 'Granted' && $vars['visa expiry'] === '1 March 2027', 'custom fields by name');
$check($vars['course'] === 'Data', 'a custom field never replaces a built-in fill-in');
$check(mt_vars(['course' => 'None'], 'x')['course'] === '', '"None" course is empty');
[$t, $miss, $unk] = mt_fill("Hi {First  Name}, {course} ends {deadline}. {bogus} {}", $vars);
$check($t === 'Hi Amira, Data ends . {bogus} {}', 'filled, case and spaces ignored, unknown left as typed: ' . $t);
$check($miss === ['deadline'] && $unk === ['{bogus}'], 'missing and unknown reported');
$check(mt_fill('{a}{a}', ['a' => '<b>'])[0] === '<b><b>', 'values are plain text (escaped where shown)');
$check(mt_unknown_fillins('{first name} {Visa Expiry} {nope} {nope}', $fields) === ['{nope}'], 'unknown fill-ins found once');
$check(mt_date('2027-01-04 10:00:00') === '4 January 2027' && mt_date('0000-00-00') === '' && mt_date('junk') === '' && mt_date(null) === '', 'mt_date');
[$c, $e] = mt_clean(['name' => ' Welcome ', 'subject' => "Hi\n{first name}", 'body' => "Line 1\r\n\r\nLine 2\x07", 'courses' => ['Data', 'X']], ['Data']);
$check($c === ['name' => 'Welcome', 'subject' => 'Hi {first name}', 'body' => "Line 1\n\nLine 2", 'courses' => ['Data']], 'template cleaned, line breaks kept in the body');
$check(mt_clean(['name' => 'x', 'body' => ''], [])[0] === null && mt_clean(['name' => '', 'body' => 'x'], [])[0] === null, 'name and message needed');
$check(mt_clean(['name' => 'x', 'body' => str_repeat('a', MT_MAX_BODY + 1)], [])[0] === null, 'body length limit');
$check(array_key_exists('first name', MT_FILLINS) && array_key_exists('advisor', MT_FILLINS) && array_key_exists('course', MT_FILLINS), 'fill-ins asked for are offered');

$js = $src('assets/js/message-templates.js');
$check(!str_contains($js, 'inner' . 'HTML') && str_contains($js, 'textContent'), 'message popup built with DOM calls only');
$check(str_contains($pv, 'JSON_HEX_TAG') && str_contains($pv, 'id="msgTemplates"'), 'templates embedded as safe JSON');
$check(str_contains($pv, '<?php if ($pvMessages): ?>'), 'Message button only when there are templates');

// ── Date reminders ──────────────────────────────────────────────
$check(dr_clean_days('') === null && dr_clean_days('0') === null && dr_clean_days(' 30 ') === 30 && dr_clean_days('365') === 365, 'days accepted');
$check(dr_clean_days('366') === false && dr_clean_days('-1') === false && dr_clean_days('1.5') === false && dr_clean_days('abc') === false, 'bad days refused');
$check(dr_when('2026-12-23', '2026-12-23') === 'today' && dr_when('2026-12-24', '2026-12-23') === 'tomorrow' && dr_when('2027-01-22', '2026-12-23') === 'in 30 days', 'wording');
$dr = $src('includes/date_reminders.php');
$check(str_contains($dr, "'cfdate:' . \$fieldId . ':' . \$id . ':' . \$date"), 'one alert per student and date');
$check(str_contains($dr, 'c.active = 1'), 'active students only, like deadline reminders');
$check(str_contains($dr, "\$f['type'] !== 'date'"), 'only date fields remind');
$notify = $src('includes/notifications.php');
$check(str_contains($notify, "'student_date'") && str_contains($notify, 'dr_sweep($conn, $username, $isBoss, $today)'), 'reminders wired into the bell');
$check(str_contains($notify, "crm_table_exists(\$conn, 'custom_field_reminders')"), 'sweep skips when nothing is set up');

// ── Settings and the migration ──────────────────────────────────
$set = $src('pages/settings.php');
$check(str_contains($set, "'workflow'") && str_contains($set, 'settings.php?tab=workflow'), 'Workflow & messages tab');
foreach (['wf_add', 'wf_courses', 'wf_toggle', 'wf_move', 'mt_save', 'mt_toggle', 'mt_move'] as $a) {
    $check(str_contains($set, "'$a'"), "settings handles $a");
}
$check(str_contains($set, 'dr_save($conn, $cfId') && str_contains($set, 'id="cf_remind_days"'), 'reminder saved from the custom field popup');
$mig = $src('database/migrations/2027_01_02_workflow_templates_reminders.sql');
foreach (['workflow_step_templates', 'message_templates', 'custom_field_reminders'] as $table) {
    $check(str_contains($mig, "CREATE TABLE IF NOT EXISTS $table"), "migration creates $table");
}
$check(!preg_match('/\b(ALTER|DROP|UPDATE|DELETE|RENAME|TRUNCATE)\b/i', preg_replace('/^--.*$/m', '', $mig)), 'migration only creates tables');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
