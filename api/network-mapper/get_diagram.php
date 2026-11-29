<?php
/**
 * API: Get a single diagram version with all nodes and connectors hydrated.
 *
 * GET ?id=<diagram_id>
 *
 * Returns:
 *   diagram   { id, parent_diagram_id, title, description, version_label,
 *               author_id, author_name, created_at, updated_at, is_current }
 *   nodes     [{ id, cmdb_object_id, name, class_id, class_name, class_icon,
 *                is_planned, x, y, size, icon_override, colour_override, w, h,
 *                style, page_key, layer_key, group_key, article_id }]
 *   connectors[{ id, from_node_id, to_node_id, from_shape_uid, to_shape_uid,
 *                cmdb_relationship_id, label, line_style, style }]
 *   shapes    [{ id, uid, shape_type, x, y, w, h, rotation, text, style, layer, z,
 *                icon_id, page_key, layer_key, group_key, article_id }]
 *   pages, layers, articles {related, titles, states}, can_read_knowledge      (GH #433)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('network-mapper');

try {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) throw new Exception('id is required');

    $conn = connectToDatabase();

    $stmt = $conn->prepare(
        "SELECT d.id, d.parent_diagram_id, d.title, d.description, d.version_label,
                d.created_by_analyst_id, a.full_name AS author_name,
                d.created_datetime, d.updated_datetime,
                d.paper_size, d.paper_orientation,
                d.header_left, d.header_center, d.header_right,
                d.footer_left, d.footer_center, d.footer_right,
                (SELECT COUNT(*) FROM network_diagrams ch WHERE ch.parent_diagram_id = d.id) AS child_count
           FROM network_diagrams d
      LEFT JOIN analysts a ON a.id = d.created_by_analyst_id
          WHERE d.id = ?"
    );
    $stmt->execute([$id]);
    $d = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$d) throw new Exception('Diagram not found');

    $d['id'] = (int)$d['id'];
    $d['parent_diagram_id'] = $d['parent_diagram_id'] !== null ? (int)$d['parent_diagram_id'] : null;
    $d['child_count'] = (int)$d['child_count'];
    $d['is_current'] = $d['child_count'] === 0;

    // Nodes — each is bound to a CMDB object, so we hydrate name + class + icon.
    // icon_key lives on cmdb_icons (cmdb_classes only holds the FK), so a LEFT
    // JOIN turns it back into a flat string. node.icon_override (if set) wins
    // over the class default at render time.
    // ── Multi-tenancy boundary (deliberate, read this before "fixing" it) ──
    // CMDB objects are company-scoped; network DIAGRAMS are not yet. So a node
    // here is NOT filtered by company. Two reasons for leaving it:
    //   1. The ways a node gets ONTO a canvas are already scoped as of the CMDB
    //      slice — api/cmdb/search_objects.php and
    //      api/network-mapper/get_related_objects.php — so no NEW diagram can
    //      pick up another company's CI.
    //   2. Filtering here would make nodes silently DISAPPEAR from existing
    //      diagrams, which is a worse failure than the residual it closes.
    // The residual is therefore historical data only: a diagram built before the
    // CMDB slice could still name a CI the viewer can't otherwise reach.
    // Closing it properly means giving diagrams their own company — that's the
    // first thing Network Mapper's own multi-tenancy slice should do.
    $nstmt = $conn->prepare(
        "SELECT n.id, n.cmdb_object_id, n.x, n.y, n.size, n.icon_override, n.colour_override, n.w, n.h, n.style, n.page_key, n.layer_key, n.group_key, n.article_id,
                o.name, o.is_planned,
                c.id AS class_id, c.name AS class_name, i.icon_key AS class_icon
           FROM network_diagram_nodes n
           JOIN cmdb_objects o ON o.id = n.cmdb_object_id
           JOIN cmdb_classes c ON c.id = o.class_id
      LEFT JOIN cmdb_icons   i ON i.id = c.icon_id
          WHERE n.diagram_id = ?
       ORDER BY n.id"
    );
    $nstmt->execute([$id]);
    $nodes = $nstmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($nodes as &$n) {
        $n['id'] = (int)$n['id'];
        $n['cmdb_object_id'] = (int)$n['cmdb_object_id'];
        $n['class_id'] = (int)$n['class_id'];
        $n['x'] = (int)$n['x'];
        $n['y'] = (int)$n['y'];
        $n['w'] = $n['w'] !== null ? (int)$n['w'] : null;
        $n['h'] = $n['h'] !== null ? (int)$n['h'] : null;
        $n['style'] = $n['style'] !== null ? (json_decode($n['style'], true) ?: null) : null;   // GH #433
        $n['page_key'] = (int)$n['page_key'];
        $n['layer_key'] = (int)$n['layer_key'];
        $n['is_planned'] = (int)$n['is_planned'] === 1;
        $n['article_id'] = $n['article_id'] !== null ? (int)$n['article_id'] : null;   // GH #433
    }

    $cstmt = $conn->prepare(
        "SELECT *
           FROM network_diagram_connectors
          WHERE diagram_id = ?
       ORDER BY id"
    );
    $cstmt->execute([$id]);
    $conns = $cstmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($conns as &$c) {
        $c['id'] = (int)$c['id'];
        // GH #433: an end on a shape has no node (NULL) but a shape uid.
        $c['from_node_id'] = $c['from_node_id'] !== null ? (int)$c['from_node_id'] : null;
        $c['to_node_id']   = $c['to_node_id'] !== null ? (int)$c['to_node_id'] : null;
        $c['from_shape_uid'] = $c['from_shape_uid'] ?? null;
        $c['to_shape_uid']   = $c['to_shape_uid'] ?? null;
        $c['style'] = isset($c['style']) && $c['style'] !== null ? (json_decode($c['style'], true) ?: null) : null;
        unset($c['diagram_id'], $c['is_demo']);
        $c['cmdb_relationship_id'] = $c['cmdb_relationship_id'] !== null ? (int)$c['cmdb_relationship_id'] : null;
    }

    // GH #433: freestanding shapes. An install that has not run DB Verify since the
    // table arrived simply has none - the diagram still opens.
    $shapes = [];
    try {
        try {
            $sstmt = $conn->prepare(
                "SELECT id, shape_type, x, y, w, h, rotation, text, style, layer, z, icon_id, page_key, layer_key, group_key, uid, article_id
                   FROM network_diagram_shapes
                  WHERE diagram_id = ?
               ORDER BY z, id"
            );
            $sstmt->execute([$id]);
        } catch (PDOException $e) {
            // icon_id arrived after the shapes table - an install between the two still opens.
            $sstmt = $conn->prepare(
                "SELECT id, shape_type, x, y, w, h, rotation, text, style, layer, z, NULL AS icon_id, 0 AS page_key, 0 AS layer_key, NULL AS group_key, NULL AS uid, NULL AS article_id
                   FROM network_diagram_shapes
                  WHERE diagram_id = ?
               ORDER BY z, id"
            );
            $sstmt->execute([$id]);
        }
        foreach ($sstmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            foreach (['id', 'x', 'y', 'w', 'h', 'rotation', 'z', 'page_key', 'layer_key'] as $k) $s[$k] = (int)$s[$k];
            $s['style'] = $s['style'] !== null ? (json_decode($s['style'], true) ?: null) : null;
            $s['icon_id'] = $s['icon_id'] !== null ? (int)$s['icon_id'] : null;
            $s['article_id'] = $s['article_id'] !== null ? (int)$s['article_id'] : null;
            $shapes[] = $s;
        }
    } catch (PDOException $e) {
        $shapes = [];
    }

    // GH #433: pages (tabs) and layers. None yet = one page with one layer, made by the editor.
    $pages = []; $layers = [];
    try {
        $ps = $conn->prepare("SELECT page_key, name, sort FROM network_diagram_pages WHERE diagram_id = ? ORDER BY sort, page_key");
        $ps->execute([$id]);
        foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $pages[] = ['page_key' => (int)$p['page_key'], 'name' => $p['name'], 'sort' => (int)$p['sort']];
        }
        // SELECT *: is_background (discussion #434) is there only after Database Verification.
        $ls = $conn->prepare("SELECT * FROM network_diagram_layers WHERE diagram_id = ? ORDER BY page_key, sort, layer_key");
        $ls->execute([$id]);
        foreach ($ls->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $layers[] = ['page_key' => (int)$l['page_key'], 'layer_key' => (int)$l['layer_key'], 'name' => $l['name'],
                         'sort' => (int)$l['sort'], 'visible' => (int)$l['visible'] === 1, 'locked' => (int)$l['locked'] === 1,
                         'is_background' => !empty($l['is_background'])];
        }
    } catch (PDOException $e) {
        $pages = []; $layers = [];
    }

    // GH #433: Knowledge articles - the related list, and a title for each linked article that
    // this analyst may read (null = linked, but not one they can read: no title is sent).
    $articles = ['related' => [], 'titles' => new stdClass(), 'states' => new stdClass()];
    try {
        require_once '../../includes/services/network_articles.php';
        $articles = NetworkArticleService::forDiagram($conn, (int)$_SESSION['analyst_id'], $id);
        if (!$articles['titles']) $articles['titles'] = new stdClass();
    } catch (Exception $e) {
        // Knowledge not set up on this install - the diagram still opens
    }

    echo json_encode(['success' => true, 'diagram' => $d, 'nodes' => $nodes, 'connectors' => $conns, 'shapes' => $shapes, 'pages' => $pages, 'layers' => $layers,
                      'articles' => $articles, 'can_read_knowledge' => analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'knowledge')]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
