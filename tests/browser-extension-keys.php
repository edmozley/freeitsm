<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The browser extension's keys (includes/extension_keys.php, wiki Browser-Extension-Design):
 * a Software key an inventory agent has used never opens the Watchtower summary; other old
 * keys do until the grace date; inventory still accepts every Software key; personal keys
 * from Connect follow System -> Browser extension (who may connect) and are checked on every
 * request; the Connect page only hands a key to an extension page.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/browser-extension-keys.php
 *
 * ZZ analysts and ZZ Software keys, removed after; the two settings are put back as they were.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/extension_keys.php';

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
if (!extKeysReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$saved = [];
foreach ([EXT_POLICY_SETTING, EXT_LEGACY_UNTIL_SETTING, 'api_rate_limit_per_minute'] as $k) $saved[$k] = extSetting($conn, $k);
$setOrDelete = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else extSetSetting($conn, $k, $v);
};
$logFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM system_logs')->fetchColumn();
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$session = function (int $analyst, int $isAdmin) use ($sessDir, &$sessions): array {
    $sid = 'zzbx' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:7:"ZZ Test";is_admin|i:' . $isAdmin . ';csrf_token|s:64:"' . $csrf . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $csrf];
};
$http = function (string $path, ?array $sess = null, $post = null, array $headers = []) use ($url): array {
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false];
    if ($sess) { $o[CURLOPT_COOKIE] = 'PHPSESSID=' . $sess[0]; $headers[] = 'X-CSRF-Token: ' . $sess[1]; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = is_string($post) ? $post : json_encode($post); $headers[] = 'Content-Type: application/json'; }
    $o[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'json' => json_decode($body, true) ?: []];
};
$dash = fn(string $key, string $q = '') => $http('api/watchtower/get_dashboard_ext.php' . $q, null, null, ['Authorization: ' . $key]);

