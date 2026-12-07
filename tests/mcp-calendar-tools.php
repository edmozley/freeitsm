<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Calendar (wiki MCP-Expansion-Design): whats_on over
 * CalendarService::eventsFor() - the shared calendar as the page draws it, minus events linked
 * to a contract the reader may not see.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-calendar-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ
 * contract in company B and ZZ events; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/calendar.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMW' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'events' => [], 'contracts' => []];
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
    $conn->prepare("INSERT INTO contracts (tenant_id, contract_number, title, is_active) VALUES (?, ?, ?, 1)")->execute([$B, substr($tag, 2) . '-B', "$tag B contract"]);
    $made['contracts'][] = $kB = (int)$conn->lastInsertId();

    $today = date('Y-m-d');
    $day = fn(int $n) => date('Y-m-d', strtotime("$today +$n days"));
    $ev = function (string $title, string $start, ?string $end, int $allDay, array $x = []) use ($conn, $tag, $full, &$made): int {
        $conn->prepare("INSERT INTO calendar_events (title, start_datetime, end_datetime, all_day, location, contract_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
             ->execute(["$tag $title", $start, $end, $allDay, $x['location'] ?? null, $x['contract'] ?? null, $full]);
        return $made['events'][$title] = (int)$conn->lastInsertId();
    };
    $ev('Standup', "$today 09:30:00", "$today 09:45:00", 0, ['location' => 'Room 2']);
    $ev('Old one-off all-day', $day(-30) . ' 00:00:00', null, 1);
    $ev('Three-day training', $day(-1) . ' 00:00:00', $day(1) . ' 00:00:00', 1);
    $ev('Tomorrow review', $day(1) . ' 14:00:00', $day(1) . ' 15:00:00', 0);
    $ev('In five days', $day(5) . ' 10:00:00', null, 0);
    $ev('In ten days', $day(10) . ' 10:00:00', null, 0);
    $ev('Company B renewal', "$today 00:00:00", null, 1, ['contract' => $kB]);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nwhats_on today (the default)\n";
    $r = mcpToolWhatsOn($conn, [], $full, $key($full, null));
    ok('the timed event with its time and place', str_contains($r, "09:30-09:45 $tag Standup @ Room 2"), $r);
    ok('the multi-day all-day event, today being inside it', str_contains($r, "all day $tag Three-day training"), $r);
    ok('TRAP: a one-off all-day event from last month is NOT today', !str_contains($r, "$tag Old one-off all-day"), $r);
    ok('not tomorrow\'s', !str_contains($r, "$tag Tomorrow review"), $r);
    ok('the company B contract event, for one who sees B', str_contains($r, "$tag Company B renewal"), $r);
    ok('an A-only analyst: not the event linked to a B contract', !str_contains(mcpToolWhatsOn($conn, [], $onlyA, $key($onlyA, [$A])), "$tag Company B renewal"));
    ok('a key narrowed to A: not it either', !str_contains(mcpToolWhatsOn($conn, [], $full, $key($full, [$A])), "$tag Company B renewal"));
    ok('...but the unlinked ones', str_contains(mcpToolWhatsOn($conn, [], $onlyA, $key($onlyA, [$A])), "$tag Standup"));

    echo "\nwhats_on tomorrow / week\n";
    $r = mcpToolWhatsOn($conn, ['when' => 'tomorrow'], $full, $key($full, null));
    ok('tomorrow: the review, and the training still going', str_contains($r, "14:00-15:00 $tag Tomorrow review") && str_contains($r, "$tag Three-day training") && !str_contains($r, "$tag Standup"), $r);
    $r = mcpToolWhatsOn($conn, ['when' => 'week'], $full, $key($full, null));
    ok('week: day headings, the one in five days, not the one in ten', str_contains($r, date('l j M', strtotime($day(5)))) && str_contains($r, "$tag In five days") && !str_contains($r, "$tag In ten days"), $r);
    ok('week: the training listed on each of its days in the week (today and tomorrow)', substr_count($r, "$tag Three-day training") === 2, $r);

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('whats_on: Calendar module, company safe, not sensitive', ($t['whats_on']['module'] ?? '') === 'calendar' && !empty($t['whats_on']['company_safe']) && empty($t['whats_on']['sensitive']));
    ok('offered to a company-limited key', mcpToolAllowed($conn, $key($full, [$A]), $t['whats_on']));
    ok('Talk has it', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['whats_on']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['events'] as $id) $conn->prepare('DELETE FROM calendar_events WHERE id = ?')->execute([$id]);
    foreach ($made['contracts'] as $id) {
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'contract' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM contracts WHERE id = ?')->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
