<?php
require_once __DIR__ . "/tenancy.php";   // isMultiTenant(), tenantIdsFilter(), getDefaultTenantId()
/**
 * Asset locations: which ones a company can see, including SHARED ones (2.6.0).
 *
 * Locations were purely per-company on purpose: a client's sites are its own.
 * A customer asked for locations shared across companies, such as a data centre
 * or head office that several clients' kit sits in. So a location can now be
 * marked shared, and every company can pick it, alongside its own private ones.
 *
 * THE RULES, and why:
 *
 *  - A shared location is stored with tenant_id NULL and is_shared = 1. NULL
 *    because it belongs to no one company: a company-owned shared location would
 *    vanish from every client the day its owner was deleted (the tenant FK
 *    cascades). A NULL-tenant location that is NOT shared belongs to the Default
 *    company (it was there before there were companies) - see "WHICH LOCATIONS A
 *    COMPANY MAY SEE" below: decided 26 Dec 2026, the one rule for every reader.
 *
 *  - A shared location's PARENT must be shared too (or it has none). Otherwise
 *    another company would see a child whose parent it cannot see, and the tree
 *    would draw an orphan.
 *
 *  - Only an analyst who can reach EVERY company may create, change or delete a
 *    shared location. Editing one changes what every client sees, and deleting
 *    one clears it from every client's assets.
 *
 * 🔑 Every guard checks the COLUMN first: `is_shared` does not exist until
 * Database Verification has run, and the asset screen must keep working on an
 * install that has pulled the update but not run it yet.
 */

require_once __DIR__ . '/tenancy.php';

/**
 * Who may read or change the locations list (GH #311).
 *
 * Locations live in two places since #311: System -> Locations, for administrators,
 * and Assets -> Settings -> Locations, for the asset managers who have always kept
 * them. Both use these same endpoints, so the gate has to let either in:
 *
 *  - an ADMINISTRATOR always - including when the Assets module is switched off,
 *    because the list now serves forms (and later people and tickets) as well;
 *  - anyone else needs Assets, and to change the list, the assets.locations
 *    permission (exactly the rule before #311).
 *
 * Exits with the usual JSON refusal; returns only when access is allowed.
 *
 * @param bool $manage  true for create / change / delete, false for reading the list
 */
