<?php
/**
 * FreeITSM REST API v1 - purchase orders resource (7.0.0, discussion #559).
 *
 * Every read AND write goes through PurchaseOrdersService (includes/services/purchase_orders.php),
 * the code behind the Purchase orders screens, the hover preview and the AI tools - so the API
 * sees exactly the POs its key's analyst would, gets the same validation, numbering and history
 * rows, and can never be more generous than the screens.
 *
 * COMPANY SCOPE: the service narrows to the key's own company list (ActorContext::companyScope ->
 * readerCompanySql()), never widens past its analyst's. A PO outside it is a 404, never a 403, so
 * ids cannot be probed. A new PO lands in `company_id` (checked by the service) or the analyst's
 * active company.
 *
 * PERMISSIONS: the key needs purchase_orders read / create / update / delete, AND - as on the
 * screens - its analyst needs Register and edit purchase orders (create, update) or Delete
 * purchase orders (delete). A key can never do more than the person it acts for.
 *
 * Documents are LISTED (name, size, version, SHA-256, which is the original) but not served:
 * downloading goes through the PO's page, where Files records who opened what.
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/purchase_orders.php';
require_once dirname(__DIR__, 3) . '/includes/rbac.php';   // analystHasCapability()

/** The most matches one list call looks through (the service's own ceiling). */
const API_PO_LIST_MAX = 500;

/** 503 until Database Verification has added the tables. */
function apiPurchaseOrdersReady(PDO $conn): void {
    if (!PurchaseOrdersService::ready($conn)) {
        apiError(503, 'not_ready', 'Purchase orders are not set up on this install yet: an administrator needs to run System > Database Verification.');
    }
}

/** 403 unless the key's analyst holds this Purchase orders permission (as the screens require). */
function apiPurchaseOrdersNeed(PDO $conn, array $apiKey, Cap $cap, string $what): void {
    if (!analystHasCapability($conn, (int)$apiKey['analyst_id'], $cap)) {
        apiError(403, 'forbidden', "The key's analyst does not have the '{$what}' permission in Purchase orders.");
    }
}

/**
 * One PO as the API returns it - a public contract, so the names are spelled out here rather
 * than passed through from the service.
 *
 * @param array $p  a row from PurchaseOrdersService::list() / get()
 */
