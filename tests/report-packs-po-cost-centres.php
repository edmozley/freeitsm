<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Report Packs: the Purchase orders blocks limited to cost centres (7.1) - rpPoCostCentreClause()
 * and the 'cost_centres' option source.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/report-packs-po-cost-centres.php
 *
 * Tree: ZZA (with child ZZA1) and ZZB. POs in March 2001 (so nothing else is in the period):
 * one on ZZA, one on ZZA1, one on ZZB, one with no cost centre.
 *   - every PO (the default, and what every pack did before);
 *   - ticked ZZA = ZZA and ZZA1 (beneath it), not ZZB, not the one with none;
 *   - "only orders with no cost centre" = just that one;
 *   - "only the ticked" with NOTHING ticked = nothing (fails closed, never everything);
 *   - the same rule in the list, the spend chart, the figures and the approval times.
 * Everything runs in a transaction that is rolled back.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/report_packs/design.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes rows (rolled back).\n");
}
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tenantId = getDefaultTenantId($conn);
$range = ['from_date' => '2001-03-01', 'to_date' => '2001-03-31'];
$tenant = 'all';
$statusId = (int)$conn->query("SELECT id FROM purchase_order_statuses ORDER BY id LIMIT 1")->fetchColumn();

$conn->beginTransaction();
try {
    $cc = function (string $code, ?int $parent) use ($conn, $tenantId): int {
        $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, parent_id, is_active) VALUES (?, ?, ?, ?, 1)")->execute([$tenantId, $code, "Name $code", $parent]);
        return (int)$conn->lastInsertId();
    };
    $tag = strtoupper(bin2hex(random_bytes(2)));
    $a = $cc("ZZA$tag", null); $a1 = $cc("ZZA1$tag", $a); $b = $cc("ZZB$tag", null);
    $po = function (string $title, ?int $ccId) use ($conn, $tenantId, $statusId): void {
        $conn->prepare("INSERT INTO purchase_orders (tenant_id, direction, title, status_id, currency, total, po_date, cost_centre_id) VALUES (?, 'issued', ?, ?, 'GBP', 100, '2001-03-15', ?)")
             ->execute([$tenantId, $title, $statusId ?: null, $ccId]);
    };
    $po('ZZRP on A', $a); $po('ZZRP on A1', $a1); $po('ZZRP on B', $b); $po('ZZRP no cost centre', null);

    $titles = function (array $o) use ($conn, $admin, $range, $tenant): array {
        $out = array_map(fn($r) => preg_replace('/^.* - /', '', $r['po']), rpPoList($conn, $admin, $o, $range, $tenant)['rows']);
        sort($out);
        return $out;
    };
    ok('every purchase order is the default (as every pack before)', $titles([]) === ['ZZRP no cost centre', 'ZZRP on A', 'ZZRP on A1', 'ZZRP on B'], json_encode($titles([])));
    ok('ticked A: A and the one beneath it, not B, not the one with none', $titles(['cc_mode' => 'chosen', 'cost_centres' => [$a]]) === ['ZZRP on A', 'ZZRP on A1'], json_encode($titles(['cc_mode' => 'chosen', 'cost_centres' => [$a]])));
    ok('ticked A1 only: just A1', $titles(['cc_mode' => 'chosen', 'cost_centres' => [$a1]]) === ['ZZRP on A1']);
    ok('only orders with no cost centre', $titles(['cc_mode' => 'none']) === ['ZZRP no cost centre'], json_encode($titles(['cc_mode' => 'none'])));
    ok('"only the ticked" with nothing ticked shows NOTHING, never everything', $titles(['cc_mode' => 'chosen', 'cost_centres' => []]) === []);

    $spend = rpPoSpend($conn, $admin, ['by' => 'cost_centre', 'currency' => 'GBP', 'chart' => 'hbar', 'limit' => 12, 'cc_mode' => 'chosen', 'cost_centres' => [$b]], $range, $tenant);
    $labels = json_encode($spend);
    ok('the spend chart follows the same rule (only B)', str_contains($labels, "ZZB$tag") && !str_contains($labels, "ZZA$tag"), substr($labels, 0, 300));
    $k = json_encode(rpPoKpis($conn, $admin, ['cc_mode' => 'none'], $range, $tenant));
    ok('the figures follow it too (one registered with no cost centre)', str_contains($k, '"value":"1"') || str_contains($k, '"value":1'), substr($k, 0, 300));

    $choices = rpOptionSource($conn, 'cost_centres', $admin);
    $names = array_column($choices, 'name');
    ok('the choices list the active cost centres, "CODE Name"', in_array("ZZA$tag Name ZZA$tag", array_map(fn($n) => preg_replace('/ \(.*\)$/', '', $n), $names), true), json_encode(array_slice($names, 0, 5)));
    $opts = rpPoCostCentreOpts();
    ok('every PO block has the two options', isset(rpHandlers()['po.list']['opts']['cc_mode'], rpHandlers()['po.spend']['opts']['cost_centres'], rpHandlers()['po.kpis']['opts']['cc_mode'], rpHandlers()['po.approval_times']['opts']['cc_mode']) && $opts['cc_mode']['default'] === 'all');
} finally {
    $conn->rollBack();
}
$left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZRP %'")->fetchColumn();
ok('nothing left behind', $left === 0, "$left left");
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
