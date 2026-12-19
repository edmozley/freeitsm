<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders, stage 1 (7.0.0, discussion #559) - the service end to end.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-orders.php
 *
 * Registers ZZ purchase orders through PurchaseOrdersService and checks: numbering (on by
 * default, yearly, the direction part), the three kinds of other party, line items adding
 * up, history, the dashboard tiles and Overdue, links (and that a link a person cannot see
 * is left out), the documents folder (module-managed: access from the PO, never shares,
 * capped at Download, the original locked), and that someone without the module sees
 * nothing. Everything it makes is named ZZ and removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/files/acl.php';
require_once __DIR__ . '/../includes/i18n.php';   // t() - the record preview labels its fields

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['po' => [], 'supplier' => [], 'analyst' => [], 'settings' => []];
$tmp = [];

// Keep the install's own numbering and line settings, and put them back at the end.
foreach (['po_lines_enabled', 'po_number_format', 'po_number_enabled'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}

try {
    echo "\nRegistering\n" . str_repeat('=', 72) . "\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key IN ('po_number_format', 'po_number_enabled')");   // the defaults
    NumberingEngine::config($conn, PurchaseOrdersService::numberingProfile(), true);
    $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES ('ZZ PO Supplier Ltd', 1)")->execute();
    $sup = (int)$conn->lastInsertId();
    $made['supplier'][] = $sup;

    $a = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ laptops', 'direction' => 'received', 'party_type' => 'supplier',
        'supplier_id' => $sup, 'their_reference' => 'ZZ-THEIRS-1', 'total' => '1200.50', 'currency' => 'GBP']);
    $made['po'][] = $a;
    $po = PurchaseOrdersService::get($conn, $ctx, $a);
    ok('a PO is registered', $po['title'] === 'ZZ laptops');
    ok('it gets a number by default: PO-' . date('Y') . '-NNNN', (bool)preg_match('/^PO-' . date('Y') . '-\d{4}$/', $po['number']), $po['number']);
    ok('the other party is the supplier', $po['party'] === 'ZZ PO Supplier Ltd');
    ok('it starts in the default status', $po['status_id'] !== null && $po['stage'] === 'new', (string)$po['stage']);
    ok('the total is kept', abs($po['total'] - 1200.50) < 0.001);

    $b = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ one-off', 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZ One-off Org']);
    $made['po'][] = $b;
    $pb = PurchaseOrdersService::get($conn, $ctx, $b);
    ok('a one-off organisation can be the other party (@acelr22)', $pb['party'] === 'ZZ One-off Org');
    $n1 = (int)substr($po['number'], -4); $n2 = (int)substr($pb['number'], -4);
    ok('numbers count on', $n2 === $n1 + 1, "$n1 then $n2");

    $bad = null;
    try { PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ bad', 'party_type' => 'other', 'party_name' => '']); } catch (ServiceError $e) { $bad = $e; }
    ok('a one-off party needs a name', $bad !== null);
    $bad = null;
    try { PurchaseOrdersService::save($conn, $ctx, ['title' => '', 'party_type' => 'supplier', 'supplier_id' => $sup]); } catch (ServiceError $e) { $bad = $e; }
    ok('a PO needs a title', $bad !== null);

    echo "\nThe direction in the number\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_number_format' => '[{"t":"text","v":"ZZPO"},{"t":"dir"},{"t":"year"},{"t":"seq","digits":3}]']);
    NumberingEngine::config($conn, PurchaseOrdersService::numberingProfile(), true);
    $c = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ dir received', 'direction' => 'received', 'party_type' => 'other', 'party_name' => 'ZZ X']);
    $d = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ dir issued', 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZ X']);
    array_push($made['po'], $c, $d);
    $pc = PurchaseOrdersService::get($conn, $ctx, $c); $pd = PurchaseOrdersService::get($conn, $ctx, $d);
    ok('received carries RCV', strpos($pc['number'], 'ZZPO-RCV-') === 0, $pc['number']);
    ok('issued carries ISS and counts on its own', strpos($pd['number'], 'ZZPO-ISS-') === 0 && substr($pd['number'], -3) === substr($pc['number'], -3), $pc['number'] . ' / ' . $pd['number']);

    echo "\nLine items\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '1']);
    PurchaseOrdersService::save($conn, $ctx, ['lines' => [['description' => 'ZZ laptop', 'quantity' => 2, 'unit_price' => 500], ['description' => 'ZZ mouse', 'quantity' => 10, 'unit_price' => 12.5]]], $a);
    $po = PurchaseOrdersService::get($conn, $ctx, $a);
    ok('the lines are kept', count($po['lines']) === 2);
    ok('the total adds up from the lines', abs($po['total'] - 1125.0) < 0.001, (string)$po['total']);
    ok('a line is found by search', (bool)array_filter(PurchaseOrdersService::list($conn, $ctx, ['q' => 'ZZ mouse']), function ($r) use ($a) { return $r['id'] === $a; }));

    echo "\nHistory and statuses\n" . str_repeat('=', 72) . "\n";
    $approval = (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'approval' ORDER BY display_order LIMIT 1")->fetchColumn();
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $approval], $a);
    $h = PurchaseOrdersService::history($conn, $ctx, $a);
    ok('history records the status change by name', (bool)array_filter($h, function ($x) { return $x['field'] === 'status_id' && $x['new'] !== null && !ctype_digit((string)$x['new']); }));
    ok('history records registering', (bool)array_filter($h, function ($x) { return $x['field'] === 'registered'; }));
    $conn->prepare("UPDATE purchase_orders SET status_changed_datetime = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE id = ?")->execute([$a]);
    $po = PurchaseOrdersService::get($conn, $ctx, $a);
    ok('30 days waiting in approval is overdue', $po['overdue'] === true, (string)$po['waiting_days']);
    $dash = PurchaseOrdersService::dashboard($conn, $ctx);
    $tile = function ($k) use ($dash) { foreach ($dash['tiles'] as $t) if ($t['key'] === $k) return $t['count']; return null; };
    ok('the dashboard has an Overdue tile counting it', $tile('overdue') >= 1);
    ok('the dashboard has a tile per approval status', (bool)array_filter($dash['tiles'], function ($t) use ($approval) { return $t['key'] === 'status:' . $approval && $t['count'] >= 1; }));
    ok('the Overdue tile filters the list', (bool)array_filter(PurchaseOrdersService::list($conn, $ctx, ['tile' => 'overdue']), function ($r) use ($a) { return $r['id'] === $a; }));

    echo "\nDocuments in Files\n" . str_repeat('=', 72) . "\n";
    $f1 = tempnam(sys_get_temp_dir(), 'zzpo'); file_put_contents($f1, "%PDF-1.4 ZZ original\n"); $tmp[] = $f1;
    $docs = PurchaseOrdersService::addDocument($conn, $ctx, $a, $f1, 'ZZ-original.pdf', true);
    ok('the first document is marked the original', count($docs) === 1 && $docs[0]['original']);
    ok('it has a SHA-256 fingerprint', strlen((string)$docs[0]['sha256']) === 64);
    $f2 = tempnam(sys_get_temp_dir(), 'zzpo'); file_put_contents($f2, "%PDF-1.4 ZZ impostor\n"); $tmp[] = $f2;
    $docs = PurchaseOrdersService::addDocument($conn, $ctx, $a, $f2, 'ZZ-original.pdf', true);
    $orig = array_values(array_filter($docs, function ($x) { return $x['original']; }));
    ok('a file with the same name is kept beside it, not over it', count($docs) === 2 && count($orig) === 1 && $orig[0]['name'] === 'ZZ-original.pdf' && $orig[0]['versions'] === 1);
    $folder = (int)$conn->query("SELECT files_folder_id FROM purchase_orders WHERE id = $a")->fetchColumn();
    ok('the folder is module-managed', FilesAcl::isManaged($conn, $folder));
    FilesAcl::reset();
    ok('someone who may see the PO can download its papers in Files - no more', FilesAcl::level($conn, $admin, $folder) === FilesAcl::DOWNLOAD, (string)FilesAcl::level($conn, $admin, $folder));
    // The year and "Purchase orders" folders above it map to no PO (null): View, to browse the tree.
    // TRAP (7.0.0): isset() is false for a null value - withManaged() must use array_key_exists().
    $year = (int)$conn->query("SELECT parent_id FROM files_folders WHERE id = $folder")->fetchColumn();
    FilesAcl::reset();
    ok('...and can browse the year folder above it (View)', $year > 0 && FilesAcl::level($conn, $admin, $year) === FilesAcl::VIEW, (string)FilesAcl::level($conn, $admin, $year));
    $conn->prepare("INSERT INTO files_permissions (folder_id, principal_type, principal_id, level, granted_by, granted_datetime) VALUES (?, 'analyst', ?, 5, ?, UTC_TIMESTAMP())")->execute([$folder, $admin, $admin]);
    FilesAcl::reset();
    ok('a hand-made Full grant on a managed folder is ignored', FilesAcl::level($conn, $admin, $folder) === FilesAcl::DOWNLOAD);
    $conn->prepare("DELETE FROM files_permissions WHERE folder_id = ?")->execute([$folder]);

    echo "\nPreview and summary (7.0.0)\n" . str_repeat('=', 72) . "\n";
    require_once __DIR__ . '/../includes/record_preview.php';
    $pv = recordPreview($conn, $admin, 'purchase_order', $a);
    ok('the hover preview shows the PO', $pv !== null && strpos($pv['heading'], 'ZZ laptops') !== false && $pv['url'] === 'purchase-orders/view.php?id=' . $a);
    ok('...with its other party', $pv !== null && (bool)array_filter($pv['fields'], function ($f) { return $f['value'] === 'ZZ PO Supplier Ltd'; }));
    ok('a PO that does not exist has no summary (POSITIVE CONTROL for the gate below)', PurchaseOrdersService::summary($conn, $admin, 999999999) === null && PurchaseOrdersService::summary($conn, $admin, $a) !== null);

    echo "\nSomeone without the module\n" . str_repeat('=', 72) . "\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES ('zz_po_noaccess', '', 'ZZ No Access', 'zz-po-noaccess@example.invalid', 1, 0)")->execute();
    // Only Tickets and Files: no Purchase orders.
    $noone0 = (int)$conn->lastInsertId();
    $conn->prepare("UPDATE analysts SET can_access_all_modules = 0 WHERE id = ?")->execute([$noone0]);
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'tickets'), (?, 'files')")->execute([$noone0, $noone0]);
    $noone = $noone0;
    $made['analyst'][] = $noone;
    $tid = (int)$conn->query("SELECT id FROM teams WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $limited = !analystCanAccessModule($conn, $noone, 'purchase-orders');
    if ($limited) {
        ok('without the module they cannot see the PO', !PurchaseOrdersService::canSee($conn, $noone, $a));
        FilesAcl::reset();
        ok('...nor its folder in Files, even holding Files', FilesAcl::level($conn, $noone, $folder) === 0);
        ok('...nor the year folder above it', FilesAcl::level($conn, $noone, $year) === 0);
        // 7.0.0: the preview and the recent trail read through summary() / canSee().
        require_once __DIR__ . '/../includes/record_preview.php';
        ok('...nor its hover preview', recordPreview($conn, $noone, 'purchase_order', $a) === null);
        ok('...nor its summary', PurchaseOrdersService::summary($conn, $noone, $a) === null);
    } else {
        echo "  SKIP  this install gives new analysts every module\n";
    }

    echo "\nLinks\n" . str_repeat('=', 72) . "\n";
    // 7.0.0: the panels on a supplier's and a contract's page read the PO's own columns.
    ok("the supplier's page lists the PO", (bool)array_filter(PurchaseOrdersService::linkedTo($conn, $admin, 'supplier', $sup), function ($p) use ($a) { return $p['id'] === $a; }));
    if ($limited) ok("someone without the module sees no PO on the supplier's page", !PurchaseOrdersService::linkedTo($conn, $noone, 'supplier', $sup));
    ok('an unknown link type lists nothing (never reaches SQL)', PurchaseOrdersService::linkedTo($conn, $admin, 'supplier_id; --', $sup) === []);
    $sum = PurchaseOrdersService::totals([
        ['stage' => 'approved', 'total' => 100.0, 'currency' => 'GBP', 'po_date' => '2026-03-01', 'created' => null],
        ['stage' => 'approval', 'total' => 50.5, 'currency' => 'GBP', 'po_date' => '2025-03-01', 'created' => null],
        ['stage' => 'rejected', 'total' => 999.0, 'currency' => 'GBP', 'po_date' => '2026-04-01', 'created' => null],
        ['stage' => 'approved', 'total' => 20.0, 'currency' => 'EUR', 'po_date' => '2026-05-01', 'created' => null],
    ]);
    $gbp = array_values(array_filter($sum, function ($g) { return $g['currency'] === 'GBP'; }));
    ok('totals leave rejected POs out and never add currencies together', count($sum) === 2 && abs($gbp[0]['total'] - 150.5) < 0.001);
    $years = PurchaseOrdersService::totals([
        ['stage' => 'approved', 'total' => 100.0, 'currency' => 'GBP', 'po_date' => '2026-03-01', 'created' => null],
        ['stage' => 'approved', 'total' => 50.0, 'currency' => 'GBP', 'po_date' => '2025-03-01', 'created' => null],
    ], true);
    ok('by year, newest first', count($years) === 2 && $years[0]['year'] === '2026' && $years[1]['year'] === '2025');
    $ticket =$conn->query("SELECT id, ticket_number FROM tickets ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($ticket) {
        $links = PurchaseOrdersService::addLink($conn, $ctx, $a, 'ticket', (string)$ticket['ticket_number']);
        ok('a ticket is linked by its number', (bool)array_filter($links, function ($l) use ($ticket) { return $l['type'] === 'ticket' && $l['entity_id'] === (int)$ticket['id']; }));
        ok('the ticket side lists the PO', (bool)array_filter(PurchaseOrdersService::linkedTo($conn, $admin, 'ticket', (int)$ticket['id']), function ($p) use ($a) { return $p['id'] === $a; }));
        if ($limited) ok('someone without the module sees no PO on the ticket', !PurchaseOrdersService::linkedTo($conn, $noone, 'ticket', (int)$ticket['id']));
    } else {
        echo "  SKIP  no tickets on this install\n";
    }
    $bad = null;
    try { PurchaseOrdersService::addLink($conn, $ctx, $a, 'ticket', 'ZZ-NO-SUCH-TICKET'); } catch (ServiceError $e) { $bad = $e; }
    ok('a link to nothing is refused', $bad !== null);

    echo "\nSpend\n" . str_repeat('=', 72) . "\n";
    $spend = PurchaseOrdersService::spend($conn, $ctx, 'supplier', ['q' => 'ZZ']);
    ok('spend groups by supplier per currency', (bool)array_filter($spend, function ($g) { return $g['group'] === 'ZZ PO Supplier Ltd' && $g['currency'] === 'GBP' && abs($g['total'] - 1125) < 0.01; }));

    echo "\nAI tools (7.0.0)\n" . str_repeat('=', 72) . "\n";
    require_once __DIR__ . '/../includes/mcp/tools.php';
    $tools = mcpTools();
    $aiKey = function (int $who) { return ['analyst_id' => $who, 'company_scope' => null, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ']; };
    foreach (['search_purchase_orders', 'get_purchase_order', 'purchase_order_spend'] as $tn) {
        ok("$tn is a Purchase orders tool, company safe", ($tools[$tn]['module'] ?? '') === 'purchase-orders' && !empty($tools[$tn]['company_safe']));
    }
    $poA = PurchaseOrdersService::get($conn, $ctx, $a);
    $txt = mcpToolSearchPurchaseOrders($conn, ['q' => 'ZZ', 'status' => 'all'], $admin, $aiKey($admin));
    ok('search_purchase_orders finds the ZZ PO by its words', strpos($txt, $poA['number']) !== false && strpos($txt, 'ZZ PO Supplier Ltd') !== false, $txt);
    $txt = mcpToolGetPurchaseOrder($conn, ['po' => $poA['number']], $admin, $aiKey($admin));
    ok('get_purchase_order reads it by its number', strpos($txt, $poA['title']) !== false && strpos($txt, 'Documents:') !== false, $txt);
    ok('...and an unknown number is "not found", not an error', strpos(mcpToolGetPurchaseOrder($conn, ['po' => 'ZZ-NO-SUCH-PO'], $admin, $aiKey($admin)), 'No purchase order') === 0);
    $txt = mcpToolPurchaseOrderSpend($conn, ['by' => 'supplier', 'q' => 'ZZ'], $admin, $aiKey($admin));
    ok('purchase_order_spend adds them up by supplier', strpos($txt, 'ZZ PO Supplier Ltd') !== false, $txt);
    if ($limited) {
        ok('the tools are not offered to someone without the module', !mcpToolAllowed($conn, $aiKey($noone), $tools['search_purchase_orders']));
        ok('POSITIVE CONTROL: ...but are to someone with it', mcpToolAllowed($conn, $aiKey($admin), $tools['search_purchase_orders']));
    }
} finally {
    foreach ($made['po'] as $id) {
        $f = $conn->query("SELECT files_folder_id FROM purchase_orders WHERE id = " . (int)$id)->fetchColumn();
        if ($f) {
            $items = $conn->query("SELECT id FROM files_items WHERE folder_id = " . (int)$f)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($items as $it) {
                $conn->exec("UPDATE files_items SET current_version_id = NULL WHERE id = " . (int)$it);
                $conn->exec("DELETE FROM files_versions WHERE item_id = " . (int)$it);
                $conn->exec("DELETE FROM files_audit WHERE item_id = " . (int)$it);
                $conn->exec("DELETE FROM files_items WHERE id = " . (int)$it);
            }
            $conn->exec("DELETE FROM files_folders WHERE id = " . (int)$f);
        }
        $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    }
    foreach ($made['supplier'] as $id) $conn->exec("DELETE FROM suppliers WHERE id = " . (int)$id);
    foreach ($made["analyst"] as $id) { $conn->exec("DELETE FROM analyst_modules WHERE analyst_id = " . (int)$id); $conn->exec("DELETE FROM analysts WHERE id = " . (int)$id); }
    $conn->exec("DELETE FROM purchase_order_number_counters WHERE counter_key LIKE '%dir=%'");
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    foreach ($tmp as $t) @unlink($t);
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ %'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
