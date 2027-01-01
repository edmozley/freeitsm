<?php
/**
 * FreeITSM REST API v1 — network-mapper resource (diagrams, nodes, connectors,
 * versions, suggestions).
 *
 * Built for programmatic diagram maintenance — the target consumer is a
 * discovery tool or AI agent keeping network documentation alive, so the
 * surface is deliberately richer than the module's internal endpoints:
 *
 *   - reads are fully hydrated for machine understanding: every node carries
 *     its CMDB object's name/class/effective icon/planned flag (and, with
 *     ?include_properties=true, the object's full typed property values);
 *     connectors carry both endpoints' object ids/names and the CMDB
 *     relationship verb they represent; a computed layout block gives the
 *     canvas bounding box and the pixel size of each node size class;
 *   - writes come in BOTH granularities: incremental node/connector
 *     operations with STABLE ids (the UI editor can only full-replace, which
 *     regenerates every id on save), and a full-replace mode on PATCH for
 *     wholesale redraws;
 *   - connectors can be addressed by *object* ids, not just node ids, and
 *     `cmdb_relationship_id: "auto"` binds the connector to the existing
 *     CMDB relationship between the two objects — an agent thinks in CIs,
 *     the API translates;
 *   - GET .../suggestions is the "what's missing" tool: CMDB neighbours
 *     (relationships in both directions + object_ref property links) of
 *     on-diagram objects that aren't drawn yet.
 *
 * Versioning parity with the module: a linear chain via parent_diagram_id;
 * the LEAF (no children) is the only editable version, ancestors are frozen
 * history (writes to them are a 409). POST .../versions clones the leaf
 * forward exactly like the editor's "New version". DELETE is leaf-only
 * (deleting the leaf resurfaces its parent as current) or ?chain=true for
 * the whole chain — stricter than the UI, which lets a mid-chain delete
 * corrupt the version chain.
 *
 * Deliberate improvements over the internal endpoints, documented:
 *   - unknown cmdb_object_id / relationship ids / sizes / line styles /
 *     icon keys are a 422 (save_diagram.php silently SKIPS bad nodes and
 *     connectors — machines deserve the error);
 *   - adding an object already on the diagram is a 409 unless
 *     allow_duplicate=true (the editor allows silent duplicates).
 *
 * MULTI-TENANCY: the network tables themselves are install-wide (no tenant_id)
 * — but the CMDB objects they reference are NOT, as of the CMDB slice. So a key
 * may only place a CI it can reach onto a diagram (apiNmValidateObjectExists),
 * mirroring NetworkMapperService. Node/connector READS deliberately do not
 * filter by the CI's company, matching api/network-mapper/get_diagram.php:
 * diagrams have no company of their own, so filtering would make CIs silently
 * vanish from existing diagrams. Both routes onto a canvas are scoped, so the
 * residual is historical data only. Giving diagrams a company is the first job
 * of Network Mapper's own multi-tenancy slice.
 * No audit trail exists for diagrams and none was invented.
 *
 * Depends on cmdb.php (apiCmdbClassDefs) — index.php requires it earlier.
 */

const API_NM_NODE_SIZES_PX = ['small' => 40, 'medium' => 56, 'large' => 80, 'marker' => 16];   // discussion #503: marker
const API_NM_LINE_STYLES   = ['solid', 'dashed', 'dotted'];

// Diagram-level WRITES (create/save/delete/version) are delegated to
// NetworkMapperService. The incremental node/connector endpoints below are
// API-only and keep their own handlers here; the read handlers + serializers do too.
require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/network_mapper.php';

// ---------------------------------------------------------------------------
// Loaders + guards
// ---------------------------------------------------------------------------

/**
 * The SELECT for diagrams, with the author's name and counts of child versions, nodes
 * and connectors - child_count 0 marks the current version.
 */
function apiNmDiagramSelect(): string {
    return "SELECT d.*, a.full_name AS author_name,
                   (SELECT COUNT(*) FROM network_diagrams c WHERE c.parent_diagram_id = d.id) AS child_count,
                   (SELECT COUNT(*) FROM network_diagram_nodes n WHERE n.diagram_id = d.id) AS node_count,
                   (SELECT COUNT(*) FROM network_diagram_connectors k WHERE k.diagram_id = d.id) AS connector_count
            FROM network_diagrams d
            LEFT JOIN analysts a ON a.id = d.created_by_analyst_id";
}

/**
 * Discussion #503: refuse a write from a key whose analyst has Network Mapper at Read only.
 * The node and connector routes below write with their own SQL, not through
 * NetworkMapperService (whose assertCanWrite() covers the diagram routes), so they ask here.
 *
 * TRAP: every write route in this file must reach either this or the service - a new one that
 * does neither lets a Read only analyst's API key change diagrams.
 */
function apiNmRequireWrite(PDO $conn, array $apiKey): void {
    if (function_exists('analystModuleLevel') && analystModuleLevel($conn, (int)($apiKey['analyst_id'] ?? 0), 'network-mapper') === 'read') {
        apiError(403, 'read_only', 'This key\'s analyst has read-only access to Network Mapper.');
    }
}

/**
 * Loads one diagram row (apiNmDiagramSelect), or answers 404 and stops.
 *
 * @param int $diagramId  the network_diagrams id (any version)
 */
