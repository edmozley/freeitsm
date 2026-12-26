<?php
/**
 * Report Packs: News blocks (wiki News-Design, stage 1).
 *
 * Counted ONE way everywhere in this file, so two blocks in one pack never disagree:
 *   - a story is in the pack when the person it is built for may see it (NewsService::readerSql,
 *     as on the screens) AND it reaches the pack's company: a story for everyone, or one aimed at
 *     that company (a story aimed at groups only reaches every company). For "all companies",
 *     every story the reader may see;
 *   - PUBLISHED in the period goes by COALESCE(publish_at, published_datetime) - when it went
 *     live (a scheduled story counts when it went up, not when the button was pressed);
 *   - READS and CONFIRMATIONS in the period go by news_reads.read_datetime / confirmed_datetime,
 *     counted across all of a story's readers;
 *   - WAITING = the people a live story asking for confirmation is for (NewsService::audienceSize)
 *     who have not confirmed yet, as the pack is built; OVERDUE = past its confirm-by date.
 * Every block needs the News module ('module' on each handler) and Database Verification having
 * made the tables (rpNewsReady()).
 *
 * @wiki News-Developer-Guide
 */

function rpNewsReady(PDO $conn): bool
{
    require_once __DIR__ . '/../services/news.php';
    return NewsService::ready($conn);
}

/** " AND ..." over news_stories s: what the reader may see, narrowed to the pack's company. */
function rpNewsScope(PDO $conn, int $analystId, $tenant): array
{
    [$sql, $p] = NewsService::readerSql($conn, $analystId, 's');
    if (!isMultiTenant($conn) || $tenant === 'all') return [$sql, $p];
    if ($tenant === null || $tenant === '' || $tenant === 'active') {
        $id = getActiveTenantId($conn, $analystId);
    } else {
        $id = (int)$tenant;
        if ($id <= 0 || !analystCanAccessTenant($conn, $analystId, $id)) {
            throw new RuntimeException('This report is set to a company you do not have access to.');
        }
    }
    $sql .= " AND (s.is_everyone = 1"
          . " OR NOT EXISTS (SELECT 1 FROM news_audiences pa WHERE pa.story_id = s.id AND pa.audience_type = 'company')"
          . " OR EXISTS (SELECT 1 FROM news_audiences pa WHERE pa.story_id = s.id AND pa.audience_type = 'company' AND pa.audience_id = ?))";
    $p[] = $id;
    return [$sql, $p];
}

/** When a story went live, as SQL (see the header). */
const RP_NEWS_LIVE_AT = 'COALESCE(s.publish_at, s.published_datetime)';

/** An empty block when News is not set up yet. */
function rpNewsNotReady(string $kind): array
{
    return $kind === 'kpi' ? ['kind' => 'kpi', 'tiles' => []]
         : ['kind' => 'table', 'rows' => [], 'columns' => [], 'empty' => t('reporting.packs.news.not_ready')];
}

/** The live stories that ask for confirmation, with how many are still to confirm (as the pack is built). */
function rpNewsWaiting(PDO $conn, int $analystId, $tenant): array
{
    [$s, $sP] = rpNewsScope($conn, $analystId, $tenant);
    $st = $conn->prepare("SELECT s.id, s.title, s.confirm_by,
                (SELECT COUNT(*) FROM news_reads r WHERE r.story_id = s.id AND r.confirmed_datetime IS NOT NULL) AS confirmed
           FROM news_stories s WHERE s.confirm_required = 1 AND " . NewsService::liveSql('s') . "$s ORDER BY s.confirm_by IS NULL, s.confirm_by, s.id");
    $st->execute($sP);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $aud = NewsService::audienceSize($conn, (int)$r['id']);
        $out[] = $r + ['audience' => $aud, 'waiting' => max(0, $aud - (int)$r['confirmed'])];
    }
    return $out;
}

