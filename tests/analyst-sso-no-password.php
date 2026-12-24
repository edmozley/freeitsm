<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #602: a new analyst who signs in with single sign-on needs no password.
 * Proved through the real endpoint (api/tickets/save_analyst.php) as a forged admin:
 *
 *   - single sign-on, no password -> created, with a random password nobody knows
 *   - local sign-in, no password -> refused (POSITIVE CONTROL: the rule still exists)
 *   - Follow team, no password -> refused (the team may sign in with a password)
 *   - a sign-in method that does not exist, no password -> refused
 *   - single sign-on WITH a password -> that password is kept
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_URL=http://localhost/freeitsm-prtest/ php tests/analyst-sso-no-password.php
 *
 * Writes analysts and one sign-in provider, all named ZZ, removed in the finally block.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== DB_NAME) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test creates analysts.\n");
}

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$base = rtrim(getenv('FREEITSM_URL') ?: 'http://localhost/' . basename(dirname(__DIR__)) . '/', '/') . '/';
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: (ini_get('session.save_path') ?: 'c:/wamp64/tmp'), '/\\');
$tag = 'zz' . bin2hex(random_bytes(3));
$providerId = 0;
$sid = 'zz602' . bin2hex(random_bytes(5));

try {
    $adminId = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $tok = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|' . serialize($adminId) . 'analyst_name|' . serialize('ZZ test') . 'is_admin|' . serialize(1) . 'csrf_token|' . serialize($tok));

    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id) VALUES (?, 'oidc', 'https://zz.example/', ?)")
         ->execute(["ZZ SSO $tag", "zz-$tag"]);
    $providerId = (int)$conn->lastInsertId();

    $save = function (array $body) use ($base, $sid, $tok): array {
        $ch = curl_init($base . 'api/tickets/save_analyst.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_COOKIE => 'PHPSESSID=' . $sid,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok]]);
        $raw = (string)curl_exec($ch);
        return json_decode($raw, true) ?: ['raw' => $raw];
    };
    $new = fn(string $who, array $extra) => $save(['username' => "$tag-$who", 'full_name' => "ZZ $who", 'email' => "$tag-$who@example.invalid",
                                                   'is_active' => true, 'auth_follow_team' => 0] + $extra);
    $row = function (string $who) use ($conn, $tag) {
        $st = $conn->prepare("SELECT id, password_hash, auth_provider_id FROM analysts WHERE username = ?");
        $st->execute(["$tag-$who"]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };

    $r = $new('sso', ['auth_provider_id' => $providerId, 'password' => null]);
    $a = $row('sso');
    ok('single sign-on with no password: the analyst is created', !empty($r['success']) && $a && (int)$a['auth_provider_id'] === $providerId, json_encode($r));
    ok('... with a password hash nobody can guess (not blank, not an empty password)',
       $a && strlen((string)$a['password_hash']) > 20 && !password_verify('', $a['password_hash']));

    $r = $new('local', ['auth_provider_id' => null, 'password' => null]);
    ok('POSITIVE CONTROL: local sign-in with no password is still refused', empty($r['success']) && !$row('local'), json_encode($r));

    $r = $new('team', ['auth_provider_id' => null, 'auth_follow_team' => 1, 'password' => null]);
    ok('Follow team with no password is refused (the team may use a password)', empty($r['success']) && !$row('team'), json_encode($r));

    $r = $new('ghost', ['auth_provider_id' => 999999999, 'password' => null]);
    ok('a sign-in method that does not exist is refused', empty($r['success']) && !$row('ghost'), json_encode($r));

    $r = $new('ssopw', ['auth_provider_id' => $providerId, 'password' => 'a decent zz passphrase 602']);
    $a = $row('ssopw');
    ok('single sign-on WITH a password keeps that password', !empty($r['success']) && $a && password_verify('a decent zz passphrase 602', $a['password_hash']), json_encode($r));
} finally {
    $conn->prepare("DELETE FROM analysts WHERE username LIKE ?")->execute(["$tag-%"]);
    if ($providerId) $conn->prepare("DELETE FROM auth_providers WHERE id = ?")->execute([$providerId]);
    @unlink("$sessDir/sess_$sid");
    $left = (int)$conn->query("SELECT COUNT(*) FROM analysts WHERE username LIKE " . $conn->quote("$tag-%"))->fetchColumn();
    ok('nothing left behind', $left === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
