<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A resolved problem and its linked tickets (GH #513).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/problem-resolved-tickets.php
 *
 * Through the real ProblemsService / TicketsService, inside a transaction that is
 * rolled back. Pins:
 *   - moving a problem into a closed status tells each assignee of an open linked
 *     ticket ONCE (problem.resolved, about the problem), not once per ticket, and
 *     never the person who resolved it;
 *   - each OPEN linked ticket gets a history line; a closed one does not;
 *   - another save that does not change the status tells nobody again;
 *   - closeLinkedTickets(): refused while the problem is open and for a status
 *     that does not close; closes only tickets still open AND linked (ids from the
 *     browser are a wish list); adds the internal note; a ticket its closing rules
 *     refuse (priority mandatory, block mode) stays open and is reported with why;
 *   - the REST API cannot pass send_close_email (it is stripped).
 *
 * @wiki Problem-Management-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/problems.php';
require_once __DIR__ . '/../includes/services/tickets.php';
require_once __DIR__ . '/../includes/services/notifications.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nProblems: telling and closing the linked tickets (GH #513)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes problems and tickets (and rolls them back).\n");
}

$restSrc = file_get_contents(__DIR__ . '/../api/v1/resources/tickets.php');
ok('the REST API strips send_close_email before updateTicket()', (bool)preg_match("/unset\\(\\\$body\\['send_close_email'\\]\\);\\s*(\\/\\/[^\\n]*\\n\\s*)*try \\{\\s*TicketsService::updateTicket/", $restSrc)
    || (str_contains($restSrc, "unset(\$body['send_close_email'])") && strpos($restSrc, "unset(\$body['send_close_email'])") < strpos($restSrc, 'TicketsService::updateTicket($conn, ActorContext::fromApiKey($apiKey), (int)$params[0], $body')));

$one = fn(string $sql) => $conn->query($sql)->fetchColumn();
$analysts = $conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
if (count($analysts) < 3) { echo "  SKIP  needs three active analysts\n"; exit(0); }
[$resolver, $alice, $bob] = array_map('intval', $analysts);
$probOpen   = (int)$one("SELECT id FROM problem_statuses WHERE is_closed = 0 ORDER BY display_order LIMIT 1");
$probClosed = (int)$one("SELECT id FROM problem_statuses WHERE is_closed = 1 ORDER BY display_order LIMIT 1");
$tOpen      = (int)$one("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY display_order LIMIT 1");
$tClosed    = (int)$one("SELECT id FROM ticket_statuses WHERE is_closed = 1 ORDER BY display_order LIMIT 1");
if (!$probOpen || !$probClosed || !$tOpen || !$tClosed) { echo "  SKIP  needs open and closed statuses for problems and tickets\n"; exit(0); }

