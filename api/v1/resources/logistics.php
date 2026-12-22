<?php
/**
 * FreeITSM REST API v1 - Logistics resource (#554, 22 Dec 2026).
 *
 * Every read AND write goes through LogisticsService (includes/services/logistics.php), the code
 * behind the Logistics screens, the AI tools and the workflow action - so the API gets the same
 * rules: the in-transit lock, receipt moving the assets, no cancelling after dispatch, no closing
 * before receipt, the history rows, the notifications and the workflow events.
 *
 * COMPANY SCOPE: the service reads every company the key's analyst may see, narrowed by the key's
 * own company list (LogisticsService::companyWhere, readerCompanySql - fails closed). A shipment
 * outside it is a 404, never a 403, so ids cannot be probed. A new shipment lands in `company_id`
 * (checked by the service) or the analyst's active company.
 *
 * PERMISSIONS: the key needs logistics read / create / update AND - as on the screens - its
 * analyst needs "Create and edit shipments..." (Cap::LOGISTICS_SHIP) to write. Nothing is
 * deleted in Logistics (a shipment is cancelled), so there is no delete.
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/logistics.php';
require_once dirname(__DIR__, 3) . '/includes/rbac.php';   // analystHasCapability()

/** 503 until Database Verification has added the tables. */
function apiLogisticsReady(PDO $conn): void {
    if (!LogisticsService::ready($conn)) {
        apiError(503, 'not_ready', 'Logistics is not set up on this install yet: an administrator needs to run System > Database Verification.');
    }
}

/** 403 unless the key's analyst may create and edit shipments (as the screens require). */
function apiLogisticsNeedShip(PDO $conn, array $apiKey): void {
    if (!analystHasCapability($conn, (int)$apiKey['analyst_id'], Cap::LOGISTICS_SHIP)) {
        apiError(403, 'forbidden', "The key's analyst does not have the 'Create and edit shipments' permission in Logistics.");
    }
}

/**
 * One shipment as the API returns it - a public contract, so the names are spelled out here.
 *
 * @param array $s  a row from LogisticsService::listShipments() / getShipment()
 */
function apiSerializeShipment(array $s, bool $full = false): array {
    $end = function ($e) { return ['type' => $e['type'] ?? null, 'id' => isset($e['id']) ? (int)$e['id'] : null, 'label' => $e['label'] ?? null]; };
    $out = [
        'id'              => $s['id'],
        'reference'       => $s['reference'],
        'direction'       => $s['direction'],
        'title'           => $s['title'],
        'purpose'         => $s['purpose_id'] === null ? null : ['id' => $s['purpose_id'], 'name' => $s['purpose_name'], 'needs_acknowledgement' => (bool)$s['needs_ack']],
        'state'           => $s['state_id'] === null ? null : ['id' => $s['state_id'], 'name' => $s['state_name'], 'meaning' => $s['meaning'], 'colour' => $s['state_colour']],
        'handover'        => $s['mode'],
        'from'            => $end($s['from']),
        'to'              => $end($s['to']),
        'courier'         => $s['service_id'] === null && $s['supplier_id'] === null ? null
                             : ['service_id' => $s['service_id'], 'service' => $s['service_name'], 'supplier_id' => $s['supplier_id'], 'supplier' => $s['supplier_name']],
        'tracking_ref'    => $s['tracking_ref'],
        'tracking_url'    => $s['tracking_url'],
        'dispatched_date' => $s['dispatched_date'],
        'expected_date'   => $s['expected_date'],
        'delivered_date'  => $s['delivered_date'],
        'received_date'   => $s['received_date'],
        'acknowledged_at' => apiIsoDate($s['acknowledged_datetime']),
        'notes'           => $s['notes'],
        'asset_count'     => $s['asset_count'],
        'company_id'      => $s['tenant_id'],
        'created_by'      => $s['created_by'],
        'created_at'      => apiIsoDate($s['created_datetime']),
        'updated_at'      => apiIsoDate($s['updated_datetime']),
        'closed_at'       => apiIsoDate($s['closed_datetime']),
    ];
    if ($full) {
        $out['assets'] = array_map(function ($a) {
            return ['id' => (int)$a['id'], 'name' => $a['name'], 'asset_tag' => $a['asset_tag'], 'service_tag' => $a['service_tag'],
                    'model' => $a['model'] !== '' ? $a['model'] : null, 'location' => $a['location'], 'status' => $a['status']];
        }, $s['assets'] ?? []);
        $out['links'] = array_map(function ($l) {
            return ['id' => (int)$l['id'], 'type' => $l['type'], 'entity_id' => (int)$l['entity_id'], 'label' => $l['label']];
        }, $s['links'] ?? []);
        $out['history'] = array_map(function ($h) {
            return ['field' => $h['field_name'], 'old_value' => $h['old_value'], 'new_value' => $h['new_value'],
                    'by' => $h['analyst_name'], 'at' => apiIsoDate($h['created_datetime'])];
        }, $s['history'] ?? []);
    }
    return $out;
}

