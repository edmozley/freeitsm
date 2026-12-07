<?php
/**
 * Global Search: the index version, the two scope builders (a signed-in
 * analyst; a REST API key or MCP) and the pickers' data. The switches are in
 * switch.php.
 *
 * A scope is built by its CALLER and handed to GlobalSearchService, never read
 * from the session inside the service: the API has no session, and a scope that
 * quietly came from somewhere else is how one caller ends up with another's
 * permissions.
 */

require_once __DIR__ . '/switch.php';   // the settings and who may search
require_once __DIR__ . '/search.php';
require_once __DIR__ . '/../tenancy.php';

/** system_settings key recording which corpus shape the last full rebuild wrote. */
const SEARCH_INDEX_VERSION_SETTING = 'search_index_version';
/** 2 = the corpus holds tasks, changes, problems, contracts and projects too. */
const SEARCH_INDEX_VERSION = 2;

/** Has a full rebuild indexed the record types Global Search needs? */
function searchIndexCurrent(PDO $conn): bool
{
    return (int)globalSearchSettingGet($conn, SEARCH_INDEX_VERSION_SETTING) >= SEARCH_INDEX_VERSION;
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
 * The scope for a REST API key: never wider than the key, nor than its analyst.
 *
 * Modules = the analyst's grants now ∩ the modules whose resource the key may
 * read. Companies = readerCompanyScope() of the key's analyst and the key's own
 * list: never more than either (null means every company, which on a
 * multi-company install becomes an explicit list). Built through
 * searchScopeForAnalyst(), so it carries record_clause (R2) and is cut to the
 * analyst's companies once more there (R1). Internal notes only with
 * ticket_notes:read; documents only with documents:read.
 *
 * The MCP server passes $byKeyPermissions = false: an MCP key carries mcp.read,
 * not resource permissions, and its promise is "what the key's analyst may see,
 * in the key's companies" - so the analyst's modules decide, as for its other tools.
 *
 * @param array $apiKey  the authenticated key: analyst_id, permissions, company_scope
 * @param bool $byKeyPermissions  false = the analyst's modules, internal notes and documents (MCP)
 * @param ?string $ticketText  MCP only: the key's ticket text level (mcpTicketTextLevel()) - 'none' searches
 *                             a ticket's subject only, 'notes' adds staff notes, 'messages' adds the messages and
 *                             their attachments. A key must not learn by searching what it may not read (the TRAP
 *                             on mcpTicketTextLevel()). null = no limit (REST: tickets:read already reads them).
 */
function searchScopeForApiKey(PDO $conn, array $apiKey, bool $byKeyPermissions = true, ?string $ticketText = null): array
{
    $analystId = (int)($apiKey['analyst_id'] ?? 0);
    $perms = $apiKey['permissions'] ?? [];
    $can = fn(string $res) => !$byKeyPermissions || (isset($perms[$res]) && in_array('read', (array)$perms[$res], true));

    $keyModules = [];
    foreach (searchApiModuleResources() as $module => $res) if ($can($res)) $keyModules[] = $module;
    $grants = modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, $analystId));
    // Documents follow the modules of the records they hang off (their own
    // clause), so through a key only records of these modules; a key without
    // the documents resource gets no documents at all - below.
    $modules = $grants === null ? $keyModules : array_values(array_intersect($keyModules, $grants));

    $overrides = [
        'tenant_id'        => null,
        'require_ticket'   => false,
        'include_internal' => true,                       // internal-audience articles: judged by the article clause
        'exclude_internal_notes' => !$can('ticket_notes'),   // internal notes need ticket_notes.read
        'allowed_modules'  => array_values(array_unique($modules)),
    ];
    $keyScope = $apiKey['company_scope'] ?? null;
    if (!isMultiTenant($conn)) {
        $overrides['tenant_ids'] = null;
        $overrides['include_default'] = true;
    } else {
        // readerCompanyScope(): the one "narrow, never widen" rule REST and the
        // services share - the key's list cut back to its analyst's companies
        // (searchScopeForAnalyst() cuts again, R1). null = every company.
        if ($keyScope !== null && !is_array($keyScope)) {
            $ids = [];   // anything else: no company. Fail closed.
        } else {
            $ids = readerCompanyScope($conn, $analystId, $keyScope)
                ?? array_map('intval', $conn->query("SELECT id FROM tenants")->fetchAll(PDO::FETCH_COLUMN));
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $overrides['tenant_ids'] = $ids;
        $overrides['include_default'] = in_array(getDefaultTenantId($conn), $ids, true);
    }
    require_once __DIR__ . '/../knowledge/visibility.php';
    $overrides['knowledge_viewer'] = KnowledgeViewer::forApiKey($conn, $apiKey);

    // MCP and Talk (a ticket text level is given): the answer goes to an AI, so confidential
    // tickets stay out entirely unless Tickets -> Settings allows them to AI.
    if ($ticketText !== null) {
        require_once __DIR__ . '/../ticket_sensitivity.php';
        $overrides['exclude_confidential_tickets'] = ticketAiExclusionSql($conn) !== '';
    }
    if ($ticketText !== null && $ticketText !== 'messages') {
        $overrides['exclude_source_types'] = $ticketText === 'notes'
            ? [SEARCH_SOURCE_EMAIL, SEARCH_SOURCE_ATTACHMENT]
            : [SEARCH_SOURCE_EMAIL, SEARCH_SOURCE_ATTACHMENT, SEARCH_SOURCE_NOTE];
    }
    // Documents are found through the records they hang off, in every module the
    // analyst has - as on the page - not only the seven this search lists
    // (searchScopeForAnalyst() builds the document clause from it).
    $overrides['document_modules'] = $grants;

    $out = searchScopeForAnalyst($conn, $analystId, $overrides);
    if (!$can('documents')) {
        $out['document_clause'] = [SEARCH_NO_DOCUMENTS_CLAUSE, []];
    }
    return $out;
}

/**
 * What the search box's pickers offer this analyst: the groups they may search
 * (for in:), the companies they may access (for company:, none on a
 * single-company install) and whether there is more than one company.
 *
 * @param int $analystId  who is searching
 * @return array{groups: array<array{key:string,label:string}>, companies: array<array{id:int,name:string}>, multi_company: bool}
 */
function globalSearchPickerData(PDO $conn, int $analystId): array
{
    $multi = isMultiTenant($conn);
    $groups = [];
    foreach (searchAllowedGroups(searchScopeForAnalystAllCompanies($conn, $analystId)) as $g) {
        $groups[] = ['key' => $g, 'label' => function_exists('t') ? t('search.groups.' . $g) : $g];
    }
    $companies = [];
    if ($multi) {
        $ids = array_values(array_unique(array_map('intval', getAccessibleTenantIds($conn, $analystId))));
        if ($ids) {
            $st = $conn->prepare("SELECT id, name FROM tenants WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY name");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $companies[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }
    }
    return ['groups' => $groups, 'companies' => $companies, 'multi_company' => $multi];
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