/**
 * News block: the period in figures - stories published, reads, confirmations, and as the pack
 * is built the stories live and the confirmations still outstanding.
 *
 * @param array $range  the pack's range (from_utc, to_utc)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpNewsKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpNewsReady($conn)) return rpNewsNotReady('kpi');
    [$s, $sP] = rpNewsScope($conn, $analystId, $tenant);
    $u = [$range['from_utc'], $range['to_utc']];
    $L = RP_NEWS_LIVE_AT;
    $st = $conn->prepare("SELECT
            SUM(s.status <> 'draft' AND s.published_datetime IS NOT NULL AND $L >= ? AND $L < ?) AS published,
            SUM(" . NewsService::liveSql('s') . ") AS live
          FROM news_stories s WHERE 1 = 1$s");
    $st->execute(array_merge($u, $sP));
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $rd = $conn->prepare("SELECT SUM(r.read_datetime >= ? AND r.read_datetime < ?) AS reads_n,
                                 SUM(r.confirmed_datetime >= ? AND r.confirmed_datetime < ?) AS confirmed_n
                            FROM news_reads r JOIN news_stories s ON s.id = r.story_id WHERE 1 = 1$s");
    $rd->execute(array_merge($u, $u, $sP));
    $c = $rd->fetch(PDO::FETCH_ASSOC) ?: [];
    $waiting = rpNewsWaiting($conn, $analystId, $tenant);
    $n = fn($v) => number_format((int)$v);
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.news.kpi_published'), 'value' => $n($r['published'] ?? 0), 'hint' => t('reporting.packs.news.kpi_published_hint')],
        ['label' => t('reporting.packs.news.kpi_reads'),     'value' => $n($c['reads_n'] ?? 0)],
        ['label' => t('reporting.packs.news.kpi_confirmed'), 'value' => $n($c['confirmed_n'] ?? 0)],
        ['label' => t('reporting.packs.news.kpi_live'),      'value' => $n($r['live'] ?? 0), 'hint' => t('reporting.packs.news.kpi_now_hint')],
        ['label' => t('reporting.packs.news.kpi_waiting'),   'value' => $n(array_sum(array_column($waiting, 'waiting'))), 'hint' => t('reporting.packs.news.kpi_waiting_hint')],
    ]];
}

/** News block: reads each day, week or month of the period (and confirmations, as a second series). */
function rpNewsTrend(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpNewsReady($conn)) return rpNewsNotReady('table');
    [$grouping, $keys] = rpTimeBuckets($range, (string)($o['grouping'] ?? 'auto'));
    [$s, $sP] = rpNewsScope($conn, $analystId, $tenant);
    $u = [$range['from_utc'], $range['to_utc']];
    $rd = $conn->prepare("SELECT r.read_datetime FROM news_reads r JOIN news_stories s ON s.id = r.story_id WHERE r.read_datetime >= ? AND r.read_datetime < ?$s");
    $rd->execute(array_merge($u, $sP));
    $cf = $conn->prepare("SELECT r.confirmed_datetime FROM news_reads r JOIN news_stories s ON s.id = r.story_id WHERE r.confirmed_datetime >= ? AND r.confirmed_datetime < ?$s");
    $cf->execute(array_merge($u, $sP));
    return ['kind' => 'chart', 'chart' => (string)($o['chart'] ?? 'bar'), 'labels' => array_values($keys), 'grouping' => $grouping, 'series' => [
        ['name' => t('reporting.packs.news.series_reads'),     'values' => rpBucketCount($rd->fetchAll(PDO::FETCH_COLUMN), $range, $grouping, $keys)],
        ['name' => t('reporting.packs.news.series_confirmed'), 'values' => rpBucketCount($cf->fetchAll(PDO::FETCH_COLUMN), $range, $grouping, $keys)],
    ]];
}

/** Who a story is for, in words, for a table cell. */
function rpNewsAudienceText(array $r): string
{
    if ((int)$r['is_everyone'] === 1) return t('reporting.packs.news.everyone');
    $bits = [];
    if ((int)$r['company_count'] > 0) $bits[] = t('reporting.packs.news.companies', ['n' => (int)$r['company_count']]);
    if ((int)$r['group_count'] > 0) $bits[] = t('reporting.packs.news.groups', ['n' => (int)$r['group_count']]);
    return $bits ? implode(', ', $bits) : '-';
}

