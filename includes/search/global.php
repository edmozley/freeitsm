<?php
/**
 * Global Search: the index version and the every-company scope builder.
 *
 * A scope is built by its CALLER and handed to GlobalSearchService, never read
 * from the session inside the service: the API has no session, and a scope that
 * quietly came from somewhere else is how one caller ends up with another's
 * permissions.
 */

require_once __DIR__ . '/search.php';
require_once __DIR__ . '/../tenancy.php';

/** system_settings key recording which corpus shape the last full rebuild wrote. */
const SEARCH_INDEX_VERSION_SETTING = 'search_index_version';
/** 2 = the corpus holds tasks, changes, problems, contracts and projects too. */
const SEARCH_INDEX_VERSION = 2;

/** Has a full rebuild indexed the record types Global Search needs? */
function searchIndexCurrent(PDO $conn): bool
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([SEARCH_INDEX_VERSION_SETTING]);
        return (int)$st->fetchColumn() >= SEARCH_INDEX_VERSION;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Write one system_settings row.
 *
 * @param string $key  the setting_key
 * @param string $value  the value to store
 */
function globalSearchSettingPut(PDO $conn, string $key, string $value): void
{
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
}

/**
 * The companies `company:` names that this caller may see - every one of them
 * when two share the name, since the search cannot tell which was meant. A
 * company that does not exist and one the caller cannot reach give the same
 * answer - none - so the search never confirms that a company exists.
 *
 * @param string $name  as typed - matched case-insensitively against the whole name
 * @param int[] $tenantIds  the companies the caller may see
 * @return int[]  in id order; empty when none
 */
function searchResolveCompanies(PDO $conn, string $name, array $tenantIds): array
{
    $ids = array_values(array_unique(array_map('intval', $tenantIds)));
    if (!$ids || trim($name) === '') return [];
    $st = $conn->prepare("SELECT id FROM tenants WHERE LOWER(name) = LOWER(?) AND id IN ("
                         . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id");
    $st->execute(array_merge([trim($name)], $ids));
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The scope for an analyst searching every company they may see.
 *
 * On a single-company install there is no company filter at all, as today.
 * Otherwise the company list is explicit (getAccessibleTenantIds), and the
 * Default company's NULL rows are in only when the Default company is in that
 * list - allAccessibleTenantsFilter()'s rule.
 *
 * @param int $analystId  who is searching
 * @param array $overrides  further scope keys (tests; the service's narrowing)
 */
function searchScopeForAnalystAllCompanies(PDO $conn, int $analystId, array $overrides = []): array
{
    $base = ['tenant_id' => null, 'require_ticket' => false, 'include_internal' => true];
    if (isMultiTenant($conn)) {
        $ids = array_values(array_unique(array_map('intval', getAccessibleTenantIds($conn, $analystId))));
        $base['tenant_ids']      = $ids;
        $base['include_default'] = in_array(getDefaultTenantId($conn), $ids, true);
    } else {
        $base['tenant_ids']      = null;
        $base['include_default'] = true;
    }
    return searchScopeForAnalyst($conn, $analystId, array_merge($base, $overrides));
}

/**
 * The groups this scope may search, in display order.
 *
 * @param array $scope  a scope from one of the builders above
 * @return string[]
 */
function searchAllowedGroups(array $scope): array
{
    $mods = $scope['allowed_modules'] ?? null;
    $out = [];
    foreach (array_keys(searchGroups()) as $g) {
        if ($g === 'documents') {
            $docsOff = searchScopeExcludesDocuments($scope);
            if (!$docsOff && (!function_exists('documentAccessibleTypes') || documentAccessibleTypes($mods))) $out[] = $g;
            continue;
        }
        $module = $g === 'tickets' ? 'tickets' : ($g === 'knowledge' ? 'knowledge' : (searchRecordTypes()[searchSourceTypesForGroup($g)[0]]['module'] ?? $g));
        if ($mods === null || in_array($module, $mods, true)) $out[] = $g;
    }
    return $out;
}