/** The writable fields, as the service names them. */
function apiShipmentInput(array $body): array {
    return array_intersect_key($body, array_flip(['direction', 'purpose_id', 'mode', 'title',
        'from_type', 'from_location_id', 'from_user_id', 'from_address', 'to_type', 'to_location_id', 'to_user_id', 'to_address',
        'service_id', 'tracking_ref', 'dispatched_date', 'expected_date', 'delivered_date', 'received_date', 'notes', 'company_id']));
}

/**
 * The shipment's current values in the shape saveShipment() takes. TRAP: saveShipment() saves the
 * WHOLE form (as the screen sends it) - a PATCH that passed only the fields it names would wipe
 * the rest (the tracking reference, the To end...). PATCH sends this, with the body laid over it.
 */
function apiShipmentCurrentInput(array $s): array {
    $in = ['direction' => $s['direction'], 'purpose_id' => $s['purpose_id'], 'mode' => $s['mode'], 'title' => $s['title'],
           'service_id' => $s['service_id'], 'tracking_ref' => $s['tracking_ref'], 'notes' => $s['notes'],
           'dispatched_date' => $s['dispatched_date'], 'expected_date' => $s['expected_date'],
           'delivered_date' => $s['delivered_date'], 'received_date' => $s['received_date']];
    foreach (['from', 'to'] as $side) {
        $e = $s[$side] ?? [];
        $in[$side . '_type'] = $e['type'] ?? null;
        $in[$side . '_location_id'] = ($e['type'] ?? '') === 'location' ? $e['id'] : null;
        $in[$side . '_user_id'] = ($e['type'] ?? '') === 'person' ? $e['id'] : null;
        $in[$side . '_address'] = ($e['type'] ?? '') === 'address' ? $e['label'] : null;
    }
    return $in;
}

/** The shipment, after a 404 check that comes before any permission or body check. */
function apiLogisticsLoad(PDO $conn, ActorContext $ctx, int $id): array {
    try {
        return LogisticsService::getShipment($conn, $ctx, $id);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    return [];
}

// ---------------------------------------------------------------------------
// GET /shipments
// ---------------------------------------------------------------------------
function apiShipmentsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $f = [];
    if (isset($_GET['q']) && $_GET['q'] !== '') $f['q'] = mb_substr((string)$_GET['q'], 0, 200);
    if (isset($_GET['state_id']) && $_GET['state_id'] !== '') $f['state'] = (int)$_GET['state_id'];
    if (isset($_GET['direction']) && $_GET['direction'] !== '') {
        if (!in_array($_GET['direction'], LogisticsService::DIRECTIONS, true)) apiError(400, 'invalid_parameter', "'direction' must be in, out or transfer.");
        $f['direction'] = (string)$_GET['direction'];
    }
    if (isset($_GET['filter']) && $_GET['filter'] !== '') {
        if (!in_array($_GET['filter'], LogisticsService::TILES, true)) apiError(400, 'invalid_parameter', "'filter' must be one of: " . implode(', ', LogisticsService::TILES) . '.');
        $f['tile'] = (string)$_GET['filter'];
    }
    $all = LogisticsService::listShipments($conn, ActorContext::fromApiKey($apiKey), $f);
    [$page, $perPage, $offset] = apiPagination();
    $total = count($all);
    apiRespond(array_map('apiSerializeShipment', array_slice($all, $offset, $perPage)), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
    ]);
}

// ---------------------------------------------------------------------------
// GET /shipments/track?ref=
// ---------------------------------------------------------------------------
function apiShipmentsTrack(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ref = trim((string)($_GET['ref'] ?? ''));
    if ($ref === '') apiError(400, 'invalid_parameter', "'ref' (the courier's tracking reference) is required.");
    $r = LogisticsService::quickTrack($conn, ActorContext::fromApiKey($apiKey), mb_substr($ref, 0, 100));
    apiRespond(['shipments' => array_map('apiSerializeShipment', $r['shipments']),
                'tracking_pages' => array_map(function ($l) { return ['service_id' => (int)$l['service_id'], 'service' => $l['label'], 'url' => $l['url']]; }, $r['links'])]);
}

