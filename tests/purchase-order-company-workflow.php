<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #603, part 2: the workflow and dashboard per company.
 *
 * Statuses (answer 2a - one shared list, tailored per company):
 *   - a company hides a shared status and adds its own; another company is unaffected;
 *   - every status a PO is MOVED to comes from its own company's list - a new PO's default,
 *     approvals, statusIdFor() (Send -> Ordered, receiving);
 *   - a PO can only be put in a status its company uses, but keeps one hidden after it got it;
 *   - hiding is refused while that company's approvals depend on the status, and for a
 *     company's own status; only a shared status can be the default.
 * Dashboard tiles:
 *   - the install's choice, a company's own, unknown keys dropped;
 *   - the approval tiles follow the company's statuses;
 *   - a tile whose meaning has no status in use, with nothing in it, hides itself.
 * And the Settings endpoint over HTTP (FREEITSM_TEST_URL + FREEITSM_SESS_DIR).
 *
 * A ZZ second company, ZZ statuses, POs and a chain, all removed in `finally`; settings put back.
 *
 * Run:  php tests/purchase-order-company-workflow.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/approvals.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nPurchase orders: statuses and dashboard tiles per company (discussion #603)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
if (!PurchaseOrdersService::statusCompaniesReady($conn)) { echo "Run Database Verification first.\n"; exit(2); }

// The second company FIRST - before anything caches how many companies there are.
$conn->prepare("INSERT INTO tenants (name, slug, is_active) VALUES ('ZZPCW Branch Ltd', 'zzpcw-branch', 1)")->execute();
$b = (int)$conn->lastInsertId();
$a = getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$saved = $q("SELECT setting_value FROM system_settings WHERE setting_key = 'po_dashboard_tiles'");
$made = []; $zz = []; $chain = 0;
$shared = fn(string $stage) => (int)$q("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 AND tenant_id IS NULL ORDER BY display_order LIMIT 1", [$stage]);
$ids = fn(?int $t) => array_column(PurchaseOrdersService::statusesFor($conn, $t), 'id');
$refused = function (callable $f) { try { $f(); return false; } catch (ServiceError $e) { return $e->getMessage(); } };
$po = function (int $tenant, array $in = []) use ($conn, $ctx, &$made) {
    $id = PurchaseOrdersService::save($conn, $ctx, $in + ['company_id' => $tenant, 'title' => 'ZZPCW po', 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZPCW Supplier', 'currency' => 'GBP', 'total' => '10']);
    $made[] = $id;
    return $id;
};
$statusOf = fn(int $id) => (int)$q("SELECT status_id FROM purchase_orders WHERE id = ?", [$id]);
$tiles = function (?int $active) use ($conn, $ctx) {
    $_SESSION['active_tenant_id'] = $active ?: 0;
    $_SESSION['active_tenant_all'] = false;
    $_SESSION['active_tenant_restored'] = $ctx->actorId;
    return array_column(PurchaseOrdersService::dashboard($conn, $ctx)['tiles'], 'count', 'key');
};

try {
    ok('with a second company, the install is multi-company', isMultiTenant($conn));
    $ordered = $shared('ordered'); $approved = $shared('approved'); $default = (int)$q("SELECT id FROM purchase_order_statuses WHERE is_default = 1 LIMIT 1");
    ok('to start with, both companies use the whole shared list', $ids($a) === $ids($b) && in_array($ordered, $ids($b), true));

    // ---- statuses: hide and add
    PurchaseOrdersService::hideStatus($conn, $ordered, $b, true);
    $own = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPCW placed with supplier', 'stage' => 'ordered', 'tenant_id' => $b]);
    $zz[] = $own;
    ok('a company hides a shared status...', !in_array($ordered, $ids($b), true));
    ok('...and the other company still has it', in_array($ordered, $ids($a), true));
    ok('a company\'s own status is in its list only', in_array($own, $ids($b), true) && !in_array($own, $ids($a), true));
    ok('statuses() says whose a status is and who hides it',
        (fn($r) => $r['tenant_id'] === $b)(array_values(array_filter(PurchaseOrdersService::statuses($conn), fn($s) => $s['id'] === $own))[0])
        && in_array($b, array_values(array_filter(PurchaseOrdersService::statuses($conn), fn($s) => $s['id'] === $ordered))[0]['hidden_in'], true));
    ok('statusIdFor: "ordered" is the company\'s own in one company, the shared one in the other',
        PurchaseOrdersService::statusIdFor($conn, 'ordered', $b) === $own && PurchaseOrdersService::statusIdFor($conn, 'ordered', $a) === $ordered);
    ok('the Send and receiving code ask statusIdFor with the PO\'s company (no "first row of the table" left)',
        substr_count(file_get_contents(__DIR__ . '/../includes/services/purchase_orders.php'), "FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order") === 0
        && strpos(file_get_contents(__DIR__ . '/../includes/services/purchase_orders.php'), "self::statusIdFor(\$conn, 'ordered', \$po['tenant_id']") !== false);

    // ---- a PO's status must be one its company uses
    $pb = $po($b);
    $pa = $po($a);
    ok('a PO cannot be put in a status its company hides', is_string($refused(fn() => PurchaseOrdersService::save($conn, $ctx, ['status_id' => $ordered], $pb))));
    ok('...nor in another company\'s own status', is_string($refused(fn() => PurchaseOrdersService::save($conn, $ctx, ['status_id' => $own], $pa))));
    ok('...but in its company\'s own one, yes', $refused(fn() => PurchaseOrdersService::save($conn, $ctx, ['status_id' => $own], $pb)) === false && $statusOf($pb) === $own);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $approved], $pb);
    PurchaseOrdersService::hideStatus($conn, $approved, $b, true);
    ok('a PO keeps a status hidden after it got it - and can still be saved',
        $refused(fn() => PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZPCW po (renamed)'], $pb)) === false && $statusOf($pb) === $approved);
    ok('statusesFor keeps the PO\'s own status when asked to', in_array($approved, array_column(PurchaseOrdersService::statusesFor($conn, $b, true, $approved), 'id'), true));

    // ---- approvals move a PO into ITS company's status
    $ownApproved = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPCW signed off', 'stage' => 'approved', 'tenant_id' => $b]);
    $zz[] = $ownApproved;
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $own], $pb);
    PurchaseOrdersService::approvalChanged($conn, $pb, ['id' => 0, 'steps' => '[]', 'step_no' => 1, 'chain_name' => null], 'approved');
    ok('approved: the company\'s own Approved status, not the shared one it hides', $statusOf($pb) === $ownApproved, (string)$statusOf($pb));
    PurchaseOrdersService::approvalChanged($conn, $pa, ['id' => 0, 'steps' => '[]', 'step_no' => 1, 'chain_name' => null], 'approved');
    ok('...and the shared one in the other company', $statusOf($pa) === $approved);

    // ---- a new PO's default
    PurchaseOrdersService::hideStatus($conn, $default, $b, true);
    $pb2 = $po($b);
    ok('a company that hides the default status starts new POs in its first one', $statusOf($pb2) !== $default && in_array($statusOf($pb2), $ids($b), true));
    ok('...the other company still starts in the default', $statusOf($po($a)) === $default);

    // ---- the guards
    ok('only a shared status is hidden - a company\'s own one is refused', is_string($refused(fn() => PurchaseOrdersService::hideStatus($conn, $own, $b, true))));
    ok('a company\'s own status cannot be the default', (function () use ($conn, $own, $q) {
        PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPCW placed with supplier', 'stage' => 'ordered', 'is_default' => 1], $own);
        return (int)$q("SELECT is_default FROM purchase_order_statuses WHERE id = ?", [$own]) === 0;
    })());
    ok('the shared default is still the default', (int)$q("SELECT is_default FROM purchase_order_statuses WHERE id = ?", [$default]) === 1);
    $zzAppr = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPCW awaiting', 'stage' => 'approval']);
    $zz[] = $zzAppr;
    $chain = approvalSaveChain($conn, 'purchase_order', ['name' => 'ZZPCW chain',
        'applies_when' => ['match' => 'all', 'rules' => [['question' => 'Supplier', 'op' => 'equals', 'value' => 'ZZPCW nobody']]],
        'steps' => [['name' => 'Check', 'who' => 'person', 'approver_id' => $admin, 'status_id' => $zzAppr]]]);
    $why = $refused(fn() => PurchaseOrdersService::hideStatus($conn, $zzAppr, $b, true));
    ok('hiding a status an active approval chain uses is refused, naming the chain', is_string($why) && strpos($why, 'ZZPCW chain') !== false, (string)$why);
    // The last "In approval" status in a company's list, while chains are active.
    $apprIds = array_column(array_filter(PurchaseOrdersService::statusesFor($conn, $b), fn($s) => $s['stage'] === 'approval' && $s['id'] !== $zzAppr), 'id');
    foreach (array_slice($apprIds, 0, -1) as $x) PurchaseOrdersService::hideStatus($conn, $x, $b, true);
    $last = end($apprIds);
    $conn->prepare("UPDATE approval_chains SET steps = '[{\"name\":\"Check\",\"who\":\"person\",\"approver_id\":$admin}]' WHERE id = ?")->execute([$chain]);
    PurchaseOrdersService::hideStatus($conn, $zzAppr, $b, true);
    $why = $last ? $refused(fn() => PurchaseOrdersService::hideStatus($conn, $last, $b, true)) : 'none';
    ok('hiding the company\'s last In approval status is refused while approvals are on', is_string($why), (string)$why);
    ok('...while the other company still has it', in_array($last, $ids($a), true));

    // ---- deleting a status forgets its hides
    $tmp = PurchaseOrdersService::saveStatus($conn, ['name' => 'ZZPCW spare', 'stage' => 'archived']);
    PurchaseOrdersService::hideStatus($conn, $tmp, $b, true);
    PurchaseOrdersService::deleteStatus($conn, $tmp);
    ok('deleting a status removes its hides too', (int)$q("SELECT COUNT(*) FROM tenant_config_hidden WHERE entity_type = 'po_status' AND entity_id = ?", [$tmp]) === 0);

    // ---- dashboard tiles
    PurchaseOrdersService::saveSettings($conn, ['dashboard_hidden' => ['received', 'nonsense']]);
    ok('the install\'s choice keeps only known tiles', PurchaseOrdersService::settings($conn)['dashboard_hidden'] === ['received']);
    ok('a tile switched off is not on the dashboard', !array_key_exists('received', $tiles($a)));
    PurchaseOrdersService::saveCompanyDashboardTiles($conn, [['tenant_id' => $b, 'hidden' => ['overdue']]]);
    $tb = $tiles($b);
    ok('a company\'s own choice is used while working in it', array_key_exists('received', $tb) && !array_key_exists('overdue', $tb));
    ok('...and the install\'s choice elsewhere', !array_key_exists('received', $tiles($a)) && array_key_exists('overdue', $tiles($a)));
    ok('the approval tiles follow the company\'s statuses', !array_key_exists('status:' . $zzAppr, $tb) && array_key_exists('status:' . $zzAppr, $tiles($a)));
    PurchaseOrdersService::saveCompanyDashboardTiles($conn, [['tenant_id' => $b, 'hidden' => null]]);
    ok('a company set back to "the same as every company" follows the install again', !array_key_exists('received', $tiles($b)));
    ok('the company list carries each one\'s choice (null = the install\'s)', (fn($c) => $c && $c['dashboard_hidden'] === null)(array_values(array_filter(PurchaseOrdersService::companySendSettings($conn), fn($c) => $c['tenant_id'] === $b))[0] ?? null));
    // A tile whose meaning the company has no status for, with nothing in it, hides itself.
    $closed = $shared('closed');
    $closedCount = (int)$q("SELECT COUNT(*) FROM purchase_orders po JOIN purchase_order_statuses s ON s.id = po.status_id WHERE s.stage = 'closed'");
    PurchaseOrdersService::hideStatus($conn, $closed, $b, true);
    if ($closedCount === 0) ok('a tile for a meaning with no status in use, and nothing in it, hides itself', !array_key_exists('closed', $tiles($b)) && array_key_exists('closed', $tiles($a)));
    else ok('a tile with POs in it stays even with no status in use (' . $closedCount . ' completed POs here)', array_key_exists('closed', $tiles($b)));
    PurchaseOrdersService::saveSettings($conn, ['dashboard_hidden' => []]);
    ok('with nothing switched off, the dashboard has every tile it had before', count(array_intersect(['open', 'received', 'new', 'returned', 'overdue', 'approved', 'ordered', 'delivered'], array_keys($tiles($a)))) === 8);

    // ---- the Settings endpoint over HTTP
    $base = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: '';
    if ($base === '' || $sessDir === '') {
        echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL and FREEITSM_SESS_DIR)\n";
    } else {
        $sid = 'zzpcw' . bin2hex(random_bytes(6));
        $csrf = str_repeat('a', 64);
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';username|s:5:"admin";analyst_name|s:13:"Administrator";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $call = function (string $path, ?array $body = null) use ($base, $sid, $csrf) {
            $ch = curl_init($base . '/api/purchase-orders/' . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid"]);
            if ($body !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            return json_decode((string)curl_exec($ch), true);
        };
        $h = $call('settings.php?view=statuses');
        ok('HTTP: the Statuses view lists the companies', ($h['multi'] ?? false) === true && in_array($b, array_column($h['companies'] ?? [], 'id'), true), json_encode(array_slice($h ?? [], 0, 2)));
        $h = $call('settings.php', ['action' => 'hide_status', 'id' => $ordered, 'tenant_id' => $b, 'hidden' => 0]);
        ok('HTTP: Show puts a shared status back in a company', ($h['success'] ?? false) && in_array($ordered, $ids($b), true), json_encode($h));
        $h = $call('settings.php', ['action' => 'hide_status', 'id' => $ordered, 'tenant_id' => 999999, 'hidden' => 1]);
        ok('HTTP: a company that does not exist is refused', ($h['success'] ?? true) === false);
        $h = $call('settings.php', ['action' => 'save_status', 'name' => 'ZZPCW by http', 'stage' => 'new', 'tenant_id' => $b]);
        $httpOwn = (int)$q("SELECT id FROM purchase_order_statuses WHERE name = 'ZZPCW by http'");
        if ($httpOwn) $zz[] = $httpOwn;
        ok('HTTP: Add in a company\'s view makes that company\'s own status', ($h['success'] ?? false) && (int)$q("SELECT tenant_id FROM purchase_order_statuses WHERE id = ?", [$httpOwn]) === $b);
        $h = $call('settings.php?view=general');
        ok('HTTP: the General view lists the tiles', ($h['tiles'] ?? null) === PurchaseOrdersService::DASHBOARD_TILES);
        $h = $call('settings.php', ['action' => 'save_general', 'dashboard_hidden' => ['overdue'], 'company_tiles' => [['tenant_id' => $b, 'hidden' => ['new']]]]);
        ok('HTTP: Save keeps the install\'s and a company\'s tile choice', ($h['success'] ?? false) && PurchaseOrdersService::settings($conn)['dashboard_hidden'] === ['overdue']
            && (PurchaseOrdersService::companyDashboardTiles($conn)[$b] ?? null) === ['new'], json_encode($h));
        @unlink("$sessDir/sess_$sid");
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($saved === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'po_dashboard_tiles'");
    else PurchaseOrdersService::writeSettings($conn, ['po_dashboard_tiles' => $saved]);
    foreach ($made as $id) { try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id); } }
    if ($chain) $conn->prepare("DELETE FROM approval_chains WHERE id = ?")->execute([$chain]);
    $conn->prepare("DELETE FROM tenant_config_hidden WHERE tenant_id = ?")->execute([$b]);
    foreach ($zz as $sid) $conn->prepare("DELETE FROM purchase_order_statuses WHERE id = ?")->execute([$sid]);
    $conn->prepare("DELETE FROM purchase_order_company_settings WHERE tenant_id = ?")->execute([$b]);
    $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$b]);
    $left = (int)$q("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZPCW %'") + (int)$q("SELECT COUNT(*) FROM purchase_order_statuses WHERE name LIKE 'ZZPCW %'")
          + (int)$q("SELECT COUNT(*) FROM approval_chains WHERE name LIKE 'ZZPCW %'") + (int)$q("SELECT COUNT(*) FROM tenants WHERE name LIKE 'ZZPCW %'");
    ok('cleanup: nothing ZZ left', $left === 0, "$left left");
}
echo str_repeat('-', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
