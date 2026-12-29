<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Completion checks by change type (GH #652).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/change-completion-checks.php
 *
 * The requester's own test first: both ratings blank, general Impact filled in, complete a
 * Normal change - refused, both ratings named together; rate it - allowed, while the
 * rollback plan's Warn never blocks. Then: one rating is not enough; a type with no rules is
 * unchanged (positive control); creating straight into Completed is refused and leaves
 * nothing; Failed is a Done-stage status too; a change already completed stays editable;
 * the stored rules are cleaned.
 *
 * Writes ZZ-CC changes and the Normal type's rules, and puts both back in `finally`.
 * Control: on the 7.13.0 service checks 1, 4, 6 and 7 fail (nothing refuses).
 *
 * @wiki Change-Completion-Checks
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/changes.php';
require_once __DIR__ . '/../includes/changes/approvals.php';
require_once __DIR__ . '/../includes/changes/completion_checks.php';

$want = getenv('FREEITSM_TEST_DATABASE');
if (!$want || !defined('DB_NAME') || DB_NAME !== $want) {
    fwrite(STDERR, "Refusing to run: set FREEITSM_TEST_DATABASE to this install's database, a throwaway one.\n");
    exit(2);
}
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
$err = function (callable $fn): string {
    try { $fn(); return 'none'; } catch (ServiceError $e) { return ($e->errorCode ?? '') . '|' . $e->getMessage(); }
};

$conn = connectToDatabase();
if (!changeCompletionReady($conn)) { echo "Run Database Verification first (change_types.completion_checks).\n"; exit(1); }
$normal = (int)$conn->query("SELECT id FROM change_types WHERE name = 'Normal'")->fetchColumn();
$standard = (int)$conn->query("SELECT id FROM change_types WHERE name = 'Standard'")->fetchColumn();
if (!$normal || !$standard) { echo "Needs the Normal and Standard change types.\n"; exit(1); }
$a1 = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($a1, null, 'ui', 'en', 'ZZ completion checks');
$savedRules = $conn->query("SELECT completion_checks FROM change_types WHERE id = $normal")->fetchColumn();

echo "\nCompletion checks by change type (GH #652)\n" . str_repeat('=', 70) . "\n";
$made = [];
try {
    $conn->prepare('UPDATE change_types SET completion_checks = ? WHERE id = ?')
         ->execute([json_encode(['risk_ratings' => 'required', 'rollback_plan' => 'warn']), $normal]);

    // The requester's test: ratings blank, general Impact filled in.
    $made[] = $c1 = ChangesService::createChange($conn, $ctx, 1, ['title' => 'ZZ-CC patch the print servers', 'status' => 'Draft',
        'change_type' => 'Normal', 'impact' => 'High', 'risk_evaluation' => '<p>Printing may stop for a few minutes.</p>']);
    $r = $err(fn() => ChangesService::updateChange($conn, $ctx, $c1, ['status' => 'Completed']));
    ok('1. completing a Normal change with no ratings is refused', str_starts_with($r, 'completion_checks|'), $r);
    ok('2. ...naming both ratings together, in one line', str_contains($r, t('change-management.completion.item_risk_ratings')), $r);
    $st = (string)$conn->query("SELECT s.name FROM changes c JOIN change_statuses s ON s.id = c.status_id WHERE c.id = $c1")->fetchColumn();
    ok('3. ...and the change keeps its status (the save rolled back)', $st === 'Draft', $st);
    $row = $conn->query("SELECT * FROM changes WHERE id = $c1")->fetch(PDO::FETCH_ASSOC);
    $m = changeCompletionMissing($conn, $row);
    ok('...general Impact and the risk text never stand in for a rating', in_array('risk_ratings', $m['required'], true) && in_array('rollback_plan', $m['warn'], true), json_encode($m));

    $r = $err(fn() => ChangesService::updateChange($conn, $ctx, $c1, ['status' => 'Completed', 'risk_likelihood' => 3]));
    ok('4. one rating is not enough', str_starts_with($r, 'completion_checks|'), $r);
    $r = $err(fn() => ChangesService::updateChange($conn, $ctx, $c1, ['status' => 'Completed', 'risk_likelihood' => 3, 'risk_impact_score' => 4]));
    ok('5. both ratings in the same save: completed - the Warn on the rollback plan never blocks', $r === 'none', $r);
    ok('...a change already completed can still be edited', $err(fn() => ChangesService::updateChange($conn, $ctx, $c1, ['title' => 'ZZ-CC patch the print servers (done)'])) === 'none');

    // Failed is in the Done stage too.
    $made[] = $c2 = ChangesService::createChange($conn, $ctx, 1, ['title' => 'ZZ-CC failed one', 'status' => 'Draft', 'change_type' => 'Normal']);
    $r = $err(fn() => ChangesService::updateChange($conn, $ctx, $c2, ['status' => 'Failed']));
    ok('6. Failed is checked like Completed', str_starts_with($r, 'completion_checks|'), $r);

    // Straight into Completed (REST can): refused, and nothing is left behind.
    $before = (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title = 'ZZ-CC straight in'")->fetchColumn();
    $r = $err(function () use ($conn, $ctx, &$made) {
        $made[] = ChangesService::createChange($conn, $ctx, 1, ['title' => 'ZZ-CC straight in', 'status' => 'Completed', 'change_type' => 'Normal']);
    });
    $after = (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title = 'ZZ-CC straight in'")->fetchColumn();
    ok('7. created straight into Completed without ratings: refused, and no change is left', str_starts_with($r, 'completion_checks|') && $after === $before, "$r / rows $after");

    // A type with no rules: exactly as before.
    $made[] = $c3 = ChangesService::createChange($conn, $ctx, 1, ['title' => 'ZZ-CC standard', 'status' => 'Draft', 'change_type' => 'Standard']);
    ok('8. POSITIVE CONTROL: a type with no rules completes as it always did',
        $err(fn() => ChangesService::updateChange($conn, $ctx, $c3, ['status' => 'Completed'])) === 'none');

    // The stored rules are cleaned: unknown items and levels dropped, Off left out.
    $clean = changeCompletionClean(['risk_ratings' => 'required', 'test_plan' => 'off', 'nonsense' => 'required', 'pir' => 'maybe', 'checklist' => 'warn']);
    ok('9. rules are cleaned to known items and levels', $clean === ['risk_ratings' => 'required', 'checklist' => 'warn'], json_encode($clean));
    ok('...and no rules at all means every check is Off', changeCompletionRules($conn, $standard) === [] && changeCompletionClean(null) === []);
} finally {
    $conn->prepare('UPDATE change_types SET completion_checks = ? WHERE id = ?')->execute([$savedRules === false ? null : $savedRules, $normal]);
    foreach (array_filter($made) as $id) {
        foreach (['change_audit', 'change_text_revisions', 'change_approvals', 'change_tickets'] as $t) {
            try { $conn->prepare("DELETE FROM $t WHERE change_id = ?")->execute([$id]); } catch (Throwable $e) { /* table may not exist */ }
        }
        $conn->prepare('DELETE FROM changes WHERE id = ?')->execute([$id]);
    }
}
$left = (int)$conn->query("SELECT COUNT(*) FROM changes WHERE title LIKE 'ZZ-CC%'")->fetchColumn();
ok('nothing left behind', $left === 0, "$left ZZ-CC changes");

echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
