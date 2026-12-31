<?php
/**
 * The CMDB relationship diagram's walk (GH #639, @srinivasansanthosh's design).
 *
 * WHAT: every CI connected to a starting CI, out to 1-3 hops, through EVERY kind of
 * connection and in BOTH directions - relationships (any type, or the ones chosen), parent
 * and children, and CI-to-CI object-reference properties - and then every connection among
 * the CIs it found, so the picture is the wider landscape rather than a tree.
 *
 * HOW IT DIFFERS FROM THE IMPACT WALK (includes/cmdb_impact.php): that one follows only the
 * edges that carry impact, one way, and answers "what breaks". This one answers "what is
 * connected, and how": each relationship keeps ITS OWN direction (A hosts B is A -> B),
 * whatever its impact setting. The Impact Diagram stays as it is.
 *
 * Same gates as the impact walk: the starting CI's company (NULL tenant = the default
 * company), and retired CIs are left out (they have left service) - the starting CI is
 * always drawn. Capped at RELGRAPH_MAX_NODES, nearest first; the result says when it was.
 *
 * TRAP: no relationship type or class is ever excluded for good (@srinivasansanthosh) -
 * narrowing is a choice in the generation dialog, every time.
 *
 * @wiki CMDB-Relationship-Diagram-Developer-Guide
 */
require_once __DIR__ . '/cmdb_impact.php';
require_once __DIR__ . '/cmdb_retired.php';

const RELGRAPH_MAX_NODES = 150;

/**
 * @param ?array $typeIds  relationship type ids to follow; null = every type
 * @return array{nodes: array, edges: array, truncated: bool, depth: int}
 *   nodes: [id => ['id','name','class_name','depth']]; edges: [['from','to','kind','label','rel_id']]
 */
