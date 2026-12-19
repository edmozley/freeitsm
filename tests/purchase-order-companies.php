<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders with several companies (7.0.0 stage 3 - Ed, 19 Dec 2026; wiki
 * Purchase-Orders-Design, Decisions).
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-companies.php
 *
 * Adds a ZZ second company for the run, then checks: a PO sent to a supplier is FROM ITS
 * OWN COMPANY (name, tax ID; the organisation's logo when the company has none); a tax rate
 * kept to one company is refused on another's PO (a rate with no companies is everyone's,
 * one a PO already has stays); Company is an approval condition; each company's own
 * sending mailbox and terms, falling back to the install's. ZZ rows only, removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
function refused(callable $f): bool { try { $f(); } catch (ServiceError $e) { return true; } return false; }

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$made = ['tenant' => [], 'po' => [], 'rate' => [], 'mailbox' => [], 'settings' => []];
// The second company FIRST - before anything caches how many companies there are.
$conn->prepare("INSERT INTO tenants (name, slug, tax_id, is_active) VALUES ('ZZ Irish Branch Ltd', 'zz-irish-branch', 'IE1234567ZZ', 1)")->execute();
$b = (int)$conn->lastInsertId(); $made['tenant'][] = $b;
if (!PurchaseOrderTax::ready($conn) || !PurchaseOrdersService::deliveryCostReady($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$a = getDefaultTenantId($conn);
foreach (['po_lines_enabled', 'po_send_mailbox_id', 'po_send_terms'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}
$po = function (int $tenant, array $in) use ($conn, $ctx, &$made) {
    $id = PurchaseOrdersService::save($conn, $ctx, $in + ['company_id' => $tenant, 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZ Co Supplier', 'currency' => 'EUR', 'total' => '100']);
    $made['po'][] = $id;
    return $id;
};

try {
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '0']);
    ok('with a second company, the install is multi-company', isMultiTenant($conn));
    $poB = $po($b, ['title' => 'ZZ co B']);
    ok('the PO belongs to the company it was made for', PurchaseOrdersService::get($conn, $ctx, $poB)['tenant_id'] === $b);

    echo "\nFrom its own company\n" . str_repeat('=', 72) . "\n";
    $from = PurchaseOrdersService::companyFrom($conn, $b);
    ok('a PO is from its company\'s name, not the install\'s', $from['name'] === 'ZZ Irish Branch Ltd', $from['name']);
    ok('...with its tax ID', $from['tax_id'] === 'IE1234567ZZ');
    require_once __DIR__ . '/../includes/branding.php';
    ok('...and the organisation\'s logo when the company has none', $from['logo'] === brandingCustomLogoUrl($conn));
    $info = PurchaseOrdersService::supplierSendInfo($conn, $poB);
    ok('Send uses it', $info['org'] === 'ZZ Irish Branch Ltd' && $info['tax_id'] === 'IE1234567ZZ');

    echo "\nTax rates kept to companies\n" . str_repeat('=', 72) . "\n";
    $ie = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ IE VAT', 'percent' => '23', 'companies' => [$b]]);
    $all = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Zero all', 'percent' => '0']);
    $made['rate'] = [$ie, $all];
    $rates = array_column(PurchaseOrderTax::rates($conn), null, 'id');
    ok('the rate says which companies use it', $rates[$ie]['companies'] === [$b] && $rates[$all]['companies'] === []);
    $okB = $po($b, ['title' => 'ZZ co B taxed', 'tax_rate_id' => $ie]);
    ok('the company it is kept to can use it (100 + 23%)', abs(PurchaseOrdersService::get($conn, $ctx, $okB)['total'] - 123) < 0.001);
    ok('another company\'s PO cannot', refused(function () use ($po, $a, $ie) { $po($a, ['title' => 'ZZ co A taxed', 'tax_rate_id' => $ie]); }));
    ok('POSITIVE CONTROL: a rate with no companies is everyone\'s', !refused(function () use ($po, $a, $all) { $po($a, ['title' => 'ZZ co A zero', 'tax_rate_id' => $all]); }));
    PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ IE VAT', 'percent' => '23', 'companies' => [$a]], $ie);
    ok('a PO that already has a rate keeps it when the rate\'s companies change', !refused(function () use ($conn, $ctx, $okB) { PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ co B taxed (edited)'], $okB); }));

    echo "\nCompany as an approval condition\n" . str_repeat('=', 72) . "\n";
    ok('Company is offered in "Only when" and "Use this chain when"', in_array('Company', PurchaseOrdersService::approvalFieldLabels(), true));
    [$answers, $labels] = PurchaseOrdersService::approvalFields($conn, $poB);
    ok('the PO answers it with its company\'s name', ($answers['company'] ?? '') === 'ZZ Irish Branch Ltd' && ($labels['company'] ?? '') === 'Company', json_encode($answers));
    require_once __DIR__ . '/../includes/approval_rules.php';
    $when = ['match' => 'all', 'rules' => [['question' => 'Company', 'op' => 'equals', 'value' => 'ZZ Irish Branch Ltd']]];
    $norm = approvalNormaliseWhen($when, 'ZZ', function ($m) { throw new RuntimeException($m); });
    ok('a rule "Company is ZZ Irish Branch Ltd" applies to its PO', approvalConditionApplies($norm, $answers, $labels)[0]);
    [$answersA, $labelsA] = PurchaseOrdersService::approvalFields($conn, $po($a, ['title' => 'ZZ co A plain']));
    ok('...and not to the other company\'s', !approvalConditionApplies($norm, $answersA, $labelsA)[0]);

    echo "\nEach company's own mailbox and terms\n" . str_repeat('=', 72) . "\n";
    $conn->prepare("INSERT INTO target_mailboxes (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri, imap_server, target_mailbox, is_active) VALUES (?, 'imap', '', '', '', '', 'x', ?, 1)")->execute(['ZZ install box', 'zz1@example.invalid']);
    $mb1 = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO target_mailboxes (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri, imap_server, target_mailbox, is_active) VALUES (?, 'imap', '', '', '', '', 'x', ?, 1)")->execute(['ZZ Irish box', 'zz2@example.invalid']);
    $mb2 = (int)$conn->lastInsertId();
    $made['mailbox'] = [$mb1, $mb2];
    PurchaseOrdersService::saveSettings($conn, ['send_mailbox_id' => $mb1, 'send_terms' => 'ZZ install terms']);
    ok('with nothing of its own, a company uses the install\'s', PurchaseOrdersService::sendSettingsFor($conn, $b) === ['mailbox_id' => $mb1, 'terms' => 'ZZ install terms']);
    PurchaseOrdersService::saveCompanySendSettings($conn, [['tenant_id' => $b, 'send_mailbox_id' => $mb2, 'send_terms' => 'ZZ Irish terms']]);
    ok('a company\'s own mailbox and terms win', PurchaseOrdersService::sendSettingsFor($conn, $b) === ['mailbox_id' => $mb2, 'terms' => 'ZZ Irish terms']);
    ok('...for that company only', PurchaseOrdersService::sendSettingsFor($conn, $a)['mailbox_id'] === $mb1);
    $info = PurchaseOrdersService::supplierSendInfo($conn, $poB);
    ok('Send names the company\'s mailbox and prints its terms', $info['mailbox'] === 'ZZ Irish box' && $info['terms'] === 'ZZ Irish terms');
    PurchaseOrdersService::saveCompanySendSettings($conn, [['tenant_id' => $b, 'send_mailbox_id' => '', 'send_terms' => '']]);
    ok('cleared, it falls back to the install\'s again', PurchaseOrdersService::sendSettingsFor($conn, $b) === ['mailbox_id' => $mb1, 'terms' => 'ZZ install terms']);
    ok('a mailbox that does not exist is refused', refused(function () use ($conn, $b) { PurchaseOrdersService::saveCompanySendSettings($conn, [['tenant_id' => $b, 'send_mailbox_id' => 99999999]]); }));
} finally {
    foreach ($made['po'] as $id) $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    foreach ($made['rate'] as $id) $conn->exec("DELETE FROM purchase_order_tax_rates WHERE id = " . (int)$id);
    foreach ($made['mailbox'] as $id) $conn->exec("DELETE FROM target_mailboxes WHERE id = " . (int)$id);
    foreach ($made['tenant'] as $id) {
        $conn->exec("DELETE FROM purchase_order_company_settings WHERE tenant_id = " . (int)$id);
        $conn->exec("DELETE FROM tenants WHERE id = " . (int)$id);
    }
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ co %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM tenants WHERE name = 'ZZ Irish Branch Ltd'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
