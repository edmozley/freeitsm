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
    }
    return $out;
}

/** The writable fields, as the service names them. */
function apiPurchaseOrderInput(array $body): array {
    return array_intersect_key($body, array_flip(['title', 'direction', 'party_type', 'supplier_id', 'customer_tenant_id', 'customer_user_id',
        'party_name', 'their_reference', 'po_date', 'notes', 'currency', 'total', 'status_id', 'cost_centre_id', 'contract_id', 'lines', 'company_id']));
}

// ---------------------------------------------------------------------------
// GET /purchase-orders
// ---------------------------------------------------------------------------
function apiPurchaseOrdersList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiPurchaseOrdersReady($conn);
    $f = [];
    foreach (['q', 'stage', 'direction', 'from', 'to'] as $k) if (isset($_GET[$k]) && $_GET[$k] !== '') $f[$k] = (string)$_GET[$k];
    foreach (['status_id', 'supplier_id', 'cost_centre_id', 'contract_id'] as $k) if (isset($_GET[$k]) && $_GET[$k] !== '') $f[$k] = (int)$_GET[$k];
    if (isset($f['direction']) && !in_array($f['direction'], PurchaseOrdersService::DIRECTIONS, true)) apiError(400, 'invalid_parameter', "'direction' must be received or issued.");
    if (isset($f['stage']) && !in_array($f['stage'], PurchaseOrdersService::STAGES, true)) apiError(400, 'invalid_parameter', "'stage' must be one of: " . implode(', ', PurchaseOrdersService::STAGES) . '.');
    if (isset($_GET['overdue'])) {
        if (!in_array($_GET['overdue'], ['true', 'false'], true)) apiError(400, 'invalid_parameter', "'overdue' must be true or false.");
        if ($_GET['overdue'] === 'true') $f['overdue'] = 1;
    }
    // "Overdue" is worked out in PHP (working days), so the page is cut from the filtered list.
    $all = PurchaseOrdersService::list($conn, ActorContext::fromApiKey($apiKey), $f + ['limit' => API_PO_LIST_MAX]);
    [$page, $perPage, $offset] = apiPagination();
    $total = count($all);
    apiRespond(array_map('apiSerializePurchaseOrder', array_slice($all, $offset, $perPage)), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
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
                'is_default' => (bool)$s['is_default'], 'is_active' => (bool)$s['is_active']];
    }, PurchaseOrdersService::statuses($conn)));
}
