<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * System -> AI tools (MCP expansion Wave 1, includes/ai_tool_doors.php): which tools Talk
 * and Warbot may use. Sensitive tools start off; a choice reaches the list each door offers
 * its AI and the runner; MCP keys are not affected; only differences from the default are
 * stored; each change is logged; the screen and its endpoint are for administrators.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/ai-door-tools.php
 *
 * The ai_door_tools setting is put back as it was; a ZZ non-admin analyst and the ZZ log
 * rows are removed.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/warbot/tools.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/ai_tool_doors.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
$st->execute([AI_DOOR_TOOLS_SETTING]);
$original = $st->fetchColumn();
$put = function (?string $v) use ($conn) {
    if ($v === null || $v === false) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([AI_DOOR_TOOLS_SETTING]);
    else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([AI_DOOR_TOOLS_SETTING, $v]);
    aiDoorToolChoices($conn, true);
};
$logFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM system_logs')->fetchColumn();
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$session = function (int $analyst, int $isAdmin) use ($sessDir, &$sessions): array {
    $sid = 'zzat' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:7:"ZZ Test";is_admin|i:' . $isAdmin . ';csrf_token|s:64:"' . $csrf . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $csrf];
};
$http = function (array $s, string $path, ?array $post = null) use ($url): array {
    [$sid, $csrf] = $s;
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'json' => json_decode($body, true) ?: []];
};
$names = fn(array $list) => array_column($list, 'name');
$zz = null;
try {
    $put(null);
    $talk = mcpPersonContext($conn, $admin);
    $key = ['analyst_id' => $admin, 'company_scope' => null, 'permissions' => ['mcp' => ['read', 'people_details']]];
    $tools = mcpTools();

    echo "\nDefaults\n";
    ok('a sensitive tool starts off for Talk', !mcpToolAllowed($conn, $talk, $tools['person_summary']));
    ok('an ordinary tool starts on for Talk', mcpToolAllowed($conn, $talk, $tools['my_tasks']));
    ok('Warbot has its tools', in_array('open_incidents', $names(warbotToolsFor($conn, $admin)), true));
    $rows = array_column(aiDoorToolRows($conn), null, 'name');
    ok('the screen lists every shared and Warbot tool', !array_diff(array_merge(array_keys($tools), array_keys(warbotTools())), array_keys($rows)));
    ok('...a shared tool Warbot does not have: not available for Warbot', !$rows['person_summary']['warbot']['available'] && $rows['person_summary']['talk']['available']);
    ok('...a Warbot-only tool: not available for Talk', isset($rows['search_chat']) && !$rows['search_chat']['talk']['available']);

    echo "\nA choice reaches each door\n";
    $changes = aiDoorToolSave($conn, $admin, ['talk' => ['person_summary' => true, 'my_tasks' => false], 'warbot' => ['open_incidents' => false, 'person_summary' => true]]);
    ok('three changes (the unavailable Warbot tick ignored)', count($changes) === 3, $changes);
    ok('Talk now has the sensitive tool', mcpToolAllowed($conn, $talk, $tools['person_summary']));
    ok('Talk no longer has my_tasks - not offered', !in_array('my_tasks', $names(mcpToolsFor($conn, $talk)), true));
    require_once 'includes/talk_live.php';
    ok('...nor in live voice', !in_array('my_tasks', $names(talkLiveTools($conn, $talk)), true));
    ok('POSITIVE CONTROL: an MCP key is not affected', in_array('my_tasks', $names(mcpToolsFor($conn, $key)), true));
    ok('Warbot no longer offered open_incidents', !in_array('open_incidents', $names(warbotToolsFor($conn, $admin)), true));
    ok('...and a typed request for it says why', str_contains(warbotRunTool($conn, $admin, 'open_incidents', []), 'switched that off'));
    $st->execute([AI_DOOR_TOOLS_SETTING]);
    $stored = json_decode((string)$st->fetchColumn(), true);
    ok('only differences from the default are stored', $stored == ['talk' => ['person_summary' => true, 'my_tasks' => false], 'warbot' => ['open_incidents' => false]], $stored);
    $log = $conn->prepare("SELECT details FROM system_logs WHERE log_type = 'ai_door_tools' AND id > ? ORDER BY id DESC LIMIT 1");
    $log->execute([$logFrom]);
    ok('the changes are logged', count(json_decode((string)$log->fetchColumn(), true)['changes'] ?? []) === 3);
    ok('saving the same again changes nothing', aiDoorToolSave($conn, $admin, ['talk' => ['person_summary' => true]]) === []);
    aiDoorToolSave($conn, $admin, ['talk' => ['person_summary' => false, 'my_tasks' => true], 'warbot' => ['open_incidents' => true]]);
    $st->execute([AI_DOOR_TOOLS_SETTING]);
    ok('back to the defaults: nothing stored', json_decode((string)$st->fetchColumn(), true) === []);

    echo "\nThe screen and its endpoint\n";
    $adm = $session($admin, 1);
    $p = $http($adm, 'system/ai-tools/');
    ok('the page loads for an administrator', $p['code'] === 200 && str_contains($p['body'], 'data-tool="person_summary"'), $p['code']);
    ok('...a sensitive tool shown unticked', (bool)preg_match('/data-door="talk" data-tool="person_summary" data-default="0" aria-label/', $p['body']));
    ok('...an ordinary one ticked', (bool)preg_match('/data-door="talk" data-tool="my_tasks" data-default="1" checked/', $p['body']));
    $r = $http($adm, 'api/system/ai_tools.php', ['action' => 'save', 'talk' => ['person_summary' => true]]);
    ok('Save through the endpoint', ($r['json']['success'] ?? false) && ($r['json']['changed'] ?? null) === 1, $r['body']);
    ok('...and the page shows it ticked', (bool)preg_match('/data-door="talk" data-tool="person_summary" data-default="0" checked/', $http($adm, 'system/ai-tools/')['body']));

    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ not admin', ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(['zzat' . bin2hex(random_bytes(3)), 'zzat' . bin2hex(random_bytes(3)) . '@example.invalid']);
    $zz = (int)$conn->lastInsertId();
    $non = $session($zz, 0);
    $r = $http($non, 'api/system/ai_tools.php', ['action' => 'save', 'talk' => ['person_summary' => false]]);
    ok('a non-administrator cannot save', empty($r['json']['success']), $r['body']);
    ok('...nor open the page', !str_contains($http($non, 'system/ai-tools/')['body'], 'data-tool="person_summary"'));
    aiDoorToolChoices($conn, true);
    ok('...and nothing changed', mcpToolAllowed($conn, $talk, $tools['person_summary']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $put($original === false ? null : $original);
    $conn->prepare("DELETE FROM system_logs WHERE log_type = 'ai_door_tools' AND id > ?")->execute([$logFrom]);
    if ($zz) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$zz]);
    foreach ($sessions as $f) @unlink($f);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
