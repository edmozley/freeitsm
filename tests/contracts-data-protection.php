<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Contracts: DPA, TOMs and third-country transfers (GH #569).
 *
 *   php tests/contracts-data-protection.php
 *
 * Runs against the database in config.php - use a TEST install. A ZZ supplier and ZZ
 * contracts, removed in the finally block; the one setting it switches is put back.
 * Proves: the supplier's DPA and TOMs apply to its contracts; a contract's own override;
 * transfers; every "open" rule, and that the list's SQL agrees with them; the review
 * interval; a bad value refused before anything is written.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/services/contracts.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
$code = function (callable $fn): string { try { $fn(); return 'none'; } catch (ServiceError $e) { return $e->errorCode; } };

$conn = connectToDatabase();
if (!contractDpReady($conn)) { echo "Run Database Verification first (contract_transfers).\n"; exit(1); }
$admin = 0;
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $a) if (analystIsAdmin($conn, (int)$a)) { $admin = (int)$a; break; }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ test');
$saved = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_toms_review_months'")->fetchColumn();
$setMonths = function (string $v) use ($conn) {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'contracts_toms_review_months'");
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('contracts_toms_review_months', ?)")->execute([$v]);
};
$dp = fn(int $id) => contractDpForContract($conn, $id);
$openIds = function () use ($conn): array {
    return array_map('intval', $conn->query("SELECT c.id FROM contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id AND c.party_type = 'supplier'
        WHERE c.contract_number LIKE 'ZZ569-%' AND " . contractDpOpenSql($conn))->fetchAll(PDO::FETCH_COLUMN));
};

$sup = 0; $made = [];
echo "\nContracts data protection (#569)\n" . str_repeat('=', 70) . "\n";
try {
    $setMonths('12');
    $sup = ContractsService::saveSupplier($conn, $ctx, ['legal_name' => 'ZZ569 Cloud Hosting Ltd', 'dpa_required' => 'yes', 'dpa_status' => 'signed',
        'dpa_signed_date' => '2026-03-01', 'dpa_link' => 'https://dms.example/dpa', 'toms_status' => 'reviewed', 'toms_reviewed_date' => gmdate('Y-m-d', strtotime('-2 months'))])['id'];
    $mk = function (string $n, array $extra = []) use ($conn, $ctx, $sup, &$made) {
        $id = ContractsService::saveContract($conn, $ctx, array_merge(['contract_number' => 'ZZ569-' . $n, 'title' => 'ZZ569 ' . $n, 'supplier_id' => $sup], $extra))['id'];
        $made[] = $id;
        return $id;
    };

    echo "\nThe supplier's DPA and TOMs apply\n";
    $a = $mk('A');
    $d = $dp($a);
    ok('a new contract shows the supplier\'s DPA', $d['dpa']['source'] === 'supplier' && $d['dpa']['status'] === 'signed' && $d['dpa']['required'] === 'yes');
    ok('and its TOMs', $d['toms']['source'] === 'supplier' && $d['toms']['status'] === 'reviewed');
    ok('nothing is open', $d['open'] === [], implode(',', $d['open']));
    ok('transfers start not assessed', $d['transfer_state'] === 'not_assessed');

    echo "\nA contract with its own DPA\n";
    ContractsService::saveContract($conn, $ctx, ['id' => $a, 'dpa_own' => 1, 'dpa_required' => 'yes', 'dpa_status' => 'outstanding']);
    $d = $dp($a);
    ok('its own values apply', $d['dpa']['source'] === 'contract' && $d['dpa']['status'] === 'outstanding');
    ok('and an unsigned DPA is open', $d['open'] === ['dpa_unsigned'], implode(',', $d['open']));
    ok('the TOMs are still the supplier\'s', $d['toms']['source'] === 'supplier');
    ContractsService::saveContract($conn, $ctx, ['id' => $a, 'dpa_own' => 0]);
    $d = $dp($a);
    ok('unticked: the supplier\'s again, the own values kept for next time', $d['dpa']['source'] === 'supplier' && $d['own']['dpa_status'] === 'outstanding');

    echo "\nTransfers\n";
    $b = $mk('B', ['transfer_state' => 'yes']);
    ok('yes with no country is open', $dp($b)['open'] === ['transfer_no_country']);
    ContractsService::saveContract($conn, $ctx, ['id' => $b, 'transfers' => [['country' => 'us', 'mechanism' => null]]]);
    ok('a country without a safeguard is open', $dp($b)['open'] === ['transfer_no_mechanism'] && $dp($b)['transfers'][0]['country'] === 'US');
    ContractsService::saveContract($conn, $ctx, ['id' => $b, 'transfers' => [['country' => 'US', 'mechanism' => 'scc', 'link' => 'https://dms.example/scc'], ['country' => 'IN', 'mechanism' => 'scc']]]);
    ok('every country with a safeguard: nothing open', $dp($b)['open'] === [] && count($dp($b)['transfers']) === 2);

    echo "\nRefused before anything is written\n";
    $before = $conn->query("SELECT title FROM contracts WHERE id = $b")->fetchColumn();
    ok('a country that does not exist', $code(fn() => ContractsService::saveContract($conn, $ctx, ['id' => $b, 'title' => 'ZZ569 changed', 'transfers' => [['country' => 'XX']]])) === 'invalid_field');
    ok('...and the contract is not half-saved', $conn->query("SELECT title FROM contracts WHERE id = $b")->fetchColumn() === $before);
    ok('an unknown DPA status', $code(fn() => ContractsService::saveContract($conn, $ctx, ['id' => $b, 'dpa_own' => 1, 'dpa_status' => 'maybe'])) === 'invalid_field');
    ok('a link that is not http(s)', $code(fn() => ContractsService::saveSupplier($conn, $ctx, ['id' => $sup, 'legal_name' => 'ZZ569 Cloud Hosting Ltd', 'toms_link' => 'javascript:alert(1)'])) === 'invalid_field');

    echo "\nThe TOMs review interval\n";
    $conn->prepare("UPDATE suppliers SET toms_reviewed_date = ? WHERE id = ?")->execute([gmdate('Y-m-d', strtotime('-13 months')), $sup]);
    ok('reviewed 13 months ago, interval 12: review due (open)', in_array('toms_review_due', $dp($a)['open'], true));
    $setMonths('0');
    ok('interval 0: no reminder', !in_array('toms_review_due', $dp($a)['open'], true));
    $setMonths('24');
    ok('interval 24: not due yet', !in_array('toms_review_due', $dp($a)['open'], true));
    $setMonths('12');
    $conn->prepare("UPDATE suppliers SET toms_reviewed_date = ? WHERE id = ?")->execute([gmdate('Y-m-d', strtotime('-2 months')), $sup]);   // recent again

    echo "\nThe list's filter agrees\n";
    $c = $mk('C', ['toms_own' => 1, 'toms_status' => 'requested']);
    ContractsService::saveContract($conn, $ctx, ['id' => $a, 'dpa_own' => 1]);   // its own unsigned DPA again
    $expected = [];
    foreach ($made as $id) if ($dp($id)['open']) $expected[] = $id;
    sort($expected); $got = $openIds(); sort($got);
    ok('the SQL picks exactly the contracts the rules call open', $got === $expected, json_encode($got) . ' vs ' . json_encode($expected));
    ok('POSITIVE CONTROL: some are open, some are not', count($expected) >= 2 && count($expected) < count($made));
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'contracts_toms_review_months'");
    if ($saved !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('contracts_toms_review_months', ?)")->execute([$saved]);
    foreach ($made as $id) {
        $conn->prepare("DELETE FROM contract_transfers WHERE contract_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM contracts WHERE id = ? AND contract_number LIKE 'ZZ569-%'")->execute([$id]);
    }
    if ($sup) $conn->prepare("DELETE FROM suppliers WHERE id = ? AND legal_name LIKE 'ZZ569 %'")->execute([$sup]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM contracts WHERE contract_number LIKE 'ZZ569-%'")->fetchColumn() + (int)$conn->query("SELECT COUNT(*) FROM suppliers WHERE legal_name LIKE 'ZZ569 %'")->fetchColumn();
    echo "\nTidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: $left") . "\n";
}
printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