function apiSerializePurchaseOrder(array $p, bool $full = false): array {
    $rel = function ($id, $name) { return $id === null ? null : ['id' => (int)$id, 'name' => $name]; };
    $out = [
        'id'              => $p['id'],
        'number'          => $p['has_number'] ? $p['number'] : null,
        'direction'       => $p['direction'],
        'party_type'      => $p['party_type'],
        'party'           => $p['party'],
        'supplier'        => $rel($p['supplier_id'], $p['party_type'] === 'supplier' ? $p['party'] : null),
        'customer_company_id' => $p['customer_tenant_id'],
        'customer_user_id'    => $p['customer_user_id'],
        'party_name'      => $p['party_name'],
        'supplier_customer_number' => $p['supplier_customer_number'] ?? null,   // #601: from the supplier, read-only here
        'their_reference' => $p['their_reference'],
        'po_date'         => $p['po_date'],
        'title'           => $p['title'],
        'notes'           => $p['notes'],
        'currency'        => $p['currency'],
        'total'           => $p['total'],
        'status'          => $p['status_id'] === null ? null : ['id' => $p['status_id'], 'name' => $p['status'], 'stage' => $p['stage']],
        'waiting_working_days' => $p['waiting_days'],
        'overdue'         => $p['overdue'],
        'cost_centre'     => $rel($p['cost_centre_id'], $p['cost_centre']),
        'contract'        => $rel($p['contract_id'], $p['contract']),
        'company_id'      => $p['tenant_id'],
        'registered_by'   => $p['registered_by'],
        // 7.0.0 stage 2
        'requested_by'    => $rel($p['requested_by_user_id'] ?? null, $p['requested_by'] ?? null),
        'category'        => $rel($p['category_id'] ?? null, $p['category'] ?? null),
        'expected_delivery_date' => $p['expected_delivery_date'] ?? null,
        // 7.0.0 stage 3: tax (total stays the gross), the budget, what it finally cost, when it arrived
        'tax_rate'        => $rel($p['tax_rate_id'] ?? null, $p['tax_rate'] ?? null),
        'tax_percent'     => $p['tax_percent'] ?? null,
        'total_net'       => $p['total_net'] ?? null,
        'total_tax'       => $p['total_tax'] ?? null,
        'prices_include_tax' => $p['prices_include_tax'] ?? null,
        'budget'          => $rel($p['budget_id'] ?? null, $p['budget'] ?? null),
        'actual_cost'     => $p['actual_cost'] ?? null,
        'actual_net'      => $p['actual_net'] ?? null,
        'delivered_date'  => $p['delivered_date'] ?? null,
        'created_at'      => apiIsoDate($p['created']),
        'updated_at'      => apiIsoDate($p['updated']),
    ];
    if ($full) {
        $out['lines'] = $p['lines'] ?? [];
        $out['links'] = array_map(function ($l) { return ['id' => $l['id'], 'type' => $l['type'], 'entity_id' => $l['entity_id'], 'label' => $l['label']]; }, $p['links'] ?? []);
        $out['documents'] = array_map(function ($d) {
            return ['id' => $d['id'], 'name' => $d['name'], 'size' => $d['size'], 'mime' => $d['mime'], 'version' => $d['version'],
                    'versions' => $d['versions'], 'uploaded_at' => apiIsoDate($d['uploaded']), 'uploaded_by' => $d['uploaded_by'],
                    'sha256' => $d['sha256'], 'original' => $d['original']];
        }, $p['documents'] ?? []);
        // #603 part 1 (read-only here - set on screen): the supplier's contact for this PO, and
        // the other organisations involved, which carry no money.
        $main = array_values(array_filter($p['contacts'] ?? [], function ($c) use ($p) { return $c['id'] === ($p['main_contact_id'] ?? null); }))[0] ?? null;
        $out['main_contact'] = $main ? ['id' => $main['id'], 'name' => $main['name'], 'email' => $main['email'] !== '' ? $main['email'] : null] : null;
        $out['other_organisations'] = array_map(function ($o) {
            return ['id' => $o['id'], 'role' => $o['role'], 'supplier_id' => $o['supplier_id'], 'name' => $o['name'], 'one_off' => $o['one_off'],
                    'contact' => $o['contact'] ? ['name' => $o['contact']['name'], 'email' => $o['contact']['email'] !== '' ? $o['contact']['email'] : null,
                                                  'phone' => $o['contact']['phone'] !== '' ? $o['contact']['phone'] : null] : null];
        }, $p['parties'] ?? []);
    }
    return $out;
}

/** The writable fields, as the service names them. */
function apiPurchaseOrderInput(array $body): array {
    return array_intersect_key($body, array_flip(['title', 'direction', 'party_type', 'supplier_id', 'customer_tenant_id', 'customer_user_id',
        'party_name', 'their_reference', 'po_date', 'notes', 'currency', 'total', 'status_id', 'cost_centre_id', 'contract_id', 'lines', 'company_id',
        'requested_by_user_id', 'category_id', 'expected_delivery_date',   // 7.0.0 stage 2
        'tax_rate_id', 'budget_id', 'actual_cost']));                       // 7.0.0 stage 3
}

