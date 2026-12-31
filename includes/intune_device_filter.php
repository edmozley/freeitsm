<?php
/**
 * Which Intune devices the device sync brings in (GH #512).
 *
 * Intune holds every device enrolled in the tenant: company laptops, but also
 * personal phones enrolled for email (BYOD). Some teams want only their
 * company-owned devices as assets. System -> Integrations -> Microsoft 365 ->
 * Intune -> Import -> Devices has a tick per owner Intune reports -
 * Company-owned, Personal, Not known - and the sync brings in only the ticked
 * ones. All three are ticked until somebody changes it, so nothing changes on
 * upgrade.
 *
 * A device that was imported before, and that the filter now leaves out, is NOT
 * deleted and its asset is not touched: the device row stays as it was last
 * imported, is stamped with excluded_datetime, and its asset is listed on
 * System -> Maintenance -> Assets whose Intune device is left out, for a person
 * to check. Its Intune tab says so too. If the filter (or the device's owner in
 * Intune) changes back, the next sync imports it again and clears the stamp.
 *
 * Setting: system_settings.intune_device_owners - the ticked owners, comma
 * separated in a fixed order ("company,personal"); '' means all three (today's
 * behaviour), and is what is stored when all three are ticked.
 *
 * @wiki Asset-Reconciliation-Developer-Guide
 */

/** The owners Intune reports (managedDeviceOwnerType), in the order the page shows them. */
const INTUNE_OWNER_TYPES = ['company', 'personal', 'unknown'];

/**
 * The owners to import, from the stored setting, or null for "all of them".
 *
 * @param ?string $stored  system_settings.intune_device_owners
 * @return ?string[]       e.g. ['company'], or null when every owner is imported
 */
function intuneAllowedOwnerTypes(?string $stored): ?array
{
    $picked = array_values(array_intersect(INTUNE_OWNER_TYPES, array_map('trim', explode(',', (string)$stored))));
    // Nothing (or every owner) ticked means no filter. TRAP: an empty list must
    // never mean "import nothing" - a setting that failed to save, or a value
    // from an older build, would then stop every device from being imported.
    if (!$picked || count($picked) === count(INTUNE_OWNER_TYPES)) return null;
    return $picked;
}

/**
 * The setting as it is stored, from what the page sent: only known owners, in
 * the fixed order, '' when all are ticked. Throws when none is ticked - the
 * page refuses that too, because it would import nothing.
 *
 * @param mixed $raw  a comma-separated string or a list of owners
 */
function intuneCleanOwnerSetting($raw): string
{
    $list = is_array($raw) ? $raw : explode(',', (string)$raw);
    $picked = array_values(array_intersect(INTUNE_OWNER_TYPES, array_map(fn($v) => strtolower(trim((string)$v)), $list)));
    if (!$picked) {
        throw new InvalidArgumentException('Tick at least one kind of device to import.');
    }
    return count($picked) === count(INTUNE_OWNER_TYPES) ? '' : implode(',', $picked);
}

/**
 * The owner of one managedDevice as the filter reads it: company, personal or
 * unknown. Anything Intune reports that is not company or personal counts as
 * unknown, so a value Microsoft adds later is never silently dropped.
 *
 * @param array $device  one managedDevice object from Graph
 */
function intuneDeviceOwner(array $device): string
{
    $owner = strtolower(trim((string)($device['managedDeviceOwnerType'] ?? '')));
    return in_array($owner, ['company', 'personal'], true) ? $owner : 'unknown';
}

/**
 * Whether the sync imports this device.
 *
 * @param array    $device   one managedDevice object from Graph
 * @param ?array   $allowed  intuneAllowedOwnerTypes(); null imports everything
 */
function intuneDeviceAllowed(array $device, ?array $allowed): bool
{
    return $allowed === null || in_array(intuneDeviceOwner($device), $allowed, true);
}

/**
 * Whether intune_devices.excluded_datetime exists yet (Database Verification
 * adds it). Without it the filter still keeps new devices out, but cannot mark
 * the ones imported before - the sync's message says so.
 */
function intuneExcludedColumnReady(PDO $conn): bool
{
    static $ready = [];
    $key = spl_object_id($conn);
    if (!isset($ready[$key])) {
        try {
            $ready[$key] = (bool)$conn->query("SHOW COLUMNS FROM intune_devices LIKE 'excluded_datetime'")->fetch();
        } catch (Throwable $e) {
            $ready[$key] = false;
        }
    }
    return $ready[$key];
}

/**
 * " AND <alias>.excluded_datetime IS NULL" - the one check every step after the fetch adds,
 * so a device the import filter now leaves out gets NO further Intune-driven update
 * (#674, @srinivasansanthosh): no app sync, no disks, no primary user, no asset type, no
 * hostname, no last seen. Empty before Database Verification adds the column.
 *
 * TRAP: a step that reads intune_devices without this acts on an excluded device's
 * FROZEN values (they are never upserted again) - or, for the app sync, on live Graph
 * data. A device that comes back and qualifies has its stamp cleared in the same run
 * (intuneClearExcludedSince) BEFORE these steps, so it is picked up again at once.
 *
 * @param string $alias  the intune_devices alias in the caller's query, written in code
 */
function intuneNotExcludedSql(PDO $conn, string $alias): string
{
    return intuneExcludedColumnReady($conn) ? " AND {$alias}.excluded_datetime IS NULL" : '';
}

