<?php
/**
 * The email-first sign-in router (api/auth/resolve_login.php) answers from the
 * address's DOMAIN, never from the one account - so it tells nobody which addresses
 * exist or which sign in with a provider.
 *
 *   1. A domain whose accounts all use one provider: a real account and a made-up
 *      address there get the SAME answer - that provider (without the rule: the
 *      made-up one got the password form, which gave the real one away).
 *   2. A mixed domain (one account assigned, one not): every address gets the
 *      password form; the provider buttons on the page are the way in for the
 *      assigned one.
 *   3. The self-service portal only, for now (see the note in the test body).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   php tests/login-router-domain.php      (from the prtest folder)
 * Everything it makes is tagged zzlr and removed; sso_enabled is put back.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
$route = function (string $email, string $portal) use ($base): array {
    $ch = curl_init("$base/api/auth/resolve_login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'portal' => $portal]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: FreeITSM-test/1.0 (login-router-domain)', 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)]]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

$tag = 'zzlr' . bin2hex(random_bytes(3));
$s = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'sso_enabled'"); $was = $s->fetchColumn();
$prov = 0; $users = []; $analysts = [];
try {
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('sso_enabled', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES (?, 'oidc', 'https://idp.example.invalid', 'zz', 1)")->execute(["$tag IdP"]);
    $prov = (int)$conn->lastInsertId();
    $one = "$tag-one.test"; $mixed = "$tag-mixed.test";

    // The portal only: the analyst sign-in still routes the one account (a provider hidden from
    // its buttons has no other way in) - that is a decision still to make, see resolve_login.php.
    foreach (['self-service' => 'users'] as $portal => $table) {
        echo "\n$portal\n" . str_repeat('=', 60) . "\n";
        $add = function (string $email, ?int $pid) use ($conn, $table, $tag, &$users, &$analysts) {
            if ($table === 'users') {
                $conn->prepare("INSERT INTO users (email, display_name, is_active, auth_provider_id) VALUES (?, 'ZZ', 1, ?)")->execute([$email, $pid]);
                $users[] = (int)$conn->lastInsertId();
            } else {
                $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, auth_provider_id) VALUES (?, 'x', 'ZZ', ?, 1, ?)")->execute([$tag . count($analysts), $email, $pid]);
                $analysts[] = (int)$conn->lastInsertId();
            }
        };
        $p = $portal === 'analyst' ? 'a' : 'u';
        $add("$p.real@$one", $prov);
        $real = $route("$p.real@$one", $portal);
        $made = $route("$p.made-up@$one", $portal);
        check('one-provider domain: the real account goes to its provider', ($real['mode'] ?? '') === 'sso' && (int)($real['provider_id'] ?? 0) === $prov, json_encode($real));
        check('...and a made-up address there gets the SAME answer (without the rule: the password form)', $made === $real, json_encode($made));

        $add("$p.pinned@$mixed", $prov);
        $add("$p.local@$mixed", null);
        $a = $route("$p.pinned@$mixed", $portal); $b = $route("$p.local@$mixed", $portal); $c = $route("$p.made-up@$mixed", $portal);
        check('mixed domain: the assigned account, the local one and a made-up one all get the same answer', $a === $b && $b === $c, json_encode([$a, $b, $c]));
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($was === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'sso_enabled'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'sso_enabled'")->execute([$was]);
    foreach ($users as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($analysts as $id) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    if ($prov) $conn->prepare("DELETE FROM auth_providers WHERE id = ?")->execute([$prov]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