$ctx = new ActorContext($resolver, null, 'ui', 'en', 'ZZ Resolver');
$conn->beginTransaction();
try {
    $pid = ProblemsService::createProblem($conn, $ctx, (int)getDefaultTenantId($conn),
        ['title' => 'ZZ513 VPN drops at night', 'status_id' => $probOpen, 'root_cause' => 'ZZ513 a firmware fault']);
    $ticket = function (int $assignee, int $status) use ($conn): int {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, assigned_analyst_id, owner_id, created_datetime)
                        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute(['ZZ513-' . bin2hex(random_bytes(3)), 'ZZ513 VPN dropped', $status, $assignee, $assignee]);
        return (int)$conn->lastInsertId();
    };
    $a1 = $ticket($alice, $tOpen); $a2 = $ticket($alice, $tOpen); $b1 = $ticket($bob, $tOpen);
    $done = $ticket($bob, $tClosed);                 // already closed
    $mine = $ticket($resolver, $tOpen);              // the resolver's own ticket
    $stray = $ticket($alice, $tOpen);                // NOT linked to the problem
    foreach ([$a1, $a2, $b1, $done, $mine] as $t) {
        $conn->prepare("INSERT INTO problem_tickets (problem_id, ticket_id) VALUES (?, ?)")->execute([$pid, $t]);
    }
    $bells = function (int $analyst) use ($conn, $pid): array {
        $s = $conn->prepare("SELECT event_type, event_count FROM notifications WHERE analyst_id = ? AND entity_type = 'problem' AND entity_id = ?");
        $s->execute([$analyst, $pid]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $historyLines = function (int $tid) use ($conn): int {
        $s = $conn->prepare("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = ? AND field_name = 'Problem' AND new_value LIKE '% resolved'");
        $s->execute([$tid]);
        return (int)$s->fetchColumn();
    };

    ok('open problem: the Close dialog is refused', (function () use ($conn, $ctx, $pid, $a1, $tClosed) {
        try { ProblemsService::closeLinkedTickets($conn, $ctx, $pid, [$a1], $tClosed, '', false); return false; }
        catch (ServiceError $e) { return true; }
    })());

    ProblemsService::updateProblem($conn, $ctx, $pid, ['status_id' => $probClosed]);
    $ab = $bells($alice);
    ok('Alice, with two open linked tickets, is told once', count($ab) === 1 && $ab[0]['event_type'] === 'problem.resolved', json_encode($ab));
    ok('Bob is told once', count($bells($bob)) === 1);
    ok('the person who resolved it is not told about their own ticket', count($bells($resolver)) === 0);
    ok('each open linked ticket has a history line', $historyLines($a1) === 1 && $historyLines($a2) === 1 && $historyLines($b1) === 1 && $historyLines($mine) === 1);
    ok('the closed linked ticket has none', $historyLines($done) === 0);
    ok('a ticket not linked has none', $historyLines($stray) === 0);

    ProblemsService::updateProblem($conn, $ctx, $pid, ['title' => 'ZZ513 VPN drops at night (fixed)']);
    ok('another save without a status change tells nobody again', $historyLines($a1) === 1 && (int)$bells($alice)[0]['event_count'] === 1);

    ok('a status that does not close is refused', (function () use ($conn, $ctx, $pid, $a1, $tOpen) {
        try { ProblemsService::closeLinkedTickets($conn, $ctx, $pid, [$a1], $tOpen, '', false); return false; }
        catch (ServiceError $e) { return true; }
    })());

    // A rule that blocks closing without a priority: b1 has none, so it must stay open.
    $setting = function (string $k, string $v) use ($conn) {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    };
    $prio = (int)$one("SELECT id FROM ticket_priorities ORDER BY id LIMIT 1");
    $blocking = false;
    if ($prio) {
        $setting('ticket_mandatory_fields', 'priority'); $setting('ticket_mandatory_mode', 'block');
        $conn->prepare("UPDATE tickets SET priority_id = ? WHERE id IN (?, ?, ?)")->execute([$prio, $a1, $a2, $mine]);
        $conn->prepare("UPDATE tickets SET priority_id = NULL WHERE id = ?")->execute([$b1]);
        $blocking = true;
    }

    $note = "Problem ZZ513 was resolved\nRoot cause: ZZ513 a firmware fault";
    $out = ProblemsService::closeLinkedTickets($conn, $ctx, $pid, [$a1, $a2, $b1, $done, $stray, 999999999], $tClosed, $note, false);
    $statusOf = fn(int $t) => (int)$one("SELECT status_id FROM tickets WHERE id = $t");
    ok('the two ticked open tickets close', in_array($a1, $out['closed'], true) && in_array($a2, $out['closed'], true) && $statusOf($a1) === $tClosed, json_encode($out));
    ok('a ticket not linked is not touched', !in_array($stray, $out['closed'], true) && $statusOf($stray) === $tOpen);
    ok('the closed one and an unknown id are ignored, not errors', !array_filter($out['failed'], fn($f) => in_array($f['id'], [$done, 999999999, $stray], true)));
    if ($blocking) {
        $bFail = array_values(array_filter($out['failed'], fn($f) => $f['id'] === $b1));
        ok('a ticket its closing rules refuse stays open', $statusOf($b1) === $tOpen);
        ok('...and is reported with the reason', count($bFail) === 1 && $bFail[0]['error'] !== '', json_encode($out['failed']));
    } else {
        echo "  SKIP  no ticket priorities here - the closing-rules case was not run\n";
    }
    $noteRow = $conn->prepare("SELECT is_internal, note_text FROM ticket_notes WHERE ticket_id = ? ORDER BY id DESC LIMIT 1");
    try { $noteRow->execute([$a1]); $n = $noteRow->fetch(PDO::FETCH_ASSOC); }
    catch (PDOException $e) { $n = null; }
    ok('each closed ticket gets the internal note', $n && (int)$n['is_internal'] === 1 && str_contains((string)$n['note_text'], 'ZZ513 a firmware fault'), json_encode($n));
    ok('a refused ticket gets no stray note', !$blocking || (int)$one("SELECT COUNT(*) FROM ticket_notes WHERE ticket_id = $b1") === 0);
    ok('the problem\'s history says how many were closed', (int)$one("SELECT COUNT(*) FROM problem_audit WHERE problem_id = $pid AND field_name = 'Linked tickets closed'") === 1);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
