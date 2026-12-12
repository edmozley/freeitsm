<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The protections added for the Security overview (6.6.0), end to end over real HTTP:
 *
 *   - PORTAL SIGN-IN (includes/portal_login_guard.php): wrong passwords lock the identifier after
 *     max_failed_logins (the right password is then refused too, until the lock ends); an
 *     identifier nobody has locks the same way (no hint which accounts exist); an address trying
 *     unknown accounts is banned after max_ip_attempts; every attempt is in the login history
 *     with "portal": true; the right password clears the count (the control)
 *   - ALLOW LOCAL LOGIN off: a FreeITSM password signs in an administrator only (the break-glass)
 *   - ANALYST FORGOTTEN PASSWORD: the same per-address and per-account limits as the portal's,
 *     answered with the usual message
 *   - INVENTORY AGENT KEYS (includes/agent_keys.php): hashed by Database Verification, the old
 *     key still found, only 8 characters kept
 *   - SURVEY LINKS (includes/csat.php): an old plain link still works after the hashing; a link
 *     past csat_link_days is expired; 0 = never (the control)
 *
 * ZZ fixtures (a portal user, two analysts, an agent key, a survey row on an existing ticket,
 * settings) removed afterwards, with the rate-guard rows and log lines this run wrote.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/sign-in-hardening.php
 *
 * @wiki Security-Overview
 */
$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/agent_keys.php';
require_once 'includes/csat.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, $detail = ''): void { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; } }

/** One request; returns [status, location, body (decoded JSON when it is), cookies set]. */
function req(string $method, string $url, array $opt = []): array {
    $ch = curl_init($url);
    $hdr = [];
    $h = ['User-Agent: FreeITSM-test/1.0 (sign-in-hardening)', 'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)];
    if (!empty($opt['cookies'])) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($opt['cookies']), $opt['cookies']));
    if (isset($opt['json'])) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opt['json'])); }
    if (isset($opt['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opt['form']));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $h, CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdr) { $hdr[] = $l; return strlen($l); }]);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = ''; $set = [];
    foreach ($hdr as $l) {
        if (preg_match('/^Location:\s*(.+)$/i', $l, $m)) $loc = trim($m[1]);
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $l, $m)) $set[trim($m[1])] = urldecode($m[2]);
    }
    $j = json_decode($body, true);
    return [$status, $loc, is_array($j) ? $j : $body, $set];
}

$started = $conn->query('SELECT UTC_TIMESTAMP() - INTERVAL 2 SECOND')->fetchColumn();
$keys = ['max_failed_logins', 'lockout_duration_minutes', 'max_ip_attempts', 'min_ip_attempts', 'local_login_enabled', 'csat_link_days'];
$saved = [];
foreach ($keys as $k) { $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $saved[$k] = $v === false ? null : $v; }
$set = function (array $kv) use ($conn) { foreach ($kv as $k => $v) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]); };
$tag = 'zzsih' . bin2hex(random_bytes(3));
$password = 'Zz-' . bin2hex(random_bytes(8)) . '!9a';
$made = ['user' => 0, 'analysts' => [], 'apikey' => 0, 'csat' => 0];
$clearGuard = function () use ($conn, $tag) {
    $conn->exec("DELETE FROM rate_guard WHERE (scope IN ('portal_login', 'analyst_reset_ip') AND subject IN ('127.0.0.1', '::1')) OR subject LIKE '%$tag%'");
};

