<?php
/**
 * FreeITSM REST API v1 — Global Search (GET /search).
 *
 * The same search as the results page, through GlobalSearchService, with a
 * scope built from the KEY: its readable resources ∩ its analyst's modules, its
 * companies, internal notes only with ticket_notes:read, documents only with
 * documents:read (searchScopeForApiKey). There is no search permission of its
 * own - each kind of record needs the read permission it already needs.
 *
 * Off (404) unless an administrator has switched Global Search on.
 */

require_once __DIR__ . '/../../../includes/search/global.php';
require_once __DIR__ . '/../../../includes/services/search.php';

/**
 * GET /search?q=…[&limit=&offset=&sort=relevance|newest]
 *
 * q takes the box syntax: words, "phrases", -exclusions, in:, after:, before:,
 * company:. Exactly one in: gives a flat, paged list; otherwise per-group
 * counts with the top three of each.
 */
function apiSearch(PDO $conn, array $apiKey, array $params, array $body): void {
    if (!globalSearchEnabled($conn)) {
        apiError(404, 'not_found', 'Global Search is switched off on this installation.');
    }

    $readable = false;
    foreach (array_merge(array_values(searchApiModuleResources()), ['documents']) as $res) {
        if (in_array('read', (array)($apiKey['permissions'][$res] ?? []), true)) { $readable = true; break; }
    }
    if (!$readable) {
        apiError(403, 'forbidden', 'This API key cannot read any kind of record Global Search covers (tickets, tasks, changes, problems, contracts, projects, knowledge or documents).');
    }

    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';   // ?q[]= is an array: no words
    if ($q === '') {
        apiError(400, 'validation', "'q' is required: the words to search for.");
    }

    $res = GlobalSearchService::search($conn, searchScopeForApiKey($conn, $apiKey), $q, [
        'limit'  => (int)($_GET['limit'] ?? 20),
        'offset' => (int)($_GET['offset'] ?? 0),
        'tz'     => 'UTC',
        'sort'   => is_string($_GET['sort'] ?? null) ? $_GET['sort'] : '',
    ]);
    apiRespond($res);
}
