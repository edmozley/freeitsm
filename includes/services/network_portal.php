<?php
/**
 * Network Mapper on the self-service portal (discussion #503 - stage 3 of the wiki page
 * Network-Mapper-Viewing-Design).
 *
 * IN PLAIN TERMS
 * --------------
 * One floor plan, kept up to date in one place, shown on the portal in different ways. A
 * "portal view" of a map says who it is for (everyone signed in to the portal, or chosen
 * companies and/or People groups - the News rule), which layers it shows, and which CMDB
 * details show when someone hovers over an object - including what is linked to it, one
 * step out. HR and managers get one view, all staff another, from the same diagram.
 *
 * THE RULES (each one applied HERE, on the server - the browser is only told what it may show)
 * ---------
 *  - OFF unless System -> Self-service portal -> "Show network maps" is ticked
 *    (self_service_maps, default off). Nothing appears on a portal by surprise.
 *  - A view belongs to the MAP, not a version: map_id is the first version of the chain, and
 *    the portal always draws the newest version (leafId()). A new version changes nothing.
 *  - Only the view's layers are sent, plus the background layers (always shown). A node,
 *    shape or connector on any other layer never reaches the browser.
 *  - An object that belongs to a company is shown only to people of that company; one with
 *    no company to everyone the view is for (decided 27 Dec 2026, on the design page).
 *    The same rule for linked items and for an object or record named in a property.
 *  - Hover shows the object's name and class, plus only the properties the view chose for
 *    that class - none chosen means the name only. Linked items are listed only for the
 *    classes the view ticks, with that class's chosen properties.
 *  - Nothing links back into the analyst screens: no Knowledge article ids, no CMDB links,
 *    no author names or branding (it can name analysts).
 *  - A map link on the plan is kept only when the target map has a view this person may
 *    see; it then opens that view.
 *  - The portal endpoints accept no writes. Views are changed only by an analyst with
 *    Network Mapper at Full access (NetworkMapperService::assertCanWrite).
 *
 * @wiki Network-Mapper-Portal-Developer-Guide
 */
require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../people.php';
require_once __DIR__ . '/../self_service_settings.php';
require_once __DIR__ . '/network_mapper.php';
require_once __DIR__ . '/../cmdb_record_refs.php';   // names for person / team / location ... properties

class NetworkPortalService
{
    const MAX_VIEWS_PER_MAP = 20;
    const LINKED_MAX = 12;      // linked items listed per object on hover
    const NAME_MAX = 100;

    // ======================================================================
    //  Switches and the chain
    // ======================================================================