function locationsRequireAccessJson(bool $manage): void
{
    if (!isset($_SESSION['analyst_id'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Not authenticated']);
        exit;
    }
    try {
        if (analystIsAdmin(connectToDatabase(), (int)$_SESSION['analyst_id'])) return;
    } catch (Throwable $e) {
        // fall through to the ordinary checks, which fail closed
    }
    requireModuleAccessJson('assets');
    if ($manage) {
        require_once __DIR__ . '/rbac.php';
        requireCapabilityJson(Cap::ASSETS_LOCATIONS);   // settings write - see docs/design/rbac.md
    }
}

/** Has Database Verification added asset_locations.is_shared yet? */
function assetLocationsSharedReady(PDO $conn): bool {
    return tenancyColumnExists($conn, 'asset_locations', 'is_shared');
}

/**
 * The locations one company may see: its own plus every shared one.
 *
 * @param string $alias the asset_locations alias ('' for none)
 * @return array [sqlFragment, params] to append to a WHERE
 */
function assetLocationScope(PDO $conn, int $tenantId, string $alias = 'l'): array {
    $qualified = $alias === '' ? 'tenant_id' : "$alias.tenant_id";
    [$sql, $args] = tenantScopeSqlFor($conn, $tenantId, $qualified);
    if ($sql === '' || !assetLocationsSharedReady($conn)) {
        return [$sql, $args];
    }
    $shared = $alias === '' ? 'is_shared' : "$alias.is_shared";
    // Strip the leading " AND " so the company clause and the shared clause can
    // be OR-ed inside one bracket. Precedence is the whole guard here.
    return [" AND ((" . substr($sql, 5) . ") OR $shared = 1)", $args];
}

/**
 * Is this location shared? False for a missing row or an un-verified install.
 *
 * @param int $locationId  the asset_locations id to check
 */
function assetLocationIsShared(PDO $conn, int $locationId): bool {
    if (!assetLocationsSharedReady($conn)) {
        return false;
    }
    $s = $conn->prepare("SELECT is_shared FROM asset_locations WHERE id = ?");
    $s->execute([$locationId]);
    return (int)$s->fetchColumn() === 1;
}

/* ───────────────────────────────────────────────────────────────────────────────
   WHICH LOCATIONS A COMPANY MAY SEE - one rule, for every reader.

   TRAP: a location with no company (tenant_id NULL) belongs to the DEFAULT company
   only. Only a location marked Shared (is_shared = 1) is seen by every company.
   Decided 26 Dec 2026 (Ed): the rule the Locations screens, the location service and
   the REST "get one location" call already followed. An older generic config rule
   (getTenantConfigRows / tenantConfigScope) treats every NULL row as global - it must
   NOT be used for locations.

   So a location's name or its place in the tree is only ever shown to a reader whose
   companies may see it; a path stops at an ancestor they may not see, rather than
   naming it; a location a record's company may not use is never accepted for it.
   ─────────────────────────────────────────────────────────────────────────────── */

/**
 * assetLocationScope() for SEVERAL companies: own (NULL rows for Default) plus shared.
 * ['', []] for no restriction (null) or a single-company install; an empty list still
 * sees the shared ones.
 *
 * @param ?int[] $tenantIds  the reader's companies; null = every company
 * @param string $alias  the asset_locations alias ('' for none) - a code literal
 */
function assetLocationScopeFor(PDO $conn, ?array $tenantIds, string $alias = 'l'): array {
    if ($tenantIds === null || !isMultiTenant($conn)) return ['', []];
    $qualified = $alias === '' ? 'tenant_id' : "$alias.tenant_id";
    [$sql, $args] = tenantIdsFilter($conn, $tenantIds, $qualified);
    if (!assetLocationsSharedReady($conn)) return [$sql, $args];
    $shared = $alias === '' ? 'is_shared' : "$alias.is_shared";
    return [" AND ((" . substr($sql, 5) . ") OR $shared = 1)", $args];
}

/**
 * The locations these companies may see, id => ['name', 'parent_id'] - the tree every path
 * is built from. Cached per connection and set of companies.
 *
 * @param ?int[] $tenantIds  null = every location
 */
function assetLocationVisibleTree(PDO $conn, ?array $tenantIds): array {
    static $cache = [];
    $ids = $tenantIds === null ? null : array_values(array_unique(array_map('intval', $tenantIds)));
    if ($ids !== null) sort($ids);
    $key = spl_object_id($conn) . '|' . ($ids === null ? '*' : implode(',', $ids));
    if (isset($cache[$key])) return $cache[$key]['tree'];
    [$sql, $args] = assetLocationScopeFor($conn, $ids, 'l');
    $tree = [];
    $st = $conn->prepare("SELECT l.id, l.name, l.parent_id FROM asset_locations l WHERE 1=1" . $sql);
    $st->execute($args);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tree[(int)$r['id']] = ['name' => (string)$r['name'], 'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null];
    }
    // The connection is kept with its entry, so a later connection can never reuse its id.
    $cache[$key] = ['conn' => $conn, 'tree' => $tree];
    return $tree;
}

/**
 * "UK › London › Office 1" from a visible tree: null when the location itself is not in
 * it; stops at the first ancestor that is not, without naming it.
 *
 * @param array $tree  from assetLocationVisibleTree()
 * @param ?int $locationId  the location; null gives null
 */
function assetLocationPathIn(array $tree, ?int $locationId, string $sep = ' › '): ?string {
    if ($locationId === null || !isset($tree[$locationId])) return null;
    $parts = [];
    $id = $locationId;
    $guard = 0;
    while ($id !== null && isset($tree[$id]) && $guard++ < 50) {
        array_unshift($parts, $tree[$id]['name']);
        $id = $tree[$id]['parent_id'];
    }
    return implode($sep, $parts);
}

/**
 * The companies whose locations a record in $tenantId may use: that company (NULL = the
 * Default company), as a list for assetLocationScopeFor().
 *
 * @param ?int $tenantId  the record's company; null = the Default company
 */
function assetLocationRecordCompanies(PDO $conn, ?int $tenantId): array {
    return [$tenantId ?? getDefaultTenantId($conn)];
}

/** May a record of company $tenantId use location $locationId (its own, or shared)? */
function assetLocationUsableBy(PDO $conn, int $locationId, ?int $tenantId): bool {
    return isset(assetLocationVisibleTree($conn, assetLocationRecordCompanies($conn, $tenantId))[$locationId]);
}

/**
 * The rule as a correlated SQL condition: location $locAlias may be shown for the record
 * whose company column is $recordTenantCol - the record's company's own (NULL = the Default
 * company, on either side) or shared. ['', []] on a single-company install. For a JOIN's ON
 * or a WHERE: " AND (...)".
 *
 * @param string $locAlias  the asset_locations alias - a code literal
 * @param string $recordTenantCol  the record's qualified company column, e.g. 'a.tenant_id' - a code literal
 */
function assetLocationUsableSql(PDO $conn, string $locAlias, string $recordTenantCol): array {
    if (!isMultiTenant($conn)) return ['', []];
    $d = getDefaultTenantId($conn);
    $own = "COALESCE($locAlias.tenant_id, ?) = COALESCE($recordTenantCol, ?)";
    if (!assetLocationsSharedReady($conn)) return [" AND $own", [$d, $d]];
    return [" AND ($locAlias.is_shared = 1 OR $own)", [$d, $d]];
}

/**
 * assetLocationUsableSql() with no placeholders - for a JOIN's ON clause whose query's
 * placeholders must not move. The Default company's id is written in as an integer.
 * '' on a single-company install.
 *
 * @param string $locAlias  the asset_locations alias - a code literal
 * @param string $recordTenantCol  the record's qualified company column - a code literal
 */
function assetLocationUsableOn(PDO $conn, string $locAlias, string $recordTenantCol): string {
    if (!isMultiTenant($conn)) return '';
    $d = (int)getDefaultTenantId($conn);
    $own = "COALESCE($locAlias.tenant_id, $d) = COALESCE($recordTenantCol, $d)";
    return assetLocationsSharedReady($conn) ? " AND ($locAlias.is_shared = 1 OR $own)" : " AND $own";
}