function cmdbRelationshipGraph(PDO $conn, int $rootId, ?int $tenantScope, int $depth, ?array $typeIds, bool $withParent, bool $withProperties): array
{
    $depth = max(1, min(3, $depth));
    $typeIds = $typeIds === null ? null : array_values(array_unique(array_filter(array_map('intval', $typeIds))));

    // Company gate and retired, exactly as the impact walk applies them.
    $gate = ''; $gateParams = [];
    if ($tenantScope !== null) { $gate = ' AND COALESCE(o.tenant_id, ?) = ? '; $gateParams = [(int)getDefaultTenantId($conn), $tenantScope]; }
    $gate .= cmdbNotRetiredSql($conn, 'o');
    $typeSql = '';
    if ($typeIds !== null) $typeSql = $typeIds ? ' AND r.relationship_type_id IN (' . implode(',', $typeIds) . ') ' : ' AND 1 = 0 ';

    $root = $conn->prepare("SELECT o.id, o.name, c.name AS class_name FROM cmdb_objects o JOIN cmdb_classes c ON c.id = o.class_id WHERE o.id = ?");
    $root->execute([$rootId]);
    $r0 = $root->fetch(PDO::FETCH_ASSOC);
    if (!$r0) return ['nodes' => [], 'edges' => [], 'truncated' => false, 'depth' => $depth];
    $nodes = [$rootId => ['id' => $rootId, 'name' => $r0['name'], 'class_name' => $r0['class_name'], 'depth' => 0]];
    $frontier = [$rootId];
    $truncated = false;

    /** The CIs one step from $ids, through every kind of connection that is switched on. */
    $neighbours = function (array $ids) use ($conn, $gate, $gateParams, $typeSql, $withParent, $withProperties): array {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = [];
        // Relationships, both ways, any active type (or the chosen ones).
        $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_object_relationships r
                   JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id AND COALESCE(rt.is_active, 1) = 1
                   JOIN cmdb_objects o ON o.id = r.to_object_id JOIN cmdb_classes c ON c.id = o.class_id
                  WHERE r.from_object_id IN ($ph) $typeSql $gate", true];
        $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_object_relationships r
                   JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id AND COALESCE(rt.is_active, 1) = 1
                   JOIN cmdb_objects o ON o.id = r.from_object_id JOIN cmdb_classes c ON c.id = o.class_id
                  WHERE r.to_object_id IN ($ph) $typeSql $gate", true];
        if ($withParent) {
            $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_objects o JOIN cmdb_classes c ON c.id = o.class_id WHERE o.parent_id IN ($ph) $gate", true];
            $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_objects ch JOIN cmdb_objects o ON o.id = ch.parent_id JOIN cmdb_classes c ON c.id = o.class_id WHERE ch.id IN ($ph) $gate", true];
        }
        if ($withProperties) {
            // Object-reference properties, both ways, whether or not they carry impact.
            $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_object_properties op
                       JOIN cmdb_class_properties p ON p.id = op.property_id AND p.property_type = 'object_ref'
                       JOIN cmdb_objects o ON o.id = op.value_object_id JOIN cmdb_classes c ON c.id = o.class_id
                      WHERE op.object_id IN ($ph) $gate", true];
            $q[] = ["SELECT o.id, o.name, c.name AS class_name FROM cmdb_object_properties op
                       JOIN cmdb_class_properties p ON p.id = op.property_id AND p.property_type = 'object_ref'
                       JOIN cmdb_objects o ON o.id = op.object_id JOIN cmdb_classes c ON c.id = o.class_id
                      WHERE op.value_object_id IN ($ph) $gate", true];
        }
        $out = [];
        foreach ($q as [$sql]) {
            $st = $conn->prepare($sql);
            $st->execute(array_merge(array_map('intval', $ids), $gateParams));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int)$row['id']] = $row;
        }
        return $out;
    };

    // Breadth first: each CI once, at its shortest distance; nearest first when capped.
    for ($d = 1; $d <= $depth && $frontier; $d++) {
        $next = [];
        foreach ($neighbours($frontier) as $id => $row) {
            if (isset($nodes[$id])) continue;
            if (count($nodes) >= RELGRAPH_MAX_NODES) { $truncated = true; break 2; }
            $nodes[$id] = ['id' => $id, 'name' => $row['name'], 'class_name' => $row['class_name'], 'depth' => $d];
            $next[] = $id;
        }
        $frontier = $next;
    }

    // Every connection among the CIs found - not only the ones the walk came through.
    $ids = array_keys($nodes);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $edges = [];
    $st = $conn->prepare("SELECT r.id, r.from_object_id, r.to_object_id, rt.verb FROM cmdb_object_relationships r
                            JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id AND COALESCE(rt.is_active, 1) = 1
                           WHERE r.from_object_id IN ($ph) AND r.to_object_id IN ($ph) $typeSql ORDER BY r.id");
    $st->execute(array_merge($ids, $ids));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $edges[] = ['from' => (int)$e['from_object_id'], 'to' => (int)$e['to_object_id'], 'kind' => 'relationship', 'label' => $e['verb'], 'rel_id' => (int)$e['id']];
    }
    if ($withParent) {
        $st = $conn->prepare("SELECT id, parent_id FROM cmdb_objects WHERE id IN ($ph) AND parent_id IN ($ph)");
        $st->execute(array_merge($ids, $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $edges[] = ['from' => (int)$e['parent_id'], 'to' => (int)$e['id'], 'kind' => 'parent', 'label' => null, 'rel_id' => null];
        }
    }
    if ($withProperties) {
        $st = $conn->prepare("SELECT op.object_id, op.value_object_id, p.label FROM cmdb_object_properties op
                                JOIN cmdb_class_properties p ON p.id = op.property_id AND p.property_type = 'object_ref'
                               WHERE op.object_id IN ($ph) AND op.value_object_id IN ($ph)");
        $st->execute(array_merge($ids, $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
            if ((int)$e['object_id'] === (int)$e['value_object_id']) continue;
            $edges[] = ['from' => (int)$e['object_id'], 'to' => (int)$e['value_object_id'], 'kind' => 'property', 'label' => $e['label'], 'rel_id' => null];
        }
    }
    return ['nodes' => $nodes, 'edges' => $edges, 'truncated' => $truncated, 'depth' => $depth];
}