    /** Are the tables there (Database Verification has run)? */
    public static function ready(PDO $conn): bool
    {
        try {
            $conn->query("SELECT 1 FROM network_diagram_portal_views LIMIT 1");
            $conn->query("SELECT 1 FROM network_diagram_portal_audiences LIMIT 1");
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Is "Show network maps" ticked in System -> Self-service portal? Fails closed. */
    public static function enabled(PDO $conn): bool
    {
        try {
            return !empty(selfServicePortalSettings($conn)['maps']);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The first version of the chain this diagram belongs to - the map's id. */
    public static function mapId(PDO $conn, int $diagramId): int
    {
        $st = $conn->prepare("SELECT parent_diagram_id FROM network_diagrams WHERE id = ?");
        $id = $diagramId;
        for ($i = 0; $i < 1000; $i++) {
            $st->execute([$id]);
            $p = $st->fetchColumn();
            if ($p === false) throw new ServiceError('not_found', 'not_found', 'Diagram not found.');
            if ($p === null) return $id;
            $id = (int)$p;
        }
        return $id;
    }

    /** The newest version of a map: follow the children down. */
    public static function leafId(PDO $conn, int $mapId): int
    {
        $st = $conn->prepare("SELECT id FROM network_diagrams WHERE parent_diagram_id = ? ORDER BY id LIMIT 1");
        $id = $mapId;
        for ($i = 0; $i < 1000; $i++) {
            $st->execute([$id]);
            $c = $st->fetchColumn();
            if ($c === false) return $id;
            $id = (int)$c;
        }
        return $id;
    }

    // ======================================================================
    //  The analyst side - the Portal dialog in the editor
    // ======================================================================

    /** Company scope in the platform's null-means-all, empty-means-none convention. */
    private static function audienceCompanyScope(PDO $conn, ActorContext $ctx): ?array
    {
        // UI scope comes from current grants: an all-access team's full id list
        // must not become a restricted audience. API keys keep their own narrow.
        $narrow = $ctx->source !== 'ui' ? $ctx->companyScope : null;
        return readerCompanyScope($conn, $ctx->actorId, $narrow);
    }

    /**
     * Visible, active People groups for both choices and save validation.
     * Provider NULL is global; any other provider is visible through its company.
     * Optional ids keep save lookups bounded without defining a second scope rule.
     */
    private static function audienceGroupChoices(PDO $conn, ActorContext $ctx, array $onlyIds = []): array
    {
        [$groupScope, $groupArgs] = peopleGroupScope($conn, $ctx->actorId, 'p');
        $sql = "SELECT g.id, g.display_name
                  FROM directory_groups g
                  JOIN auth_providers p ON p.id = g.provider_id
                 WHERE g.is_active = 1 $groupScope";
        $args = $groupArgs;
        if ($onlyIds) {
            $sql .= " AND g.id IN (" . implode(',', array_fill(0, count($onlyIds), '?')) . ")";
            $args = array_merge($args, array_values($onlyIds));
        }
        $st = $conn->prepare($sql . " ORDER BY g.display_name");
        $st->execute($args);
        return array_map(fn($g) => ['id' => (int)$g['id'], 'name' => $g['display_name']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Everything the Portal dialog needs for one map: its views, the companies and People
     * groups to choose from, the newest version's pages and layers, and the CMDB classes on it
     * with their properties.
     */
    public static function options(PDO $conn, ActorContext $ctx, int $diagramId): array
    {
        if (!self::ready($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification (System -> Database) to add the portal tables.');
        $mapId = self::mapId($conn, $diagramId);
        $leaf = self::leafId($conn, $mapId);

        $pages = [];
        $st = $conn->prepare("SELECT page_key, name FROM network_diagram_pages WHERE diagram_id = ? ORDER BY sort, page_key");
        $st->execute([$leaf]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $pages[] = ['page_key' => (int)$p['page_key'], 'name' => $p['name']];
        $layers = [];
        $st = $conn->prepare("SELECT * FROM network_diagram_layers WHERE diagram_id = ? ORDER BY page_key, sort, layer_key");
        $st->execute([$leaf]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $layers[] = ['page_key' => (int)$l['page_key'], 'layer_key' => (int)$l['layer_key'], 'name' => $l['name'], 'is_background' => !empty($l['is_background'])];
        }

        // The classes of the objects on the map, and their properties.
        $st = $conn->prepare("SELECT DISTINCT c.id, c.name FROM network_diagram_nodes n JOIN cmdb_objects o ON o.id = n.cmdb_object_id
                                JOIN cmdb_classes c ON c.id = o.class_id WHERE n.diagram_id = ? ORDER BY c.name");
        $st->execute([$leaf]);
        $classes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) $classes[(int)$c['id']] = ['id' => (int)$c['id'], 'name' => $c['name'], 'properties' => []];
        // ...and the classes those objects are linked to, for "list linked items of this kind".
        if ($classes) {
            $st = $conn->prepare("SELECT DISTINCT c.id, c.name FROM network_diagram_nodes n
                                    JOIN cmdb_object_relationships r ON r.from_object_id = n.cmdb_object_id OR r.to_object_id = n.cmdb_object_id
                                    JOIN cmdb_objects o ON o.id = IF(r.from_object_id = n.cmdb_object_id, r.to_object_id, r.from_object_id)
                                    JOIN cmdb_classes c ON c.id = o.class_id
                                   WHERE n.diagram_id = ?");
            $st->execute([$leaf]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (!isset($classes[(int)$c['id']])) $classes[(int)$c['id']] = ['id' => (int)$c['id'], 'name' => $c['name'], 'properties' => [], 'linked_only' => true];
            }
        }
        if ($classes) {
            $ids = array_keys($classes);
            $st = $conn->prepare("SELECT class_id, property_key, label FROM cmdb_class_properties WHERE class_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY display_order, label");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $classes[(int)$p['class_id']]['properties'][] = ['key' => $p['property_key'], 'label' => $p['label']];
            }
        }
        uasort($classes, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        $companies = [];
        try {
            // Null means every company; an empty list means none. Keep the existing
            // tenant-activity behavior and narrow only by the actor's company scope.
            $scope = self::audienceCompanyScope($conn, $ctx);
            $sql = "SELECT id, name FROM tenants";
            $args = [];
            if ($scope !== null) {
                if (!$scope) $sql .= " WHERE 1 = 0";
                else {
                    $sql .= " WHERE id IN (" . implode(',', array_fill(0, count($scope), '?')) . ")";
                    $args = array_values($scope);
                }
            }
            $st = $conn->prepare($sql . " ORDER BY name");
            $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) $companies[] = ['id' => (int)$t['id'], 'name' => $t['name']];
        } catch (Throwable $e) { /* no companies on this install */ }
        $groups = [];
        try {
            $groups = self::audienceGroupChoices($conn, $ctx);
        } catch (Throwable $e) { /* People groups not set up */ }

        return [
            'map_id' => $mapId, 'leaf_id' => $leaf, 'enabled' => self::enabled($conn),
            'views' => self::viewsOfMap($conn, $mapId),
            'pages' => $pages, 'layers' => $layers, 'classes' => array_values($classes),
            'companies' => $companies, 'groups' => $groups,
            'multi_company' => function_exists('isMultiTenant') ? isMultiTenant($conn) : count($companies) > 1,
            // PR #634: a company-limited analyst may not aim a view at everyone (saveView()
            // refuses it), so the dialog hides that choice instead of letting the save fail.
            'can_everyone' => self::audienceCompanyScope($conn, $ctx) === null,
        ];
    }

    /** The views of one map, with who each is for. */
    public static function viewsOfMap(PDO $conn, int $mapId): array
    {
        $st = $conn->prepare("SELECT * FROM network_diagram_portal_views WHERE map_id = ? ORDER BY sort, id");
        $st->execute([$mapId]);
        $views = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) $views[] = self::shapeView($conn, $v);
        return $views;
    }

    private static function shapeView(PDO $conn, array $v): array
    {
        $aud = $conn->prepare("SELECT audience_type, audience_id FROM network_diagram_portal_audiences WHERE view_id = ?");
        $aud->execute([(int)$v['id']]);
        $companies = []; $groups = [];
        foreach ($aud->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if ($a['audience_type'] === 'company') $companies[] = (int)$a['audience_id'];
            elseif ($a['audience_type'] === 'group') $groups[] = (int)$a['audience_id'];
        }
        $hover = json_decode((string)$v['hover'], true);
        return [
            'id' => (int)$v['id'], 'map_id' => (int)$v['map_id'], 'name' => $v['name'],
            'is_everyone' => (int)$v['is_everyone'] === 1, 'companies' => $companies, 'groups' => $groups,
            'layers' => self::layerList($v['layers']),
            'hover' => ['props' => (is_array($hover) && is_array($hover['props'] ?? null)) ? $hover['props'] : new stdClass(),
                        'linked' => (is_array($hover) && is_array($hover['linked'] ?? null)) ? array_values(array_map('intval', $hover['linked'])) : []],
        ];
    }

    /** ["page:layer", ...] from the stored JSON - only well-formed pairs. */
    private static function layerList($json): array
    {
        $in = json_decode((string)$json, true);
        $out = [];
        foreach (is_array($in) ? $in : [] as $k) {
            if (is_string($k) && preg_match('/^\d{1,9}:\d{1,9}$/', $k)) $out[] = $k;
        }
        return array_values(array_unique($out));
    }

    /**
     * Add (no id) or change (id) a view of the map this diagram belongs to. Returns the id.
     *
     * @param array $in  id?, name, is_everyone, companies[], groups[], layers["p:l"], hover{props{class_id:[keys]}, linked[class_ids]}
     */
    public static function saveView(PDO $conn, ActorContext $ctx, int $diagramId, array $in): int
    {
        NetworkMapperService::assertCanWrite($conn, $ctx);   // Read only Network Mapper never changes a view
        if (!self::ready($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification (System -> Database) to add the portal tables.');
        $mapId = self::mapId($conn, $diagramId);

        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the view a name.');
        if (mb_strlen($name) > self::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'A view name can be at most 100 characters.');
        $everyone = !empty($in['is_everyone']);

        $ids = fn($a) => array_values(array_unique(array_filter(array_map('intval', is_array($a) ? $a : []), fn($x) => $x > 0)));
        $companies = $ids($in['companies'] ?? []);
        $groups = $ids($in['groups'] ?? []);

        // News rule: a limited analyst must name at least one accessible company,
        // may not aim at everyone, and may not name a company outside that scope.
        $scope = self::audienceCompanyScope($conn, $ctx);
        if ($scope !== null && ($everyone || !$companies || array_diff($companies, $scope))) {
            throw new ServiceError('forbidden', 'forbidden', 'You cannot share this view with that audience.');
        }

        if ($companies) {
            $st = $conn->prepare("SELECT id FROM tenants WHERE id IN (" . implode(',', array_fill(0, count($companies), '?')) . ")");
            $st->execute($companies);
            $companies = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($groups) {
            // The save rule is the same visible, active set offered by options().
            // Unknown, inactive and provider-out-of-scope ids are refused rather
            // than silently dropped or distinguished in the error response.
            $visible = array_map('intval', array_column(self::audienceGroupChoices($conn, $ctx, $groups), 'id'));
            if (array_diff($groups, $visible)) {
                throw new ServiceError('forbidden', 'forbidden', 'You cannot share this view with that audience.');
            }
            $groups = array_values(array_intersect($groups, $visible));
        }
        if (!$everyone && !$companies && !$groups) {
            throw new ServiceError('validation', 'missing_field', 'Choose who the view is for: everyone, or at least one company or People group.');
        }

        $layers = self::layerList(json_encode($in['layers'] ?? []));
        // Keep only real content layers on the newest version. Background layers are
        // always included by payload() and cannot be the view's only chosen layer.
        $st = $conn->prepare("SELECT * FROM network_diagram_layers WHERE diagram_id = ?");
        $st->execute([self::leafId($conn, $mapId)]);
        $contentLayers = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if (empty($l['is_background'])) $contentLayers[(int)$l['page_key'] . ':' . (int)$l['layer_key']] = true;
        }
        $layers = array_values(array_filter($layers, fn($key) => isset($contentLayers[$key])));
        if (!$layers) throw new ServiceError('validation', 'missing_field', 'Choose at least one current content layer for this view.');

        // Details on hover: property keys must belong to their class; linked classes must exist.
        $props = [];
        foreach ((is_array($in['hover']['props'] ?? null) ? $in['hover']['props'] : []) as $classId => $keys) {
            $classId = (int)$classId;
            $keys = array_values(array_unique(array_filter(is_array($keys) ? $keys : [], fn($k) => is_string($k) && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $k))));
            if ($classId <= 0 || !$keys) continue;
            $st = $conn->prepare("SELECT property_key FROM cmdb_class_properties WHERE class_id = ? AND property_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
            $st->execute(array_merge([$classId], $keys));
            $ok = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($ok) $props[(string)$classId] = array_values(array_intersect($keys, $ok));   // keep the chosen order
        }
        $linked = $ids($in['hover']['linked'] ?? []);
        if ($linked) {
            $st = $conn->prepare("SELECT id FROM cmdb_classes WHERE id IN (" . implode(',', array_fill(0, count($linked), '?')) . ")");
            $st->execute($linked);
            $linked = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $hover = json_encode(['props' => $props ?: new stdClass(), 'linked' => $linked]);

        $id = (int)($in['id'] ?? 0);
        $conn->beginTransaction();
        try {
            if ($id > 0) {
                $st = $conn->prepare("SELECT map_id FROM network_diagram_portal_views WHERE id = ?");
                $st->execute([$id]);
                if ((int)$st->fetchColumn() !== $mapId) throw new ServiceError('not_found', 'not_found', 'That view is not on this map.');
                self::assertMayChange($conn, $ctx, $id);
                $conn->prepare("UPDATE network_diagram_portal_views SET name = ?, is_everyone = ?, layers = ?, hover = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
                     ->execute([$name, $everyone ? 1 : 0, json_encode($layers), $hover, $id]);
            } else {
                $n = $conn->prepare("SELECT COUNT(*) FROM network_diagram_portal_views WHERE map_id = ?");
                $n->execute([$mapId]);
                if ((int)$n->fetchColumn() >= self::MAX_VIEWS_PER_MAP) throw new ServiceError('validation', 'too_many', 'A map can have at most 20 portal views.');
                $conn->prepare("INSERT INTO network_diagram_portal_views (map_id, name, is_everyone, layers, hover, sort, created_by_analyst_id, created_datetime, updated_datetime)
                                VALUES (?, ?, ?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                     ->execute([$mapId, $name, $everyone ? 1 : 0, json_encode($layers), $hover, $ctx->actorId > 0 ? $ctx->actorId : null]);
                $id = (int)$conn->lastInsertId();
            }
            $conn->prepare("DELETE FROM network_diagram_portal_audiences WHERE view_id = ?")->execute([$id]);
            if (!$everyone) {
                $ins = $conn->prepare("INSERT INTO network_diagram_portal_audiences (view_id, audience_type, audience_id) VALUES (?, ?, ?)");
                foreach ($companies as $c) $ins->execute([$id, 'company', $c]);
                foreach ($groups as $g) $ins->execute([$id, 'group', $g]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        return $id;
    }

    public static function deleteView(PDO $conn, ActorContext $ctx, int $viewId): void
    {
        NetworkMapperService::assertCanWrite($conn, $ctx);
        if (!self::ready($conn)) return;
        self::assertMayChange($conn, $ctx, $viewId);
        $conn->prepare("DELETE FROM network_diagram_portal_audiences WHERE view_id = ?")->execute([$viewId]);
        $conn->prepare("DELETE FROM network_diagram_portal_views WHERE id = ?")->execute([$viewId]);
    }

    /**
     * May this analyst change or delete a view that is already saved? An all-company analyst
     * may change any. A company-limited analyst may change only a view aimed wholly inside
     * their own companies and visible, active People groups - the same tests saveView() puts
     * to the new audience, put to the stored one (News does the company half through canAim()).
     * TRAP: without this, a limited analyst could re-aim or delete a view another analyst
     * made for everyone, another company, or an out-of-scope People group (PR #634 follow-up).
     */
    private static function assertMayChange(PDO $conn, ActorContext $ctx, int $viewId): void
    {
        $scope = self::audienceCompanyScope($conn, $ctx);
        if ($scope === null) return;
        $st = $conn->prepare("SELECT is_everyone FROM network_diagram_portal_views WHERE id = ?");
        $st->execute([$viewId]);
        $everyone = $st->fetchColumn();
        if ($everyone === false) return;   // nothing there - the caller's own check answers it
        $st = $conn->prepare("SELECT audience_id FROM network_diagram_portal_audiences WHERE view_id = ? AND audience_type = 'company'");
        $st->execute([$viewId]);
        $companies = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ((int)$everyone === 1 || !$companies || array_diff($companies, $scope)) {
            throw new ServiceError('forbidden', 'forbidden', 'You cannot change a view shared beyond the companies you work with.');
        }
        $st = $conn->prepare("SELECT audience_id FROM network_diagram_portal_audiences WHERE view_id = ? AND audience_type = 'group'");
        $st->execute([$viewId]);
        $groups = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($groups) {
            // The stored audience gets the same visible/active group check as a new one.
            // Checking only companies would let a limited analyst re-aim or delete a view
            // that also names another company's People group.
            $visible = array_map('intval', array_column(self::audienceGroupChoices($conn, $ctx, $groups), 'id'));
            if (array_diff($groups, $visible)) {
                throw new ServiceError('forbidden', 'forbidden', 'You cannot change a view shared beyond the companies you work with.');
            }
        }
    }

    /**
     * Removes the views of these diagram ids (called when a whole map is deleted - the foreign
     * key does the same once Database Verification has added it).
     */
    public static function forgetMaps(PDO $conn, array $diagramIds): void
    {
        if (!$diagramIds || !self::ready($conn)) return;
        $ph = implode(',', array_fill(0, count($diagramIds), '?'));
        $conn->prepare("DELETE a FROM network_diagram_portal_audiences a JOIN network_diagram_portal_views v ON v.id = a.view_id WHERE v.map_id IN ($ph)")->execute(array_values($diagramIds));
        $conn->prepare("DELETE FROM network_diagram_portal_views WHERE map_id IN ($ph)")->execute(array_values($diagramIds));
    }

    // ======================================================================
    //  The portal side
    // ======================================================================

    /**
     * SQL: may person $u see view $v? Everyone, or - like News - in one of its companies (when
     * it names any) AND in one of its People groups (when it names any).
     */
    public static function audienceSql(string $v = 'v', string $u = 'u', int $defaultTenant = 1): string
    {
        return "($v.is_everyone = 1 OR ("
             . "(NOT EXISTS (SELECT 1 FROM network_diagram_portal_audiences ac WHERE ac.view_id = $v.id AND ac.audience_type = 'company')"
             . "  OR EXISTS (SELECT 1 FROM network_diagram_portal_audiences ac WHERE ac.view_id = $v.id AND ac.audience_type = 'company' AND ac.audience_id = COALESCE($u.tenant_id, $defaultTenant)))"
             . " AND (NOT EXISTS (SELECT 1 FROM network_diagram_portal_audiences ag WHERE ag.view_id = $v.id AND ag.audience_type = 'group')"
             . "  OR EXISTS (SELECT 1 FROM network_diagram_portal_audiences ag JOIN directory_group_members gm ON gm.group_id = ag.audience_id"
             . "             WHERE ag.view_id = $v.id AND ag.audience_type = 'group' AND gm.user_id = $u.id))"
             . "))";
    }

    /** The views this person may open: [{id, name, map_title}], or [] when switched off. */
    public static function viewsForUser(PDO $conn, int $userId): array
    {
        if ($userId <= 0 || !self::enabled($conn) || !self::ready($conn)) return [];
        $st = $conn->prepare("SELECT v.id, v.name, v.map_id FROM network_diagram_portal_views v JOIN users u ON u.id = ? AND u.is_active = 1
                               WHERE " . self::audienceSql('v', 'u', getDefaultTenantId($conn)) . " ORDER BY v.sort, v.name, v.id");
        $st->execute([$userId]);
        $out = [];
        $title = $conn->prepare("SELECT title, updated_datetime FROM network_diagrams WHERE id = ?");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $title->execute([self::leafId($conn, (int)$v['map_id'])]);
            $d = $title->fetch(PDO::FETCH_ASSOC);
            if (!$d) continue;
            $out[] = ['id' => (int)$v['id'], 'name' => $v['name'], 'map_title' => $d['title'], 'map_id' => (int)$v['map_id']];
        }
        return $out;
    }

    /** One view, if this person may open it - otherwise not_found (never "forbidden": it says nothing about what exists). */
    public static function viewForUser(PDO $conn, int $userId, int $viewId): array
    {
        if ($userId > 0 && self::enabled($conn) && self::ready($conn)) {
            $st = $conn->prepare("SELECT v.* FROM network_diagram_portal_views v JOIN users u ON u.id = ? AND u.is_active = 1
                                   WHERE v.id = ? AND " . self::audienceSql('v', 'u', getDefaultTenantId($conn)));
            $st->execute([$userId, $viewId]);
            $v = $st->fetch(PDO::FETCH_ASSOC);
            if ($v) return self::shapeView($conn, $v);
        }
        throw new ServiceError('not_found', 'not_found', 'That map is not available.');
    }

    /** The person's company (for the object rule), never null. */
    private static function userTenant(PDO $conn, int $userId): int
    {
        $st = $conn->prepare("SELECT tenant_id FROM users WHERE id = ?");
        $st->execute([$userId]);
        $t = $st->fetchColumn();
        return ($t === false || $t === null) ? (int)getDefaultTenantId($conn) : (int)$t;
    }

    /**
     * The map as this person may see it through this view: the same shape as the editor's
     * get_diagram.php (so the editor's renderer draws it, presenting), filtered on the server.
     */
    public static function payload(PDO $conn, int $userId, int $viewId): array
    {
        $view = self::viewForUser($conn, $userId, $viewId);
        $leaf = self::leafId($conn, $view['map_id']);
        $tenant = self::userTenant($conn, $userId);

        $st = $conn->prepare("SELECT id, title, paper_size, paper_orientation, updated_datetime FROM network_diagrams WHERE id = ?");
        $st->execute([$leaf]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) throw new ServiceError('not_found', 'not_found', 'That map is not available.');
        // No author, no version, and no header/footer branding: its tokens can name analysts.
        $diagram = ['id' => (int)$d['id'], 'parent_diagram_id' => null, 'title' => $d['title'], 'description' => '', 'version_label' => '',
                    'author_name' => '', 'created_datetime' => null, 'updated_datetime' => $d['updated_datetime'],
                    'paper_size' => $d['paper_size'], 'paper_orientation' => $d['paper_orientation'],
                    'header_left' => '', 'header_center' => '', 'header_right' => '', 'footer_left' => '', 'footer_center' => '', 'footer_right' => '',
                    'child_count' => 0, 'is_current' => true, 'portal_view' => $view['id'], 'portal_view_name' => $view['name']];

        // Layers: the view's, plus every background layer. Pages: those with a layer to show.
        $allowed = array_flip($view['layers']);
        $layers = [];
        $st = $conn->prepare("SELECT * FROM network_diagram_layers WHERE diagram_id = ? ORDER BY page_key, sort, layer_key");
        $st->execute([$leaf]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $key = (int)$l['page_key'] . ':' . (int)$l['layer_key'];
            $bg = !empty($l['is_background']);
            if (!$bg && !isset($allowed[$key])) continue;
            $layers[$key] = ['page_key' => (int)$l['page_key'], 'layer_key' => (int)$l['layer_key'], 'name' => $l['name'], 'sort' => (int)$l['sort'],
                             // Portal is read-only: content stays interactive for hover/map links; backgrounds stay locked.
                             'visible' => true, 'locked' => $bg, 'is_background' => $bg];
        }
        $pageHas = [];
        foreach ($layers as $l) if (!$l['is_background']) $pageHas[$l['page_key']] = true;
        $layers = array_filter($layers, fn($l) => isset($pageHas[$l['page_key']]));   // a page with only its background is not shown
        $pages = [];
        $st = $conn->prepare("SELECT page_key, name, sort FROM network_diagram_pages WHERE diagram_id = ? ORDER BY sort, page_key");
        $st->execute([$leaf]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (isset($pageHas[(int)$p['page_key']])) $pages[] = ['page_key' => (int)$p['page_key'], 'name' => $p['name'], 'sort' => (int)$p['sort']];
        }
        $onLayer = fn(array $r) => isset($layers[(int)$r['page_key'] . ':' . (int)$r['layer_key']]);
        $objectOk = fn($t) => $t === null || (int)$t === $tenant;

        // Nodes.
        $st = $conn->prepare(
            "SELECT n.id, n.cmdb_object_id, n.x, n.y, n.size, n.icon_override, n.colour_override, n.w, n.h, n.style, n.page_key, n.layer_key, n.group_key,
                    o.name, o.is_planned, o.tenant_id, c.id AS class_id, c.name AS class_name, i.icon_key AS class_icon
               FROM network_diagram_nodes n
               JOIN cmdb_objects o ON o.id = n.cmdb_object_id
               JOIN cmdb_classes c ON c.id = o.class_id
          LEFT JOIN cmdb_icons i ON i.id = c.icon_id
              WHERE n.diagram_id = ? ORDER BY n.id");
        $st->execute([$leaf]);
        $nodes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
            if (!$onLayer($n) || !$objectOk($n['tenant_id'])) continue;
            $nodes[] = ['id' => (int)$n['id'], 'cmdb_object_id' => (int)$n['cmdb_object_id'], 'x' => (int)$n['x'], 'y' => (int)$n['y'],
                        'size' => $n['size'], 'icon_override' => $n['icon_override'], 'colour_override' => $n['colour_override'],
                        'w' => $n['w'] !== null ? (int)$n['w'] : null, 'h' => $n['h'] !== null ? (int)$n['h'] : null,
                        'style' => $n['style'] !== null ? (json_decode($n['style'], true) ?: null) : null,
                        'page_key' => (int)$n['page_key'], 'layer_key' => (int)$n['layer_key'], 'group_key' => $n['group_key'],
                        'article_id' => null, 'name' => $n['name'], 'is_planned' => (int)$n['is_planned'] === 1,
                        'class_id' => (int)$n['class_id'], 'class_name' => $n['class_name'], 'class_icon' => $n['class_icon']];
        }

        // Shapes.
        $shapes = [];
        try {
            $st = $conn->prepare("SELECT id, shape_type, x, y, w, h, rotation, text, style, layer, z, icon_id, page_key, layer_key, group_key, uid
                                    FROM network_diagram_shapes WHERE diagram_id = ? ORDER BY z, id");
            $st->execute([$leaf]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
                if (!$onLayer($s)) continue;
                foreach (['id', 'x', 'y', 'w', 'h', 'rotation', 'z', 'page_key', 'layer_key'] as $k) $s[$k] = (int)$s[$k];
                $s['style'] = $s['style'] !== null ? (json_decode($s['style'], true) ?: null) : null;
                $s['icon_id'] = $s['icon_id'] !== null ? (int)$s['icon_id'] : null;
                $s['article_id'] = null;
                $shapes[] = $s;
            }
        } catch (PDOException $e) { $shapes = []; }

        // Connectors: only between two things that are shown.
        $nodeIds = array_flip(array_column($nodes, 'id'));
        $shapeUids = array_flip(array_filter(array_column($shapes, 'uid')));
        $connectors = [];
        $st = $conn->prepare("SELECT * FROM network_diagram_connectors WHERE diagram_id = ? ORDER BY id");
        $st->execute([$leaf]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $fromOk = $c['from_node_id'] !== null ? isset($nodeIds[(int)$c['from_node_id']]) : (!empty($c['from_shape_uid']) && isset($shapeUids[$c['from_shape_uid']]));
            $toOk   = $c['to_node_id'] !== null ? isset($nodeIds[(int)$c['to_node_id']]) : (!empty($c['to_shape_uid']) && isset($shapeUids[$c['to_shape_uid']]));
            if (!$fromOk || !$toOk) continue;
            if (isset($c['page_key'], $c['layer_key']) && !$onLayer($c)) continue;
            $c['id'] = (int)$c['id'];
            $c['from_node_id'] = $c['from_node_id'] !== null ? (int)$c['from_node_id'] : null;
            $c['to_node_id'] = $c['to_node_id'] !== null ? (int)$c['to_node_id'] : null;
            $c['style'] = isset($c['style']) && $c['style'] !== null ? (json_decode($c['style'], true) ?: null) : null;
            $c['cmdb_relationship_id'] = null;
            unset($c['diagram_id'], $c['is_demo']);
            $connectors[] = $c;
        }

        // Map links: kept only when the target map has a view this person may open.
        $mine = [];
        foreach (self::viewsForUser($conn, $userId) as $v) {
            if (!isset($mine[$v['map_id']])) $mine[$v['map_id']] = $v;   // the first of that map's views
        }
        $links = [];
        $resolve = function (array &$it) use ($conn, $mine, &$links) {
            if (!is_array($it['style']) || empty($it['style']['mapLink'])) return;
            $target = (int)$it['style']['mapLink'];
            $map = 0;
            try { $map = self::mapId($conn, $target); } catch (Throwable $e) { $map = 0; }
            if ($map && isset($mine[$map])) {
                $links[$target] = ['view_id' => $mine[$map]['id'], 'title' => $mine[$map]['map_title']];
            } else {
                unset($it['style']['mapLink']);
                if (!$it['style']) $it['style'] = null;
            }
        };
        foreach ($nodes as &$n) $resolve($n);
        unset($n);
        foreach ($shapes as &$s) $resolve($s);
        unset($s);

        return [
            'diagram' => $diagram, 'nodes' => $nodes, 'connectors' => $connectors, 'shapes' => $shapes,
            'pages' => $pages, 'layers' => array_values($layers),
            'articles' => ['related' => [], 'titles' => new stdClass(), 'states' => new stdClass()], 'can_read_knowledge' => false,
            'hover' => self::hover($conn, $view, $nodes, $tenant) ?: new stdClass(),
            'map_links' => $links ?: new stdClass(),
        ];
    }

    /**
     * Hover details for the objects shown: [object_id => {props: [...], linked: [{name, class_name, verb, props}]}].
     * Only the properties the view chose for the class, and linked items of the classes it ticked.
     */
    private static function hover(PDO $conn, array $view, array $nodes, int $tenant): array
    {
        $props = is_array($view['hover']['props']) ? $view['hover']['props'] : (array)$view['hover']['props'];
        $linkedClasses = array_flip($view['hover']['linked']);
        $out = [];
        $objClass = [];
        foreach ($nodes as $n) $objClass[$n['cmdb_object_id']] = $n['class_id'];
        foreach ($objClass as $objId => $classId) {
            $entry = ['props' => self::propsFor($conn, $objId, $props[(string)$classId] ?? [], $tenant), 'linked' => []];
            if ($linkedClasses) {
                $st = $conn->prepare(
                    "SELECT o.id, o.name, o.class_id, c.name AS class_name, o.tenant_id, rt.verb, rt.inverse_verb, (r.from_object_id = ?) AS outgoing
                       FROM cmdb_object_relationships r
                       JOIN cmdb_relationship_types rt ON rt.id = r.relationship_type_id
                       JOIN cmdb_objects o ON o.id = IF(r.from_object_id = ?, r.to_object_id, r.from_object_id)
                       JOIN cmdb_classes c ON c.id = o.class_id
                      WHERE (r.from_object_id = ? OR r.to_object_id = ?)
                   ORDER BY c.name, o.name");
                $st->execute([$objId, $objId, $objId, $objId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    if (!isset($linkedClasses[(int)$o['class_id']])) continue;
                    if ($o['tenant_id'] !== null && (int)$o['tenant_id'] !== $tenant) continue;
                    if (count($entry['linked']) >= self::LINKED_MAX) { $entry['more'] = true; break; }
                    $entry['linked'][] = ['name' => $o['name'], 'class_name' => $o['class_name'],
                                          'verb' => (int)$o['outgoing'] === 1 ? $o['verb'] : ($o['inverse_verb'] ?: $o['verb']),
                                          'props' => self::propsFor($conn, (int)$o['id'], $props[(string)$o['class_id']] ?? [], $tenant)];
                }
            }
            $out[(string)$objId] = $entry;
        }
        return $out;
    }

    /** The chosen properties of one object, shaped for the editor's renderPropertyValue() - with no ids or links. */
    private static function propsFor(PDO $conn, int $objectId, array $keys, int $tenant): array
    {
        if (!$keys) return [];
        $st = $conn->prepare(
            "SELECT p.id, p.property_key, p.label, p.property_type, op.value_text, op.value_number, op.value_date, op.value_boolean, op.value_object_id,
                    " . (function_exists('cmdbRecordRefsReady') && cmdbRecordRefsReady($conn) ? 'op.value_ref_id' : 'NULL AS value_ref_id') . ",
                    refo.name AS ref_name, refo.tenant_id AS ref_tenant, refoc.name AS ref_class
               FROM cmdb_objects o
               JOIN cmdb_class_properties p ON p.class_id = o.class_id
          LEFT JOIN cmdb_object_properties op ON op.object_id = o.id AND op.property_id = p.id
          LEFT JOIN cmdb_objects refo ON refo.id = op.value_object_id
          LEFT JOIN cmdb_classes refoc ON refoc.id = refo.class_id
              WHERE o.id = ? AND p.property_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
        $st->execute(array_merge([$objectId], array_values($keys)));
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[$r['property_key']] = $r;
        $options = [];
        if ($rows) {
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            $o = $conn->prepare("SELECT property_id, option_value, colour FROM cmdb_class_property_options WHERE property_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY display_order, id");
            $o->execute(array_values($ids));
            foreach ($o->fetchAll(PDO::FETCH_ASSOC) as $x) $options[(int)$x['property_id']][] = ['value' => $x['option_value'], 'colour' => $x['colour']];
        }
        $out = [];
        foreach ($keys as $k) {   // the order the view chose
            if (!isset($rows[$k])) continue;
            $r = $rows[$k];
            $e = ['property_key' => $k, 'label' => $r['label'], 'property_type' => $r['property_type'], 'value' => null, 'options' => $options[(int)$r['id']] ?? []];
            switch ($r['property_type']) {
                case 'text': case 'dropdown': $e['value'] = $r['value_text']; break;
                case 'number':  $e['value'] = $r['value_number'] !== null ? (float)$r['value_number'] : null; break;
                case 'date':    $e['value'] = $r['value_date']; break;
                case 'boolean': $e['value'] = $r['value_boolean'] !== null ? ((int)$r['value_boolean'] === 1) : null; break;
                case 'object_ref':
                    if ($r['value_object_id'] !== null && ($r['ref_tenant'] === null || (int)$r['ref_tenant'] === $tenant)) {
                        $e['value'] = 1;   // not the id - the portal never links into the CMDB
                        $e['value_object'] = ['name' => $r['ref_name'], 'class_name' => $r['ref_class']];
                    }
                    break;
                default:
                    if (function_exists('cmdbIsRecordType') && cmdbIsRecordType($r['property_type']) && $r['value_ref_id'] !== null) {
                        $info = cmdbRecordResolve($conn, $r['property_type'], [(int)$r['value_ref_id']], [$tenant]);
                        $one = $info[(int)$r['value_ref_id']] ?? null;
                        if ($one && ($one['state'] ?? '') !== 'hidden' && !empty($one['name'])) {
                            $e['value'] = 1;
                            $e['value_record'] = ['name' => $one['name'], 'state' => $one['state'] ?? 'ok'];
                        }
                    }
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * A picture from My images or an icon set, for a shape this person may see through this
     * view - or null. Pictures are only ever served for a shape on a layer the view shows.
     */
    public static function iconFor(PDO $conn, int $userId, int $viewId, int $iconId): ?array
    {
        $p = self::payload($conn, $userId, $viewId);
        foreach ($p['shapes'] as $s) {
            if ((int)($s['icon_id'] ?? 0) === $iconId) {
                require_once __DIR__ . '/network_icons.php';
                return NetworkIconService::iconData($conn, $iconId);
            }
        }
        return null;
    }
}
