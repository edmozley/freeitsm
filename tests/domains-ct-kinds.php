<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Certificate Transparency: renewal or new? (GH #551) - one certificate in two log entries
 * is one certificate; each new one is labelled Renewal, New name or New issuer; the bell
 * rings for New name and New issuer only.
 *
 *   php tests/domains-ct-kinds.php
 *
 * No crt.sh: domainCtStore() is fed made-up crt.sh rows. Runs against the database in
 * config.php - use a TEST install. One ZZ domain (no owner, so no bell reaches anybody),
 * removed with its certificates in the finally block.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/domains/watch.php';
require_once __DIR__ . '/../includes/notifications_router.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nNames and issuer families\n";
ok('names are split by line, lower case, unique', domainCtNames("WWW.example.com\nexample.com\nwww.example.com") === ['www.example.com', 'example.com']);
ok("Let's Encrypt R10 and R11 are one family", domainCtIssuerFamily("Let's Encrypt (R10)") === domainCtIssuerFamily("Let's Encrypt (R11)"));
ok('another organisation is another family', domainCtIssuerFamily('Sectigo Limited (Sectigo RSA DV)') !== domainCtIssuerFamily("Let's Encrypt (R11)"));

echo "\nThe router's bell\n";
$p = ['domain' => ['id' => 5, 'name' => 'zz.example'], 'new_names' => 'shop.zz.example', 'issuers' => 'Sectigo'];
ok('a renewal rings no bell', notificationsEntityFor('domain.certificate_issued', ['kind' => 'renewal'] + $p, 'domain') === null);
ok('a new name does', strpos((string)(notificationsEntityFor('domain.certificate_issued', ['kind' => 'new_name'] + $p, 'domain')['title'] ?? ''), 'new host name (shop.zz.example)') !== false);
ok('a new issuer does', strpos((string)(notificationsEntityFor('domain.certificate_issued', ['kind' => 'new_issuer'] + $p, 'domain')['title'] ?? ''), 'new issuer') !== false);

$conn = connectToDatabase();
if (!domainCtKindReady($conn)) { echo "Run Database Verification first (domain_certificates.ct_kind).\n"; exit(1); }
$row = fn(int $id, string $serial, string $names, string $issuer, string $from) => ['id' => $id, 'serial_number' => $serial,
    'common_name' => explode("\n", $names)[0], 'name_value' => $names, 'issuer_name' => $issuer,
    'not_before' => $from . 'T00:00:00', 'not_after' => date('Y-m-d', strtotime($from . ' +90 days')) . 'T00:00:00'];
$le10 = "C=US, O=Let's Encrypt, CN=R10"; $le11 = "C=US, O=Let's Encrypt, CN=R11"; $sect = 'C=GB, O=Sectigo Limited, CN=Sectigo RSA DV';
$kinds = function (int $id) use ($conn): array {
    $st = $conn->prepare("SELECT crtsh_id, ct_kind, acknowledged FROM domain_certificates WHERE domain_id = ? ORDER BY crtsh_id");
    $st->execute([$id]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['crtsh_id']] = $r['ct_kind'] . '/' . $r['acknowledged'];
    return $out;
};

$id = 0;
try {
    $conn->exec("INSERT INTO domains (domain_name, purpose, created_datetime) VALUES ('zz551-ct.example', 'primary', UTC_TIMESTAMP())");
    $id = (int)$conn->lastInsertId();

    echo "\nFirst scan\n";
    $r = domainCtStore($conn, $id, 'zz551-ct.example', [
        $row(900001, 'aa01', "zz551-ct.example\nwww.zz551-ct.example", $le10, '2026-09-01'),
        $row(900002, 'aa01', "zz551-ct.example\nwww.zz551-ct.example", $le10, '2026-09-01'),   // its final certificate
    ]);
    ok('stored as already seen, nothing "new"', $r['first_scan'] && $r['new'] === 0 && $kinds($id) === [900001 => 'first/1', 900002 => 'first/1']);

    echo "\nLater scans\n";
    $r = domainCtStore($conn, $id, 'zz551-ct.example', [
        $row(900003, 'bb02', "zz551-ct.example\nwww.zz551-ct.example", $le11, '2026-11-30'),   // renewal, new intermediate
        $row(900004, 'bb02', "zz551-ct.example\nwww.zz551-ct.example", $le11, '2026-11-30'),   // its final certificate
    ]);
    $k = $kinds($id);
    ok('same names, same issuer family: a renewal - routine, stored as already seen', ($k[900003] ?? '') === 'renewal/1', $k[900003] ?? '-');
    ok('its second log entry is the same certificate - seen, not counted', ($k[900004] ?? '') === 'same/1' && $r['new'] === 1, ($k[900004] ?? '-') . ' new=' . $r['new']);

    $r = domainCtStore($conn, $id, 'zz551-ct.example', [$row(900005, 'cc03', 'shop.zz551-ct.example', $le11, '2026-12-01')]);
    ok('a host name never seen: new name', ($kinds($id)[900005] ?? '') === 'new_name/0' && ($r['kinds']['new_name'] ?? 0) === 1);

    $r = domainCtStore($conn, $id, 'zz551-ct.example', [$row(900006, 'dd04', 'www.zz551-ct.example', $sect, '2026-12-02')]);
    ok('known names from an issuer never seen: new issuer', ($kinds($id)[900006] ?? '') === 'new_issuer/0');

    $r = domainCtStore($conn, $id, 'zz551-ct.example', [$row(900006, 'dd04', 'www.zz551-ct.example', $sect, '2026-12-02')]);
    ok('the same entry again changes nothing', $r['new'] === 0 && count($kinds($id)) === 6);

    $conn->prepare("UPDATE domain_certificates SET serial_number = NULL WHERE domain_id = ? AND crtsh_id = 900003")->execute([$id]);
    domainCtStore($conn, $id, 'zz551-ct.example', [$row(900003, 'bb02', "zz551-ct.example\nwww.zz551-ct.example", $le11, '2026-11-30')]);
    ok('an entry stored before #551 gets its serial on the next scan', (string)$conn->query("SELECT serial_number FROM domain_certificates WHERE domain_id = {$id} AND crtsh_id = 900003")->fetchColumn() === 'bb02');
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($id) {
        $conn->prepare("DELETE FROM domain_certificates WHERE domain_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM domains WHERE id = ? AND domain_name LIKE 'zz551-%'")->execute([$id]);
    }
    echo "\nTidy: " . ((int)$conn->query("SELECT COUNT(*) FROM domains WHERE domain_name LIKE 'zz551-%'")->fetchColumn() === 0 ? 'nothing left behind' : 'LEFT BEHIND') . "\n";
}
printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
