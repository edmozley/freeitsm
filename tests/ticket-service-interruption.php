<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #653: service interruptions on a ticket.
 *
 *   php tests/ticket-service-interruption.php
 *       files only (in CI): the wiring and the rules a later edit could undo
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/ticket-service-interruption.php   (run in the TEST install)
 *       also the service against the database: the order rules, a reason for a correction,
 *       the history (first entry included), overlaps counted once, the SLA policy
 *
 * The database part borrows one ticket of the test install, sets its type's switch on for the
 * run, and removes every interval, history row and audit line it made in `finally`.
 *
 * Control: on the 7.15.0 files every check fails (none of it exists).
 *
 * @wiki Service-Restoration-Times-Developer-Guide
 */
chdir(__DIR__ . '/..');
$read = function (string $p): string { return is_file($p) ? str_replace("\r\n", "\n", (string)file_get_contents($p)) : ''; };
$pass = 0; $fail = 0;
/** Prints one ok or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}
echo "\nTicket service interruption (GH #653)\n" . str_repeat('=', 60) . "\n";

$svc    = $read('includes/services/ticket_service_interruption.php');
$js     = $read('assets/js/ticket-service-interruption.js');
$inbox  = $read('assets/js/inbox.js');
$page   = $read('tickets/index.php');
$sla    = $read('includes/sla.php');
$schema = $read('includes/db_verify_schema.php');
$sql    = $read('database/freeitsm.sql');
$save   = $read('api/tickets/save_service_interruption.php');
$todo   = $read('assets/js/ticket-work-todo.js');
$lang   = require 'lang/en/tickets.php';

ok('1. the tables and the type switch are in the schema files',
    strpos($schema, "'ticket_service_intervals' => [") !== false && strpos($schema, "'ticket_service_interval_history' => [") !== false
    && strpos($schema, "'records_service_interruption' => 'TINYINT(1) NOT NULL DEFAULT 0'") !== false
    && strpos($sql, 'CREATE TABLE IF NOT EXISTS `ticket_service_intervals`') !== false);
ok('2. each milestone keeps its own who, when, zone and note',
    (bool)preg_match_all("/'(impact_started|restored|technical_done)_(by|recorded|tz|note)'/", $schema, $m) && count($m[0]) === 12);
ok('3. the script and styles are on the Tickets page, and displayEmail() loads it',
    preg_match('#ticket-service-interruption\.js\?v=\d+#', $page) === 1 && preg_match('#ticket-service-interruption\.css\?v=\d+#', $page) === 1
    && strpos($inbox, 'window.TicketServiceInterruption?.load(email);') !== false
    && strpos($inbox, '<div id="serviceInterruptionContainer"></div>') !== false);
ok('4. the save endpoint refuses a GET and needs write access',
    strpos($save, 'csrfRequireWriteMethod();') !== false && strpos($save, "requireModuleWriteJson('tickets');") !== false);
ok('5. the total merges overlaps (never first start to last restore)',
    strpos($svc, 'if ($rg[0] <= $cur[1]) { $cur[1] = max($cur[1], $rg[1]); continue; }') !== false);
ok('6. a correction of a recorded value needs a reason',
    strpos($svc, "if (\$oldUtc !== null && \$oldUtc !== \$newUtc && \$reason === '')") !== false);
ok('7. the SLA policy is opt-in and read from its own setting',
    strpos($sla, "(\$settings['sla_stop_at_restoration'] ?? '0') === '1'") !== false && strpos($sla, "'sla_stop_at_restoration',") !== false);
ok('8. the Work tab\'s Service line reads the latest interruption', strpos($todo, 'const last = si && si.latest;') !== false);
$si = $lang['service_interruption'] ?? [];
$missing = [];
foreach (['title', 'interval', 'impact_started', 'restored', 'technical_done', 'not_recorded', 'total', 'total_one', 'incomplete', 'record', 'edit', 'add', 'save', 'cancel', 'clear', 'now', 'history', 'reason_label'] as $k) if (!isset($si[$k])) $missing[] = $k;
foreach (['reason_required', 'restored_before_start', 'technical_before_start', 'in_future', 'missing_time', 'not_enabled'] as $k) if (!isset($si['errors'][$k])) $missing[] = "errors.$k";
ok('9. every label exists', !$missing, implode(', ', $missing));
ok('10. recording a time changes nothing else (no status, close or notice in the service)',
    $svc !== '' && strpos($svc, 'updateTicket(') === false && strpos($svc, 'wf_emit(') === false && strpos($svc, 'status_id') === false);

// ---------------------------------------------------------------- the database part
$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected) {
    require_once 'config.php';
    require_once 'includes/functions.php';
    require_once 'includes/services/ticket_service_interruption.php';
    require_once 'includes/sla.php';
    $conn = connectToDatabase();
    if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes rows.\n");
    if (!TicketServiceInterruption::ready($conn) || !TicketServiceInterruption::typeFlagReady($conn)) exit("Run Database Verification on the test install first.\n");

    $tk = $conn->query("SELECT id, ticket_type_id, created_datetime FROM tickets WHERE ticket_type_id IS NOT NULL AND deleted_datetime IS NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $actor = (int)$conn->query("SELECT id FROM analysts ORDER BY id LIMIT 1")->fetchColumn();
    if (!$tk || !$actor) exit("The test install needs a ticket with a type and an analyst.\n");
    $tid = (int)$tk['id']; $typeId = (int)$tk['ticket_type_id'];
    $oldFlag = (int)$conn->query("SELECT records_service_interruption FROM ticket_types WHERE id = $typeId")->fetchColumn();
    $auditBefore = (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM ticket_audit")->fetchColumn();
    $had = (int)$conn->query("SELECT COUNT(*) FROM ticket_service_intervals WHERE ticket_id = $tid")->fetchColumn();
    if ($had) exit("Ticket $tid already holds service intervals - pick another test install.\n");
    $ctx = new ActorContext($actor, null, 'system');
    $code = function (callable $f) { try { $f(); return 'none'; } catch (ServiceError $e) { return $e->errorCode; } };
    $iso = fn(string $rel) => gmdate('Y-m-d\TH:i:00\Z', strtotime($rel));
    echo "\n  (database: ticket $tid)\n";
    try {
        $conn->exec("UPDATE ticket_types SET records_service_interruption = 0 WHERE id = $typeId");
        ok('11. a type that does not record it is refused',
            $code(fn() => TicketServiceInterruption::record($conn, $ctx, $tid, null, 'impact_started', $iso('-3 hours'), 'Europe/London', '', '')) === 'not_enabled');
        $conn->exec("UPDATE ticket_types SET records_service_interruption = 1 WHERE id = $typeId");

        // 08:42 -> 09:18 is the first interruption (here: -3h to -2h24), 10:00 -> 10:09 the second.
        $a = TicketServiceInterruption::record($conn, $ctx, $tid, null, 'impact_started', $iso('-3 hours'), 'Europe/London', 'first failed job in the queue log', '');
        $iv1 = $a['intervals'][0]['id'] ?? 0;
        ok('12. the first milestone creates interruption 1 and stamps who and when',
            $iv1 && $a['intervals'][0]['seq'] === 1 && $a['intervals'][0]['milestones']['impact_started']['by_name'] !== null
            && $a['intervals'][0]['milestones']['impact_started']['tz'] === 'Europe/London');
        ok('13. restored before the start is refused',
            $code(fn() => TicketServiceInterruption::record($conn, $ctx, $tid, $iv1, 'restored', $iso('-4 hours'), 'UTC', '', '')) === 'restored_before_start');
        ok('14. a time in the future is refused',
            $code(fn() => TicketServiceInterruption::record($conn, $ctx, $tid, $iv1, 'restored', $iso('+1 hour'), 'UTC', '', '')) === 'in_future');
        $b = TicketServiceInterruption::record($conn, $ctx, $tid, $iv1, 'restored', $iso('-144 minutes'), 'UTC', '', '');
        ok('15. one interruption of 36 minutes', ($b['summary']['impact_minutes'] ?? null) === 36 && $b['summary']['incomplete'] === false, $b['summary']);
        ok('16. correcting a recorded time without a reason is refused',
            $code(fn() => TicketServiceInterruption::record($conn, $ctx, $tid, $iv1, 'restored', $iso('-145 minutes'), 'UTC', '', '')) === 'reason_required');
        $c = TicketServiceInterruption::record($conn, $ctx, $tid, $iv1, 'restored', $iso('-145 minutes'), 'UTC', '', 'queue log showed the first job at 09:17');
        $hist = array_values(array_filter($c['history'], fn($h) => $h['milestone'] === 'restored'));
        ok('17. the history keeps the first entry and the correction with its reason',
            count($hist) === 2 && $hist[0]['old_utc'] === null && $hist[1]['old_utc'] !== null && $hist[1]['reason'] !== null, $hist);
        // A second interruption: 10:00 -> still open - incomplete.
        $d = TicketServiceInterruption::record($conn, $ctx, $tid, null, 'impact_started', $iso('-102 minutes'), 'UTC', '', '');
        $iv2 = end($d['intervals'])['id'];
        ok('18. a second interruption still open makes the total incomplete',
            $d['summary']['count'] === 2 && $d['summary']['incomplete'] === true && $d['summary']['impact_minutes'] === 35, $d['summary']);
        $e = TicketServiceInterruption::record($conn, $ctx, $tid, $iv2, 'restored', $iso('-93 minutes'), 'UTC', '', '');
        ok('19. 35 + 9 minutes across 2 interruptions, complete', $e['summary']['impact_minutes'] === 44 && $e['summary']['incomplete'] === false, $e['summary']);
        ok('20. technical work done before the start is refused',
            $code(fn() => TicketServiceInterruption::record($conn, $ctx, $tid, $iv2, 'technical_done', $iso('-200 minutes'), 'UTC', '', '')) === 'technical_before_start');
        $sum = TicketServiceInterruption::summarise([
            ['id' => 1, 'seq' => 1, 'milestones' => ['impact_started' => ['utc' => '2026-12-30 08:42:00'], 'restored' => ['utc' => '2026-12-30 09:18:00'], 'technical_done' => ['utc' => null]]],
            ['id' => 2, 'seq' => 2, 'milestones' => ['impact_started' => ['utc' => '2026-12-30 09:00:00'], 'restored' => ['utc' => '2026-12-30 09:30:00'], 'technical_done' => ['utc' => null]]],
        ]);
        ok('21. overlapping minutes are counted once (08:42-09:18 and 09:00-09:30 = 48 min)', $sum['impact_minutes'] === 48, $sum);
        $audit = (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE id > $auditBefore AND ticket_id = $tid AND field_name = 'Service interruption'")->fetchColumn();
        ok('22. every save wrote one audit line', $audit === 5, $audit);
        $first = sla_first_restored($conn, $tid);
        ok('23. the SLA reads the FIRST restoration', $first !== null && substr($first, 0, 16) === gmdate('Y-m-d H:i', strtotime('-145 minutes')), $first);
        $created = new DateTimeImmutable('2026-12-30 08:49:00', new DateTimeZone('UTC'));
        $timeline = [['start' => $created, 'status' => 'Open', 'pauses' => false]];
        $cal = ['timezone' => 'UTC', 'hours' => null, 'holidays' => [], 'is_24x7' => true, 'business_hours' => []];
        $off = @sla_compute_resolution(['closed_datetime' => null], ['sla_resolution_minutes' => 60], $cal, $timeline);
        $on  = @sla_compute_resolution(['closed_datetime' => null], ['sla_resolution_minutes' => 60], $cal, $timeline, '2026-12-30 09:18:00');
        ok('24. policy off: the clock runs; policy on: it stops at restored', $off['achieved_at'] === null && $on['achieved_at'] === '2026-12-30 09:18:00' && $on['stopped_by'] === 'restored', [$off['achieved_at'], $on['achieved_at'] ?? null]);
    } finally {
        $conn->exec("DELETE FROM ticket_service_interval_history WHERE ticket_id = $tid");
        $conn->exec("DELETE FROM ticket_service_intervals WHERE ticket_id = $tid");
        $conn->exec("DELETE FROM ticket_audit WHERE id > $auditBefore AND ticket_id = $tid AND field_name = 'Service interruption'");
        $conn->exec("UPDATE ticket_types SET records_service_interruption = $oldFlag WHERE id = $typeId");
        $left = (int)$conn->query("SELECT COUNT(*) FROM ticket_service_intervals WHERE ticket_id = $tid")->fetchColumn();
        ok('cleanup: nothing left behind', $left === 0, $left);
    }
}

echo str_repeat('-', 60) . "\n" . ($fail ? 'FAILED' : 'PASSED') . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
