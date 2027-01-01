<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * REST writes ask what the screens ask (the services' mustManage()):
 *   cost centres and accounts - an administrator (System -> Cost centres / Accounts);
 *   Morning Checks checks      - Cap::MORNING_CHECKS_CHECKS;
 *   Service Status services   - Cap::SERVICE_STATUS_SERVICES.
 *
 * A key with write permission on the resource, issued to an analyst WITHOUT that gate, is
 * refused (without the rule: created); the same key for an administrator creates (positive
 * control).
 *
 * Run against the test install only:
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   php tests/rest-write-gates.php      (from the prtest folder)
 * ZZ analysts, keys and rows; removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
$post = function (string $path, string $key, array $body) use ($base): array {
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']]);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 200)]];
};

$tag = 'ZZRW' . bin2hex(random_bytes(3));
$made = ['analysts' => [], 'keys' => []];
$perms = json_encode(['cost_centres' => ['read', 'create'], 'accounts' => ['read', 'create'], 'morning_checks' => ['read', 'create'], 'services' => ['read', 'create']]);
try {
    $analyst = function (string $n, int $admin) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, ?, 1, 1)")
             ->execute([strtolower($tag) . $n, "ZZ $n", strtolower($tag) . ".$n@example.invalid", $admin]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $key = function (int $aid) use ($conn, $perms, &$made): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
             ->execute(['ZZ rw key', substr($k, 0, 12), hash('sha256', $k), $aid, $perms]);
        $made['keys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $plain = $key($analyst('plain', 0));
    $admin = $key($analyst('admin', 1));
    $cases = [
        ['cost centres (administrators)', '/cost-centres', ['code' => "$tag-CC", 'name' => "$tag cost centre"], "SELECT COUNT(*) FROM cost_centres WHERE name LIKE '$tag%'"],
        ['accounts (administrators)', '/accounts', ['code' => "$tag-AC", 'name' => "$tag account", 'kind' => 'expense'], "SELECT COUNT(*) FROM accounts WHERE name LIKE '$tag%'"],
        ['Morning Checks checks (Checks permission)', '/morning-checks/checks', ['name' => "$tag check"], "SELECT COUNT(*) FROM morningChecks_Checks WHERE CheckName LIKE '$tag%'"],
        ['Service Status services (Services permission)', '/service-status/services', ['name' => "$tag service"], "SELECT COUNT(*) FROM status_services WHERE name LIKE '$tag%'"],
    ];
    foreach ($cases as [$what, $path, $body, $count]) {
        [$s, $j] = $post($path, $plain, $body);
        check("$what: a key whose analyst lacks the gate is refused (without the rule: created)", $s === 403 && (int)$conn->query($count)->fetchColumn() === 0, "status $s " . json_encode($j));
        [$s, $j] = $post($path, $admin, $body);
        check("$what: POSITIVE CONTROL - an administrator's key creates", in_array($s, [200, 201], true) && (int)$conn->query($count)->fetchColumn() === 1, "status $s " . json_encode($j));
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (["DELETE FROM cost_centres WHERE name LIKE '$tag%'", "DELETE FROM accounts WHERE name LIKE '$tag%'", "DELETE FROM morningChecks_Checks WHERE CheckName LIKE '$tag%'", "DELETE FROM status_services WHERE name LIKE '$tag%'"] as $sql) {
        try { $conn->exec($sql); } catch (Throwable $e) { echo "  (cleanup: {$e->getMessage()})\n"; }
    }
    foreach ($made['keys'] as $id) { try { $conn->exec("DELETE FROM api_key_rate_limits WHERE api_key_id = $id"); } catch (Throwable $e) {} $conn->exec("DELETE FROM api_keys WHERE id = $id"); }
    foreach ($made['analysts'] as $id) $conn->exec("DELETE FROM analysts WHERE id = $id");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
