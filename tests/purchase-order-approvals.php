<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase order approvals (7.0.0, PO stage 2) - the generic engine (includes/approvals.php)
 * driven through a purchase order, end to end.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-approvals.php
 *
 * Checks the rules decided on 19 Dec 2026 (wiki Purchase-Orders-Design, "Stage 2 - how
 * approvals are built"): the chain picked by "Use this chain when"; the status following
 * the approval; a named person, a team vote (2 of 3) and a manager step for the PO's
 * Requested by; nobody approving what they registered; a fallback; "Only when" with a
 * currency (skipped in GBP, run - never skipped - in EUR); return and resubmit as a new
 * round; the fields locked while it waits; withdraw back to the status it had; reject;
 * every sign-off holding its typed name, IP and step; an administrator's override; and a
 * deleted PO taking its approvals with it.
 *
 * Everything it makes is named ZZ and removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/i18n.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
function threw(callable $f): ?string {
    try { $f(); } catch (Throwable $e) { return $e->getMessage(); }
    return null;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::ready($conn) || !PurchaseOrdersService::stage2Ready($conn) || !approvalsReady($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['po' => [], 'supplier' => [], 'analysts' => [], 'users' => [], 'team' => null, 'chains' => [], 'ccs' => [], 'workflows' => []];
$tenant = (int)$conn->query("SELECT id FROM tenants ORDER BY id LIMIT 1")->fetchColumn() ?: null;
$restartBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'po_approval_restart'")->fetchColumn();
$docsBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'po_portal_documents'")->fetchColumn();
$s6Before = [];
foreach (['po_after_approval', 'po_record_on_reject', 'po_calendar_deliveries'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $s6Before[$k] = $st->fetchColumn();
}
$ip = '203.0.113.7';

$status = function (int $id) use ($conn): array {
    $st = $conn->prepare("SELECT s.id, s.name, s.stage FROM purchase_orders po JOIN purchase_order_statuses s ON s.id = po.status_id WHERE po.id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: ['id' => 0, 'name' => '', 'stage' => ''];
};
$latest = fn(int $id) => approvalLatest($conn, 'purchase_order', $id);

try {
    echo "\nSetting up\n" . str_repeat('=', 72) . "\n";
    $analyst = function (string $name) use ($conn, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, 0)")
             ->execute(['zz_poa_' . strtolower($name), 'ZZ ' . $name, 'zz.poa.' . strtolower($name) . '@example.invalid']);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $sup = $analyst('Supervisor');
    $m1 = $analyst('Member1'); $m2 = $analyst('Member2'); $m3 = $analyst('Member3');
    $fb = $analyst('Fallback');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES ('ZZ PO approvers', 1)")->execute();
    $team = $made['team'] = (int)$conn->lastInsertId();
    foreach ([$m1, $m2, $m3] as $m) $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$m, $team]);

    $user = function (string $name, ?int $manager = null) use ($conn, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, manager_id, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute(['zz.poa.' . strtolower($name) . '@example.invalid', 'ZZ ' . $name, $tenant, $manager]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $boss = $user('Boss');
    $asker = $user('Asker', $boss);
    $loner = $user('Loner');

    $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES ('ZZ Approvals Supplier', 1)")->execute();
    $supplier = $made['supplier'][] = (int)$conn->lastInsertId();

    // The statuses @acelr22 asked for are seeded; a step can name its own.
    $supervisorStatus = (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'approval' AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
    $managerStatus = (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'approval' AND is_active = 1 ORDER BY display_order DESC LIMIT 1")->fetchColumn();

    // The test's chain is tried first, and only fits the test's supplier - real chains are untouched.
    $chain = approvalSaveChain($conn, 'purchase_order', [
        'name' => 'ZZ Supervisor, team, big spend, manager',
        'applies_when' => ['match' => 'all', 'rules' => [['question' => 'Supplier', 'op' => 'equals', 'value' => 'ZZ Approvals Supplier']]],
        'steps' => [
            ['name' => 'Supervisor', 'who' => 'person', 'approver_id' => $sup, 'status_id' => $supervisorStatus],
            ['name' => 'Team', 'who' => 'team', 'team_id' => $team, 'approvals_required' => 2, 'rejections_required' => 1],
            ['name' => 'Big spend', 'who' => 'person', 'approver_id' => $fb,
             'when' => ['match' => 'all', 'rules' => [['question' => 'Total', 'op' => 'greater_than', 'value' => '5000', 'currency' => 'GBP']]]],
            ['name' => 'Manager', 'who' => 'manager', 'status_id' => $managerStatus,
             'fallback' => ['who' => 'person', 'approver_id' => $fb]],
        ],
    ]);
    $made['chains'][] = $chain;
    // First in the order whatever else is set up (another chain with no condition would catch our POs).
    $top = (int)$conn->query("SELECT COALESCE(MIN(display_order), 0) FROM approval_chains WHERE subject_type = 'purchase_order'")->fetchColumn();
    $conn->prepare("UPDATE approval_chains SET display_order = ? WHERE id = ?")->execute([$top - 1000, $chain]);
    ok('a chain is saved with its steps', count(approvalChains($conn, 'purchase_order'))  >= 1);
    $bad = threw(fn() => approvalSaveChain($conn, 'purchase_order', ['name' => 'ZZ bad', 'steps' => [['who' => 'person']]]));
    ok('a step with nobody chosen is refused', $bad !== null, (string)$bad);

    // Slice 7: a ZZ workflow on each purchase_order.* trigger, only for the test's POs, doing nothing.
    $wfByEvent = [];
    foreach (['registered', 'sent_for_approval', 'approved', 'returned', 'rejected'] as $ev) {
        $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, ?, ?, '[]', 1)")
             ->execute(['ZZ poa ' . $ev, 'purchase_order.' . $ev, json_encode([['field' => 'purchase_order.title', 'op' => 'equals', 'value' => 'ZZ approval PO']])]);
        $wfByEvent[$ev] = $made['workflows'][] = (int)$conn->lastInsertId();
    }

    $po = function (array $extra = []) use ($conn, $ctx, $supplier, &$made): int {
        $id = PurchaseOrdersService::save($conn, $ctx, $extra + ['title' => 'ZZ approval PO', 'direction' => 'issued', 'party_type' => 'supplier',
            'supplier_id' => $supplier, 'total' => '1200', 'currency' => 'GBP']);
        return $made['po'][] = $id;
    };

    echo "\nOne PO through every step\n" . str_repeat('=', 72) . "\n";
    $p1 = $po(['requested_by_user_id' => $asker]);
    $before = $status($p1);
    $a = PurchaseOrdersService::sendForApproval($conn, $ctx, $p1);
    ok('sending it starts an approval on the chain that fits', $a['status'] === 'pending' && (int)$a['chain_id'] === $chain);
    ok('it waits at step 1, the supervisor', (int)$a['step_no'] === 1 && (int)$a['approver_id'] === $sup);
    ok('the PO\'s status is the step\'s own status', $status($p1)['id'] === (string)$supervisorStatus || (int)$status($p1)['id'] === $supervisorStatus, $status($p1)['name']);
    $steps = approvalSteps($latest($p1));
    ok('"Only when" over 5,000 GBP: skipped for a 1,200 GBP PO', !empty($steps[2]['skipped']), (string)($steps[2]['skip_detail'] ?? ''));
    ok('sending it twice is refused', threw(fn() => PurchaseOrdersService::sendForApproval($conn, $ctx, $p1)) !== null);

    $locked = threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['total' => '900'], $p1));
    ok('while it waits, the total cannot change', $locked !== null, (string)$locked);
    ok('...nor the status', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['status_id' => $before['id']], $p1)) !== null);
    ok('...but the notes can', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['notes' => 'ZZ a note'], $p1)) === null);

    ok('whoever registered it cannot approve it', threw(fn() => approvalDecide($conn, (int)$a['id'], ['analyst_id' => $admin], 'approved', 'ZZ Admin', '', $ip)) !== null);
    ok('a team member cannot decide the supervisor\'s step', threw(fn() => approvalDecide($conn, (int)$a['id'], ['analyst_id' => $m1], 'approved', 'ZZ M1', '', $ip)) !== null);
    ok('a sign-off needs a typed name', threw(fn() => approvalDecide($conn, (int)$a['id'], ['analyst_id' => $sup], 'approved', '  ', '', $ip)) !== null);
    ok('returning it needs a reason', threw(fn() => approvalDecide($conn, (int)$a['id'], ['analyst_id' => $sup], 'returned', 'ZZ Supervisor', '', $ip)) !== null);

    $r = approvalDecide($conn, (int)$a['id'], ['analyst_id' => $sup], 'returned', 'ZZ Supervisor', 'ZZ wrong cost centre', $ip);
    ok('the supervisor returns it for corrections', $r['result'] === 'returned');
    ok('the PO shows Returned for corrections', $status($p1)['stage'] === 'returned', $status($p1)['name']);
    ok('once returned, the total can be corrected', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['total' => '1100'], $p1)) === null);
    $a = PurchaseOrdersService::resubmitApproval($conn, $ctx, $p1, 'ZZ fixed');
    ok('resubmitted: back at the step that returned it, in a new round', (int)$a['step_no'] === 1 && (int)$a['round'] === 2 && $a['status'] === 'pending');

    $r = approvalDecide($conn, (int)$a['id'], ['analyst_id' => $sup], 'approved', 'ZZ Supervisor', 'ZZ fine now', $ip);
    $a = $r['approval'];
    ok('the supervisor approves: on to the team', $r['result'] === 'passed' && (int)$a['step_no'] === 2 && (int)$a['team_id'] === $team);
    ok('with no status of its own, the PO shows the first In approval status', $status($p1)['stage'] === 'approval');
    $r = approvalDecide($conn, (int)$a['id'], ['analyst_id' => $m1], 'approved', 'ZZ Member1', '', $ip);
    ok('one team vote of two is recorded, not decided', $r['result'] === 'recorded');
    ok('the same member cannot vote twice', threw(fn() => approvalDecide($conn, (int)$a['id'], ['analyst_id' => $m1], 'approved', 'ZZ Member1', '', $ip)) !== null);
    $pr = approvalProgress($conn, $latest($p1));
    ok('the progress shows 1 of 2, waiting on the other two', $pr['approvals'] === 1 && count($pr['waiting_on']) === 2);
    $r = approvalDecide($conn, (int)$a['id'], ['analyst_id' => $m2], 'approved', 'ZZ Member2', '', $ip);
    $a = $r['approval'];
    ok('the second vote passes the team step; the skipped step is passed over to the manager', $r['result'] === 'passed' && (int)$a['step_no'] === 4 && $a['approver_kind'] === 'manager');
    ok('the manager step shows its own status', (int)$status($p1)['id'] === $managerStatus, $status($p1)['name']);
    ok('the manager is the Requested by person\'s manager, deciding as a person', approvalMayDecide($conn, $a, 0, $boss) && !approvalMayDecide($conn, $a, 0, $asker));
    // Slice 4: the manager is a person, so they decide on the portal's Approvals page.
    $portal = PurchaseOrdersService::portalApprovals($conn, $boss);
    ok('the portal lists the PO for the manager, with what they need to decide', count($portal) === 1 && $portal[0]['id'] === $p1
        && strpos($portal[0]['step'], 'Manager') !== false && $portal[0]['requested_by'] === 'ZZ Asker' && !isset($portal[0]['signoffs'][0]['ip_address']));
    ok('...and for nobody else', PurchaseOrdersService::portalApprovals($conn, $loner) === [] && PurchaseOrdersService::portalApprovals($conn, $asker) === []);
    ok('the portal Approvals tab shows for the manager', PurchaseOrdersService::userIsApprover($conn, $boss));
    ok('...not for a person nothing ever waited on', !PurchaseOrdersService::userIsApprover($conn, $loner));
    ok('a person it is not waiting on is refused', threw(fn() => PurchaseOrdersService::decideApprovalAsPerson($conn, $loner, $p1, 'approved', 'ZZ Loner', '', $ip)) !== null);

    // Documents on the portal - a setting (Ed, 19 Dec 2026), off by default.
    $tmpDoc = tempnam(sys_get_temp_dir(), 'zzpoa');
    file_put_contents($tmpDoc, "%PDF-1.4 ZZ approval test\n");
    PurchaseOrdersService::addDocument($conn, $ctx, $p1, $tmpDoc, 'zz-quote.pdf', true);
    @unlink($tmpDoc);
    $item = (int)$conn->query("SELECT original_item_id FROM purchase_orders WHERE id = $p1")->fetchColumn();
    PurchaseOrdersService::writeSettings($conn, ['po_portal_documents' => '0']);
    $pa = PurchaseOrdersService::portalApprovals($conn, $boss)[0];
    ok('setting off: the portal says how many documents, and lists none', $pa['documents'] === 1 && $pa['files'] === []);
    ok('setting off: a document cannot be downloaded', threw(fn() => PurchaseOrdersService::portalDocumentVersion($conn, $boss, $p1, $item)) !== null);
    PurchaseOrdersService::writeSettings($conn, ['po_portal_documents' => '1']);
    $pa = PurchaseOrdersService::portalApprovals($conn, $boss)[0];
    ok('setting on: the documents are listed, the original first', count($pa['files']) === 1 && $pa['files'][0]['original'] === true);
    ok('setting on: the approver can download it', threw(fn() => PurchaseOrdersService::portalDocumentVersion($conn, $boss, $p1, $item)) === null);
    ok('setting on: someone it is not waiting on still cannot', threw(fn() => PurchaseOrdersService::portalDocumentVersion($conn, $loner, $p1, $item)) !== null);
    ok('...nor reach another PO\'s file through this PO', threw(fn() => PurchaseOrdersService::portalDocumentVersion($conn, $boss, $p1, $item + 999999)) !== null);
    $r = PurchaseOrdersService::decideApprovalAsPerson($conn, $boss, $p1, 'approved', 'ZZ Boss', 'ZZ approved', $ip);
    ok('the manager approves on the portal: fully approved', $r['result'] === 'approved' && $r['approval']['status'] === 'approved');
    ok('once decided it leaves their list, but the tab stays (they have signed one)', PurchaseOrdersService::portalApprovals($conn, $boss) === [] && PurchaseOrdersService::userIsApprover($conn, $boss));
    ok('once decided, its documents are closed to them again', threw(fn() => PurchaseOrdersService::portalDocumentVersion($conn, $boss, $p1, $item)) !== null);

    echo "\nThe signed record (slice 6)\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_after_approval' => 'lock', 'po_record_on_reject' => '1']);
    $ap1 = $latest($p1);
    ok('the signed record is written the moment it is approved - here by a person on the portal', !empty($ap1['record_item_id']) && strlen((string)$ap1['record_sha256']) === 64);
    $fileSha = (string)$conn->query("SELECT v.sha256 FROM files_items i JOIN files_versions v ON v.id = i.current_version_id WHERE i.id = " . (int)$ap1['record_item_id'])->fetchColumn();
    ok('its fingerprint is the fingerprint Files holds for the stored file', $fileSha === $ap1['record_sha256'], "$fileSha vs {$ap1['record_sha256']}");
    $data = json_decode($ap1['record_data'], true);
    ok('the record holds every sign-off, with typed name, time and IP', count($data['signoffs']) === 5 && $data['signoffs'][4]['typed_name'] === 'ZZ Boss' && $data['signoffs'][4]['ip'] === $ip);
    ok('the page is made from exactly that data', hash('sha256', PurchaseOrdersService::approvalRecordHtml($data)) === $ap1['record_sha256']);
    $evil = $data; $evil['title'] = '<script>alert(1)</script>'; $evil['signoffs'][0]['comment'] = '<img src=x onerror=alert(1)>';
    $html = PurchaseOrdersService::approvalRecordHtml($evil);
    ok('the page never carries script, whatever was typed', stripos($html, '<script') === false && stripos($html, '<img') === false);
    $recName = (string)$conn->query("SELECT name FROM files_items WHERE id = " . (int)$ap1['record_item_id'])->fetchColumn();
    ok('it is in the PO\'s folder as "Signed approval - <number>.html"', strpos($recName, 'Signed approval - ') === 0 && substr($recName, -5) === '.html', $recName);

    ok('approved and set to lock: the total cannot change', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['total' => '999'], $p1)) !== null);
    ok('...but the notes, and the status (to archive it), can', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['notes' => 'ZZ after approval'], $p1)) === null);
    PurchaseOrdersService::writeSettings($conn, ['po_after_approval' => 'warn']);
    ok('set to warn: the total can change', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['total' => '1150'], $p1)) === null);
    $chg = PurchaseOrdersService::changedSinceApproval($conn, $latest($p1));
    ok('...and the change since approval is shown, approved value and now', count($chg) === 1 && $chg[0][0] === 'Total' && (float)$chg[0][1] === 1100.0 && (float)$chg[0][2] === 1150.0, json_encode($chg));
    PurchaseOrdersService::writeSettings($conn, ['po_after_approval' => 'lock']);
    ok('reopening needs a reason', threw(fn() => PurchaseOrdersService::reopenApproval($conn, $ctx, $p1, '')) !== null);
    PurchaseOrdersService::reopenApproval($conn, $ctx, $p1, 'ZZ supplier changed the price');
    ok('reopened: out of the approved state, back to its old status', $latest($p1)['status'] === 'reopened' && $status($p1)['stage'] !== 'approved');
    ok('...and it can be changed again', threw(fn() => PurchaseOrdersService::save($conn, $ctx, ['total' => '1200'], $p1)) === null);
    ok('...while the signed record of what WAS approved stays', !empty($latest($p1)['record_item_id']));

    ok('the PDF copy is refused when it is not a PDF', threw(fn() => PurchaseOrdersService::saveApprovalPdf($conn, $ctx, $p1, 'hello')) !== null);
    $pdfId = PurchaseOrdersService::saveApprovalPdf($conn, $ctx, $p1, "%PDF-1.4 ZZ signed copy\n%%EOF");
    ok('a PDF copy is kept beside the record, once', $pdfId > 0 && PurchaseOrdersService::saveApprovalPdf($conn, $ctx, $p1, "%PDF-1.4 ZZ again\n%%EOF") === $pdfId);
    ok('the PO was marked Fully approved (its history says so - later checks reopen it)', (bool)$conn->query("SELECT 1 FROM purchase_order_audit WHERE purchase_order_id = $p1 AND field_name = 'approval' AND new_value = 'Fully approved (ZZ Boss, portal)'")->fetchColumn());   // a portal person is named in the text

    $so = approvalSignoffs($conn, (int)$a['id']);
    $last = end($so);
    ok('every decision is a sign-off: 5 of them (return, approve, two votes, the manager)', count($so) === 5, (string)count($so));
    ok('a sign-off keeps the typed name, IP, round and step', $last['typed_name'] === 'ZZ Boss' && $last['ip_address'] === $ip
        && (int)$last['round'] >= 3 && $last['step_name'] === 'Manager' && (int)$last['user_id'] === $boss);
    $hist = array_column(approvalEvents($conn, (int)$a['id']), 'action');
    ok('the history has the whole story', !array_diff(['started', 'step_skipped', 'returned', 'resubmitted', 'step_passed', 'approved'], $hist), implode(',', $hist));
    $poh = array_column(PurchaseOrdersService::history($conn, $ctx, $p1), 'field');
    ok('the PO\'s own history says so too', in_array('approval', $poh, true) || in_array('approval', array_column(PurchaseOrdersService::history($conn, $ctx, $p1), 'field_name'), true));

    echo "\nFallbacks, currencies, withdraw, reject, override\n" . str_repeat('=', 72) . "\n";
    // No Requested by: the manager step finds nobody and goes to its fallback - never skipped.
    $p2 = $po(['total' => '3000', 'currency' => 'EUR']);   // under 5,000: only the currency rule makes the step run
    $a2 = PurchaseOrdersService::sendForApproval($conn, $ctx, $p2);
    $s2 = approvalSteps($a2);
    ok('"over 5,000 GBP" on a EUR PO cannot be read, so the step RUNS', empty($s2[2]['skipped']));
    $view = approvalView($conn, 'purchase_order', $p2);
    ok('the view lists the steps and who it waits on', count($view['steps']) === 4 && $view['waiting_on_names'] === ['ZZ Supervisor']);

    $before2 = $status($p2);
    $conn->prepare("UPDATE approvals SET before_state = ? WHERE id = ?")->execute([(string)$before2['id'], (int)$a2['id']]);
    ok('withdrawing needs a reason', threw(fn() => PurchaseOrdersService::withdrawApproval($conn, $ctx, $p2, '')) !== null);
    PurchaseOrdersService::withdrawApproval($conn, $ctx, $p2, 'ZZ wrong supplier');
    ok('withdrawn: out of approval', $latest($p2)['status'] === 'withdrawn');

    $a2 = PurchaseOrdersService::sendForApproval($conn, $ctx, $p2);
    $a2 = approvalDecide($conn, (int)$a2['id'], ['analyst_id' => $sup], 'approved', 'ZZ Supervisor', '', $ip)['approval'];
    $a2 = approvalDecide($conn, (int)$a2['id'], ['analyst_id' => $m1], 'approved', 'ZZ M1', '', $ip)['approval'];
    $a2 = approvalDecide($conn, (int)$a2['id'], ['analyst_id' => $m3], 'approved', 'ZZ M3', '', $ip)['approval'];
    ok('the big-spend step runs for the EUR PO', (int)$a2['step_no'] === 3 && (int)$a2['approver_id'] === $fb);
    $a2 = approvalDecide($conn, (int)$a2['id'], ['analyst_id' => $fb], 'approved', 'ZZ Fallback', '', $ip)['approval'];
    ok('no Requested by: the manager step goes to its fallback person', (int)$a2['step_no'] === 4 && $a2['approver_kind'] === null && (int)$a2['approver_id'] === $fb,
        json_encode(['kind' => $a2['approver_kind'], 'approver' => $a2['approver_id']]));
    $ev = array_column(approvalEvents($conn, (int)$a2['id']), 'action');
    ok('...and the fallback is on the record', in_array('step_fallback', $ev, true));

    $r = approvalDecide($conn, (int)$a2['id'], ['analyst_id' => $fb], 'rejected', 'ZZ Fallback', 'ZZ too dear', $ip);
    ok('a rejection ends it', $r['result'] === 'rejected' && $status($p2)['stage'] === 'rejected');
    PurchaseOrdersService::afterApprovalChange($conn, $p2);
    $rn = (string)$conn->query("SELECT i.name FROM approvals a JOIN files_items i ON i.id = a.record_item_id WHERE a.id = " . (int)$latest($p2)['id'])->fetchColumn();
    ok('a rejection writes a "Rejected - <number>" record too (the setting is on)', strpos($rn, 'Rejected - ') === 0, $rn);

    $p3 = $po(['requested_by_user_id' => $loner]);
    $a3 = PurchaseOrdersService::sendForApproval($conn, $ctx, $p3);
    $o = approvalOverride($conn, (int)$a3['id'], $admin, 'approved', 'ZZ Admin', 'ZZ urgent', $ip);
    ok('an administrator\'s override passes the step, recorded as an override', $o['result'] === 'passed'
        && (int)$conn->query("SELECT COUNT(*) FROM approval_signoffs WHERE approval_id = " . (int)$a3['id'] . " AND is_override = 1")->fetchColumn() === 1);
    ok('an override needs a reason', threw(fn() => approvalOverride($conn, (int)$a3['id'], $admin, 'approved', 'ZZ Admin', '', $ip)) !== null);

    // The person who registered a PO never approves it, even as the step's named approver.
    $p5 = $po();
    $conn->prepare("UPDATE purchase_orders SET registered_by_analyst_id = ? WHERE id = ?")->execute([$sup, $p5]);
    $a5 = PurchaseOrdersService::sendForApproval($conn, $ctx, $p5);
    ok('the registrar cannot decide, even as the named approver', !approvalMayDecide($conn, $a5, $sup)
        && threw(fn() => approvalDecide($conn, (int)$a5['id'], ['analyst_id' => $sup], 'approved', 'ZZ Supervisor', '', $ip)) !== null);
    $pr5 = approvalProgress($conn, $a5);
    ok('...so the step is Stuck or gone to a fallback - never waved through', $pr5['stuck'] || (int)$a5['approver_id'] !== $sup);

    echo "\nNotifications (slice 5)\n" . str_repeat('=', 72) . "\n";
    $cnt = function (string $table, string $col, int $who, string $type, int $poId) use ($conn): int {
        // The bell folds repeat unread notices about one record into one row (event_count) -
        // so count the events. (Each person here only ever gets one type, so the type holds.)
        $st = $conn->prepare("SELECT COALESCE(SUM(event_count), 0) FROM $table WHERE $col = ? AND entity_type = 'purchase_order' AND entity_id = ?
                                  AND event_type = ?");
        $st->execute([$who, $poId, $type]);
        return (int)$st->fetchColumn();
    };
    $p6 = $po(['requested_by_user_id' => $asker]);
    PurchaseOrdersService::sendForApproval($conn, $ctx, $p6);
    ok('sending it tells the supervisor in the bell', $cnt('notifications', 'analyst_id', $sup, 'purchase_order.awaiting', $p6) === 1);
    $a6 = $latest($p6);
    approvalDecide($conn, (int)$a6['id'], ['analyst_id' => $sup], 'returned', 'ZZ Supervisor', 'ZZ add the quote', $ip);
    PurchaseOrdersService::afterApprovalChange($conn, $p6);   // what the service runs after a decision
    ok('returning it tells whoever sent it, with the reason', $cnt('notifications', 'analyst_id', $admin, 'purchase_order.decided', $p6) === 1
        && (string)$conn->query("SELECT body FROM notifications WHERE event_type = 'purchase_order.decided' AND entity_id = $p6 ORDER BY id DESC LIMIT 1")->fetchColumn() === 'Returned for corrections: ZZ add the quote');
    ok('...and not the person who returned it', $cnt('notifications', 'analyst_id', $sup, 'purchase_order.decided', $p6) === 0);
    PurchaseOrdersService::resubmitApproval($conn, $ctx, $p6, 'ZZ added');
    ok('resubmitting tells the step again', $cnt('notifications', 'analyst_id', $sup, 'purchase_order.awaiting', $p6) === 2);
    $t = PurchaseOrdersService::remindApproval($conn, $ctx, $p6);
    ok('Remind tells them again', $t >= 1 && $cnt('notifications', 'analyst_id', $sup, 'purchase_order.awaiting', $p6) === 3);
    ok('a second Remind the same day is refused', threw(fn() => PurchaseOrdersService::remindApproval($conn, $ctx, $p6)) !== null);
    $a6 = approvalDecide($conn, (int)$latest($p6)['id'], ['analyst_id' => $sup], 'approved', 'ZZ Supervisor', '', $ip)['approval'];
    PurchaseOrdersService::tellApproval($conn, $p6);
    ok('reaching the team step tells each member who may vote', $cnt('notifications', 'analyst_id', $m1, 'purchase_order.awaiting', $p6) === 1
        && $cnt('notifications', 'analyst_id', $m2, 'purchase_order.awaiting', $p6) === 1 && $cnt('notifications', 'analyst_id', $m3, 'purchase_order.awaiting', $p6) === 1);
    approvalDecide($conn, (int)$a6['id'], ['analyst_id' => $m1], 'approved', 'ZZ M1', '', $ip);
    approvalDecide($conn, (int)$a6['id'], ['analyst_id' => $m2], 'approved', 'ZZ M2', '', $ip);
    PurchaseOrdersService::tellApproval($conn, $p6);
    ok('reaching the manager step tells the manager on the portal bell', $cnt('portal_notifications', 'user_id', $boss, 'purchase_order.awaiting', $p6) === 1);
    PurchaseOrdersService::decideApprovalAsPerson($conn, $boss, $p6, 'approved', 'ZZ Boss', '', $ip);
    ok('fully approved tells whoever sent it', $cnt('notifications', 'analyst_id', $admin, 'purchase_order.decided', $p6) === 2);

    echo "\nWorkflow triggers (slice 7)\n" . str_repeat('=', 72) . "\n";
    $runs = function (string $ev) use ($conn, $wfByEvent): array {
        return $conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = " . (int)$wfByEvent[$ev] . " ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    };
    foreach (['registered' => 'registering a PO', 'sent_for_approval' => 'sending one for approval', 'approved' => 'full approval',
              'returned' => 'a return for corrections', 'rejected' => 'a rejection'] as $ev => $what) {
        ok("purchase_order.$ev fires on $what", count($runs($ev)) > 0);
    }
    $ret = json_decode((string)(($runs('returned'))[0] ?? ''), true);
    ok('the returned run carries the PO and the reason', ($ret['purchase_order']['number'] ?? '') !== '' && ($ret['approval']['comment'] ?? '') === 'ZZ add the quote');
    ok('...and its company, for company-scoped workflows', array_key_exists('tenant_id', (array)$ret));

    echo "\nWorkflow actions (slice 7)\n" . str_repeat('=', 72) . "\n";
    $regStatus = (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'new' AND is_default = 0 AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn()
              ?: (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = 'new' AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
    $ticketId = (int)$conn->query("SELECT id FROM tickets ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'purchase_order.registered', ?, ?, 1)")->execute([
        'ZZ poa actions', json_encode([['field' => 'purchase_order.title', 'op' => 'equals', 'value' => 'ZZ wf PO']]),
        json_encode([['type' => 'set_po_status', 'args' => ['po_id' => '{{purchase_order.id}}', 'status_id' => (string)$regStatus]],
                     ['type' => 'link_po_to_ticket', 'args' => ['po_id' => '{{purchase_order.id}}', 'ticket_id' => (string)$ticketId]]]),
    ]);
    $made['workflows'][] = (int)$conn->lastInsertId();
    $pw = $po(['title' => 'ZZ wf PO']);
    ok('a workflow can set a PO\'s status (set_po_status)', (int)$status($pw)['id'] === $regStatus, $status($pw)['name']);
    ok('...and link it to a ticket (link_po_to_ticket)', (int)$conn->query("SELECT COUNT(*) FROM purchase_order_links WHERE purchase_order_id = $pw AND entity_type = 'ticket' AND entity_id = $ticketId")->fetchColumn() === 1);
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'purchase_order.sent_for_approval', ?, ?, 1)")->execute([
        'ZZ poa actions 2', json_encode([['field' => 'purchase_order.title', 'op' => 'equals', 'value' => 'ZZ wf PO']]),
        json_encode([['type' => 'set_po_status', 'args' => ['po_id' => '{{purchase_order.id}}', 'status_id' => (string)$regStatus]]]),
    ]);
    $made['workflows'][] = $wf2 = (int)$conn->lastInsertId();
    PurchaseOrdersService::sendForApproval($conn, $ctx, $pw);
    ok('...but not while it waits for approval: the status follows the approval', $status($pw)['stage'] === 'approval', $status($pw)['name']);
    $log = (string)$conn->query("SELECT step_log FROM workflow_executions WHERE workflow_id = $wf2 ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('...and the workflow step fails saying why', stripos($log, 'waiting for approval') !== false, substr($log, 0, 200));

    echo "\nExpected delivery on the Calendar (slice 7)\n" . str_repeat('=', 72) . "\n";
    $calFor = function (int $poId) use ($conn): array {
        $n = (string)$conn->query("SELECT number FROM purchase_orders WHERE id = $poId")->fetchColumn();
        $st = $conn->prepare("SELECT title, start_datetime FROM calendar_events WHERE source = 'po_delivery' AND title LIKE ?");
        $st->execute(['%' . $n . ' %']);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    PurchaseOrdersService::saveSettings($conn, ['calendar_deliveries' => 0]);
    $pc = $po(['title' => 'ZZ approval PO secret title', 'expected_delivery_date' => date('Y-m-d', strtotime('+10 days'))]);
    ok('setting off (the default): no calendar entry', $calFor($pc) === []);
    PurchaseOrdersService::saveSettings($conn, ['calendar_deliveries' => 1]);
    $ev = $calFor($pc);
    ok('setting on: the expected delivery is on the calendar, on its day', count($ev) === 1 && substr($ev[0]['start_datetime'], 0, 10) === date('Y-m-d', strtotime('+10 days')));
    ok('...showing only the number and the supplier - never the title', strpos($ev[0]['title'] ?? '', 'ZZ Approvals Supplier') !== false && strpos($ev[0]['title'] ?? '', 'secret') === false, $ev[0]['title'] ?? '');
    PurchaseOrdersService::save($conn, $ctx, ['expected_delivery_date' => date('Y-m-d', strtotime('+12 days'))], $pc);
    $ev = $calFor($pc);
    ok('moving the date moves the entry', count($ev) === 1 && substr($ev[0]['start_datetime'], 0, 10) === date('Y-m-d', strtotime('+12 days')));
    $ac = PurchaseOrdersService::sendForApproval($conn, $ctx, $pc);
    approvalDecide($conn, (int)$ac['id'], ['analyst_id' => $sup], 'rejected', 'ZZ Supervisor', 'ZZ no budget', $ip);
    PurchaseOrdersService::afterApprovalChange($conn, $pc);
    ok('a rejected PO leaves the calendar', $calFor($pc) === []);
    PurchaseOrdersService::saveSettings($conn, ['calendar_deliveries' => 0]);
    ok('turning the setting off clears every delivery entry', (int)$conn->query("SELECT COUNT(*) FROM calendar_events WHERE source = 'po_delivery'")->fetchColumn() === 0);

    echo "\nWaiting for me, restart setting, delete\n" . str_repeat('=', 72) . "\n";
    $mine = approvalWaitingFor($conn, $m2);
    ok('a team member sees it in Waiting for me', in_array($p3, array_column($mine, 'subject_id'), true));
    ok('PurchaseOrdersService::waitingOn() agrees', in_array($p3, PurchaseOrdersService::waitingOn($conn, $m2), true));

    // Slice 8: the AI tools (read only) - the approval through the same service.
    require_once __DIR__ . '/../includes/mcp/tools.php';
    $key = ['company_scope' => null, 'analyst_name' => 'ZZ'];
    $num1 = (string)$conn->query("SELECT number FROM purchase_orders WHERE id = $p1")->fetchColumn();
    $txt = mcpToolGetPurchaseOrder($conn, ['po' => $num1], $admin, $key);
    ok('AI get_purchase_order: the approval, its steps and its sign-offs', strpos($txt, 'Approval (') !== false && strpos($txt, 'Sign-offs:') !== false && strpos($txt, 'signed "ZZ Boss"') !== false, substr($txt, 0, 300));
    ok('...and never an IP address', strpos($txt, $ip) === false);
    $num3 = (string)$conn->query("SELECT number FROM purchase_orders WHERE id = $p3")->fetchColumn();
    $w = mcpToolPurchaseOrdersWaitingForMe($conn, [], $m2, $key);
    ok('AI purchase_orders_waiting_for_me: the team member is told what waits on them', strpos($w, $num3) !== false, substr($w, 0, 200));
    ok('...and someone with nothing waiting is told so', strpos(mcpToolPurchaseOrdersWaitingForMe($conn, [], $fb, $key), 'No purchase orders') === 0);
    $mctx = new ActorContext($m2, null, 'ui', 'en', 'ZZ Member2');
    $tiles = array_column(PurchaseOrdersService::dashboard($conn, $ctx)['tiles'], 'key');
    ok('the dashboard has a Waiting for me tile, first', ($tiles[0] ?? '') === 'mine');
    ok('someone who has already voted does not', !in_array($p2, array_column(approvalWaitingFor($conn, $m1), 'subject_id'), true));

    PurchaseOrdersService::writeSettings($conn, ['po_approval_restart' => '1']);
    $p4 = $po();
    $a4 = PurchaseOrdersService::sendForApproval($conn, $ctx, $p4);
    $a4 = approvalDecide($conn, (int)$a4['id'], ['analyst_id' => $sup], 'approved', 'ZZ Supervisor', '', $ip)['approval'];
    approvalDecide($conn, (int)$a4['id'], ['analyst_id' => $m1], 'returned', 'ZZ M1', 'ZZ add the quote', $ip);
    $a4 = PurchaseOrdersService::resubmitApproval($conn, $ctx, $p4);
    ok('with "start again" set, a resubmitted PO goes back to step 1', (int)$a4['step_no'] === 1);

    $aid = (int)$a4['id'];
    PurchaseOrdersService::delete($conn, $ctx, $p4);
    $made['po'] = array_values(array_diff($made['po'], [$p4]));
    ok('deleting a PO takes its approvals, sign-offs and history with it',
        (int)$conn->query("SELECT COUNT(*) FROM approvals WHERE id = $aid")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM approval_signoffs WHERE approval_id = $aid")->fetchColumn() === 0);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    echo "\nCleaning up\n" . str_repeat('=', 72) . "\n";
    foreach ($s6Before as $k => $v) {
        if ($v === false) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?")->execute([$v, $k]);
    }
    PurchaseOrdersService::syncCalendar($conn);   // the install's own deliveries, as its setting says
    if ($docsBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'po_portal_documents'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'po_portal_documents'")->execute([$docsBefore]);
    if ($restartBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'po_approval_restart'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'po_approval_restart'")->execute([$restartBefore]);
    foreach ($made['po'] as $id) {
        foreach (['notifications', 'portal_notifications'] as $nt) {
            try { $conn->prepare("DELETE FROM $nt WHERE entity_type = 'purchase_order' AND entity_id = ?")->execute([$id]); } catch (Throwable $e) {}
        }
        try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { echo "  (po $id: " . $e->getMessage() . ")\n"; }
    }
    foreach ($made['chains'] as $id) approvalDeleteChain($conn, 'purchase_order', $id);
    if ($made['workflows']) {
        $in = implode(',', array_map('intval', $made['workflows']));
        $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($in)");
        $conn->exec("DELETE FROM workflows WHERE id IN ($in)");
    }
    foreach ($made['supplier'] as $id) $conn->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$id]);
    if ($made['team']) { $conn->prepare("DELETE FROM analyst_teams WHERE team_id = ?")->execute([$made['team']]); $conn->prepare("DELETE FROM teams WHERE id = ?")->execute([$made['team']]); }
    foreach (array_reverse($made['users']) as $id) { try { $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  (user $id: " . $e->getMessage() . ")\n"; } }
    foreach ($made['analysts'] as $id) { try { $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  (analyst $id: " . $e->getMessage() . ")\n"; } }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ approval%')
                                    + (SELECT COUNT(*) FROM approval_chains WHERE name LIKE 'ZZ %')
                                    + (SELECT COUNT(*) FROM analysts WHERE username LIKE 'zz_poa_%')
                                    + (SELECT COUNT(*) FROM users WHERE email LIKE 'zz.poa.%')")->fetchColumn();
    $orphans = (int)$conn->query("SELECT COUNT(*) FROM approvals a LEFT JOIN purchase_orders po ON po.id = a.subject_id WHERE a.subject_type = 'purchase_order' AND po.id IS NULL")->fetchColumn();
    ok('nothing ZZ is left, and no approval is left without its PO', $left === 0 && $orphans === 0, "left=$left orphans=$orphans");
}
echo str_repeat('-', 72) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
