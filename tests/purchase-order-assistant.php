<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The purchase order assistant - Fill from a document (7.0.0 stage 4; wiki
 * Purchase-Orders-Design "Stage 4").
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-assistant.php
 *   (+ FREEITSM_TEST_FAKE_AI_URL=<an OpenAI-compatible endpoint answering with canned JSON>
 *    to also run fillFromText() end to end, through the real provider code)
 *
 * No real AI is used. interpret() - where the rules are - is fed canned answers: the
 * supplier matched to the install's own (never made up, "Ltd" ignored), a tax rate only
 * when one has that percent and this company may use it, bad dates, negative and zero
 * numbers and empty lines dropped, the total net or gross as the document says, a warning
 * when the lines do not add up or the currency differs. Then the gates: the setting off,
 * no AI set up, no Register permission, no text. ZZ rows only, removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_order_assistant.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
/** A proposed field that is shown but not chosen: present, with a null value (TRAP: `?? 'x'` would turn that null into 'x'). */
function isNullValue($f): bool { return is_array($f) && array_key_exists('value', $f) && $f['value'] === null; }
function refusedWith(callable $f): ?string { try { $f(); } catch (ServiceError $e) { return $e->errorCode; } return null; }

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrderTax::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = getActiveTenantId($conn, $admin);
$made = ['supplier' => [], 'rate' => [], 'analyst' => [], 'settings' => []];
$aiKeys = ['purchase_orders_ai_provider', 'purchase_orders_ai_model', 'purchase_orders_ai_api_key', 'purchase_orders_ai_verify_ssl', 'purchase_orders_ai_compatible_base_url', 'po_ai_documents'];
foreach ($aiKeys as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}

