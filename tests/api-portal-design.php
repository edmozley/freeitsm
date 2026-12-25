<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * System -> Portal home page's endpoint (api/system/portal_design.php, GH #604 stage 2),
 * over HTTP.
 *
 *   FREEITSM_TEST_URL=http://localhost/<test install> php tests/api-portal-design.php   (a TEST install, never a real one)
 *
 * What it proves:
 *   - administrators only: a non-administrator gets 403 on read and on save;
 *   - a company that does not exist is refused (nothing stored for it);
 *   - a design the model refuses comes back with its reasons, and nothing is stored;
 *   - save, read back (stored, the heading kept), what a company without its own
 *     design inherits (the default once one is stored), and remove;
 *   - System -> Portal home page itself loads for an administrator and sends a
 *     non-administrator away.
 *
 * Writes, and removes in a finally block: a design for one real company and the
 * default design (put back exactly as they were); a ZZ non-administrator analyst.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/portal_designer.php';

$pass = 0; $fail = 0;
/**
 * Records and prints one PASS or FAIL line.
 *
 * @param string $what  what is being checked, in a few words
 * @param bool $cond  true when the check passed
 * @param string $detail  shown after a failure - the values that disagreed
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/**
 * One HTTP call as an analyst, with a session file written for it (and removed).
 * Returns [status code, body].
 */
function call(string $path, int $analystId, bool $admin, ?array $json = null): array {
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    $sid = 'zzpd' . bin2hex(random_bytes(8));
    $token = bin2hex(random_bytes(16));
    $dir = getenv('FREEITSM_SESS_DIR') ?: rtrim((string)ini_get('session.save_path'), '/\\');
    file_put_contents("$dir/sess_$sid", 'analyst_id|i:' . $analystId . ';is_admin|i:' . ($admin ? 1 : 0) . ';csrf_token|s:32:"' . $token . '";');
    $ch = curl_init("$base/$path");
    $headers = ["Cookie: PHPSESSID=$sid", "X-CSRF-Token: $token"];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false];
    if ($json !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($json);
        $headers[] = 'Content-Type: application/json';
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $out = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    @unlink("$dir/sess_$sid");
    return [$code, $out];
}
function j(array $r): array { return json_decode($r[1], true) ?: ['raw' => substr($r[1], 0, 200)]; }

echo "\nSystem -> Portal home page - the endpoint (GH #604, stage 2)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
echo "  database: $db\n";
if (!preg_match('/test/i', $db)) { echo "  STOP  this test stores portal designs; run it only on a test install\n"; exit(1); }
if (!getenv('FREEITSM_TEST_URL')) { echo "  SKIP  set FREEITSM_TEST_URL to the install that uses this database\n"; exit(0); }
if (!portalDesignReady($conn)) { echo "  STOP  run Database Verification first\n"; exit(1); }

