<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Five guards that went in together (6.6.1), each through its real code path:
 *
 *   1. Links with a secret in them (password resets, portal verification) are built
 *      only on an address FreeITSM trusts - never on the Host header the
 *      requester sent (includes/public_url.php publicTrustedBaseUrl()).
 *   2. The HTML sanitiser keeps a link only when its scheme is on an allow-list,
 *      after removing every control character a browser ignores
 *      (includes/html_sanitise.php sanitiseUrlSchemeAllowed()).
 *   3. SCORM course files are served by lms/play.php to the learner with a signed
 *      address, never from lms/content/; uploading a package is its own
 *      permission that "Manage the LMS" does not include.
 *   4. A webhook is never sent to link-local / metadata addresses, and only to
 *      this server or its own network when System -> Webhooks allows it
 *      (includes/webhook_delivery.php webhookCheckTarget()).
 *   5. api/contracts/get_contract_terms.php checks the contract's company.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/link-and-access-guards.php
 *
 * Everything it changes (settings, a ZZ contract, an analyst's company access, a
 * forged session) is put back in finally. Refuses to run unless config.php points
 * at FREEITSM_TEST_DATABASE.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/public_url.php';
require_once 'includes/html_sanitise.php';
require_once 'includes/webhook_delivery.php';
require_once 'includes/lms_content.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sids = [];
/** A forged signed-in session for an analyst; removed in finally. */
$session = function (int $analystId) use ($sessDir, &$sids): string {
    $sid = 'zzguard' . bin2hex(random_bytes(5));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_username|s:2:"zz";analyst_name|s:2:"ZZ";csrf_token|s:1:"x";');
    $sids[] = $sid;
    return $sid;
};
/** One request to the test install. Returns [status, body, headers]. */
$http = function (string $method, string $path, ?string $sid = null, $body = null, array $extra = []) use ($base): array {
    $ch = curl_init($base . $path);
    $h = array_merge(['X-CSRF-Token: x', 'Sec-Fetch-Site: same-origin'], $extra);
    if ($sid) $h[] = 'Cookie: PHPSESSID=' . $sid;
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_PATH_AS_IS => true];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $h[] = 'Content-Type: application/json'; $o[CURLOPT_POSTFIELDS] = json_encode($body); }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $hs), substr($raw, 0, $hs)];
};
$setting = function (string $key, ?string $value) use ($conn): void {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$key]);
    if ($value !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $value]);
};

$savedKeys = ['public_base_url', 'messaging_public_base_url', 'public_known_origins', WEBHOOK_LOCAL_SETTING];
$saved = [];
foreach ($savedKeys as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $saved[$k] = $v === false ? null : (string)$v;
}
$restoreAccess = null; $zzContract = 0; $zzTenants = [];

