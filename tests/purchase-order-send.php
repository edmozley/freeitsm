<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders - an issued PO sent to its supplier (7.0.0 stage 3 slice 4; wiki
 * Purchase-Orders-Design "Stage 3").
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-send.php
 *
 * Sends through a ZZ mailbox pointed at tests/helpers/smtp-sink.php on 127.0.0.1, which
 * catches the email - nothing reaches a real person. Checks: only issued, numbered POs;
 * with approval chains, only once fully approved; no mailbox chosen = a clear refusal;
 * addresses checked; the email carries the PDF; the PO moves to Ordered, the PDF is filed
 * in its folder and history says who it went to; a budget on Block stops it before
 * anything is sent; a failed send puts the status back. ZZ rows only, removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/encryption.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
function refusedWith(callable $f): ?string {
    try { $f(); } catch (ServiceError $e) { return $e->errorCode; }
    return null;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::deliveryCostReady($conn) || !PurchaseOrderBudgets::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['po' => [], 'mailbox' => [], 'budget' => [], 'chain' => [], 'supplier' => [], 'settings' => []];
foreach (['po_send_mailbox_id', 'po_send_terms', 'po_budget_over'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}
$port = 25250 + random_int(0, 400);
$sinkFile = tempnam(sys_get_temp_dir(), 'zzsink');
$sink = function (int $count = 1) use ($port, $sinkFile) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/helpers/smtp-sink.php', (string)$port, $sinkFile, (string)$count, '20'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);   // "listening"
    return [$p, $pipes];
};
$pdf = "%PDF-1.4\n% ZZ test purchase order\n%%EOF\n";
$stage = function (string $s) use ($conn) { return (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = " . $conn->quote($s) . " ORDER BY display_order LIMIT 1")->fetchColumn(); };
$stageOf = function (int $po) use ($conn, $ctx) { return PurchaseOrdersService::get($conn, $ctx, $po)['stage']; };

try {
    $conn->prepare("INSERT INTO suppliers (legal_name, address_line_1, city, is_active) VALUES ('ZZ Send Supplier Ltd', '1 ZZ Street', 'Zedtown', 1)")->execute();
    $sup = (int)$conn->lastInsertId(); $made['supplier'][] = $sup;
    $conn->prepare("INSERT INTO contacts (supplier_id, first_name, surname, email, is_active) VALUES (?, 'Zara', 'Zedd', 'orders@zz-supplier.example.invalid', 1)")->execute([$sup]);
    $mk = function (array $in) use ($conn, $ctx, $sup, &$made) {
        $id = PurchaseOrdersService::save($conn, $ctx, $in + ['party_type' => 'supplier', 'supplier_id' => $sup, 'currency' => 'GBP', 'total' => '100']);
        $made['po'][] = $id;
        return $id;
    };

    echo "\nWhat may be sent\n" . str_repeat('=', 72) . "\n";
    $rcv = $mk(['title' => 'ZZ send received', 'direction' => 'received']);
    ok('a received PO is not sent to a supplier', PurchaseOrdersService::supplierSendInfo($conn, $rcv)['blocked'] !== null);
    $po = $mk(['title' => 'ZZ send issued', 'direction' => 'issued', 'status_id' => $stage('approved')]);
    $info = PurchaseOrdersService::supplierSendInfo($conn, $po);
    ok('an issued, numbered PO may be sent (no approval chains)', $info['blocked'] === null, (string)$info['blocked']);
    ok('the supplier\'s contacts are suggested', in_array('orders@zz-supplier.example.invalid', array_column($info['to'], 'email'), true));
    ok('the supplier\'s address is there for the PDF', ($info['supplier']['address'] ?? []) === ['1 ZZ Street', 'Zedtown'], json_encode($info['supplier']));
    $chain = approvalSaveChain($conn, 'purchase_order', ['name' => 'ZZ send chain', 'steps' => [['name' => 'ZZ', 'who' => 'person', 'approver_id' => $admin]]]);
    $made['chain'][] = $chain;
    ok('with an approval chain, a PO that is not fully approved is not sent', PurchaseOrdersService::supplierSendInfo($conn, $po)['blocked'] !== null);
    ok('...and Send refuses it', refusedWith(function () use ($conn, $ctx, $po, $pdf) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $po, $pdf, 'a@zz.example.invalid'); }) === 'not_sendable');
    $conn->exec("DELETE FROM approval_chains WHERE id = " . (int)$chain);
    $made['chain'] = [];

    PurchaseOrdersService::writeSettings($conn, ['po_send_mailbox_id' => '0']);
    ok('no mailbox chosen: a clear refusal', refusedWith(function () use ($conn, $ctx, $po, $pdf) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $po, $pdf, 'a@zz.example.invalid'); }) === 'no_mailbox');

    // A ZZ mailbox that sends to the sink: plain SMTP on 127.0.0.1, no TLS, no login.
    $enc = function ($v) { return function_exists('encryptValue') ? encryptValue($v) : $v; };
    $conn->prepare("INSERT INTO target_mailboxes (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri, imap_server, target_mailbox, imap_username, smtp_server, smtp_port, smtp_encryption, smtp_auth_enabled, is_active)
                    VALUES ('ZZ PO sender', 'imap', '', '', '', '', '127.0.0.1', 'po@zz.example.invalid', ?, '127.0.0.1', ?, 'none', 0, 1)")->execute([$enc('zz'), $port]);
    $mb = (int)$conn->lastInsertId(); $made['mailbox'][] = $mb;
    PurchaseOrdersService::saveSettings($conn, ['send_mailbox_id' => $mb, 'send_terms' => "ZZ terms line 1\r\nZZ terms line 2"]);
    ok('the terms are kept as plain text with plain line breaks', PurchaseOrdersService::settings($conn)['send_terms'] === "ZZ terms line 1\nZZ terms line 2");
    ok('a bad address is refused', refusedWith(function () use ($conn, $ctx, $po, $pdf) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $po, $pdf, 'not-an-address'); }) === 'invalid_field');
    ok('something that is not a PDF is refused', refusedWith(function () use ($conn, $ctx, $po) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $po, 'hello', 'a@zz.example.invalid'); }) === 'not_pdf');

    echo "\nSending\n" . str_repeat('=', 72) . "\n";
    [$p, $pipes] = $sink(1);
    $r = PurchaseOrdersService::sendToSupplier($conn, $ctx, $po, $pdf, 'orders@zz-supplier.example.invalid', "ZZ please deliver to reception");
    proc_close($p);
    $mail = (string)file_get_contents($sinkFile);
    ok('it is sent to the address given', $r['to'] === ['orders@zz-supplier.example.invalid'] && strpos($mail, 'orders@zz-supplier.example.invalid') !== false);
    $number = PurchaseOrdersService::get($conn, $ctx, $po)['number'];
    ok('the email carries the PDF, named after the PO', strpos($mail, 'application/pdf') !== false && strpos($mail, 'Purchase order ' . $number . '.pdf') !== false && strpos($mail, 'JVBERi0xLjQ') !== false);
    // The HTML part is base64 - decode the parts to read it.
    $decoded = '';
    $decoded = preg_match('/text\/html[^\n]*\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n([A-Za-z0-9+\/=\r\n]+)/', $mail, $hm) ? (string)base64_decode(preg_replace('/\s+/', '', $hm[1])) : '';
    ok('the message typed is in the email', strpos($decoded, 'ZZ please deliver to reception') !== false);
    ok('the subject names the organisation it is from', (bool)preg_match('/^Subject: Purchase order \S+ - \S/m', $mail), (string)(preg_match('/^Subject:.*$/m', $mail, $sm) ? $sm[0] : ''));
    ok('the PO moves to Ordered', $stageOf($po) === 'ordered');
    $doc = $conn->prepare("SELECT 1 FROM files_items WHERE id = ?");
    $doc->execute([(int)$r['item_id']]);
    ok('the PDF sent is filed in the PO\'s folder', $r['item_id'] && (bool)$doc->fetchColumn());
    $h = $conn->query("SELECT new_value FROM purchase_order_audit WHERE purchase_order_id = $po AND field_name = 'sent_to_supplier'")->fetchColumn();
    ok('history says who it went to', $h === 'orders@zz-supplier.example.invalid', (string)$h);
    ok('Send shows when and to whom it last went', (PurchaseOrdersService::supplierSendInfo($conn, $po)['sent']['to'] ?? '') === 'orders@zz-supplier.example.invalid');

    echo "\nWhen it must not go\n" . str_repeat('=', 72) . "\n";
    $failPo = $mk(['title' => 'ZZ send fails', 'direction' => 'issued', 'status_id' => $stage('approved')]);
    // No sink listening on the port: the send fails.
    $err = refusedWith(function () use ($conn, $ctx, $failPo, $pdf) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $failPo, $pdf, 'a@zz.example.invalid'); });
    ok('a failed send says so', $err === 'send_failed', (string)$err);
    ok('...and puts the status back (not left as Ordered)', $stageOf($failPo) === 'approved', (string)$stageOf($failPo));

    $b = PurchaseOrderBudgets::save($conn, $ctx, ['name' => 'ZZ send budget', 'budget_year' => (int)gmdate('Y'), 'amount' => '50', 'currency' => 'GBP']);
    $made['budget'][] = $b;
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'block']);
    $over = $mk(['title' => 'ZZ send over budget', 'direction' => 'issued', 'budget_id' => $b, 'status_id' => $stage('approved')]);
    file_put_contents($sinkFile, '');
    [$p, $pipes] = $sink(1);
    $err = refusedWith(function () use ($conn, $ctx, $over, $pdf) { PurchaseOrdersService::sendToSupplier($conn, $ctx, $over, $pdf, 'a@zz.example.invalid'); });
    proc_terminate($p); proc_close($p);
    ok('a budget on Block stops it (100 on a budget of 50)', $err === 'over_budget', (string)$err);
    ok('...before anything was sent', trim((string)file_get_contents($sinkFile)) === '');
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'warn']);
} finally {
    foreach ($made['po'] as $id) {
        $f = $conn->query("SELECT files_folder_id FROM purchase_orders WHERE id = " . (int)$id)->fetchColumn();
        if ($f) {
            foreach ($conn->query("SELECT id FROM files_items WHERE folder_id = " . (int)$f)->fetchAll(PDO::FETCH_COLUMN) as $it) {
                $conn->exec("UPDATE files_items SET current_version_id = NULL WHERE id = " . (int)$it);
                $conn->exec("DELETE FROM files_versions WHERE item_id = " . (int)$it);
                $conn->exec("DELETE FROM files_audit WHERE item_id = " . (int)$it);
                $conn->exec("DELETE FROM files_items WHERE id = " . (int)$it);
            }
            $conn->exec("DELETE FROM files_folders WHERE id = " . (int)$f);
        }
        $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    }
    foreach ($made['chain'] as $id) $conn->exec("DELETE FROM approval_chains WHERE id = " . (int)$id);
    foreach ($made['budget'] as $id) $conn->exec("DELETE FROM purchase_order_budgets WHERE id = " . (int)$id);
    foreach ($made['mailbox'] as $id) { $conn->exec("DELETE FROM email_send_log WHERE mailbox_id = " . (int)$id); $conn->exec("DELETE FROM target_mailboxes WHERE id = " . (int)$id); }
    foreach ($made['supplier'] as $id) { $conn->exec("DELETE FROM contacts WHERE supplier_id = " . (int)$id); $conn->exec("DELETE FROM suppliers WHERE id = " . (int)$id); }
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    @unlink($sinkFile);
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ send%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM target_mailboxes WHERE name = 'ZZ PO sender'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
