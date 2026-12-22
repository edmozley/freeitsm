<?php
/**
 * API: Logistics - shipments (#554, wiki Asset-Logistics-Design). Every read and write goes
 * through LogisticsService (includes/services/logistics.php), the tables' only writer.
 *
 *   GET  ?action=list&q=&state=&direction=&open=1&tile=   the active company's shipments (tile: a Dashboard tile)
 *   GET  ?action=dashboard                           the Dashboard's tile counts
 *   GET  ?action=involving&kind=asset|ticket|purchase_order|jml_case&id=N
 *                                                    the shipments a record is on (an asset's journeys; the shipments
 *                                                    LINKED to a ticket, PO or case) - every company the analyst may see
 *   GET  ?action=link_search&id=N&type=&q=           records to link a shipment to (LogisticsService::linkSearch)
 *   GET  ?action=get&id=N                            one shipment, its assets and history
 *   GET  ?action=meta                                directions, purposes, states, services, locations, may_ship
 *   GET  ?action=quick&ref=                          Quick Track
 *   GET  ?action=assets&q=&id=N                      assets to add (the company's, in no other open shipment)
 *   GET  ?action=people&q=                           people for a From / To
 *
 *   POST {action: save | state | add_assets | remove_asset | add_link | remove_link | acknowledge, ...}
 *
 * Reading needs the module. Writing needs WRITE access to it and Cap::LOGISTICS_SHIP.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/logistics.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('logistics');

try {
    $conn = connectToDatabase();
    if (!LogisticsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up Logistics.', 'code' => 'schema_not_ready']);
        exit;
    }
    $ctx = ActorContext::fromSession($conn);
    $aid = (int)$_SESSION['analyst_id'];

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $int = function (string $k) { return is_scalar($_GET[$k] ?? null) ? (int)$_GET[$k] : 0; };
        $str = function (string $k) { return is_scalar($_GET[$k] ?? null) ? trim((string)$_GET[$k]) : ''; };
        switch ($_GET['action'] ?? 'list') {
            case 'list':
                $out = ['shipments' => LogisticsService::listShipments($conn, $ctx, [
                    'q' => $str('q'), 'state' => $int('state'), 'direction' => $str('direction'), 'open' => $str('open') === '1',
                    'tile' => $str('tile'),
                ])];
                break;
            case 'dashboard':
                $out = ['tiles' => LogisticsService::dashboard($conn, $ctx)];
                break;
            case 'involving':
                // Another module's page (the asset page; a ticket, PO or case): every company the analyst may see, as there.
                $kind = $str('kind');
                $out = ['shipments' => $kind === 'asset'
                    ? LogisticsService::involving($conn, new ActorContext($aid, null, 'module'), 'asset', $int('id'), 100)['rows']
                    : LogisticsService::linkedTo($conn, $aid, $kind, $int('id'))];
                break;
            case 'link_search':
                $out = ['items' => LogisticsService::linkSearch($conn, $ctx, $int('id'), $str('type'), $str('q'))];
                break;
            case 'get':
                $out = ['shipment' => LogisticsService::getShipment($conn, $ctx, $int('id'))];
                break;
            case 'meta':
                $out = [
                    'purposes'  => LogisticsService::purposes($conn, true),
                    'states'    => LogisticsService::states($conn, true),
                    'services'  => LogisticsService::services($conn, true),
                    'locations' => recordLocationOptions($conn, LogisticsService::tenantFor($conn, $ctx)),
                    'may_ship'  => analystHasCapability($conn, $aid, Cap::LOGISTICS_SHIP),
                    // What this analyst may link a shipment to: the link types whose module they can open.
                    'link_types' => LogisticsService::linksReady($conn) ? array_values(array_filter(array_keys(LogisticsService::LINK_TYPES),
                        function ($t) use ($conn, $aid) { return analystCanAccessModule($conn, $aid, LogisticsService::LINK_TYPES[$t]['module']); })) : [],
                ];
                break;
            case 'quick':
                $out = LogisticsService::quickTrack($conn, $ctx, $str('ref'));
                break;
            case 'assets':
                // The company's assets matching the words, each saying if it is in another open shipment.
                $q = $str('q');
                $rows = [];
                if (mb_strlen($q) >= 2) {
                    $tenant = LogisticsService::tenantFor($conn, $ctx);
                    $like = likeContainsPattern($q);
                    $st = $conn->prepare("SELECT id, hostname, asset_tag, service_tag, manufacturer, model FROM assets
                                           WHERE COALESCE(tenant_id, ?) = ? AND (hostname LIKE ? OR asset_tag LIKE ? OR service_tag LIKE ?)
                                           ORDER BY hostname LIMIT 20");
                    $st->execute([getDefaultTenantId($conn), $tenant, $like, $like, $like]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $busy = LogisticsService::openShipmentFor($conn, (int)$r['id'], $int('id'));
                        $rows[] = ['id' => (int)$r['id'], 'name' => $r['hostname'] ?: ($r['asset_tag'] ?: '#' . $r['id']),
                                   'sub' => trim(implode(' - ', array_filter([$r['asset_tag'], $r['service_tag'], trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? ''))]))),
                                   'busy' => $busy ? $busy['reference'] : null];
                    }
                }
                $out = ['assets' => $rows];
                break;
            case 'people':
                require_once '../../includes/people.php';
                $q = $str('q');
                $rows = mb_strlen($q) >= 2 ? peopleListRows($conn, $aid, ['q' => $q], 15) : [];
                $out = ['people' => array_map(function ($p) { return ['id' => (int)$p['id'], 'name' => $p['name'] ?? '', 'email' => $p['email'] ?? null]; }, $rows)];
                break;
            default:
                throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        }
        echo json_encode(['success' => true] + $out);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('logistics');
    requireCapabilityJson(Cap::LOGISTICS_SHIP, $conn);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($in['id'] ?? 0);
    switch ($in['action'] ?? '') {
        case 'save':
            $out = ['id' => LogisticsService::saveShipment($conn, $ctx, (array)($in['shipment'] ?? []))];
            break;
        case 'state':
            $out = ['shipment' => LogisticsService::setState($conn, $ctx, $id, (int)($in['state_id'] ?? 0))];
            break;
        case 'add_assets':
            $out = ['added' => LogisticsService::addAssets($conn, $ctx, $id, (array)($in['asset_ids'] ?? []))];
            break;
        case 'remove_asset':
            LogisticsService::removeAsset($conn, $ctx, $id, (int)($in['asset_id'] ?? 0));
            $out = [];
            break;
        case 'add_link':
            $out = ['links' => LogisticsService::addLink($conn, $ctx, $id, (string)($in['type'] ?? ''), (string)($in['ref'] ?? ''), !empty($in['entity_id']) ? (int)$in['entity_id'] : null)];
            break;
        case 'remove_link':
            $out = ['links' => LogisticsService::removeLink($conn, $ctx, $id, (int)($in['link_id'] ?? 0))];
            break;
        case 'acknowledge':
            LogisticsService::acknowledge($conn, $ctx, $id);
            $out = [];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    if ($e->kind === 'forbidden') http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/logistics/shipments.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
