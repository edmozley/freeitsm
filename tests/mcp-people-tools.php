<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 1 - People (wiki MCP-Expansion-Design): person_summary, and the
 * per-tool rules it brought - an MCP key needs its own tick (mcp.people_details, off by
 * default - decided with Ed 2026-12-06), Talk starts without a sensitive tool
 * (includes/ai_tool_doors.php), and an analyst-scoped tool answers a key only when the
 * key's companies are exactly its analyst's.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-people-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, ZZ
 * people and ZZ tickets; the confidential-ticket policy and the door choices are put back.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/ai_tool_doors.php';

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

$tag = 'ZZMP' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'users' => [], 'tickets' => []];
$get = fn(string $k) => $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = " . $conn->quote($k))->fetchColumn();
$put = function (string $k, $v) use ($conn) {
    if ($v === false) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    // The choices are read once per request (aiDoorToolChoices); written behind its back here, so re-read.
    if ($k === AI_DOOR_TOOLS_SETTING) aiDoorToolChoices($conn, true);
};
$oldPolicy = $get('ticket_ai_confidential');
$oldDoors  = $get(AI_DOOR_TOOLS_SETTING);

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
    $full     = $mk('full', 1);
    $onlyA    = $mk('onlya', 0);
    $noPeople = $mk('nopeople', 1, 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $person = function (string $name, int $tenant, array $f = []) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, job_title, department, phone, tenant_id, manager_id, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())")
             ->execute([strtolower(str_replace(' ', '.', "$tag.$name") . '@example.invalid'), "$tag $name", $f['job'] ?? null, $f['dept'] ?? null, $f['phone'] ?? null, $tenant, $f['manager'] ?? null]);
        return $made['users'][$name] = (int)$conn->lastInsertId();
    };
    $boss  = $person('Boss Person', $A, ['job' => 'Head of IT']);
    $jane  = $person('Jane Doe', $A, ['job' => 'Accountant', 'dept' => 'Finance', 'phone' => '+44 1632 960123', 'manager' => $boss]);
    $other = $person('Other Company Person', $B);
    $person('Same Name', $A); $person('Same Name Two', $A);

    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
    foreach (['plain' => 'normal', 'secret' => 'confidential'] as $k => $sens) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, user_id, tenant_id, sensitivity, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute(["$tag-$k", "$tag subject $k", $open, $jane, $A, $sens]);
        $made['tickets'][] = (int)$conn->lastInsertId();
    }
    $put('ticket_ai_confidential', 'block');
    $put(AI_DOOR_TOOLS_SETTING, false);

    $tool = mcpTools()['person_summary'];
    $key  = fn(int $analyst, ?array $scope, array $mcp) => ['analyst_id' => $analyst, 'company_scope' => $scope, 'permissions' => ['mcp' => $mcp]];

    echo "\nWho is offered person_summary\n";
    ok('it is marked sensitive', !empty($tool['sensitive']));
    ok('an MCP key without people_details: not offered', !mcpToolAllowed($conn, $key($full, null, ['read']), $tool));
    ok('POSITIVE CONTROL: with people_details: offered', mcpToolAllowed($conn, $key($full, null, ['read', 'people_details']), $tool));
    ok('an analyst without People: not offered, even with the tick', !mcpToolAllowed($conn, $key($noPeople, null, ['read', 'people_details']), $tool));
    ok('a key narrowed below its analyst (all companies -> A): not offered', !mcpToolAllowed($conn, $key($full, [$A], ['read', 'people_details']), $tool));
    ok('POSITIVE CONTROL: a key whose companies are exactly its analyst\'s (A -> A): offered', mcpToolAllowed($conn, $key($onlyA, [$A], ['read', 'people_details']), $tool));
    $talk = mcpPersonContext($conn, $full);
    ok('Talk: a sensitive tool starts off', !mcpToolAllowed($conn, $talk, $tool));
    ok('Talk: a tool that is not sensitive is on (my_tasks)', mcpToolAllowed($conn, $talk, mcpTools()['my_tasks']));
    $put(AI_DOOR_TOOLS_SETTING, json_encode(['talk' => ['person_summary' => true]]));
    ok('POSITIVE CONTROL: Talk with person_summary ticked: on', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $tool));
    $put(AI_DOOR_TOOLS_SETTING, json_encode(['talk' => ['my_tasks' => false]]));
    ok('Talk: a tool unticked is off', !mcpToolAllowed($conn, mcpPersonContext($conn, $full), mcpTools()['my_tasks']));
    $put(AI_DOOR_TOOLS_SETTING, false);

    echo "\nperson_summary\n";
    $r = mcpToolPersonSummary($conn, ['person' => "$tag Jane Doe"], $full, $key($full, null, ['read', 'people_details']));
    ok('names the person, job and department', str_contains($r, "$tag Jane Doe - Accountant in Finance"), $r);
    ok('company', str_contains($r, "$tag Company A"), $r);
    ok('phone', str_contains($r, '+44 1632 960123'), $r);
    ok('manager', str_contains($r, "Manager: $tag Boss Person"), $r);
    ok('her open ticket by number', str_contains($r, "$tag-plain"), $r);
    ok('a confidential ticket is listed without its subject', str_contains($r, "$tag-secret") && !str_contains($r, "$tag subject secret") && str_contains($r, 'Confidential ticket'), $r);
    ok('by email too', str_contains(mcpToolPersonSummary($conn, ['person' => strtolower("$tag.jane.doe@example.invalid")], $full, []), "$tag Jane Doe"));
    $r = mcpToolPersonSummary($conn, ['person' => "$tag Same"], $full, []);
    ok('an exact name picks that one person', str_contains(mcpToolPersonSummary($conn, ['person' => "$tag Same Name"], $full, []), "$tag Same Name, "));
    ok('two matches: asks which one', str_contains($r, 'which one') && str_contains($r, "$tag Same Name Two"), $r);
    ok('nobody: says so', str_contains(mcpToolPersonSummary($conn, ['person' => "$tag Nobody At All"], $full, []), "can't find"));
    ok('a person in a company the reader cannot open: not found', str_contains(mcpToolPersonSummary($conn, ['person' => "$tag Other Company Person"], $onlyA, []), "can't find"));
    ok('POSITIVE CONTROL: ...found by an analyst who may open it', str_contains(mcpToolPersonSummary($conn, ['person' => "$tag Other Company Person"], $full, []), "$tag Company B"));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $put('ticket_ai_confidential', $oldPolicy);
    $put(AI_DOOR_TOOLS_SETTING, $oldDoors);
    foreach ($made['tickets'] as $id) $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
    foreach (array_reverse($made['users']) as $id) { $conn->prepare("UPDATE users SET manager_id = NULL WHERE manager_id = ?")->execute([$id]); $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]); }
    foreach ($made['analysts'] as $id) { $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$id]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
