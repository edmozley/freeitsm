<?php
/**
 * API: Purchase orders -> Settings (7.0.0, discussion #559).
 *
 * Each tab is its own permission (purchase-orders/settings/manifest.php), checked here for
 * reading and writing alike. Every value is validated by PurchaseOrdersService or the
 * shared NumberingEngine - the manifest declares no setting_keys, so this is the only way in.
 *
 * GET  view=general | numbering | statuses
 * POST action=save_general | save_numbering | list_save | list_delete | value_save | value_delete
 *      | save_status | delete_status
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
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };
$numberingView = function () use ($conn, $pf) {
    $cfg = NumberingEngine::config($conn, $pf, true);
    $issued = 0;
    try { $issued = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE number IS NOT NULL")->fetchColumn(); } catch (Throwable $e) { /* before verification */ }
    return ['config' => $cfg, 'example' => NumberingEngine::example($conn, $pf, $cfg), 'lists' => NumberingEngine::lists($conn, $pf),
            'separators' => array_keys(NumberingEngine::SEPARATORS), 'settings' => PurchaseOrdersService::settings($conn),
            'issued' => $issued];
};
/** Settings -> Approvals (7.0.0 stage 2): the chains and what the step editor offers. */
// 7.0.0 stage 3: Settings -> Tax rates - the list and "Amounts are entered".
$taxView = function () use ($conn) {
    return ['rates' => PurchaseOrderTax::rates($conn), 'ready' => PurchaseOrderTax::ready($conn),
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
        'currencies' => Money::favourites(),
    ];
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
                $ok(['settings' => PurchaseOrdersService::settings($conn), 'currencies' => Money::favourites()]);
            case 'numbering':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
                $ok($numberingView());
            case 'statuses':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
                $ok(['statuses' => PurchaseOrdersService::statuses($conn), 'stages' => PurchaseOrdersService::STAGES]);
            case 'approvals':   // 7.0.0 stage 2
                requireCapabilityJson(Cap::PURCHASE_ORDERS_APPROVALS, $conn);
                $ok($approvalsView());
            case 'categories':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_CATEGORIES, $conn);
                $ok(['categories' => PurchaseOrdersService::categories($conn), 'ready' => PurchaseOrdersService::stage2Ready($conn)]);
            case 'tax':   // 7.0.0 stage 3
                requireCapabilityJson(Cap::PURCHASE_ORDERS_TAX, $conn);
                $ok($taxView());
        }
        echo json_encode(['success' => false, 'error' => 'Unknown view']);
        exit;
    }

    csrfRequireWriteMethod();
    $in = $_POST;
    if (empty($in) && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'save_general':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_GENERAL, $conn);
            $ok(['settings' => PurchaseOrdersService::saveSettings($conn, $in)]);

        case 'save_numbering':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $parts = is_string($in['parts'] ?? null) ? json_decode($in['parts'], true) : ($in['parts'] ?? null);
            $reset = ($in['reset'] ?? 'yearly') === 'never' ? 'never' : 'yearly';
            try {
                $clean = NumberingEngine::validate($conn, $pf, $parts, $reset);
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
                'po_number_enabled'   => '1',
                'po_number_format'    => json_encode($clean),
                'po_number_separator' => $sep,
                'po_number_scope'     => $scopeStored,
                'po_number_reset'     => $reset,
                'po_number_year'      => ($in['year'] ?? 'issued') === 'start' ? 'start' : 'issued',
            ]);
            $ok($numberingView());

        // Lists and their values: the same actions, checks and words as Projects' numbering.
        case 'list_save':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'Give the list a name of up to 60 characters.');
            $id = (int)($in['id'] ?? 0);
            $dup = $conn->prepare("SELECT id FROM purchase_order_number_lists WHERE name = ? AND id <> ?");
            $dup->execute([$name, $id]);
            if ($dup->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'There is already a list with that name.');
            if ($id > 0) {
                $mustExist('purchase_order_number_lists', $id, 'list');
                $conn->prepare("UPDATE purchase_order_number_lists SET name = ? WHERE id = ?")->execute([$name, $id]);
            } else {
                $pos = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_number_lists")->fetchColumn();
                $conn->prepare("INSERT INTO purchase_order_number_lists (name, display_order) VALUES (?, ?)")->execute([$name, $pos]);
            }
            $ok($numberingView());
        case 'list_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $listId = (int)($in['id'] ?? 0);
            if (in_array($listId, NumberingEngine::formatLists(NumberingEngine::config($conn, $pf, true)['parts']), true)) {
                throw new ServiceError('conflict', 'in_use', 'This list is part of the number. Take it out of the format first.');
            }
            $used = $conn->prepare("SELECT COUNT(*) FROM purchase_order_number_values WHERE list_id = ?");
            $used->execute([$listId]);
            if ((int)$used->fetchColumn() > 0) throw new ServiceError('conflict', 'in_use', 'Purchase orders use values from this list, so it cannot be deleted.');
            $conn->prepare("DELETE FROM purchase_order_number_lists WHERE id = ?")->execute([$listId]);
            $ok($numberingView());
        case 'value_save':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $listId = (int)($in['list_id'] ?? 0);
            $mustExist('purchase_order_number_lists', $listId, 'list');
            $code = trim((string)($in['code'] ?? ''));
            // The code goes into the number: letters and digits, with dots, hyphens and underscores.
            if ($code === '' || mb_strlen($code) > 20 || !preg_match('/^[\p{L}\p{N}._-]+$/u', $code)) {
                throw new ServiceError('validation', 'invalid_field', 'A code is 1 to 20 letters or numbers (dots, hyphens and underscores allowed) - it goes into the number.');
            }
            $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 100) ?: null;
            $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
            $id = (int)($in['id'] ?? 0);
            $dup = $conn->prepare("SELECT id FROM purchase_order_number_list_values WHERE list_id = ? AND code = ? AND id <> ?");
            $dup->execute([$listId, $code, $id]);
            if ($dup->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'This list already has that code.');
            if ($id > 0) {
                // A code in use stays as it is: the numbers already issued quote it.
                $cur = $conn->prepare("SELECT v.code, (SELECT COUNT(*) FROM purchase_order_number_values pv WHERE pv.value_id = v.id) AS used
                                         FROM purchase_order_number_list_values v WHERE v.id = ? AND v.list_id = ?");
                $cur->execute([$id, $listId]);
                $row = $cur->fetch(PDO::FETCH_ASSOC);
                if (!$row) throw new ServiceError('validation', 'invalid_field', 'That value no longer exists.');
                if ((int)$row['used'] > 0 && $row['code'] !== $code) {
                    throw new ServiceError('conflict', 'in_use', 'Purchase orders use this value, so its code cannot change. Switch it off and add a new one.');
                }
                $conn->prepare("UPDATE purchase_order_number_list_values SET code = ?, label = ?, is_active = ? WHERE id = ?")->execute([$code, $label, $active, $id]);
            } else {
                $pos = $conn->prepare("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_number_list_values WHERE list_id = ?");
                $pos->execute([$listId]);
                $conn->prepare("INSERT INTO purchase_order_number_list_values (list_id, code, label, display_order, is_active) VALUES (?, ?, ?, ?, ?)")
                     ->execute([$listId, $code, $label, (int)$pos->fetchColumn(), $active]);
            }
            $ok($numberingView());
        case 'value_delete':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $valueId = (int)($in['id'] ?? 0);
            $used = $conn->prepare("SELECT COUNT(*) FROM purchase_order_number_values WHERE value_id = ?");
            $used->execute([$valueId]);
            // In use on a PO: never deleted - the numbers quote it. Switch it off instead.
            if ((int)$used->fetchColumn() > 0) throw new ServiceError('conflict', 'in_use', 'Purchase orders use this value, so it cannot be deleted. Switch it off instead.');
            $conn->prepare("DELETE FROM purchase_order_number_list_values WHERE id = ?")->execute([$valueId]);
            $ok($numberingView());

        case 'save_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::saveStatus($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok(['statuses' => PurchaseOrdersService::statuses($conn)]);
        case 'delete_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::deleteStatus($conn, (int)($in['id'] ?? 0));
            $ok(['statuses' => PurchaseOrdersService::statuses($conn)]);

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
