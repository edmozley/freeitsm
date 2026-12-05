<?php
/**
 * Report packs: the Knowledge blocks (GH #470) - how the knowledge base is used
 * and kept: a summary, the most read articles (analysts and portal readers apart),
 * the articles nobody read, overdue reviews and articles with no owner, what was
 * written and changed, and each article's use in tickets and its feedback.
 *
 * WHO SEES WHAT - every block works only on articles the VIEWER may open:
 * knowledgeVisibilitySql() for the reader (permission, audience rung, access
 * list), so a report never shows, or counts towards a row, an article its reader
 * could not open. The summary's counts follow the same rule.
 *
 * COMPANY: Knowledge's own rule, not the ticket one - tenant_id NULL means SHARED
 * WITH EVERY COMPANY (knowledgeTenantFilterForCompany). The pack's company narrows
 * to that company's articles plus the shared ones; 'all' to every company the
 * viewer can reach (the visibility clause already does that).
 *
 * READS: knowledge_audit 'view' rows - one per reader per article per day, an
 * analyst (analyst_id) or a signed-in portal reader (user_id).
 *
 * Module 'knowledge'.
 */
require_once __DIR__ . '/../knowledge/visibility.php';

/**
 * The WHERE fragment for "articles this viewer may open, in the pack's company",
 * plus the block's audience option. Starts with "1=1".
 *
 * @param string $lifecycle  knowledgeVisibilitySql's lifecycle: 'live' for published, 'unarchived' to include drafts
 * @param string $audience   '' for any, or internal / customer / public
 */
function rpKbScope(PDO $conn, int $analystId, $tenant, string $lifecycle = 'live', string $audience = ''): array
{
    [$sql, $params] = knowledgeVisibilitySql($conn, KnowledgeViewer::forAnalyst($conn, $analystId), 'a', ['lifecycle' => $lifecycle]);
    $sql = '1=1' . $sql;
    if (isMultiTenant($conn) && $tenant !== 'all') {
        if ($tenant === null || $tenant === '' || $tenant === 'active') {
            $id = getActiveTenantId($conn, $analystId);
        } else {
            $id = (int)$tenant;
            if ($id <= 0 || !analystCanAccessTenant($conn, $analystId, $id)) {
                throw new RuntimeException('This report is set to a company you do not have access to.');
            }
        }
        [$tSql, $tP] = knowledgeTenantFilterForCompany($conn, $id, 'a');
        $sql .= $tSql;
        $params = array_merge($params, $tP);
    }
    if ($audience !== '' && tenancyColumnExists($conn, 'knowledge_articles', 'audience')) {
        $sql .= ' AND a.audience = ?';
        $params[] = $audience;
    }
    return [$sql, $params];
}

/** The reads of each article in the period, as a derived table: object_id, analyst_reads, portal_reads. */
const RP_KB_READS = "(SELECT object_id,
                             SUM(analyst_id IS NOT NULL) AS analyst_reads,
                             SUM(analyst_id IS NULL AND user_id IS NOT NULL) AS portal_reads
                        FROM knowledge_audit
                       WHERE object_type = 'article' AND action = 'view' AND created_datetime >= ? AND created_datetime < ?
                       GROUP BY object_id)";

/** Does a table exist yet? (ticket_knowledge_articles, knowledge_feedback arrive with Database Verification.) */
function rpKbTableExists(PDO $conn, string $table): bool
{
    try { $conn->query("SELECT 1 FROM `$table` LIMIT 0"); return true; } catch (Throwable $e) { return false; }
}

/** The audience option's values. */
function rpKbAudienceOpt(): array
{
    return rpOptSelect(t('reporting.packs.kb.opt_audience'), [
        ''         => t('reporting.packs.kb.audience_any'),
        'internal' => t('reporting.packs.kb.audience_internal'),
        'customer' => t('reporting.packs.kb.audience_customer'),
        'public'   => t('reporting.packs.kb.audience_public'),
    ], '');
}

/**
 * Knowledge block: summary tiles - published articles, reads in the period (and
 * how many were by portal readers), articles written in the period, overdue
 * reviews and articles with no owner.
 */
function rpKbKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'live', $o['audience']);
    $one = function (string $sql, array $params) use ($conn): int { $s = $conn->prepare($sql); $s->execute($params); return (int)$s->fetchColumn(); };
    $live = $one("SELECT COUNT(*) FROM knowledge_articles a WHERE $w", $p);
    $s = $conn->prepare("SELECT COALESCE(SUM(r.analyst_reads), 0), COALESCE(SUM(r.portal_reads), 0)
                           FROM knowledge_articles a JOIN " . RP_KB_READS . " r ON r.object_id = a.id WHERE $w");
    $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $p));
    [$aReads, $pReads] = array_map('intval', $s->fetch(PDO::FETCH_NUM));
    [$wu, $pu] = rpKbScope($conn, $analystId, $tenant, 'unarchived', $o['audience']);
    $created = $one("SELECT COUNT(*) FROM knowledge_articles a WHERE $wu AND a.created_datetime >= ? AND a.created_datetime < ?", array_merge($pu, [$range['from_utc'], $range['to_utc']]));
    $overdue = $one("SELECT COUNT(*) FROM knowledge_articles a WHERE $w AND a.next_review_date IS NOT NULL AND a.next_review_date < UTC_DATE()", $p);
    $noOwner = $one("SELECT COUNT(*) FROM knowledge_articles a WHERE $w AND a.owner_id IS NULL", $p);
    $inPeriod = t('reporting.packs.kb.hint_period');
    $now = t('reporting.packs.kb.hint_now');
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.kb.published'),    'value' => number_format($live),            'hint' => $now],
        ['label' => t('reporting.packs.kb.reads'),        'value' => number_format($aReads + $pReads), 'hint' => $inPeriod],
        ['label' => t('reporting.packs.kb.portal_reads'), 'value' => number_format($pReads),          'hint' => $inPeriod],
        ['label' => t('reporting.packs.kb.written'),      'value' => number_format($created),         'hint' => $inPeriod],
        ['label' => t('reporting.packs.kb.overdue'),      'value' => number_format($overdue),         'hint' => $now],
        ['label' => t('reporting.packs.kb.no_owner'),     'value' => number_format($noOwner),         'hint' => $now],
    ]];
}

/** Runs an article-table query with LIMIT n+1; returns [rows, truncated]. */
function rpKbFetch(PDO $conn, string $sql, array $params, int $limit): array
{
    $s = $conn->prepare($sql . ' LIMIT ' . ($limit + 1));
    $s->execute($params);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    if ($more) array_pop($rows);
    return [$rows, $more];
}

/** A table result with the shared truncation note. */
function rpKbTable(array $rows, array $columns, bool $more, int $limit, string $emptyKey): array
{
    return ['kind' => 'table', 'rows' => $rows, 'columns' => $columns,
            'note' => $more ? t('reporting.packs.truncated', ['n' => $limit]) : null,
            'empty' => t('reporting.packs.kb.' . $emptyKey)];
}

/** Knowledge block: the most read articles in the period - analysts and portal readers in their own columns. */
function rpKbMostRead(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'live', $o['audience']);
    [$rows, $more] = rpKbFetch($conn, "SELECT a.title, r.analyst_reads, r.portal_reads
                                         FROM knowledge_articles a JOIN " . RP_KB_READS . " r ON r.object_id = a.id
                                        WHERE $w ORDER BY (r.analyst_reads + r.portal_reads) DESC, a.title",
                               array_merge([$range['from_utc'], $range['to_utc']], $p), $o['limit']);
    $out = array_map(fn($r) => ['title' => $r['title'], 'analysts' => number_format((int)$r['analyst_reads']),
        'portal' => number_format((int)$r['portal_reads']), 'total' => number_format((int)$r['analyst_reads'] + (int)$r['portal_reads'])], $rows);
    return rpKbTable($out, [
        ['key' => 'title',    'label' => t('reporting.packs.kb.col_article'),  'w' => 55],
        ['key' => 'analysts', 'label' => t('reporting.packs.kb.col_analysts'), 'w' => 15, 'align' => 'right'],
        ['key' => 'portal',   'label' => t('reporting.packs.kb.col_portal'),   'w' => 15, 'align' => 'right'],
        ['key' => 'total',    'label' => t('reporting.packs.kb.col_total'),    'w' => 15, 'align' => 'right'],
    ], $more, $o['limit'], 'empty_reads');
}

