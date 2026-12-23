<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #603: a purchase order's life after Ordered - Partially delivered, Delivered,
 * Completed, Archived - and a dashboard that tells waiting, on its way and finished apart.
 *
 *   - the two new meanings exist, in order, and Database Verification seeded a status for each;
 *   - "open": one rule (isOpenStage) and its setting - Delivered finished (the default, as
 *     before) or open until Completed; Rejected, Completed and Archived never open;
 *   - the tiles: Open, Awaiting delivery (Ordered + Partially delivered), Delivered, Completed;
 *   - receiving some lines moves Ordered -> Partially delivered, all of them -> Delivered;
 *   - Completed stamps the delivered date when a PO skipped Delivered (so a budget counts it
 *     as spent), keeps it, and Archived keeps it; going back clears it;
 *   - a budget counts Partially delivered as committed;
 *   - the AI tools' "open" is the dashboard's "open".
 *
 * ZZ purchase orders and a ZZ budget, removed in `finally`; the setting put back.
 *
 * Run:  php tests/purchase-order-lifecycle.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/services/purchase_order_budgets.php';
require_once __DIR__ . '/../includes/approvals.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nPurchase order lifecycle after Ordered (discussion #603)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ctx = new ActorContext(1, null, 'ui', 'en', 'Administrator');
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$saved = PurchaseOrdersService::settings($conn);
$made = []; $budgetId = 0; $zzStatuses = []; $zzChain = 0;
$status = fn(string $stage) => (int)$q("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order LIMIT 1", [$stage]);
$stageOf = fn(int $id) => (string)$q("SELECT s.stage FROM purchase_orders po JOIN purchase_order_statuses s ON s.id = po.status_id WHERE po.id = ?", [$id]);
$tile = function (string $key) use ($conn, $ctx) {
    foreach (PurchaseOrdersService::dashboard($conn, $ctx)['tiles'] as $t) if ($t['key'] === $key) return (int)$t['count'];
    return null;
};