function apiNmLoadDiagram(PDO $conn, int $diagramId): array {
    $stmt = $conn->prepare(apiNmDiagramSelect() . " WHERE d.id = ?");
    $stmt->execute([$diagramId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        apiError(404, 'not_found', 'Diagram not found.');
    }
    return $row;
}

/**
 * Writes are leaf-only — a version with children is frozen history.
 *
 * @param array $diagram  the diagram row as apiNmLoadDiagram() loads it (needs child_count)
 */
function apiNmRequireLeaf(array $diagram): void {
    if ((int)$diagram['child_count'] > 0) {
        apiError(409, 'conflict', 'This is a historical version (read-only). Edit the current version — find it via GET /network-diagrams/{id}/versions.');
    }
}

/**
 * Loads one node row that belongs to the given diagram, or answers 404 and stops.
 *
 * @param int $diagramId  the network_diagrams id the node must belong to
 * @param int $nodeId  the network_diagram_nodes id
 */
function apiNmLoadNode(PDO $conn, int $diagramId, int $nodeId): array {
    $stmt = $conn->prepare("SELECT * FROM network_diagram_nodes WHERE id = ? AND diagram_id = ?");
    $stmt->execute([$nodeId, $diagramId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        apiError(404, 'not_found', 'Node not found on this diagram.');
    }
    return $row;
}

/**
 * Loads one connector row that belongs to the given diagram, or answers 404 and stops.
 *
 * @param int $diagramId  the network_diagrams id the connector must belong to
 * @param int $connectorId  the network_diagram_connectors id
 */
function apiNmLoadConnector(PDO $conn, int $diagramId, int $connectorId): array {
    $stmt = $conn->prepare("SELECT * FROM network_diagram_connectors WHERE id = ? AND diagram_id = ?");
    $stmt->execute([$connectorId, $diagramId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        apiError(404, 'not_found', 'Connector not found on this diagram.');
    }
    return $row;
}

/**
 * The whole version chain containing $diagramId: root first. Caps mirror the UI (200 up / 500 total).
 *
 * @param int $diagramId  any network_diagrams id in the chain
 */
function apiNmChainIds(PDO $conn, int $diagramId): array {
    $rootId = $diagramId;
    for ($i = 0; $i < 200; $i++) {
        $stmt = $conn->prepare("SELECT parent_diagram_id FROM network_diagrams WHERE id = ?");
        $stmt->execute([$rootId]);
        $parent = $stmt->fetchColumn();
        if ($parent === false || $parent === null) break;
        $rootId = (int)$parent;
    }
    $ids = [];
    $queue = [$rootId];
    while ($queue && count($ids) < 500) {
        $id = array_shift($queue);
        $ids[] = $id;
        $stmt = $conn->prepare("SELECT id FROM network_diagrams WHERE parent_diagram_id = ? ORDER BY id");
        $stmt->execute([$id]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $childId) {
            $queue[] = (int)$childId;
        }
    }
    return $ids;
}

// ---------------------------------------------------------------------------
// Serializers
// ---------------------------------------------------------------------------

/**
 * Shapes a diagram row for the API - ids, title, version, is_current, author, dates and
 * counts, plus paper and header/footer branding when $full.
 *
 * @param array $r  the diagram row as apiNmDiagramSelect() loads it, with author name and counts
 * @param bool $full  true to add the paper and branding blocks (single-diagram responses); false for lists
 */
function apiSerializeNmDiagram(array $r, bool $full): array {
    $out = [
        'id'                => (int)$r['id'],
        'title'             => $r['title'],
        'description'       => $r['description'],
        'version_label'     => $r['version_label'],
        'parent_diagram_id' => $r['parent_diagram_id'] === null ? null : (int)$r['parent_diagram_id'],
        'is_current'        => (int)$r['child_count'] === 0,
        'created_by'        => $r['created_by_analyst_id'] === null ? null
            : ['id' => (int)$r['created_by_analyst_id'], 'name' => $r['author_name']],
        'created_at'        => apiIsoDate($r['created_datetime']),
        'updated_at'        => apiIsoDate($r['updated_datetime']),
        'node_count'        => (int)$r['node_count'],
        'connector_count'   => (int)$r['connector_count'],
    ];
    if ($full) {
        $out['paper'] = [
            'size'        => $r['paper_size'],
            'orientation' => $r['paper_orientation'],
        ];
        // NULL slot = inherit the org-wide branding default; '' = explicit blank.
        $out['branding'] = [
            'header' => ['left' => $r['header_left'], 'center' => $r['header_center'], 'right' => $r['header_right']],
            'footer' => ['left' => $r['footer_left'], 'center' => $r['footer_center'], 'right' => $r['footer_right']],
        ];
    }
    return $out;
}

/** The SELECT for diagram nodes, joined to their CMDB object, its class and the class icon. */
function apiNmNodeSelect(): string {
    return "SELECT n.*, o.name AS object_name, o.is_planned, c.id AS class_id, c.name AS class_name,
                   i.icon_key AS class_icon
            FROM network_diagram_nodes n
            JOIN cmdb_objects o ON o.id = n.cmdb_object_id
            JOIN cmdb_classes c ON c.id = o.class_id
            LEFT JOIN cmdb_icons i ON i.id = c.icon_id";
}

/**
 * Shapes a node row for the API - position, size (and its pixel size), the icon that
 * actually renders, and its CMDB object with class.
 *
 * @param array $n  the node row as apiNmNodeSelect() loads it, with object, class and class icon
 */
function apiSerializeNmNode(array $n): array {
    return [
        'id'            => (int)$n['id'],
        'x'             => (int)$n['x'],
        'y'             => (int)$n['y'],
        'size'          => $n['size'],
        'size_px'       => API_NM_NODE_SIZES_PX[$n['size']] ?? API_NM_NODE_SIZES_PX['medium'],
        'icon'          => $n['icon_override'] ?: ($n['class_icon'] ?: 'box'), // what actually renders
        'icon_override' => $n['icon_override'],
        // GH #433: the node's own look and place. Sent back unchanged in a full-replace PATCH,
        // these keep it - leave them out and the node goes back to the plain look on page 0.
        'colour_override' => $n['colour_override'] ?? null,
        'w'             => isset($n['w']) ? (int)$n['w'] : null,
        'h'             => isset($n['h']) ? (int)$n['h'] : null,
        'style'         => apiNmJson($n['style'] ?? null),
        'page_key'      => (int)($n['page_key'] ?? 0),
        'layer_key'     => (int)($n['layer_key'] ?? 0),
        'group_key'     => $n['group_key'] ?? null,
        'article_id'    => isset($n['article_id']) ? (int)$n['article_id'] : null,
        'object'        => [
            'id'         => (int)$n['cmdb_object_id'],
            'name'       => $n['object_name'],
            'is_planned' => (bool)$n['is_planned'],
            'class'      => ['id' => (int)$n['class_id'], 'name' => $n['class_name'], 'icon' => $n['class_icon']],
        ],
    ];
}

/**
 * Connectors with endpoint objects + the CMDB relationship verb they represent.
 *
 * @param int $diagramId  the network_diagrams id
 */
function apiNmConnectorsForDiagram(PDO $conn, int $diagramId): array {
    $stmt = $conn->prepare(
        "SELECT k.*,
                fn.cmdb_object_id AS from_object_id, fo.name AS from_object_name,
                tn.cmdb_object_id AS to_object_id,   to2.name AS to_object_name,
                rt.verb AS rel_verb, rt.inverse_verb AS rel_inverse_verb
         FROM network_diagram_connectors k
         LEFT JOIN network_diagram_nodes fn ON fn.id = k.from_node_id      -- LEFT: an end can be a shape (GH #433)
         LEFT JOIN network_diagram_nodes tn ON tn.id = k.to_node_id
         LEFT JOIN cmdb_objects fo  ON fo.id  = fn.cmdb_object_id
         LEFT JOIN cmdb_objects to2 ON to2.id = tn.cmdb_object_id
         LEFT JOIN cmdb_object_relationships r ON r.id = k.cmdb_relationship_id
         LEFT JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id
         WHERE k.diagram_id = ? ORDER BY k.id"
    );
    $stmt->execute([$diagramId]);
    return array_map('apiSerializeNmConnector', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Shapes a connector row for the API - both endpoints (node and object), the CMDB
 * relationship and its verbs when bound to one, label and line style.
 *
 * @param array $k  the connector row as apiNmConnectorsForDiagram() loads it, with endpoint objects and relationship verbs
 */
function apiSerializeNmConnector(array $k): array {
    return [
        'id'           => (int)$k['id'],
        // GH #433: an end is a node (node_id, object_*) or a shape (shape_uid) - the others are null.
        'from'         => [
            'node_id'     => $k['from_node_id'] === null ? null : (int)$k['from_node_id'],
            'object_id'   => $k['from_object_id'] === null ? null : (int)$k['from_object_id'],
            'object_name' => $k['from_object_name'],
            'shape_uid'   => $k['from_shape_uid'] ?? null,
        ],
        'to'           => [
            'node_id'     => $k['to_node_id'] === null ? null : (int)$k['to_node_id'],
            'object_id'   => $k['to_object_id'] === null ? null : (int)$k['to_object_id'],
            'object_name' => $k['to_object_name'],
            'shape_uid'   => $k['to_shape_uid'] ?? null,
        ],
        'relationship' => $k['cmdb_relationship_id'] === null ? null : [
            'id'           => (int)$k['cmdb_relationship_id'],
            'verb'         => $k['rel_verb'],         // null if the relationship was deleted
            'inverse_verb' => $k['rel_inverse_verb'],
        ],
        'label'        => $k['label'],
        'line_style'   => $k['line_style'] ?: 'solid',
        'style'        => apiNmJson($k['style'] ?? null),
    ];
}

/** A stored style JSON column as an object for the API, or null. */
function apiNmJson(?string $json): ?array {
    if ($json === null || $json === '') return null;
    $v = json_decode($json, true);
    return is_array($v) ? $v : null;
}

/**
 * GH #433: everything on a diagram that is not a node or a connector - freestanding shapes,
 * the page tabs and their layers, and the Knowledge articles related to the whole diagram.
 * Each list uses the same field names a full-replace PATCH accepts, so a client that reads a
 * diagram and writes it back keeps them. Article ids only: a title is subject to Knowledge's
 * own visibility rules, which an API key is not judged against here.
 *
 * @param int $diagramId  the network_diagrams id
 */
function apiNmExtrasForDiagram(PDO $conn, int $diagramId): array {
    $q = function (string $sql) use ($conn, $diagramId): array {
        try {
            $st = $conn->prepare($sql);
            $st->execute([$diagramId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];   // an install that has not run DB Verify since GH #433
        }
    };
    $shapes = array_map(fn($s) => [
        'uid'        => $s['uid'],
        'shape_type' => $s['shape_type'],
        'x'          => (int)$s['x'], 'y' => (int)$s['y'], 'w' => (int)$s['w'], 'h' => (int)$s['h'],
        'rotation'   => (int)$s['rotation'],
        'text'       => $s['text'],
        'style'      => apiNmJson($s['style']),
        'layer'      => $s['layer'],
        'z'          => (int)$s['z'],
        'icon_id'    => $s['icon_id'] === null ? null : (int)$s['icon_id'],
        'page_key'   => (int)$s['page_key'],
        'layer_key'  => (int)$s['layer_key'],
        'group_key'  => $s['group_key'],
        'article_id' => $s['article_id'] === null ? null : (int)$s['article_id'],
    ], $q("SELECT * FROM network_diagram_shapes WHERE diagram_id = ? ORDER BY z, id"));
    $pages = array_map(fn($p) => ['page_key' => (int)$p['page_key'], 'name' => $p['name'], 'sort' => (int)$p['sort']],
        $q("SELECT page_key, name, sort FROM network_diagram_pages WHERE diagram_id = ? ORDER BY sort, page_key"));
    $layers = array_map(fn($l) => [
        'page_key' => (int)$l['page_key'], 'layer_key' => (int)$l['layer_key'], 'name' => $l['name'],
        'sort' => (int)$l['sort'], 'visible' => (bool)$l['visible'], 'locked' => (bool)$l['locked'],
        'is_background' => !empty($l['is_background']),   // discussion #434
    ], $q("SELECT * FROM network_diagram_layers WHERE diagram_id = ? ORDER BY page_key, sort, layer_key"));
    $articles = array_map(fn($a) => (int)$a['article_id'],
        $q("SELECT article_id FROM network_diagram_articles WHERE diagram_id = ? ORDER BY id"));
    return ['shapes' => $shapes, 'pages' => $pages, 'layers' => $layers, 'related_article_ids' => $articles];
}

/**
 * Load one connector by id fully hydrated (for single-op responses).
 *
 * @param int $diagramId  the network_diagrams id
 * @param int $connectorId  the network_diagram_connectors id on that diagram
 */
function apiNmConnectorHydrated(PDO $conn, int $diagramId, int $connectorId): array {
    foreach (apiNmConnectorsForDiagram($conn, $diagramId) as $c) {
        if ($c['id'] === $connectorId) return $c;
    }
    apiError(404, 'not_found', 'Connector not found on this diagram.');
}

// ---------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------

/**
 * Answers 422 and stops unless the CMDB object exists and, when a key is given, belongs
 * to a company the key can reach - the same message either way, so another company's
 * object is never revealed.
 *
 * @param int $objectId  the cmdb_objects id the caller wants on a diagram (untrusted)
 * @param ?array $apiKey  the calling API key; null skips the company check and only tests existence
 */
function apiNmValidateObjectExists(PDO $conn, int $objectId, ?array $apiKey = null): void {
    $stmt = $conn->prepare("SELECT 1 FROM cmdb_objects WHERE id = ?");
    $stmt->execute([$objectId]);
    if (!$stmt->fetchColumn()) {
        apiError(422, 'invalid_field', "Unknown cmdb_object_id: {$objectId}");
    }
    // Multi-tenancy: CIs are company-scoped, so a key may only drop one it can
    // reach onto a diagram. The UI/service path enforces this in
    // NetworkMapperService::validateObjectExists(); this is its REST twin, and
    // without it the API is a way around that guard. Same message either way, so
    // it never reveals that a CI exists in another company.
    if ($apiKey !== null && !apiKeyCanAccessTenantRow($conn, $apiKey, 'cmdb_objects', $objectId)) {
        apiError(422, 'invalid_field', "Unknown cmdb_object_id: {$objectId}");
    }
}

/**
 * Returns the node size when it is a known size class, otherwise answers 422 listing the
 * valid ones.
 *
 * @param string $size  the requested node size class - small, medium, large or marker
 */
function apiNmValidateSize(string $size): string {
    if (!isset(API_NM_NODE_SIZES_PX[$size])) {
        apiError(422, 'invalid_field', "Unknown size '{$size}'. Valid: " . implode(', ', array_keys(API_NM_NODE_SIZES_PX)) . '.');
    }
    return $size;
}

/**
 * Returns the connector line style when it is a known one, otherwise answers 422 listing
 * the valid ones.
 *
 * @param string $style  the requested connector line style - solid or dashed
 */
function apiNmValidateLineStyle(string $style): string {
    if (!in_array($style, API_NM_LINE_STYLES, true)) {
        apiError(422, 'invalid_field', "Unknown line_style '{$style}'. Valid: " . implode(', ', API_NM_LINE_STYLES) . '.');
    }
    return $style;
}

/**
 * Returns the icon key when it is in cmdb_icons, otherwise answers 422 pointing at GET /cmdb-icons.
 *
 * @param string $iconKey  the requested icon key, checked against cmdb_icons.icon_key
 */
function apiNmValidateIcon(PDO $conn, string $iconKey): string {
    $stmt = $conn->prepare("SELECT 1 FROM cmdb_icons WHERE icon_key = ?");
    $stmt->execute([$iconKey]);
    if (!$stmt->fetchColumn()) {
        apiError(422, 'invalid_field', "Unknown icon key '{$iconKey}'. See GET /cmdb-icons.");
    }
    return $iconKey;
}

/**
 * Resolve a connector endpoint to a node id on this diagram. Accepts
 * {prefix}_node_id or {prefix}_object_id (422 if the object isn't on the
 * diagram, or is on it more than once — use node ids to disambiguate).
 *
 * @param int $diagramId  the network_diagrams id the endpoint must be on
 * @param string $prefix  which end to read - 'from' or 'to' - giving {prefix}_node_id / {prefix}_object_id
 */
function apiNmResolveEndpoint(PDO $conn, int $diagramId, array $body, string $prefix): int {
    if (isset($body["{$prefix}_node_id"]) && (int)$body["{$prefix}_node_id"] > 0) {
        $nodeId = (int)$body["{$prefix}_node_id"];
        apiNmLoadNode($conn, $diagramId, $nodeId); // 404->422 shape: node must be on this diagram
        return $nodeId;
    }
    if (isset($body["{$prefix}_object_id"]) && (int)$body["{$prefix}_object_id"] > 0) {
        $objectId = (int)$body["{$prefix}_object_id"];
        $stmt = $conn->prepare("SELECT id FROM network_diagram_nodes WHERE diagram_id = ? AND cmdb_object_id = ?");
        $stmt->execute([$diagramId, $objectId]);
        $nodeIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($nodeIds) === 0) {
            apiError(422, 'invalid_field', "Object {$objectId} is not on this diagram — add it first (POST .../nodes).");
        }
        if (count($nodeIds) > 1) {
            apiError(422, 'invalid_field', "Object {$objectId} appears " . count($nodeIds) . " times on this diagram — use '{$prefix}_node_id' to say which node.");
        }
        return (int)$nodeIds[0];
    }
    apiError(422, 'missing_field', "Connector needs '{$prefix}_node_id' or '{$prefix}_object_id'.");
}

/**
 * GH #433: a connector end given as a shape - {prefix}_shape_uid - which must be a shape on
 * this diagram. Returns the uid, or null when the caller did not name a shape for this end.
 *
 * @param int $diagramId  the network_diagrams id the shape must be on
 * @param string $prefix  'from' or 'to'
 */
function apiNmResolveShapeEnd(PDO $conn, int $diagramId, array $body, string $prefix): ?string {
    $uid = isset($body["{$prefix}_shape_uid"]) ? trim((string)$body["{$prefix}_shape_uid"]) : '';
    if ($uid === '') return null;
    $st = $conn->prepare("SELECT 1 FROM network_diagram_shapes WHERE diagram_id = ? AND uid = ?");
    $st->execute([$diagramId, $uid]);
    if (!$st->fetchColumn()) {
        apiError(422, 'invalid_field', "'{$prefix}_shape_uid' \"{$uid}\" is not a shape on this diagram.");
    }
    return $uid;
}

/**
 * Resolve cmdb_relationship_id input: null clears, an int is validated,
 * 'auto' finds the existing CMDB relationship between the two objects
 * (either direction; null if none).
 *
 * @param mixed $raw  the caller's cmdb_relationship_id: null or '' clears, 'auto' looks one up, otherwise an id
 * @param int $fromNodeId  the connector's from node (network_diagram_nodes id), used by 'auto'
 * @param int $toNodeId  the connector's to node (network_diagram_nodes id), used by 'auto'
 */
function apiNmResolveRelationshipId(PDO $conn, $raw, int $fromNodeId, int $toNodeId): ?int {
    if ($raw === null || $raw === '') {
        return null;
    }
    if ($raw === 'auto') {
        $stmt = $conn->prepare(
            "SELECT r.id
             FROM cmdb_object_relationships r
             JOIN network_diagram_nodes fn ON fn.id = ?
             JOIN network_diagram_nodes tn ON tn.id = ?
             WHERE (r.from_object_id = fn.cmdb_object_id AND r.to_object_id = tn.cmdb_object_id)
                OR (r.from_object_id = tn.cmdb_object_id AND r.to_object_id = fn.cmdb_object_id)
             ORDER BY r.id LIMIT 1"
        );
        $stmt->execute([$fromNodeId, $toNodeId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }
    $relId = (int)$raw;
    // TRAP: the relationship must link THIS connector's two objects (either way round).
    // Existence alone let a connector point at another company's relationship - or at
    // one between two unrelated objects - and reading the diagram back showed its verbs.
    // The two nodes' objects have already passed the company check, so this is enough.
    $stmt = $conn->prepare(
        "SELECT 1
         FROM cmdb_object_relationships r
         JOIN network_diagram_nodes fn ON fn.id = ?
         JOIN network_diagram_nodes tn ON tn.id = ?
         WHERE r.id = ?
           AND ((r.from_object_id = fn.cmdb_object_id AND r.to_object_id = tn.cmdb_object_id)
             OR (r.from_object_id = tn.cmdb_object_id AND r.to_object_id = fn.cmdb_object_id))"
    );
    $stmt->execute([$fromNodeId, $toNodeId, $relId]);
    if (!$stmt->fetchColumn()) {
        apiError(422, 'invalid_field', "cmdb_relationship_id {$relId} is not a relationship between these two objects.");
    }
    return $relId;
}

/**
 * Validate + normalise one node input row. Returns
 * [cmdb_object_id, x|null, y|null, size, icon_override, ref] — null x/y
 * means auto-place.
 *
 * @param array $n  one entry of the caller's nodes list (untrusted) - cmdb_object_id, x, y, size, icon_override, ref
 * @param int $index  its position in that list, quoted in 422 messages
 * @param ?array $apiKey  the calling API key; null skips the company check on the object
 */
function apiNmValidateNodeInput(PDO $conn, array $n, int $index, ?array $apiKey = null): array {
    $objectId = isset($n['cmdb_object_id']) ? (int)$n['cmdb_object_id'] : 0;
    if ($objectId <= 0) {
        apiError(422, 'missing_field', "nodes[{$index}]: 'cmdb_object_id' is required.");
    }
    apiNmValidateObjectExists($conn, $objectId, $apiKey);
    $size = apiNmValidateSize(trim((string)($n['size'] ?? 'medium')) ?: 'medium');
    $icon = null;
    if (isset($n['icon_override']) && $n['icon_override'] !== null && trim((string)$n['icon_override']) !== '') {
        $icon = apiNmValidateIcon($conn, trim((string)$n['icon_override']));
    }
    $hasX = array_key_exists('x', $n) && $n['x'] !== null && $n['x'] !== '';
    $hasY = array_key_exists('y', $n) && $n['y'] !== null && $n['y'] !== '';
    return [
        $objectId,
        $hasX ? (int)$n['x'] : null,
        $hasY ? (int)$n['y'] : null,
        $size,
        $icon,
        isset($n['ref']) ? (string)$n['ref'] : null,
    ];
}

/**
 * Auto-placement for nodes sent without coordinates: a fresh column to the
 * right of the current bounding box, stacking downward — legible enough for
 * an agent drop; a human tidies the layout in the editor.
 *
 * @param int $diagramId  the network_diagrams id whose current nodes set the starting column
 */
function apiNmAutoPlacer(PDO $conn, int $diagramId): callable {
    $stmt = $conn->prepare("SELECT COALESCE(MAX(x), -60) AS max_x, COALESCE(MIN(y), 80) AS min_y FROM network_diagram_nodes WHERE diagram_id = ?");
    $stmt->execute([$diagramId]);
    $b = $stmt->fetch(PDO::FETCH_ASSOC);
    $colX = (int)$b['max_x'] + 160;
    $rowY = (int)$b['min_y'];
    $i = 0;
    return function () use ($colX, &$rowY, &$i): array {
        $pos = [$colX + 180 * intdiv($i, 8), $rowY + 110 * ($i % 8)];
        $i++;
        return $pos;
    };
}

// ---------------------------------------------------------------------------
// Diagrams
// ---------------------------------------------------------------------------

// GET /network-diagrams — current versions by default; ?all_versions=true for everything.
function apiNmDiagramsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $where = ['1=1'];
    $args  = [];
    if (!isset($_GET['all_versions']) || $_GET['all_versions'] !== 'true') {
        $where[] = 'NOT EXISTS (SELECT 1 FROM network_diagrams c2 WHERE c2.parent_diagram_id = d.id)';
    }
    if (isset($_GET['q']) && trim($_GET['q']) !== '') {
        $where[] = '(d.title LIKE ? OR d.description LIKE ?)';
        $q = '%' . trim($_GET['q']) . '%';
        $args[] = $q;
        $args[] = $q;
    }
    if (isset($_GET['contains_object_id']) && (int)$_GET['contains_object_id'] > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM network_diagram_nodes nx WHERE nx.diagram_id = d.id AND nx.cmdb_object_id = ?)';
        $args[]  = (int)$_GET['contains_object_id'];
    }
    if (isset($_GET['created_by']) && (int)$_GET['created_by'] > 0) {
        $where[] = 'd.created_by_analyst_id = ?';
        $args[]  = (int)$_GET['created_by'];
    }
    if (isset($_GET['updated_since']) && $_GET['updated_since'] !== '') {
        $where[] = 'd.updated_datetime >= ?';
        $args[]  = apiParseDate($_GET['updated_since'], 'updated_since');
    }

    [$page, $perPage, $offset] = apiPagination();
    $whereSql = implode(' AND ', $where);

    $countStmt = $conn->prepare("SELECT COUNT(*) FROM network_diagrams d WHERE $whereSql");
    $countStmt->execute($args);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $conn->prepare(
        apiNmDiagramSelect() . " WHERE $whereSql
         ORDER BY d.updated_datetime DESC, d.id DESC
         LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($args);
    apiRespond(array_map(function ($r) {
        return apiSerializeNmDiagram($r, false);
    }, $stmt->fetchAll(PDO::FETCH_ASSOC)), 200, [
        'page'        => $page,
        'per_page'    => $perPage,
        'total'       => $total,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

// GET /network-diagrams/{id} — fully hydrated; ?include_properties=true adds each object's CI properties.
function apiNmDiagramsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    $out = apiSerializeNmDiagram(apiNmLoadDiagram($conn, $params[0]), true);

    $stmt = $conn->prepare(apiNmNodeSelect() . " WHERE n.diagram_id = ? ORDER BY n.id");
    $stmt->execute([$params[0]]);
    $nodeRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $nodes = array_map('apiSerializeNmNode', $nodeRows);

    if (isset($_GET['include_properties']) && $_GET['include_properties'] === 'true' && $nodeRows) {
        // TRAP: a node's NAME shows whatever its company (see MULTI-TENANCY at the top), but its
        // PROPERTY VALUES - serials, addresses, whatever the class holds - only for a CI this key
        // may read. Without this, one diagram with another company's CIs on it handed over all
        // of their properties. Reported privately (GHSA-hrpm).
        $readable = [];
        foreach ($nodeRows as $r) {
            $oid = (int)$r['cmdb_object_id'];
            if (!isset($readable[$oid])) $readable[$oid] = apiKeyCanAccessTenantRow($conn, $apiKey, 'cmdb_objects', $oid);
        }
        $mine = array_values(array_filter($nodeRows, fn($r) => $readable[(int)$r['cmdb_object_id']]));
        $props = $mine ? apiNmObjectProperties($conn, $mine) : [];   // none readable: no IN ()
        foreach ($nodes as &$n) {
            $n['object']['properties'] = $props[$n['object']['id']] ?? [];
        }
        unset($n);
    }

    $out['nodes']      = $nodes;
    $out['connectors'] = apiNmConnectorsForDiagram($conn, $params[0]);
    $out += apiNmExtrasForDiagram($conn, (int)$params[0]);   // GH #433

    // Layout metadata so an agent can reason about the canvas: raw x/y are
    // the node's top-left; add each size class's pixel footprint.
    $bounds = null;
    // GH #433: a resized node's box is w x h; shapes count towards the canvas too.
    $boxes = array_map(fn($n) => [$n['x'], $n['y'], $n['w'] ?? $n['size_px'], $n['h'] ?? $n['size_px']], $nodes);
    foreach ($out['shapes'] as $s) $boxes[] = [$s['x'], $s['y'], $s['w'], $s['h']];
    foreach ($boxes as [$bx, $by, $bw, $bh]) {
        $bounds = [
            'min_x' => min($bounds['min_x'] ?? $bx, $bx),
            'min_y' => min($bounds['min_y'] ?? $by, $by),
            'max_x' => max($bounds['max_x'] ?? $bx + $bw, $bx + $bw),
            'max_y' => max($bounds['max_y'] ?? $by + $bh, $by + $bh),
        ];
    }
    $out['layout'] = [
        'bounds'        => $bounds,
        'width'         => $bounds ? $bounds['max_x'] - $bounds['min_x'] : 0,
        'height'        => $bounds ? $bounds['max_y'] - $bounds['min_y'] : 0,
        'node_sizes_px' => API_NM_NODE_SIZES_PX,
    ];

    apiRespond($out);
}

/**
 * Typed property values for the distinct objects behind a diagram's nodes, keyed by object id.
 *
 * @param array $nodeRows  node rows as apiNmNodeSelect() loads them (needs cmdb_object_id and class_id)
 */
function apiNmObjectProperties(PDO $conn, array $nodeRows): array {
    $byObject = [];
    $classByObject = [];
    foreach ($nodeRows as $r) {
        $classByObject[(int)$r['cmdb_object_id']] = (int)$r['class_id'];
    }
    $objectIds = array_keys($classByObject);
    $ph = implode(',', array_fill(0, count($objectIds), '?'));
    $vals = $conn->prepare(
        "SELECT op.*, ro.name AS ref_name
         FROM cmdb_object_properties op
         LEFT JOIN cmdb_objects ro ON ro.id = op.value_object_id
         WHERE op.object_id IN ($ph)"
    );
    $vals->execute($objectIds);
    $valuesByObjectProp = [];
    foreach ($vals->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $valuesByObjectProp[(int)$v['object_id']][(int)$v['property_id']] = $v;
    }
    foreach ($classByObject as $objectId => $classId) {
        $props = [];
        foreach (apiCmdbClassDefs($conn, $classId) as $key => $def) {
            $v = $valuesByObjectProp[$objectId][(int)$def['id']] ?? null;
            $value = null;
            if ($v) {
                switch ($def['property_type']) {
                    case 'text':
                    case 'dropdown':   $value = $v['value_text']; break;
                    case 'number':     $value = $v['value_number'] !== null ? (float)$v['value_number'] : null; break;
                    case 'date':       $value = apiIsoDate($v['value_date']); break;
                    case 'boolean':    $value = $v['value_boolean'] !== null ? ((int)$v['value_boolean'] === 1) : null; break;
                    case 'object_ref': $value = $v['value_object_id'] !== null
                        ? ['id' => (int)$v['value_object_id'], 'name' => $v['ref_name']] : null; break;
                    // GH #312: a person / team / location ... property - its id and type only.
                    // No name here: this helper has no API key to judge which companies'
                    // records may be named (GET /cmdb/objects/{id} gives value_record).
                    default:
                        if (cmdbIsRecordType($def['property_type']) && ($v['value_ref_id'] ?? null) !== null) {
                            $value = ['id' => (int)$v['value_ref_id'], 'type' => $def['property_type']];
                        }
                        break;
                }
            }
            $props[] = ['property_key' => $key, 'label' => $def['label'], 'type' => $def['property_type'], 'value' => $value];
        }
        $byObject[$objectId] = $props;
    }
    return $byObject;
}

// POST /network-diagrams — create, optionally with initial contents in one call.
function apiNmDiagramsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        $id = NetworkMapperService::createDiagram($conn, ActorContext::fromApiKey($apiKey), $body);
        $_GET['include_properties'] = 'false';
        apiNmRespondFull($conn, $id, 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

/**
 * Respond with the full hydrated diagram (shared by create/update/version).
 *
 * @param int $diagramId  the network_diagrams id to return
 * @param int $status  HTTP status code - 201 after a create, 200 otherwise
 */
function apiNmRespondFull(PDO $conn, int $diagramId, int $status = 200): void {
    $out = apiSerializeNmDiagram(apiNmLoadDiagram($conn, $diagramId), true);
    $stmt = $conn->prepare(apiNmNodeSelect() . " WHERE n.diagram_id = ? ORDER BY n.id");
    $stmt->execute([$diagramId]);
    $out['nodes']      = array_map('apiSerializeNmNode', $stmt->fetchAll(PDO::FETCH_ASSOC));
    $out['connectors'] = apiNmConnectorsForDiagram($conn, $diagramId);
    $out += apiNmExtrasForDiagram($conn, $diagramId);   // GH #433
    apiRespond($out, $status);
}

// PATCH /network-diagrams/{id} — partial metadata; sending nodes/connectors = full contents replace.
function apiNmDiagramsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        NetworkMapperService::saveDiagram($conn, ActorContext::fromApiKey($apiKey), (int)$params[0], $body);
        apiNmRespondFull($conn, $params[0]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// DELETE /network-diagrams/{id} — leaf-only (parent resurfaces as current); ?chain=true deletes the whole chain.
function apiNmDiagramsDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        $chain = isset($_GET['chain']) && $_GET['chain'] === 'true';
        $res = NetworkMapperService::deleteDiagram($conn, ActorContext::fromApiKey($apiKey), (int)$params[0], $chain);
        apiRespond(['id' => $params[0], 'deleted' => true, 'versions_deleted' => $res['versions_deleted']]);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// Versions
// ---------------------------------------------------------------------------

// GET /network-diagrams/{id}/versions — the whole chain, oldest first.
function apiNmVersionsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmLoadDiagram($conn, $params[0]);
    $ids = apiNmChainIds($conn, $params[0]);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(apiNmDiagramSelect() . " WHERE d.id IN ($ph) ORDER BY d.created_datetime, d.id");
    $stmt->execute($ids);
    apiRespond(array_map(function ($r) {
        return apiSerializeNmDiagram($r, false);
    }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
}

// POST /network-diagrams/{id}/versions — clone the leaf forward (the editor's "New version").
function apiNmVersionsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    try {
        $newId = NetworkMapperService::createVersion($conn, ActorContext::fromApiKey($apiKey), (int)$params[0], $body);
        apiNmRespondFull($conn, $newId, 201);
    } catch (ServiceError $e) { apiFailFromService($e); }
}

// ---------------------------------------------------------------------------
// Suggestions — the "what's missing from this diagram" tool
// ---------------------------------------------------------------------------

// GET /network-diagrams/{id}/suggestions — CMDB neighbours of on-diagram objects not yet drawn.
function apiNmSuggestionsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmLoadDiagram($conn, $params[0]);
    $stmt = $conn->prepare("SELECT DISTINCT cmdb_object_id FROM network_diagram_nodes WHERE diagram_id = ?");
    $stmt->execute([$params[0]]);
    $onDiagram = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (!$onDiagram) {
        apiRespond([]);
    }

    $scope = $onDiagram;
    if (isset($_GET['object_id']) && (int)$_GET['object_id'] > 0) {
        $objectId = (int)$_GET['object_id'];
        if (!in_array($objectId, $onDiagram, true)) {
            apiError(422, 'invalid_parameter', "Object {$objectId} is not on this diagram.");
        }
        $scope = [$objectId];
    }
    $limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;

    $ph    = implode(',', array_fill(0, count($scope), '?'));
    $phAll = implode(',', array_fill(0, count($onDiagram), '?'));

    // Neighbours via relationships (both directions) and object_ref property
    // links (both directions — one more than the UI's get_related_objects,
    // which only finds objects referencing the seed).
    $sql = "
        SELECT r.to_object_id AS object_id, r.from_object_id AS via_object_id,
               'relationship' AS kind, rt.verb AS label, r.id AS relationship_id
        FROM cmdb_object_relationships r
        JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id
        WHERE r.from_object_id IN ($ph) AND r.to_object_id NOT IN ($phAll)
        UNION ALL
        SELECT r.from_object_id, r.to_object_id, 'relationship', rt.inverse_verb, r.id
        FROM cmdb_object_relationships r
        JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id
        WHERE r.to_object_id IN ($ph) AND r.from_object_id NOT IN ($phAll)
        UNION ALL
        SELECT op.object_id, op.value_object_id, 'property', cp.label, NULL
        FROM cmdb_object_properties op
        JOIN cmdb_class_properties cp ON cp.id = op.property_id
        WHERE op.value_object_id IN ($ph) AND op.object_id NOT IN ($phAll)
        UNION ALL
        SELECT op.value_object_id, op.object_id, 'property', cp.label, NULL
        FROM cmdb_object_properties op
        JOIN cmdb_class_properties cp ON cp.id = op.property_id
        WHERE op.object_id IN ($ph) AND op.value_object_id IS NOT NULL AND op.value_object_id NOT IN ($phAll)";
    $stmt = $conn->prepare($sql);
    $stmt->execute(array_merge($scope, $onDiagram, $scope, $onDiagram, $scope, $onDiagram, $scope, $onDiagram));

    // Group by suggested object; each path becomes a 'via' entry.
    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oid = (int)$row['object_id'];
        $grouped[$oid][] = [
            'kind'            => $row['kind'],
            'from_object_id'  => (int)$row['via_object_id'],
            'label'           => $row['label'],
            'relationship_id' => $row['relationship_id'] !== null ? (int)$row['relationship_id'] : null,
        ];
    }
    if (!$grouped) {
        apiRespond([]);
    }

    $ids = array_slice(array_keys($grouped), 0, $limit);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $objs = $conn->prepare(
        "SELECT o.id, o.name, o.is_planned, c.id AS class_id, c.name AS class_name, i.icon_key AS class_icon
         FROM cmdb_objects o
         JOIN cmdb_classes c ON c.id = o.class_id
         LEFT JOIN cmdb_icons i ON i.id = c.icon_id
         WHERE o.id IN ($ph) ORDER BY o.name"
    );
    $objs->execute($ids);
    apiRespond(array_map(function ($o) use ($grouped) {
        return [
            'object' => [
                'id'         => (int)$o['id'],
                'name'       => $o['name'],
                'is_planned' => (bool)$o['is_planned'],
                'class'      => ['id' => (int)$o['class_id'], 'name' => $o['class_name'], 'icon' => $o['class_icon']],
            ],
            'via' => $grouped[(int)$o['id']],
        ];
    }, $objs->fetchAll(PDO::FETCH_ASSOC)));
}

// ---------------------------------------------------------------------------
// Nodes — incremental operations with stable ids
// ---------------------------------------------------------------------------

// POST /network-diagrams/{id}/nodes — add one node (object) or a batch ({"nodes": [...]}).
function apiNmNodesCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);

    $batch = isset($body['nodes']) && is_array($body['nodes']);
    $nodesIn = $batch ? array_values($body['nodes']) : [$body];
    if (!$nodesIn) {
        apiError(422, 'missing_field', 'No nodes to add.');
    }
    $allowDuplicate = !empty($body['allow_duplicate']);

    $validated = [];
    foreach ($nodesIn as $i => $n) {
        if (!is_array($n)) {
            apiError(422, 'invalid_field', "nodes[{$i}] must be an object.");
        }
        $validated[] = apiNmValidateNodeInput($conn, $n, $i, $apiKey);
    }
    if (!$allowDuplicate) {
        foreach ($validated as [$objectId]) {
            $dup = $conn->prepare("SELECT id FROM network_diagram_nodes WHERE diagram_id = ? AND cmdb_object_id = ?");
            $dup->execute([$params[0], $objectId]);
            $existing = $dup->fetchColumn();
            if ($existing) {
                apiError(409, 'conflict', "Object {$objectId} is already on this diagram (node {$existing}). Pass allow_duplicate=true to add it again.");
            }
        }
    }

    $conn->beginTransaction();
    try {
        $place = apiNmAutoPlacer($conn, $params[0]);
        $insert = $conn->prepare(
            "INSERT INTO network_diagram_nodes (diagram_id, cmdb_object_id, x, y, size, icon_override) VALUES (?, ?, ?, ?, ?, ?)"
        );
        $newIds = [];
        foreach ($validated as [$objectId, $x, $y, $size, $icon]) {
            if ($x === null || $y === null) {
                [$ax, $ay] = $place();
                $x = $x ?? $ax;
                $y = $y ?? $ay;
            }
            $insert->execute([$params[0], $objectId, $x, $y, $size, $icon]);
            $newIds[] = (int)$conn->lastInsertId();
        }
        $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }

    $ph = implode(',', array_fill(0, count($newIds), '?'));
    $stmt = $conn->prepare(apiNmNodeSelect() . " WHERE n.id IN ($ph) ORDER BY n.id");
    $stmt->execute($newIds);
    $created = array_map('apiSerializeNmNode', $stmt->fetchAll(PDO::FETCH_ASSOC));
    apiRespond($batch ? $created : $created[0], 201);
}

// PATCH /network-diagrams/{id}/nodes/{node_id} — move / resize / re-icon.
function apiNmNodesUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);
    $node = apiNmLoadNode($conn, $params[0], $params[1]);
    if (!$body) {
        apiError(422, 'missing_field', 'No fields to update.');
    }

    $size = array_key_exists('size', $body)
        ? apiNmValidateSize(trim((string)$body['size']) ?: 'medium')
        : $node['size'];
    $icon = $node['icon_override'];
    if (array_key_exists('icon_override', $body)) {
        $icon = ($body['icon_override'] === null || trim((string)$body['icon_override']) === '')
            ? null
            : apiNmValidateIcon($conn, trim((string)$body['icon_override']));
    }

    // GH #433: colour, box size, style, page / layer / group - each only when sent; null clears.
    $colour = $node['colour_override'];
    if (array_key_exists('colour_override', $body)) {
        $colour = trim((string)($body['colour_override'] ?? '')) === '' ? null : strtolower(trim((string)$body['colour_override']));
        if ($colour !== null && !preg_match('/^#[0-9a-f]{6}$/', $colour)) {
            apiError(422, 'invalid_field', "'colour_override' must be a colour like #2563eb, or null.");
        }
    }
    $dim = function (string $k) use ($body, $node): ?int {
        if (!array_key_exists($k, $body)) return $node[$k] === null ? null : (int)$node[$k];
        if ($body[$k] === null || $body[$k] === '') return null;
        $v = (int)$body[$k];
        if ($v < 20 || $v > 2000) apiError(422, 'invalid_field', "'{$k}' must be between 20 and 2000, or null.");
        return $v;
    };
    $w = $dim('w');
    $h = $dim('h');
    $style = array_key_exists('style', $body) ? NetworkMapperService::sanitiseStyle($body['style']) : $node['style'];
    $pageKey  = array_key_exists('page_key', $body)  ? NetworkMapperService::keyOf($body['page_key'])  : (int)$node['page_key'];
    $layerKey = array_key_exists('layer_key', $body) ? NetworkMapperService::keyOf($body['layer_key']) : (int)$node['layer_key'];
    $groupKey = array_key_exists('group_key', $body) ? NetworkMapperService::groupOf($body['group_key']) : $node['group_key'];

    $conn->prepare("UPDATE network_diagram_nodes SET x = ?, y = ?, size = ?, icon_override = ?, colour_override = ?, w = ?, h = ?, style = ?, page_key = ?, layer_key = ?, group_key = ? WHERE id = ?")
         ->execute([
             array_key_exists('x', $body) ? (int)$body['x'] : (int)$node['x'],
             array_key_exists('y', $body) ? (int)$body['y'] : (int)$node['y'],
             $size,
             $icon,
             $colour, $w, $h, $style, $pageKey, $layerKey, $groupKey,
             $params[1],
         ]);
    $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);

    $stmt = $conn->prepare(apiNmNodeSelect() . " WHERE n.id = ?");
    $stmt->execute([$params[1]]);
    apiRespond(apiSerializeNmNode($stmt->fetch(PDO::FETCH_ASSOC)));
}

// DELETE /network-diagrams/{id}/nodes/{node_id} — the node and its connectors.
function apiNmNodesDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);
    apiNmLoadNode($conn, $params[0], $params[1]);

    $conn->beginTransaction();
    try {
        $del = $conn->prepare("DELETE FROM network_diagram_connectors WHERE from_node_id = ? OR to_node_id = ?");
        $del->execute([$params[1], $params[1]]);
        $connectorsDeleted = $del->rowCount();
        $conn->prepare("DELETE FROM network_diagram_nodes WHERE id = ?")->execute([$params[1]]);
        $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
    apiRespond(['id' => $params[1], 'deleted' => true, 'connectors_deleted' => $connectorsDeleted]);
}

// ---------------------------------------------------------------------------
// Connectors — incremental operations
// ---------------------------------------------------------------------------

// POST /network-diagrams/{id}/connectors — endpoints by node id or object id.
function apiNmConnectorsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);

    // GH #433: either end may be a shape, named by its uid (from_shape_uid / to_shape_uid).
    $fromUid = apiNmResolveShapeEnd($conn, $params[0], $body, 'from');
    $toUid   = apiNmResolveShapeEnd($conn, $params[0], $body, 'to');
    $fromId = $fromUid === null ? apiNmResolveEndpoint($conn, $params[0], $body, 'from') : null;
    $toId   = $toUid === null ? apiNmResolveEndpoint($conn, $params[0], $body, 'to') : null;
    if (($fromId !== null && $fromId === $toId) || ($fromUid !== null && $fromUid === $toUid)) {
        apiError(422, 'invalid_field', 'Cannot connect something to itself.');
    }
    if (empty($body['allow_duplicate']) && $fromId !== null && $toId !== null) {
        $dup = $conn->prepare(
            "SELECT id FROM network_diagram_connectors
             WHERE diagram_id = ? AND ((from_node_id = ? AND to_node_id = ?) OR (from_node_id = ? AND to_node_id = ?))"
        );
        $dup->execute([$params[0], $fromId, $toId, $toId, $fromId]);
        $existing = $dup->fetchColumn();
        if ($existing) {
            apiError(409, 'conflict', "These nodes are already connected (connector {$existing}). Pass allow_duplicate=true to add another.");
        }
    }
    // A CMDB relationship only ever stands between two nodes.
    $relId = ($fromId !== null && $toId !== null)
        ? apiNmResolveRelationshipId($conn, $body['cmdb_relationship_id'] ?? null, $fromId, $toId) : null;

    $conn->prepare(
        "INSERT INTO network_diagram_connectors (diagram_id, from_node_id, to_node_id, from_shape_uid, to_shape_uid, cmdb_relationship_id, label, line_style, style) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $params[0], $fromId, $toId, $fromUid, $toUid, $relId,
        ($v = trim((string)($body['label'] ?? ''))) !== '' ? substr($v, 0, 255) : null,
        apiNmValidateLineStyle(trim((string)($body['line_style'] ?? 'solid')) ?: 'solid'),
        NetworkMapperService::sanitiseConnectorStyle($body['style'] ?? null),
    ]);
    $newId = (int)$conn->lastInsertId();
    $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);

    apiRespond(apiNmConnectorHydrated($conn, $params[0], $newId), 201);
}