/**
 * The devices in scope as a FROM source that keeps the name intune_devices - for the
 * reporting queries (the Intune dashboard, its drill-down, the Report Pack blocks), so a
 * device the import filter left out is not counted with its frozen values (#674). A
 * derived table, so each query's own WHERE / GROUP BY / column names stay as written:
 * "FROM " . intuneInScopeSource($conn) in place of "FROM intune_devices".
 */
function intuneInScopeSource(PDO $conn): string
{
    return intuneExcludedColumnReady($conn)
        ? '(SELECT * FROM intune_devices WHERE excluded_datetime IS NULL) intune_devices'
        : 'intune_devices';
}

/**
 * The Intune ids, of those given, that are already in intune_devices - the
 * devices imported before that the filter now leaves out.
 *
 * @param string[] $intuneIds
 * @return string[]
 */
function intuneKnownDeviceIds(PDO $conn, array $intuneIds): array
{
    $known = [];
    foreach (array_chunk(array_values(array_unique($intuneIds)), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $conn->prepare("SELECT intune_id FROM intune_devices WHERE intune_id IN ($in)");
        $st->execute($chunk);
        $known = array_merge($known, $st->fetchAll(PDO::FETCH_COLUMN));
    }
    return $known;
}

/**
 * Stamp devices imported before as left out by the filter. A device already
 * stamped keeps its first date, so the list can say since when.
 *
 * @param string[] $intuneIds  Intune ids already in intune_devices
 * @return int  how many were stamped by this call (newly left out)
 */
function intuneMarkExcluded(PDO $conn, array $intuneIds): int
{
    if (!$intuneIds || !intuneExcludedColumnReady($conn)) return 0;
    $n = 0;
    foreach (array_chunk(array_values(array_unique($intuneIds)), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $conn->prepare("UPDATE intune_devices SET excluded_datetime = UTC_TIMESTAMP()
                               WHERE intune_id IN ($in) AND excluded_datetime IS NULL");
        $st->execute($chunk);
        $n += $st->rowCount();
    }
    return $n;
}

/**
 * Clear the stamp on devices this sync imported again - the filter, or the
 * device's owner in Intune, changed back. The sync upserts every device it
 * imports, which moves last_seen_local to now; a device it left out is not
 * written, so its last_seen_local stays older than the run.
 *
 * @param string $runStart  UTC 'Y-m-d H:i:s' taken before the first device was written
 * @return int  how many were brought back
 */
function intuneClearExcludedSince(PDO $conn, string $runStart): int
{
    if (!intuneExcludedColumnReady($conn)) return 0;
    $st = $conn->prepare("UPDATE intune_devices SET excluded_datetime = NULL
                           WHERE excluded_datetime IS NOT NULL AND last_seen_local >= ?");
    $st->execute([$runStart]);
    return $st->rowCount();
}

/**
 * The end of a device sync's filter work: stamp the devices imported before that
 * this run left out, and clear the stamp on any it imported again. Never deletes
 * a device or touches an asset. Called by intuneRunSync() once every page is read.
 *
 * @param string[] $leftOut   Intune ids this run left out (new ones and ones imported before)
 * @param string   $runStart  UTC time taken before the run wrote its first device
 * @return array{left_out:int,newly:int,back:int}  left out this run, newly stamped, imported again
 */
function intuneSettleExcluded(PDO $conn, array $leftOut, string $runStart): array
{
    $out = ['left_out' => count(array_unique($leftOut)), 'newly' => 0, 'back' => 0];
    if ($leftOut) {
        $out['newly'] = intuneMarkExcluded($conn, intuneKnownDeviceIds($conn, $leftOut));
    }
    $out['back'] = intuneClearExcludedSince($conn, $runStart);
    return $out;
}

/**
 * Assets whose Intune device the filter now leaves out: the rows System ->
 * Maintenance lists. One row per asset (a laptop with two device records is
 * listed once, with its newest). An asset with another device that is still
 * imported is not listed: it is still a device the filter keeps.
 *
 * @return array<int,array{asset_id:int,hostname:?string,device_name:?string,owner:?string,excluded_datetime:string,last_sync_datetime:?string}>
 */
function intuneExcludedAssets(PDO $conn, int $limit = 500): array
{
    if (!intuneExcludedColumnReady($conn)) return [];
    $st = $conn->prepare(
        "SELECT a.id AS asset_id, a.hostname, d.device_name, d.managed_device_owner_type AS owner,
                d.excluded_datetime, d.last_sync_datetime
           FROM intune_devices d
           JOIN assets a ON a.id = d.asset_id
          WHERE d.excluded_datetime IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM intune_devices d3   -- another device on it is still imported
                             WHERE d3.asset_id = d.asset_id AND d3.excluded_datetime IS NULL)
            AND d.id = (SELECT d2.id FROM intune_devices d2
                         WHERE d2.asset_id = d.asset_id AND d2.excluded_datetime IS NOT NULL
                         ORDER BY d2.excluded_datetime DESC, d2.id DESC LIMIT 1)
          ORDER BY d.excluded_datetime DESC, a.hostname
          LIMIT " . max(1, (int)$limit)
    );
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** How many assets intuneExcludedAssets() lists: one COUNT, for the Maintenance card. */
function intuneCountExcludedAssets(PDO $conn): int
{
    if (!intuneExcludedColumnReady($conn)) return 0;
    return (int)$conn->query(
        "SELECT COUNT(DISTINCT d.asset_id) FROM intune_devices d
           JOIN assets a ON a.id = d.asset_id
          WHERE d.excluded_datetime IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM intune_devices d3   -- another device on it is still imported
                             WHERE d3.asset_id = d.asset_id AND d3.excluded_datetime IS NULL)"
    )->fetchColumn();
}
