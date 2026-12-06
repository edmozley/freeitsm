<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 1 - Starters & leavers (wiki MCP-Expansion-Design): starters_upcoming
 * and case_status, over StartersService::listCasesFor() / canReadCase() / getCase(). Both
 * are sensitive and need the people_details tick (HR facts about named people). The
 * screen's listCases() keeps its active-company rule.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-starters-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, ZZ
 * cases (with a parent task and two steps on one); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/starters/service.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$expected = getenv('FREEITSM_TEST_DATABASE');
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE to this install's database)\n"; exit(0); }

$tag = 'ZZJM' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'cases' => [], 'tasks' => []];
try {
    foreach (['A', 'B'] as $c) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $c", strtolower("$tag-$c")]);
        $made['tenants'][$c] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));

    $mk = function (string $who, int $allTenants, int $allModules = 1) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, ?, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $allModules, $allTenants]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full  = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $task = function (string $title, ?int $parent, int $status, int $tenant) use ($conn, $full, &$made): int {
        $conn->prepare("INSERT INTO tasks (title, status_id, parent_task_id, tenant_id, assigned_analyst_id, created_by_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([$title, $status, $parent, $tenant, $full, $full]);
        return $made['tasks'][] = (int)$conn->lastInsertId();
    };
    $case = function (string $kind, string $name, int $days, int $tenant, ?int $parent = null) use ($conn, $full, &$made): int {
        $conn->prepare("INSERT INTO jml_cases (tenant_id, kind, person_name, person_email, effective_date, status, parent_task_id, owner_analyst_id, created_by)
                        VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)")
             ->execute([$tenant, $kind, $name, strtolower(str_replace(' ', '.', $name)) . '@example.invalid', gmdate('Y-m-d', strtotime("$days days")), $parent, $full, $full]);
        return $made['cases'][$name] = (int)$conn->lastInsertId();
    };
    $parent = $task("$tag Starter parent", null, $open, $A);
    $task("$tag Order a laptop", $parent, $closed, $A);
    $task("$tag Create the account", $parent, $open, $A);
    $sA  = $case('starter', "$tag Starter Sam", 3, $A, $parent);
    $lB  = $case('leaver', "$tag Leaver Lee", 5, $B);
    $far = $case('starter', "$tag Far Future", 60, $A);

    $tools = mcpTools();
    $key = fn(int $a, ?array $scope, array $mcp) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => $mcp]];

    echo "\nWho is offered them\n";
    foreach (['starters_upcoming', 'case_status'] as $t) {
        ok("$t is sensitive", !empty($tools[$t]['sensitive']));
        ok("$t: not offered without people_details", !mcpToolAllowed($conn, $key($full, null, ['read']), $tools[$t]));
        ok("POSITIVE CONTROL: $t offered with people_details", mcpToolAllowed($conn, $key($full, null, ['read', 'people_details']), $tools[$t]));
        ok("$t: Talk starts without it", !mcpToolAllowed($conn, mcpPersonContext($conn, $full), $tools[$t]));
    }

    echo "\nstarters_upcoming\n";
    $r = mcpToolStartersUpcoming($conn, ['days' => 14], $full, $key($full, null, []));
    ok('the starter in 3 days, with progress and owner', str_contains($r, "$tag Starter Sam") && str_contains($r, '1 of 2 steps done') && str_contains($r, 'owner ZZ full'), $r);
    ok('the leaver in another company the analyst can reach', str_contains($r, "$tag Leaver Lee"), $r);
    ok('not the one in 60 days', !str_contains($r, "$tag Far Future"), $r);
    ok('kind leaver: only the leaver', !str_contains(mcpToolStartersUpcoming($conn, ['days' => 14, 'kind' => 'leaver'], $full, $key($full, null, [])), "$tag Starter Sam"));
    $r = mcpToolStartersUpcoming($conn, ['days' => 14], $onlyA, $key($onlyA, [$A, $B], []));
    ok('an A-only analyst (key naming A and B): no company B case', !str_contains($r, "$tag Leaver Lee") && str_contains($r, "$tag Starter Sam"), $r);
    ok('a key narrowed to A: no company B case', !str_contains(mcpToolStartersUpcoming($conn, ['days' => 14], $full, $key($full, [$A], [])), "$tag Leaver Lee"));

    echo "\ncase_status\n";
    $r = mcpToolCaseStatus($conn, ['case' => "$tag Starter Sam"], $full, $key($full, null, []));
    ok('by name: the case with its outstanding step', str_contains($r, 'Outstanding steps:') && str_contains($r, "$tag Create the account"), $r);
    ok('...not the done one', !str_contains($r, "$tag Order a laptop"), $r);
    ok('by number', str_contains(mcpToolCaseStatus($conn, ['case' => (string)$sA], $full, $key($full, null, [])), "$tag Starter Sam"));
    ok('a case in a company the reader cannot see: not found', str_contains(mcpToolCaseStatus($conn, ['case' => (string)$lB], $onlyA, $key($onlyA, null, [])), 'no case'));
    ok('POSITIVE CONTROL: ...found by one who can', str_contains(mcpToolCaseStatus($conn, ['case' => (string)$lB], $full, $key($full, null, [])), "$tag Leaver Lee"));
    ok('by a name the reader cannot see: not found', str_contains(mcpToolCaseStatus($conn, ['case' => "$tag Leaver Lee"], $onlyA, $key($onlyA, null, [])), "can't find"));
    ok('two matches: asks which', str_contains(mcpToolCaseStatus($conn, ['case' => $tag], $full, $key($full, null, [])), 'which one'));

    echo "\nThe screen's list is unchanged\n";
    ok('listCases() still answers (active company rule)', is_array(StartersService::listCases($conn, $full, [])));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['cases'] as $id) { try { $conn->prepare("DELETE FROM jml_audit WHERE case_id = ?")->execute([$id]); } catch (Throwable) {} $conn->prepare("DELETE FROM jml_cases WHERE id = ?")->execute([$id]); }
    foreach (array_reverse($made['tasks']) as $id) {
        foreach (['task_events', 'task_audit'] as $tbl) { try { $conn->prepare("DELETE FROM $tbl WHERE task_id = ?")->execute([$id]); } catch (Throwable) {} }
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$id]); } catch (Throwable) {}
        $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$id]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