// PATCH /network-diagrams/{id}/connectors/{connector_id} — label / style / provenance.
function apiNmConnectorsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);
    $connector = apiNmLoadConnector($conn, $params[0], $params[1]);
    if (!$body) {
        apiError(422, 'missing_field', 'No fields to update.');
    }

    $relId = $connector['cmdb_relationship_id'] !== null ? (int)$connector['cmdb_relationship_id'] : null;
    if (array_key_exists('cmdb_relationship_id', $body) && ($connector['from_node_id'] === null || $connector['to_node_id'] === null)) {
        if ($body['cmdb_relationship_id'] !== null && $body['cmdb_relationship_id'] !== '') {
            apiError(422, 'invalid_field', 'A connector that ends on a shape cannot stand for a CMDB relationship.');
        }
    } elseif (array_key_exists('cmdb_relationship_id', $body)) {
        $relId = apiNmResolveRelationshipId(
            $conn, $body['cmdb_relationship_id'],
            (int)$connector['from_node_id'], (int)$connector['to_node_id']
        );
    }

    $conn->prepare("UPDATE network_diagram_connectors SET cmdb_relationship_id = ?, label = ?, line_style = ?, style = ? WHERE id = ?")
         ->execute([
             $relId,
             array_key_exists('label', $body)
                 ? (($v = trim((string)($body['label'] ?? ''))) !== '' ? substr($v, 0, 255) : null)
                 : $connector['label'],
             array_key_exists('line_style', $body)
                 ? apiNmValidateLineStyle(trim((string)$body['line_style']) ?: 'solid')
                 : ($connector['line_style'] ?: 'solid'),
             array_key_exists('style', $body) ? NetworkMapperService::sanitiseConnectorStyle($body['style']) : $connector['style'],
             $params[1],
         ]);
    $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);

    apiRespond(apiNmConnectorHydrated($conn, $params[0], $params[1]));
}