try {
    $st = PurchaseOrdersService::STAGES;
    ok('the meanings, in the order a PO lives them', array_slice($st, array_search('ordered', $st, true), 5) === ['ordered', 'part_delivered', 'delivered', 'closed', 'archived']);
    ok('Database Verification seeded Partially delivered and Completed', $status('part_delivered') > 0 && $status('closed') > 0);
    ok('...placed straight after Ordered and Delivered',
        (int)$q("SELECT display_order FROM purchase_order_statuses WHERE id = ?", [$status('part_delivered')]) > (int)$q("SELECT MAX(display_order) FROM purchase_order_statuses WHERE stage = 'ordered'")
        && (int)$q("SELECT display_order FROM purchase_order_statuses WHERE id = ?", [$status('closed')]) > (int)$q("SELECT MAX(display_order) FROM purchase_order_statuses WHERE stage = 'delivered'"));

    // The open rule.
    $open = fn(string $s, string $f) => PurchaseOrdersService::isOpenStage($s, $f);
    ok('open: Ordered and Partially delivered are open', $open('ordered', 'delivered') && $open('part_delivered', 'delivered'));
    ok('open: Rejected, Completed and Archived never are', !$open('rejected', 'closed') && !$open('closed', 'closed') && !$open('archived', 'closed'));
    ok('open: Delivered is finished by default (as the dashboard always counted)', !$open('delivered', 'delivered'));
    ok('open: ...and open until Completed when the setting says so', $open('delivered', 'closed'));
    ok('the setting defaults to Delivered (as before #603)', strpos(file_get_contents(__DIR__ . '/../includes/services/purchase_orders.php'), "'po_finished_at'       => 'delivered'") !== false);

    // ZZ POs in each stage.
    $mk = function (string $title, string $stage, array $extra = []) use ($conn, $ctx, $status, &$made) {
        $id = PurchaseOrdersService::save($conn, $ctx, ['title' => $title, 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZPOL Ltd',
            'currency' => 'GBP', 'total' => '100'] + $extra);
        $made[] = $id;
        if ($stage) PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status($stage)], $id);
        return $id;
    };
    $before = ['open' => $tile('open'), 'ordered' => $tile('ordered'), 'delivered' => $tile('delivered'), 'closed' => $tile('closed')];
    ok('the dashboard has Open, Delivered and Completed tiles', $before['open'] !== null && $before['delivered'] !== null && $before['closed'] !== null);
    $pOrd  = $mk('ZZPOL ordered', 'ordered');
    $pPart = $mk('ZZPOL part', 'part_delivered');
    $pDel  = $mk('ZZPOL delivered', 'delivered');
    $pClo  = $mk('ZZPOL closed', 'closed');
    ok('Awaiting delivery counts Ordered and Partially delivered', $tile('ordered') - $before['ordered'] === 2);
    ok('Delivered and Completed have their own tiles', $tile('delivered') - $before['delivered'] === 1 && $tile('closed') - $before['closed'] === 1);
    ok('Open (Delivered finished): Ordered + Partially delivered only', $tile('open') - $before['open'] === 2);
    PurchaseOrdersService::saveSettings($conn, ['finished_at' => 'closed']);
    $before2 = $before['open'];
    ok('Open (finished when Completed): Delivered counts too', $tile('open') - $before2 === 3);
    $listed = array_column(PurchaseOrdersService::list($conn, $ctx, ['tile' => 'open']), 'id');
    ok('the Open tile opens the same list', in_array($pDel, $listed, true) && !in_array($pClo, $listed, true));
    PurchaseOrdersService::saveSettings($conn, ['finished_at' => $saved['finished_at'] ?? 'delivered']);

    // The delivered date.
    ok('Completed straight from Ordered stamps the delivered date (a finished PO is spent)', $q("SELECT delivered_date FROM purchase_orders WHERE id = ?", [$pClo]) !== null);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status('archived')], $pClo);
    ok('Archived keeps it', $q("SELECT delivered_date FROM purchase_orders WHERE id = ?", [$pClo]) !== null);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status('closed')], $pDel);
    $dd = $q("SELECT delivered_date FROM purchase_orders WHERE id = ?", [$pDel]);
    ok('Delivered then Completed keeps the day it was delivered', $dd !== null);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status('ordered')], $pDel);
    ok('going back to Ordered clears it (a mistake undone)', $q("SELECT delivered_date FROM purchase_orders WHERE id = ?", [$pDel]) === null);

    // Budgets: Partially delivered is committed.
    ok('a budget counts Partially delivered as committed', in_array('part_delivered', PurchaseOrderBudgets::COMMIT_STAGES['approved'], true)
        && in_array('part_delivered', PurchaseOrderBudgets::COMMIT_STAGES['ordered'], true));

    // Receiving lines moves it along.
    $s = PurchaseOrdersService::settings($conn);
    if (PurchaseOrdersService::linesReady($conn)) {
        PurchaseOrdersService::saveSettings($conn, ['received_qty' => 1, 'lines_enabled' => 1]);
        $pRx = $mk('ZZPOL receiving', '', ['lines' => [['description' => 'ZZ laptop', 'quantity' => 2, 'unit_price' => '50'], ['description' => 'ZZ dock', 'quantity' => 2, 'unit_price' => '0']]]);
        PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status('ordered')], $pRx);
        $lines = PurchaseOrdersService::lines($conn, $pRx);
        if (count($lines) === 2) {
            PurchaseOrdersService::receiveLines($conn, $ctx, $pRx, [$lines[0]['id'] => 2], true);
            ok('some lines received: Ordered -> Partially delivered', $stageOf($pRx) === 'part_delivered', $stageOf($pRx));
            PurchaseOrdersService::receiveLines($conn, $ctx, $pRx, [$lines[0]['id'] => 2, $lines[1]['id'] => 2], true);
            ok('all of it received: -> Delivered', $stageOf($pRx) === 'delivered', $stageOf($pRx));
            PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status('closed')], $pRx);
            PurchaseOrdersService::receiveLines($conn, $ctx, $pRx, [$lines[1]['id'] => 1], true);
            ok('receiving never moves a PO backwards (Completed stays Completed)', $stageOf($pRx) === 'closed', $stageOf($pRx));
        } else {
            ok('lines saved for the receiving check', false, count($lines) . ' lines');
        }
        PurchaseOrdersService::saveSettings($conn, ['received_qty' => $s['received_qty'] ? 1 : 0, 'lines_enabled' => $s['lines_enabled'] ? 1 : 0]);
    } else {
        echo "  SKIP  receiving (line items not set up)\n";
    }

    // Guard: a status the approvals depend on cannot be taken out of use (#603).
    $zzA = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL awaiting', 'stage' => 'approval']);
    $zzB = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL spare', 'stage' => 'approval']);
    $zzOrd = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL ordered', 'stage' => 'ordered']);
    $zzStatuses = [$zzA, $zzB, $zzOrd];
    $refused = function (callable $f) { try { $f(); return false; } catch (ServiceError $e) { return $e->getMessage(); } };
    $zzChain = approvalSaveChain($conn, 'purchase_order', ['name' => 'ZZPOL chain',
        'applies_when' => ['match' => 'all', 'rules' => [['question' => 'Supplier', 'op' => 'equals', 'value' => 'ZZPOL nobody']]],
        'steps' => [['name' => 'Check', 'who' => 'person', 'approver_id' => 1, 'status_id' => $zzA]]]);
    $why = $refused(fn() => PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL awaiting', 'stage' => 'approval', 'is_active' => 0], $zzA));
    ok('switching off a status an active approval chain uses is refused, naming the chain', is_string($why) && strpos($why, 'ZZPOL chain') !== false, (string)$why);
    ok('...so is giving it another meaning', is_string($refused(fn() => PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL awaiting', 'stage' => 'ordered'], $zzA))));
    ok('...and deleting it', is_string($refused(fn() => PurchaseOrdersService::deleteStatus($conn, $zzA))));
    ok('a status no chain uses can be switched off (the meanings after approval are optional)',
        $refused(fn() => PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL ordered', 'stage' => 'ordered', 'is_active' => 0], $zzOrd)) === false);
    ok('renaming a status a chain uses is fine', $refused(fn() => PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL awaiting (renamed)', 'stage' => 'approval'], $zzA)) === false);
    $conn->prepare("UPDATE approval_chains SET is_active = 0 WHERE id = ?")->execute([$zzChain]);
    ok('once the chain is switched off, the status can be too', $refused(fn() => PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPOL awaiting', 'stage' => 'approval', 'is_active' => 0], $zzA)) === false);

    // The AI tools use the same rule.
    $src = file_get_contents(__DIR__ . '/../includes/mcp/tools.php');
    ok('the AI tools\' "open" is the dashboard\'s (isOpenStage)', strpos($src, 'PurchaseOrdersService::isOpenStage') !== false);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    PurchaseOrdersService::saveSettings($conn, ['finished_at' => $saved['finished_at'] ?? 'delivered', 'received_qty' => !empty($saved['received_qty']) ? 1 : 0, 'lines_enabled' => !empty($saved['lines_enabled']) ? 1 : 0]);
    foreach ($made as $id) { try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { echo "  note: cleanup $id " . $e->getMessage() . "\n"; } }
    if ($zzChain) $conn->prepare("DELETE FROM approval_chains WHERE id = ?")->execute([$zzChain]);
    foreach ($zzStatuses as $sid) $conn->prepare("DELETE FROM purchase_order_statuses WHERE id = ?")->execute([$sid]);
    $left = (int)$q("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZPOL %'") + (int)$q("SELECT COUNT(*) FROM purchase_order_statuses WHERE name LIKE 'ZZPOL %'")
          + (int)$q("SELECT COUNT(*) FROM approval_chains WHERE name LIKE 'ZZPOL %'");
    ok('cleanup: no ZZ purchase orders left', $left === 0, "$left left");
}
echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