$API = 'api/system/portal_design.php';
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$company = (int)$conn->query("SELECT id FROM tenants ORDER BY id LIMIT 1")->fetchColumn();
$ghost = (int)$conn->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM tenants")->fetchColumn();
$defaultBefore = portalDesignLoad($conn, 0);
$companyBefore = $company ? portalDesignLoad($conn, $company) : null;
$plain = 0;
try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, created_datetime) VALUES ('zz-pd-plain', '', 'ZZ PD Plain', 'zz-pd-plain@example.invalid', 1, 0, UTC_TIMESTAMP())")->execute();
    $plain = (int)$conn->lastInsertId();

    echo "\nAdministrators only\n";
    [$code] = call("$API?tenant=0", $plain, false);
    ok('a non-administrator cannot read a design (403)', $code === 403, "HTTP $code");
    [$code] = call($API, $plain, false, ['action' => 'save', 'tenant' => 0, 'design' => portalDesignTemplate('cards')]);
    ok('a non-administrator cannot save one (403)', $code === 403 && portalDesignLoad($conn, 0) == $defaultBefore, "HTTP $code");

    echo "\nReading\n";
    portalDesignDelete($conn, 0);
    $g = j(call("$API?tenant=0", $admin, true));
    ok('the default with nothing stored: the Appearance template, marked as such',
        !empty($g['success']) && $g['stored'] === false && $g['inherits'] === 'template' && isset($g['templates']['classic'], $g['templates']['cards'], $g['layouts']['two_one'], $g['widgets']['tickets']), substr(json_encode($g), 0, 200));
    $g = j(call("$API?tenant=$ghost", $admin, true));
    ok('a company that does not exist is refused', empty($g['success']) && ($g['error'] ?? '') === 'Unknown company', json_encode($g));

    echo "\nSaving\n";
    $bad = portalDesignTemplate('cards');
    $bad['sections'][1]['columns'][0][] = portalDesignWidget('status');   // status twice
    $s = j(call($API, $admin, true, ['action' => 'save', 'tenant' => 0, 'design' => $bad]));
    ok('a design with a widget twice is refused, with the reason', empty($s['success']) && stripos(implode(' ', $s['errors'] ?? []), 'twice') !== false, json_encode($s));
    ok('and nothing is stored', portalDesignLoad($conn, 0) === null);
    $s = j(call($API, $admin, true, ['action' => 'save', 'tenant' => $ghost, 'design' => portalDesignTemplate('cards')]));
    ok('nothing is saved for a company that does not exist', empty($s['success']) && portalDesignLoad($conn, $ghost) === null, json_encode($s));
    $good = portalDesignTemplate('cards');
    $good['sections'][2]['columns'][0][0]['title'] = 'ZZ Your calls';
    $s = j(call($API, $admin, true, ['action' => 'save', 'tenant' => 0, 'design' => $good]));
    ok('a good design is stored as the default', !empty($s['success']) && ($d = portalDesignLoad($conn, 0)) && $d['look'] === 'cards', json_encode($s));
    $g = j(call("$API?tenant=0", $admin, true));
    ok('reading it back: stored, the heading kept', !empty($g['stored']) && ($g['design']['sections'][2]['columns'][0][0]['title'] ?? '') === 'ZZ Your calls');
    if ($company) {
        portalDesignDelete($conn, $company);
        $g = j(call("$API?tenant=$company", $admin, true));
        ok('a company without its own design inherits the stored default', $g['stored'] === false && $g['inherits'] === 'default'
            && ($g['design']['sections'][2]['columns'][0][0]['title'] ?? '') === 'ZZ Your calls', substr(json_encode($g), 0, 200));
        $s = j(call($API, $admin, true, ['action' => 'save', 'tenant' => $company, 'design' => portalDesignTemplate('classic')]));
        ok("the company's own design is stored", !empty($s['success']) && portalDesignLoad($conn, $company)['look'] === 'classic');
        $s = j(call($API, $admin, true, ['action' => 'remove', 'tenant' => $company]));
        ok("removing it falls back to the default", !empty($s['success']) && portalDesignLoad($conn, $company) === null);
    }
    $s = j(call($API, $admin, true, ['action' => 'shuffle', 'tenant' => 0]));
    ok('an unknown action is refused', empty($s['success']));

    echo "\nThe page\n";
    [$code, $html] = call('system/portal-designer/', $admin, true);
    ok('System -> Portal home page loads for an administrator', $code === 200 && strpos($html, 'id="pdzCanvas"') !== false && strpos($html, 'portal-designer.js') !== false, "HTTP $code");
    [$code] = call('system/portal-designer/', $plain, false);
    ok('a non-administrator is sent away from it', $code === 302, "HTTP $code");
} finally {
    portalDesignDelete($conn, 0);
    if ($defaultBefore) portalDesignSave($conn, 0, $defaultBefore);
    if ($company) {
        portalDesignDelete($conn, $company);
        if ($companyBefore) portalDesignSave($conn, $company, $companyBefore);
    }
    portalDesignDelete($conn, $ghost);
    if ($plain) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$plain]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM analysts WHERE username = 'zz-pd-plain'")->fetchColumn();
    ok('nothing left behind, the designs as they were', $left === 0
        && (portalDesignLoad($conn, 0) === null) === ($defaultBefore === null));
}

echo "\n" . str_repeat('=', 70) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
