<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Registrar vs registry expiry (GH #551, point 6B): a registrar date typed in is never
 * overwritten by a lookup, and while it is set the expiry date every reminder uses follows
 * it; the registry's date is kept beside it; between the two the domain is "in grace".
 *
 *   php tests/domains-registrar-expiry.php
 *
 * Runs against the database in config.php - use a TEST install. One ZZ domain, removed
 * with its history in the finally block. The last part asks DNS (example.com, a reserved
 * name) and is skipped when offline.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/services/domains.php';
require_once __DIR__ . '/../includes/domains/read.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
if (!domainExpiryPairReady($conn)) { echo "Run Database Verification first (domains.registrar_expiry_date).\n"; exit(1); }
$admin = 0;
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $a) if (analystIsAdmin($conn, (int)$a)) { $admin = (int)$a; break; }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ test');
$dates = fn(int $id) => $conn->query("SELECT expiry_date, registrar_expiry_date, registry_expiry_date FROM domains WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
$lookup = fn(string $expiry) => ['registrar' => null, 'registration_date' => null, 'expiry_date' => $expiry, 'updated_date' => null,
    'last_renewed_date' => null, 'nameservers' => [], 'dnssec' => null, 'transfer_lock' => null, 'registry_lock' => null,
    'statuses' => [], 'registrant' => null, 'source' => 'rdap'];
$past = gmdate('Y-m-d', strtotime('-10 days')); $future = gmdate('Y-m-d', strtotime('+355 days')); $soon = gmdate('Y-m-d', strtotime('+20 days'));

$id = 0;
try {
    $conn->exec("INSERT INTO domains (domain_name, purpose, created_datetime) VALUES ('zz551-grace.example', 'primary', UTC_TIMESTAMP())");
    $id = (int)$conn->lastInsertId();

    echo "\nNo registrar date: as before\n";
    DomainsService::applyLookup($conn, $id, $lookup($past));
    $d = $dates($id);
    ok('the lookup sets the expiry date, and keeps the registry date beside it', $d['expiry_date'] === $past && $d['registry_expiry_date'] === $past);

    echo "\nThe registrar's date typed in\n";
    DomainsService::saveDomain($conn, $ctx, ['id' => $id, 'registrar_expiry_date' => $past, 'expiry_date' => $past], null);
    DomainsService::applyLookup($conn, $id, $lookup($future));   // the registry auto-renewed in the grace period
    $d = $dates($id);
    ok('the lookup no longer moves the expiry date (it follows the registrar\'s)', $d['expiry_date'] === $past, (string)$d['expiry_date']);
    ok('the registrar date is never overwritten', $d['registrar_expiry_date'] === $past);
    ok('the registry\'s new date is kept beside it', $d['registry_expiry_date'] === $future, (string)$d['registry_expiry_date']);
    $det = domainDetail($conn, $id, $admin);
    ok('the domain is "in grace"', $det['in_grace'] === true && $det['registry_expiry_date'] === $future);
    ok('and reminders count from the registrar date (already expired)', (int)$det['days_left'] < 0, (string)$det['days_left']);
    DomainsService::saveDomain($conn, $ctx, ['id' => $id, 'registrar_expiry_date' => $past, 'expiry_date' => $future], null);
    ok('an expiry date typed while the registrar\'s is set still follows the registrar\'s', $dates($id)['expiry_date'] === $past);

    echo "\nRenewed at the registrar\n";
    DomainsService::saveDomain($conn, $ctx, ['id' => $id, 'registrar_expiry_date' => $soon, 'expiry_date' => $past], null);
    $d = $dates($id);
    ok('a new registrar date moves the expiry date with it', $d['expiry_date'] === $soon && domainDetail($conn, $id, $admin)['in_grace'] === false);

    echo "\nCleared\n";
    DomainsService::saveDomain($conn, $ctx, ['id' => $id, 'registrar_expiry_date' => '', 'expiry_date' => $soon], null);
    $d = $dates($id);
    ok('clearing it goes back to the registry\'s date', $d['registrar_expiry_date'] === null && $d['expiry_date'] === $future, json_encode($d));
    DomainsService::applyLookup($conn, $id, $lookup(gmdate('Y-m-d', strtotime('+400 days'))));
    ok('POSITIVE CONTROL: and lookups move it again', $dates($id)['expiry_date'] === gmdate('Y-m-d', strtotime('+400 days')));

    echo "\nThe finding (live DNS)\n";
    $row = ['domain_name' => 'example.com', 'purpose' => 'defensive', 'registry_statuses' => '', 'expiry_date' => $past,
        'registrar_expiry_date' => $past, 'registry_expiry_date' => $future, 'transfer_lock' => null, 'registry_lock' => 0,
        'renewal_mode' => 'auto', 'nameservers' => '', 'dnssec' => null, 'dkim_selectors' => '', 'ssl_hosts' => ''];
    $keys = array_column(domainRunChecks($row, ['domain_dns_resolver' => 'google', 'domain_ssl_warn_days' => 21])['findings'], 'key');
    ok('in grace: "expired at the registrar - in the renewal grace period", not plain "expired"', in_array('reg_grace', $keys, true) && !in_array('reg_expired', $keys, true));
    $keys = array_column(domainRunChecks(['registry_expiry_date' => $past] + $row, ['domain_dns_resolver' => 'google', 'domain_ssl_warn_days' => 21])['findings'], 'key');
    ok('POSITIVE CONTROL: registry date passed too - plain "expired"', in_array('reg_expired', $keys, true));
    ok('reg_grace makes the grade F', domainGrade([['key' => 'reg_grace', 'weight' => 40]])[1] === 'F');
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($id) {
        $conn->prepare("DELETE FROM domain_audit WHERE domain_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM domains WHERE id = ? AND domain_name LIKE 'zz551-%'")->execute([$id]);
    }
    echo "\nTidy: " . ((int)$conn->query("SELECT COUNT(*) FROM domains WHERE domain_name LIKE 'zz551-%'")->fetchColumn() === 0 ? 'nothing left behind' : 'LEFT BEHIND') . "\n";
}
printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
