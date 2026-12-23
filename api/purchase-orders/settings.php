<?php
/**
 * API: Purchase orders -> Settings (7.0.0, discussion #559).
 *
 * Each tab is its own permission (purchase-orders/settings/manifest.php), checked here for
 * reading and writing alike. Every value is validated by PurchaseOrdersService or the
 * shared NumberingEngine - the manifest declares no setting_keys, so this is the only way in.
 *
 * GET  view=general | numbering | statuses | approvals | categories | org_roles (#603) | tax | budgets
 * POST action=save_general | save_numbering | list_save | list_delete | value_save | value_delete
 *      | save_status | delete_status | hide_status (#603) | chain_* | category_* | org_role_* (#603) | tax_* | save_budget_settings
 *
 * 7.0.0 stage 3: the numbering actions (save_numbering, list_*, value_*) number POs, or with
 * which=budget the budgets (Settings -> Budgets) - the same code on the budgets' own
 * NumberingEngine profile, tables and permission, never a copy.
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/purchase_orders.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('purchase-orders');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pf = PurchaseOrdersService::numberingProfile();
$bpf = PurchaseOrderBudgets::numberingProfile();   // 7.0.0 stage 3: budget ids
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };
$numberingView = function (?array $p = null) use ($conn, $pf) {
    $p = $p ?: $pf;   // the PO profile, or the budgets' (7.0.0 stage 3)
    $cfg = NumberingEngine::config($conn, $p, true);
    $issued = 0;
    try { $issued = (int)$conn->query("SELECT COUNT(*) FROM {$p['records']} WHERE {$p['number_col']} IS NOT NULL")->fetchColumn(); } catch (Throwable $e) { /* before verification */ }
    return ['config' => $cfg, 'example' => NumberingEngine::example($conn, $p, $cfg), 'lists' => NumberingEngine::lists($conn, $p),
            'separators' => array_keys(NumberingEngine::SEPARATORS), 'settings' => PurchaseOrdersService::settings($conn),
            'issued' => $issued];
};
/** Settings -> Approvals (7.0.0 stage 2): the chains and what the step editor offers. */
// 7.0.0 stage 3: Settings -> Tax rates - the list and "Amounts are entered".
$taxView = function () use ($conn) {
    return ['rates' => PurchaseOrderTax::rates($conn), 'ready' => PurchaseOrderTax::ready($conn),
            'multi' => isMultiTenant($conn), 'companies' => isMultiTenant($conn) ? $conn->query("SELECT id, name FROM tenants WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) : [],
            'amounts_entered' => PurchaseOrdersService::settings($conn)['amounts_entered']];
};
$approvalsView = function () use ($conn) {
    $ready = approvalsReady($conn) && PurchaseOrdersService::stage2Ready($conn);
    return [
        'ready'    => $ready,
        'chains'   => $ready ? approvalChains($conn, 'purchase_order') : [],
        'analysts' => $conn->query("SELECT id, full_name AS name FROM analysts WHERE COALESCE(is_active, 1) = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC),
        'teams'    => $conn->query("SELECT id, name FROM teams WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
        'statuses' => array_values(array_filter(PurchaseOrdersService::statuses($conn, true), function ($s) { return $s['stage'] === 'approval'; })),
        'fields'   => PurchaseOrdersService::approvalFieldLabels(),
        'ops'      => APPROVAL_CONDITION_OPS,
        'settings' => PurchaseOrdersService::settings($conn),
        'categories' => PurchaseOrdersService::categories($conn, true),   // dropdowns, never typed values
        'companies'  => $conn->query("SELECT id, name FROM tenants WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),   // 7.0.0 stage 3: the Company condition
        'currencies' => Money::favourites(),
    ];
};
// Settings -> Statuses. #603: with several companies, the companies too - each company hides
// shared statuses and adds its own (answer 2a). Only the companies this person can reach.
$statusesView = function () use ($conn) {
    $multi = isMultiTenant($conn) && PurchaseOrdersService::statusCompaniesReady($conn);
    $companies = [];
    if ($multi) {
        $reach = getAccessibleTenantIds($conn, (int)$_SESSION['analyst_id']);
        foreach ($conn->query("SELECT id, name FROM tenants WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if (in_array((int)$t['id'], $reach, true)) $companies[] = ['id' => (int)$t['id'], 'name' => $t['name']];
        }
    }
    return ['statuses' => PurchaseOrdersService::statuses($conn), 'stages' => PurchaseOrdersService::STAGES, 'multi' => $multi, 'companies' => $companies];
};
/** A company this person can reach, or a validation error (#603: a company's statuses). */
$reachable = function ($tid) use ($conn) {
    $tid = (int)$tid;
    if (!$tid || !analystCanAccessTenant($conn, (int)$_SESSION['analyst_id'], $tid)) throw new ServiceError('validation', 'invalid_field', 'Choose a company from the list.');
    return $tid;
};
/** The engine speaks InvalidArgumentException; the screens want its message. */
$engine = function (callable $f) {
    try { return $f(); } catch (InvalidArgumentException $e) { throw new ServiceError('validation', 'invalid_field', $e->getMessage()); }
};
/** A list or value id that exists, or a validation error. */
$mustExist = function (string $table, int $id, string $what) use ($conn) {
    $st = $conn->prepare("SELECT 1 FROM {$table} WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetchColumn()) throw new ServiceError('validation', 'invalid_field', "That {$what} no longer exists.");
};

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        switch ((string)($_GET['view'] ?? '')) {
            case 'general':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_GENERAL, $conn);
                $ok(['settings' => PurchaseOrdersService::settings($conn), 'currencies' => Money::favourites(),
                     'mailboxes' => $conn->query("SELECT id, name FROM target_mailboxes WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),   // 7.0.0 stage 3
                     // several companies: each one's own mailbox and terms (only drawn when there is more than one)
                     'multi' => isMultiTenant($conn), 'companies' => isMultiTenant($conn) ? PurchaseOrdersService::companySendSettings($conn) : [],
                     'tiles' => PurchaseOrdersService::DASHBOARD_TILES]);   // #603: the Dashboard tiles to tick
            case 'numbering':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
                $ok($numberingView());
            case 'statuses':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
                $ok($statusesView());
            case 'approvals':   // 7.0.0 stage 2
                requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
                $ok($approvalsView());
            case 'org_roles':   // #603: the roles another organisation can have on a PO
                requireCapabilityJson(Cap::PURCHASE_ORDERS_ORG_ROLES, $conn);
                $ok(['roles' => PurchaseOrderParties::roles($conn), 'ready' => PurchaseOrderParties::ready($conn)]);
            case 'categories':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_CATEGORIES, $conn);
                $ok(['categories' => PurchaseOrdersService::categories($conn), 'ready' => PurchaseOrdersService::stage2Ready($conn)]);
            case 'ai':   // 7.0.0 stage 4: the assistant's own settings (the provider panel uses api/system/ai/*)
                requireCapabilityJson(Cap::PURCHASE_ORDERS_AI, $conn);
                require_once '../../includes/ai_settings.php';
                $ok(['settings' => PurchaseOrdersService::settings($conn), 'configured' => aiFeatureReady($conn, 'purchase_orders_ai')]);
            case 'tax':   // 7.0.0 stage 3
                requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
                $ok($taxView());
            case 'budgets':   // 7.0.0 stage 3: the settings and the budget id format
                requireCapabilityJson(Cap::PURCHASE_ORDERS_BUDGET_SETTINGS, $conn);
                $ok(['settings' => PurchaseOrdersService::settings($conn), 'ready' => PurchaseOrderBudgets::ready($conn), 'numbering' => $numberingView($bpf)]);
        }
        echo json_encode(['success' => false, 'error' => 'Unknown view']);
        exit;
    }

    csrfRequireWriteMethod();
    $in = $_POST;
    if (empty($in) && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
    // 7.0.0 stage 3: which numbering the numbering actions are about - POs, or budgets.
    $which = ($in['which'] ?? 'po') === 'budget' ? 'budget' : 'po';
    $npf = $which === 'budget' ? $bpf : $pf;
    $ncap = $which === 'budget' ? Cap::PURCHASE_ORDERS_BUDGET_SETTINGS : Cap::PURCHASE_ORDERS_NUMBERING;
    $usedBy = $which === 'budget' ? 'Budgets' : 'Purchase orders';
    $nview = function () use ($numberingView, $npf) { return $numberingView($npf); };
    switch ((string)($in['action'] ?? '')) {
        case 'save_general':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_GENERAL, $conn);
            $saved = PurchaseOrdersService::saveSettings($conn, $in);
            if (isset($in['companies']) && is_array($in['companies']) && isMultiTenant($conn)) PurchaseOrdersService::saveCompanySendSettings($conn, $in['companies']);
            // #603: each company's own Dashboard tiles - [{tenant_id, hidden: [keys] | null = the install's}]
            if (isset($in['company_tiles']) && is_array($in['company_tiles']) && isMultiTenant($conn)) PurchaseOrdersService::saveCompanyDashboardTiles($conn, $in['company_tiles']);
            $ok(['settings' => $saved]);

        case 'save_numbering':
            requireCapabilityJson($ncap, $conn);
            $parts = is_string($in['parts'] ?? null) ? json_decode($in['parts'], true) : ($in['parts'] ?? null);
            $reset = ($in['reset'] ?? 'yearly') === 'never' ? 'never' : 'yearly';
            try {
                $clean = NumberingEngine::validate($conn, $npf, $parts, $reset);
            } catch (InvalidArgumentException $e) {
                throw new ServiceError('validation', 'invalid_field', $e->getMessage());
            }
            $sep = (string)($in['separator'] ?? '-');
            if (!array_key_exists($sep, NumberingEngine::SEPARATORS)) throw new ServiceError('validation', 'invalid_field', 'Choose a separator from the list.');
            // The counter's scope: the ticked lists, kept to those in the format; every one = 'all'
            // (the same rule as Projects -> Settings -> Numbering, api/projects/numbering.php).
            $inFormat = NumberingEngine::formatLists($clean);
            $scopeIn = is_array($in['scope'] ?? null) ? array_values(array_unique(array_map('intval', $in['scope']))) : null;
            $scope = $scopeIn === null ? 'all' : array_values(array_filter($inFormat, function ($id) use ($scopeIn) { return in_array($id, $scopeIn, true); }));
            $scopeStored = ($scope === 'all' || count($scope) === count($inFormat)) ? 'all' : json_encode($scope);
            PurchaseOrdersService::writeSettings($conn, [
                $npf['settings']['enabled']   => '1',
                $npf['settings']['format']    => json_encode($clean),
                $npf['settings']['separator'] => $sep,
                $npf['settings']['scope']     => $scopeStored,
                $npf['settings']['reset']     => $reset,
                $npf['settings']['year']      => ($in['year'] ?? 'issued') === 'start' ? 'start' : 'issued',
            ]);
            $ok($nview());

        // Lists and their values: the same actions, checks and words as Projects' numbering.
        case 'list_save':
            requireCapabilityJson($ncap, $conn);
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'Give the list a name of up to 60 characters.');
            $id = (int)($in['id'] ?? 0);
            $dup = $conn->prepare("SELECT id FROM {$npf['lists']} WHERE name = ? AND id <> ?");
            $dup->execute([$name, $id]);
            if ($dup->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'There is already a list with that name.');
            if ($id > 0) {
                $mustExist($npf['lists'], $id, 'list');
                $conn->prepare("UPDATE {$npf['lists']} SET name = ? WHERE id = ?")->execute([$name, $id]);
            } else {
                $pos = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM {$npf['lists']}")->fetchColumn();
                $conn->prepare("INSERT INTO {$npf['lists']} (name, display_order) VALUES (?, ?)")->execute([$name, $pos]);
            }
            $ok($nview());
        case 'list_delete':
            requireCapabilityJson($ncap, $conn);
            $listId = (int)($in['id'] ?? 0);
            if (in_array($listId, NumberingEngine::formatLists(NumberingEngine::config($conn, $npf, true)['parts']), true)) {
                throw new ServiceError('conflict', 'in_use', 'This list is part of the number. Take it out of the format first.');
            }
            $used = $conn->prepare("SELECT COUNT(*) FROM {$npf['chosen']} WHERE list_id = ?");
            $used->execute([$listId]);
            if ((int)$used->fetchColumn() > 0) throw new ServiceError('conflict', 'in_use', $usedBy . ' use values from this list, so it cannot be deleted.');
            $conn->prepare("DELETE FROM {$npf['lists']} WHERE id = ?")->execute([$listId]);
            $ok($nview());
        case 'value_save':
            requireCapabilityJson($ncap, $conn);
            $listId = (int)($in['list_id'] ?? 0);
            $mustExist($npf['lists'], $listId, 'list');
            $code = trim((string)($in['code'] ?? ''));
            // The code goes into the number: letters and digits, with dots, hyphens and underscores.
            if ($code === '' || mb_strlen($code) > 20 || !preg_match('/^[\p{L}\p{N}._-]+$/u', $code)) {
                throw new ServiceError('validation', 'invalid_field', 'A code is 1 to 20 letters or numbers (dots, hyphens and underscores allowed) - it goes into the number.');
            }
            $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 100) ?: null;
            $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
            $id = (int)($in['id'] ?? 0);
            $dup = $conn->prepare("SELECT id FROM {$npf['values']} WHERE list_id = ? AND code = ? AND id <> ?");
            $dup->execute([$listId, $code, $id]);
            if ($dup->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'This list already has that code.');
            if ($id > 0) {
                // A code in use stays as it is: the numbers already issued quote it.
                $cur = $conn->prepare("SELECT v.code, (SELECT COUNT(*) FROM {$npf['chosen']} pv WHERE pv.value_id = v.id) AS used
                                         FROM {$npf['values']} v WHERE v.id = ? AND v.list_id = ?");
                $cur->execute([$id, $listId]);
                $row = $cur->fetch(PDO::FETCH_ASSOC);
                if (!$row) throw new ServiceError('validation', 'invalid_field', 'That value no longer exists.');
                if ((int)$row['used'] > 0 && $row['code'] !== $code) {
                    throw new ServiceError('conflict', 'in_use', $usedBy . ' use this value, so its code cannot change. Switch it off and add a new one.');
                }
                $conn->prepare("UPDATE {$npf['values']} SET code = ?, label = ?, is_active = ? WHERE id = ?")->execute([$code, $label, $active, $id]);
            } else {
                $pos = $conn->prepare("SELECT COALESCE(MAX(display_order), 0) + 10 FROM {$npf['values']} WHERE list_id = ?");
                $pos->execute([$listId]);
                $conn->prepare("INSERT INTO {$npf['values']} (list_id, code, label, display_order, is_active) VALUES (?, ?, ?, ?, ?)")
                     ->execute([$listId, $code, $label, (int)$pos->fetchColumn(), $active]);
            }
            $ok($nview());
        case 'value_delete':
            requireCapabilityJson($ncap, $conn);
            $valueId = (int)($in['id'] ?? 0);
            $used = $conn->prepare("SELECT COUNT(*) FROM {$npf['chosen']} WHERE value_id = ?");
            $used->execute([$valueId]);
            // In use on a PO: never deleted - the numbers quote it. Switch it off instead.
            if ((int)$used->fetchColumn() > 0) throw new ServiceError('conflict', 'in_use', $usedBy . ' use this value, so it cannot be deleted. Switch it off instead.');
            $conn->prepare("DELETE FROM {$npf['values']} WHERE id = ?")->execute([$valueId]);
            $ok($nview());

        case 'save_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            if (!empty($in['tenant_id'])) $in['tenant_id'] = $reachable($in['tenant_id']);   // #603: a company's own
            PurchaseOrdersService::saveStatus($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok($statusesView());
        case 'delete_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::deleteStatus($conn, (int)($in['id'] ?? 0));
            $ok($statusesView());
        case 'hide_status':   // #603: a shared status hidden from one company, or shown again
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::hideStatus($conn, (int)($in['id'] ?? 0), $reachable($in['tenant_id'] ?? 0), !empty($in['hidden']));
            $ok($statusesView());

        // 7.0.0 stage 2: approval chains. Editing a chain never touches a PO already in
        // approval - each approval keeps its own copy of the chain (decision 6).
        case 'chain_save':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
            $engine(function () use ($conn, $in) {
                return approvalSaveChain($conn, 'purchase_order', ['name' => $in['name'] ?? '', 'steps' => $in['steps'] ?? [],
                    'applies_when' => $in['applies_when'] ?? null, 'is_active' => $in['is_active'] ?? 1], (int)($in['id'] ?? 0) ?: null);
            });
            $ok($approvalsView());
        case 'chain_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
            approvalDeleteChain($conn, 'purchase_order', (int)($in['id'] ?? 0));
            $ok($approvalsView());
        case 'chain_move':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
            approvalMoveChain($conn, 'purchase_order', (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $ok($approvalsView());
        case 'save_approval_settings':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
            PurchaseOrdersService::saveSettings($conn, ['approval_restart' => !empty($in['approval_restart']),
                                                        'portal_documents' => !empty($in['portal_documents']),
                                                        'after_approval' => ($in['after_approval'] ?? 'lock') === 'warn' ? 'warn' : 'lock',
                                                        'record_on_reject' => !empty($in['record_on_reject'])]);
            $ok($approvalsView());

        case 'org_role_save':   // #603
            requireCapabilityJson(Cap::PURCHASE_ORDERS_ORG_ROLES, $conn);
            PurchaseOrderParties::saveRole($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok(['roles' => PurchaseOrderParties::roles($conn)]);
        case 'org_role_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_ORG_ROLES, $conn);
            PurchaseOrderParties::deleteRole($conn, (int)($in['id'] ?? 0));
            $ok(['roles' => PurchaseOrderParties::roles($conn)]);
        case 'org_role_move':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_ORG_ROLES, $conn);
            PurchaseOrderParties::moveRole($conn, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $ok(['roles' => PurchaseOrderParties::roles($conn)]);
        case 'category_save':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_CATEGORIES, $conn);
            PurchaseOrdersService::saveCategory($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok(['categories' => PurchaseOrdersService::categories($conn)]);
        case 'category_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_CATEGORIES, $conn);
            PurchaseOrdersService::deleteCategory($conn, (int)($in['id'] ?? 0));
            $ok(['categories' => PurchaseOrdersService::categories($conn)]);
        case 'category_move':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_CATEGORIES, $conn);
            PurchaseOrdersService::moveCategory($conn, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $ok(['categories' => PurchaseOrdersService::categories($conn)]);

        // 7.0.0 stage 3: Tax rates
        case 'tax_save':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
            PurchaseOrderTax::saveRate($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok($taxView());
        case 'tax_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
            PurchaseOrderTax::deleteRate($conn, (int)($in['id'] ?? 0));
            $ok($taxView());
        case 'tax_move':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
            PurchaseOrderTax::moveRate($conn, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $ok($taxView());
        case 'save_budget_settings':   // 7.0.0 stage 3
            requireCapabilityJson(Cap::PURCHASE_ORDERS_BUDGET_SETTINGS, $conn);
            PurchaseOrdersService::saveSettings($conn, [
                'budget_year_month' => (int)($in['budget_year_month'] ?? 1), 'budget_year_day' => (int)($in['budget_year_day'] ?? 1),
                'budget_over' => $in['budget_over'] ?? 'warn', 'budget_commit' => $in['budget_commit'] ?? 'approved', 'budget_counts' => $in['budget_counts'] ?? 'net']);
            $ok(['settings' => PurchaseOrdersService::settings($conn)]);
        case 'save_ai_settings':   // 7.0.0 stage 4
            requireCapabilityJson(Cap::PURCHASE_ORDERS_AI, $conn);
            PurchaseOrdersService::saveSettings($conn, ['ai_documents' => !empty($in['ai_documents']), 'assistant_memory' => ($in['assistant_memory'] ?? 'person') === 'po' ? 'po' : 'person']);
            $ok(['settings' => PurchaseOrdersService::settings($conn)]);
        case 'save_tax_settings':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
            PurchaseOrdersService::saveSettings($conn, ['amounts_entered' => ($in['amounts_entered'] ?? 'net') === 'gross' ? 'gross' : 'net']);
            $ok($taxView());
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('purchase orders settings: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