try {
    $conn->prepare("INSERT INTO suppliers (legal_name, trading_name, is_active) VALUES ('ZZ Brightline Office Supplies Ltd', 'ZZ Brightline', 1)")->execute();
    $sup = (int)$conn->lastInsertId(); $made['supplier'][] = $sup;
    $r20 = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Assist 20', 'percent' => '20']);
    $made['rate'][] = $r20;

    echo "\nReading the answer\n" . str_repeat('=', 72) . "\n";
    ok('plain JSON is read', PurchaseOrderAssistant::decodeJson('{"a":1}') === ['a' => 1]);
    ok('...inside a code fence too', PurchaseOrderAssistant::decodeJson("```json\n{\"a\":2}\n```") === ['a' => 2]);
    ok('...or with a sentence around it', PurchaseOrderAssistant::decodeJson("Here it is: {\"a\":3} hope that helps") === ['a' => 3]);
    ok('not JSON at all is null', PurchaseOrderAssistant::decodeJson('I could not read it') === null);

    echo "\nThe supplier\n" . str_repeat('=', 72) . "\n";
    ok('matched by its legal name', (PurchaseOrderAssistant::matchSupplier($conn, 'ZZ Brightline Office Supplies Ltd')['id'] ?? 0) === $sup);
    ok('...or trading name, ignoring capitals', (PurchaseOrderAssistant::matchSupplier($conn, 'zz brightline')['id'] ?? 0) === $sup);
    ok('..."Limited" for "Ltd" is the same supplier', (PurchaseOrderAssistant::matchSupplier($conn, 'ZZ Brightline Office Supplies Limited')['id'] ?? 0) === $sup);
    ok('named exactly as the install has it (its legal name): no "read as" note, though labelled by its trading name', (function () use ($conn) { $p = PurchaseOrderAssistant::interpret($conn, ['supplier_name' => 'ZZ Brightline Office Supplies Ltd']); return array_key_exists('note', $p['fields']['supplier']) && $p['fields']['supplier']['note'] === null && $p['fields']['supplier']['label'] === 'ZZ Brightline'; })());
    ok('a supplier the install does not have is never made up', PurchaseOrderAssistant::matchSupplier($conn, 'ZZ Nobody Trading Co') === null);

    echo "\nA quote, interpreted\n" . str_repeat('=', 72) . "\n";
    $p = PurchaseOrderAssistant::interpret($conn, [
        'supplier_name' => 'ZZ Brightline Office Supplies Limited', 'their_reference' => 'Q-48211', 'document_date' => '2026-12-14',
        'expected_delivery_date' => '2026-12-31', 'currency' => 'gbp', 'title' => 'Office chairs for the second floor',
        'lines' => [['description' => 'Ergonomic chair', 'quantity' => 6, 'unit_price' => 189.5], ['description' => 'Delivery', 'quantity' => 1, 'unit_price' => 25],
                    ['description' => '', 'quantity' => 1, 'unit_price' => 5], ['description' => 'Free gift', 'quantity' => 0, 'unit_price' => 0], ['description' => 'Refund', 'quantity' => 1, 'unit_price' => -10]],
        'net_total' => 1162, 'tax_percent' => 20, 'gross_total' => 1394.4, 'prices_include_tax' => false,
    ], $tenant, 'GBP');
    $f = $p['fields'];
    ok('the supplier is the install\'s own, with a note of how it was read', ($f['supplier']['value'] ?? 0) === $sup && strpos((string)$f['supplier']['note'], 'Limited') !== false, json_encode($f['supplier'] ?? null));
    ok('their reference, dates and title come through', ($f['their_reference']['value'] ?? '') === 'Q-48211' && ($f['po_date']['value'] ?? '') === '2026-12-14' && ($f['expected_delivery_date']['value'] ?? '') === '2026-12-31' && isset($f['title']));
    ok('the currency is normalised (gbp -> GBP)', ($f['currency']['value'] ?? '') === 'GBP');
    ok('the tax rate is matched by its percent', ($f['tax_rate']['value'] ?? 0) === $r20);
    ok('empty, zero-quantity and negative lines are dropped (2 kept)', count($p['lines']) === 2, json_encode($p['lines']));
    ok('the total is the net, with the gross alongside', ($f['total']['value'] ?? 0) == 1162 && ($f['total']['gross'] ?? 0) == 1394.4);
    ok('lines that add up raise no warning', $p['warnings'] === [], json_encode($p['warnings']));

    $p = PurchaseOrderAssistant::interpret($conn, ['supplier_name' => 'ZZ Unknown Widgets', 'document_date' => '14/12/2026', 'currency' => 'EUR', 'tax_percent' => 17.5,
        'lines' => [['description' => 'Widget', 'quantity' => 2, 'unit_price' => 10]], 'net_total' => 99, 'prices_include_tax' => true, 'gross_total' => 118.8], $tenant, 'GBP');
    $f = $p['fields'];
    ok('an unknown supplier is offered by name, with no id', isNullValue($f['supplier'] ?? null) && ($f['supplier']['label'] ?? '') === 'ZZ Unknown Widgets');
    ok('a date not written YYYY-MM-DD is left out', !isset($f['po_date']));
    ok('no rate with that percent: shown, not chosen', isNullValue($f['tax_rate'] ?? null) && strpos((string)$f['tax_rate']['note'], 'Tax rates') !== false);
    ok('prices including tax: the total is the gross', ($f['total']['value'] ?? 0) == 118.8);
    ok('a different currency and lines that do not add up are warned about', count($p['warnings']) === 2, json_encode($p['warnings']));

    $other = (int)$conn->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM tenants")->fetchColumn();
    PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Assist 20', 'percent' => '20', 'companies' => [$tenant]], $r20);
    $p = PurchaseOrderAssistant::interpret($conn, ['tax_percent' => 20], $other);
    ok('a rate kept to another company is not chosen', isNullValue($p['fields']['tax_rate'] ?? null));
    $p = PurchaseOrderAssistant::interpret($conn, []);
    ok('an empty answer proposes nothing', $p['fields'] === [] && $p['lines'] === []);

    echo "\nThe gates\n" . str_repeat('=', 72) . "\n";
    $doc = "ZZ Brightline Office Supplies Ltd\nQuote Q-48211\n6 x Ergonomic chair 189.50\nNet 1137.00 VAT 20% 227.40 Total 1364.40";
    PurchaseOrdersService::writeSettings($conn, ['po_ai_documents' => '0']);
    $conn->exec("DELETE FROM system_settings WHERE setting_key LIKE 'purchase\\_orders\\_ai\\_%'");
    ok('no AI set up: refused, saying where to set one', refusedWith(function () use ($conn, $ctx, $doc) { PurchaseOrderAssistant::fillFromText($conn, $ctx, $doc); }) === 'not_ready');
    $fake = getenv('FREEITSM_TEST_FAKE_AI_URL') ?: 'http://127.0.0.1:9/zz-no-ai';
    aiSettingsSave($conn, PurchaseOrderAssistant::NS, ['provider' => 'openai_compatible', 'model' => 'zz-fake', 'compatible_base_url' => $fake]);
    ok('an AI is set up (a custom endpoint needs no key)', PurchaseOrderAssistant::ready($conn));
    ok('reading documents switched off (the default): refused', refusedWith(function () use ($conn, $ctx, $doc) { PurchaseOrderAssistant::fillFromText($conn, $ctx, $doc); }) === 'not_allowed');
    PurchaseOrdersService::writeSettings($conn, ['po_ai_documents' => '1']);
    ok('switched on: Fill is offered to someone who can register', PurchaseOrderAssistant::availability($conn, $ctx)['fill'] === true);
    ok('no text (a scanned PDF): refused, saying paste it', refusedWith(function () use ($conn, $ctx) { PurchaseOrderAssistant::fillFromText($conn, $ctx, '   '); }) === 'no_text');
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES ('zz_assist_viewer', 'x', 'ZZ Viewer', 'zz.assist@example.invalid', 1, 0)")->execute();
    $viewer = (int)$conn->lastInsertId(); $made['analyst'][] = $viewer;
    $vctx = new ActorContext($viewer, null, 'ui', 'en', 'ZZ Viewer');
    ok('someone without Register is not offered it', PurchaseOrderAssistant::availability($conn, $vctx)['fill'] === false);
    ok('...and is refused', refusedWith(function () use ($conn, $vctx, $doc) { PurchaseOrderAssistant::fillFromText($conn, $vctx, $doc); }) === 'forbidden');

    if (getenv('FREEITSM_TEST_FAKE_AI_URL')) {
        echo "\nEnd to end, through the provider code and a fake AI\n" . str_repeat('=', 72) . "\n";
        $p = PurchaseOrderAssistant::fillFromText($conn, $ctx, $doc, $tenant, 'GBP');
        ok('the fake AI\'s answer comes back as a proposal', ($p['fields']['their_reference']['value'] ?? '') === 'Q-48211' && count($p['lines']) >= 1, json_encode($p));
    } else {
        $err = refusedWith(function () use ($conn, $ctx, $doc) { PurchaseOrderAssistant::fillFromText($conn, $ctx, $doc); });
        ok('an AI that cannot be reached says so (not a crash)', $err === 'ai_failed', (string)$err);
    }
} finally {
    foreach ($made['supplier'] as $id) $conn->exec("DELETE FROM suppliers WHERE id = " . (int)$id);
    foreach ($made['rate'] as $id) $conn->exec("DELETE FROM purchase_order_tax_rates WHERE id = " . (int)$id);
    foreach ($made['analyst'] as $id) $conn->exec("DELETE FROM analysts WHERE id = " . (int)$id);
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM suppliers WHERE legal_name LIKE 'ZZ Brightline%'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
