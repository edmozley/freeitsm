<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP sign-in never builds its addresses from the request's Host header
 * (mcpOAuthBase() in includes/mcp_oauth.php, via publicTrustedBaseUrl()).
 *
 *   - sign-in on, no public web address set, a request with a forged Host: the discovery
 *     documents are not served (without the rule: served, every endpoint on the forged host);
 *   - the same request on an address an administrator has used: served, on that address;
 *   - with a public web address set, a forged Host still gets that address;
 *   - the "an AI app was connected" email's link follows the same rule (in-process).
 *
 * Run against the test install only:
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   php tests/mcp-oauth-host.php      (from the prtest folder)
 * The settings it changes are put back.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp_oauth.php';
require_once 'includes/public_url.php';
$conn = connectToDatabase();
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($url === '') { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }
if (!mcpOAuthReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
$meta = function (?string $host) use ($url): array {
    $ch = curl_init("$url/api/oauth/metadata.php");
    $h = $host !== null ? ["Host: $host"] : [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h]);
    $b = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($b, true) ?: []];
};

$keys = array_merge(array_keys(MCP_OAUTH_DEFAULTS), ['public_base_url']);
$was = [];
foreach ($keys as $k) { $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $was[$k] = $s->fetchColumn(); }
$set = function (string $k, $v) use ($conn) {
    if ($v === null || $v === false) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$evil = 'attacker.example.invalid';
try {
    foreach (MCP_OAUTH_DEFAULTS as $k => $v) $set($k, $v);
    $set('mcp_oauth_enabled', '1');
    $set('public_base_url', null);

    echo "\nNo public web address set\n" . str_repeat('=', 60) . "\n";
    [$s, $md] = $meta($evil);
    check('a forged Host gets no discovery document (without the rule: served, pointing at the forged host)', $s === 404 && !str_contains(json_encode($md), $evil), "status $s " . json_encode($md));
    [$s, $md] = $meta(null);
    $host = parse_url($url, PHP_URL_HOST);
    check('POSITIVE CONTROL: the address an administrator uses gets it, on that address', $s === 200 && str_contains((string)($md['authorization_endpoint'] ?? ''), "//$host"), "status $s " . json_encode($md));

    echo "\nA public web address set\n" . str_repeat('=', 60) . "\n";
    $set('public_base_url', 'https://itsm.example.invalid');
    [$s, $md] = $meta($evil);
    check('a forged Host still gets the configured address, never its own', $s === 200 && str_starts_with((string)($md['token_endpoint'] ?? ''), 'https://itsm.example.invalid') && !str_contains(json_encode($md), $evil), "status $s " . json_encode($md));

    echo "\nThe address the connected-app email links to\n" . str_repeat('=', 60) . "\n";
    $set('public_base_url', null);
    publicBaseUrlForget();
    $_SERVER['HTTP_HOST'] = $evil; $_SERVER['REQUEST_SCHEME'] = 'https';
    $_SERVER['HTTPS'] = 'on';
    check('with a forged Host over HTTPS and no address set, there is no address to link to (without the rule: https://' . $evil . '/)', mcpOAuthBase() === '', mcpOAuthBase());
    check('...so sign-in counts as off, and nothing is advertised on the forged host (without the rule: on)', !mcpOAuthEnabled($conn));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($was as $k => $v) $set($k, $v);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