try {
    // ------------------------------------------------------------------ 1
    echo "1. Links with a secret in them\n";
    foreach (['public_base_url', 'messaging_public_base_url', 'public_known_origins'] as $k) $setting($k, null);
    $_SERVER['HTTP_HOST'] = 'attacker.example';
    check('no address configured or remembered: no link at all (not the Host header)', publicTrustedBaseUrl($conn) === '', publicTrustedBaseUrl($conn));

    $_SERVER['HTTP_HOST'] = 'desk.test';
    publicOriginRemember($conn, 0);
    check('a non-administrator (id 0) is never remembered', publicKnownOrigins($conn) === []);
    publicOriginRemember($conn, $admin);
    check('an administrator on a normal page is remembered', publicKnownOrigins($conn) === ['http://desk.test'], json_encode(publicKnownOrigins($conn)));
    check('a request on that host gets a link on it',
          publicTrustedBaseUrl($conn) === 'http://desk.test' . rtrim(BASE_URL, '/'), publicTrustedBaseUrl($conn));
    $_SERVER['HTTP_HOST'] = 'attacker.example';
    check('a request with a forged Host still gets no link', publicTrustedBaseUrl($conn) === '');
    $_SERVER['HTTP_HOST'] = 'desk.test.attacker.example';
    check('a host that only starts with the remembered one gets no link', publicTrustedBaseUrl($conn) === '');

    $setting('public_base_url', 'https://service.example.org/help');
    $_SERVER['HTTP_HOST'] = 'attacker.example';
    check('the configured address always wins', str_starts_with(publicTrustedBaseUrl($conn), 'https://service.example.org/help'), publicTrustedBaseUrl($conn));
    unset($_SERVER['HTTP_HOST']);

    // Through the real endpoint: a forged Host must never reach the email log.
    $setting('public_base_url', null);
    $setting('public_known_origins', null);
    $who = $conn->query("SELECT username FROM analysts WHERE is_active = 1 AND email LIKE '%@%' ORDER BY id LIMIT 1")->fetchColumn();
    $before = (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM email_send_log")->fetchColumn();
    [$code, $body] = $http('POST', '/api/auth/request_password_reset.php', null, ['identifier' => (string)$who], ['Host: attacker.example']);
    $rows = $conn->query("SELECT status, error_message FROM email_send_log WHERE id > $before AND route = 'password_reset'")->fetchAll(PDO::FETCH_ASSOC);
    $leak = (int)$conn->query("SELECT COUNT(*) FROM email_send_log WHERE id > $before AND (error_message LIKE '%attacker.example%' OR subject LIKE '%attacker.example%')")->fetchColumn();
    check('the reset endpoint with a forged Host sends no link (' . ($rows ? $rows[0]['status'] : 'no mailbox here') . ')',
          $leak === 0 && (!$rows || $rows[0]['status'] !== 'sent'), $code . ' ' . substr($body, 0, 160));

    // ------------------------------------------------------------------ 2
    echo "2. The HTML sanitiser's link check\n";
    $href = fn(string $h) => sanitiseUserHtml('<p><a href="' . $h . '">x</a></p>');
    check('&#1;javascript: leaves nothing runnable (the control character a browser ignores)', !str_contains(strtolower($href('&#1;javascript:alert(1)')), 'javascript'), $href('&#1;javascript:alert(1)'));
    check('the check itself strips control characters first', !sanitiseUrlSchemeAllowed("\x01javascript:alert(1)") && !sanitiseUrlSchemeAllowed(" \x0Bjavascript:x"));
    check('java&#9;script: is removed', !str_contains($href('java&#9;script:alert(1)'), 'href='));
    check('vbscript: and data: are removed', !str_contains($href('vbscript:x') . $href('data:text/html,x'), 'href='));
    check('an unknown scheme is removed', !str_contains($href('foo:bar'), 'href='));
    check('https, mailto and a relative link are kept',
          str_contains($href('https://example.com/a'), 'href="https://example.com/a"')
          && str_contains($href('mailto:a@example.com'), 'href="mailto:a@example.com"')
          && str_contains($href('/tickets/?id=3'), 'href="/tickets/?id=3"'));
    $js = (string)file_get_contents('assets/js/safe-html.js');
    check('the browser copy uses the same allow-list (safeHtmlUrlAllowed, control characters stripped)',
          str_contains($js, 'function safeHtmlUrlAllowed') && str_contains($js, '\u0000-\u0020') && !str_contains($js, "indexOf('javascript:') === 0"));

    // ------------------------------------------------------------------ 3
    echo "3. SCORM course files\n";
    $courseDir = (int)(array_values(array_filter(array_map('basename', glob('lms/content/*', GLOB_ONLYDIR) ?: []), 'ctype_digit'))[0] ?? 0);
    $any = $courseDir ? (array_values(array_filter(glob("lms/content/$courseDir/*") ?: [], 'is_file'))[0] ?? '') : '';
    if ($any === '') {
        echo "  (no course files on this install - the serving checks are skipped)\n";
    } else {
        $name = basename($any);
        [$c] = $http('GET', "/lms/content/$courseDir/" . rawurlencode($name));
        check('lms/content/ is not served to the web any more', $c === 403 || $c === 404, (string)$c);
        $tok = lmsContentToken(LmsLearner::analyst($admin), $courseDir);
        [$c, , $h] = $http('GET', "/lms/play.php/$tok/" . rawurlencode($name));
        check('lms/play.php serves it with a signed address', $c === 200 && stripos($h, 'X-Content-Type-Options: nosniff') !== false, (string)$c);
        [$c] = $http('GET', '/lms/play.php/' . substr($tok, 0, -1) . (substr($tok, -1) === 'a' ? 'b' : 'a') . '/' . rawurlencode($name));
        check('a tampered signature is refused', $c === 403, (string)$c);
        $old = 'a' . $admin . 'c' . $courseDir . 'e' . (time() - 10);
        [$c] = $http('GET', "/lms/play.php/{$old}s" . lmsContentSign($old) . '/' . rawurlencode($name));
        check('an expired address is refused', $c === 403, (string)$c);
        [$c] = $http('GET', "/lms/play.php/$tok/..%2F..%2F..%2Fconfig.php");
        check('a path that climbs out of the course is refused', $c === 404, (string)$c);
    }
    $expandedManage = capExpandUmbrellas([capKey(Cap::LMS_MANAGE)]);
    check('"Manage the LMS" does NOT include uploading a SCORM package', !in_array(capKey(Cap::LMS_SCORM_UPLOAD), $expandedManage, true));
    check('...but still includes the rest of the module', in_array(capKey(Cap::LMS_TESTS), $expandedManage, true));
    check('administrators can upload', analystHasCapability($conn, $admin, Cap::LMS_SCORM_UPLOAD));
    $courses = (string)file_get_contents('api/lms/courses.php');
    check('the upload endpoint asks for the upload permission', str_contains($courses, 'requireCapabilityJson(Cap::LMS_SCORM_UPLOAD)'));

    // ------------------------------------------------------------------ 4
    echo "4. Webhook addresses\n";
    foreach (['127.0.0.1', '10.1.2.3', '172.20.0.5', '192.168.1.1', '::1', '::ffff:127.0.0.1', 'fd12::1'] as $ip) {
        check("$ip refused by default", webhookAddressRefusal($ip, false) !== null);
    }
    check('...and allowed when the own-network setting is on', webhookAddressRefusal('192.168.1.1', true) === null && webhookAddressRefusal('127.0.0.1', true) === null);
    foreach (['169.254.169.254', '0.0.0.0', 'fe80::1', 'fd00:ec2::254', '224.0.0.1'] as $ip) {
        check("$ip refused even with the setting on", webhookAddressRefusal($ip, true) !== null);
    }
    check('a public address is fine', webhookAddressRefusal('93.184.216.34', false) === null);
    [$why] = webhookCheckTarget('http://localhost:8080/x', false);
    check('a name that resolves to this server is refused', $why !== null, (string)$why);
    [$why, $pin] = webhookCheckTarget('http://93.184.216.34/hook', false);
    check('an allowed address is pinned for the send', $why === null && $pin === '93.184.216.34:80:93.184.216.34', (string)$pin);

    $setting(WEBHOOK_LOCAL_SETTING, null);
    $sid = $session($admin);
    [$c, $b] = $http('POST', '/api/workflow/webhook_test.php', $sid, ['preset' => 'custom', 'url' => 'http://127.0.0.1/', 'body' => '{"a":1}']);
    $j = json_decode($b, true) ?: [];
    check('Send test to 127.0.0.1 is refused before anything is sent',
          ($j['delivered'] ?? null) === false && str_contains((string)($j['response']['error'] ?? ''), 'Refused'), substr($b, 0, 200));

    // ------------------------------------------------------------------ 5
    echo "5. Contract terms and the company check\n";
    // It needs two companies besides Default to test a restriction; a single-company
    // install gets two ZZ companies for the run (removed in finally).
    $have = (int)$conn->query("SELECT COUNT(*) FROM tenants WHERE is_active = 1")->fetchColumn();
    for ($i = $have; $i < 3; $i++) {
        $conn->prepare("INSERT INTO tenants (name, is_active) VALUES (?, 1)")->execute(['ZZ guard company ' . bin2hex(random_bytes(3))]);
        $zzTenants[] = (int)$conn->lastInsertId();
    }
    if (!isMultiTenant($conn)) {
        echo "  (single company - skipped)\n";
    } else {
        $tenants = array_map('intval', $conn->query("SELECT id FROM tenants WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        $others = array_values(array_diff($tenants, [getDefaultTenantId($conn)]));
        $r = 0;
        foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 AND (is_admin = 0 OR is_admin IS NULL) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $cand) {
            if (analystCanAccessModule($conn, (int)$cand, 'contracts')) { $r = (int)$cand; break; }
        }
        if (count($others) < 2 || !$r) {
            echo "  (needs two companies besides Default and a non-admin with Contracts - skipped)\n";
        } else {
            [$mine, $theirs] = $others;
            $all  = (int)$conn->query("SELECT can_access_all_tenants FROM analysts WHERE id = $r")->fetchColumn();
            $rows = $conn->query("SELECT tenant_id FROM analyst_tenant_access WHERE analyst_id = $r")->fetchAll(PDO::FETCH_COLUMN);
            $restoreAccess = function () use ($conn, $r, $all, $rows) {
                $conn->prepare("UPDATE analysts SET can_access_all_tenants = ? WHERE id = ?")->execute([$all, $r]);
                $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$r]);
                foreach ($rows as $t) $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$r, $t]);
            };
            $conn->prepare("UPDATE analysts SET can_access_all_tenants = 0 WHERE id = ?")->execute([$r]);
            $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$r]);
            $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$r, $mine]);

            $conn->prepare("INSERT INTO contracts (contract_number, title, tenant_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
                 ->execute(['ZZGUARD-' . bin2hex(random_bytes(3)), 'ZZ guard test contract', $theirs]);
            $zzContract = (int)$conn->lastInsertId();
            $tab = (int)$conn->query("SELECT id FROM contract_term_tabs ORDER BY id LIMIT 1")->fetchColumn();
            if ($tab) {
                $conn->prepare("INSERT INTO contract_term_values (contract_id, term_tab_id, content, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
                     ->execute([$zzContract, $tab, 'ZZ secret term']);
            }
            [, $b] = $http('GET', "/api/contracts/get_contract_terms.php?contract_id=$zzContract", $session($r));
            check("an analyst limited to company $mine cannot read company $theirs's contract terms",
                  !str_contains($b, 'ZZ secret term') && (json_decode($b, true)['success'] ?? null) === false, substr($b, 0, 160));
            [, $b] = $http('GET', "/api/contracts/get_contract_terms.php?contract_id=$zzContract", $session($admin));
            check('an administrator still can (the positive control)', (json_decode($b, true)['success'] ?? null) === true && (!$tab || str_contains($b, 'ZZ secret term')), substr($b, 0, 160));
        }
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) $setting($k, $v);
    if ($restoreAccess) $restoreAccess();
    if ($zzContract) {
        $conn->prepare("DELETE FROM contract_term_values WHERE contract_id = ?")->execute([$zzContract]);
        $conn->prepare("DELETE FROM contracts WHERE id = ?")->execute([$zzContract]);
    }
    foreach ($zzTenants as $t) {
        $conn->prepare("DELETE FROM analyst_tenant_access WHERE tenant_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$t]);
    }
    foreach ($sids as $s) @unlink("$sessDir/sess_$s");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
