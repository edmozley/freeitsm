<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #577: a software licence linked to the contract it is bought under.
 *
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/software-licence-contract.php
 *
 * Proves: a licence saves with a contract and keeps it when a later save leaves the field
 * out; an unknown contract is refused; clearing works; the list endpoint (real HTTP, as
 * the analyst) gives the contract's label and lists the licence under ?contract_id;
 * deleting the contract clears the link. ZZ app, contract and licence removed at the end.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/software.php';
require_once __DIR__ . '/../includes/services/contracts.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (getenv('FREEITSM_TEST_DATABASE') !== $conn->query('SELECT DATABASE()')->fetchColumn()) { echo "SKIPPED: set FREEITSM_TEST_DATABASE.\n"; exit(0); }
if (!SoftwareService::contractLinkReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext(actorId: $admin, companyScope: null, source: 'ui', actorName: 'test');
$appId = 0; $contractId = 0; $licenceId = 0; $sessFile = null;
$val = fn(string $sql) => $conn->query($sql)->fetchColumn();

try {
    $conn->exec("INSERT INTO software_inventory_apps (display_name, publisher) VALUES ('ZZ577 App', 'ZZ')");
    $appId = (int)$conn->lastInsertId();
    $conn->exec("INSERT INTO contracts (contract_number, title, party_type) VALUES ('ZZ577', 'ZZ577 Licence agreement', 'supplier')");
    $contractId = (int)$conn->lastInsertId();

    $r = SoftwareService::saveLicence($conn, $ctx, ['app_id' => $appId, 'licence_type' => 'Per User', 'quantity' => 10, 'contract_id' => $contractId]);
    $licenceId = (int)$r['id'];
    ok('a licence saves with its contract', (int)$val("SELECT contract_id FROM software_licences WHERE id = $licenceId") === $contractId);

    SoftwareService::saveLicence($conn, $ctx, ['id' => $licenceId, 'app_id' => $appId, 'licence_type' => 'Per User', 'quantity' => 12]);
    ok('a save that leaves the field out keeps the link', (int)$val("SELECT contract_id FROM software_licences WHERE id = $licenceId") === $contractId);

    $refused = false;
    try { SoftwareService::saveLicence($conn, $ctx, ['id' => $licenceId, 'app_id' => $appId, 'licence_type' => 'Per User', 'contract_id' => 999999999]); }
    catch (ServiceError $e) { $refused = true; }
    ok('an unknown contract is refused', $refused && (int)$val("SELECT contract_id FROM software_licences WHERE id = $licenceId") === $contractId);

    // The list endpoint, through real HTTP as the analyst.
    if ($url !== '') {
        $sid = 'zz577' . bin2hex(random_bytes(8));
        $sessFile = "$sessDir/sess_$sid";
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';');
        $get = function (string $q) use ($url, $sid): array {
            $ch = curl_init("$url/api/software/get_licences.php$q");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30]);
            $out = (string)curl_exec($ch);
            return json_decode($out, true) ?: ['raw' => substr($out, 0, 300)];
        };
        $d = $get('?with=contracts');
        $row = array_values(array_filter($d['licences'] ?? [], fn($l) => (int)$l['id'] === $licenceId))[0] ?? null;
        ok('the list shows the contract\'s label', $row && $row['contract_label'] === 'ZZ577 - ZZ577 Licence agreement', json_encode($row ?? $d));
        ok('...and offers the contract in the picker', in_array($contractId, array_column($d['contracts'] ?? [], 'id'), true), json_encode(array_slice($d['contracts'] ?? [], 0, 3)));
        $d = $get('?contract_id=' . $contractId);
        ok('?contract_id lists just the licences under it', array_column($d['licences'] ?? [], 'id') == [$licenceId] || array_map('intval', array_column($d['licences'] ?? [], 'id')) === [$licenceId], json_encode($d['licences'] ?? $d));
    } else {
        echo "  SKIP  the HTTP checks: set FREEITSM_TEST_URL\n";
    }

    ContractsService::deleteContract($conn, $ctx, $contractId);
    ok('deleting the contract clears the link', $val("SELECT contract_id FROM software_licences WHERE id = $licenceId") === null);
    $contractId = 0;

    SoftwareService::saveLicence($conn, $ctx, ['id' => $licenceId, 'app_id' => $appId, 'licence_type' => 'Per User', 'contract_id' => '']);
    ok('an empty contract clears it', $val("SELECT contract_id FROM software_licences WHERE id = $licenceId") === null);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($sessFile && is_file($sessFile)) @unlink($sessFile);
    if ($licenceId) { try { $conn->exec("DELETE FROM software_licence_assignments WHERE licence_id = $licenceId"); } catch (Throwable $e) {} $conn->exec("DELETE FROM software_licences WHERE id = $licenceId"); }
    if ($contractId) $conn->exec("DELETE FROM contracts WHERE id = $contractId");
    if ($appId) $conn->exec("DELETE FROM software_inventory_apps WHERE id = $appId");
    $left = (int)$val("SELECT COUNT(*) FROM contracts WHERE contract_number = 'ZZ577'") + (int)$val("SELECT COUNT(*) FROM software_inventory_apps WHERE display_name = 'ZZ577 App'");
    ok('nothing left behind', $left === 0);
}

echo str_repeat('-', 72) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
