<?php
/**
 * Global Search - the one service every front door calls: the results page,
 * GET /api/v1/search and the MCP tool global_search.
 *
 * Read-only. It takes a scope its CALLER built (searchScopeForAnalystAllCompanies
 * for the page, searchScopeForApiKey for REST and MCP) and never reads the
 * session, so every front door gives the same answer for the same reach.
 *
 * What it adds over includes/search/: the keywords (in:, after:, before:,
 * company:), the results shape - per-group counts with the top few records, or
 * one group's ranked, paged list - and each record's display fields, read from
 * the record's own table rather than from the index.
 */

require_once __DIR__ . '/../search/global.php';
require_once __DIR__ . '/../search/keywords.php';
require_once __DIR__ . '/../entity_links.php';

class GlobalSearchService
{
    /** The longest query any front door may send: a search box, not a document. */
    public const MAX_QUERY_LENGTH = 1000;

    /**
     * Search.
     *
     * @param array $scope  built by the caller (see the file comment)
     * @param string $rawQuery  the box text, keywords included - untrusted
     * @param array $opts  limit (single group, 1-100, default 20), offset, top (per group, default 3), tz (IANA zone for after:/before:, default UTC),
     *                     sort ('relevance' default | 'newest': newest created first, within each group)
     * @return array  ok, reason, notices, dropped, min_length, terms, single_company, sort,
     *                counts ({group: total} for EVERY group this reader may search, whatever in: chose -
     *                the results page's tabs and type ticks show them), and either
     *                groups:[{group,total,results}] or group,total,results,limit,offset,next_offset (exactly one in: group;
     *                next_offset null on the last page)
     */
    public static function search(PDO $conn, array $scope, string $rawQuery, array $opts = []): array
    {
        $limit  = max(1, min(100, (int)($opts['limit'] ?? 20)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $top    = max(1, min(10, (int)($opts['top'] ?? 3)));
        $tz     = (string)($opts['tz'] ?? 'UTC');
        $sort   = ($opts['sort'] ?? '') === 'newest' ? 'newest' : 'relevance';
        $order  = $sort === 'newest' ? 'newest' : 'score';
        // The page, REST and MCP all get the same cut, here, whatever each one did.
        $rawQuery = mb_substr($rawQuery, 0, self::MAX_QUERY_LENGTH, 'UTF-8');

        $kw  = searchExtractKeywords($rawQuery);
        $out = [
            'ok' => false, 'reason' => null, 'notices' => $kw['notices'], 'dropped' => [],
            'min_length' => searchMinTokenSize($conn), 'terms' => [],
            'single_company' => !isMultiTenant($conn), 'sort' => $sort, 'counts' => [], 'groups' => [],
        ];

        // company: one company out of the ones this scope may see.
        if ($kw['company'] !== null) {
            $cids = searchResolveCompanies($conn, $kw['company'], self::companyPool($conn, $scope));
            if (!$cids) {
                $out['notices'][] = 'company_not_found';
                $out['ok'] = true;
                return $out;
            }
            $scope['tenant_ids']      = $cids;
            $scope['tenant_id']       = null;
            $scope['include_default'] = in_array((int)getDefaultTenantId($conn), $cids, true);
        }

        // after: / before: - whole days in the reader's zone.
        [$scope['created_from_utc'], $scope['created_to_utc']] = self::dayRange($kw['after'], $kw['before'], $tz);

        // The record clause is judged on company and dates: when a keyword
        // changed either (or the caller sent none), build it for this scope.
        if ($kw['company'] !== null || $kw['after'] || $kw['before'] || empty($scope['record_clause'])) {
            $scope['record_clause'] = searchRecordVisibilityClause($conn, (int)($scope['analyst_id'] ?? 0), $scope, 'sd');
        }
        // Documents are judged by their parents' companies: company: narrows those
        // too. A scope that leaves documents out keeps leaving them out.
        if ($kw['company'] !== null && !searchScopeExcludesDocuments($scope)) {
            $scope['document_clause'] = searchDocumentClause($conn, (int)($scope['analyst_id'] ?? 0), $scope);
        }

        // in: - only groups this reader may open.
        $allowed = searchAllowedGroups($scope);
        $groups  = $kw['groups'] ? array_values(array_intersect($kw['groups'], $allowed)) : $allowed;
        $text    = $kw['text'];

        if (!$groups) {
            // Asked only for groups they cannot open: an honest nothing.
            $out['ok'] = true;
            return $out;
        }
        // How many in EVERY group this reader may open - also the ones in: left
        // out - so the page can offer the others with their numbers. One query;
        // the groups view below reuses it rather than counting again.
        $allTypes = [];
        foreach ($allowed as $g) $allTypes = array_merge($allTypes, searchSourceTypesForGroup($g));
        $counts = searchCorpusModuleCounts($conn, $text, array_merge($scope, ['source_types' => $allTypes]));
        $out = self::withQuery($out, $counts);
        if (!$counts['ok']) return $out;
        $countMap = [];
        foreach ($allowed as $g) $countMap[$g] = (int)($counts['groups'][$g]['total'] ?? 0);
        $out['counts'] = (object)$countMap;

        $types = [];
        foreach ($groups as $g) $types = array_merge($types, searchSourceTypesForGroup($g));
        $scope['source_types'] = $types;

        // Exactly one group asked for: one ranked, paged list.
        if (count($kw['groups']) === 1 && count($groups) === 1) {
            $res = searchCorpusQuery($conn, $text, $scope, ['limit' => $limit, 'offset' => $offset, 'group_by' => 'record', 'order' => $order]);
            $out = self::withQuery($out, $res);
            if (!$res['ok']) return $out;
            unset($out['groups']);
            // The next page starts after what the index ranked, not after the
            // rows drawn: decorate() drops a record deleted since the query.
            $next = $offset + count($res['results']);
            return $out + [
                'group'       => $groups[0],
                'total'       => $res['total'],
                'results'     => self::decorate($conn, $res['results']),
                'limit'       => $limit,
                'offset'      => $offset,
                'next_offset' => $next < $res['total'] ? $next : null,
            ];
        }

        // Otherwise: the best few of each group, strongest group first (the counts above).
        foreach ($counts['groups'] as $g => $info) {
            if (!in_array($g, $groups, true) || $info['total'] <= 0) continue;
            $res = searchCorpusQuery($conn, $text, array_merge($scope, ['source_types' => searchSourceTypesForGroup($g)]),
                                     ['limit' => $top, 'group_by' => 'record', 'skip_count' => true, 'order' => $order]);   // counted above
            $out['groups'][] = ['group' => $g, 'total' => $info['total'], 'results' => self::decorate($conn, $res['results'] ?? [])];
        }
        return $out;
    }

    /**
     * The companies `company:` may choose from: exactly the ones the scope
     * already covers, so the keyword can narrow a scope but never widen it.
     * The scope's company list; else its one company (none when it has none,
     * tenant_id -1); else, with no company filter at all (a single-company
     * install), the Default company.
     *
     * @param array $scope  the caller's scope
     * @return int[]
     */
    private static function companyPool(PDO $conn, array $scope): array
    {
        if (isset($scope['tenant_ids']) && is_array($scope['tenant_ids'])) return array_map('intval', $scope['tenant_ids']);
        if (!empty($scope['tenant_id'])) return (int)$scope['tenant_id'] > 0 ? [(int)$scope['tenant_id']] : [];
        return [getDefaultTenantId($conn)];
    }

    /** Copy ok/reason/dropped/terms from a corpus answer. */
    private static function withQuery(array $out, array $res): array
    {
        $q = $res['query'] ?? [];
        $out['ok']      = (bool)$res['ok'];
        $out['reason']  = $res['reason'] ?? null;
        $out['dropped'] = $q['dropped'] ?? [];
        $out['terms']   = array_values(array_merge($q['phrases'] ?? [], $q['terms'] ?? []));
        return $out;
    }

    /**
     * after:/before: days as UTC bounds: [from inclusive, to exclusive], each
     * 'Y-m-d H:i:s' or null. Days are whole days in $tz.
     *
     * @param ?string $after  Y-m-d, validated by the keyword parser
     * @param ?string $before  Y-m-d
     * @param string $tz  an IANA zone; an unknown one falls back to UTC
     */
    public static function dayRange(?string $after, ?string $before, string $tz): array
    {
        try { $zone = new DateTimeZone($tz); } catch (Throwable) { $zone = new DateTimeZone('UTC'); }
        $utc = new DateTimeZone('UTC');
        $from = $after  ? (new DateTime($after . ' 00:00:00', $zone))->setTimezone($utc)->format('Y-m-d H:i:s') : null;
        $to   = $before ? (new DateTime($before . ' 00:00:00', $zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s') : null;
        return [$from, $to];
    }

    /**
     * Each ranked record with what a results row shows, in rank order. Display
     * fields come from the record's own table; a record that has gone since it
     * was indexed is left out.
     *
     * @param array $results  searchCorpusQuery() record-mode results
     * @return array<array{type:string,id:int,title:string,reference:?string,company_id:?int,company_name:?string,created:?string,link:?string,doc_kind:?string,snippet:string,matched:string[],internal:bool,status:?array{name:string,colour:?string,closed:bool},department:?string}>
     */
    public static function decorate(PDO $conn, array $results): array
    {
        $byType = [];
        foreach ($results as $r) $byType[$r['record_type']][] = (int)$r['record_id'];

        $meta = [];
        foreach ($byType as $type => $ids) {
            $src = self::displaySource($conn, $type);
            if (!$src) continue;
            [$table, $titleCol, $refCol, $hasTenant] = $src;
            $cols = "id, `$titleCol` AS title, created_datetime"
                  . ($refCol ? ", `$refCol` AS reference" : ", NULL AS reference")
                  . ($hasTenant ? ", tenant_id" : ", NULL AS tenant_id")
                  . ($type === 'document' ? ", kind" : ", NULL AS kind");
            $st = $conn->prepare("SELECT $cols FROM `$table` WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $meta[$type][(int)$row['id']] = $row;
        }

        // A NULL company is the Default company for tickets and the five record
        // types (as their permission clause reads it), so it is named like any
        // other. Knowledge NULL means "shared", and a document's company is its
        // parents', so those stay unnamed.
        $defaultTid = isMultiTenant($conn) ? getDefaultTenantId($conn) : null;
        $companyOf = function (string $type, $tenantId) use ($defaultTid): ?int {
            if ($tenantId !== null) return (int)$tenantId;
            if ($defaultTid === null || in_array($type, [SEARCH_SOURCE_KB_ARTICLE, 'document'], true)) return null;
            return (int)$defaultTid;
        };

        $tenantNames = [];
        foreach ($meta as $type => $rows) foreach ($rows as $row) {
            $tid = $companyOf($type, $row['tenant_id']);
            if ($tid !== null) $tenantNames[$tid] = null;
        }
        if ($tenantNames) {
            $ids = array_keys($tenantNames);
            $st = $conn->prepare("SELECT id, name FROM tenants WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) $tenantNames[(int)$t['id']] = $t['name'];
        }

        $extra = self::statusAndDepartment($conn, array_map(fn($rows) => array_keys($rows), $meta));

        $out = [];
        foreach ($results as $r) {
            $type = $r['record_type'];
            $id   = (int)$r['record_id'];
            $row  = $meta[$type][$id] ?? null;
            if (!$row) continue;
            $best = $r['hits'][0] ?? [];
            $tid  = $companyOf($type, $row['tenant_id']);
            $out[] = [
                'type'         => $type,
                'id'           => $id,
                'title'        => (string)$row['title'],
                'reference'    => $row['reference'] !== null ? (string)$row['reference'] : null,
                'company_id'   => $tid,
                'company_name' => $tid !== null ? ($tenantNames[$tid] ?? null) : null,
                'created'      => $row['created_datetime'],
                'link'         => self::link($type, $id),
                // 'file', 'link' or 'files' for a document (a link is opened from
                // the JSON download.php answers, never served), else null.
                'doc_kind'     => $row['kind'] !== null ? (string)$row['kind'] : null,
                'snippet'      => (string)($best['snippet'] ?? ''),
                'matched'      => $r['matched'],
                // An internal NOTE on a ticket. The corpus also marks staff-only
                // knowledge articles is_internal (for a future portal search);
                // that is not a note, so it gets no badge.
                'internal'     => ($best['source_type'] ?? '') === SEARCH_SOURCE_NOTE && !empty($best['is_internal']),
                // The record's status as its own module names and colours it, and a
                // ticket's department - the pills on a results row. Null when the
                // type has none, or the record has none set.
                'status'       => $extra[$type][$id]['status'] ?? null,
                'department'   => $extra[$type][$id]['department'] ?? null,
            ];
        }
        return $out;
    }

    /** Where each type's status lives: [record table, status column, status table]. */
    private const STATUS_SOURCES = [
        SEARCH_SOURCE_TICKET   => ['tickets', 'status_id', 'ticket_statuses'],
        SEARCH_SOURCE_TASK     => ['tasks', 'status_id', 'task_statuses'],
        SEARCH_SOURCE_CHANGE   => ['changes', 'status_id', 'change_statuses'],
        SEARCH_SOURCE_PROBLEM  => ['problems', 'status_id', 'problem_statuses'],
        SEARCH_SOURCE_CONTRACT => ['contracts', 'contract_status_id', 'contract_statuses'],
    ];

    /**
     * Each record's status {name, colour, closed} and, for tickets, department name.
     *
     * Best effort: a type whose tables or columns are missing (Database
     * Verification not run yet) just has no pills, and is logged - a results
     * page with no status is better than no results page.
     *
     * @param array<string,int[]> $idsByType  record ids per record_type, already read
     * @return array<string,array<int,array{status:?array,department:?string}>>
     */
    private static function statusAndDepartment(PDO $conn, array $idsByType): array
    {
        $out = [];
        foreach ($idsByType as $type => $ids) {
            $src = self::STATUS_SOURCES[$type] ?? null;
            if (!$src || !$ids) continue;
            [$table, $col, $statusTable] = $src;
            try {
                if (!isset(searchRecordColumns($conn, $table)[$col])) continue;
                $sCols = searchRecordColumns($conn, $statusTable);
                $dept = $type === SEARCH_SOURCE_TICKET && isset(searchRecordColumns($conn, $table)['department_id']);
                $sql = "SELECT x.id, s.name AS status_name"
                     . (isset($sCols['colour']) ? ', s.colour' : ', NULL AS colour')
                     . (isset($sCols['is_closed']) ? ', s.is_closed' : ', 0 AS is_closed')
                     . ($dept ? ', d.name AS department' : ', NULL AS department')
                     . " FROM `$table` x LEFT JOIN `$statusTable` s ON s.id = x.`$col`"
                     . ($dept ? ' LEFT JOIN departments d ON d.id = x.department_id' : '')
                     . ' WHERE x.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                $st = $conn->prepare($sql);
                $st->execute(array_values($ids));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    // A colour somebody typed into a status: only a #hex reaches the page.
                    $colour = is_string($row['colour']) && preg_match('/^#[0-9a-f]{3,8}$/i', $row['colour']) ? $row['colour'] : null;
                    $out[$type][(int)$row['id']] = [
                        'status'     => $row['status_name'] !== null
                            ? ['name' => (string)$row['status_name'], 'colour' => $colour, 'closed' => (bool)$row['is_closed']] : null,
                        'department' => $row['department'] !== null ? (string)$row['department'] : null,
                    ];
                }
            } catch (Throwable $e) {
                error_log('[GlobalSearchService] status for ' . $type . ': ' . $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * Where a record type's display fields live: [table, title column, reference column or null, has tenant_id].
     *
     * @param string $type  a record_type from searchCorpusQuery()
     */
    private static function displaySource(PDO $conn, string $type): ?array
    {
        if ($type === SEARCH_SOURCE_TICKET)     return ['tickets', 'subject', 'ticket_number', true];
        if ($type === SEARCH_SOURCE_KB_ARTICLE) return ['knowledge_articles', 'title', null, true];
        if ($type === 'document')               return ['documents', 'title', null, true];
        $def = searchRecordTypes()[$type] ?? null;
        if (!$def) return null;
        $have = searchRecordColumns($conn, $def['table']);
        $ref = ['problems' => 'problem_number', 'contracts' => 'contract_number'][$def['table']] ?? null;
        return [$def['table'], $def['title'], ($ref && isset($have[$ref])) ? $ref : null, isset($have['tenant_id'])];
    }

    /**
     * The BASE_URL-relative link to open a record.
     *
     * @param string $type  a record_type
     * @param int $id  the record's id
     */
    private static function link(string $type, int $id): ?string
    {
        if ($type === 'document') return 'api/documents/download.php?id=' . $id;   // authorises and records the access
        if ($type === SEARCH_SOURCE_KB_ARTICLE) return entityLink('knowledge_article', $id);
        if ($type === SEARCH_SOURCE_TICKET) return entityLink('ticket', $id);
        $def = searchRecordTypes()[$type] ?? null;
        return $def ? entityLink($def['link'], $id) : null;
    }
}
