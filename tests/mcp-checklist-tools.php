<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Checklists (wiki MCP-Expansion-Design): checklist_progress over
 * ChecklistsService::progressFor() / readableTickets() - the panel's own read, after the
 * ticket rule (live, companies, departments) or TasksService::canRead().
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-checklist-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, ZZ tickets
 * and a ZZ task with ZZ checklists; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/checklists.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMX' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'tickets' => [], 'tasks' => []];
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

    $tkt = function (string $k, int $tenant, string $sens) use ($conn, $tag, &$made): array {
        $num = 'ZZMX' . strtoupper(bin2hex(random_bytes(3)));
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, sensitivity, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([$num, "$tag $k", $tenant, $sens]);
        return [$made['tickets'][$k] = (int)$conn->lastInsertId(), $num];
    };
    $list = function (string $table, string $fk, int $parent, string $title, string $mode, array $steps) use ($conn) {
        $conn->prepare("INSERT INTO {$table}s ($fk, title, closure_mode) VALUES (?, ?, ?)")->execute([$parent, $title, $mode]);
        $lid = (int)$conn->lastInsertId();
        foreach ($steps as $i => [$t, $done, $mand, $val]) {
            $conn->prepare("INSERT INTO {$table}_items ({$table}_id, title, is_mandatory, is_completed, completed_by_name, completed_datetime, response_value, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                 ->execute([$lid, $t, $mand, $done, $done ? 'ZZ full' : null, $done ? date('Y-m-d H:i:s') : null, $val, $i]);
        }
    };
    [$tA, $numA] = $tkt('starter', $A, 'normal');
    $list('ticket_checklist', 'ticket_id', $tA, "$tag New starter", 'block', [
        ['Create the account', 1, 1, 'jsmith-zz'], ['Order the laptop', 0, 1, null], ['Add to the newsletter', 0, 0, null]]);
    [$tSecret, $numSecret] = $tkt('secret', $A, 'confidential');
    $list('ticket_checklist', 'ticket_id', $tSecret, "$tag Disciplinary", 'warn', [['Record the outcome', 1, 1, 'ZZ private wording']]);
    [$tB, $numB] = $tkt('companyB', $B, 'normal');
    $list('ticket_checklist', 'ticket_id', $tB, "$tag B list", 'warn', [['B step', 0, 0, null]]);
    [$tNone, $numNone] = $tkt('nolist', $A, 'normal');

    $conn->prepare("INSERT INTO tasks (title, tenant_id, created_by_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")->execute(["$tag Task", $A, $full]);
    $task = $made['tasks'][] = (int)$conn->lastInsertId();
    $list('task_checklist', 'task_id', $task, "$tag Go-live", 'warn', [['Smoke test', 1, 0, null], ['Tell the users', 0, 0, null]]);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");   // never saved = block

    echo "\nA ticket's checklist\n";
    $r = mcpToolChecklistProgress($conn, ['ticket' => $numA], $onlyA, $key($onlyA, [$A]));
    ok('progress: 1 of 3 (33%), and the block gate', str_contains($r, "\"$tag New starter\": 1 of 3 steps done (33%)") && str_contains($r, 'mandatory steps must be done before it can close'), $r);
    ok('done step with who did it and what was recorded', str_contains($r, '- [done] Create the account (mandatory) - ZZ full') && str_contains($r, 'recorded: "jsmith-zz"'), $r);
    ok('outstanding steps, mandatory marked', str_contains($r, '- [to do] Order the laptop (mandatory)') && str_contains($r, '- [to do] Add to the newsletter'), $r);
    ok('no checklist: says so', str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numNone], $full, $key($full, null)), 'has no checklist'));

    echo "\nConfidential ticket\n";
    $r = mcpToolChecklistProgress($conn, ['ticket' => $numSecret], $full, $key($full, null));
    ok('progress and step names, but NOT what was typed (block)', str_contains($r, 'Record the outcome') && !str_contains($r, 'ZZ private wording') && str_contains($r, 'not shared with AI'), $r);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', 'allow') ON DUPLICATE KEY UPDATE setting_value = 'allow'");
    ok("POSITIVE CONTROL: 'allow' shares it", str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numSecret], $full, $key($full, null)), 'ZZ private wording'));
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");

    echo "\nCompanies\n";
    ok('a company B ticket: not found for an A-only analyst', str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numB], $onlyA, $key($onlyA, [$A])), 'that you can see'));
    ok('POSITIVE CONTROL: found by one who sees B', str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numB], $full, $key($full, null)), "$tag B list"));
    ok('a key narrowed to A: not found', str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numB], $full, $key($full, [$A])), 'that you can see'));
    $conn->prepare('UPDATE tickets SET deleted_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([$tNone]);
    ok('a deleted ticket: not found', str_contains(mcpToolChecklistProgress($conn, ['ticket' => $numNone], $full, $key($full, null)), 'that you can see'));

    echo "\nA task's checklist\n";
    $r = mcpToolChecklistProgress($conn, ['task' => $task], $onlyA, $key($onlyA, [$A]));
    ok('1 of 2 (50%), steps listed', str_contains($r, "Task #$task - checklist \"$tag Go-live\": 1 of 2 steps done (50%)") && str_contains($r, '- [to do] Tell the users'), $r);
    $conn->prepare('UPDATE tasks SET tenant_id = ? WHERE id = ?')->execute([$B, $task]);
    ok('the task moved to company B: not found for the A-only analyst', str_contains(mcpToolChecklistProgress($conn, ['task' => $task], $onlyA, $key($onlyA, [$A])), 'that you can see'));
    ok('nothing asked: asks which', str_contains(mcpToolChecklistProgress($conn, [], $full, $key($full, null)), 'Which ticket or task'));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('checklist_progress: company safe, not sensitive, gated by Tickets or Tasks', !empty($t['checklist_progress']['company_safe']) && empty($t['checklist_progress']['sensitive']) && isset($t['checklist_progress']['available']));
    ok('offered to a company-limited key', mcpToolAllowed($conn, $key($full, [$A]), $t['checklist_progress']));
    ok('Talk has it', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['checklist_progress']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($policyWas === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$policyWas]);
    foreach ($made['tickets'] as $id) {
        $conn->prepare('DELETE i FROM ticket_checklist_items i JOIN ticket_checklists l ON l.id = i.ticket_checklist_id WHERE l.ticket_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM ticket_checklists WHERE ticket_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM tickets WHERE id = ?')->execute([$id]);
    }
    foreach ($made['tasks'] as $id) {
        $conn->prepare('DELETE i FROM task_checklist_items i JOIN task_checklists l ON l.id = i.task_checklist_id WHERE l.task_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM task_checklists WHERE task_id = ?')->execute([$id]);
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
    }
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