// ---------------------------------------------------------------------------
// GET /purchase-orders
// ---------------------------------------------------------------------------
function apiPurchaseOrdersList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $f = [];
    foreach (['q', 'stage', 'direction', 'from', 'to', 'date_field'] as $k) if (isset($_GET[$k]) && $_GET[$k] !== '') $f[$k] = (string)$_GET[$k];
    foreach (['status_id', 'supplier_id', 'cost_centre_id', 'contract_id'] as $k) if (isset($_GET[$k]) && $_GET[$k] !== '') $f[$k] = (int)$_GET[$k];
    // #637: which date from / to filter on (the screen's date picker); an unknown one is refused, not guessed.
    if (isset($f['date_field']) && !in_array($f['date_field'], ['po_date', 'expected', 'delivered', 'created'], true)) apiError(400, 'invalid_parameter', "'date_field' must be po_date, expected, delivered or created.");
    if (isset($f['direction']) && !in_array($f['direction'], PurchaseOrdersService::DIRECTIONS, true)) apiError(400, 'invalid_parameter', "'direction' must be received or issued.");
    if (isset($f['stage']) && !in_array($f['stage'], PurchaseOrdersService::STAGES, true)) apiError(400, 'invalid_parameter', "'stage' must be one of: " . implode(', ', PurchaseOrdersService::STAGES) . '.');
    if (isset($_GET['overdue'])) {
        if (!in_array($_GET['overdue'], ['true', 'false'], true)) apiError(400, 'invalid_parameter', "'overdue' must be true or false.");
        if ($_GET['overdue'] === 'true') $f['overdue'] = 1;
    }
    // "Overdue" is worked out in PHP (working days), so the page is cut from the filtered list.
    $ctx = ActorContext::fromApiKey($apiKey);
    $result = PurchaseOrdersService::listWithMeta($conn, $ctx, $f + ['limit' => API_PO_LIST_MAX]);
    $all = $result['rows'];
    [$page, $perPage, $offset] = apiPagination();
    $total = count($all);
    $capped = $result['capped'] || ($result['has_more'] ?? false);
    if ($total === API_PO_LIST_MAX && !$capped && $result['has_more'] === null) {
        // Only an unprobed SQL window needs another query. The filtered path
        // already knew whether its complete result had another row.
        $extra = PurchaseOrdersService::listWithMeta($conn, $ctx, $f + ['limit' => 1, 'offset' => API_PO_LIST_MAX]);
        $capped = $capped || $extra['capped'] || ($extra['has_more'] ?? false) || count($extra['rows']) > 0;
    }
    apiRespond(array_map('apiSerializePurchaseOrder', array_slice($all, $offset, $perPage)), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
        'capped' => $capped,
    ]);
}

