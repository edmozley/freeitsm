<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Report Packs: the SLA compliance block (Enterprise readiness roadmap item 6, rpTicketsSla()).
 * Tickets with outcomes known in advance - met, response breached, resolution breached, no
 * target - on a 24/7 calendar, so the percentages can be checked to the ticket. Grouped by
 * priority, team and month, with the total row; a ticket closed outside the range is left out.
 * Everything runs inside a transaction that is ALWAYS rolled back.
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-pack-sla.php
 */

$root = dirname(__DIR__);
require $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/report_packs/design.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}

echo "\nReport Packs: SLA compliance\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at.\n");
if (!moduleIsEnabled($conn, 'sla')) { echo "  SKIP  SLA is switched off on this install\n"; exit(0); }
require_once $root . '/includes/report_packs/blocks_tickets.php';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tag = 'ZZSLA' . bin2hex(random_bytes(2));
$conn->beginTransaction();
try {
    $tenant = (int)getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('sla_enforce_from', '2000-01-01 00:00:00') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
    $conn->prepare("INSERT INTO sla_calendars (name, timezone, is_active) VALUES (?, 'UTC', 1)")->execute(["$tag 24x7"]);
    $cal = (int)$conn->lastInsertId();
    $h = $conn->prepare("INSERT INTO sla_calendar_hours (calendar_id, weekday, start_time, end_time) VALUES (?, ?, '00:00:00', '23:59:59')");
    for ($wd = 1; $wd <= 7; $wd++) $h->execute([$cal, $wd]);
    $conn->prepare("INSERT INTO ticket_priorities (name, colour, sla_response_minutes, sla_resolution_minutes, sla_calendar_id, display_order, is_active) VALUES (?, '#dc2626', 60, 240, ?, 1, 1)")->execute(["$tag P1", $cal]);
    $p1 = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO ticket_priorities (name, display_order, is_active) VALUES (?, 2, 1)")->execute(["$tag Low"]);
    $pNone = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO teams (name) VALUES (?)")->execute(["$tag Desk"]);
    $team = (int)$conn->lastInsertId();
    $closedStatus = (string)$conn->query("SELECT name FROM ticket_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $workStatus = (string)$conn->query("SELECT name FROM ticket_statuses WHERE is_closed = 0 AND is_default = 0 AND pauses_sla = 0 ORDER BY id LIMIT 1")->fetchColumn();

    // A ticket created at $c, first responded to $resp minutes later, closed $close minutes after creation.
    $base = new DateTimeImmutable('2026-06-10 08:00:00', new DateTimeZone('UTC'));
    $mk = function (int $priority, ?int $resp, int $close, int $dayOffset = 0) use ($conn, $tenant, $team, $tag, $base, $closedStatus, $workStatus) {
        static $n = 0; $n++;
        $c = $base->modify("+$dayOffset day");
        $closedAt = $c->modify("+$close minutes")->format('Y-m-d H:i:s');
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, priority_id, assigned_team_id, created_datetime, closed_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?)")->execute(["$tag-$n", "$tag ticket $n", $tenant, $priority, $team, $c->format('Y-m-d H:i:s'), $closedAt]);
        $id = (int)$conn->lastInsertId();
        $a = $conn->prepare("INSERT INTO ticket_audit (ticket_id, field_name, old_value, new_value, created_datetime) VALUES (?, 'Status', NULL, ?, ?)");
        if ($resp !== null) $a->execute([$id, $workStatus, $c->modify("+$resp minutes")->format('Y-m-d H:i:s')]);
        $a->execute([$id, $closedStatus, $closedAt]);
        return $id;
    };
    $mk($p1, 30, 120);            // met both
    $mk($p1, 30, 200);            // met both
    $mk($p1, 90, 200);            // response breached, resolution met
    $mk($p1, 30, 300, 31);        // resolution breached - closed in July
    $mk($pNone, 10, 20);          // no target
    $mk($p1, 30, 120, 60);        // closed outside the range - left out

    $range = ['from_utc' => '2026-06-01 00:00:00', 'to_utc' => '2026-08-01 00:00:00', 'from_date' => '2026-06-01', 'to_date' => '2026-07-31'];
    $byP = rpTicketsSla($conn, $admin, ['by' => 'priority'], $range, 'active');
    $row = function (array $res, string $label) {
        foreach ($res['rows'] as $r) { $g = is_array($r['group']) ? $r['group']['pill'] : $r['group']; if ($g === $label) return $r; }
        return null;
    };
    $p1row = $row($byP, "$tag P1");
    ok('a table block', $byP['kind'] === 'table' && count($byP['columns']) === 5);
    ok('the priority with targets: 4 tickets closed in the range', ($p1row['tickets'] ?? '') === '4', $p1row);
    ok('response met 3 of 4 (75%)', ($p1row['response'] ?? '') === '75% (3 of 4)', $p1row['response'] ?? null);
    ok('resolution met 3 of 4 (75%)', ($p1row['resolution'] ?? '') === '75% (3 of 4)', $p1row['resolution'] ?? null);
    ok('...in the priority\'s own colour', is_array($p1row['group'] ?? null));
    $none = $row($byP, "$tag Low");
    ok('a priority without targets counts under No target, with no percentage', ($none['none'] ?? '') === '1' && ($none['response'] ?? '') === '-', $none);
    $all = $row($byP, 'All');
    ok('a total row', $all !== null);

    $byM = rpTicketsSla($conn, $admin, ['by' => 'month'], $range, 'active');
    $jun = $row($byM, 'Jun 2026'); $jul = $row($byM, 'Jul 2026');
    ok('by month: June has 4 of our tickets, July 1', $jun !== null && $jul !== null && ($jul['resolution'] ?? '') === '0% (0 of 1)', [$jun, $jul]);
    ok('...in date order', array_search('Jun 2026', array_column($byM['rows'], 'group')) < array_search('Jul 2026', array_column($byM['rows'], 'group')));
    $byT = rpTicketsSla($conn, $admin, ['by' => 'team'], $range, 'active');
    ok('by team', ($row($byT, "$tag Desk")['tickets'] ?? '') === '5');
    $empty = rpTicketsSla($conn, $admin, ['by' => 'priority'], ['from_utc' => '1999-01-01 00:00:00', 'to_utc' => '1999-02-01 00:00:00', 'from_date' => '1999-01-01', 'to_date' => '1999-01-31'], 'active');
    ok('no tickets: no rows, and the empty message', !$empty['rows'] && $empty['empty'] !== '');
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