// DELETE /network-diagrams/{id}/connectors/{connector_id}
function apiNmConnectorsDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    apiNmRequireWrite($conn, $apiKey);
    $diagram = apiNmLoadDiagram($conn, $params[0]);
    apiNmRequireLeaf($diagram);
    apiNmLoadConnector($conn, $params[0], $params[1]);

    $conn->prepare("DELETE FROM network_diagram_connectors WHERE id = ?")->execute([$params[1]]);
    $conn->prepare("UPDATE network_diagrams SET updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$params[0]]);
    apiRespond(['id' => $params[1], 'deleted' => true]);
}

// ---------------------------------------------------------------------------
// Reference — the icon catalogue (valid icon_override values)
// ---------------------------------------------------------------------------

/**
 * GET /cmdb-icons - the icon catalogue (key, label, active), the valid values for a
 * node's icon_override.
 */
function apiCmdbIconsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $rows = $conn->query(
        "SELECT icon_key, label, is_active FROM cmdb_icons ORDER BY display_order, label"
    )->fetchAll(PDO::FETCH_ASSOC);
    apiRespond(array_map(function ($i) {
        return [
            'icon_key'  => $i['icon_key'],
            'label'     => $i['label'],
            'is_active' => (bool)$i['is_active'],
        ];
    }, $rows));
}