/** Knowledge block: published articles nobody read in the period - candidates for archiving or merging. */
function rpKbUnread(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'live', $o['audience']);
    [$rows, $more] = rpKbFetch($conn, "SELECT a.title, a.modified_datetime, o.full_name AS owner,
                                              (SELECT MAX(v.created_datetime) FROM knowledge_audit v
                                                WHERE v.object_type = 'article' AND v.object_id = a.id AND v.action = 'view') AS last_read
                                         FROM knowledge_articles a
                                    LEFT JOIN analysts o ON o.id = a.owner_id
                                        WHERE $w AND NOT EXISTS (SELECT 1 FROM knowledge_audit v
                                                    WHERE v.object_type = 'article' AND v.object_id = a.id AND v.action = 'view'
                                                      AND v.created_datetime >= ? AND v.created_datetime < ?)
                                        ORDER BY last_read IS NULL DESC, last_read ASC, a.title",
                               array_merge($p, [$range['from_utc'], $range['to_utc']]), $o['limit']);
    $out = array_map(fn($r) => ['title' => $r['title'], 'last_read' => $r['last_read'] ? rpFmtDateTime($r['last_read']) : t('reporting.packs.kb.never'),
        'modified' => $r['modified_datetime'] ? rpFmtDateTime($r['modified_datetime']) : '', 'owner' => $r['owner'] ?? t('reporting.packs.kb.nobody')], $rows);
    return rpKbTable($out, [
        ['key' => 'title',     'label' => t('reporting.packs.kb.col_article'),   'w' => 46],
        ['key' => 'last_read', 'label' => t('reporting.packs.kb.col_last_read'), 'w' => 18],
        ['key' => 'modified',  'label' => t('reporting.packs.kb.col_modified'),  'w' => 18],
        ['key' => 'owner',     'label' => t('reporting.packs.kb.col_owner'),     'w' => 18],
    ], $more, $o['limit'], 'empty_unread');
}

/**
 * Knowledge block: articles that need looking after - a review date passed, or no owner.
 *
 * @param array $o  show: overdue, no_owner or both
 */
function rpKbUpkeep(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'live', $o['audience']);
    $overdue = "(a.next_review_date IS NOT NULL AND a.next_review_date < UTC_DATE())";
    $cond = $o['show'] === 'overdue' ? $overdue : ($o['show'] === 'no_owner' ? 'a.owner_id IS NULL' : "($overdue OR a.owner_id IS NULL)");
    [$rows, $more] = rpKbFetch($conn, "SELECT a.title, a.next_review_date, a.modified_datetime, o.full_name AS owner
                                         FROM knowledge_articles a LEFT JOIN analysts o ON o.id = a.owner_id
                                        WHERE $w AND $cond
                                        ORDER BY a.next_review_date IS NULL, a.next_review_date ASC, a.title", $p, $o['limit']);
    $today = gmdate('Y-m-d');
    $out = array_map(fn($r) => ['title' => $r['title'],
        'review' => $r['next_review_date'] ? ['pill' => rpFmtDate($r['next_review_date']), 'colour' => $r['next_review_date'] < $today ? '#dc2626' : null] : '',
        'owner' => $r['owner'] ?? t('reporting.packs.kb.nobody'),
        'modified' => $r['modified_datetime'] ? rpFmtDateTime($r['modified_datetime']) : ''], $rows);
    return rpKbTable($out, [
        ['key' => 'title',    'label' => t('reporting.packs.kb.col_article'),  'w' => 46],
        ['key' => 'review',   'label' => t('reporting.packs.kb.col_review'),   'w' => 18],
        ['key' => 'owner',    'label' => t('reporting.packs.kb.col_owner'),    'w' => 18],
        ['key' => 'modified', 'label' => t('reporting.packs.kb.col_modified'), 'w' => 18],
    ], $more, $o['limit'], 'empty_upkeep');
}

