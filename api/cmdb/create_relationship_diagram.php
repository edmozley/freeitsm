<?php
/**
 * API: a CI's relationship diagram, saved as a Network Mapper diagram (GH #639).
 *
 * The companion of create_impact_diagram.php, which stays as it is: that one draws what
 * breaks; this one draws what is connected - every relationship type both ways, parent and
 * children, and CI-to-CI property links, 1-3 hops out - with each relationship's arrow in
 * its own direction. The walk is includes/cmdb_relationship_graph.php; the diagram goes
 * through NetworkMapperService so every write rule still applies.
 *
 * The description records the starting CI, the depth, what was included and the date, so
 * the scope is clear when the diagram is shared or opened again (@srinivasansanthosh).
 *
 * POST { object_id, depth (1-3, default 2), type_ids (array, or null = every type),
 *        parent (bool, default true), properties (bool, default true) }
 *   -> { success, diagram_id, node_count, truncated }
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/i18n.php';   // t(): the diagram's title and description are written in the analyst's language
require_once '../../includes/cmdb_relationship_graph.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/network_mapper.php';

csrfRequireWriteMethod();
header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// BOTH modules, as the Impact Diagram: reading the CMDB, writing a diagram.
requireModuleAccessJson('cmdb');
requireModuleAccessJson('network-mapper');
requireModuleWriteJson('network-mapper');

const REL_DIAGRAM_ORIGIN_X = 800;
const REL_DIAGRAM_ORIGIN_Y = 560;
const REL_DIAGRAM_RING_GAP = 240;

try {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $objectId = isset($in['object_id']) ? (int)$in['object_id'] : 0;
    if ($objectId <= 0) throw new Exception('object_id is required');
    $depth = isset($in['depth']) ? max(1, min(3, (int)$in['depth'])) : 2;
    $typeIds = (isset($in['type_ids']) && is_array($in['type_ids'])) ? array_map('intval', $in['type_ids']) : null;
    $withParent = !array_key_exists('parent', $in) || !empty($in['parent']);
    $withProps = !array_key_exists('properties', $in) || !empty($in['properties']);

    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    if (!analystCanAccessCmdbObject($conn, $analystId, $objectId)) {
        echo json_encode(['success' => false, 'error' => 'Object not found']);
        exit;
    }

    $g = cmdbRelationshipGraph($conn, $objectId, cmdbImpactTenantScope($conn, $objectId), $depth, $typeIds, $withParent, $withProps);
    if (!$g['nodes']) throw new Exception('Object not found');
    if (count($g['nodes']) < 2) {
        echo json_encode(['success' => false, 'error' => 'empty_relationships']);
        exit;
    }
    $root = $g['nodes'][$objectId];

    // Rings by hop, the starting CI in the middle - the same geometry as the Impact Diagram.
    $nodes = [];
    $byDepth = [];
    foreach ($g['nodes'] as $n) $byDepth[$n['depth']][] = $n;
    foreach ($byDepth as $d => $ring) {
        $count = count($ring);
        $radius = REL_DIAGRAM_RING_GAP * $d;
        $offset = ($d % 2 === 0) ? (M_PI / max(1, $count)) : 0;
        foreach (array_values($ring) as $i => $n) {
            $angle = $offset + (2 * M_PI * $i / max(1, $count)) - (M_PI / 2);
            $nodes[] = [
                'cmdb_object_id' => (int)$n['id'],
                'x'    => (int)round(REL_DIAGRAM_ORIGIN_X + $radius * cos($angle)),
                'y'    => (int)round(REL_DIAGRAM_ORIGIN_Y + $radius * sin($angle)),
                'size' => $d === 0 ? 'large' : 'medium',
                'ref'  => 'o' . (int)$n['id'],
            ];
        }
    }

    // Each relationship in its own direction, labelled with its verb; parent and property links dashed.
    $connectors = [];
    foreach ($g['edges'] as $e) {
        $connectors[] = [
            'from_ref'             => 'o' . $e['from'],
            'to_ref'               => 'o' . $e['to'],
            'cmdb_relationship_id' => $e['rel_id'],
            'label'                => $e['kind'] === 'parent' ? t('cmdb.relationship_diagram.contains') : ($e['label'] ?: null),
            'line_style'           => $e['kind'] === 'relationship' ? 'solid' : 'dashed',
        ];
    }

    $included = [t($typeIds === null ? 'cmdb.relationship_diagram.desc_all_types' : 'cmdb.relationship_diagram.desc_some_types', ['n' => (string)count($typeIds ?? [])])];
    $included[] = t($withParent ? 'cmdb.relationship_diagram.desc_parent_yes' : 'cmdb.relationship_diagram.desc_parent_no');
    $included[] = t($withProps ? 'cmdb.relationship_diagram.desc_props_yes' : 'cmdb.relationship_diagram.desc_props_no');
    $description = t('cmdb.relationship_diagram.desc', [
        'name'  => $root['name'],
        'depth' => (string)$depth,
        'count' => (string)(count($g['nodes']) - 1),
        'date'  => gmdate('Y-m-d H:i') . ' UTC',
        'what'  => implode('; ', $included),
    ]) . ($g['truncated'] ? ' ' . t('cmdb.relationship_diagram.desc_truncated', ['max' => (string)RELGRAPH_MAX_NODES]) : '');

    $diagramId = NetworkMapperService::createDiagram($conn, ActorContext::fromSession($conn), [
        'title'       => t('cmdb.relationship_diagram.title', ['name' => $root['name']]) . ($g['truncated'] ? ' ' . t('cmdb.relationship_diagram.partial') : ''),
        'description' => $description,
        'nodes'       => $nodes,
        'connectors'  => $connectors,
    ]);

    echo json_encode(['success' => true, 'diagram_id' => (int)$diagramId, 'node_count' => count($nodes), 'truncated' => $g['truncated']]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
