<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Who may sign up for the portal (5.12.0) - includes/portal_registration.php - and the
 * shared rate guard it counts with (includes/rate_guard.php).
 *
 * WHAT THIS PINS DOWN
 *   Rate guard
 *     - a limit blocks on the attempt that reaches it, and the block lifts
 *     - a window forgets old attempts; window 0 never does (the sign-in's rule)
 *     - escalation: each block lowers the next limit by one, never below the floor
 *     - TRAP: a database it cannot use never blocks anybody
 *     - the analyst sign-in's IP ban counts exactly as it did before the move
 *   The rule
 *     - approved list, a company's own domain, freemail never by company, the setting
 *     - an existing account with a company is let in; a decision already made stands
 *   Through the real endpoints, on the test install
 *     - "refuse": refused before any email, recorded with who asked
 *     - "pending": the confirmation link makes the account but holds it; sign-in says so;
 *       administrators get the bell; Approve lets them in; Decline keeps them out
 *     - an approved domain is signed straight in
 *     - "Forgot password" setting a FIRST password on an account with no company is held too
 *     - too many attempts from one address -> 429, recorded once
 *     - the admin endpoint refuses a non-administrator
 *
 * The controls: each HTTP case also states what happens WITHOUT the rule (the
 * account would be signed in), by checking the outcome is not that.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/portal-registration.php      (from the prtest folder)
 * Everything it makes is tagged zzpr and removed at the end, also on failure.
 *
 * @wiki Rate-Guard-Developer-Guide
 * @wiki Self-Service-Developer-Guide#who-may-sign-up
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/portal_registration.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n";
    exit(0);
}
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n";
    exit(0);
}
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if (!rateGuardReady($conn) || !$conn->query("SHOW TABLES LIKE 'portal_registration_attempts'")->fetchColumn()) {
    echo "SKIPPED: run Database Verification first.\n";
    exit(0);
}

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

