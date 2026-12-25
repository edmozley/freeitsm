<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * REST API v1 /purchase-orders (7.0.0, discussion #559) through the real web server:
 * list with filters, get (lines, links, documents), create, update, history, spend,
 * statuses, delete - and the two rules around them: a key's permission is not enough
 * on its own (its analyst also needs Register / Delete, as on the screens), and a key
 * without the permission is refused.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/purchase-orders-api.php
 *
 * Makes ZZ purchase orders, a ZZ analyst and ZZ API keys, and removes them in finally.
 * The final cap cases add 500/501 isolated rows, also tracked and deleted by id.
 * Refuses to run unless config.php points at FREEITSM_TEST_DATABASE.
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
require_once 'includes/services/purchase_orders.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!PurchaseOrdersService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['keys' => [], 'analyst' => 0, 'supplier' => 0];
$capIds = [];

/** The REST API with a key. */
$rest = function (string $method, string $path, string $key, ?array $body = null) use ($base): array {
    [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($q !== '' ? '&' . $q : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
          CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']];
    if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
};
/** A ZZ key for an analyst with these permissions; returns the secret. */
$key = function (int $analystId, array $perms, string $name) use ($conn, &$made): string {
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, rate_limit_per_minute, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, 1000, UTC_TIMESTAMP())')
         ->execute(["ZZ PO $name", substr($k, 0, 12), hash('sha256', $k), $analystId, json_encode($perms)]);
    $made['keys'][] = (int)$conn->lastInsertId();
    return $k;
};

try {
    $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES ('ZZ PO API Supplier Ltd', 1)")->execute();
    $sup = $made['supplier'] = (int)$conn->lastInsertId();
    $full = $key($admin, ['purchase_orders' => ['read', 'create', 'update', 'delete']], 'full');
    $read = $key($admin, ['purchase_orders' => ['read']], 'read');
    $none = $key($admin, ['tickets' => ['read']], 'none');

    // An analyst with the module but neither Register nor Delete.
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules) VALUES ('zz_po_api', '', 'ZZ PO Api', 'zz-po-api@example.invalid', 1, 0, 0)")->execute();
    $plain = $made['analyst'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'purchase-orders')")->execute([$plain]);
    $plainKey = $key($plain, ['purchase_orders' => ['read', 'create', 'update', 'delete']], 'plain');

    echo "\nCreate, read, change\n";
    [$st, $j] = $rest('POST', '/purchase-orders', $full, ['title' => 'ZZ API laptops', 'direction' => 'issued', 'party_type' => 'supplier',
        'supplier_id' => $sup, 'their_reference' => 'ZZ-API-1', 'total' => 1499.99, 'currency' => 'GBP', 'po_date' => '2026-12-01']);
    $id = (int)($j['data']['id'] ?? 0);
    check('POST /purchase-orders registers a PO (201)', $st === 201 && $id > 0, json_encode($j));
    check('...with its number issued', !empty($j['data']['number']), json_encode($j['data'] ?? null));
    check('...and the supplier as the other party', ($j['data']['supplier']['id'] ?? 0) === $sup && ($j['data']['party'] ?? '') === 'ZZ PO API Supplier Ltd');
    check('...lines, links and documents on the full record', isset($j['data']['lines'], $j['data']['links'], $j['data']['documents']));

    [$st, $j] = $rest('GET', '/purchase-orders?q=ZZ-API-1', $read);
    check('GET /purchase-orders?q= finds it by their number', $st === 200 && count($j['data'] ?? []) === 1 && ($j['data'][0]['id'] ?? 0) === $id, json_encode($j));
    check('...paged, with a total', ($j['meta']['total'] ?? null) === 1 && ($j['meta']['page'] ?? null) === 1, json_encode($j['meta'] ?? null));
    [$st, $j] = $rest('GET', "/purchase-orders?supplier_id=$sup&direction=received", $read);
    check('filters combine (issued PO, direction=received: none)', $st === 200 && ($j['data'] ?? null) === [], json_encode($j));
    [$st] = $rest('GET', '/purchase-orders?direction=sideways', $read);
    check('a bad direction is a 400', $st === 400, (string)$st);

    [$st, $j] = $rest('PATCH', "/purchase-orders/$id", $full, ['title' => 'ZZ API laptops (12)', 'total' => 1799.99]);
    check('PATCH changes only what is sent', $st === 200 && ($j['data']['title'] ?? '') === 'ZZ API laptops (12)' && abs(($j['data']['total'] ?? 0) - 1799.99) < 0.001
        && ($j['data']['their_reference'] ?? '') === 'ZZ-API-1', json_encode($j));
    [$st, $j] = $rest('PATCH', "/purchase-orders/$id", $full, ['company_id' => 1]);
    check('a PO cannot move between companies (422)', $st === 422, (string)$st);
    [$st, $j] = $rest('GET', "/purchase-orders/$id/history", $read);
    check('GET /purchase-orders/{id}/history has the change', $st === 200 && (bool)array_filter($j['data'] ?? [], function ($h) { return $h['field'] === 'title'; }), json_encode($j));

    [$st, $j] = $rest('GET', '/purchase-orders/spend?by=supplier', $read);
    check('GET /purchase-orders/spend groups by supplier', $st === 200 && (bool)array_filter($j['data'] ?? [], function ($g) { return $g['group'] === 'ZZ PO API Supplier Ltd' && abs($g['total'] - 1799.99) < 0.001; }), json_encode($j));
    [$st] = $rest('GET', '/purchase-orders/spend?by=colour', $read);
    check('...and refuses an unknown grouping (400)', $st === 400, (string)$st);
    [$st, $j] = $rest('GET', '/purchase-order-statuses', $read);
    check('GET /purchase-order-statuses lists them with their stage', $st === 200 && !empty($j['data']) && isset($j['data'][0]['stage']), json_encode($j));

    echo "\nWho may\n";
    [$st] = $rest('POST', '/purchase-orders', $read, ['title' => 'ZZ API nope', 'party_type' => 'other', 'party_name' => 'ZZ Org']);
    check('a read-only key cannot register (403)', $st === 403, (string)$st);
    [$st] = $rest('GET', '/purchase-orders', $none);
    check('a key without purchase_orders cannot list (403)', $st === 403, (string)$st);
    [$st, $j] = $rest('GET', "/purchase-orders/$id", $plainKey);
    check('POSITIVE CONTROL: the plain analyst\'s key can read the PO', $st === 200 && ($j['data']['id'] ?? 0) === $id, json_encode($j));
    [$st, $j] = $rest('POST', '/purchase-orders', $plainKey, ['title' => 'ZZ API nope', 'party_type' => 'other', 'party_name' => 'ZZ Org']);
    check('...but a full key cannot register for an analyst without Register (403)', $st === 403 && ($j['error']['code'] ?? '') === 'forbidden', json_encode($j));
    [$st] = $rest('PATCH', "/purchase-orders/$id", $plainKey, ['title' => 'ZZ hijack']);
    check('...nor change one', $st === 403, (string)$st);
    [$st] = $rest('DELETE', "/purchase-orders/$id", $plainKey);
    check('...nor delete one', $st === 403, (string)$st);
    [$st] = $rest('GET', '/purchase-orders/999999999', $full);
    check('a PO that does not exist is a 404', $st === 404, (string)$st);

    echo "\nApprovals (7.0.0 stage 2)\n";
    require_once __DIR__ . '/../includes/approvals.php';
    $chainId = 0;
    if (approvalsReady($conn) && PurchaseOrdersService::stage2Ready($conn)) {
        $chainId = approvalSaveChain($conn, 'purchase_order', ['name' => 'ZZ PO API chain',
            'applies_when' => ['match' => 'all', 'rules' => [['question' => 'Supplier', 'op' => 'equals', 'value' => 'ZZ API approval org']]],
            'steps' => [['name' => 'ZZ checker', 'who' => 'person', 'approver_id' => (int)$made['analyst']]]]);
        $top = (int)$conn->query("SELECT COALESCE(MIN(display_order), 0) FROM approval_chains WHERE subject_type = 'purchase_order'")->fetchColumn();
        $conn->prepare("UPDATE approval_chains SET display_order = ? WHERE id = ?")->execute([$top - 1000, $chainId]);
        [$st, $j] = $rest('POST', '/purchase-orders', $full, ['title' => 'ZZ API approval', 'party_type' => 'other', 'party_name' => 'ZZ API approval org', 'total' => 500]);
        $aid = (int)($j['data']['id'] ?? 0);
        [$st, $j] = $rest('GET', "/purchase-orders/$aid/approval", $full);
        check('GET .../approval: never sent, so no status', $st === 200 && array_key_exists('status', $j['data'] ?? []) && $j['data']['status'] === null, json_encode($j));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval", $full);
        check('POST .../approval sends it (201), waiting at step 1 on the chain that fits', $st === 201 && ($j['data']['status'] ?? '') === 'pending' && ($j['data']['chain'] ?? '') === 'ZZ PO API chain', json_encode($j));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval/decision", $full, ['decision' => 'approved', 'typed_name' => 'ZZ Admin']);
        check('...the analyst who registered it cannot approve it (422)', $st === 422, json_encode($j));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval/decision", $plainKey, ['decision' => 'approved']);
        check('...a sign-off needs a typed name (422)', $st === 422, json_encode($j));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval/decision", $plainKey, ['decision' => 'approved', 'typed_name' => 'ZZ Checker', 'comment' => 'ZZ fine']);
        $so = $j['data']['signoffs'][0] ?? [];
        check('the approver approves through the API: approved, with the typed name and an IP address', $st === 200 && ($j['data']['status'] ?? '') === 'approved'
            && ($so['typed_name'] ?? '') === 'ZZ Checker' && ($so['ip_address'] ?? '') !== '', json_encode($j));
        check('...and the server wrote the signed record (file and SHA-256)', strlen((string)($j['data']['record']['sha256'] ?? '')) === 64, json_encode($j['data']['record'] ?? null));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval/reopen", $plainKey, ['reason' => 'ZZ']);
        check('reopening needs Register - the approver alone cannot (403)', $st === 403, json_encode($j));
        [$st, $j] = $rest('POST', "/purchase-orders/$aid/approval/reopen", $full, ['reason' => 'ZZ supplier changed the price']);
        check('POST .../approval/reopen with Register', $st === 200 && ($j['data']['status'] ?? '') === 'reopened', json_encode($j));
        [$st, $j] = $rest('GET', "/purchase-orders/$aid", $full);
        check('a PO now carries requested_by, category and expected_delivery_date', is_array($j['data'] ?? null) && array_key_exists('requested_by', $j['data']) && array_key_exists('category', $j['data']) && array_key_exists('expected_delivery_date', $j['data']), json_encode(array_keys($j['data'] ?? [])));
    } else {
        check('approvals need Database Verification on this install', false);
    }

    echo "\nStage 3: tax, budgets, what arrived\n";
    $zzRate = 0; $zzBudget = 0;
    try {
        $zzRate = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ API VAT', 'percent' => '20']);
        $actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
        $zzBudget = PurchaseOrderBudgets::save($conn, $actx, ['name' => 'ZZ API budget', 'budget_year' => (int)gmdate('Y'), 'amount' => '5000', 'currency' => 'GBP']);
        [$st, $j] = $rest('POST', '/purchase-orders', $full, ['title' => 'ZZ API taxed', 'direction' => 'issued', 'party_type' => 'supplier', 'supplier_id' => $sup,
            'total' => 1000, 'tax_rate_id' => $zzRate, 'budget_id' => $zzBudget, 'currency' => 'GBP', 'po_date' => gmdate('Y-m-d')]);
        $tid = (int)($j['data']['id'] ?? 0);
        check('POST with tax_rate_id: total 1200, total_net 1000, total_tax 200', $st === 201 && abs(($j['data']['total'] ?? 0) - 1200) < 0.001 && abs(($j['data']['total_net'] ?? 0) - 1000) < 0.001 && abs(($j['data']['total_tax'] ?? 0) - 200) < 0.001, json_encode($j['data'] ?? $j));
        check('...with its budget', ($j['data']['budget']['id'] ?? 0) === $zzBudget);
        [$st, $j] = $rest('PATCH', "/purchase-orders/$tid", $full, ['actual_cost' => 950]);
        check('PATCH actual_cost', $st === 200 && abs(($j['data']['actual_net'] ?? 0) - 950) < 0.001, json_encode($j['data']['actual_net'] ?? $j));
        [$st, $j] = $rest('GET', '/purchase-orders/budgets?year=' . gmdate('Y'), $read);
        $mine = array_values(array_filter($j['data'] ?? [], function ($b) use ($zzBudget) { return $b['id'] === $zzBudget; }));
        check('GET /purchase-orders/budgets lists it, with committed / spent / remaining', $st === 200 && $mine && array_key_exists('remaining', $mine[0]), json_encode($mine));
        [$st, $j] = $rest('GET', "/purchase-orders/budgets/$zzBudget", $read);
        check('GET /purchase-orders/budgets/{id} lists its POs and how each counts', $st === 200 && ($j['data']['purchase_orders'][0]['counts_as'] ?? '') === 'pending', json_encode($j['data']['purchase_orders'] ?? $j));
        [$st] = $rest('GET', '/purchase-orders/budgets/99999999', $read);
        check('...404 for a budget that does not exist', $st === 404, (string)$st);
        [$st, $j] = $rest('POST', "/purchase-orders/$tid/received", $full, ['received' => []]);
        check('POST .../received refuses while "Received quantity per line" is off', $st === 422 || $st === 400, $st . ' ' . json_encode($j));
    } finally {
        if ($zzBudget) { $conn->exec("UPDATE purchase_orders SET budget_id = NULL WHERE budget_id = " . (int)$zzBudget); $conn->exec("DELETE FROM purchase_order_budgets WHERE id = " . (int)$zzBudget); }
        if ($zzRate) { $conn->exec("UPDATE purchase_orders SET tax_rate_id = NULL WHERE tax_rate_id = " . (int)$zzRate); $conn->exec("DELETE FROM purchase_order_tax_rates WHERE id = " . (int)$zzRate); }
    }

    echo "\nDelete\n";
    [$st, $j] = $rest('DELETE', "/purchase-orders/$id", $full);
    check('DELETE /purchase-orders/{id}', $st === 200 && !empty($j['data']['deleted']), json_encode($j));
    [$st] = $rest('GET', "/purchase-orders/$id", $full);
    check('...and it is gone (404)', $st === 404, (string)$st);

    echo "\nList cap metadata\n";
    $capToken = 'ZZ API CAP' . getmypid();
    $capStatus = (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'new' AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
    if (!$capStatus) throw new RuntimeException('A New status is required for the cap fixtures.');
    $capInsert = $conn->prepare("INSERT INTO purchase_orders
        (title, direction, party_type, party_name, status_id, status_changed_datetime, created_datetime)
        VALUES (?, 'issued', 'other', ?, ?, '2000-01-01 00:00:00', ?)");
    for ($i = 0; $i < 500; $i++) {
        $capInsert->execute([$capToken . ' ' . $i, $capToken, $capStatus, gmdate('Y-m-d H:i:s')]);
        $capIds[] = (int)$conn->lastInsertId();
    }
    $capPath = '/purchase-orders?q=' . rawurlencode($capToken) . '&per_page=100';
    [$st, $j] = $rest('GET', $capPath, $read);
    check('exactly 500 matches is a full window, not a capped result', $st === 200 && ($j['meta']['total'] ?? null) === 500
        && ($j['meta']['capped'] ?? null) === false && count($j['data'] ?? []) === 100, json_encode($j['meta'] ?? $j));
    [$st, $j] = $rest('GET', $capPath . '&overdue=true', $read);
    check('the filtered path also distinguishes exactly 500', $st === 200 && ($j['meta']['total'] ?? null) === 500
        && ($j['meta']['capped'] ?? null) === false && count($j['data'] ?? []) === 100, json_encode($j['meta'] ?? $j));

    $capInsert->execute([$capToken . ' 500', $capToken, $capStatus, gmdate('Y-m-d H:i:s')]);
    $capIds[] = (int)$conn->lastInsertId();
    [$st, $j] = $rest('GET', $capPath, $read);
    check('match 501 sets capped while the documented window stays 500', $st === 200 && ($j['meta']['total'] ?? null) === 500
        && ($j['meta']['total_pages'] ?? null) === 5 && ($j['meta']['capped'] ?? null) === true, json_encode($j['meta'] ?? $j));
    [$st, $j] = $rest('GET', $capPath . '&overdue=true', $read);
    check('the filtered path marks match 501 from its existing result', $st === 200 && ($j['meta']['total'] ?? null) === 500
        && ($j['meta']['total_pages'] ?? null) === 5 && ($j['meta']['capped'] ?? null) === true, json_encode($j['meta'] ?? $j));
    [$st, $j] = $rest('GET', $capPath . '&page=6', $read);
    check('the cap flag remains visible on an empty page beyond the window', $st === 200 && ($j['data'] ?? null) === []
        && ($j['meta']['capped'] ?? null) === true, json_encode($j));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($capIds as $capId) $conn->exec('DELETE FROM purchase_orders WHERE id = ' . (int)$capId);
    foreach ($conn->query("SELECT id FROM purchase_orders WHERE title LIKE 'ZZ API %'")->fetchAll(PDO::FETCH_COLUMN) as $po) {
        try { $conn->exec("DELETE FROM approvals WHERE subject_type = 'purchase_order' AND subject_id = " . (int)$po); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$po);
    }
    try { $conn->exec("DELETE FROM approval_chains WHERE name = 'ZZ PO API chain'"); } catch (Throwable $e) {}
    foreach ($made['keys'] as $k) $conn->exec("DELETE FROM api_keys WHERE id = " . (int)$k);
    if ($made['analyst']) { $conn->exec("DELETE FROM analyst_modules WHERE analyst_id = " . $made['analyst']); $conn->exec("DELETE FROM analysts WHERE id = " . $made['analyst']); }
    if ($made['supplier']) $conn->exec("DELETE FROM suppliers WHERE id = " . $made['supplier']);
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ API %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM api_keys WHERE name LIKE 'ZZ PO %'")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
