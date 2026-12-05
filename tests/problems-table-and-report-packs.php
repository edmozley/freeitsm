<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Problems: the table view and the Report Packs blocks (GH #514).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/problems-table-and-report-packs.php
 *
 * Part 1 - the Report Packs blocks, over problems seeded in March 2001 (so no real
 * problem is opened or closed in the period) inside one transaction that is always
 * rolled back. "Now" figures are checked as the difference from before the seed,
 * so the install's own open problems do not matter:
 *   - summary: open, opened / closed in the period, known errors, oldest;
 *   - open problems by status count the open ones only;
 *   - known errors list the open ones with their workaround;
 *   - the problem list by opened and by closed;
 *   - most tickets counts the links made in the period, with the total beside it;
 *   - no root cause: open, older than the days set, no root cause;
 *   - another company's problem is left out (multi-company installs).
 * Part 2 - the table's endpoints as a signed-in analyst, over one ZZ problem that
 * is deleted at the end: the list carries the table's columns; update_field
 * changes the priority and the assignee and refuses status.
 *
 * @wiki Problem-Management-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/report_packs/design.php';
require_once __DIR__ . '/../includes/services/problems.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes problems (rolled back or removed).\n");
}
$admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$openSt = (int)$conn->query("SELECT id FROM problem_statuses WHERE is_active = 1 AND is_closed = 0 ORDER BY display_order LIMIT 1")->fetchColumn();
$doneSt = (int)$conn->query("SELECT id FROM problem_statuses WHERE is_active = 1 AND is_closed = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
$prios  = array_map('intval', $conn->query("SELECT id FROM problem_priorities WHERE is_active = 1 ORDER BY display_order LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
$tickets = array_map('intval', $conn->query("SELECT id FROM tickets ORDER BY id LIMIT 5")->fetchAll(PDO::FETCH_COLUMN));
if (!$admin || !$openSt || !$doneSt || count($prios) < 2 || count($tickets) < 5) {
    exit("Needs an administrator, an open and a closed problem status, two priorities and five tickets.\n");
}
$tenant = getActiveTenantId($conn, $admin);
$other = isMultiTenant($conn) ? (int)$conn->query("SELECT id FROM tenants WHERE id <> " . (int)$tenant . " ORDER BY id LIMIT 1")->fetchColumn() : 0;

echo "\nProblems: table view and Report Packs (GH #514)\n" . str_repeat('=', 72) . "\n";
$criteria = ['range' => ['preset' => 'custom', 'from' => '2001-03-01', 'to' => '2001-03-31'], 'tenant' => 'active'];
$run = fn(string $h, array $o = []) => rpBlockData($conn, $admin, $h, $o, $criteria);
$tile = fn(array $d, string $labelKey) => (string)(array_values(array_filter($d['tiles'], fn($t) => $t['label'] === t('reporting.packs.problems.' . $labelKey)))[0]['value'] ?? '?');
$num = fn(string $v) => (int)str_replace(',', '', $v);
$refs = fn(array $d) => array_column($d['rows'], 'ref');

$before = $run('problems.kpis');
$chartSum = fn(array $d) => array_sum($d['series'][0]['values'] ?? []);
$beforeStatus = $chartSum($run('problems.breakdown', ['by' => 'status']));

$conn->beginTransaction();
try {
    $mk = function (string $num, string $created, ?string $closed, int $known, ?string $workaround, ?string $root, ?int $tid = null) use ($conn, $openSt, $doneSt, $prios, $tenant): int {
        $conn->prepare("INSERT INTO problems (tenant_id, problem_number, title, status_id, priority_id, is_known_error, workaround, root_cause, created_datetime, updated_datetime, closed_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
             ->execute([$tid ?? $tenant, $num, "ZZ514 $num", $closed ? $doneSt : $openSt, $prios[0], $known, $workaround, $root, $created, $created, $closed]);
        return (int)$conn->lastInsertId();
    };
    $a = $mk('ZZ514-A', '2001-03-05 09:00:00', null, 1, 'Restart the print spooler', null);
    $b = $mk('ZZ514-B', '2001-03-10 09:00:00', '2001-03-20 09:00:00', 1, 'Old workaround', 'A bad driver');
    $c = $mk('ZZ514-C', '2000-12-01 09:00:00', null, 0, null, 'Known cause');
    if ($other) $mk('ZZ514-D', '2001-03-06 09:00:00', null, 1, 'Elsewhere', null, $other);
    $link = fn(int $p, int $t, string $when) => $conn->prepare("INSERT INTO problem_tickets (problem_id, ticket_id, created_datetime) VALUES (?, ?, ?)")->execute([$p, $t, $when]);
    $link($a, $tickets[0], '2001-03-06 10:00:00'); $link($a, $tickets[1], '2001-03-07 10:00:00'); $link($a, $tickets[2], '2001-03-08 10:00:00');
    $link($c, $tickets[3], '2001-03-09 10:00:00'); $link($c, $tickets[4], '2000-12-02 10:00:00');

    $k = $run('problems.kpis');
    ok('summary: two more open problems now', $num($tile($k, 'open')) - $num($tile($before, 'open')) === 2, $tile($before, 'open') . ' -> ' . $tile($k, 'open'));
    ok('...two opened and one closed in the period', $tile($k, 'opened') === '2' && $tile($k, 'closed') === '1', $tile($k, 'opened') . '/' . $tile($k, 'closed'));
    ok('...one more open known error', $num($tile($k, 'known_errors')) - $num($tile($before, 'known_errors')) === 1);
    ok('...and the oldest open problem is at least as old as ZZ514-C', $num($tile($k, 'oldest')) >= (int)floor((time() - strtotime('2000-12-01 09:00:00 UTC')) / 86400));

    $st = $run('problems.breakdown', ['by' => 'status']);
    $total = $chartSum($st);
    ok('open problems by status: the two open ones are added, the closed one is not', $total - $beforeStatus === 2, "$beforeStatus -> $total " . json_encode(array_keys($st)));

    $ke = $run('problems.known_errors');
    $row = array_values(array_filter($ke['rows'], fn($r) => $r['ref'] === 'ZZ514-A'))[0] ?? null;
    ok('known errors: the open one, with its workaround', $row && $row['workaround'] === 'Restart the print spooler', json_encode($row));
    ok('...not the closed one, nor another company\'s', !in_array('ZZ514-B', $refs($ke), true) && !in_array('ZZ514-D', $refs($ke), true));

    $l = $run('problems.list', ['basis' => 'opened']);
    ok('problem list, opened in the period: A then B', $refs($l) === ['ZZ514-A', 'ZZ514-B'], json_encode($refs($l)));
    $l = $run('problems.list', ['basis' => 'closed']);
    ok('...closed in the period: B', $refs($l) === ['ZZ514-B'], json_encode($refs($l)));

    $tt = $run('problems.top_tickets');
    ok('most tickets: A first, with 3 in the period', ($tt['rows'][0]['ref'] ?? '') === 'ZZ514-A' && ($tt['rows'][0]['in_period'] ?? '') === '3', json_encode($tt['rows'][0] ?? null));
    $cRow = array_values(array_filter($tt['rows'], fn($r) => $r['ref'] === 'ZZ514-C'))[0] ?? null;
    ok('...C has 1 in the period of 2 in all', $cRow && $cRow['in_period'] === '1' && $cRow['total'] === '2', json_encode($cRow));

    $nr = $run('problems.no_root_cause', ['days' => 30]);
    ok('no root cause: A (open, old, none), not B (closed) or C (has one)', in_array('ZZ514-A', $refs($nr), true)
        && !in_array('ZZ514-B', $refs($nr), true) && !in_array('ZZ514-C', $refs($nr), true), json_encode($refs($nr)));
} catch (Throwable $e) {
    ok('part 1 runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $conn->rollBack();
}

// ── Part 2: the table's endpoints ──────────────────────────────────────────
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz514' . bin2hex(random_bytes(6));
$csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz514";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/problem-management/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ Person');
$pid = 0;
try {
    $pid = ProblemsService::createProblem($conn, $ctx, $tenant, ['title' => 'ZZ514 table row', 'priority_id' => $prios[0], 'workaround' => 'Do the thing']);
    $list = $http('list.php?q=ZZ514');
    $row = array_values(array_filter($list['problems'] ?? [], fn($p) => (int)$p['id'] === $pid))[0] ?? null;
    ok('the list carries the table\'s columns', $row && array_key_exists('closed_datetime', $row) && (int)$row['has_workaround'] === 1
        && (int)$row['has_root_cause'] === 0 && array_key_exists('change_ids', $row), json_encode($row));
    $r = $http('update_field.php', ['id' => $pid, 'field' => 'priority_id', 'value' => $prios[1]]);
    $r2 = $http('update_field.php', ['id' => $pid, 'field' => 'assigned_analyst_id', 'value' => $admin]);
    $now = $conn->query("SELECT priority_id, assigned_analyst_id FROM problems WHERE id = $pid")->fetch(PDO::FETCH_ASSOC);
    ok('update_field changes the priority and the assignee', !empty($r['success']) && !empty($r2['success'])
        && (int)$now['priority_id'] === $prios[1] && (int)$now['assigned_analyst_id'] === $admin, json_encode([$r, $r2, $now]));
    $aud = (int)$conn->query("SELECT COUNT(*) FROM problem_audit WHERE problem_id = $pid AND field_name IN ('priority', 'assigned_to')")->fetchColumn();
    ok('...each with an audit line, as from the form', $aud === 2, (string)$aud);
    $r = $http('update_field.php', ['id' => $pid, 'field' => 'status_id', 'value' => $doneSt]);
    ok('...and refuses status', empty($r['success']) && (int)$conn->query("SELECT status_id FROM problems WHERE id = $pid")->fetchColumn() !== $doneSt, json_encode($r));
} catch (Throwable $e) {
    ok('part 2 runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($pid) { try { ProblemsService::deleteProblem($conn, $ctx, $pid); } catch (Throwable $e) {} }
    @unlink("$sessDir/sess_$sid");
    ok('nothing it made is left', (int)$conn->query("SELECT COUNT(*) FROM problems WHERE title LIKE 'ZZ514%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
