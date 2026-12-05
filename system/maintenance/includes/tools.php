<?php
/**
 * Maintenance tools registry - single source of truth (GH #263).
 *
 * System -> Maintenance gathers the tools that find data left behind - a ticket
 * in a department that was deleted, a person whose directory source was deleted
 * - and put it right. Each entry is one card on system/maintenance/index.php.
 *
 * A tool keeps its own page and URL (Orphaned tickets is still
 * system/orphaned-tickets/): 'url' is relative to system/, like an area's in
 * getSystemAreas(), so its help page keeps the same slug and old links work.
 *
 * Each entry:
 *   url, icon      the tool's page (relative to system/) and a systemAreaIcon() key
 *   title, desc,   i18n keys, as an area's - the System search and the help
 *   keywords       landing read them too
 *   count          optional fn(PDO): int - how many items the tool has found,
 *                  shown on its card. ONE cheap query: the page runs every
 *                  count each time it opens.
 *
 * ADDING A TOOL: add its entry here and give it a help page (system/help/,
 * keyed by the same slug in _registry.php). The card, the System search and
 * the help card follow from the entry.
 *
 * @wiki System
 */

/**
 * Every Maintenance tool, in display order.
 *
 * @return array<int,array<string,mixed>> */
function getMaintenanceTools(): array
{
    return [
        [
            'url'      => 'orphaned-tickets/',
            'icon'     => 'orphaned',
            'title'    => 'system.landing.orphaned_title',
            'desc'     => 'system.landing.orphaned_desc',
            'keywords' => 'system.landing.orphaned_keywords',
            'count'    => 'maintenanceCountOrphanedTickets',
        ],
        // Imported people (#261): counts the people whose directory source was
        // deleted - the list that needs a decision whatever the sources are.
        [
            'url'      => 'directory-maintenance/',
            'icon'     => 'imported_people',
            'title'    => 'system.landing.imported_people_title',
            'desc'     => 'system.landing.imported_people_desc',
            'keywords' => 'system.landing.imported_people_keywords',
            'count'    => 'maintenanceCountImportedPeople',
        ],
        // Assets whose Intune user differs (GH #335): a holder here, while a
        // linked device names somebody else as its primary user in Intune.
        [
            'url'      => 'intune-user-mismatch/',
            'icon'     => 'intune_mismatch',
            'title'    => 'system.landing.intune_mismatch_title',
            'desc'     => 'system.landing.intune_mismatch_desc',
            'keywords' => 'system.landing.intune_mismatch_keywords',
            'count'    => 'maintenanceCountIntuneMismatch',
        ],
        // Assets whose Intune device is left out (GH #512): imported before, now
        // left out by the import filter - kept, not deleted, to be checked.
        [
            'url'      => 'intune-left-out/',
            'icon'     => 'intune_left_out',
            'title'    => 'system.landing.intune_left_out_title',
            'desc'     => 'system.landing.intune_left_out_desc',
            'keywords' => 'system.landing.intune_left_out_keywords',
            'count'    => 'maintenanceCountIntuneLeftOut',
        ],
        // Locations in use (GH #311): where a refused location delete is resolved -
        // everything that points at a location, moved or cleared at once. No count:
        // a location in use is normal, not something left behind.
        [
            'url'      => 'locations-in-use/',
            'icon'     => 'locations',
            'title'    => 'system.landing.locations_in_use_title',
            'desc'     => 'system.landing.locations_in_use_desc',
            'keywords' => 'system.landing.locations_in_use_keywords',
        ],
        // Deleted folders kept (GH #293): the Files recycle bin's retention job never
        // deletes a folder holding anything its deleter could not have deleted by hand.
        // The count is those past their date - kept only because of that.
        [
            'url'      => 'files-held/',
            'icon'     => 'files_held',
            'title'    => 'system.landing.files_held_title',
            'desc'     => 'system.landing.files_held_desc',
            'keywords' => 'system.landing.files_held_keywords',
            'count'    => 'maintenanceCountFilesHeld',
        ],
        // Delete records (GH #530): an asset or a person made by mistake, after seeing
        // everything that depends on it, into a bin of its own. No count: nothing is
        // "left behind" until somebody picks a record.
        [
            'url'      => 'delete-records/',
            'icon'     => 'delete_records',
            'title'    => 'system.landing.delete_records_title',
            'desc'     => 'system.landing.delete_records_desc',
            'keywords' => 'system.landing.delete_records_keywords',
        ],
    ];
}

/**
 * Deleted folders kept: the ones past their date in the recycle bin, kept only
 * because whoever deleted them could not delete everything in them
 * (FilesRecycleService::heldEntries(), the list the page shows).
 */
function maintenanceCountFilesHeld(PDO $conn): int
{
    require_once __DIR__ . '/../../../includes/services/files_recycle.php';
    return count(array_filter(FilesRecycleService::heldEntries($conn), fn($h) => $h['due']));
}

/**
 * Assets whose Intune device is left out: one COUNT, the rule the page lists by
 * (intuneExcludedAssets()).
 */
function maintenanceCountIntuneLeftOut(PDO $conn): int
{
    require_once __DIR__ . '/../../../includes/intune_device_filter.php';
    return intuneCountExcludedAssets($conn);
}

/**
 * Assets whose Intune user differs: one COUNT, the rule the page lists by
 * (intuneAssetsWithDifferentUser()).
 */
function maintenanceCountIntuneMismatch(PDO $conn): int
{
    require_once __DIR__ . '/../../../includes/intune_user_history.php';
    return intuneCountAssetsWithDifferentUser($conn);
}

/**
 * How many items a tool has found, or null when it has no count or it could not
 * be asked (a table Database Verification has not made yet, say) - the card
 * then shows none, rather than the page failing.
 *
 * @param array $tool  one entry of getMaintenanceTools()
 */
function maintenanceToolCount(PDO $conn, array $tool): ?int
{
    $fn = $tool['count'] ?? null;
    if (!$fn || !is_callable($fn)) return null;
    try {
        return (int)$fn($conn);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Imported people: still flagged as imported by a directory source that no
 * longer exists - DirectoryMaintenance's orphans, across every company.
 */
function maintenanceCountImportedPeople(PDO $conn): int
{
    require_once __DIR__ . '/../../../includes/services/directory_maintenance.php';
    return DirectoryMaintenance::orphanCount($conn);
}

/**
 * Orphaned tickets: a department_id with no department behind it, binned
 * tickets aside - the same rule as api/system/get_orphaned_tickets.php.
 */
function maintenanceCountOrphanedTickets(PDO $conn): int
{
    return (int)$conn->query(
        "SELECT COUNT(*) FROM tickets t
           LEFT JOIN departments d ON d.id = t.department_id
          WHERE t.department_id IS NOT NULL AND d.id IS NULL
            AND t.deleted_datetime IS NULL"
    )->fetchColumn();
}
