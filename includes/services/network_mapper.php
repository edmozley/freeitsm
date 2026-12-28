<?php
/**
 * NetworkMapperService — the shared write rules for network diagrams: create,
 * full-contents save (metadata + nodes + connectors replace), delete
 * (leaf/chain) and version fork.
 *
 * Shared by the UI endpoints (api/network-mapper/*.php) and the REST API
 * (api/v1/resources/network_mapper.php). Each caller passes an ActorContext +
 * canonical input; this layer validates + writes and returns the affected id(s)
 * or throws ServiceError. It never emits HTTP.
 *
 * SCOPE: the diagram-level writes (create / save / delete / version) that are
 * duplicated between the UI and API. The API's *incremental* node/connector
 * endpoints (POST/PATCH/DELETE .../nodes|connectors) are API-only (no UI twin)
 * and keep their own handlers in the resource — this service is not involved.
 *
 * Canonical behaviour = the API resource's: writes are leaf-only (a version
 * with children is frozen — 409), the full-replace validates every node
 * (cmdb_object_id exists, size/icon valid) and every connector (endpoints
 * resolvable, no self-link, line_style valid, relationship id / 'auto'), and
 * nodes without coordinates auto-place. The raw UI's save_diagram.php was loose
 * (it silently skipped invalid rows); the UI now adopts the strict validation.
 *
 * Property/branding input shapes: the service reads the API's canonical forms
 * (nested `branding.{band}.{slot}`, node `ref` + connector `from_ref/to_ref`);
 * the UI adapter maps its flat branding keys + node-id refs onto them.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';   // CMDB objects on a diagram are company-scoped
require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
require_once __DIR__ . '/network_articles.php';   // GH #433: links to Knowledge articles

class NetworkMapperService
{
    // Discussion #503: 'marker' is a small coloured dot instead of the icon, for a floor plan.
    const NODE_SIZES  = ['small' => 40, 'medium' => 56, 'large' => 80, 'marker' => 16];
    const LINE_STYLES = ['solid', 'dashed', 'dotted'];

    // ======================================================================
    //  Diagrams
    // ======================================================================

    /**
     * Discussion #503: an analyst with Network Mapper at Read only (System -> Modules) may open,
     * present and export a diagram but never change one. The endpoints refuse them first
     * (requireModuleWriteJson); this is the backstop, so the REST API, the CMDB impact diagram
     * and anything added later refuse alike. Actor 0 (a system caller) is never read only.
     *
     * TRAP: every public write in this service calls this first - a new write that does not is a
     * hole in Read only, and tests/network-mapper-read-only.php checks each one.
     */
    public static function assertCanWrite(PDO $conn, ActorContext $ctx): void
    {
        if ($ctx->actorId > 0 && function_exists('analystModuleLevel') && analystModuleLevel($conn, $ctx->actorId, 'network-mapper') === 'read') {
            throw new ServiceError('forbidden', 'read_only',
                function_exists('t') ? t('common.module_read_only') : 'You have read-only access to this module.');
        }
    }

    /**
     * Create a new diagram (v1 of a chain), optionally with contents. Returns the id.
     *
     * @param array $in  title (required), description, version_label, paper_size, paper_orientation, branding, nodes, connectors
     */
    public static function createDiagram(PDO $conn, ActorContext $ctx, array $in): int
    {
        self::assertCanWrite($conn, $ctx);
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') {
            throw new ServiceError('validation', 'missing_field', "'title' is required.");
        }
        [$paperSize, $paperOrientation] = self::validatePaper($in, null);

        // GH #433: which article links this save may keep (see NetworkArticleService::allowedForSave).
        $articles = NetworkArticleService::allowedForSave($conn, (int)$ctx->actorId, 0, array_merge(
            array_map(fn($x) => is_array($x) ? (int)($x['article_id'] ?? 0) : 0, is_array($in['nodes'] ?? null) ? $in['nodes'] : []),
            array_map(fn($x) => is_array($x) ? (int)($x['article_id'] ?? 0) : 0, is_array($in['shapes'] ?? null) ? $in['shapes'] : [])));
        $conn->beginTransaction();
        try {
            $conn->prepare(
                "INSERT INTO network_diagrams
                 (parent_diagram_id, title, description, version_label, created_by_analyst_id,
                  paper_size, paper_orientation,
                  header_left, header_center, header_right, footer_left, footer_center, footer_right,
                  created_datetime, updated_datetime)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([
                $title,
                ($v = trim((string)($in['description'] ?? ''))) !== '' ? $v : null,
                ($v = trim((string)($in['version_label'] ?? 'v1'))) !== '' ? substr($v, 0, 50) : null,
                $ctx->actorId,
                $paperSize,
                $paperOrientation,
                self::brandingSlot($in, 'header', 'left', null),
                self::brandingSlot($in, 'header', 'center', null),
                self::brandingSlot($in, 'header', 'right', null),
                self::brandingSlot($in, 'footer', 'left', null),
                self::brandingSlot($in, 'footer', 'center', null),
                self::brandingSlot($in, 'footer', 'right', null),
            ]);
            $diagramId = (int)$conn->lastInsertId();

            if ((isset($in['nodes']) && is_array($in['nodes'])) || (isset($in['connectors']) && is_array($in['connectors']))) {
                self::replaceContents($conn, $ctx, $diagramId, $in['nodes'] ?? [], $in['connectors'] ?? [], $articles);
            }
            if (isset($in['shapes']) && is_array($in['shapes'])) {
                self::replaceShapes($conn, $diagramId, $in['shapes'], $articles);   // GH #433
            }
            if (isset($in['pages']) && is_array($in['pages'])) {
                self::replacePages($conn, $diagramId, $in['pages'], $in['layers'] ?? []);
            }
            $conn->commit();
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        WorkflowEngine::emitCrud('network_diagram', 'created', $diagramId, $title);
        return $diagramId;
    }

    /**
     * Save a diagram: partial metadata; sending nodes/connectors replaces BOTH sets. Returns the id.
     *
     * @param int $diagramId  the diagram (current version) to save
     * @param array $in  any of title, description, version_label, paper_*, branding; nodes and/or connectors replace both sets
     */
    public static function saveDiagram(PDO $conn, ActorContext $ctx, int $diagramId, array $in): int
    {
        self::assertCanWrite($conn, $ctx);
        $current = self::loadDiagram($conn, $diagramId);        // 404 if gone
        self::requireLeaf($current);                            // 409 on frozen versions
        if (!array_diff_key($in, ['id' => true])) {
            throw new ServiceError('validation', 'missing_field', 'No fields to update.');
        }

        $title = array_key_exists('title', $in) ? trim((string)$in['title']) : $current['title'];
        if ($title === '') {
            throw new ServiceError('validation', 'invalid_field', "'title' cannot be empty.");
        }
        [$paperSize, $paperOrientation] = self::validatePaper($in, $current);

        // GH #433: which article links this save may keep (see NetworkArticleService::allowedForSave).
        $articles = NetworkArticleService::allowedForSave($conn, (int)$ctx->actorId, $diagramId, array_merge(
            array_map(fn($x) => is_array($x) ? (int)($x['article_id'] ?? 0) : 0, is_array($in['nodes'] ?? null) ? $in['nodes'] : []),
            array_map(fn($x) => is_array($x) ? (int)($x['article_id'] ?? 0) : 0, is_array($in['shapes'] ?? null) ? $in['shapes'] : [])));
        $conn->beginTransaction();
        try {
            $conn->prepare(
                "UPDATE network_diagrams
                 SET title = ?, description = ?, version_label = ?, paper_size = ?, paper_orientation = ?,
                     header_left = ?, header_center = ?, header_right = ?,
                     footer_left = ?, footer_center = ?, footer_right = ?,
                     updated_datetime = UTC_TIMESTAMP()
                 WHERE id = ?"
            )->execute([
                $title,
                array_key_exists('description', $in)
                    ? (($v = trim((string)($in['description'] ?? ''))) !== '' ? $v : null)
                    : $current['description'],
                array_key_exists('version_label', $in)
                    ? (($v = trim((string)($in['version_label'] ?? ''))) !== '' ? substr($v, 0, 50) : null)
                    : $current['version_label'],
                $paperSize,
                $paperOrientation,
                self::brandingSlot($in, 'header', 'left',   $current['header_left']),
                self::brandingSlot($in, 'header', 'center', $current['header_center']),
                self::brandingSlot($in, 'header', 'right',  $current['header_right']),
                self::brandingSlot($in, 'footer', 'left',   $current['footer_left']),
                self::brandingSlot($in, 'footer', 'center', $current['footer_center']),
                self::brandingSlot($in, 'footer', 'right',  $current['footer_right']),
                $diagramId,
            ]);

            if ((isset($in['nodes']) && is_array($in['nodes'])) || (isset($in['connectors']) && is_array($in['connectors']))) {
                self::replaceContents($conn, $ctx, $diagramId, $in['nodes'] ?? [], $in['connectors'] ?? [], $articles);
            }
            // GH #433: shapes are replaced only when the caller sends them, so an API
            // caller that only knows about nodes and connectors never wipes them.
            if (isset($in['shapes']) && is_array($in['shapes'])) {
                self::replaceShapes($conn, $diagramId, $in['shapes'], $articles);
            }
            // GH #433: pages and their layers, when the caller sends them.
            if (isset($in['pages']) && is_array($in['pages'])) {
                self::replacePages($conn, $diagramId, $in['pages'], is_array($in['layers'] ?? null) ? $in['layers'] : []);
            }
            $conn->commit();
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        WorkflowEngine::emitCrud('network_diagram', 'updated', $diagramId, $title);
        return $diagramId;
    }

    /**
     * Delete a diagram version (leaf-only) or the whole chain. Returns ['id','versions_deleted'].
     *
     * @param int $diagramId  the diagram version to delete
     * @param bool $chain  true to delete every version, false for this (leaf) version only
     */
    public static function deleteDiagram(PDO $conn, ActorContext $ctx, int $diagramId, bool $chain = false): array
    {
        self::assertCanWrite($conn, $ctx);
        $diagram = self::loadDiagram($conn, $diagramId);
        if (!$chain && (int)$diagram['child_count'] > 0) {
            throw new ServiceError('conflict', 'conflict', 'This version has newer versions after it — deleting it would corrupt the chain. Delete the current (leaf) version, or pass ?chain=true to delete the whole chain.');
        }
        $ids = $chain ? self::chainIds($conn, $diagramId) : [$diagramId];
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $conn->beginTransaction();
        try {
            $conn->prepare("DELETE FROM network_diagram_connectors WHERE diagram_id IN ($ph)")->execute($ids);
            $conn->prepare("DELETE FROM network_diagram_nodes WHERE diagram_id IN ($ph)")->execute($ids);
            $conn->prepare("DELETE FROM network_diagram_shapes WHERE diagram_id IN ($ph)")->execute($ids);   // GH #433
            $conn->prepare("DELETE FROM network_diagram_layers WHERE diagram_id IN ($ph)")->execute($ids);
            $conn->prepare("DELETE FROM network_diagram_pages WHERE diagram_id IN ($ph)")->execute($ids);
            // Discussion #503: a map's portal views go with its first version (the foreign key does the same).
            require_once __DIR__ . '/network_portal.php';
            NetworkPortalService::forgetMaps($conn, $ids);
            foreach (array_reverse($ids) as $id) {
                $conn->prepare("DELETE FROM network_diagrams WHERE id = ?")->execute([$id]);
            }
            $conn->commit();
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        WorkflowEngine::emitCrud('network_diagram', 'deleted', $diagramId, $diagram['title'] ?? null);
        return ['id' => $diagramId, 'versions_deleted' => count($ids)];
    }

    /**
     * Fork the leaf into a new version (clones nodes, connectors, shapes, pages, layers and
     * Knowledge links forward). Returns the new id.
     *
     * @param int $parentId  the current (leaf) version to copy forward
     * @param array $in  optional title, description and version_label for the new version; the rest is copied
     */
    public static function createVersion(PDO $conn, ActorContext $ctx, int $parentId, array $in): int
    {
        self::assertCanWrite($conn, $ctx);
        $parent = self::loadDiagram($conn, $parentId);          // 404 if gone (incl. a 0/absent parent)
        self::requireLeaf($parent);

        $title = trim((string)($in['title'] ?? '')) ?: $parent['title'];
        $conn->beginTransaction();
        try {
            $conn->prepare(
                "INSERT INTO network_diagrams
                 (parent_diagram_id, title, description, version_label, created_by_analyst_id,
                  paper_size, paper_orientation,
                  header_left, header_center, header_right, footer_left, footer_center, footer_right,
                  created_datetime, updated_datetime)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([
                $parentId,
                $title,
                array_key_exists('description', $in)
                    ? (($v = trim((string)($in['description'] ?? ''))) !== '' ? $v : null)
                    : $parent['description'],
                array_key_exists('version_label', $in)
                    ? (($v = trim((string)($in['version_label'] ?? ''))) !== '' ? substr($v, 0, 50) : null)
                    : $parent['version_label'],
                $ctx->actorId,
                $parent['paper_size'], $parent['paper_orientation'],
                $parent['header_left'], $parent['header_center'], $parent['header_right'],
                $parent['footer_left'], $parent['footer_center'], $parent['footer_right'],
            ]);
            $newId = (int)$conn->lastInsertId();

            $nodeMap = [];
            $nodes = $conn->prepare("SELECT * FROM network_diagram_nodes WHERE diagram_id = ? ORDER BY id");
            $nodes->execute([$parentId]);
            $insertNode = $conn->prepare(
                "INSERT INTO network_diagram_nodes (diagram_id, cmdb_object_id, x, y, size, icon_override, colour_override, w, h, style, page_key, layer_key, group_key, article_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($nodes->fetchAll(PDO::FETCH_ASSOC) as $n) {
                // GH #433: colour, box size, style, page and layer travel into the new version too.
                $insertNode->execute([$newId, (int)$n['cmdb_object_id'], (int)$n['x'], (int)$n['y'], $n['size'], $n['icon_override'],
                                      $n['colour_override'] ?? null, $n['w'] ?? null, $n['h'] ?? null, $n['style'] ?? null,
                                      (int)($n['page_key'] ?? 0), (int)($n['layer_key'] ?? 0), $n['group_key'] ?? null,
                                      isset($n['article_id']) ? (int)$n['article_id'] : null]);
                $nodeMap[(int)$n['id']] = (int)$conn->lastInsertId();
            }
            $conns = $conn->prepare("SELECT * FROM network_diagram_connectors WHERE diagram_id = ? ORDER BY id");
            $conns->execute([$parentId]);
            $insertConn = $conn->prepare(
                "INSERT INTO network_diagram_connectors (diagram_id, from_node_id, to_node_id, from_shape_uid, to_shape_uid, cmdb_relationship_id, label, line_style, style)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($conns->fetchAll(PDO::FETCH_ASSOC) as $k) {
                // GH #433: either end may be a shape (uid, unchanged in the copy) instead of a node.
                $insertConn->execute([
                    $newId,
                    $k['from_node_id'] !== null ? ($nodeMap[(int)$k['from_node_id']] ?? null) : null,
                    $k['to_node_id'] !== null ? ($nodeMap[(int)$k['to_node_id']] ?? null) : null,
                    $k['from_shape_uid'] ?? null, $k['to_shape_uid'] ?? null,
                    $k['cmdb_relationship_id'] !== null ? (int)$k['cmdb_relationship_id'] : null,
                    $k['label'], $k['line_style'], $k['style'] ?? null,
                ]);
            }
            // GH #433: and the freestanding shapes.
            $conn->prepare(
                "INSERT INTO network_diagram_shapes (diagram_id, shape_type, x, y, w, h, rotation, text, style, layer, z, icon_id, page_key, layer_key, group_key, uid, article_id)
                 SELECT ?, shape_type, x, y, w, h, rotation, text, style, layer, z, icon_id, page_key, layer_key, group_key, uid, article_id FROM network_diagram_shapes WHERE diagram_id = ? ORDER BY id"
            )->execute([$newId, $parentId]);
            // ...and the pages and layers they sit on.
            $conn->prepare("INSERT INTO network_diagram_pages (diagram_id, page_key, name, sort) SELECT ?, page_key, name, sort FROM network_diagram_pages WHERE diagram_id = ?")
                 ->execute([$newId, $parentId]);
            $bgCol = self::backgroundReady($conn) ? ', is_background' : '';   // discussion #434
            $conn->prepare("INSERT INTO network_diagram_layers (diagram_id, page_key, layer_key, name, sort, visible, locked$bgCol)
                            SELECT ?, page_key, layer_key, name, sort, visible, locked$bgCol FROM network_diagram_layers WHERE diagram_id = ?")
                 ->execute([$newId, $parentId]);
            NetworkArticleService::copyRelated($conn, $parentId, $newId);   // GH #433: related articles
            $conn->commit();
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        WorkflowEngine::emitCrud('network_diagram', 'created', $newId, $title);
        return $newId;
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /**
     * Loads one diagram with a count of its newer versions; throws not found when it does not exist.
     *
     * @param int $diagramId  the diagram to load
     */
    private static function loadDiagram(PDO $conn, int $diagramId): array
    {
        $stmt = $conn->prepare(
            "SELECT d.*,
                    (SELECT COUNT(*) FROM network_diagrams c WHERE c.parent_diagram_id = d.id) AS child_count
             FROM network_diagrams d WHERE d.id = ?"
        );
        $stmt->execute([$diagramId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('not_found', 'not_found', 'Diagram not found.');
        }
        return $row;
    }

    /**
     * Throws when the diagram is a historical version, which is read-only.
     *
     * @param array $diagram  the diagram row from loadDiagram(), with child_count
     */
    private static function requireLeaf(array $diagram): void
    {
        if ((int)$diagram['child_count'] > 0) {
            throw new ServiceError('conflict', 'conflict', 'This is a historical version (read-only). Edit the current version — find it via GET /network-diagrams/{id}/versions.');
        }
    }

    /**
     * The whole version chain containing $diagramId: root first.
     *
     * @param int $diagramId  any version in the chain
     */
    private static function chainIds(PDO $conn, int $diagramId): array
    {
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

    /**
     * paper_size / paper_orientation whitelists.
     *
     * @param array $in  the request fields; paper_size and paper_orientation, '' or null meaning none
     * @param ?array $current  the stored diagram for keys not sent, or null on create
     */
    private static function validatePaper(array $in, ?array $current): array
    {
        $sizes = ['A4', 'A3', 'A2', 'Letter', 'Tabloid'];
        $size = array_key_exists('paper_size', $in)
            ? (($v = trim((string)($in['paper_size'] ?? ''))) !== '' ? $v : null)
            : ($current['paper_size'] ?? null);
        if ($size !== null && !in_array($size, $sizes, true)) {
            throw new ServiceError('validation', 'invalid_field', "Unknown paper_size '{$size}'. Valid: " . implode(', ', $sizes) . ' (null = no paper overlay).');
        }
        $orientation = array_key_exists('paper_orientation', $in)
            ? (($v = trim((string)($in['paper_orientation'] ?? ''))) !== '' ? $v : null)
            : ($current['paper_orientation'] ?? null);
        if ($orientation !== null && !in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new ServiceError('validation', 'invalid_field', "paper_orientation must be 'portrait' or 'landscape'.");
        }
        return [$size, $orientation];
    }

    /**
     * Read a branding slot from in.branding.{band}.{slot}. NULL = inherit, '' = explicit blank.
     *
     * @param array $in  the request fields; the value is read from branding.<band>.<slot>
     * @param string $band  'header' or 'footer'
     * @param string $slot  'left', 'center' or 'right'
     * @param ?string $current  the stored value, kept when the slot is not sent
     */
    private static function brandingSlot(array $in, string $band, string $slot, ?string $current): ?string
    {
        if (!isset($in['branding']) || !is_array($in['branding'])
            || !isset($in['branding'][$band]) || !is_array($in['branding'][$band])
            || !array_key_exists($slot, $in['branding'][$band])) {
            return $current;
        }
        $v = $in['branding'][$band][$slot];
        return $v === null ? null : substr((string)$v, 0, 200);
    }

    /**
     * Full contents replace (delete + reinsert; ref-based connector wiring, strict validation).
     *
     * @param int $diagramId  the diagram whose nodes and connectors are replaced
     * @param array $nodesIn  [{cmdb_object_id, x?, y?, size?, icon_override?, colour_override?, w?, h?, style?, page_key?, layer_key?, group_key?, article_id?, ref?}] - nodes with no x/y are placed automatically
     * @param array $connectorsIn  [{from_ref | from_object_id | from_shape_uid, to_ref | to_object_id | to_shape_uid, cmdb_relationship_id?, label?, line_style?, style?}]
     */
    private static function replaceContents(PDO $conn, ActorContext $ctx, int $diagramId, array $nodesIn, array $connectorsIn, array $articles = []): void
    {
        $conn->prepare("DELETE FROM network_diagram_connectors WHERE diagram_id = ?")->execute([$diagramId]);
        $conn->prepare("DELETE FROM network_diagram_nodes WHERE diagram_id = ?")->execute([$diagramId]);

        $place = null;
        $refMap = [];
        $objectMap = [];
        $insertNode = $conn->prepare(
            "INSERT INTO network_diagram_nodes (diagram_id, cmdb_object_id, x, y, size, icon_override, colour_override, w, h, style, page_key, layer_key, group_key, article_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach (array_values($nodesIn) as $i => $n) {
            if (!is_array($n)) {
                throw new ServiceError('validation', 'invalid_field', "nodes[{$i}] must be an object.");
            }
            [$objectId, $x, $y, $size, $icon, $ref, $colour, $w, $h] = self::validateNodeInput($conn, $ctx, $n, $i);
            $style = self::sanitiseStyle($n['style'] ?? null);   // GH #433
            if ($x === null || $y === null) {
                if ($place === null) {
                    $place = self::autoPlacer($conn, $diagramId);
                }
                [$ax, $ay] = $place();
                $x = $x ?? $ax;
                $y = $y ?? $ay;
            }
            $insertNode->execute([$diagramId, $objectId, $x, $y, $size, $icon, $colour, $w, $h, $style,
                                  self::keyOf($n['page_key'] ?? 0), self::keyOf($n['layer_key'] ?? 0), self::groupOf($n['group_key'] ?? null),
                                  isset($articles[(int)($n['article_id'] ?? 0)]) ? (int)$n['article_id'] : null]);   // GH #433
            $newId = (int)$conn->lastInsertId();
            if ($ref !== null) {
                $refMap[$ref] = $newId;
            }
            $objectMap[$objectId][] = $newId;
        }

        $insertConn = $conn->prepare(
            "INSERT INTO network_diagram_connectors (diagram_id, from_node_id, to_node_id, from_shape_uid, to_shape_uid, cmdb_relationship_id, label, line_style, style)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach (array_values($connectorsIn) as $i => $k) {
            if (!is_array($k)) {
                throw new ServiceError('validation', 'invalid_field', "connectors[{$i}] must be an object.");
            }
            // GH #433: an end may be a shape, named by its uid.
            $uidOf = function (string $prefix) use ($k): ?string {
                $u = isset($k["{$prefix}_shape_uid"]) ? trim((string)$k["{$prefix}_shape_uid"]) : '';
                return preg_match('/^[A-Za-z0-9_-]{1,20}$/', $u) ? $u : null;
            };
            $resolve = function (string $prefix) use ($k, $refMap, $objectMap, $i): int {
                if (isset($k["{$prefix}_ref"]) && $k["{$prefix}_ref"] !== '') {
                    $ref = (string)$k["{$prefix}_ref"];
                    if (!isset($refMap[$ref])) {
                        throw new ServiceError('validation', 'invalid_field', "connectors[{$i}]: '{$prefix}_ref' \"{$ref}\" doesn't match any node's 'ref' in this payload.");
                    }
                    return $refMap[$ref];
                }
                if (isset($k["{$prefix}_object_id"]) && (int)$k["{$prefix}_object_id"] > 0) {
                    $objectId = (int)$k["{$prefix}_object_id"];
                    $nodeIds = $objectMap[$objectId] ?? [];
                    if (count($nodeIds) === 0) {
                        throw new ServiceError('validation', 'invalid_field', "connectors[{$i}]: object {$objectId} isn't among the nodes in this payload.");
                    }
                    if (count($nodeIds) > 1) {
                        throw new ServiceError('validation', 'invalid_field', "connectors[{$i}]: object {$objectId} appears " . count($nodeIds) . " times — use '{$prefix}_ref' instead.");
                    }
                    return $nodeIds[0];
                }
                throw new ServiceError('validation', 'missing_field', "connectors[{$i}]: needs '{$prefix}_ref' or '{$prefix}_object_id'.");
            };
            $fromUid = $uidOf('from');
            $toUid   = $uidOf('to');
            $fromId = $fromUid === null ? $resolve('from') : null;
            $toId   = $toUid === null ? $resolve('to') : null;
            if (($fromId !== null && $fromId === $toId) || ($fromUid !== null && $fromUid === $toUid)) {
                throw new ServiceError('validation', 'invalid_field', "connectors[{$i}]: cannot connect something to itself.");
            }
            // A CMDB relationship only ever stands between two nodes.
            $relId = ($fromId !== null && $toId !== null) ? self::resolveRelationshipId($conn, $k['cmdb_relationship_id'] ?? null, $fromId, $toId) : null;
            $insertConn->execute([
                $diagramId, $fromId, $toId, $fromUid, $toUid, $relId,
                ($v = trim((string)($k['label'] ?? ''))) !== '' ? substr($v, 0, 255) : null,
                self::validateLineStyle(trim((string)($k['line_style'] ?? 'solid')) ?: 'solid'),
                self::sanitiseConnectorStyle($k['style'] ?? null),
            ]);
        }
    }

    /**
     * GH #433: replaces a diagram's freestanding shapes. Each shape: shape_type (a key of the
     * shape library - lower-case letters, digits and _; an unknown key draws as a rectangle),
     * x, y, w, h, rotation, text, style (see sanitiseStyle), layer back|front, z.
     *
     * @param int $diagramId  the diagram whose shapes are replaced
     * @param array $shapesIn  the new list (untrusted)
     */
    private static function replaceShapes(PDO $conn, int $diagramId, array $shapesIn, array $articles = []): void
    {
        $conn->prepare("DELETE FROM network_diagram_shapes WHERE diagram_id = ?")->execute([$diagramId]);
        $insert = $conn->prepare(
            "INSERT INTO network_diagram_shapes (diagram_id, shape_type, x, y, w, h, rotation, text, style, layer, z, icon_id, page_key, layer_key, group_key, uid, article_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        // icon_id must name an icon that exists - anything else saves as no icon.
        $iconIds = array_values(array_unique(array_filter(array_map(fn($s) => is_array($s) ? (int)($s['icon_id'] ?? 0) : 0, $shapesIn))));
        $knownIcons = [];
        if ($iconIds) {
            try {
                $ph = implode(',', array_fill(0, count($iconIds), '?'));
                $q = $conn->prepare("SELECT id FROM network_icon_library_icons WHERE id IN ($ph)");
                $q->execute($iconIds);
                $knownIcons = array_flip(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
            } catch (PDOException $e) {
                $knownIcons = [];
            }
        }
        $int = function ($v, int $min, int $max, int $default) {
            if ($v === null || $v === '' || !is_numeric($v)) return $default;
            return max($min, min($max, (int)round((float)$v)));
        };
        if (count($shapesIn) > 2000) {
            throw new ServiceError('validation', 'invalid_field', 'A diagram can have at most 2000 shapes.');
        }
        foreach (array_values($shapesIn) as $i => $s) {
            if (!is_array($s)) {
                throw new ServiceError('validation', 'invalid_field', "shapes[{$i}] must be an object.");
            }
            $type = strtolower(trim((string)($s['shape_type'] ?? '')));
            if (!preg_match('/^[a-z0-9_]{1,40}$/', $type)) {
                throw new ServiceError('validation', 'invalid_field', "shapes[{$i}]: 'shape_type' is missing or not a shape key.");
            }
            $text = isset($s['text']) ? (string)$s['text'] : '';
            $text = mb_substr(str_replace("\r\n", "\n", $text), 0, 4000);
            $layer = (($s['layer'] ?? 'back') === 'front') ? 'front' : 'back';
            $insert->execute([
                $diagramId, $type,
                $int($s['x'] ?? 0, -10000, 20000, 0),
                $int($s['y'] ?? 0, -10000, 20000, 0),
                $int($s['w'] ?? 120, 10, 5000, 120),
                $int($s['h'] ?? 80, 10, 5000, 80),
                $int($s['rotation'] ?? 0, -360, 360, 0),
                trim($text) !== '' ? $text : null,
                self::sanitiseStyle($s['style'] ?? null),
                $layer,
                $int($s['z'] ?? 0, -100000, 100000, 0),
                isset($knownIcons[(int)($s['icon_id'] ?? 0)]) ? (int)$s['icon_id'] : null,
                self::keyOf($s['page_key'] ?? 0),
                self::keyOf($s['layer_key'] ?? 0),
                self::groupOf($s['group_key'] ?? null),
                (is_string($s['uid'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $s['uid'])) ? $s['uid'] : null,
                isset($articles[(int)($s['article_id'] ?? 0)]) ? (int)$s['article_id'] : null,   // GH #433
            ]);
        }
    }

    /**
     * GH #433: a connector's look - colour (#rrggbb), width (0.5-12), arrowStart / arrowEnd (none,
     * arrow, open, diamond, circle) and routing (straight, elbow, curved). Unknown keys and bad
     * values are dropped. Returns JSON, or null when nothing is left.
     *
     * @param mixed $in  an array, a JSON string, or null
     */
    public static function sanitiseConnectorStyle($in): ?string
    {
        if (is_string($in)) $in = json_decode($in, true);
        if (!is_array($in)) return null;
        $out = [];
        if (isset($in['colour']) && is_string($in['colour']) && preg_match('/^#[0-9a-fA-F]{6}$/', $in['colour'])) $out['colour'] = strtolower($in['colour']);
        if (isset($in['width']) && is_numeric($in['width']) && (float)$in['width'] >= 0.5 && (float)$in['width'] <= 12) $out['width'] = round((float)$in['width'], 1);
        foreach (['arrowStart', 'arrowEnd'] as $k) {
            if (isset($in[$k]) && in_array($in[$k], ['none', 'arrow', 'open', 'diamond', 'circle'], true)) $out[$k] = $in[$k];
        }
        if (isset($in['routing']) && in_array($in['routing'], ['straight', 'elbow', 'curved'], true)) $out['routing'] = $in['routing'];
        return $out ? json_encode($out) : null;
    }

    /** GH #433: a group key - letters, digits, _ and -, up to 40; anything else is no group. */
    public static function groupOf($v): ?string
    {
        $v = is_string($v) ? trim($v) : '';
        return preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v) ? $v : null;
    }

    /** GH #433: a page or layer key - a small whole number, 0 when missing or odd. */
    public static function keyOf($v): int
    {
        return (is_numeric($v) && (int)$v >= 0 && (int)$v <= 100000) ? (int)$v : 0;
    }

    /**
     * GH #433: replaces a diagram's pages and their layers. pages: [{page_key, name, sort}];
     * layers: [{page_key, layer_key, name, sort, visible, locked, is_background}]. At least one
     * page; a layer for a page that is not in the list is dropped. Names are trimmed to 100
     * characters. Only the first is_background layer on a page keeps it (discussion #434).
     *
     * @param int $diagramId  the diagram
     * @param array $pagesIn  the pages (untrusted)
     * @param array $layersIn  the layers (untrusted)
     */
    private static function replacePages(PDO $conn, int $diagramId, array $pagesIn, array $layersIn): void
    {
        $pages = [];
        foreach (array_values($pagesIn) as $i => $p) {
            if (!is_array($p)) continue;
            $key = self::keyOf($p['page_key'] ?? $i);
            if (isset($pages[$key])) continue;
            $name = mb_substr(trim((string)($p['name'] ?? '')), 0, 100);
            $pages[$key] = [$name !== '' ? $name : 'Page ' . ($i + 1), (int)($p['sort'] ?? $i)];
        }
        if (!$pages) {
            throw new ServiceError('validation', 'invalid_field', 'A diagram needs at least one page.');
        }
        if (count($pages) > 200) {
            throw new ServiceError('validation', 'invalid_field', 'A diagram can have at most 200 pages.');
        }
        $conn->prepare("DELETE FROM network_diagram_layers WHERE diagram_id = ?")->execute([$diagramId]);
        $conn->prepare("DELETE FROM network_diagram_pages WHERE diagram_id = ?")->execute([$diagramId]);
        $insP = $conn->prepare("INSERT INTO network_diagram_pages (diagram_id, page_key, name, sort) VALUES (?, ?, ?, ?)");
        foreach ($pages as $key => [$name, $sort]) {
            $insP->execute([$diagramId, $key, $name, $sort]);
        }
        // Discussion #434: is_background, once Database Verification has added it - at most one per page.
        $bgReady = self::backgroundReady($conn);
        $insL = $conn->prepare("INSERT INTO network_diagram_layers (diagram_id, page_key, layer_key, name, sort, visible, locked"
                             . ($bgReady ? ', is_background' : '') . ") VALUES (?, ?, ?, ?, ?, ?, ?" . ($bgReady ? ', ?' : '') . ")");
        $seen = [];
        $bgPage = [];
        foreach (array_values($layersIn) as $i => $l) {
            if (!is_array($l)) continue;
            $pk = self::keyOf($l['page_key'] ?? 0);
            $lk = self::keyOf($l['layer_key'] ?? 0);
            if (!isset($pages[$pk]) || isset($seen["$pk:$lk"])) continue;
            $seen["$pk:$lk"] = true;
            $name = mb_substr(trim((string)($l['name'] ?? '')), 0, 100);
            $vals = [$diagramId, $pk, $lk, $name !== '' ? $name : 'Layer ' . ($lk + 1), (int)($l['sort'] ?? $i),
                     !isset($l['visible']) || $l['visible'] ? 1 : 0, !empty($l['locked']) ? 1 : 0];
            if ($bgReady) {
                $bg = !empty($l['is_background']) && !isset($bgPage[$pk]);
                if ($bg) { $bgPage[$pk] = true; $vals[6] = 1; }   // a background is always saved locked
                $vals[] = $bg ? 1 : 0;
            }
            $insL->execute($vals);
        }
    }

    /** Discussion #434: whether network_diagram_layers.is_background exists yet (Database Verification adds it). */
    public static function backgroundReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { $conn->query("SELECT is_background FROM network_diagram_layers LIMIT 0"); $ready = true; }
            catch (Throwable) { $ready = false; }
        }
        return $ready;
    }

    /**
     * GH #433: the style JSON a node or shape may carry, reduced to known keys with sane values.
     * Anything unknown or out of range is dropped rather than refused, so an old or hand-written
     * style never blocks a save. Returns the JSON string, or null when nothing is left.
     *
     * @param mixed $in  an array, a JSON string, or null
     */
    public static function sanitiseStyle($in): ?string
    {
        if (is_string($in)) {
            $in = json_decode($in, true);
        }
        if (!is_array($in)) return null;
        $enums = [
            'fill'        => ['none', 'solid', 'gradient'],
            'gradientDir' => ['down', 'right', 'diag', 'radial'],
            'stroke'      => ['none', 'solid', 'dashed', 'dotted'],
            'font'        => ['sans', 'serif', 'mono', 'arial', 'verdana', 'tahoma', 'trebuchet', 'georgia', 'times', 'courier', 'comic'],
            'align'       => ['left', 'center', 'right'],
            'valign'      => ['top', 'middle', 'bottom'],
            // Discussion #503: where a node's name goes - under the icon (the default), moved
            // somewhere of its own (labelDx / labelDy from the node, joined by a line) or hidden.
            'label'       => ['below', 'moved', 'hidden'],
        ];
        $colours = ['fillColour', 'fillColour2', 'strokeColour', 'fontColour'];
        $numbers = ['strokeWidth' => [0, 20], 'opacity' => [0, 100], 'rounded' => [0, 500], 'fontSize' => [6, 96],
                    'labelDx' => [-5000, 5000], 'labelDy' => [-5000, 5000],
                    // Discussion #503: the diagram this node or shape opens when clicked while presenting
                    // (any version of it - the click opens that map's current version). Kept in the
                    // style so a new version and the REST API carry it with no new column; a map that
                    // has since been deleted just says so when clicked.
                    'mapLink' => [1, 2147483647]];
        $bools = ['shadow', 'bold', 'italic', 'underline'];
        $out = [];
        foreach ($enums as $k => $allowed) {
            if (isset($in[$k]) && in_array($in[$k], $allowed, true)) $out[$k] = $in[$k];
        }
        foreach ($colours as $k) {
            if (isset($in[$k]) && is_string($in[$k]) && preg_match('/^#[0-9a-fA-F]{6}$/', $in[$k])) $out[$k] = strtolower($in[$k]);
        }
        foreach ($numbers as $k => [$min, $max]) {
            if (isset($in[$k]) && is_numeric($in[$k])) {
                $v = (float)$in[$k];
                if ($v >= $min && $v <= $max) $out[$k] = $k === 'strokeWidth' ? round($v, 1) : (int)round($v);
            }
        }
        foreach ($bools as $k) {
            if (isset($in[$k]) && is_bool($in[$k])) $out[$k] = $in[$k];
        }
        return $out ? json_encode($out) : null;
    }

    /**
     * Validate one node input row. Returns [objectId, x|null, y|null, size, icon, ref, colour|null, w|null, h|null].
     *
     * @param array $n  one node from the request
     * @param int $index  its position in the nodes list, for error messages
     */
    private static function validateNodeInput(PDO $conn, ActorContext $ctx, array $n, int $index): array
    {
        $objectId = isset($n['cmdb_object_id']) ? (int)$n['cmdb_object_id'] : 0;
        if ($objectId <= 0) {
            throw new ServiceError('validation', 'missing_field', "nodes[{$index}]: 'cmdb_object_id' is required.");
        }
        self::validateObjectExists($conn, $ctx, $objectId);
        $size = self::validateSize(trim((string)($n['size'] ?? 'medium')) ?: 'medium');
        $icon = null;
        if (isset($n['icon_override']) && $n['icon_override'] !== null && trim((string)$n['icon_override']) !== '') {
            $icon = self::validateIcon($conn, trim((string)$n['icon_override']));
        }
        $hasX = array_key_exists('x', $n) && $n['x'] !== null && $n['x'] !== '';
        $hasY = array_key_exists('y', $n) && $n['y'] !== null && $n['y'] !== '';
        // GH #433: a node's own colour and box size - all optional, NULL = the normal look.
        $colour = null;
        if (isset($n['colour_override']) && trim((string)$n['colour_override']) !== '') {
            $colour = strtolower(trim((string)$n['colour_override']));
            if (!preg_match('/^#[0-9a-f]{6}$/', $colour)) {
                throw new ServiceError('validation', 'invalid_field', "nodes[{$index}]: 'colour_override' must be a colour like #2563eb.");
            }
        }
        $dim = function (string $k) use ($n, $index): ?int {
            if (!isset($n[$k]) || $n[$k] === '') return null;
            $v = (int)$n[$k];
            if ($v < 20 || $v > 2000) {
                throw new ServiceError('validation', 'invalid_field', "nodes[{$index}]: '{$k}' must be between 20 and 2000.");
            }
            return $v;
        };
        return [
            $objectId,
            $hasX ? (int)$n['x'] : null,
            $hasY ? (int)$n['y'] : null,
            $size,
            $icon,
            isset($n['ref']) ? (string)$n['ref'] : null,
            $colour,
            $dim('w'),
            $dim('h'),
        ];
    }

    /**
     * A function that hands out positions for new nodes, in columns of eight to the right
     * of what is already on the diagram.
     *
     * @param int $diagramId  the diagram whose existing nodes the new ones go to the right of
     */
    private static function autoPlacer(PDO $conn, int $diagramId): callable
    {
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

    /**
     * The CMDB relationship a connector stands for: null, 'auto' (any relationship between
     * the two nodes' CIs) or a validated id.
     *
     * @param mixed $raw  the connector's cmdb_relationship_id: null or '' for none, 'auto' to find one, or an id
     * @param int $fromNodeId  the connector's start node (network_diagram_nodes.id)
     * @param int $toNodeId  the connector's end node
     */
    private static function resolveRelationshipId(PDO $conn, $raw, int $fromNodeId, int $toNodeId): ?int
    {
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
            throw new ServiceError('validation', 'invalid_field', "cmdb_relationship_id {$relId} is not a relationship between these two objects.");
        }
        return $relId;
    }

    /**
     * Throws unless the CI exists and is in a company the actor can reach.
     *
     * @param int $objectId  the CI a node places
     */
    private static function validateObjectExists(PDO $conn, ActorContext $ctx, int $objectId): void
    {
        $stmt = $conn->prepare("SELECT tenant_id FROM cmdb_objects WHERE id = ?");
        $stmt->execute([$objectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ServiceError('validation', 'invalid_field', "Unknown cmdb_object_id: {$objectId}");
        }
        // Multi-tenancy: a CI can only be dropped onto a diagram by someone who
        // can reach it. The pickers are scoped, but this is the write path they
        // feed — without the check a raw id would still plant another company's
        // CI on a canvas, where get_diagram.php would then render its name.
        // Same wording as the not-found case so it reveals nothing either way.
        if ($ctx->companyScope !== null) {
            $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
            if (!in_array($tid, $ctx->companyScope, true)) {
                throw new ServiceError('validation', 'invalid_field', "Unknown cmdb_object_id: {$objectId}");
            }
        }
    }

    /**
     * Validates a node size against NODE_SIZES.
     *
     * @param string $size  a NODE_SIZES key: 'small', 'medium', 'large' or 'marker'
     */
    private static function validateSize(string $size): string
    {
        if (!isset(self::NODE_SIZES[$size])) {
            throw new ServiceError('validation', 'invalid_field', "Unknown size '{$size}'. Valid: " . implode(', ', array_keys(self::NODE_SIZES)) . '.');
        }
        return $size;
    }

    /**
     * Validates a connector line style against LINE_STYLES.
     *
     * @param string $style  'solid', 'dashed' or 'dotted'
     */
    private static function validateLineStyle(string $style): string
    {
        if (!in_array($style, self::LINE_STYLES, true)) {
            throw new ServiceError('validation', 'invalid_field', "Unknown line_style '{$style}'. Valid: " . implode(', ', self::LINE_STYLES) . '.');
        }
        return $style;
    }

    /**
     * Validates an icon key against cmdb_icons.
     *
     * @param string $iconKey  a cmdb_icons icon_key
     */
    private static function validateIcon(PDO $conn, string $iconKey): string
    {
        $stmt = $conn->prepare("SELECT 1 FROM cmdb_icons WHERE icon_key = ?");
        $stmt->execute([$iconKey]);
        if (!$stmt->fetchColumn()) {
            throw new ServiceError('validation', 'invalid_field', "Unknown icon key '{$iconKey}'. See GET /cmdb-icons.");
        }
        return $iconKey;
    }
}
