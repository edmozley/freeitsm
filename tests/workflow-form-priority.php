<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * #624: a form's "Create a ticket" step taking its priority from an answer - "Priority from the
 * answer to <question>", each answer mapped to a priority (args priority_question, priority_map).
 *
 *   FREEITSM_TEST_DATABASE=<the throwaway database config.php uses> php tests/workflow-form-priority.php
 *
 * Runs the step through WorkflowEngine::runActionList() against ZZ submissions of an existing
 * form, as tests/workflow-form-fanout.php does: a mapped answer gives its priority; an answer not
 * mapped, or left blank, keeps the step's fixed Priority; with no fixed Priority, the default; a
 * mapping to a priority that does not exist falls back to the default rather than failing the
 * request; a step with no mapping behaves exactly as before; and the Workflows canvas hides both
 * settings (forms_only). TRAP: the engine writes through its own connection - no transaction,
 * ZZ rows removed in finally (and the ticket number counters put back).
 *
 * @wiki Forms
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../workflow/includes/engine.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$db = $conn->query('SELECT DATABASE()')->fetchColumn();
if (!$expected || $expected !== $db) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses ({$db}).\n";
    exit(0);
}
require_once __DIR__ . '/../includes/ticket_priorities.php';

$tag = 'ZZ624-' . bin2hex(random_bytes(3));
$runs = []; $subs = [];
$counters = $conn->query("SELECT * FROM ticket_number_counters")->fetchAll(PDO::FETCH_ASSOC);
try {
    $form = $conn->query("SELECT id, title FROM forms ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$form) throw new RuntimeException('This database has no form.');
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $tenant = getDefaultTenantId($conn);
    $prios = array_column(ticketPrioritiesFor($conn, $tenant), 'id');
    if (count($prios) < 3) throw new RuntimeException('Needs three active ticket priorities.');
    $default = ticketPriorityDefaultId($conn, $tenant);
    // Three priorities that are not the default, so each outcome is told apart.
    $others = array_values(array_filter($prios, fn($p) => (int)$p !== (int)$default));
    [$low, $high, $fixed] = [(int)$others[0], (int)$others[1], (int)($others[2] ?? $others[0])];
    $q = 'How urgent is your request?';

    $raise = function (array $args, string $answer) use ($conn, $form, $admin, $tag, $q, &$runs, &$subs): array {
        $conn->prepare("INSERT INTO form_submissions (form_id, submitted_by, approval_status) VALUES (?, ?, 'not_required')")->execute([(int)$form['id'], $admin]);
        $sid = $subs[] = (int)$conn->lastInsertId();
        $payload = ['form' => ['id' => (int)$form['id'], 'name' => 'ZZ'],
                    'submission' => ['id' => $sid, 'email' => 'zz-624@example.invalid', 'fields' => [$q => $answer, 'Other' => 'x']]];
        $act = ['type' => 'create_ticket', 'args' => ['subject' => "$tag " . count($subs), 'from_email' => 'zz-624@example.invalid'] + $args];
        $r = WorkflowEngine::runActionList('ZZ 624 test', 'form.submitted', [$act], $payload);
        if (!empty($r['execution_id'])) $runs[] = (int)$r['execution_id'];
        $tid = (int)($r['steps'][0]['result']['ticket_id'] ?? 0);
        $p = $tid ? (int)$conn->query("SELECT priority_id FROM tickets WHERE id = $tid")->fetchColumn() : 0;
        return [$r['status'] ?? '', $p, $r];
    };
    $map = ['Routine request' => (string)$low, 'Urgent business impact' => (string)$high];
    $mapped = ['priority_question' => $q, 'priority_map' => $map];

    echo "Priority from the answer\n";
    [$st, $p, $r] = $raise($mapped + ['priority_id' => $fixed], 'Urgent business impact');
    check('a mapped answer gives its priority', $st === 'success' && $p === $high, "$st $p vs $high " . json_encode($r['steps'][0]['error'] ?? null));
    [$st, $p] = $raise($mapped + ['priority_id' => $fixed], 'Routine request');
    check('...another answer, its own', $p === $low, "$p vs $low");
    [$st, $p] = $raise($mapped + ['priority_id' => $fixed], 'Standard request');
    check('an answer not mapped keeps the fixed Priority', $p === $fixed, "$p vs $fixed");
    [$st, $p] = $raise($mapped + ['priority_id' => $fixed], '');
    check('...and so does an answer left blank', $p === $fixed, "$p vs $fixed");
    [$st, $p] = $raise($mapped, 'Standard request');
    check('with no fixed Priority, an unmapped answer gives the default', $p === (int)$default, "$p vs $default");
    [$st, $p] = $raise(['priority_question' => $q, 'priority_map' => ['Routine request' => '999999999']], 'Routine request');
    check('a mapping to a priority that does not exist falls back to the default, and the ticket is still raised', $st === 'success' && $p === (int)$default, "$st $p");
    [$st, $p] = $raise(['priority_id' => $fixed], 'Urgent business impact');
    check('a step with no mapping behaves as before: the fixed Priority', $p === $fixed, "$p vs $fixed");

    echo "The settings\n";
    $args = WorkflowEngine::availableActions()['create_ticket']['args'] ?? [];
    check('both are on Create a ticket, form-only (the Workflows canvas has no form to read)', !empty($args['priority_question']['forms_only'])
        && ($args['priority_map']['type'] ?? '') === 'answer_map' && ($args['priority_map']['question_arg'] ?? '') === 'priority_question' && !empty($args['priority_map']['forms_only']));
    $js = (string)file_get_contents(__DIR__ . '/../forms/edit/index.php');
    check('the forms editor lists the form\'s dropdown and radio questions and draws the answer table', strpos($js, "spec.lookup === 'form_choice_question'") !== false
        && strpos($js, "spec.type === 'answer_map'") !== false && strpos($js, 'function faSetMap(') !== false);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $all = array_map('intval', $conn->query("SELECT id FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchAll(PDO::FETCH_COLUMN));
    if ($all) {
        $in = implode(',', $all);
        $tables = $conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                  AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME NOT IN ('tickets', 'form_submissions')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) { try { $conn->exec("DELETE FROM `$tbl` WHERE ticket_id IN ($in)"); } catch (Throwable $x) {} }
        $conn->exec("DELETE FROM tickets WHERE id IN ($in)");
    }
    if ($subs) $conn->exec("DELETE FROM form_submissions WHERE id IN (" . implode(',', $subs) . ")");
    if ($runs) $conn->exec("DELETE FROM workflow_executions WHERE id IN (" . implode(',', $runs) . ")");
    $conn->exec("DELETE FROM ticket_number_counters");
    $ins = null;
    foreach ($counters as $c) {
        $cols = array_keys($c);
        $ins ??= $conn->prepare("INSERT INTO ticket_number_counters (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")");
        $ins->execute(array_values($c));
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn();
    check('cleaned up', $left === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