/** News block: each story that went live in the period - topic, who it was for, reads and (if it asked) confirmations. */
function rpNewsStories(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpNewsReady($conn)) return rpNewsNotReady('table');
    [$s, $sP] = rpNewsScope($conn, $analystId, $tenant);
    $limit = max(1, min(1000, (int)($o['limit'] ?? 200)));
    $L = RP_NEWS_LIVE_AT;
    $st = $conn->prepare("SELECT s.id, s.title, s.is_everyone, s.confirm_required, $L AS went_live, t.name AS topic,
                (SELECT COUNT(*) FROM news_audiences x WHERE x.story_id = s.id AND x.audience_type = 'company') AS company_count,
                (SELECT COUNT(*) FROM news_audiences x WHERE x.story_id = s.id AND x.audience_type = 'group') AS group_count,
                (SELECT COUNT(*) FROM news_reads r WHERE r.story_id = s.id) AS read_count,   -- TRAP: never the alias reads (a reserved word)
                (SELECT COUNT(*) FROM news_reads r WHERE r.story_id = s.id AND r.confirmed_datetime IS NOT NULL) AS confirmed
           FROM news_stories s LEFT JOIN news_topics t ON t.id = s.topic_id
          WHERE s.status <> 'draft' AND s.published_datetime IS NOT NULL AND $L >= ? AND $L < ?$s
          ORDER BY went_live DESC, s.id DESC LIMIT $limit");
    $st->execute(array_merge([$range['from_utc'], $range['to_utc']], $sP));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $aud = NewsService::audienceSize($conn, (int)$r['id']);
        $pct = fn(int $n) => $aud > 0 ? number_format($n) . ' (' . round(100 * $n / $aud) . '%)' : number_format($n);
        $rows[] = [
            'story'     => (string)$r['title'],
            'topic'     => (string)($r['topic'] ?? '-'),
            'for'       => rpNewsAudienceText($r),
            'live'      => rpFmtDateTime($r['went_live']),
            'people'    => number_format($aud),
            'reads'     => $pct((int)$r['read_count']),
            'confirmed' => (int)$r['confirm_required'] ? $pct((int)$r['confirmed']) : '-',
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.news.empty'), 'columns' => [
        ['key' => 'story',     'label' => t('reporting.packs.news.col_story'),     'w' => 30],
        ['key' => 'topic',     'label' => t('reporting.packs.news.col_topic'),     'w' => 12],
        ['key' => 'for',       'label' => t('reporting.packs.news.col_for'),       'w' => 14],
        ['key' => 'live',      'label' => t('reporting.packs.news.col_live'),      'w' => 14],
        ['key' => 'people',    'label' => t('reporting.packs.news.col_people'),    'w' => 8,  'align' => 'right'],
        ['key' => 'reads',     'label' => t('reporting.packs.news.col_reads'),     'w' => 11, 'align' => 'right'],
        ['key' => 'confirmed', 'label' => t('reporting.packs.news.col_confirmed'), 'w' => 11, 'align' => 'right'],
    ]];
}

/** News block: the live stories that ask people to confirm, and how many still have not - overdue first. */
function rpNewsConfirmations(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpNewsReady($conn)) return rpNewsNotReady('table');
    $today = gmdate('Y-m-d');
    $rows = [];
    foreach (rpNewsWaiting($conn, $analystId, $tenant) as $r) {
        $late = $r['confirm_by'] !== null && $r['confirm_by'] < $today && $r['waiting'] > 0;
        $rows[] = [
            'story'     => (string)$r['title'],
            'due'       => $r['confirm_by'] ? rpFmtDate($r['confirm_by']) : '-',
            'people'    => number_format($r['audience']),
            'confirmed' => number_format((int)$r['confirmed']),
            'waiting'   => number_format($r['waiting']),
            'state'     => $late ? t('reporting.packs.news.overdue') : ($r['waiting'] > 0 ? t('reporting.packs.news.open') : t('reporting.packs.news.all_done')),
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.news.confirm_empty'), 'columns' => [
        ['key' => 'story',     'label' => t('reporting.packs.news.col_story'),     'w' => 36],
        ['key' => 'due',       'label' => t('reporting.packs.news.col_due'),       'w' => 14],
        ['key' => 'people',    'label' => t('reporting.packs.news.col_people'),    'w' => 10, 'align' => 'right'],
        ['key' => 'confirmed', 'label' => t('reporting.packs.news.col_confirmed'), 'w' => 12, 'align' => 'right'],
        ['key' => 'waiting',   'label' => t('reporting.packs.news.col_waiting'),   'w' => 12, 'align' => 'right'],
        ['key' => 'state',     'label' => t('reporting.packs.news.col_state'),     'w' => 16],
    ]];
}