try {
    $clearGuard();
    $set(['max_failed_logins' => '3', 'lockout_duration_minutes' => '30', 'max_ip_attempts' => '3', 'min_ip_attempts' => '2']);

    echo "\nPortal sign-in\n" . str_repeat('=', 60) . "\n";
    $email = "$tag@example.test";
    $conn->prepare("INSERT INTO users (email, display_name, password_hash, created_at) VALUES (?, 'ZZ Portal Guard', ?, UTC_TIMESTAMP())")->execute([$email, password_hash($password, PASSWORD_DEFAULT)]);
    $made['user'] = (int)$conn->lastInsertId();
    $login = fn(string $id, string $pw) => req('POST', "$base/api/self-service/login.php", ['json' => ['identifier' => $id, 'password' => $pw]]);
    [$s, , $b] = $login($email, $password);
    check('the right password signs in (the control)', $s === 200 && !empty($b['success']), [$s, $b]);
    for ($i = 0; $i < 3; $i++) $login($email, 'wrong-' . $i);
    [$s, , $b] = $login($email, $password);
    check('after 3 wrong passwords the account is locked - even the right password is refused', $s === 429 && empty($b['success']) && str_contains((string)($b['error'] ?? ''), 'locked'), [$s, $b]);
    $conn->prepare("DELETE FROM rate_guard WHERE scope = 'portal_login_account' AND subject = ?")->execute([strtolower($email)]);
    [$s, , $b] = $login($email, $password);
    check('...and once the lock is over, the right password works again', $s === 200 && !empty($b['success']), [$s, $b]);
    for ($i = 0; $i < 3; $i++) $login("nobody-$tag@example.test", 'x');
    [$s, , $b] = $login("nobody-$tag@example.test", 'x');
    check('an identifier nobody has is locked the same way (no hint which accounts exist)', $s === 429, [$s, $b]);
    $clearGuard();
    for ($i = 0; $i < 3; $i++) $login("nobody$i-$tag@example.test", 'x');
    [$s, , $b] = $login($email, $password);
    check('an address that keeps trying unknown accounts is banned - even for a real one', $s === 429 && str_contains((string)($b['error'] ?? ''), 'network'), [$s, $b]);
    $clearGuard();
    $n = $conn->prepare("SELECT COUNT(*) FROM system_logs WHERE log_type = 'login' AND created_datetime >= ? AND details LIKE ? AND details LIKE '%\"portal\":true%'");
    $n->execute([$started, "%$tag%"]);
    check('every portal attempt is in the login history, marked as the portal', (int)$n->fetchColumn() >= 10);

    echo "\nAllow local login off\n" . str_repeat('=', 60) . "\n";
    foreach ([0, 1] as $admin) {
        $conn->prepare('INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, ?, ?, 1, ?, 1, 1)')
             ->execute(["$tag$admin", password_hash($password, PASSWORD_DEFAULT), "ZZ Local $admin", "$tag$admin@example.test", $admin]);
        $made['analysts'][$admin] = (int)$conn->lastInsertId();
        $conn->prepare("UPDATE analysts SET password_changed_datetime = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id = ?")->execute([$made['analysts'][$admin]]);
    }
    $signIn = function (string $user) use ($base, $password): array {
        [, , , $c0] = req('GET', "$base/auth/login.php");
        [$s, $loc, $body] = req('POST', "$base/auth/login.php", ['cookies' => $c0, 'form' => ['username' => $user, 'password' => $password]]);
        return [$s, $loc, $body];
    };
    [$s, $loc] = $signIn("{$tag}0");
    check('local login on: an analyst signs in with a password (the control)', $s === 302 && !str_contains($loc, 'login'), [$s, $loc]);
    $set(['local_login_enabled' => '0']);
    [$s, $loc, $body] = $signIn("{$tag}0");
    check('local login off: an analyst\'s FreeITSM password is refused', $s === 200 && is_string($body) && str_contains($body, 'switched off'), [$s, $loc]);
    [$s, $loc] = $signIn("{$tag}1");
    check('...but an administrator still gets in (the break-glass)', $s === 302 && !str_contains($loc, 'login'), [$s, $loc]);
    $set(['local_login_enabled' => $saved['local_login_enabled'] ?? '1']);

    echo "\nAnalyst forgotten password\n" . str_repeat('=', 60) . "\n";
    $reset = fn(string $id) => req('POST', "$base/api/auth/request_password_reset.php", ['json' => ['identifier' => $id]]);
    $who = "nobody-reset-$tag";
    for ($i = 0; $i < 3; $i++) $reset($who);
    $blocked = (int)$conn->query("SELECT COUNT(*) FROM rate_guard WHERE scope = 'analyst_reset_account' AND subject = " . $conn->quote($who) . " AND blocked_until > UTC_TIMESTAMP()")->fetchColumn();
    [$s, , $b] = $reset($who);
    check('3 requests for one account in an hour: it is held, and the answer is the usual message', $blocked === 1 && $s === 200 && !empty($b['success']) && str_contains((string)($b['message'] ?? ''), 'If an account'), [$blocked, $s, $b]);

    echo "\nInventory agent keys\n" . str_repeat('=', 60) . "\n";
    $raw = bin2hex(random_bytes(20));
    $conn->prepare('INSERT INTO apikeys (apikey, label, active) VALUES (?, ?, 1)')->execute([$raw, "ZZ $tag"]);
    $made['apikey'] = (int)$conn->lastInsertId();
    agentKeysHashExisting($conn);
    $row = $conn->query('SELECT apikey, apikey_hash FROM apikeys WHERE id = ' . $made['apikey'])->fetch(PDO::FETCH_ASSOC);
    check('Database Verification hashes an old key and keeps only 8 characters', $row['apikey'] === substr($raw, 0, 8) && $row['apikey_hash'] === hash('sha256', $raw), $row);
    $st = $conn->prepare('SELECT id FROM apikeys WHERE ' . agentKeyWhere($conn) . ' AND active = 1');
    $st->execute(agentKeyParams($conn, $raw));
    check('...and the old key is still found (agents keep reporting)', (int)$st->fetchColumn() === $made['apikey']);
    $st->execute(agentKeyParams($conn, substr($raw, 0, 8)));
    check('...while the 8 characters left are no key at all', $st->fetchColumn() === false);

    echo "\nSurvey links\n" . str_repeat('=', 60) . "\n";
    $ticket = (int)$conn->query('SELECT id FROM tickets WHERE deleted_datetime IS NULL ORDER BY id LIMIT 1')->fetchColumn();
    if ($ticket) {
        $tok = csatGenerateToken();
        $conn->prepare('INSERT INTO ticket_csat_responses (ticket_id, token, sent_datetime, created_at, token_is_hash) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)')->execute([$ticket, $tok]);
        $made['csat'] = (int)$conn->lastInsertId();
        $set(['csat_link_days' => '30']);
        csatHashExistingTokens($conn);
        $r = $conn->query('SELECT token, token_is_hash FROM ticket_csat_responses WHERE id = ' . $made['csat'])->fetch(PDO::FETCH_ASSOC);
        check('Database Verification stores the link as a hash', $r['token'] === hash('sha256', $tok) && (int)$r['token_is_hash'] === 1, $r);
        [$s, , $page] = req('GET', "$base/csat?token=$tok");
        check('...and the link already sent still opens the survey', $s === 200 && is_string($page) && !str_contains($page, 'isn’t valid') && !str_contains($page, 'expired'), $s);
        $conn->prepare('UPDATE ticket_csat_responses SET sent_datetime = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE id = ?')->execute([$made['csat']]);
        [$s, , $page] = req('GET', "$base/csat?token=$tok");
        check('a link sent 31 days ago has expired (30 days)', is_string($page) && str_contains($page, 'expired'), $s);
        $set(['csat_link_days' => '0']);
        [$s, , $page] = req('GET', "$base/csat?token=$tok");
        check('...and with 0 (never) it opens again (the control)', is_string($page) && !str_contains($page, 'expired') && !str_contains($page, 'isn’t valid'), $s);
    } else {
        check('a ticket to hang a survey on (none on this install)', false);
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $clearGuard();
    $conn->prepare("DELETE FROM rate_guard WHERE scope IN ('portal_login_account', 'analyst_reset_account') AND last_attempt >= ?")->execute([$started]);
    $conn->exec("DELETE FROM rate_guard WHERE scope = 'analyst_reset_ip' AND subject IN ('127.0.0.1', '::1')");
    if ($made['user']) $conn->exec('DELETE FROM users WHERE id = ' . $made['user']);
    foreach ($made['analysts'] as $a) {
        $conn->exec('DELETE FROM analyst_sessions WHERE analyst_id = ' . (int)$a);
        $conn->exec('DELETE FROM analysts WHERE id = ' . (int)$a);
    }
    if ($made['apikey']) $conn->exec('DELETE FROM apikeys WHERE id = ' . $made['apikey']);
    if ($made['csat']) $conn->exec('DELETE FROM ticket_csat_responses WHERE id = ' . $made['csat']);
    $conn->prepare("DELETE FROM system_logs WHERE log_type IN ('login', 'password_reset') AND created_datetime >= ? AND details LIKE ?")->execute([$started, "%$tag%"]);
    foreach ($saved as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
}
echo "\n" . str_repeat('=', 60) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