$tag = 'zzbx' . bin2hex(random_bytes(2));
$made = ['analysts' => [], 'apikeys' => []];
try {
    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", "$tag$who@example.invalid"]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $alice = $mk('alice');
    $bob = $mk('bob');
    $softKey = function (string $label) use ($conn, $alice, &$made): string {
        $k = bin2hex(random_bytes(20));
        $conn->prepare('INSERT INTO apikeys (apikey, analyst_id, label) VALUES (?, ?, ?)')->execute([$k, $alice, "ZZ $label"]);
        $made['apikeys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $agentKey = $softKey('agent key');
    $sharedKey = $softKey('shared extension key');
    $setOrDelete(EXT_LEGACY_UNTIL_SETTING, null);
    $setOrDelete(EXT_POLICY_SETTING, null);

    echo "\nOld Software keys\n";
    $r = $dash($sharedKey);
    ok('a shared key still opens the summary', $r['code'] === 200 && ($r['json']['success'] ?? false), $r['body']);
    ok('...with the date it stops (30 days on)', ($r['json']['legacy_key_until'] ?? '') === gmdate('Y-m-d', strtotime('+30 days')), $r['json']['legacy_key_until'] ?? null);
    ok('...answering for everything, as before', ($r['json']['key_kind'] ?? '') === 'legacy' && ($r['json']['scope'] ?? '') === 'all');
    ok('...and its use is recorded', (bool)$conn->query("SELECT extension_used_datetime FROM apikeys WHERE apikey = " . $conn->quote($sharedKey))->fetchColumn());
    ok('the administrator banner counts it', extLegacyInUse($conn)[0] >= 1);
    ok('POSITIVE CONTROL: before an agent uses it, the agent key opens the summary too', $dash($agentKey)['code'] === 200);
    foreach (['software-inventory', 'device-manager', 'system-info'] as $ep) {
        $conn->prepare('UPDATE apikeys SET agent_used_datetime = NULL WHERE apikey = ?')->execute([$agentKey]);
        $r = $http("api/external/$ep/submit/", null, '{}', ['Authorization: ' . $agentKey]);
        ok("$ep still accepts the Software key (an empty report is turned down, not the key)", $r['code'] !== 403 && $r['code'] !== 401, $r['code'] . ' ' . $r['body']);
        ok("...and records that an agent used it", (bool)$conn->query("SELECT agent_used_datetime FROM apikeys WHERE apikey = " . $conn->quote($agentKey))->fetchColumn());
    }
    $r = $dash($agentKey);
    ok('an agent key no longer opens the summary, and says why', $r['code'] === 403 && str_contains($r['json']['error'] ?? '', 'inventory agent'), $r['body']);
    $setOrDelete(EXT_LEGACY_UNTIL_SETTING, gmdate('Y-m-d', strtotime('-1 day')));
    $r = $dash($sharedKey);
    ok('after the grace date a shared key is refused, saying to Connect', $r['code'] === 403 && str_contains($r['json']['error'] ?? '', 'Connect'), $r['body']);
    $setOrDelete(EXT_LEGACY_UNTIL_SETTING, null);

    echo "\nWho may connect\n";
    $sa = $session($alice, 0);
    $sb = $session($bob, 0);
    $r = $http('api/watchtower/extension_keys.php', $sa, ['action' => 'connect', 'label' => 'Chrome extension']);
    ok('default policy (only those allowed): Alice cannot connect yet', empty($r['json']['key']) && !empty($r['json']['not_allowed']), $r['body']);
    $sAdm = $session($admin, 1);
    $r = $http('api/system/browser_extension.php', $sa, ['action' => 'save', 'policy' => 'anyone', 'analysts' => []]);
    ok('a non-administrator cannot change who may connect', empty($r['json']['success']) && extPolicy($conn) === 'allowed', $r['body']);
    $r = $http('api/system/browser_extension.php', $sAdm, ['action' => 'save', 'policy' => 'allowed', 'analysts' => [$alice]]);
    ok('the administrator allows Alice', ($r['json']['success'] ?? false) && (int)$conn->query("SELECT extension_access FROM analysts WHERE id = $alice")->fetchColumn() === 1, $r['body']);
    $r = $http('api/watchtower/extension_keys.php', $sa, ['action' => 'connect', 'label' => 'Chrome extension']);
    $key = (string)($r['json']['key'] ?? '');
    ok('Alice connects: a personal key, handed over once', (bool)preg_match('/^fext_[0-9a-f]{48}$/', $key), $r['body']);
    ok('...only its hash is stored', !(int)$conn->query("SELECT COUNT(*) FROM extension_keys WHERE key_hash = " . $conn->quote($key))->fetchColumn()
        && (int)$conn->query("SELECT COUNT(*) FROM extension_keys WHERE key_hash = " . $conn->quote(hash('sha256', $key)))->fetchColumn() === 1);
    ok('Bob (not ticked) still cannot', empty($http('api/watchtower/extension_keys.php', $sb, ['action' => 'connect'])['json']['key']));

    echo "\nA personal key\n";
    $r = $dash($key, '?scope=mine');
    ok('opens Alice\'s summary', $r['code'] === 200 && ($r['json']['key_kind'] ?? '') === 'personal' && !isset($r['json']['legacy_key_until']), $r['body']);
    ok('...for Mine, as the extension asked', ($r['json']['scope'] ?? '') === 'mine');
    ok('...a scope it does not know means everything', ($dash($key, '?scope=nonsense')['json']['scope'] ?? '') === 'all');
    // The extension's own cards (stage 4-5): described by the server, linked, plain text.
    $cards = $r['json']['ext_cards'] ?? null;
    $byId = is_array($cards) ? array_column($cards, null, 'id') : [];
    ok('the server describes the cards', is_array($cards) && count($cards) >= 5, is_array($cards) ? count($cards) : 'none');
    ok('...each with a title, a dot and a link into FreeITSM', $cards && !array_filter($cards, fn($c) => empty($c['title']) || !in_array($c['dot'] ?? '', ['red', 'amber', 'green'], true) || empty($c['link'])), $cards);
    ok('...Tickets: an open count that opens the ticket list', isset($byId['tickets']) && ($byId['tickets']['metrics'][0]['link'] ?? '') === 'tickets/', $byId['tickets'] ?? null);
    ok('...a ticket status number opens that status', isset($byId['tickets']) && (bool)array_filter($byId['tickets']['metrics'], fn($m) => str_starts_with((string)$m['link'], 'tickets/?status_id=')));
    $flat = json_encode($cards);
    ok('...no HTML in any text', !preg_match('/<\/?(strong|span|a|b)\b/i', $flat));
    ok('...links are paths, never another site', !preg_match('#"link":"(https?:|//|javascript:)#i', $flat));
    ok('the About panel: version, who, scope', !empty($r['json']['about']['freeitsm_version']) && ($r['json']['about']['analyst'] ?? '') === 'ZZ alice' && ($r['json']['about']['scope'] ?? '') === 'mine', $r['json']['about'] ?? null);
    ok('...Talk icon not offered when Talk is not on for them', ($r['json']['about']['talk'] ?? null) === false);
    // The bell: the same read as the header's bell, for a personal key only.
    $conn->prepare("INSERT INTO notifications (analyst_id, event_type, entity_type, entity_id, entity_ref, title, body, created_datetime, updated_datetime)
                    VALUES (?, 'ticket.assigned', 'ticket', 999999, 'ZZ-REF', 'ZZ <b>bell</b> title', 'ZZ bell body', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$alice]);
    $b = $dash($key, '?scope=mine')['json']['bell'] ?? null;
    ok('the bell: unread count and the item, as FreeITSM\'s bell has it', is_array($b) && (int)$b['unread'] >= 1 && ($b['items'][0]['title'] ?? '') === 'ZZ bell title' && !empty($b['items'][0]['unread']), $b);
    ok('...its link a path into FreeITSM', ($b['items'][0]['link'] ?? '') === 'tickets/?ticket_id=999999', $b['items'][0] ?? null);
    $conn->exec("UPDATE notifications SET read_datetime = UTC_TIMESTAMP() WHERE analyst_id = $alice");
    ok('...read ones show as read and leave the count', ($dash($key, '?scope=mine')['json']['bell']['unread'] ?? -1) === 0);
    ok('a shared key never shows a bell (it would be its maker\'s)', !array_key_exists('bell', $dash($sharedKey)['json'] ?? ['bell' => 1]) || $dash($sharedKey)['code'] !== 200);
    $talkWas = extSetting($conn, 'talk_enabled');
    try {
        extSetSetting($conn, 'talk_enabled', '1');
        $conn->exec("UPDATE analysts SET talk_access = 1 WHERE id = $alice");
        ok('...offered once Talk is on for them', ($dash($key, '?scope=mine')['json']['about']['talk'] ?? null) === true);
    } finally {
        $conn->exec("UPDATE analysts SET talk_access = 0 WHERE id = $alice");
        $setOrDelete('talk_enabled', $talkWas);
    }
    $conn->prepare("INSERT INTO user_preferences (analyst_id, preference_key, preference_value) VALUES (?, 'interface_language', 'de')")->execute([$alice]);
    $de = $dash($key, '?scope=mine')['json']['ext_cards'] ?? [];
    $deT = array_column($de, null, 'id');
    $titles = fn(array $cs) => implode('|', array_column($cs, 'title'));
    ok('...in the reader\'s own language (German)', $de && $titles($de) !== $titles($cards) && count($de) === count($cards), [$titles($de), $titles($cards)]);
    $conn->prepare("DELETE FROM user_preferences WHERE analyst_id = ? AND preference_key = 'interface_language'")->execute([$alice]);
    ok('Preferences lists it for Alice', count($http('api/watchtower/extension_keys.php', $sa)['json']['keys'] ?? []) === 1);
    ok('...and not for Bob', count($http('api/watchtower/extension_keys.php', $sb)['json']['keys'] ?? [1]) === 0);
    $conn->exec("UPDATE extension_keys SET rate_window = '" . gmdate('Y-m-d H:i:00') . "', rate_count = 100000 WHERE analyst_id = $alice");
    ok('the per-minute limit applies', $dash($key)['code'] === 429);
    $conn->exec("UPDATE extension_keys SET rate_count = 0, rate_window = NULL WHERE analyst_id = $alice");
    $conn->exec("UPDATE analysts SET extension_access = 0 WHERE id = $alice");
    ok('no longer allowed: refused at the next request', $dash($key)['code'] === 403);
    $setOrDelete(EXT_POLICY_SETTING, 'anyone');
    ok('policy Anyone with Watchtower: works again', $dash($key)['code'] === 200);
    ok('...and Bob can connect too', (bool)preg_match('/^fext_/', (string)($http('api/watchtower/extension_keys.php', $sb, ['action' => 'connect'])['json']['key'] ?? '')));
    $setOrDelete(EXT_POLICY_SETTING, 'nobody');
    ok('policy Nobody: refused', $dash($key)['code'] === 403);
    $setOrDelete(EXT_POLICY_SETTING, 'anyone');
    $conn->exec("UPDATE analysts SET is_active = 0 WHERE id = $alice");
    ok('Alice deactivated: refused', $dash($key)['code'] === 403);
    $conn->exec("UPDATE analysts SET is_active = 1 WHERE id = $alice");
    $id = (int)$conn->query("SELECT id FROM extension_keys WHERE analyst_id = $alice AND active = 1")->fetchColumn();
    ok('Bob cannot remove Alice\'s key', empty($http('api/watchtower/extension_keys.php', $sb, ['action' => 'revoke', 'id' => $id])['json']['revoked']) && $dash($key)['code'] === 200);
    $r = $http('api/watchtower/extension_keys.php', $sa, ['action' => 'revoke', 'id' => $id]);
    ok('Alice removes it in Preferences', !empty($r['json']['revoked']));
    $r = $dash($key);
    ok('...and it is refused, saying to Connect', $r['code'] === 403 && str_contains($r['json']['error'] ?? '', 'Connect'), $r['body']);

    echo "\nThe Connect page\n";
    $ret = 'chrome-extension://okhdbabgfimeikcmfcnkhdoncifpinjl/connected.html';
    $st = str_repeat('a1', 16);
    $p = $http('watchtower/connect.php?return=' . urlencode($ret) . '&state=' . $st . '&browser=Chrome', $sa);
    ok('from the published extension: Allow, no warning', $p['code'] === 200 && str_contains($p['body'], 'id="xcAllow"') && !str_contains($p['body'], 'xcUnknownExt'), $p['code']);
    $p = $http('watchtower/connect.php?return=' . urlencode('chrome-extension://abcdefghijklmnopabcdefghijklmnop/connected.html') . '&state=' . $st, $sa);
    ok('another extension: Allow, with a warning naming it', str_contains($p['body'], 'xcUnknownExt') && str_contains($p['body'], 'abcdefghijklmnopabcdefghijklmnop'));
    $p = $http('watchtower/connect.php?return=' . urlencode('https://evil.example/connected.html') . '&state=' . $st, $sa);
    ok('a web page as the return: refused, no Allow', str_contains($p['body'], 'xcBadLink') && !str_contains($p['body'], 'id="xcAllow"'));
    ok('no state: refused', str_contains($http('watchtower/connect.php?return=' . urlencode($ret), $sa)['body'], 'xcBadLink'));
    $setOrDelete(EXT_POLICY_SETTING, 'allowed');
    $p = $http('watchtower/connect.php?return=' . urlencode($ret) . '&state=' . $st, $sb);
    ok('someone not allowed: told so, no Allow', str_contains($p['body'], 'xcNotAllowed') && !str_contains($p['body'], 'id="xcAllow"'));
    $p = $http('watchtower/connect.php?return=' . urlencode($ret) . '&state=' . $st);
    ok('signed out: sent to sign in', in_array($p['code'], [301, 302, 303], true), $p['code']);

    echo "\nThe record\n";
    $logs = $conn->query("SELECT log_type FROM system_logs WHERE id > $logFrom AND log_type LIKE 'extension\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    ok('connections, removals and the policy are logged', in_array('extension_connected', $logs, true) && in_array('extension_revoked', $logs, true) && in_array('extension_policy', $logs, true), $logs);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) $setOrDelete($k, $v);
    foreach ($made['analysts'] as $id) {
        $conn->prepare('DELETE FROM extension_keys WHERE analyst_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM user_preferences WHERE analyst_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM notifications WHERE analyst_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM system_logs WHERE analyst_id = ? AND id > ?')->execute([$id, $logFrom]);
    }
    $conn->prepare("DELETE FROM system_logs WHERE log_type LIKE 'extension\\_%' AND id > ?")->execute([$logFrom]);
    foreach ($made['apikeys'] as $id) { $conn->prepare('DELETE FROM api_rate_limits WHERE apikey_id = ?')->execute([$id]); $conn->prepare('DELETE FROM apikeys WHERE id = ?')->execute([$id]); }
    foreach ($made['analysts'] as $id) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]);
    foreach ($sessions as $f) @unlink($f);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
