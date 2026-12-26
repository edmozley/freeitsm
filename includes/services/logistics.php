<?php
/**
 * LogisticsService - the Logistics module (#554, wiki Asset-Logistics-Design, stage 1).
 *
 * A SHIPMENT is one consignment with one tracking reference (agreed with @srinivasansanthosh):
 * In (coming into the organisation), Out (leaving it - to a person, a supplier, a repairer) or
 * Transfer (between two FreeITSM Locations). It carries assets, a courier (a Supplier) and one
 * of its services (with a public tracking-page pattern), a purpose, and a state.
 *
 * THE RULES THIS FILE KEEPS
 *  - The ONLY writer of the logistics_* tables; screens and the API come through here.
 *  - A state has a fixed MEANING the module acts on (draft, ready, in_transit, delivered,
 *    received, exception, closed, cancelled), so states can be renamed and added to.
 *  - COURIER-DELIVERED, RECEIVED and ACKNOWLEDGED are three different things (the request):
 *    "delivered" changes nothing on the assets; "received" does.
 *  - THE LOCK: while a shipment is under way (LOCKED meanings) its assets cannot be changed -
 *    status, location, holder - except by Logistics itself or someone with the override
 *    permission, which is recorded on the shipment. AssetsService asks assertAssetFree().
 *  - ON RECEIPT, NEVER ON DISPATCH (agreed 21 Dec): reaching a "received" state, ONCE
 *    (received_applied): To a Location -> the asset's Location becomes it (only then - a
 *    shipment to a person or address leaves the Location alone); To a person -> the asset is
 *    assigned to them. Each state may also set the assets' status (asset_status_id).
 *  - An asset is in one open shipment at a time. A shipment is closed only when nothing is
 *    outstanding: not in exception, received when its To is a Location, acknowledged when its
 *    purpose needs it. A shipment that has left (in transit or later) cannot be cancelled -
 *    a problem after that is an exception, not a cancellation (the request).
 *  - Company scope: a shipment belongs to a company; its assets, people and Locations must be
 *    that company's.
 *
 * @wiki Logistics-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../record_locations.php';

final class LogisticsService
{
    public const DIRECTIONS = ['in', 'out', 'transfer'];
    public const ENDS = ['location', 'person', 'address'];
    public const MODES = ['door_pickup', 'courier_dropoff', 'office', 'handover'];
    public const MEANINGS = ['draft', 'ready', 'in_transit', 'delivered', 'received', 'exception', 'closed', 'cancelled'];
    /** The shipment has the asset: no change to it elsewhere until the shipment closes. */
    public const LOCKED = ['in_transit', 'delivered', 'received', 'exception'];
    /** Meanings the shipment may still be cancelled from - nothing has left yet. */
    public const CANCELLABLE = ['draft', 'ready'];
    /** Meanings in which assets may be added or taken out. */
    public const EDITABLE = ['draft', 'ready'];
    public const LIST_LIMIT = 1000;

    /** Has Database Verification made the tables? Every screen says so rather than failing. */
    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $conn->query("SELECT 1 FROM logistics_shipment_assets LIMIT 0");
                $conn->query("SELECT 1 FROM logistics_audit LIMIT 0");
                $ready = true;
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** SHP-00042 - what people say and type. */
    public static function reference(int $id): string
    {
        return 'SHP-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
    }

    /** The company the analyst is working in - the switcher's choice. */
    public static function tenantFor(PDO $conn, ActorContext $ctx): int
    {
        return getActiveTenantId($conn, $ctx->actorId > 0 ? $ctx->actorId : null);
    }

    // ====================================================================
    //  Settings: couriers' services, purposes, states
    // ====================================================================

    /**
     * Which suppliers are couriers: those whose Supplier type is ticked in Logistics -> Settings ->
     * Couriers' services (system_settings, a JSON list of supplier_types ids). Database
     * Verification makes one "Courier" type and ticks it, once (api/system/db_verify.php).
     * TRAP: by id, never by the type's name - a team renames its types (no typed config).
     */
    public const SETTING_COURIER_TYPES = 'logistics_courier_supplier_types';

    public static function courierTypeIds(PDO $conn): array
    {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([self::SETTING_COURIER_TYPES]);
        $v = json_decode((string)$st->fetchColumn(), true);
        return is_array($v) ? array_values(array_unique(array_filter(array_map('intval', $v)))) : [];
    }

    /** Tick the supplier types that are couriers (only types that exist are kept). */
    public static function saveCourierTypes(PDO $conn, ActorContext $ctx, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids) {
            $st = $conn->prepare("SELECT id FROM supplier_types WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            sort($ids);
        }
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
             ->execute([self::SETTING_COURIER_TYPES, json_encode($ids)]);
        return $ids;
    }

    /**
     * The suppliers offered as the courier of a service: those of a courier type, plus any that
     * already has a service (so editing an older one never loses its courier). When no supplier
     * is of a courier type yet, every active supplier - the list is never empty.
     * Returns ['suppliers' => [{id, name}], 'filtered' => bool].
     */
    public static function courierSuppliers(PDO $conn): array
    {
        $types = self::courierTypeIds($conn);
        $name = "COALESCE(NULLIF(trading_name, ''), legal_name)";
        if ($types) {
            $in = implode(',', array_fill(0, count($types), '?'));
            $st = $conn->prepare("SELECT id, $name AS name FROM suppliers
                                   WHERE (is_active = 1 AND supplier_type_id IN ($in))
                                      OR id IN (SELECT supplier_id FROM logistics_services)
                                   ORDER BY name LIMIT 2000");
            $st->execute($types);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $typed = $conn->prepare("SELECT COUNT(*) FROM suppliers WHERE is_active = 1 AND supplier_type_id IN ($in)");
            $typed->execute($types);
            if ((int)$typed->fetchColumn() > 0) {
                return ['suppliers' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $rows), 'filtered' => true];
            }
        }
        $rows = $conn->query("SELECT id, $name AS name FROM suppliers WHERE is_active = 1 ORDER BY name LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
        return ['suppliers' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $rows), 'filtered' => false];
    }

    /** The services, with their courier's name. */
    public static function services(PDO $conn, bool $activeOnly = false): array
    {
        $st = $conn->query(
            "SELECT s.*, COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name) AS supplier_name
               FROM logistics_services s LEFT JOIN suppliers sp ON sp.id = s.supplier_id"
            . ($activeOnly ? " WHERE s.is_active = 1" : '') . " ORDER BY supplier_name, s.display_order, s.name"
        );
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'supplier_id' => (int)$r['supplier_id'], 'supplier_name' => $r['supplier_name'],
            'name' => $r['name'], 'tracking_url' => $r['tracking_url'], 'is_default' => (int)$r['is_default'] === 1,
            'is_active' => (int)$r['is_active'] === 1, 'display_order' => (int)$r['display_order'],
            'label' => trim(($r['supplier_name'] ?? '') . ' - ' . $r['name'], ' -'),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Add or change a courier's service. The tracking page must be an http(s) address; {ref}
     * marks where the tracking reference goes (without it, the reference is added at the end).
     * One service is the default at most.
     *
     * @param array $in  id, supplier_id, name, tracking_url, is_default, is_active, display_order
     */
    public static function saveService(PDO $conn, ActorContext $ctx, array $in): int
    {
        $id = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the service a name (Express, Surface...).');
        if (mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'The name is longer than 100 characters.');
        $sup = (int)($in['supplier_id'] ?? 0);
        $chk = $conn->prepare("SELECT 1 FROM suppliers WHERE id = ?");
        $chk->execute([$sup]);
        if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose the courier (a supplier in Contracts -> Suppliers).');
        $url = trim((string)($in['tracking_url'] ?? ''));
        // TRAP: only http(s) - the address is opened for the person; javascript: or data: would run in FreeITSM.
        if ($url !== '' && !preg_match('~^https?://[^\s]+$~i', $url)) {
            throw new ServiceError('validation', 'invalid_field', 'The tracking page must be a web address starting https:// (put {ref} where the tracking reference goes).');
        }
        if (mb_strlen($url) > 500) throw new ServiceError('validation', 'invalid_field', 'The tracking page address is too long.');
        $default = !empty($in['is_default']) ? 1 : 0;
        $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        $order = (int)($in['display_order'] ?? 0);
        if ($default) $conn->exec("UPDATE logistics_services SET is_default = 0");
        if ($id > 0) {
            $conn->prepare("UPDATE logistics_services SET supplier_id = ?, name = ?, tracking_url = ?, is_default = ?, is_active = ?, display_order = ? WHERE id = ?")
                 ->execute([$sup, $name, $url !== '' ? $url : null, $default, $active, $order, $id]);
            return $id;
        }
        $conn->prepare("INSERT INTO logistics_services (supplier_id, name, tracking_url, is_default, is_active, display_order) VALUES (?, ?, ?, ?, ?, ?)")
             ->execute([$sup, $name, $url !== '' ? $url : null, $default, $active, $order]);
        return (int)$conn->lastInsertId();
    }

    /** The courier's public tracking page for a reference: {ref} replaced, or added at the end. */
    public static function trackingUrl(?string $pattern, ?string $ref): ?string
    {
        $pattern = trim((string)$pattern);
        $ref = trim((string)$ref);
        if ($pattern === '' || $ref === '' || !preg_match('~^https?://~i', $pattern)) return null;
        return str_contains($pattern, '{ref}') ? str_replace('{ref}', rawurlencode($ref), $pattern) : $pattern . rawurlencode($ref);
    }

    public static function purposes(PDO $conn, bool $activeOnly = false): array
    {
        $st = $conn->query("SELECT * FROM logistics_purposes" . ($activeOnly ? " WHERE is_active = 1" : '') . " ORDER BY display_order, name");
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'direction' => $r['direction'],
            'needs_ack' => (int)$r['needs_ack'] === 1, 'is_active' => (int)$r['is_active'] === 1, 'display_order' => (int)$r['display_order']],
            $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array $in  id, name, direction (in|out|transfer), needs_ack, is_active, display_order */
    public static function savePurpose(PDO $conn, ActorContext $ctx, array $in): int
    {
        $id = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the purpose a name.');
        if (mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'The name is longer than 100 characters.');
        $dir = (string)($in['direction'] ?? '');
        if (!in_array($dir, self::DIRECTIONS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose In, Out or Transfer.');
        $vals = [$name, $dir, !empty($in['needs_ack']) ? 1 : 0, !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0, (int)($in['display_order'] ?? 0)];
        if ($id > 0) {
            $conn->prepare("UPDATE logistics_purposes SET name = ?, direction = ?, needs_ack = ?, is_active = ?, display_order = ? WHERE id = ?")->execute(array_merge($vals, [$id]));
            return $id;
        }
        $conn->prepare("INSERT INTO logistics_purposes (name, direction, needs_ack, is_active, display_order) VALUES (?, ?, ?, ?, ?)")->execute($vals);
        return (int)$conn->lastInsertId();
    }

    public static function states(PDO $conn, bool $activeOnly = false): array
    {
        $st = $conn->query(
            "SELECT s.*, ast.name AS asset_status_name FROM logistics_states s LEFT JOIN asset_status_types ast ON ast.id = s.asset_status_id"
            . ($activeOnly ? " WHERE s.is_active = 1" : '') . " ORDER BY s.display_order, s.name"
        );
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'meaning' => $r['meaning'],
            'asset_status_id' => $r['asset_status_id'] !== null ? (int)$r['asset_status_id'] : null, 'asset_status_name' => $r['asset_status_name'],
            'colour' => $r['colour'], 'is_default' => (int)$r['is_default'] === 1, 'is_active' => (int)$r['is_active'] === 1,
            'display_order' => (int)$r['display_order']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array $in  id, name, meaning, asset_status_id, colour (#rrggbb), is_default, is_active, display_order */
    public static function saveState(PDO $conn, ActorContext $ctx, array $in): int
    {
        $id = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the state a name.');
        if (mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'The name is longer than 60 characters.');
        $meaning = (string)($in['meaning'] ?? '');
        if (!in_array($meaning, self::MEANINGS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose what the state means.');
        $status = !empty($in['asset_status_id']) ? (int)$in['asset_status_id'] : null;
        if ($status !== null) {
            $chk = $conn->prepare("SELECT 1 FROM asset_status_types WHERE id = ?");
            $chk->execute([$status]);
            if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That asset status does not exist.');
        }
        $colour = trim((string)($in['colour'] ?? ''));
        if ($colour !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $colour)) throw new ServiceError('validation', 'invalid_field', 'The colour must look like #2563eb.');
        $default = !empty($in['is_default']) ? 1 : 0;
        if ($default && $meaning !== 'draft') throw new ServiceError('validation', 'invalid_field', 'The state a new shipment starts in must mean Draft.');
        if ($default) $conn->exec("UPDATE logistics_states SET is_default = 0");
        $vals = [$name, $meaning, $status, $colour !== '' ? $colour : null, $default,
                 !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0, (int)($in['display_order'] ?? 0)];
        if ($id > 0) {
            $conn->prepare("UPDATE logistics_states SET name = ?, meaning = ?, asset_status_id = ?, colour = ?, is_default = ?, is_active = ?, display_order = ? WHERE id = ?")
                 ->execute(array_merge($vals, [$id]));
            return $id;
        }
        $conn->prepare("INSERT INTO logistics_states (name, meaning, asset_status_id, colour, is_default, is_active, display_order) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute($vals);
        return (int)$conn->lastInsertId();
    }

    /** The state a new shipment starts in: the default, else the first meaning Draft. */
    private static function startState(PDO $conn): ?int
    {
        $id = $conn->query("SELECT id FROM logistics_states WHERE is_active = 1 AND meaning = 'draft' ORDER BY is_default DESC, display_order LIMIT 1")->fetchColumn();
        return $id !== false ? (int)$id : null;
    }

    // ====================================================================
    //  Shipments
    // ====================================================================

    /** The SELECT behind the list, a shipment's page and Quick Track. */
    private static function baseSelect(): string
    {
        return "SELECT sh.*, ls.name AS state_name, ls.meaning, ls.colour AS state_colour, lp.name AS purpose_name, lp.needs_ack,
                       sv.name AS service_name, sv.tracking_url AS service_tracking_url,
                       COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name) AS supplier_name,
                       COALESCE(NULLIF(fu.preferred_name, ''), NULLIF(fu.display_name, ''), fu.email) AS from_person,
                       COALESCE(NULLIF(tu.preferred_name, ''), NULLIF(tu.display_name, ''), tu.email) AS to_person,
                       an.full_name AS created_by,
                       (SELECT COUNT(*) FROM logistics_shipment_assets x WHERE x.shipment_id = sh.id) AS asset_count
                  FROM logistics_shipments sh
                  LEFT JOIN logistics_states ls ON ls.id = sh.state_id
                  LEFT JOIN logistics_purposes lp ON lp.id = sh.purpose_id
                  LEFT JOIN logistics_services sv ON sv.id = sh.service_id
                  LEFT JOIN suppliers sp ON sp.id = sh.supplier_id
                  LEFT JOIN users fu ON fu.id = sh.from_user_id
                  LEFT JOIN users tu ON tu.id = sh.to_user_id
                  LEFT JOIN analysts an ON an.id = sh.created_by_analyst_id";
    }

    /** One row as the screens see it. */
    private static function shape(PDO $conn, array $r): array
    {
        $end = function (string $side) use ($conn, $r) {
            $type = $r[$side . '_type'];
            if ($type === 'location') return ['type' => 'location', 'id' => $r[$side . '_location_id'] !== null ? (int)$r[$side . '_location_id'] : null,
                                              'label' => recordLocationPath($conn, $r[$side . '_location_id'] !== null ? (int)$r[$side . '_location_id'] : null, isset($r['tenant_id']) && $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null)];
            if ($type === 'person') return ['type' => 'person', 'id' => $r[$side . '_user_id'] !== null ? (int)$r[$side . '_user_id'] : null, 'label' => $r[$side . '_person']];
            if ($type === 'address') return ['type' => 'address', 'id' => null, 'label' => $r[$side . '_address']];
            return ['type' => null, 'id' => null, 'label' => null];
        };
        $pattern = $r['service_tracking_url'] ?? null;
        return [
            'id' => (int)$r['id'], 'reference' => self::reference((int)$r['id']), 'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
            'direction' => $r['direction'], 'title' => $r['title'],
            'purpose_id' => $r['purpose_id'] !== null ? (int)$r['purpose_id'] : null, 'purpose_name' => $r['purpose_name'],
            'needs_ack' => (int)($r['needs_ack'] ?? 0) === 1,
            'state_id' => $r['state_id'] !== null ? (int)$r['state_id'] : null, 'state_name' => $r['state_name'],
            'meaning' => $r['meaning'] ?? 'draft', 'state_colour' => $r['state_colour'],
            'mode' => $r['mode'], 'from' => $end('from'), 'to' => $end('to'),
            'service_id' => $r['service_id'] !== null ? (int)$r['service_id'] : null, 'service_name' => $r['service_name'],
            'supplier_id' => $r['supplier_id'] !== null ? (int)$r['supplier_id'] : null, 'supplier_name' => $r['supplier_name'],
            'tracking_ref' => $r['tracking_ref'], 'tracking_url' => self::trackingUrl($pattern, $r['tracking_ref']),
            'dispatched_date' => $r['dispatched_date'], 'expected_date' => $r['expected_date'],
            'delivered_date' => $r['delivered_date'], 'received_date' => $r['received_date'],
            'acknowledged_datetime' => $r['acknowledged_datetime'], 'received_applied' => (int)$r['received_applied'] === 1,
            'notes' => $r['notes'], 'created_by' => $r['created_by'], 'created_datetime' => $r['created_datetime'],
            'updated_datetime' => $r['updated_datetime'], 'closed_datetime' => $r['closed_datetime'],
            'asset_count' => (int)$r['asset_count'],
        ];
    }

    /** A shipment the analyst may see, as its raw row, or not_found. */
    /**
     * Which shipments a read covers. On the screens (source 'ui'): the company the analyst is
     * working in (the switcher). Anywhere else - MCP, Talk (includes/mcp/tools.php): every
     * company the reader may see, narrowed by an API key's company scope (readerCompanySql,
     * which fails closed on an empty scope).
     * TRAP: a non-ui read must not fall back to the active company - a company-limited key
     * would then read whatever company its analyst last switched to.
     * Returns [sql, args] for a WHERE clause over the alias sh.
     */
    private static function companyWhere(PDO $conn, ActorContext $ctx): array
    {
        if ($ctx->source === 'ui') return ["COALESCE(sh.tenant_id, ?) = ?", [getDefaultTenantId($conn), self::tenantFor($conn, $ctx)]];
        [$sql, $args] = readerCompanySql($conn, ['analyst_id' => $ctx->actorId, 'company_scope' => $ctx->companyScope], 'sh.tenant_id');
        return ['1 = 1' . $sql, $args];
    }

    private static function load(PDO $conn, ActorContext $ctx, int $id): array
    {
        $st = $conn->prepare(self::baseSelect() . " WHERE sh.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $tenant = $r ? ((int)$r['tenant_id'] ?: getDefaultTenantId($conn)) : 0;
        // A key's company scope narrows it further (readerCompanyScope never widens).
        $scope = $r && $ctx->source !== 'ui' ? readerCompanyScope($conn, $ctx->actorId, $ctx->companyScope) : null;
        if (!$r || ($ctx->actorId > 0 && !analystCanAccessTenant($conn, $ctx->actorId, $tenant)) || ($scope !== null && !in_array($tenant, $scope, true))) {
            throw new ServiceError('not_found', 'not_found', 'That shipment does not exist, or is in a company you cannot see.');
        }
        return $r;
    }

    /**
     * The shipments in the analyst's active company, newest first.
     *
     * @param array $f  q (reference, tracking, title, an asset's name or tag, a person), state (id), direction,
     *                  open (bool: not closed or cancelled), tile (one of TILES - the Dashboard's tile)
     */
    public static function listShipments(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        [$where, $args] = self::companyWhere($conn, $ctx);
        if (in_array($f['tile'] ?? '', self::TILES, true)) $where .= ' AND (' . self::tileSql($f['tile']) . ')';
        if (!empty($f['state'])) { $where .= " AND sh.state_id = ?"; $args[] = (int)$f['state']; }
        if (in_array($f['direction'] ?? '', self::DIRECTIONS, true)) { $where .= " AND sh.direction = ?"; $args[] = $f['direction']; }
        if (!empty($f['open'])) $where .= " AND COALESCE(ls.meaning, 'draft') NOT IN ('closed', 'cancelled')";
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $like = likeContainsPattern($q);
            $idQ = preg_match('/^(?:SHP-?)?0*(\d+)$/i', $q, $m) ? (int)$m[1] : 0;
            $where .= " AND (sh.id = ? OR sh.tracking_ref LIKE ? OR sh.title LIKE ? OR tu.display_name LIKE ? OR fu.display_name LIKE ?
                             OR EXISTS (SELECT 1 FROM logistics_shipment_assets xa JOIN assets a ON a.id = xa.asset_id
                                         WHERE xa.shipment_id = sh.id AND (a.hostname LIKE ? OR a.asset_tag LIKE ? OR a.service_tag LIKE ?)))";
            array_push($args, $idQ, $like, $like, $like, $like, $like, $like, $like);
        }
        $st = $conn->prepare(self::baseSelect() . " WHERE $where ORDER BY sh.id DESC LIMIT " . self::LIST_LIMIT);
        $st->execute($args);
        return array_map(fn($r) => self::shape($conn, $r), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The Dashboard's tiles, in order. Each is a count of the active company's shipments AND the
     * list filter its link opens (index.php?tile=key) - both come from tileSql(), so the number on
     * a tile is always the number of rows the list then shows.
     */
    public const TILES = ['open', 'preparing', 'in_transit', 'arrived', 'exception', 'awaiting_ack', 'overdue', 'closed_30'];

    /**
     * One tile's condition, over baseSelect()'s aliases (sh, ls, lp). Fixed SQL only - the key is
     * checked against TILES before it gets here, nothing typed reaches the query.
     * TRAP: a shipment whose state has gone (no ls row) counts as Draft, as everywhere else here.
     */
    private static function tileSql(string $tile): string
    {
        $m = "COALESCE(ls.meaning, 'draft')";
        switch ($tile) {
            case 'open':         return "$m NOT IN ('closed', 'cancelled')";
            case 'preparing':    return "$m IN ('draft', 'ready')";
            case 'in_transit':   return "$m = 'in_transit'";
            case 'arrived':      return "$m = 'delivered'";   // the courier says so; nobody has confirmed it yet
            case 'exception':    return "$m = 'exception'";
            case 'awaiting_ack': return "COALESCE(lp.needs_ack, 0) = 1 AND sh.acknowledged_datetime IS NULL AND $m IN ('delivered', 'received')";
            case 'overdue':      return "sh.expected_date IS NOT NULL AND sh.expected_date < UTC_DATE() AND $m IN ('draft', 'ready', 'in_transit')";
            case 'closed_30':    return "$m = 'closed' AND sh.closed_datetime >= UTC_TIMESTAMP() - INTERVAL 30 DAY";
        }
        return '1 = 0';
    }

    /**
     * The Watchtower card (#554): what needs chasing - exceptions and shipments past their expected
     * date (red), delivered but not confirmed received and waiting for acknowledgement (amber), and
     * how many are on the road. Every company the analyst may see, as on other modules' pages.
     */
    public static function watchtowerSummary(PDO $conn, int $analystId): array
    {
        $c = array_column(self::dashboard($conn, new ActorContext($analystId, null, 'watchtower')), 'count', 'key');
        return ['allowed' => true, 'exception' => $c['exception'] ?? 0, 'overdue' => $c['overdue'] ?? 0, 'arrived' => $c['arrived'] ?? 0,
                'awaiting_ack' => $c['awaiting_ack'] ?? 0, 'in_transit' => $c['in_transit'] ?? 0];
    }

    /** The Dashboard: every tile's count, for the active company, in one query. */
    public static function dashboard(PDO $conn, ActorContext $ctx): array
    {
        $cols = array_map(fn($k) => "SUM(CASE WHEN " . self::tileSql($k) . " THEN 1 ELSE 0 END) AS `$k`", self::TILES);
        [$where, $args] = self::companyWhere($conn, $ctx);
        $st = $conn->prepare("SELECT " . implode(', ', $cols) . "
                                FROM logistics_shipments sh
                                LEFT JOIN logistics_states ls ON ls.id = sh.state_id
                                LEFT JOIN logistics_purposes lp ON lp.id = sh.purpose_id
                               WHERE $where");
        $st->execute($args);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return array_map(fn($k) => ['key' => $k, 'count' => (int)($r[$k] ?? 0)], self::TILES);
    }

    /**
     * The shipments that involve a record, newest first - for the pages that show a record's
     * neighbours (the person page, the supplier page, the asset page):
     *   person   - the person is the From or the To end;
     *   supplier - the supplier is the courier (the shipment's own, else its service's);
     *   asset    - the asset was in it (every journey, closed ones too).
     * Read through companyWhere(): give a non-ui context for "every company the reader may see".
     * Returns ['total' => int, 'rows' => shape() rows, at most $limit].
     */
    public static function involving(PDO $conn, ActorContext $ctx, string $kind, int $id, int $limit = 50): array
    {
        if (!self::ready($conn) || $id <= 0) return ['total' => 0, 'rows' => []];
        [$where, $args] = self::companyWhere($conn, $ctx);
        switch ($kind) {
            case 'person':
                $where .= " AND ((sh.from_type = 'person' AND sh.from_user_id = ?) OR (sh.to_type = 'person' AND sh.to_user_id = ?))";
                array_push($args, $id, $id);
                break;
            case 'supplier':
                $where .= " AND COALESCE(sh.supplier_id, sv.supplier_id) = ?";
                $args[] = $id;
                break;
            case 'asset':
                $where .= " AND EXISTS (SELECT 1 FROM logistics_shipment_assets xa WHERE xa.shipment_id = sh.id AND xa.asset_id = ?)";
                $args[] = $id;
                break;
            default:
                return ['total' => 0, 'rows' => []];
        }
        // The count reads the same joins as the rows, so the two always agree.
        $count = $conn->prepare("SELECT COUNT(*) FROM logistics_shipments sh
                                  LEFT JOIN logistics_states ls ON ls.id = sh.state_id
                                  LEFT JOIN logistics_services sv ON sv.id = sh.service_id
                                 WHERE $where");
        $count->execute($args);
        $st = $conn->prepare(self::baseSelect() . " WHERE $where ORDER BY sh.id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute($args);
        return ['total' => (int)$count->fetchColumn(), 'rows' => array_map(fn($r) => self::shape($conn, $r), $st->fetchAll(PDO::FETCH_ASSOC))];
    }

    /**
     * May this analyst see this shipment? It exists, and its company is one they can open. (The
     * module is the caller's to check - recent trail and record preview gate it themselves.)
     */
    public static function canSee(PDO $conn, int $analystId, int $id): bool
    {
        if ($id <= 0 || !self::ready($conn)) return false;
        $st = $conn->prepare("SELECT tenant_id FROM logistics_shipments WHERE id = ?");
        $st->execute([$id]);
        $t = $st->fetchColumn();
        if ($t === false) return false;
        return analystCanAccessTenant($conn, $analystId, (int)$t ?: getDefaultTenantId($conn));
    }

    // ====================================================================
    //  Linked records (the design's "Linked to"): a ticket, a purchase order,
    //  a Starters & leavers case. Each side shows the other.
    // ====================================================================

    /** What a shipment can be linked to: the module, the label as SQL, and the column people type. */
    public const LINK_TYPES = [
        'ticket'         => ['module' => 'tickets',         'table' => 'tickets',         'label' => "CONCAT(ticket_number, ' - ', COALESCE(subject, ''))", 'find' => 'ticket_number'],
        'purchase_order' => ['module' => 'purchase-orders', 'table' => 'purchase_orders', 'label' => "CONCAT(COALESCE(number, CONCAT('PO #', id)), ' - ', COALESCE(title, ''))", 'find' => 'number'],
        'jml_case'       => ['module' => 'starters',        'table' => 'jml_cases',       'label' => "CONCAT(COALESCE(NULLIF(person_name, ''), 'Case'), ' (', kind, ', ', COALESCE(effective_date, ''), ')')", 'find' => null],
    ];

    /** True once Database Verification has made the links table. */
    public static function linksReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { $conn->query("SELECT entity_type FROM logistics_shipment_links LIMIT 0"); return $ok = true; }
        catch (Throwable $e) { return $ok = false; }
    }

    /**
     * A linked record's label, or null when this analyst may not see it (or it is gone) - its
     * module, then its own rule: a ticket's scope (departments and companies), a purchase
     * order's (PurchaseOrdersService::canSee), a case's company.
     * TRAP: the SQL pieces come only from LINK_TYPES, chosen by a key checked against it.
     */
    public static function linkLabel(PDO $conn, int $analystId, string $type, int $entityId): ?string
    {
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def || $entityId <= 0 || !analystCanAccessModule($conn, $analystId, $def['module'])) return null;
        if ($type === 'ticket' && !analystCanAccessTicket($conn, $analystId, $entityId)) return null;
        if ($type === 'purchase_order') {
            require_once __DIR__ . '/purchase_orders.php';
            if (!PurchaseOrdersService::canSee($conn, $analystId, $entityId)) return null;
        }
        $sql = "SELECT {$def['label']} FROM {$def['table']} WHERE id = ?";
        $args = [$entityId];
        if ($type === 'jml_case') {
            [$tSql, $tArgs] = allAccessibleTenantsFilter($conn, $analystId, 'jml_cases.tenant_id');
            $sql .= $tSql;
            $args = array_merge($args, $tArgs);
        }
        try {
            $st = $conn->prepare($sql);
            $st->execute($args);
            $v = $st->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        return $v === false ? null : (string)$v;
    }

    /** A shipment's links that this analyst may see (the others are left out, not named). */
    public static function links(PDO $conn, ActorContext $ctx, int $id): array
    {
        self::load($conn, $ctx, $id);
        if (!self::linksReady($conn)) return [];
        require_once __DIR__ . '/../entity_links.php';
        $st = $conn->prepare("SELECT id, entity_type, entity_id FROM logistics_shipment_links WHERE shipment_id = ? ORDER BY entity_type, id");
        $st->execute([$id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $label = self::linkLabel($conn, $ctx->actorId, $l['entity_type'], (int)$l['entity_id']);
            if ($label === null) continue;
            $out[] = ['id' => (int)$l['id'], 'type' => $l['entity_type'], 'entity_id' => (int)$l['entity_id'], 'label' => $label,
                      'url' => entityLink($l['entity_type'], (int)$l['entity_id'])];
        }
        return $out;
    }

    /**
     * The records a shipment could be linked to, for the search on its Linked records card -
     * what people type (a ticket number or subject, a PO number or title, a person's name for
     * a case), newest first, the ones already linked left out.
     * TRAP: the same visibility as linking (the module, the ticket scope, the companies), so it
     * never offers a record linkLabel() would then refuse.
     */
    public static function linkSearch(PDO $conn, ActorContext $ctx, int $id, string $type, string $q, int $limit = 10): array
    {
        self::load($conn, $ctx, $id);
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def || !self::linksReady($conn) || !analystCanAccessModule($conn, $ctx->actorId, $def['module'])) return [];
        $aid = $ctx->actorId;
        $q = trim($q);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $limit = max(1, min(25, $limit));
        switch ($type) {
            case 'ticket':
                require_once __DIR__ . '/../ticket_department_scope.php';
                [$scope, $args] = ticketScopeFilterForCompanies($conn, $aid, getAccessibleTenantIds($conn, $aid), 't');
                $sql = "SELECT t.id, CONCAT(t.ticket_number, ' - ', COALESCE(t.subject, '')) AS label, COALESCE(s.name, '') AS sub
                          FROM tickets t LEFT JOIN ticket_statuses s ON s.id = t.status_id
                         WHERE t.deleted_datetime IS NULL" . ($q !== '' ? " AND (t.ticket_number LIKE ? OR t.subject LIKE ?)" : '') . $scope . "
                         ORDER BY t.updated_datetime DESC";
                $args = array_merge($q !== '' ? [$like, $like] : [], $args);
                break;
            case 'purchase_order':
                require_once __DIR__ . '/purchase_orders.php';
                $rows = PurchaseOrdersService::list($conn, new ActorContext($aid, null, 'ui'), ['q' => $q, 'limit' => $limit + 20]);
                $sql = null;
                $found = array_map(fn($p) => ['id' => (int)$p['id'], 'label' => $p['number'] . ' - ' . $p['title'], 'sub' => (string)$p['status']], $rows);
                break;
            case 'jml_case':
                [$scope, $args] = allAccessibleTenantsFilter($conn, $aid, 'c.tenant_id');
                $sql = "SELECT c.id, CONCAT(COALESCE(NULLIF(c.person_name, ''), 'Case'), ' (', c.kind, ', ', COALESCE(c.effective_date, ''), ')') AS label, c.status AS sub
                          FROM jml_cases c WHERE 1 = 1" . ($q !== '' ? " AND (c.person_name LIKE ? OR c.person_email LIKE ?)" : '') . $scope . " ORDER BY c.id DESC";
                $args = array_merge($q !== '' ? [$like, $like] : [], $args);
                break;
            default:
                return [];
        }
        $have = $conn->prepare("SELECT entity_id FROM logistics_shipment_links WHERE shipment_id = ? AND entity_type = ?");
        $have->execute([$id, $type]);
        $skip = array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN));
        if ($sql !== null) {
            try {
                $st = $conn->prepare($sql . " LIMIT " . ($limit + count($skip)));
                $st->execute($args);
                $found = array_map(fn($r) => ['id' => (int)$r['id'], 'label' => (string)$r['label'], 'sub' => (string)$r['sub']], $st->fetchAll(PDO::FETCH_ASSOC));
            } catch (Throwable $e) {
                error_log('logistics link search (' . $type . '): ' . $e->getMessage());
                return [];
            }
        }
        return array_slice(array_values(array_filter($found, fn($r) => !in_array($r['id'], $skip, true))), 0, $limit);
    }

    /**
     * Link a shipment to a record - picked from linkSearch() (its id, used as it is) or typed
     * (a ticket number, a PO number). The person must be able to see both sides. Closed
     * shipments can still be linked: a link records what a shipment was for, and adds nothing to it.
     */
    public static function addLink(PDO $conn, ActorContext $ctx, int $id, string $type, string $ref, ?int $entityId = null): array
    {
        self::load($conn, $ctx, $id);
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def) throw new ServiceError('validation', 'invalid_field', 'Choose what to link to.');
        if (!self::linksReady($conn)) throw new ServiceError('validation', 'not_ready', 'Run Database Verification first.');
        $entityId = (int)$entityId;
        $ref = trim($ref);
        if (!$entityId && $def['find'] && $ref !== '') {
            $st = $conn->prepare("SELECT id FROM {$def['table']} WHERE {$def['find']} = ? LIMIT 1");
            $st->execute([$ref]);
            $entityId = (int)$st->fetchColumn();
        }
        $label = $entityId ? self::linkLabel($conn, $ctx->actorId, $type, $entityId) : null;
        if ($label === null) throw new ServiceError('validation', 'not_found', 'Nothing you can see matches that.');
        $ins = $conn->prepare("INSERT IGNORE INTO logistics_shipment_links (shipment_id, entity_type, entity_id, linked_by) VALUES (?, ?, ?, ?)");
        $ins->execute([$id, $type, $entityId, $ctx->actorId ?: null]);
        if ($ins->rowCount()) self::audit($conn, $ctx, $id, 'link_added', null, $label);
        return self::links($conn, $ctx, $id);
    }

    public static function removeLink(PDO $conn, ActorContext $ctx, int $id, int $linkId): array
    {
        self::load($conn, $ctx, $id);
        $st = $conn->prepare("SELECT entity_type, entity_id FROM logistics_shipment_links WHERE id = ? AND shipment_id = ?");
        $st->execute([$linkId, $id]);
        if ($l = $st->fetch(PDO::FETCH_ASSOC)) {
            $label = self::linkLabel($conn, $ctx->actorId, $l['entity_type'], (int)$l['entity_id']) ?? ($l['entity_type'] . ' #' . $l['entity_id']);
            $conn->prepare("DELETE FROM logistics_shipment_links WHERE id = ?")->execute([$linkId]);
            self::audit($conn, $ctx, $id, 'link_removed', $label, null);
        }
        return self::links($conn, $ctx, $id);
    }

    /**
     * The shipments linked to a record (a ticket's, a PO's, a case's) that this analyst may see -
     * every company they can reach, as on those records' own pages. Newest first.
     */
    public static function linkedTo(PDO $conn, int $analystId, string $type, int $entityId): array
    {
        if (!isset(self::LINK_TYPES[$type]) || $entityId <= 0 || !self::ready($conn) || !self::linksReady($conn)
            || !analystCanAccessModule($conn, $analystId, 'logistics')) return [];
        [$where, $args] = self::companyWhere($conn, new ActorContext($analystId, null, 'module'));
        $st = $conn->prepare(self::baseSelect() . " JOIN logistics_shipment_links lk ON lk.shipment_id = sh.id
                               WHERE lk.entity_type = ? AND lk.entity_id = ? AND $where ORDER BY sh.id DESC LIMIT 100");
        $st->execute(array_merge([$type, $entityId], $args));
        return array_map(fn($r) => self::shape($conn, $r), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** One shipment: the row, its assets and its history. */
    public static function getShipment(PDO $conn, ActorContext $ctx, int $id): array
    {
        $s = self::shape($conn, self::load($conn, $ctx, $id));
        $a = $conn->prepare(
            "SELECT a.id, a.tenant_id, a.hostname, a.asset_tag, a.service_tag, a.manufacturer, a.model, a.location_id, ast.name AS status_name
               FROM logistics_shipment_assets x JOIN assets a ON a.id = x.asset_id
               LEFT JOIN asset_status_types ast ON ast.id = a.asset_status_id
              WHERE x.shipment_id = ? ORDER BY a.hostname, a.id"
        );
        $a->execute([$id]);
        $s['assets'] = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['hostname'] ?: ($r['asset_tag'] ?: ('#' . $r['id'])),
            'asset_tag' => $r['asset_tag'], 'service_tag' => $r['service_tag'], 'model' => trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? '')),
            'location' => recordLocationPath($conn, $r['location_id'] !== null ? (int)$r['location_id'] : null, isset($r['tenant_id']) && $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null), 'status' => $r['status_name']],
            $a->fetchAll(PDO::FETCH_ASSOC));
        $h = $conn->prepare("SELECT l.field_name, l.old_value, l.new_value, l.created_datetime, an.full_name AS analyst_name
                               FROM logistics_audit l LEFT JOIN analysts an ON an.id = l.analyst_id WHERE l.shipment_id = ? ORDER BY l.id DESC LIMIT 300");
        $h->execute([$id]);
        $s['history'] = $h->fetchAll(PDO::FETCH_ASSOC);
        $s['links'] = self::links($conn, $ctx, $id);   // the records it is linked to that this reader may see
        $s['may_cancel'] = in_array($s['meaning'], self::CANCELLABLE, true);
        $s['may_edit_assets'] = in_array($s['meaning'], self::EDITABLE, true);
        return $s;
    }

    private static function audit(PDO $conn, ActorContext $ctx, int $shipmentId, string $field, $old, $new): void
    {
        $old = $old === null || $old === '' ? null : mb_substr((string)$old, 0, 1000);
        $new = $new === null || $new === '' ? null : mb_substr((string)$new, 0, 1000);
        if ($old === $new) return;
        $conn->prepare("INSERT INTO logistics_audit (shipment_id, analyst_id, field_name, old_value, new_value, created_datetime) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$shipmentId, $ctx->actorId > 0 ? $ctx->actorId : null, $field, $old, $new]);
    }

    private static function date($v, string $what): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new ServiceError('validation', 'invalid_field', "$what is not a date.");
        return $v;
    }

    /**
     * One end of a shipment, checked against its company: a Location of the company, a person
     * the analyst may see, or a typed address.
     *
     * @return array [type, location_id, user_id, address]
     */
    private static function endOf(PDO $conn, ActorContext $ctx, int $tenant, array $in, string $side, string $label): array
    {
        $type = (string)($in[$side . '_type'] ?? '');
        if ($type === '') return [null, null, null, null];
        if (!in_array($type, self::ENDS, true)) throw new ServiceError('validation', 'invalid_field', "$label: choose a location, a person or an address.");
        if ($type === 'location') {
            try { $loc = recordLocationCheck($conn, $tenant, $in[$side . '_location_id'] ?? null); }
            catch (InvalidArgumentException $e) { throw new ServiceError('validation', 'invalid_field', "$label: that location does not exist."); }
            if ($loc === null) throw new ServiceError('validation', 'missing_field', "$label: choose the location.");
            return ['location', $loc, null, null];
        }
        if ($type === 'person') {
            $uid = (int)($in[$side . '_user_id'] ?? 0);
            if ($uid <= 0 || ($ctx->actorId > 0 && !analystCanAccessUser($conn, $ctx->actorId, $uid))) {
                throw new ServiceError('validation', 'invalid_field', "$label: choose the person.");
            }
            return ['person', null, $uid, null];
        }
        $addr = trim((string)($in[$side . '_address'] ?? ''));
        if ($addr === '') throw new ServiceError('validation', 'missing_field', "$label: type the address.");
        return ['address', null, null, mb_substr($addr, 0, 1000)];
    }

    /**
     * Create or change a shipment's details (not its state or assets). Everything is checked
     * here; a Transfer is Location to Location.
     *
     * @param array $in  id (0 = new), direction, purpose_id, title, mode, from_type + from_location_id | from_user_id | from_address,
     *                   to_* likewise, service_id, tracking_ref, dispatched_date, expected_date, delivered_date, received_date, notes
     */
    public static function saveShipment(PDO $conn, ActorContext $ctx, array $in): int
    {
        $id = (int)($in['id'] ?? 0);
        $cur = $id > 0 ? self::load($conn, $ctx, $id) : null;
        $tenant = $cur ? ((int)$cur['tenant_id'] ?: getDefaultTenantId($conn)) : self::tenantFor($conn, $ctx);
        // A NEW shipment may name its company (REST: company_id) - one its analyst can reach and,
        // for an API key, one of the key's companies. Otherwise the company being worked in.
        if (!$cur && !empty($in['company_id'])) {
            $want = (int)$in['company_id'];
            $scope = $ctx->source !== 'ui' ? readerCompanyScope($conn, $ctx->actorId, $ctx->companyScope) : null;
            if (($ctx->actorId > 0 && !analystCanAccessTenant($conn, $ctx->actorId, $want)) || ($scope !== null && !in_array($want, $scope, true))) {
                throw new ServiceError('validation', 'invalid_field', 'That company is not one you can create shipments in.');
            }
            $tenant = $want;
        }
        $dir = (string)($in['direction'] ?? ($cur['direction'] ?? ''));
        if (!in_array($dir, self::DIRECTIONS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose In, Out or Transfer.');
        $purpose = !empty($in['purpose_id']) ? (int)$in['purpose_id'] : null;
        if ($purpose !== null) {
            $p = $conn->prepare("SELECT direction FROM logistics_purposes WHERE id = ?");
            $p->execute([$purpose]);
            $pd = $p->fetchColumn();
            if ($pd === false) throw new ServiceError('validation', 'invalid_field', 'That purpose does not exist.');
            if ($pd !== $dir) throw new ServiceError('validation', 'invalid_field', 'That purpose is for another direction.');
        }
        $mode = (string)($in['mode'] ?? '');
        if ($mode !== '' && !in_array($mode, self::MODES, true)) throw new ServiceError('validation', 'invalid_field', 'Unknown way of handing it over.');
        $from = self::endOf($conn, $ctx, $tenant, $in, 'from', 'From');
        $to = self::endOf($conn, $ctx, $tenant, $in, 'to', 'To');
        if ($dir === 'transfer' && ($from[0] !== 'location' || $to[0] !== 'location')) {
            throw new ServiceError('validation', 'invalid_field', 'A transfer is from one Location to another - choose both.');
        }
        if ($dir === 'transfer' && $from[1] === $to[1]) throw new ServiceError('validation', 'invalid_field', 'Choose two different Locations.');
        $service = !empty($in['service_id']) ? (int)$in['service_id'] : null;
        $supplier = null;
        if ($service !== null) {
            $sv = $conn->prepare("SELECT supplier_id FROM logistics_services WHERE id = ?");
            $sv->execute([$service]);
            $supplier = $sv->fetchColumn();
            if ($supplier === false) throw new ServiceError('validation', 'invalid_field', 'That courier service does not exist.');
            $supplier = (int)$supplier;
        }
        $ref = trim((string)($in['tracking_ref'] ?? ''));
        if (mb_strlen($ref) > 100) throw new ServiceError('validation', 'invalid_field', 'The tracking reference is longer than 100 characters.');
        $title = trim((string)($in['title'] ?? ''));
        $vals = [
            'direction' => $dir, 'purpose_id' => $purpose, 'mode' => $mode !== '' ? $mode : null, 'title' => $title !== '' ? mb_substr($title, 0, 200) : null,
            'from_type' => $from[0], 'from_location_id' => $from[1], 'from_user_id' => $from[2], 'from_address' => $from[3],
            'to_type' => $to[0], 'to_location_id' => $to[1], 'to_user_id' => $to[2], 'to_address' => $to[3],
            'service_id' => $service, 'supplier_id' => $supplier, 'tracking_ref' => $ref !== '' ? $ref : null,
            'dispatched_date' => self::date($in['dispatched_date'] ?? null, 'The dispatch date'),
            'expected_date' => self::date($in['expected_date'] ?? null, 'The expected date'),
            'delivered_date' => self::date($in['delivered_date'] ?? null, 'The delivered date'),
            'received_date' => self::date($in['received_date'] ?? null, 'The received date'),
            'notes' => trim((string)($in['notes'] ?? '')) !== '' ? mb_substr(trim((string)$in['notes']), 0, 10000) : null,
        ];
        if ($cur) {
            if (in_array($cur['meaning'], ['closed', 'cancelled'], true)) throw new ServiceError('conflict', 'closed', 'This shipment is closed.');
            // TRAP: once received, the assets were moved to the To end - changing it now would leave them at the old one.
            if ((int)$cur['received_applied'] === 1 && ($vals['to_type'] !== $cur['to_type'] || $vals['to_location_id'] != $cur['to_location_id'] || $vals['to_user_id'] != $cur['to_user_id'])) {
                throw new ServiceError('conflict', 'received', 'The shipment has been received - its destination can no longer change.');
            }
            $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($vals)));
            $conn->prepare("UPDATE logistics_shipments SET $sets, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute(array_merge(array_values($vals), [$id]));
            foreach (['direction', 'title', 'tracking_ref', 'dispatched_date', 'expected_date', 'delivered_date', 'received_date', 'mode'] as $k) {
                self::audit($conn, $ctx, $id, $k, $cur[$k], $vals[$k]);
            }
            if ((int)$cur['purpose_id'] !== (int)$purpose) self::audit($conn, $ctx, $id, 'purpose', $cur['purpose_name'], self::nameOf($conn, 'logistics_purposes', $purpose));
            if ((int)$cur['service_id'] !== (int)$service) self::audit($conn, $ctx, $id, 'service', $cur['service_name'], self::nameOf($conn, 'logistics_services', $service));
            return $id;
        }
        $state = self::startState($conn);
        $cols = array_keys($vals);
        $conn->prepare("INSERT INTO logistics_shipments (tenant_id, state_id, " . implode(', ', $cols) . ", created_by_analyst_id, created_datetime)
                        VALUES (?, ?, " . implode(', ', array_fill(0, count($cols), '?')) . ", ?, UTC_TIMESTAMP())")
             ->execute(array_merge([$tenant, $state], array_values($vals), [$ctx->actorId > 0 ? $ctx->actorId : null]));
        $newId = (int)$conn->lastInsertId();
        self::audit($conn, $ctx, $newId, 'created', null, self::reference($newId));
        self::fireWorkflow($conn, 'shipment.created', $newId);
        return $newId;
    }

    /**
     * Workflows (#554): an event for a shipment, after the change is saved - so it fires the same
     * from the screens, REST and other workflows. The payload is the shipment as it is now
     * (workflow/includes/engine.php availableFields() lists the same fields). Never undoes the change.
     */
    private static function fireWorkflow(PDO $conn, string $event, int $id, array $extra = []): void
    {
        try {
            $st = $conn->prepare(self::baseSelect() . " WHERE sh.id = ?");
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return;
            $s = self::shape($conn, $r);
            $person = null;
            if ($r['to_type'] === 'person' && $r['to_user_id']) {
                $u = $conn->prepare("SELECT id, COALESCE(NULLIF(preferred_name, ''), NULLIF(display_name, ''), email) AS name, email FROM users WHERE id = ?");
                $u->execute([(int)$r['to_user_id']]);
                $person = $u->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $end = fn($e) => ($e && !empty($e['type'])) ? trim((string)strtok((string)($e['label'] ?? ''), "\n")) : '';
            $payload = [
                'shipment' => [
                    'id' => $s['id'], 'reference' => $s['reference'], 'title' => $s['title'], 'direction' => $s['direction'],
                    'purpose' => $s['purpose_name'], 'state' => $s['state_name'], 'state_id' => $s['state_id'], 'meaning' => $s['meaning'],
                    'from' => $end($s['from']), 'to' => $end($s['to']),
                    'to_person' => ['id' => $person ? (int)$person['id'] : null, 'name' => $person['name'] ?? null, 'email' => $person['email'] ?? null],
                    'courier' => trim(implode(' - ', array_filter([$s['supplier_name'], $s['service_name']]))),
                    'tracking_ref' => $s['tracking_ref'], 'tracking_url' => $s['tracking_url'], 'expected_date' => $s['expected_date'],
                    'asset_count' => $s['asset_count'], 'created_by' => $s['created_by'],
                    'url' => 'logistics/view.php?id=' . $s['id'],
                ],
                'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : getDefaultTenantId($conn),
            ] + $extra;
            require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
            WorkflowEngine::dispatch($event, $payload);
        } catch (Throwable $e) {
            error_log('logistics workflow ' . $event . ' #' . $id . ': ' . $e->getMessage());
        }
    }

    private static function nameOf(PDO $conn, string $table, ?int $id): ?string
    {
        if (!$id) return null;
        $st = $conn->prepare("SELECT name FROM $table WHERE id = ?");   // $table is one of two literals above
        $st->execute([$id]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string)$n;
    }

    /** The open shipment an asset is in (not closed or cancelled), or null. */
    public static function openShipmentFor(PDO $conn, int $assetId, int $exceptShipment = 0): ?array
    {
        if (!self::ready($conn)) return null;
        $st = $conn->prepare(
            "SELECT sh.id, ls.meaning, ls.name AS state_name FROM logistics_shipment_assets x
               JOIN logistics_shipments sh ON sh.id = x.shipment_id
               LEFT JOIN logistics_states ls ON ls.id = sh.state_id
              WHERE x.asset_id = ? AND sh.id <> ? AND COALESCE(ls.meaning, 'draft') NOT IN ('closed', 'cancelled')
              ORDER BY sh.id DESC LIMIT 1"
        );
        $st->execute([$assetId, $exceptShipment]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int)$r['id'], 'reference' => self::reference((int)$r['id']), 'meaning' => $r['meaning'] ?? 'draft', 'state' => $r['state_name']] : null;
    }

    /**
     * THE LOCK, asked by AssetsService before it changes an asset's status, location, holder or
     * company: refused while the asset is in a shipment that is under way (LOCKED meanings) -
     * unless the change is Logistics' own (ctx source 'logistics'), or the analyst holds
     * Cap::LOGISTICS_OVERRIDE, in which case it goes ahead and is recorded on the shipment.
     */
    public static function assertAssetFree(PDO $conn, ActorContext $ctx, int $assetId, string $what): void
    {
        if ($ctx->source === 'logistics') return;
        $sh = self::openShipmentFor($conn, $assetId);
        if (!$sh || !in_array($sh['meaning'], self::LOCKED, true)) return;
        if ($ctx->actorId > 0 && analystHasCapability($conn, $ctx->actorId, Cap::LOGISTICS_OVERRIDE)) {
            self::audit($conn, $ctx, $sh['id'], 'override', null, 'Asset #' . $assetId . ' changed while in transit: ' . $what);
            return;
        }
        throw new ServiceError('conflict', 'in_transit', 'This asset is in shipment ' . $sh['reference'] . ' (' . $sh['state'] . ') and cannot be changed until the shipment is closed.');
    }

    /** Put assets in a shipment - its company's, and in no other open shipment. Only before it leaves. */
    public static function addAssets(PDO $conn, ActorContext $ctx, int $id, array $assetIds): int
    {
        $s = self::load($conn, $ctx, $id);
        if (!in_array($s['meaning'] ?? 'draft', self::EDITABLE, true)) throw new ServiceError('conflict', 'not_editable', 'Assets can only be added before the shipment is dispatched.');
        $tenant = (int)$s['tenant_id'] ?: getDefaultTenantId($conn);
        $added = 0;
        foreach (array_unique(array_filter(array_map('intval', $assetIds))) as $aid) {
            $a = $conn->prepare("SELECT id, tenant_id, hostname, asset_tag FROM assets WHERE id = ?");
            $a->execute([$aid]);
            $row = $a->fetch(PDO::FETCH_ASSOC);
            if (!$row || ((int)$row['tenant_id'] ?: getDefaultTenantId($conn)) !== $tenant) {
                throw new ServiceError('validation', 'invalid_field', 'Asset #' . $aid . ' does not exist, or belongs to another company.');
            }
            if ($other = self::openShipmentFor($conn, $aid, $id)) {
                throw new ServiceError('conflict', 'in_other', ($row['hostname'] ?: '#' . $aid) . ' is already in shipment ' . $other['reference'] . '.');
            }
            $ins = $conn->prepare("INSERT IGNORE INTO logistics_shipment_assets (shipment_id, asset_id, added_datetime) VALUES (?, ?, UTC_TIMESTAMP())");
            $ins->execute([$id, $aid]);
            if ($ins->rowCount()) { $added++; self::audit($conn, $ctx, $id, 'asset_added', null, ($row['hostname'] ?: $row['asset_tag'] ?: '#' . $aid)); }
        }
        return $added;
    }

    public static function removeAsset(PDO $conn, ActorContext $ctx, int $id, int $assetId): void
    {
        $s = self::load($conn, $ctx, $id);
        if (!in_array($s['meaning'] ?? 'draft', self::EDITABLE, true)) throw new ServiceError('conflict', 'not_editable', 'Assets can only be taken out before the shipment is dispatched.');
        $d = $conn->prepare("DELETE FROM logistics_shipment_assets WHERE shipment_id = ? AND asset_id = ?");
        $d->execute([$id, $assetId]);
        if ($d->rowCount()) self::audit($conn, $ctx, $id, 'asset_removed', '#' . $assetId, null);
    }

    /** Staff record that the person acknowledged receipt (stage 4 adds the portal). */
    public static function acknowledge(PDO $conn, ActorContext $ctx, int $id): void
    {
        $s = self::load($conn, $ctx, $id);
        if ($s['acknowledged_datetime'] !== null) return;
        $conn->prepare("UPDATE logistics_shipments SET acknowledged_datetime = UTC_TIMESTAMP(), updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$id]);
        self::audit($conn, $ctx, $id, 'acknowledged', null, 'Receipt acknowledged');
    }

    /**
     * Move a shipment to another state, with its rules: nothing after closed or cancelled; cancel
     * only before it leaves; close only with nothing outstanding. Reaching in_transit stamps the
     * dispatch date, delivered the delivered date, received the received date AND moves the
     * assets (once). The state's asset status is set on every asset.
     */
    public static function setState(PDO $conn, ActorContext $ctx, int $id, int $stateId): array
    {
        $s = self::load($conn, $ctx, $id);
        $st = $conn->prepare("SELECT * FROM logistics_states WHERE id = ? AND is_active = 1");
        $st->execute([$stateId]);
        $to = $st->fetch(PDO::FETCH_ASSOC);
        if (!$to) throw new ServiceError('validation', 'invalid_field', 'That state does not exist.');
        $from = $s['meaning'] ?? 'draft';
        if ((int)$s['state_id'] === $stateId) return self::getShipment($conn, $ctx, $id);
        if (in_array($from, ['closed', 'cancelled'], true)) throw new ServiceError('conflict', 'closed', 'This shipment is closed.');
        $m = $to['meaning'];
        if ($m === 'cancelled' && !in_array($from, self::CANCELLABLE, true)) {
            throw new ServiceError('conflict', 'not_cancellable', 'A shipment that has left cannot be cancelled. Record a delivery exception instead.');
        }
        if (in_array($m, ['in_transit', 'delivered', 'received'], true) && (int)$s['asset_count'] === 0 && !trim((string)$s['title'])) {
            throw new ServiceError('validation', 'empty', 'Add the assets (or describe what is in it) before it is dispatched.');
        }
        if ($m === 'closed') {
            if ($from === 'exception') throw new ServiceError('conflict', 'exception', 'Resolve the delivery exception before closing.');
            if (!in_array($from, ['delivered', 'received'], true)) throw new ServiceError('conflict', 'not_arrived', 'A shipment closes once it has been delivered or received.');
            if ($s['to_type'] === 'location' && (int)$s['received_applied'] !== 1) {
                throw new ServiceError('conflict', 'not_received', 'Confirm it was received at the Location before closing.');
            }
            if ((int)($s['needs_ack'] ?? 0) === 1 && $s['acknowledged_datetime'] === null) {
                throw new ServiceError('conflict', 'not_acknowledged', 'This purpose needs the person to acknowledge receipt before closing.');
            }
        }

        $owns = !$conn->inTransaction();
        if ($owns) $conn->beginTransaction();
        try {
            $sets = ['state_id = ?', 'updated_datetime = UTC_TIMESTAMP()']; $args = [$stateId];
            if ($m === 'in_transit' && !$s['dispatched_date']) $sets[] = 'dispatched_date = UTC_DATE()';
            if ($m === 'delivered' && !$s['delivered_date']) $sets[] = 'delivered_date = UTC_DATE()';
            if ($m === 'received' && !$s['received_date']) $sets[] = 'received_date = UTC_DATE()';
            if (in_array($m, ['closed', 'cancelled'], true)) $sets[] = 'closed_datetime = UTC_TIMESTAMP()';
            $conn->prepare("UPDATE logistics_shipments SET " . implode(', ', $sets) . " WHERE id = ?")->execute(array_merge($args, [$id]));
            self::audit($conn, $ctx, $id, 'state', $s['state_name'], $to['name']);

            // The assets: their status from the state, and on receipt where they now are.
            require_once __DIR__ . '/assets.php';
            $lx = clone $ctx;
            $lx->source = 'logistics';   // past THE LOCK: this IS Logistics
            $assets = $conn->prepare("SELECT asset_id FROM logistics_shipment_assets WHERE shipment_id = ?");
            $assets->execute([$id]);
            $ids = array_map('intval', $assets->fetchAll(PDO::FETCH_COLUMN));
            $applyReceipt = $m === 'received' && (int)$s['received_applied'] !== 1;
            foreach ($ids as $aid) {
                $fields = [];
                if ($to['asset_status_id'] !== null) $fields['asset_status_id'] = (int)$to['asset_status_id'];
                // ON RECEIPT, NEVER ON DISPATCH - and the Location only when To IS a Location (agreed 21 Dec).
                if ($applyReceipt && $s['to_type'] === 'location' && $s['to_location_id'] !== null) $fields['location_id'] = (int)$s['to_location_id'];
                if ($fields) AssetsService::updateFields($conn, $lx, $aid, $fields);
                if ($applyReceipt && $s['to_type'] === 'person' && $s['to_user_id'] !== null) {
                    try { AssetsService::assignUser($conn, $lx, $aid, ['user_id' => (int)$s['to_user_id']]); }
                    catch (ServiceError $e) { if ($e->errorCode !== 'conflict' && $e->errorCode !== 'already_assigned') throw $e; }
                }
            }
            if ($applyReceipt) {
                $conn->prepare("UPDATE logistics_shipments SET received_applied = 1 WHERE id = ?")->execute([$id]);
                if ($ids) self::audit($conn, $ctx, $id, 'received_applied', null, count($ids) . ' asset(s) '
                    . ($s['to_type'] === 'location' ? 'moved to ' . recordLocationPath($conn, (int)$s['to_location_id'], isset($s['tenant_id']) && $s['tenant_id'] !== null ? (int)$s['tenant_id'] : null)
                       : ($s['to_type'] === 'person' ? 'assigned to ' . $s['to_person'] : 'received')));
            }
            if ($owns) $conn->commit();
        } catch (Throwable $e) {
            if ($owns && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        if ($m === 'delivered' || $m === 'exception') self::tellCreator($conn, $ctx, $s, $m, $to['name']);
        // Workflows: every move, and the named one when the MEANING changed (so Dispatched ->
        // In transit -> Out for delivery fires "dispatched" once).
        self::fireWorkflow($conn, 'shipment.state_changed', $id, ['old_state' => $s['state_name'], 'old_meaning' => $from]);
        $named = ['in_transit' => 'shipment.dispatched', 'delivered' => 'shipment.delivered', 'received' => 'shipment.received',
                  'exception' => 'shipment.exception', 'closed' => 'shipment.closed'];
        if ($m !== $from && isset($named[$m])) self::fireWorkflow($conn, $named[$m], $id);
        return self::getShipment($conn, $ctx, $id);
    }

    /**
     * The bell (and email, by their Preferences) for whoever CREATED the shipment, when it is
     * delivered (confirm receipt - that is what moves the assets) or hits a delivery exception.
     * Never to the person who moved it, and never undoes the move.
     */
    private static function tellCreator(PDO $conn, ActorContext $ctx, array $s, string $meaning, string $stateName): void
    {
        $creator = (int)($s['created_by_analyst_id'] ?? 0);
        if ($creator <= 0 || $creator === $ctx->actorId) return;
        try {
            require_once __DIR__ . '/notifications.php';
            $type = 'shipment.' . $meaning;
            if (!NotificationsService::typeEnabled($conn, $creator, $type)) return;
            $ref = self::reference((int)$s['id']);
            NotificationsService::notify($conn, ['analyst_id' => $creator, 'event_type' => $type, 'entity_type' => 'shipment',
                'entity_id' => (int)$s['id'], 'entity_ref' => $ref, 'title' => trim($ref . ' ' . (string)$s['title']),
                'body' => $stateName, 'actor_id' => $ctx->actorId ?: null, 'actor_name' => $ctx->actorName ?: null]);
        } catch (Throwable $e) {
            error_log('logistics notice: ' . $e->getMessage());   // a notice never undoes the move
        }
    }

    /**
     * Quick Track: a tracking reference (typed or scanned) -> the shipments that have it, and
     * each service's tracking page for it (the courier may not be known).
     */
    public static function quickTrack(PDO $conn, ActorContext $ctx, string $ref): array
    {
        $ref = trim($ref);
        if ($ref === '') return ['shipments' => [], 'links' => []];
        [$where, $wargs] = self::companyWhere($conn, $ctx);
        $st = $conn->prepare(self::baseSelect() . " WHERE $where AND sh.tracking_ref = ? ORDER BY sh.id DESC LIMIT 20");
        $st->execute(array_merge($wargs, [$ref]));
        $found = array_map(fn($r) => self::shape($conn, $r), $st->fetchAll(PDO::FETCH_ASSOC));
        $links = [];
        foreach (self::services($conn, true) as $sv) {
            if ($u = self::trackingUrl($sv['tracking_url'], $ref)) $links[] = ['service_id' => $sv['id'], 'label' => $sv['label'], 'url' => $u];
        }
        return ['shipments' => $found, 'links' => $links];
    }
}
