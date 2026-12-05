<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Links between tasks (GH #441).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/task-links.php
 *
 * Over four ZZ441 tasks, removed at the end, through api/tasks/links.php as a
 * signed-in administrator and the REST API with a throwaway key:
 *   - a link reads from both ends with each end's word (waits for / blocks,
 *     duplicated by / duplicates, relates / relates);
 *   - a loop of "waits for", a link to itself and the same link twice are refused;
 *   - the board's list marks a task waiting for an open task as blocked;
 *   - "a blocked task cannot be completed" - only with the setting on, and not once
 *     what it waits for is closed;
 *   - removing a link removes it from both ends and both histories record it;
 *   - deleting a task removes its links;
 *   - REST: list, link (201), remove a link and a dependency by id.
 *
 * @wiki Tasks
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/tasks.php';
require_once __DIR__ . '/../includes/services/checklists.php';
require_once __DIR__ . '/../includes/tasks/links.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nLinks between tasks (GH #441)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes tasks (and removes them).\n");
}
if (!taskLinksReady($conn)) { echo "  SKIP  run Database Verification first: no task_links\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$open  = (int)$conn->query("SELECT id FROM task_statuses WHERE is_active = 1 AND is_closed = 0 ORDER BY display_order LIMIT 1")->fetchColumn();
$done  = (int)$conn->query("SELECT id FROM task_statuses WHERE is_active = 1 AND is_closed = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
$tenant = getActiveTenantId($conn, $admin);
$oldSetting = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_block_completion'")->fetchColumn();
$setBlock = fn(?string $v) => $v === null
    ? $conn->exec("DELETE FROM system_settings WHERE setting_key = 'tasks_block_completion'")
    : $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tasks_block_completion', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v]);

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz441' . bin2hex(random_bytes(6));
$csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz441";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/tasks/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$words = fn(array $r, int $other) => array_values(array_map(fn($l) => $l['kind'], array_filter($r['links'] ?? [], fn($l) => (int)$l['other']['id'] === $other)));

$ids = []; $keyId = 0;
try {
    $mk = function (string $t) use ($conn, $open, $tenant, $admin, &$ids): int {
        $conn->prepare("INSERT INTO tasks (title, status_id, tenant_id, created_by_id, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")->execute([$t, $open, $tenant ?: null, $admin]);
        return $ids[] = (int)$conn->lastInsertId();
    };
    $a = $mk('ZZ441 Install the new firewall'); $b = $mk('ZZ441 Order the firewall'); $c = $mk('ZZ441 Update the network diagram'); $d = $mk('ZZ441 Firewall install (again)');

    $r = $http('links.php', ['task_id' => $a, 'other_task_id' => $b, 'kind' => 'waits_for']);
    ok('A waits for B', !empty($r['success']) && $words($r, $b) === ['waits_for'], json_encode($r));
    ok('...and B reads "blocks A"', $words($http("links.php?task_id=$b"), $a) === ['blocks']);
    $r = $http('links.php', ['task_id' => $b, 'other_task_id' => $a, 'kind' => 'waits_for']);
    ok('B waits for A is refused - a loop', empty($r['success']) && str_contains((string)($r['error'] ?? ''), 'wait for each other'), json_encode($r));
    $r = $http('links.php', ['task_id' => $a, 'other_task_id' => $a, 'kind' => 'relates']);
    ok('a task cannot link to itself', empty($r['success']), json_encode($r));
    $http('links.php', ['task_id' => $a, 'other_task_id' => $c, 'kind' => 'relates']);
    ok('relates reads the same from both ends', $words($http("links.php?task_id=$c"), $a) === ['relates']);
    $r = $http('links.php', ['task_id' => $c, 'other_task_id' => $a, 'kind' => 'relates']);
    ok('...and the same link from the other end is refused as a duplicate', empty($r['success']), json_encode($r));
    $http('links.php', ['task_id' => $a, 'other_task_id' => $d, 'kind' => 'duplicated']);
    ok('A is duplicated by D, so D duplicates A', $words($http("links.php?task_id=$d"), $a) === ['duplicates']);

    $sum = taskLinkSummary($conn, [$a, $b, $c]);
    ok('the board marks A blocked (B is open), not B', !empty($sum[$a]['blocked']) && empty($sum[$b]['blocked']) && $sum[$a]['links'] === 3, json_encode($sum));

    $setBlock('0');
    $threw = false; try { ChecklistsService::assertTaskCompletionAllowed($conn, $a); } catch (ServiceError $e) { $threw = true; }
    ok('setting off: A can be completed while B is open (as before)', !$threw);
    $setBlock('1');
    $threw = ''; try { ChecklistsService::assertTaskCompletionAllowed($conn, $a); } catch (ServiceError $e) { $threw = $e->getMessage(); }
    ok('setting on: A cannot be completed while B is open, and says why', str_contains($threw, 'ZZ441 Order the firewall'), $threw);
    $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")->execute([$done, $b]);
    $threw = false; try { ChecklistsService::assertTaskCompletionAllowed($conn, $a); } catch (ServiceError $e) { $threw = true; }
    ok('...and can once B is done', !$threw);

    $key = array_values(array_filter($http("links.php?task_id=$a")['links'] ?? [], fn($l) => (int)$l['other']['id'] === $c))[0]['key'] ?? '';
    $r = $http('links.php', ['task_id' => $a, 'action' => 'remove', 'key' => $key]);
    ok('removing a link takes it from both ends', !empty($r['success']) && $words($r, $c) === [] && $words($http("links.php?task_id=$c"), $a) === [], json_encode($r));
    // The A-C link only: its making and its removal, on each of the two tasks.
    $aud = (int)$conn->query("SELECT COUNT(*) FROM task_audit WHERE field_name LIKE 'Link: %' AND (
                                 (task_id = $a AND (new_value LIKE '#$c %' OR old_value = '#$c'))
                              OR (task_id = $c AND (new_value LIKE '#$a %' OR old_value = '#$a')))")->fetchColumn();
    ok('...and both histories record the link and its removal', $aud === 4, (string)$aud);

    TasksService::deleteTask($conn, new ActorContext($admin, null, 'ui', 'en', 'ZZ'), $d);
    $ids = array_values(array_diff($ids, [$d]));
    ok('deleting a task removes its links', (int)$conn->query("SELECT COUNT(*) FROM task_links WHERE task_id = $d OR other_task_id = $d")->fetchColumn() === 0);

    // REST
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(['ZZ441 key', substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['tasks' => ['read', 'update']])]);
    $keyId = (int)$conn->lastInsertId();
    $rest = function (string $m, string $path, ?array $body = null) use ($url, $k): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path));
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $m, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Content-Type: application/json']];
        if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
        curl_setopt_array($ch, $o);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: []];
    };
    [$st, $j] = $rest('POST', "/tasks/$a/links", ['task_id' => $c, 'kind' => 'causes']);
    $cause = array_values(array_filter($j['data'] ?? [], fn($l) => $l['kind'] === 'causes'))[0] ?? null;
    $dep = array_values(array_filter($j['data'] ?? [], fn($l) => $l['kind'] === 'waits_for'))[0] ?? null;
    ok('REST: POST links (201), each with its via and id', $st === 201 && $cause && $cause['via'] === 'link' && $dep && $dep['via'] === 'dependency', json_encode($j));
    [$st] = $rest('DELETE', "/tasks/$a/links/" . (int)($cause['id'] ?? 0));
    [$st2, $j2] = $rest('DELETE', "/tasks/$a/dependencies/" . (int)($dep['id'] ?? 0));
    ok('REST: DELETE a link and a dependency by id', $st === 200 && $st2 === 200 && ($j2['data'] ?? null) === [], json_encode([$st, $st2, $j2]));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $setBlock($oldSetting === false ? null : (string)$oldSetting);
    if ($keyId) $conn->exec("DELETE FROM api_keys WHERE id = $keyId");
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $conn->exec("DELETE FROM task_links WHERE task_id IN ($in) OR other_task_id IN ($in)");
        $conn->exec("DELETE FROM task_dependencies WHERE task_id IN ($in) OR depends_on_id IN ($in)");
        $conn->exec("DELETE FROM task_audit WHERE task_id IN ($in)");
        $conn->exec("DELETE FROM tasks WHERE id IN ($in)");
    }
    $conn->exec("DELETE FROM task_audit WHERE task_id NOT IN (SELECT id FROM tasks) AND field_name LIKE 'Link: %'");
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE 'ZZ441%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
