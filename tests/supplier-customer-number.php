<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A supplier's customer number for us (#601).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/supplier-customer-number.php
 *
 * The number is stored ONCE, on the supplier, and read everywhere the supplier is used:
 * the supplier list, a contract, a purchase order (its page, its REST shape, the supplier
 * picker) and the address suggestions when emailing from a ticket. Proves it is saved,
 * checked (100 characters), cleared, and that changing it on the supplier changes what a
 * PO already made shows - nothing keeps a copy. A non-supplier PO has none. Everything
 * ZZ is removed in finally.
 *
 * @wiki Contracts-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/contracts.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/services/tickets.php';
require_once __DIR__ . '/../includes/services/address_suggest.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || $base === '') { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Refusing: config.php does not use $expected\n"; exit(2); }
if (!ContractsService::supplierCustomerNumberReady($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}

$tag = 'ZZCN' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$_SESSION = ['analyst_id' => $admin];
$made = ['supplier' => [], 'contract' => [], 'po' => [], 'ticket' => [], 'session' => null];
$poCounters = PurchaseOrdersService::ready($conn) ? $conn->query("SELECT counter_key, next_value FROM purchase_order_number_counters")->fetchAll(PDO::FETCH_KEY_PAIR) : [];

$sid = 'zzcn' . bin2hex(random_bytes(6));
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
file_put_contents($made['session'] = "$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
$get = function (string $path) use ($base, $sid): array {
    $ch = curl_init("$base/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
    $b = (string)curl_exec($ch);
    return json_decode($b, true) ?: ['_raw' => substr($b, 0, 300)];
};
$readNo = function (int $id) use ($conn) { $s = $conn->prepare('SELECT customer_number FROM suppliers WHERE id = ?'); $s->execute([$id]); return $s->fetchColumn(); };

try {
    echo "On the supplier\n";
    $sup = ContractsService::saveSupplier($conn, $ctx, ['legal_name' => "$tag Harbour Supplies Ltd", 'ticket_email' => strtolower($tag) . '@desk.example', 'customer_number' => '  KD-48213  ']);
    $supId = $made['supplier'][] = (int)$sup['id'];
    ok('it is saved, trimmed', $readNo($supId) === 'KD-48213', (string)$readNo($supId));
    $err = null;
    try { ContractsService::saveSupplier($conn, $ctx, ['id' => $supId, 'customer_number' => str_repeat('9', 101)]); } catch (ServiceError $e) { $err = $e->getMessage(); }
    ok('more than 100 characters is refused', $err !== null && str_contains($err, '100'), (string)$err);
    ok('...and the number is unchanged', $readNo($supId) === 'KD-48213');
    ContractsService::saveSupplier($conn, $ctx, ['id' => $supId, 'comments' => 'ZZ']);
    ok('saving other fields keeps it', $readNo($supId) === 'KD-48213');
    $list = $get('api/contracts/get_suppliers.php');
    $row = array_values(array_filter($list['suppliers'] ?? [], fn($s) => (int)$s['id'] === $supId))[0] ?? [];
    ok('the supplier list returns it', ($row['customer_number'] ?? null) === 'KD-48213', $row ?: $list);
    require_once __DIR__ . '/../api/v1/lib/response.php';
    require_once __DIR__ . '/../api/v1/resources/contracts.php';
    $r = $conn->query(apiSupplierSelect() . ' WHERE s.id = ' . $supId)->fetch(PDO::FETCH_ASSOC);
    ok('the REST supplier shape has it', (apiSerializeSupplier($r)['customer_number'] ?? null) === 'KD-48213');

    echo "On a contract\n";
    $c = ContractsService::saveContract($conn, $ctx, ['contract_number' => $tag, 'title' => "$tag support contract", 'supplier_id' => $supId]);
    $cid = $made['contract'][] = (int)$c['id'];
    $cr = $get('api/contracts/get_contract.php?id=' . $cid);
    ok('the contract shows the supplier\'s number', ($cr['contract']['supplier_customer_number'] ?? null) === 'KD-48213', $cr);

    if (PurchaseOrdersService::ready($conn)) {
        echo "On a purchase order\n";
        $po = $made['po'][] = PurchaseOrdersService::save($conn, $ctx, ['direction' => 'issued', 'party_type' => 'supplier', 'supplier_id' => $supId,
            'title' => "$tag order", 'currency' => 'GBP', 'total' => '100', 'po_date' => gmdate('Y-m-d')]);
        $p = PurchaseOrdersService::get($conn, $ctx, $po);
        ok('the PO shows it', ($p['supplier_customer_number'] ?? null) === 'KD-48213', $p['supplier_customer_number'] ?? 'none');
        ok('the PO keeps no copy of its own', !in_array('customer_number', array_column($conn->query('SHOW COLUMNS FROM purchase_orders')->fetchAll(PDO::FETCH_ASSOC), 'Field'), true));
        ContractsService::saveSupplier($conn, $ctx, ['id' => $supId, 'customer_number' => 'KD-99999']);
        ok('changed on the supplier, the existing PO shows the new number', (PurchaseOrdersService::get($conn, $ctx, $po)['supplier_customer_number'] ?? null) === 'KD-99999');
        require_once __DIR__ . '/../api/v1/resources/purchase_orders.php';
        $other = $made['po'][] = PurchaseOrdersService::save($conn, $ctx, ['direction' => 'issued', 'party_type' => 'other', 'party_name' => "$tag one-off",
            'title' => "$tag order", 'currency' => 'GBP', 'total' => '10', 'po_date' => gmdate('Y-m-d')]);
        ok('a one-off organisation\'s PO has none', array_key_exists('supplier_customer_number', PurchaseOrdersService::get($conn, $ctx, $other))
            && PurchaseOrdersService::get($conn, $ctx, $other)['supplier_customer_number'] === null);
        $pick = $get('api/purchase-orders/po.php?action=suppliers&q=' . urlencode($tag));
        $hit = array_values(array_filter($pick['items'] ?? [], fn($i) => (int)$i['id'] === $supId))[0] ?? [];
        ok('the supplier picker shows it under the name', str_contains((string)($hit['sub'] ?? ''), 'KD-99999'), $hit ?: $pick);
        $byNo = $get('api/purchase-orders/po.php?action=suppliers&q=KD-99999');
        ok('...and finds the supplier by it', (bool)array_filter($byNo['items'] ?? [], fn($i) => (int)$i['id'] === $supId), $byNo);
    }

    echo "Emailing them from a ticket\n";
    $user = (int)$conn->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
    $t = $made['ticket'][] = TicketsService::createTicket($conn, $ctx, getDefaultTenantId($conn), ['subject' => "$tag ticket", 'user_id' => $user], null, 'ZZ test');
    $sug = AddressSuggest::search($conn, $admin, $t, $tag);
    $desk = array_values(array_filter($sug, fn($s) => $s['source'] === 'service_desk'))[0] ?? [];
    ok('the service desk suggestion carries it', ($desk['customer_number'] ?? null) === 'KD-99999', $sug);

    echo "Clearing it\n";
    ContractsService::saveSupplier($conn, $ctx, ['id' => $supId, 'customer_number' => '']);
    ok('an empty box clears it', $readNo($supId) === null);
    if (!empty($po)) ok('...and the PO shows none', PurchaseOrdersService::get($conn, $ctx, $po)['supplier_customer_number'] === null);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['po'] as $id) $conn->exec('DELETE FROM purchase_orders WHERE id = ' . (int)$id);
    if ($poCounters) {
        $conn->exec('DELETE FROM purchase_order_number_counters');
        $ins = $conn->prepare('INSERT INTO purchase_order_number_counters (counter_key, next_value) VALUES (?, ?)');
        foreach ($poCounters as $k => $v) $ins->execute([$k, $v]);
    }
    // A ticket is removed outright, with every row that points at it - deleteTicket() only moves it to the trash.
    $t = array_values(array_filter(array_map('intval', $made['ticket'])));
    if ($t) {
        $in = implode(',', $t);
        $tables = $conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME <> 'tickets'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) { try { $conn->exec("DELETE FROM `$tbl` WHERE ticket_id IN ($in)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM tickets WHERE id IN ($in)");
    }
    foreach ($made['contract'] as $id) { try { ContractsService::deleteContract($conn, $ctx, (int)$id); } catch (Throwable $e) { $conn->exec('DELETE FROM contracts WHERE id = ' . (int)$id); } }
    foreach ($made['supplier'] as $id) { try { ContractsService::deleteSupplier($conn, $ctx, (int)$id); } catch (Throwable $e) { $conn->exec('DELETE FROM suppliers WHERE id = ' . (int)$id); } }
    if ($made['session']) @unlink($made['session']);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM suppliers WHERE legal_name LIKE '$tag%') + (SELECT COUNT(*) FROM contracts WHERE contract_number = '$tag')"
        . (PurchaseOrdersService::ready($conn) ? " + (SELECT COUNT(*) FROM purchase_orders WHERE title = '$tag order')" : '') . " + (SELECT COUNT(*) FROM tickets WHERE subject = '$tag ticket')")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