/** Knowledge block: articles written or changed in the period, and by whom (from the Knowledge audit). */
function rpKbChanges(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'unarchived', $o['audience']);
    [$rows, $more] = rpKbFetch($conn, "SELECT a.title, x.action, x.created_datetime, an.full_name AS who
                                         FROM knowledge_audit x
                                         JOIN knowledge_articles a ON a.id = x.object_id
                                    LEFT JOIN analysts an ON an.id = x.analyst_id
                                        WHERE x.object_type = 'article' AND x.action IN ('create', 'edit')
                                          AND x.created_datetime >= ? AND x.created_datetime < ? AND $w
                                        ORDER BY x.created_datetime ASC, x.id ASC",
                               array_merge([$range['from_utc'], $range['to_utc']], $p), $o['limit']);
    $out = array_map(fn($r) => ['title' => $r['title'],
        'what' => t($r['action'] === 'create' ? 'reporting.packs.kb.written_one' : 'reporting.packs.kb.changed_one'),
        'who' => $r['who'] ?? '-', 'when' => rpFmtDateTime($r['created_datetime'])], $rows);
    return rpKbTable($out, [
        ['key' => 'title', 'label' => t('reporting.packs.kb.col_article'), 'w' => 46],
        ['key' => 'what',  'label' => t('reporting.packs.kb.col_what'),    'w' => 14],
        ['key' => 'who',   'label' => t('reporting.packs.kb.col_who'),     'w' => 20],
        ['key' => 'when',  'label' => t('reporting.packs.kb.col_when'),    'w' => 20],
    ], $more, $o['limit'], 'empty_changes');
}

/**
 * Knowledge block: each article's use and feedback - tickets it was used in during
 * the period (#467), helpful votes (#468) and open outdated reports. An article
 * appears if it has any of the three.
 */
function rpKbUseAndFeedback(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$w, $p] = rpKbScope($conn, $analystId, $tenant, 'unarchived', $o['audience']);
    $has = fn(string $table) => rpKbTableExists($conn, $table);   // both tables arrive with Database Verification
    $tk = $has('ticket_knowledge_articles')
        ? "(SELECT article_id, COUNT(*) AS n FROM ticket_knowledge_articles WHERE created_datetime >= ? AND created_datetime < ? GROUP BY article_id)"
        : "(SELECT 0 AS article_id, 0 AS n FROM DUAL WHERE 1 = 0)";
    $fb = $has('knowledge_feedback')
        ? "(SELECT article_id, SUM(kind = 'vote' AND helpful = 1) AS yes, SUM(kind = 'vote' AND helpful = 0) AS no,
                   SUM(kind = 'outdated' AND resolved_datetime IS NULL) AS reports
              FROM knowledge_feedback GROUP BY article_id)"
        : "(SELECT 0 AS article_id, 0 AS yes, 0 AS no, 0 AS reports FROM DUAL WHERE 1 = 0)";
    $params = $has('ticket_knowledge_articles') ? [$range['from_utc'], $range['to_utc']] : [];
    [$rows, $more] = rpKbFetch($conn, "SELECT a.title, COALESCE(t.n, 0) AS tickets, COALESCE(f.yes, 0) AS yes, COALESCE(f.no, 0) AS no, COALESCE(f.reports, 0) AS reports
                                         FROM knowledge_articles a
                                    LEFT JOIN $tk t ON t.article_id = a.id
                                    LEFT JOIN $fb f ON f.article_id = a.id
                                        WHERE $w AND (COALESCE(t.n, 0) > 0 OR COALESCE(f.yes, 0) + COALESCE(f.no, 0) + COALESCE(f.reports, 0) > 0)
                                        ORDER BY tickets DESC, reports DESC, a.title",
                               array_merge($params, $p), $o['limit']);
    $out = array_map(function ($r) {
        $votes = (int)$r['yes'] + (int)$r['no'];
        return ['title' => $r['title'], 'tickets' => number_format((int)$r['tickets']),
                'helpful' => $votes ? round(100 * (int)$r['yes'] / $votes) . '% (' . $votes . ')' : '-',
                'reports' => (int)$r['reports'] ? ['pill' => (string)(int)$r['reports'], 'colour' => '#d97706'] : '0'];
    }, $rows);
    return rpKbTable($out, [
        ['key' => 'title',   'label' => t('reporting.packs.kb.col_article'), 'w' => 52],
        ['key' => 'tickets', 'label' => t('reporting.packs.kb.col_tickets'), 'w' => 16, 'align' => 'right'],
        ['key' => 'helpful', 'label' => t('reporting.packs.kb.col_helpful'), 'w' => 16, 'align' => 'right'],
        ['key' => 'reports', 'label' => t('reporting.packs.kb.col_reports'), 'w' => 16],
    ], $more, $o['limit'], 'empty_use');
}
