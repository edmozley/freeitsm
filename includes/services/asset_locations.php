<?php
/**
 * AssetLocationsService - the rules for saving a location, ONCE.
 *
 * Shared by System -> Locations / Assets -> Settings -> Locations
 * (api/assets/save_asset_location.php) and the REST API
 * (api/v1/resources/locations.php, enterprise readiness: migrating organisational
 * data - departments and locations had no import route). Each caller works out
 * WHICH COMPANY it is acting for and whether it may share; this layer validates,
 * writes and returns the id, or throws ServiceError. It never emits HTTP.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE RULES (moved here unchanged from save_asset_location.php - the messages
 * are the ones the screen has always shown)
 *
 *  - A location is a node in a tree of any depth, and is ONE COMPANY'S: the
 *    Default company's rows are tenant_id NULL, a client's carry its id.
 *  - Its parent must be visible to that company: its own, or shared.
 *  - A move can never put a location inside itself or anything below it.
 *  - SHARED locations (2.6.0, includes/asset_locations.php): tenant_id NULL and
 *    is_shared 1; only someone who can reach every company may create, change,
 *    share or unshare one; a shared location's parent must be shared too; and it
 *    cannot be unshared while another company's assets sit there.
 *  - Editing keeps the owner: tenant_id only changes when a location is shared
 *    or unshared (both give NULL).
 *
 * 🔑 Every guard checks the is_shared COLUMN first, so an install that has not run
 * Database Verification saves exactly as it did before (assetLocationsSharedReady).
 *
 * 🔑 Only the fields sent change. A field missing from $in keeps its stored value
 * (on create: no parent, order 0, not shared). The screen always sends all four,
 * so it behaves as it always did; the REST PATCH sends what it wants changed.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../asset_locations.php';
require_once __DIR__ . '/../functions.php';   // wf_emit()

class AssetLocationsService
{
    /**
     * Create ($id null) or change a location.
     *
     * @param array $in        any of: name, parent_id (int|null), display_order (int), is_shared (bool)
     * @param ?int  $id        the location to change, or null to create one
     * @param int   $tenantId  the company the caller is acting for (the screen's active company,
     *                         or the REST call's company_id / the key's default company)
     * @param bool  $canShare  whether the caller can reach every company (the gate for shared locations)
     * @return int the location's id
     * @throws ServiceError validation, not_found, forbidden or conflict
     */
    public static function save(PDO $conn, array $in, ?int $id, int $tenantId, bool $canShare): int
    {
        $multi        = isMultiTenant($conn);
        $defaultId    = getDefaultTenantId($conn);
        $isDefaultCtx = (!$multi || $tenantId === $defaultId);
        $scopeTenant  = $isDefaultCtx ? null : $tenantId;   // NULL = the Default company
        $sharedReady  = $multi && assetLocationsSharedReady($conn);
        $canShare     = $sharedReady && $canShare;

        $cur = null;
        if ($id !== null) {
            $st = $conn->prepare("SELECT name, parent_id, display_order, tenant_id"
                . ($sharedReady ? ", is_shared" : ", 0 AS is_shared") . " FROM asset_locations WHERE id = ?");
            $st->execute([$id]);
            $cur = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$cur) {
                throw new ServiceError('not_found', 'not_found', 'Location not found');
            }
        }

        // The values to save: what was sent, else what is stored.
        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : trim((string)($cur['name'] ?? ''));
        $parentId = array_key_exists('parent_id', $in)
            ? (($in['parent_id'] === null || $in['parent_id'] === '') ? null : (int)$in['parent_id'])
            : (($cur && $cur['parent_id'] !== null) ? (int)$cur['parent_id'] : null);
        $displayOrder = array_key_exists('display_order', $in) ? (int)$in['display_order'] : (int)($cur['display_order'] ?? 0);
        $wasShared = $cur && (int)$cur['is_shared'] === 1;
        $wantShared = $sharedReady && (array_key_exists('is_shared', $in) ? !empty($in['is_shared']) : $wasShared);

        if ($name === '') {
            throw new ServiceError('validation', 'missing_field', 'Name is required');
        }
        if (mb_strlen($name) > 100) {
            throw new ServiceError('validation', 'invalid_field', 'Name can be at most 100 characters');
        }
        if ($wantShared && !$canShare) {
            throw new ServiceError('forbidden', 'forbidden', 'Only someone with access to every company can share a location.');
        }

        // The parent must exist AND be visible to this company (its own, or shared).
        if ($parentId !== null) {
            [$pfSql, $pfArgs] = assetLocationScope($conn, $tenantId, '');
            $chk = $conn->prepare("SELECT id FROM asset_locations WHERE id = ?" . $pfSql);
            $chk->execute(array_merge([$parentId], $pfArgs));
            if (!$chk->fetchColumn()) {
                throw new ServiceError('validation', 'invalid_field', 'Selected parent location is not available here');
            }
            // A shared child under a private parent would be an orphan in other companies' trees.
            if ($wantShared && !assetLocationIsShared($conn, $parentId)) {
                throw new ServiceError('validation', 'invalid_field', 'A shared location must sit inside another shared location, or at the top level.');
            }
        }

        if ($id === null) {
            if ($wantShared) {
                $conn->prepare("INSERT INTO asset_locations (name, parent_id, display_order, tenant_id, is_shared) VALUES (?, ?, ?, NULL, 1)")
                     ->execute([$name, $parentId, $displayOrder]);
            } else {
                $conn->prepare("INSERT INTO asset_locations (name, parent_id, display_order, tenant_id) VALUES (?, ?, ?, ?)")
                     ->execute([$name, $parentId, $displayOrder, $scopeTenant]);
            }
            $newId = (int)$conn->lastInsertId();
            wf_emit('asset_location', 'created', $newId, $name);
            return $newId;
        }

        // Changing one: this company must own it - or, for a shared one, reach every company.
        $owner = ($cur['tenant_id'] === null) ? null : (int)$cur['tenant_id'];
        if ($wasShared) {
            if (!$canShare) {
                throw new ServiceError('forbidden', 'forbidden', 'That location is shared by every company. Only someone with access to every company can change it.');
            }
            if (!$wantShared) {
                // Unsharing hands it to the Default company: refused while other companies'
                // assets sit there, or they would point at a location they can no longer see.
                $u = $conn->prepare("SELECT COUNT(*) FROM assets WHERE location_id = ? AND tenant_id IS NOT NULL AND tenant_id <> ?");
                $u->execute([$id, $defaultId]);
                $inUse = (int)$u->fetchColumn();
                if ($inUse > 0) {
                    throw new ServiceError('conflict', 'conflict', "{$inUse} asset(s) in other companies are at this location. Move them first, or keep it shared.");
                }
                $sc = $conn->prepare("SELECT COUNT(*) FROM asset_locations WHERE parent_id = ? AND is_shared = 1");
                $sc->execute([$id]);
                if ((int)$sc->fetchColumn() > 0) {
                    throw new ServiceError('conflict', 'conflict', 'Shared locations sit inside this one. Unshare those first.');
                }
            }
        } elseif ($isDefaultCtx) {
            if ($owner !== null) {
                throw new ServiceError('forbidden', 'forbidden', "That's a company's own location — switch to that company to edit it.");
            }
        } else {
            if ($owner === null) {
                throw new ServiceError('forbidden', 'forbidden', 'That location belongs to the Default company — switch to it to manage that location.');
            }
            if ($owner !== $tenantId) {
                throw new ServiceError('forbidden', 'forbidden', 'That location belongs to another company.');
            }
        }

        if ($parentId === $id) {
            throw new ServiceError('validation', 'invalid_field', 'A location cannot be its own parent');
        }
        // Cycle guard: walk up from the proposed parent - reaching this node means the
        // move would put it inside its own subtree.
        if ($parentId !== null) {
            $cursor = $parentId;
            $guard = 0;
            $s = $conn->prepare("SELECT parent_id FROM asset_locations WHERE id = ?");
            while ($cursor !== null) {
                if ($cursor === $id) {
                    throw new ServiceError('validation', 'invalid_field', 'That move would nest a location inside itself');
                }
                $s->execute([$cursor]);
                $r = $s->fetch(PDO::FETCH_ASSOC);
                $cursor = ($r && $r['parent_id'] !== null) ? (int)$r['parent_id'] : null;
                if (++$guard > 1000) break;   // malformed data
            }
        }

        if ($sharedReady && ($wantShared || $wasShared)) {
            // Sharing or unsharing: NULL either way (shared = no one company's; unshared = Default's).
            $conn->prepare("UPDATE asset_locations SET name = ?, parent_id = ?, display_order = ?, is_shared = ?, tenant_id = NULL WHERE id = ?")
                 ->execute([$name, $parentId, $displayOrder, $wantShared ? 1 : 0, $id]);
        } else {
            $conn->prepare("UPDATE asset_locations SET name = ?, parent_id = ?, display_order = ? WHERE id = ?")
                 ->execute([$name, $parentId, $displayOrder, $id]);
        }
        wf_emit('asset_location', 'updated', $id, $name);
        return $id;
    }
}
