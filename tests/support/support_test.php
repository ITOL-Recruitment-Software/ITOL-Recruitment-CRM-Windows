<?php
/**
 * Tests for the validation helpers in includes/support.php.
 * Run: php tests/support/support_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/support.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

$valid = ['subject' => 'Cannot open ATS', 'category' => 'technical', 'priority' => 'high', 'message' => 'The ATS page shows a blank screen.'];

// Whitelists
$check(array_keys(support_categories()) === ['technical', 'account', 'bug', 'data', 'feature', 'other'], 'categories');
$check(support_categories()['bug'] === "Something isn't working", 'bug label');
$check(array_keys(support_priorities()) === ['low', 'normal', 'high', 'urgent'], 'priorities');
$check(support_statuses() === ['open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed'], 'statuses and labels');
$check(support_label(support_statuses(), 'in_progress') === 'In progress', 'label lookup');
$check(support_label(support_statuses(), 'weird_one') === 'Weird one', 'label fallback');

// Valid ticket
$r = support_validate_ticket($valid);
$check($r['errors'] === [], 'valid ticket has no errors');
$check($r['values']['subject'] === 'Cannot open ATS' && $r['values']['priority'] === 'high' && $r['values']['page_url'] === null, 'valid ticket values');

// Trimming and normalising
$r = support_validate_ticket(['subject' => "  Two\n  lines  ", 'category' => 'bug', 'message' => "  Line one\r\nLine two  "]);
$check($r['errors'] === [] && $r['values']['subject'] === 'Two lines', 'subject trimmed to one line');
$check($r['values']['message'] === "Line one\nLine two", 'message trimmed, CRLF normalised');
$check($r['values']['priority'] === 'normal', 'priority defaults to normal');

// Subject length (characters, not bytes)
$check(isset(support_validate_ticket(['subject' => 'ab'] + $valid)['errors']['subject']), 'subject 2 chars rejected');
$check(!isset(support_validate_ticket(['subject' => 'abc'] + $valid)['errors']['subject']), 'subject 3 chars ok');
$check(!isset(support_validate_ticket(['subject' => str_repeat('a', 150)] + $valid)['errors']['subject']), 'subject 150 chars ok');
$check(isset(support_validate_ticket(['subject' => str_repeat('a', 151)] + $valid)['errors']['subject']), 'subject 151 chars rejected');
$check(!isset(support_validate_ticket(['subject' => str_repeat('é', 150)] + $valid)['errors']['subject']), 'subject counts characters, not bytes');
$check(isset(support_validate_ticket(['subject' => '      '] + $valid)['errors']['subject']), 'blank subject rejected');

// Message length
$check(isset(support_validate_ticket(['message' => '123456789'] + $valid)['errors']['message']), 'message 9 chars rejected');
$check(!isset(support_validate_ticket(['message' => '1234567890'] + $valid)['errors']['message']), 'message 10 chars ok');
$check(!isset(support_validate_ticket(['message' => str_repeat('x', 5000)] + $valid)['errors']['message']), 'message 5000 chars ok');
$check(isset(support_validate_ticket(['message' => str_repeat('x', 5001)] + $valid)['errors']['message']), 'message 5001 chars rejected');
$check(isset(support_validate_ticket(['message' => '   short   '] + $valid)['errors']['message']), 'padding does not count');

// Whitelists enforced
$check(isset(support_validate_ticket(['category' => 'hacking'] + $valid)['errors']['category']), 'unknown category rejected');
$check(isset(support_validate_ticket(['category' => ''] + $valid)['errors']['category']), 'missing category rejected');
$check(isset(support_validate_ticket(['priority' => 'critical'] + $valid)['errors']['priority']), 'unknown priority rejected');
$check(isset(support_validate_ticket(['category' => ['technical']] + $valid)['errors']['category']), 'array category rejected');
$check(count(support_validate_ticket([])['errors']) === 3, 'empty input: subject, category, message errors');

// page_url: only a site path or http(s) URL is kept
$check(support_validate_ticket(['page_url' => '/pages/contacts.php?id=5'] + $valid)['values']['page_url'] === '/pages/contacts.php?id=5', 'page_url path kept');
$check(support_validate_ticket(['page_url' => 'javascript:alert(1)'] + $valid)['values']['page_url'] === null, 'page_url javascript: dropped');
$check(support_validate_ticket(['page_url' => '/' . str_repeat('a', 300)] + $valid)['values']['page_url'] === null, 'page_url too long dropped');
$check(support_validate_ticket(['page_url' => '/a"><script>'] + $valid)['values']['page_url'] === null, 'page_url with quotes dropped');

// Replies
$check(support_validate_reply('ok') === null, 'short reply ok');
$check(support_validate_reply('x') === null, '1-char reply ok');
$check(support_validate_reply('') !== null, 'empty reply rejected');
$check(support_validate_reply("  \n ") !== null, 'whitespace reply rejected');
$check(support_validate_reply(str_repeat('x', 5000)) === null, '5000-char reply ok');
$check(support_validate_reply(str_repeat('x', 5001)) !== null, '5001-char reply rejected');
$check(support_validate_reply(null) !== null && support_validate_reply(['a']) !== null, 'non-string reply rejected');

// Status
foreach (['open', 'in_progress', 'resolved', 'closed'] as $s) {
    $check(support_valid_status($s), "status $s valid");
}
$check(!support_valid_status('done') && !support_valid_status('') && !support_valid_status(null) && !support_valid_status('OPEN'), 'bad statuses rejected');

// Ticket ids
$check(support_ticket_id('42') === 42 && support_ticket_id(7) === 7, 'ticket id parsed');
$check(support_ticket_id('0') === 0 && support_ticket_id('-3') === 0 && support_ticket_id('4x') === 0 && support_ticket_id('1 OR 1=1') === 0, 'bad ticket ids rejected');
$check(support_ticket_id('99999999999') === 0 && support_ticket_id(null) === 0 && support_ticket_id(['1']) === 0, 'out-of-range / non-scalar ids rejected');

// Roles and access
$check(support_is_boss('boss') && support_is_boss(' Boss ') && !support_is_boss('staff') && !support_is_boss(null) && !support_is_boss('manager'), 'boss detection');
$check(support_can_access('advisor1', 'staff', 'advisor1'), 'owner can access');
$check(!support_can_access('advisor1', 'staff', 'advisor2'), 'other staff cannot access');
$check(!support_can_access('advisor1', 'staff', 'Advisor1'), 'owner match is exact');
$check(support_can_access('boss', 'boss', 'advisor2'), 'boss can access any');
$check(!support_can_access('', 'staff', ''), 'empty username cannot access');

// Status after reply
$check(support_status_after_reply('resolved', 'staff') === 'open', 'staff reply reopens resolved');
$check(support_status_after_reply('closed', 'staff') === 'open', 'staff reply reopens closed');
$check(support_status_after_reply('in_progress', 'staff') === 'in_progress', 'staff reply keeps in progress');
$check(support_status_after_reply('open', 'staff') === 'open', 'staff reply keeps open');
$check(support_status_after_reply('resolved', 'boss') === 'resolved', 'boss reply keeps status');

// Inbox filters
$check(support_inbox_filters([]) === ['status' => 'active', 'category' => '', 'q' => ''], 'filter defaults');
$check(support_inbox_filters(['status' => 'resolved', 'category' => 'bug', 'q' => '  login   page ']) === ['status' => 'resolved', 'category' => 'bug', 'q' => 'login page'], 'filters kept');
$check(support_inbox_filters(['status' => 'all'])['status'] === 'all', 'status all');
$check(support_inbox_filters(['status' => "open' OR 1=1", 'category' => 'x'])['status'] === 'active' && support_inbox_filters(['category' => 'x'])['category'] === '', 'bad filters reset');
$check(mb_strlen(support_inbox_filters(['q' => str_repeat('a', 300)])['q']) === 100, 'search capped at 100');

// LIKE escaping
$check(support_like('50%_off\\') === '%50\\%\\_off\\\\%', 'LIKE wildcards escaped');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