// ---------------------------------------------------------------------------
// GET /purchase-orders/{id}
// ---------------------------------------------------------------------------
function apiPurchaseOrdersGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    try {
        apiRespond(apiSerializePurchaseOrder(PurchaseOrdersService::get($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /purchase-orders
// ---------------------------------------------------------------------------
function apiPurchaseOrdersCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    apiPurchaseOrdersNeed($conn, $apiKey, Cap::PURCHASE_ORDERS_REGISTER, 'Register and edit purchase orders');
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        $id = PurchaseOrdersService::save($conn, $ctx, apiPurchaseOrderInput($body));
        apiRespond(apiSerializePurchaseOrder(PurchaseOrdersService::get($conn, $ctx, $id), true), 201);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// PATCH /purchase-orders/{id}
// ---------------------------------------------------------------------------
function apiPurchaseOrdersUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    try {
        PurchaseOrdersService::get($conn, $ctx, $id);   // 404 first, before any permission or body check
        apiPurchaseOrdersNeed($conn, $apiKey, Cap::PURCHASE_ORDERS_REGISTER, 'Register and edit purchase orders');
        if (array_key_exists('company_id', $body)) apiError(422, 'invalid_field', 'A purchase order cannot move between companies.');
        PurchaseOrdersService::save($conn, $ctx, apiPurchaseOrderInput($body), $id);
        apiRespond(apiSerializePurchaseOrder(PurchaseOrdersService::get($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// DELETE /purchase-orders/{id}
// ---------------------------------------------------------------------------
function apiPurchaseOrdersDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    try {
        PurchaseOrdersService::get($conn, $ctx, $id);
        apiPurchaseOrdersNeed($conn, $apiKey, Cap::PURCHASE_ORDERS_DELETE, 'Delete purchase orders');
        PurchaseOrdersService::delete($conn, $ctx, $id);
        apiRespond(['id' => $id, 'deleted' => true]);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// GET /purchase-orders/{id}/history
// ---------------------------------------------------------------------------
function apiPurchaseOrdersHistory(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    try {
        $rows = PurchaseOrdersService::history($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]);
        apiRespond(array_map(function ($h) {
            return ['field' => $h['field'], 'old' => $h['old'], 'new' => $h['new'], 'by' => $h['by'], 'source' => $h['source'], 'at' => apiIsoDate($h['when'])];
        }, $rows));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// GET /purchase-orders/spend?by=supplier|cost_centre|contract|month|status
// ---------------------------------------------------------------------------
function apiPurchaseOrdersSpend(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $by = (string)($_GET['by'] ?? 'supplier');
    if (!in_array($by, ['supplier', 'cost_centre', 'contract', 'month', 'status'], true)) {
        apiError(400, 'invalid_parameter', "'by' must be one of: supplier, cost_centre, contract, month, status.");
    }
    $f = [];
    foreach (['direction', 'from', 'to', 'q'] as $k) if (isset($_GET[$k]) && $_GET[$k] !== '') $f[$k] = (string)$_GET[$k];
    apiRespond(PurchaseOrdersService::spend($conn, ActorContext::fromApiKey($apiKey), $by, $f));
}

// ---------------------------------------------------------------------------
// GET /purchase-order-statuses
// ---------------------------------------------------------------------------
function apiPurchaseOrderStatusesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    apiRespond(array_map(function ($s) {
        return ['id' => (int)$s['id'], 'name' => $s['name'], 'stage' => $s['stage'], 'colour' => $s['colour'],
                'is_default' => (bool)$s['is_default'], 'is_active' => (bool)$s['is_active'],
                // #603: whose it is (null = every company's) and the companies that hide it
                'company_id' => $s['tenant_id'], 'hidden_for_company_ids' => $s['hidden_in']];
    }, PurchaseOrdersService::statuses($conn)));
}

// ===========================================================================
// 7.0.0 stage 3 (#533): budgets (read-only here - they are set on screen) and what arrived.
// ===========================================================================

/** A budget as the API returns it - a public contract. */
function apiSerializePoBudget(array $b, bool $full = false): array {
    $out = ['id' => $b['id'], 'code' => $b['code'], 'name' => $b['name'], 'budget_year' => $b['budget_year'],
            'starts_on' => $b['starts_on'], 'ends_on' => $b['ends_on'], 'currency' => $b['currency'], 'amount' => $b['amount'],
            'committed' => $b['committed'], 'spent' => $b['spent'], 'remaining' => $b['remaining'], 'over' => $b['over'],
            'cost_centre' => $b['cost_centre_id'] === null ? null : ['id' => $b['cost_centre_id'], 'name' => $b['cost_centre']],
            'owner' => $b['owner'], 'is_open' => $b['is_active'], 'company_id' => $b['tenant_id'], 'po_count' => $b['po_count']];
    if ($full) $out['purchase_orders'] = array_map(function ($p) {
        return ['id' => $p['id'], 'number' => $p['number'], 'title' => $p['title'], 'status' => $p['status'], 'amount' => $p['amount'],
                'actual_cost' => $p['actual_cost'], 'counts_as' => $p['counts_as']];
    }, $b['purchase_orders'] ?? []);
    return $out;
}

// GET /purchase-orders/budgets?year=&q=
function apiPurchaseOrderBudgetsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    try {
        $f = [];
        if (isset($_GET['year']) && $_GET['year'] !== '') { if (!ctype_digit((string)$_GET['year'])) apiError(400, 'invalid_parameter', "'year' is a budget year, e.g. 2026."); $f['year'] = (int)$_GET['year']; }
        if (isset($_GET['q'])) $f['q'] = (string)$_GET['q'];
        apiRespond(array_map('apiSerializePoBudget', PurchaseOrderBudgets::list($conn, ActorContext::fromApiKey($apiKey), $f)));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// GET /purchase-orders/budgets/{id}
function apiPurchaseOrderBudgetsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    try {
        apiRespond(apiSerializePoBudget(PurchaseOrderBudgets::get($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// POST /purchase-orders/{id}/received   { received: {line_id: quantity}, mark_delivered? }
function apiPurchaseOrdersReceived(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    try {
        PurchaseOrdersService::get($conn, $ctx, $id);   // 404 first
        if (!isset($body['received']) || !is_array($body['received'])) apiError(400, 'invalid_body', "'received' is an object of line id => quantity arrived.");
        PurchaseOrdersService::receiveLines($conn, $ctx, $id, $body['received'], !empty($body['mark_delivered']));
        apiRespond(apiSerializePurchaseOrder(PurchaseOrdersService::get($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ===========================================================================
// Approvals (7.0.0, PO stage 2). Every route goes through PurchaseOrdersService, acting as the
// key's analyst - who may send, decide, withdraw, resubmit or reopen is decided there, exactly
// as on screen. An administrator's Override is deliberately screen-only.
// ===========================================================================

/** The approval as the API returns it - a public contract. */
function apiSerializePoApproval(array $ap): array {
    $a = $ap['approval'] ?? null;
    if (!$a) return ['status' => null, 'chains' => $ap['chains'] ?? []];
    return [
        'id' => $a['id'], 'status' => $a['status'], 'chain' => $a['chain'], 'round' => $a['round'],
        'step' => $a['step_no'] ? ['no' => $a['step_no'], 'name' => ($a['steps'][$a['step_no'] - 1]['name'] ?? '')] : null,
        'steps' => array_map(function ($s) { return ['no' => $s['no'], 'name' => $s['name'], 'who' => $s['who'], 'state' => $s['state'], 'skip_detail' => $s['skip_detail']]; }, $a['steps']),
        'waiting_on' => $a['waiting_on_names'],
        'votes' => $a['mode'] === 'team' ? ['approvals' => $a['approvals'], 'needed' => $a['approvals_required']] : null,
        'stuck' => $a['stuck'], 'stuck_reason' => $a['stuck_reason'],
        'started_at' => apiIsoDate($a['started']), 'finished_at' => apiIsoDate($a['finished']),
        'signoffs' => array_map(function ($x) {
            return ['step_no' => (int)$x['step_no'], 'step' => $x['step_name'], 'round' => (int)$x['round'], 'decision' => $x['decision'],
                    'by' => $x['analyst_name'] ?: $x['user_name'], 'portal' => !empty($x['user_id']), 'typed_name' => $x['typed_name'],
                    'comment' => $x['comment'], 'ip_address' => $x['ip_address'], 'override' => (bool)(int)$x['is_override'], 'at' => apiIsoDate($x['decided_datetime'])];
        }, $a['signoffs']),
        'record' => !empty($ap['record']) ? ['file_id' => $ap['record']['item_id'], 'sha256' => $ap['record']['sha256'], 'pdf_file_id' => $ap['record']['pdf_item_id']] : null,
        'changed_since_approval' => array_map(function ($c) { return ['field' => $c[0], 'approved' => $c[1], 'now' => $c[2]]; }, $ap['changed'] ?? []),
        'chains' => $ap['chains'] ?? [],
    ];
}

/** Runs one approval action and answers with the approval as it now is. */
function apiPoApprovalDo(PDO $conn, array $apiKey, int $id, callable $do, int $code = 200): void {
    apiPurchaseOrdersReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        PurchaseOrdersService::get($conn, $ctx, $id);   // 404 first
        $do($ctx);
        apiRespond(apiSerializePoApproval(PurchaseOrdersService::approval($conn, $ctx, $id)), $code);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// GET /purchase-orders/{id}/approval
function apiPurchaseOrdersApprovalGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPoApprovalDo($conn, $apiKey, (int)$params[0], function () {});
}

// POST /purchase-orders/{id}/approval   { chain_id? }
function apiPurchaseOrdersApprovalSend(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiPoApprovalDo($conn, $apiKey, $id, function ($ctx) use ($conn, $id, $body) {
        PurchaseOrdersService::sendForApproval($conn, $ctx, $id, (int)($body['chain_id'] ?? 0) ?: null);
    }, 201);
}

// POST /purchase-orders/{id}/approval/decision   { decision: approved|returned|rejected, typed_name, comment }
function apiPurchaseOrdersApprovalDecide(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiPoApprovalDo($conn, $apiKey, $id, function ($ctx) use ($conn, $id, $body) {
        // The address on the sign-off is the connection's own, never a header the caller sets.
        PurchaseOrdersService::decideApproval($conn, $ctx, $id, (string)($body['decision'] ?? ''), (string)($body['typed_name'] ?? ''),
            (string)($body['comment'] ?? ''), substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45));
    });
}

// POST /purchase-orders/{id}/approval/withdraw   { reason }
function apiPurchaseOrdersApprovalWithdraw(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiPoApprovalDo($conn, $apiKey, $id, function ($ctx) use ($conn, $id, $body) {
        PurchaseOrdersService::withdrawApproval($conn, $ctx, $id, (string)($body['reason'] ?? ''));
    });
}

// POST /purchase-orders/{id}/approval/resubmit   { note? }
function apiPurchaseOrdersApprovalResubmit(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiPoApprovalDo($conn, $apiKey, $id, function ($ctx) use ($conn, $id, $body) {
        PurchaseOrdersService::resubmitApproval($conn, $ctx, $id, (string)($body['note'] ?? ''));
    });
}

// POST /purchase-orders/{id}/approval/reopen   { reason }
function apiPurchaseOrdersApprovalReopen(PDO $conn, array $apiKey, array $params, array $body): void {
    $id = (int)$params[0];
    apiPoApprovalDo($conn, $apiKey, $id, function ($ctx) use ($conn, $id, $body) {
        PurchaseOrdersService::reopenApproval($conn, $ctx, $id, (string)($body['reason'] ?? ''));
    });
}

