<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Changes (wiki MCP-Expansion-Design): change_summary and
 * upcoming_changes, and my_approvals moved onto the same service reads -
 * ChangesService::summaryFor() / upcomingFor() / awaitingFor() / canRead().
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-change-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, ZZ
 * changes, a ZZ CAB, ZZ linked tickets (one confidential); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/changes.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMC' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'changes' => [], 'tickets' => []];
$st = fn(string $stage, int $closed) => (int)$conn->query("SELECT id FROM change_statuses WHERE stage = " . $conn->quote($stage) . " AND is_closed = $closed ORDER BY display_order, id LIMIT 1")->fetchColumn();
$policyWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_ai_confidential'")->fetchColumn();
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $chg = function (string $title, int $tenant, int $status, ?string $start, ?string $end, array $extra = []) use ($conn, $full, &$made): int {
        $conn->prepare("INSERT INTO changes (tenant_id, title, status_id, requester_id, assigned_to_id, approver_id, work_start_datetime, work_end_datetime,
                                             outage_start_datetime, outage_end_datetime, description, rollback_plan, risk_level, created_by_id, created_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$tenant, $title, $status, $full, $full, $extra['approver'] ?? null, $start, $end, $extra['outage_start'] ?? null, $extra['outage_end'] ?? null,
                        $extra['description'] ?? null, $extra['rollback'] ?? null, $extra['risk'] ?? null, $full]);
        return $made['changes'][$title] = (int)$conn->lastInsertId();
    };
    $d = fn(string $rel) => gmdate('Y-m-d H:i:s', strtotime($rel));
    $soonA  = $chg("$tag Firewall upgrade", $A, $st('approved', 0), $d('+2 days'), $d('+2 days +4 hours'),
                   ['outage_start' => $d('+2 days +1 hour'), 'outage_end' => $d('+2 days +2 hours'), 'risk' => 'Medium',
                    'description' => '<p>Upgrade the edge firewall firmware.</p>', 'rollback' => '<p>Reinstall the previous image from the USB key.</p>']);
    $nowB   = $chg("$tag Storage migration", $B, $st('implementing', 0), $d('-1 hour'), $d('+3 hours'));
    $closed = $chg("$tag Done already", $A, $st('done', 1), $d('+1 day'), $d('+1 day +1 hour'));
    $farA   = $chg("$tag Far away", $A, $st('approved', 0), $d('+60 days'), $d('+60 days +1 hour'));
    $await  = $chg("$tag Needs my approval", $A, $st('awaiting', 0), $d('+5 days'), null, ['approver' => $onlyA]);

    $conn->prepare("INSERT INTO change_cab_members (change_id, analyst_id, is_required, vote, vote_datetime, added_datetime) VALUES (?, ?, 1, 'approve', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$soonA, $onlyA]);
    foreach (['plain' => 'normal', 'secret' => 'confidential'] as $k => $sens) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, sensitivity, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute(['ZZMC-' . bin2hex(random_bytes(3)), "$tag $k ticket subject", $A, $sens]);
        $made['tickets'][$k] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO change_tickets (change_id, ticket_id) VALUES (?, ?)")->execute([$soonA, $made['tickets'][$k]]);
    }

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nReferences\n";
    ok('CHG-0042 / 42 / chg-42 all read as 42', ChangesService::idFromReference('CHG-0042') === 42 && ChangesService::idFromReference('42') === 42 && ChangesService::idFromReference('chg-42') === 42);
    ok('not a change number: 0', ChangesService::idFromReference('TKT-1') === 0);

    echo "\nchange_summary\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");   // never saved = block
    $r = mcpToolChangeSummary($conn, ['change' => ChangesService::reference($soonA)], $full, $key($full, null));
    ok('the change, its risk and both windows', str_contains($r, "$tag Firewall upgrade") && str_contains($r, 'Risk: Medium') && str_contains($r, 'Work window:') && str_contains($r, 'Outage:'), $r);
    ok('the CAB and its vote', str_contains($r, 'ZZ onlya - approve'), $r);
    ok('the rollback plan, as plain text and fenced', str_contains($r, 'Rollback plan:') && str_contains($r, 'Reinstall the previous image') && !str_contains($r, '<p>') && str_contains($r, AI_UNTRUSTED_OPEN), $r);
    ok('the ordinary linked ticket by its subject', str_contains($r, "$tag plain ticket subject"), $r);
    ok("a confidential linked ticket's subject is NOT sent (block)", !str_contains($r, "$tag secret ticket subject") && str_contains($r, 'Confidential ticket'), $r);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', 'allow') ON DUPLICATE KEY UPDATE setting_value = 'allow'");
    ok("POSITIVE CONTROL: Tickets -> Settings 'allow' sends it", str_contains(mcpToolChangeSummary($conn, ['change' => (string)$soonA], $full, $key($full, null)), "$tag secret ticket subject"));
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");
    ok('a change in company B: not found for an A-only analyst', str_contains(mcpToolChangeSummary($conn, ['change' => (string)$nowB], $onlyA, $key($onlyA, null)), 'no change'));
    ok('POSITIVE CONTROL: ...found by one who sees B', str_contains(mcpToolChangeSummary($conn, ['change' => (string)$nowB], $full, $key($full, null)), "$tag Storage migration"));
    ok('a key narrowed to A cannot open a B change', str_contains(mcpToolChangeSummary($conn, ['change' => (string)$nowB], $full, $key($full, [$A])), 'no change'));
    ok('nonsense: asks which', str_contains(mcpToolChangeSummary($conn, ['change' => 'the big one'], $full, $key($full, null)), 'Which change'));

    echo "\nupcoming_changes\n";
    $r = mcpToolUpcomingChanges($conn, ['days' => 7], $full, $key($full, null));
    ok('in its window now, under "now"', (bool)preg_match('/In their work window now:\n(- .*\n)*- CHG-\d+ "' . preg_quote("$tag Storage migration", '/') . '"/', $r), $r);
    ok('starting in 2 days, with its outage', str_contains($r, "$tag Firewall upgrade") && str_contains($r, 'outage'), $r);
    ok('awaiting approval says so', str_contains($r, "$tag Needs my approval") && str_contains($r, 'not yet approved'), $r);
    ok('not the closed one, nor the one in 60 days', !str_contains($r, "$tag Done already") && !str_contains($r, "$tag Far away"), $r);
    ok('days 90 includes the far one', str_contains(mcpToolUpcomingChanges($conn, ['days' => 90], $full, $key($full, null)), "$tag Far away"));
    ok('an A-only analyst: no company B change', !str_contains(mcpToolUpcomingChanges($conn, ['days' => 7], $onlyA, $key($onlyA, null)), "$tag Storage migration"));

    echo "\nmy_approvals - now through ChangesService::awaitingFor()\n";
    $r = mcpToolMyApprovals($conn, [], $onlyA, $key($onlyA, null));
    ok('the change waiting on me as approver', str_contains($r, "$tag Needs my approval") && str_contains($r, 'you are the approver'), $r);
    ok('not one where I already voted', !str_contains($r, "$tag Firewall upgrade"), $r);
    ok('POSITIVE CONTROL: someone else has nothing waiting', str_contains(mcpToolMyApprovals($conn, [], $full, $key($full, null)), 'No change is waiting'));

    echo "\nWho is offered them\n";
    $t = mcpTools();
    foreach (['change_summary', 'upcoming_changes'] as $n) {
        ok("$n: offered with Changes, not sensitive", isset($t[$n]) && empty($t[$n]['sensitive']) && mcpToolAllowed($conn, $key($full, null), $t[$n]));
        ok("$n: Talk has it", mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t[$n]));
    }
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($policyWas === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$policyWas]);
    foreach ($made['changes'] as $id) {
        foreach (['change_tickets', 'change_cab_members', 'change_audit'] as $tbl) { try { $conn->prepare("DELETE FROM $tbl WHERE change_id = ?")->execute([$id]); } catch (Throwable) {} }
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'change' AND source_id = ?")->execute([$id]); } catch (Throwable) {}
        $conn->prepare('DELETE FROM changes WHERE id = ?')->execute([$id]);
    }
    foreach ($made['tickets'] as $id) $conn->prepare('DELETE FROM tickets WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