/** One request; returns [status, location, decoded JSON or raw body]. */
function req(string $method, string $url, ?array $json = null, array $cookies = [], array $headers = []): array {
    $ch = curl_init($url);
    $hdr = [];
    $h = array_merge(['User-Agent: FreeITSM-test/1.0 (portal-registration)', 'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)], $headers);
    if ($cookies) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $h, CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdr) { $hdr[] = $l; return strlen($l); }]);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = '';
    foreach ($hdr as $l) if (preg_match('/^Location:\s*(.+)$/i', $l, $m)) $loc = trim($m[1]);
    $j = json_decode($body, true);
    return [$status, $loc, is_array($j) ? $j : $body];
}
/** A plain form POST (the confirmation page's "choose your password" form). */
function formPost(string $url, array $fields): array {
    $ch = curl_init($url);
    $hdr = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_HTTPHEADER => ['User-Agent: FreeITSM-test/1.0 (portal-registration)', 'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdr) { $hdr[] = $l; return strlen($l); }]);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = '';
    foreach ($hdr as $l) if (preg_match('/^Location:\s*(.+)$/i', $l, $m)) $loc = trim($m[1]);
    return [$status, $loc, $body];
}

$tag = 'zzpr' . bin2hex(random_bytes(3));
$settingKeys = ['self_service_registration_enabled', 'self_service_registration_domains', 'self_service_registration_company_domains', 'self_service_registration_unapproved'];
$was = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('" . implode("','", $settingKeys) . "')")->fetchAll(PDO::FETCH_KEY_PAIR);
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$sessions = [];
$analysts = [];
$tenantDomainIds = [];
$password = 'Zz-' . bin2hex(random_bytes(8)) . '!9a';

/** A forged signed-in analyst session; returns [cookie, csrf token]. */
$forge = function (int $analystId) use ($sessDir, &$sessions): array {
    $sid = 'zzpr' . bin2hex(random_bytes(10));
    $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [['PHPSESSID' => $sid], $tok];
};
/** Park a registration exactly as register.php does, and return the raw token (the email's link). */
$parkRegistration = function (string $email, string $name) use ($conn, $password): string {
    $raw = bin2hex(random_bytes(32));
    $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$email]);
    $conn->prepare("INSERT INTO user_verification_tokens (email, password_hash, display_name, token_hash, expires_at, created_at)
                    VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), UTC_TIMESTAMP())")
         ->execute([$email, password_hash($password, PASSWORD_BCRYPT), $name, hash('sha256', $raw)]);
    return $raw;
};
$user = function (string $email) use ($conn): ?array {
    $s = $conn->prepare("SELECT id, tenant_id, portal_approval, password_hash FROM users WHERE email = ?");
    $s->execute([$email]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
};
$attempts = function (string $email) use ($conn): array {
    $s = $conn->prepare("SELECT outcome, reason, route, decision, decided_by FROM portal_registration_attempts WHERE email = ? ORDER BY id");
    $s->execute([$email]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
};
/** Open the link, then choose the password on the page it shows (as a person does). */
$confirm = function (string $raw, ?string $pw = null, ?string $pw2 = null) use ($base, $password): array {
    req('GET', "$base/self-service/verify-email.php?token=$raw");
    return formPost("$base/self-service/verify-email.php", ['token' => $raw, 'password' => $pw ?? $password, 'confirm_password' => $pw2 ?? $pw ?? $password]);
};
$portalLogin = fn(string $email) => req('POST', "$base/api/self-service/login.php", ['identifier' => $email, 'password' => $password]);
$clearGuard = function () use ($conn, $tag) {
    $conn->exec("DELETE FROM rate_guard WHERE scope LIKE 'portal_%' AND (subject IN ('127.0.0.1', '::1') OR subject LIKE '%$tag%')");
    $conn->exec("DELETE FROM rate_guard WHERE scope LIKE 'zzpr%'");
};

try {
    echo "\nRate guard\n" . str_repeat('=', 60) . "\n";
    $sc = $tag . '_unit';
    $hits = [];
    for ($i = 1; $i <= 3; $i++) $hits[] = rateGuardHit($conn, $sc, 'A', 3, 60, 30);
    check('the attempt that reaches the limit blocks; the ones before do not', $hits === [false, false, true], json_encode($hits));
    $m = rateGuardBlockedMinutes($conn, $sc, 'A');
    check('blocked for the block length (30 minutes)', $m >= 29 && $m <= 30, (string)$m);
    check('another subject is not blocked', rateGuardBlockedMinutes($conn, $sc, 'B') === 0);
    check('the subject is matched however it is typed', rateGuardBlockedMinutes($conn, $sc, '  a ') > 0);
    $conn->prepare("UPDATE rate_guard SET blocked_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE scope = ?")->execute([$sc]);
    check('the block lifts when it runs out', rateGuardBlockedMinutes($conn, $sc, 'A') === 0);

    rateGuardHit($conn, $sc, 'W', 3, 60, 30);
    rateGuardHit($conn, $sc, 'W', 3, 60, 30);
    $conn->prepare("UPDATE rate_guard SET last_attempt = UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE scope = ? AND subject = 'w'")->execute([$sc]);
    check('outside the window old attempts are forgotten', rateGuardHit($conn, $sc, 'W', 3, 60, 30) === false
        && (int)$conn->query("SELECT attempt_count FROM rate_guard WHERE scope = '$sc' AND subject = 'w'")->fetchColumn() === 1);
    rateGuardHit($conn, $sc, 'N', 3, 0, 30);
    rateGuardHit($conn, $sc, 'N', 3, 0, 30);
    $conn->prepare("UPDATE rate_guard SET last_attempt = UTC_TIMESTAMP() - INTERVAL 30 DAY WHERE scope = ? AND subject = 'n'")->execute([$sc]);
    check('window 0: attempts never expire (the sign-in\'s rule)', rateGuardHit($conn, $sc, 'N', 3, 0, 30) === true);

    // Escalation, as the sign-in counts: 5, then 4, 3, 2, 2.
    $runs = [];
    for ($ban = 0; $ban < 5; $ban++) {
        $n = 0;
        do { $n++; $blocked = rateGuardHit($conn, $sc, 'E', 5, 0, 60, true, 2); } while (!$blocked && $n < 10);
        $runs[] = $n;
        $conn->prepare("UPDATE rate_guard SET blocked_until = NULL WHERE scope = ? AND subject = 'e'")->execute([$sc]);
    }
    check('escalation: each block lowers the next limit by one, never below the floor (5,4,3,2,2)', $runs === [5, 4, 3, 2, 2], json_encode($runs));
    check('a limit of 0 is off', rateGuardHit($conn, $sc, 'Z', 0, 60, 30) === false && rateGuardBlockedMinutes($conn, $sc, 'Z') === 0);
    rateGuardClear($conn, $sc, 'A');
    check('clear forgets a subject', (int)$conn->query("SELECT COUNT(*) FROM rate_guard WHERE scope = '$sc' AND subject = 'a'")->fetchColumn() === 0);

    $lite = new PDO('sqlite::memory:');
    check('TRAP: a database it cannot use never blocks', rateGuardHit($lite, 'x', 'y', 1, 60, 30) === false && rateGuardBlockedMinutes($lite, 'x', 'y') === 0);

    // The sign-in's own functions, through auth/login.php's wrappers (copied: login.php runs a page).
    $src = file_get_contents($root . '/auth/login.php');
    check('the sign-in counts through the rate guard, scope login, 24 hours, escalating to min_ip_attempts',
        str_contains($src, "rateGuardHit(\$conn, 'login', (string)\$ip, \$maxAttempts, 0, 24 * 60, true, \$minAttempts)")
        && str_contains($src, "rateGuardBlockedMinutes(\$conn, 'login', (string)\$ip)")
        && !preg_match('/(FROM|INTO|UPDATE)\s+ip_login_bans/i', $src));

    echo "\nThe rule\n" . str_repeat('=', 60) . "\n";
    $set('self_service_registration_domains', "Example.COM\n@{$tag}-ok.test, not a domain");
    $set('self_service_registration_company_domains', '1');
    $set('self_service_registration_unapproved', 'pending');
    $parsed = portalRegistrationSettings($conn)['domains'];
    check('the list is cleaned: lower case, "@" dropped, junk thrown away', $parsed === ['example.com', "$tag-ok.test"], json_encode($parsed));
    check('a listed domain is approved', portalRegistrationDecision($conn, "a@$tag-ok.test", null) === ['ok', 'approved_domain']);
    check('an unlisted domain waits', portalRegistrationDecision($conn, "a@$tag-no.test", null) === ['pending', 'unapproved_domain']);
    $set('self_service_registration_unapproved', 'refuse');
    check('... or is refused, as set', portalRegistrationDecision($conn, "a@$tag-no.test", null) === ['refuse', 'unapproved_domain']);
    $set('self_service_registration_unapproved', 'something else');
    check('a setting that is neither reads as waiting', portalRegistrationDecision($conn, "a@$tag-no.test", null)[0] === 'pending');

    $tid = getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO tenant_domains (tenant_id, domain) VALUES (?, ?)")->execute([$tid, "$tag-co.test"]);
    $tenantDomainIds[] = (int)$conn->lastInsertId();
    check("a company's own domain is approved", portalRegistrationDecision($conn, "a@$tag-co.test", null) === ['ok', 'company_domain']);
    $set('self_service_registration_company_domains', '0');
    check('... unless the tick is off', portalRegistrationDecision($conn, "a@$tag-co.test", null)[0] === 'pending');
    $set('self_service_registration_company_domains', '1');
    $conn->prepare("INSERT INTO tenant_domains (tenant_id, domain) VALUES (?, 'gmail.com')")->execute([$tid]);
    $tenantDomainIds[] = (int)$conn->lastInsertId();
    check('a freemail domain is never approved by belonging to a company', portalRegistrationDecision($conn, "$tag@gmail.com", null)[0] === 'pending');

    check('an existing account with a company is let in', portalRegistrationDecision($conn, "a@$tag-no.test", ['tenant_id' => 3, 'portal_approval' => null]) === ['ok', 'company_known']);
    check('an existing account with no company gets the rule', portalRegistrationDecision($conn, "a@$tag-no.test", ['tenant_id' => null, 'portal_approval' => null])[0] === 'pending');
    check('a decision already made stands (approved)', portalRegistrationDecision($conn, "a@$tag-no.test", ['tenant_id' => null, 'portal_approval' => 'approved'])[0] === 'ok');
    check('a decision already made stands (declined)', portalRegistrationDecision($conn, "a@$tag-ok.test", ['tenant_id' => 3, 'portal_approval' => 'declined'])[0] === 'refuse');

    echo "\nThrough the real endpoints\n" . str_repeat('=', 60) . "\n";
    $clearGuard();
    $set('self_service_registration_enabled', '1');
    $set('self_service_registration_unapproved', 'refuse');

    // Refused: before any email.
    $e1 = "$tag.refused@$tag-no.test";
    [$s, , $j] = req('POST', "$base/api/self-service/register.php", ['email' => $e1, 'display_name' => 'ZZ Refused', 'password' => $password, 'confirm_password' => $password]);
    check('refuse: the sign-up is refused', is_array($j) && empty($j['success']) && str_contains((string)($j['error'] ?? ''), "can't create a portal account"), is_array($j) ? json_encode($j) : substr((string)$j, 0, 200));
    $tok = $conn->prepare("SELECT COUNT(*) FROM user_verification_tokens WHERE email = ?"); $tok->execute([$e1]);
    check('refuse: no confirmation was parked, so no email went out', (int)$tok->fetchColumn() === 0);
    $a = $attempts($e1);
    check('refuse: recorded, with who asked', count($a) === 1 && $a[0]['outcome'] === 'refused' && $a[0]['reason'] === 'unapproved_domain', json_encode($a));
    $row = $conn->prepare("SELECT display_name, domain, ip_address, user_agent FROM portal_registration_attempts WHERE email = ?"); $row->execute([$e1]); $row = $row->fetch(PDO::FETCH_ASSOC);
    check('refuse: the record has the name, domain, IP address and browser', $row && $row['display_name'] === 'ZZ Refused' && $row['domain'] === "$tag-no.test" && $row['ip_address'] !== null && $row['user_agent'] !== null, json_encode($row));

    // Pending.
    $set('self_service_registration_unapproved', 'pending');
    $e2 = "$tag.held@$tag-no.test";
    $conn->exec("DELETE FROM notifications WHERE event_type = 'portal.registration_pending'");
    $raw = $parkRegistration($e2, 'ZZ Held');
    [$s, $loc, $body] = $confirm($raw);
    $u2 = $user($e2);
    check('pending: opening the link is NOT a sign-in (without the rule it would redirect into the portal)', $s === 200 && $loc === '' && str_contains((string)$body, 'Waiting for approval'), "status $s location $loc");
    check('pending: the account is made, with its password, and held', $u2 && $u2['portal_approval'] === 'pending' && $u2['password_hash'] !== '', json_encode($u2));
    $a = $attempts($e2);
    check('pending: recorded', count($a) === 1 && $a[0]['outcome'] === 'pending', json_encode($a));
    $adminIds = $conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND COALESCE(is_active, 1) = 1")->fetchAll(PDO::FETCH_COLUMN);
    $belled = $conn->query("SELECT DISTINCT analyst_id FROM notifications WHERE event_type = 'portal.registration_pending'")->fetchAll(PDO::FETCH_COLUMN);
    sort($adminIds); sort($belled);
    check('pending: every administrator gets the bell', $adminIds && array_map('intval', $belled) === array_map('intval', $adminIds), json_encode([$adminIds, $belled]));
    [, , $j] = $portalLogin($e2);
    check('pending: sign-in is refused and says it is waiting', is_array($j) && empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'waiting for the service desk'), json_encode($j));
    check('pending: requesterIsActive() says no', requesterIsActive($conn, (int)$u2['id']) === false);

    // The admin endpoint.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, ?, ?, 1, 0, 1, 1)")
         ->execute([$tag . 'na', password_hash($password, PASSWORD_BCRYPT), 'ZZ Not Admin', "$tag.na@example.invalid"]);
    $analysts[] = $nonAdmin = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, ?, ?, 1, 1, 1, 1)")
         ->execute([$tag . 'ad', password_hash($password, PASSWORD_BCRYPT), 'ZZ Admin', "$tag.ad@example.invalid"]);
    $analysts[] = $admin = (int)$conn->lastInsertId();
    [$naCookie, $naTok] = $forge($nonAdmin);
    [$s] = req('GET', "$base/api/system/portal_registrations.php", null, $naCookie);
    [$s2] = req('POST', "$base/api/system/portal_registrations.php", ['user_id' => (int)$u2['id'], 'decision' => 'approved'], $naCookie, ["X-CSRF-Token: $naTok"]);
    check('a non-administrator cannot read the list or decide', $s === 403 && $s2 === 403, "$s / $s2");
    check('... and the account is still held', $user($e2)['portal_approval'] === 'pending');
    [$adCookie, $adTok] = $forge($admin);
    [$s, , $j] = req('GET', "$base/api/system/portal_registrations.php", null, $adCookie);
    $listed = is_array($j) ? array_column($j['pending'] ?? [], 'email') : [];
    check('an administrator sees who is waiting', $s === 200 && in_array($e2, $listed, true), json_encode($listed));
    [$s] = req('POST', "$base/api/system/portal_registrations.php", ['user_id' => (int)$u2['id'], 'decision' => 'approved'], $adCookie);
    check('a decision without the CSRF token is refused', $s === 403, (string)$s);
    [$s, , $j] = req('POST', "$base/api/system/portal_registrations.php", ['user_id' => (int)$u2['id'], 'decision' => 'approved'], $adCookie, ["X-CSRF-Token: $adTok"]);
    check('Approve', $s === 200 && !empty($j['success']), json_encode($j));
    [, , $j] = $portalLogin($e2);
    check('approved: they can sign in', is_array($j) && !empty($j['success']), json_encode($j));
    $a = $attempts($e2);
    check('approved: the record says who decided', $a && end($a)['decision'] === 'approved' && (int)end($a)['decided_by'] === $admin, json_encode($a));

    // Declined.
    $e3 = "$tag.declined@$tag-no.test";
    $raw = $parkRegistration($e3, 'ZZ Declined');
    $confirm($raw);
    $u3 = $user($e3);
    [$s, , $j] = req('POST', "$base/api/system/portal_registrations.php", ['user_id' => (int)$u3['id'], 'decision' => 'declined'], $adCookie, ["X-CSRF-Token: $adTok"]);
    check('Decline', $s === 200 && !empty($j['success']) && $user($e3)['portal_approval'] === 'declined', json_encode($j));
    [, , $j] = $portalLogin($e3);
    check('declined: sign-in is refused and says so', is_array($j) && empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'has not been approved'), json_encode($j));
    [$s, , $j] = req('POST', "$base/api/self-service/register.php", ['email' => $e3, 'display_name' => 'ZZ Again', 'password' => $password, 'confirm_password' => $password]);
    $tok = $conn->prepare("SELECT COUNT(*) FROM user_verification_tokens WHERE email = ?"); $tok->execute([$e3]);
    check('declined: signing up again does not start over (no new link)', (int)$tok->fetchColumn() === 0, json_encode($j));

    // Approved domain: straight in.
    $e4 = "$tag.ok@$tag-ok.test";
    $raw = $parkRegistration($e4, 'ZZ Approved');
    [$s, $loc] = $confirm($raw);
    check('an approved domain is signed straight in', $s === 302 && str_contains($loc, 'index.php') && $user($e4)['portal_approval'] === null, "status $s location $loc");
    check('... and recorded as let in', ($attempts($e4)[0]['outcome'] ?? '') === 'approved');

    echo "\nThe password is chosen from the link\n" . str_repeat('=', 60) . "\n";
    $clearGuard();
    // An account made for someone (from an email they sent), with no password yet.
    $e8 = "$tag.owner@$tag-ok.test";
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, created_at) VALUES (?, 'ZZ Owner', ?, UTC_TIMESTAMP())")->execute([$e8, $tid]);
    $other = 'Zz-' . bin2hex(random_bytes(8)) . '!7b';   // a password typed by whoever filled in the form
    [$s, , $j] = req('POST', "$base/api/self-service/register.php", ['email' => $e8, 'display_name' => 'ZZ Someone', 'password' => $other, 'confirm_password' => $other]);
    $mailWorks = is_array($j) && !empty($j['success']);
    if ($mailWorks) {
        $tk = $conn->prepare("SELECT password_hash FROM user_verification_tokens WHERE email = ?"); $tk->execute([$e8]); $parked = $tk->fetchColumn();
        check('the form carries no password: nothing is parked in the link', $parked === '', var_export($parked, true));
    } else {
        echo "  [SKIP] this install cannot send mail, so the endpoint keeps no link to inspect\n";
    }
    // The owner's link, parked the way sign-ups used to park it: WITH the form's password in it.
    // Whatever is parked, the page must never apply it.
    $raw8 = bin2hex(random_bytes(32));
    $conn->prepare("DELETE FROM user_verification_tokens WHERE email = ?")->execute([$e8]);
    $conn->prepare("INSERT INTO user_verification_tokens (email, password_hash, display_name, token_hash, expires_at, created_at)
                    VALUES (?, ?, 'ZZ Someone', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), UTC_TIMESTAMP())")
         ->execute([$e8, password_hash($other, PASSWORD_BCRYPT), hash('sha256', $raw8)]);
    [$s, $loc, $body] = req('GET', "$base/self-service/verify-email.php?token=$raw8");
    check('opening the link shows "Choose your password" and signs nobody in', $s === 200 && $loc === '' && str_contains((string)$body, 'Choose your password'), "status $s location $loc");
    check('... and sets no password', empty($user($e8)['password_hash']), json_encode($user($e8)));
    [$s, $loc, $body] = formPost("$base/self-service/verify-email.php", ['token' => $raw8, 'password' => $password, 'confirm_password' => $password . 'x']);
    check('passwords that do not match: asked again, nothing set', $s === 200 && $loc === '' && str_contains((string)$body, 'do not match') && empty($user($e8)['password_hash']), "status $s");
    [$s, $loc] = formPost("$base/self-service/verify-email.php", ['token' => $raw8, 'password' => $password, 'confirm_password' => $password]);
    check('choosing the password signs them in', $s === 302 && str_contains($loc, 'index.php'), "status $s location $loc");
    [, , $j] = $portalLogin($e8);
    check('... the password chosen on the page works', is_array($j) && !empty($j['success']), json_encode($j));
    [, , $j] = req('POST', "$base/api/self-service/login.php", ['identifier' => $e8, 'password' => $other]);
    check('... and the one typed on the sign-up form does not', is_array($j) && empty($j['success']), json_encode($j));
    [$s, $loc] = formPost("$base/self-service/verify-email.php", ['token' => $raw8, 'password' => $other, 'confirm_password' => $other]);
    check('the link works once', $s === 200 && $loc === '', "status $s location $loc");

    echo "\nOne answer for every address\n" . str_repeat('=', 60) . "\n";
    $clearGuard();
    $ask = function (string $email) use ($base, $password) {
        [, , $j] = req('POST', "$base/api/self-service/register.php", ['email' => $email, 'display_name' => 'ZZ Ask']);
        return $j;
    };
    $fresh = ['success' => true, 'pending' => true,
              'message' => "Almost there - check your inbox. If this address can have an account, we've emailed it a link to choose your password."];
    $f = $ask("$tag.fresh@$tag-ok.test");
    if ($mailWorks) check('a new address is told to check its inbox', $f === $fresh, json_encode($f));
    else echo "  [SKIP] a new address: this install cannot send mail\n";
    check('an analyst\'s address gets the same answer as a new one', $ask("$tag.ad@example.invalid") === $fresh, json_encode($ask("$tag.ad@example.invalid")));
    $clearGuard();
    check('an account that already has a password gets the same answer', $ask($e4) === $fresh);
    $tok = $conn->prepare("SELECT COUNT(*) FROM user_verification_tokens WHERE email IN (?, ?)"); $tok->execute(["$tag.ad@example.invalid", $e4]);
    check('... and neither is sent a link', (int)$tok->fetchColumn() === 0);

    echo "\nSomeone who has left\n" . str_repeat('=', 60) . "\n";
    $clearGuard();
    $e9 = "$tag.left@$tag-ok.test";
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active, created_at) VALUES (?, 'ZZ Left', ?, 0, UTC_TIMESTAMP())")->execute([$e9, $tid]);
    $j = $ask($e9);
    $tok = $conn->prepare("SELECT COUNT(*) FROM user_verification_tokens WHERE email = ?"); $tok->execute([$e9]);
    check('a leaver signing up gets the same answer and no link', $j === $fresh && (int)$tok->fetchColumn() === 0, json_encode($j));
    $raw9 = $parkRegistration($e9, 'ZZ Left');   // a link sent before they left
    [$s, $loc] = $confirm($raw9);
    check('a link sent before they left does not let them back in', $loc === '' && empty($user($e9)['password_hash']), "status $s location $loc");
    check('... and the refusal is recorded', in_array('left', array_column($attempts($e9), 'reason'), true), json_encode($attempts($e9)));
    check('the rule: an active requester is not treated as a leaver', portalRegistrationDecision($conn, "a@$tag-ok.test", ['tenant_id' => $tid, 'portal_approval' => null, 'is_active' => 1])[0] === 'ok');
    check('the rule: is_active missing (NULL) counts as active', portalRegistrationDecision($conn, "a@$tag-ok.test", ['tenant_id' => $tid, 'portal_approval' => null, 'is_active' => null])[0] === 'ok');

    // Forgot password: a FIRST password on an account with no company.
    $e5 = "$tag.reset@$tag-no.test";
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, created_at) VALUES (?, 'ZZ Reset', NULL, UTC_TIMESTAMP())")->execute([$e5]);
    $u5 = (int)$conn->lastInsertId();
    $rawR = bin2hex(random_bytes(32));
    $conn->prepare("INSERT INTO user_password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")->execute([$u5, hash('sha256', $rawR)]);
    [, , $j] = req('POST', "$base/api/self-service/reset_password.php", ['token' => $rawR, 'password' => $password, 'confirm_password' => $password]);
    check('reset: a first password on an account with no company is held', is_array($j) && !empty($j['success']) && !empty($j['pending']) && $user($e5)['portal_approval'] === 'pending', json_encode($j));
    [, , $j] = $portalLogin($e5);
    check('reset: ... so "Forgot password" is not a way round the rule (without it, this sign-in works)', is_array($j) && empty($j['success']), json_encode($j));
    check('reset: recorded as a first password', ($attempts($e5)[0]['route'] ?? '') === 'reset');

    $e6 = "$tag.known@$tag-no.test";
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, created_at) VALUES (?, 'ZZ Known', ?, UTC_TIMESTAMP())")->execute([$e6, $tid]);
    $u6 = (int)$conn->lastInsertId();
    $rawR = bin2hex(random_bytes(32));
    $conn->prepare("INSERT INTO user_password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")->execute([$u6, hash('sha256', $rawR)]);
    [, , $j] = req('POST', "$base/api/self-service/reset_password.php", ['token' => $rawR, 'password' => $password, 'confirm_password' => $password]);
    [, , $j2] = $portalLogin($e6);
    check('reset: an account with a company is unchanged - its password is set and it signs in', is_array($j) && !empty($j['success']) && empty($j['pending']) && is_array($j2) && !empty($j2['success']), json_encode([$j, $j2]));

    // Too many attempts.
    $clearGuard();
    $set('self_service_registration_unapproved', 'refuse');
    $e7 = "$tag.flood@$tag-no.test";
    $codes = [];
    for ($i = 0; $i < 4; $i++) {
        [$s] = req('POST', "$base/api/self-service/register.php", ['email' => $e7, 'display_name' => 'ZZ Flood', 'password' => $password, 'confirm_password' => $password]);
        $codes[] = $s;
    }
    check('three sign-ups for one address go through; the fourth is told to wait (429)', $codes === [200, 200, 200, 429], json_encode($codes));
    $th = array_values(array_filter($attempts($e7), fn($r) => $r['outcome'] === 'throttled'));
    check('... and the limit is recorded once', count($th) === 1 && $th[0]['reason'] === 'email_limit', json_encode($th));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessions as $f) @unlink($f);
    $like = "%$tag%";
    $conn->prepare("DELETE FROM portal_registration_attempts WHERE email LIKE ?")->execute([$like]);
    $conn->prepare("DELETE FROM user_verification_tokens WHERE email LIKE ?")->execute([$like]);
    $conn->prepare("DELETE t FROM user_password_reset_tokens t JOIN users u ON u.id = t.user_id WHERE u.email LIKE ?")->execute([$like]);
    $conn->prepare("DELETE FROM users WHERE email LIKE ?")->execute([$like]);
    foreach ($tenantDomainIds as $id) $conn->prepare("DELETE FROM tenant_domains WHERE id = ?")->execute([$id]);
    $conn->exec("DELETE FROM notifications WHERE event_type = 'portal.registration_pending'");
    foreach ($analysts as $id) {
        $conn->prepare("DELETE FROM notifications WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
    $conn->exec("DELETE FROM rate_guard WHERE scope LIKE '$tag%'");
    $clearGuard();
    foreach ($settingKeys as $k) $set($k, $was[$k] ?? null);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