// ---------------------------------------------------------------------------
// GET /shipments/{id}
// ---------------------------------------------------------------------------
function apiShipmentsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    apiRespond(apiSerializeShipment(apiLogisticsLoad($conn, ActorContext::fromApiKey($apiKey), (int)$params[0]), true));
}

// ---------------------------------------------------------------------------
// POST /shipments
// ---------------------------------------------------------------------------
function apiShipmentsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    apiLogisticsNeedShip($conn, $apiKey);
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        $id = LogisticsService::saveShipment($conn, $ctx, apiShipmentInput($body));
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true), 201);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// PATCH /shipments/{id}
// ---------------------------------------------------------------------------
function apiShipmentsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    $cur = apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    if (array_key_exists('company_id', $body)) apiError(422, 'invalid_field', 'A shipment cannot move between companies.');
    try {
        // Only what the body names changes: the rest is sent as it is now (see apiShipmentCurrentInput()).
        LogisticsService::saveShipment($conn, $ctx, ['id' => $id] + apiShipmentInput($body) + apiShipmentCurrentInput($cur));
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /shipments/{id}/state   {state_id}
// ---------------------------------------------------------------------------
function apiShipmentsState(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    if (empty($body['state_id'])) apiError(422, 'missing_field', "'state_id' is required (GET /shipment-states lists them).");
    try {
        LogisticsService::setState($conn, $ctx, $id, (int)$body['state_id']);
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /shipments/{id}/assets   {asset_ids: [...]}
// DELETE /shipments/{id}/assets/{asset_id}
// ---------------------------------------------------------------------------
function apiShipmentsAddAssets(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    if (empty($body['asset_ids']) || !is_array($body['asset_ids'])) apiError(422, 'missing_field', "'asset_ids' must be a list of asset ids.");
    try {
        LogisticsService::addAssets($conn, $ctx, $id, array_map('intval', $body['asset_ids']));
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

function apiShipmentsRemoveAsset(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    try {
        LogisticsService::removeAsset($conn, $ctx, $id, (int)$params[1]);
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /shipments/{id}/acknowledge
// ---------------------------------------------------------------------------
function apiShipmentsAcknowledge(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    try {
        LogisticsService::acknowledge($conn, $ctx, $id);
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// POST /shipments/{id}/links   {type, entity_id | ref}
// DELETE /shipments/{id}/links/{link_id}
// ---------------------------------------------------------------------------
function apiShipmentsAddLink(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    if (!isset(LogisticsService::LINK_TYPES[$body['type'] ?? ''])) apiError(422, 'invalid_field', "'type' must be one of: " . implode(', ', array_keys(LogisticsService::LINK_TYPES)) . '.');
    try {
        LogisticsService::addLink($conn, $ctx, $id, (string)$body['type'], (string)($body['ref'] ?? ''), !empty($body['entity_id']) ? (int)$body['entity_id'] : null);
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

function apiShipmentsRemoveLink(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    $ctx = ActorContext::fromApiKey($apiKey);
    $id = (int)$params[0];
    apiLogisticsLoad($conn, $ctx, $id);
    apiLogisticsNeedShip($conn, $apiKey);
    try {
        LogisticsService::removeLink($conn, $ctx, $id, (int)$params[1]);
        apiRespond(apiSerializeShipment(LogisticsService::getShipment($conn, $ctx, $id), true));
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
}

// ---------------------------------------------------------------------------
// GET /shipment-states, /shipment-purposes, /courier-services - the lists to pick from
// ---------------------------------------------------------------------------
function apiShipmentStatesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    apiRespond(array_map(function ($s) {
        return ['id' => $s['id'], 'name' => $s['name'], 'meaning' => $s['meaning'], 'colour' => $s['colour'],
                'is_default' => (bool)$s['is_default'], 'is_active' => (bool)$s['is_active'], 'display_order' => $s['display_order']];
    }, LogisticsService::states($conn)));
}

function apiShipmentPurposesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    apiRespond(array_map(function ($p) {
        return ['id' => $p['id'], 'name' => $p['name'], 'direction' => $p['direction'], 'needs_acknowledgement' => (bool)$p['needs_ack'],
                'is_active' => (bool)$p['is_active'], 'display_order' => $p['display_order']];
    }, LogisticsService::purposes($conn)));
}

function apiCourierServicesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiLogisticsReady($conn);
    apiRespond(array_map(function ($s) {
        return ['id' => $s['id'], 'name' => $s['name'], 'supplier_id' => $s['supplier_id'], 'supplier' => $s['supplier_name'],
                'tracking_url' => $s['tracking_url'], 'is_default' => (bool)$s['is_default'], 'is_active' => (bool)$s['is_active']];
    }, LogisticsService::services($conn)));
}
