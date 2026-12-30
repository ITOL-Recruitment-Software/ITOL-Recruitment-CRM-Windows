<?php
/**
 * Editing notes on the student page: wiring and access rules (source checks).
 *   php tests/notes/notes_edit_test.php
 */
declare(strict_types=1);

$checks = 0;
$failures = 0;
$check = static function (bool $ok, string $what) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};
$root = dirname(__DIR__, 2);
$act = file_get_contents("$root/actions/update_note.php");
$pv  = file_get_contents("$root/pages/contact_preview.php");

$check(str_contains($act, 'CsrfToken::verify('), 'edit needs the CSRF token');
$check(str_contains($act, "strtolower(trim((string) (\$_SESSION['role']"), 'role compared in lower case');
$check(strpos($act, "SELECT id FROM contacts WHERE id = ? AND assigned_user = ?") < strpos($act, 'if ($noteId > 0)'), 'staff checked for the student before editing');
$check(str_contains($act, 'SELECT id FROM notes WHERE id = ? AND contact_id = ?'), 'the note must belong to the student');
$check(str_contains($act, 'UPDATE notes SET title = ?, content = ? WHERE id = ? AND contact_id = ?'), 'edit changes only title and text');
$check(!preg_match('/UPDATE notes SET[^\'"]*(date|created_by)/', $act), 'date and author are kept');
$check(str_contains($act, "mb_strlen(\$noteText) > 5000") && strpos($act, 'mb_strlen($noteText) > 5000') < strpos($act, 'if ($noteId > 0)'), 'same length limit when editing');
$check(str_contains($act, "INSERT INTO notes (contact_id, title, content, created_by)"), 'adding a note still works');

$check(str_contains($pv, 'data-note-edit=') && str_contains($pv, "htmlspecialchars((string) (\$note['content'] ?? ''), ENT_QUOTES)"), 'Edit button carries the escaped note');
$check(str_contains($pv, 'id="editNoteId" value="0"') && str_contains($pv, "note_id=\${encodeURIComponent(document.getElementById('editNoteId').value)}"), 'form sends the note id');
$check(str_contains($pv, "setNoteForm(0, '', '', 0, '')"), 'Notes button opens an empty form');
$check(str_contains($pv, 'data-note-old'), 'a hidden note type is kept when editing');

echo $failures ? "$failures of $checks checks failed\n" : "OK: $checks checks passed\n";
exit($failures ? 1 : 0);
