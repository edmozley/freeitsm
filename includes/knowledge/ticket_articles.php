<?php
/**
 * The Knowledge articles a ticket used (GH #467).
 *
 * ticket_knowledge_articles holds one row per ticket and article. A row is made:
 *   - when a sent reply or a saved note links an article - the link is found in the
 *     body itself (ticketArticleIdsInHtml), so an article taken out again before
 *     sending is not recorded, and a link pasted by hand counts the same as one
 *     chosen from the picker;
 *   - by hand, from Link to... -> Knowledge article on the ticket.
 *
 * Two audiences, two kinds of link:
 *   - a reply goes to the requester, so its picker lists only articles the
 *     REQUESTER can read in the portal (portalKnowledgeScope with their company)
 *     and inserts the full portal address (publicAbsoluteUrl);
 *   - a note stays with analysts, so it links knowledge/?article=N.
 *
 * Reading back:
 *   - on the ticket, each article's title is shown only to an analyst who may read
 *     it (knowledgeCanRead); otherwise "an article you cannot open";
 *   - on the article, the count is every ticket; the LIST is only the tickets the
 *     reader may open (ticketScopeFilter) - departments are access.
 */
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/portal_reader.php';

const TICKET_ARTICLE_SOURCES = ['reply', 'note', 'manual'];

/** Has Database Verification made the table yet? */
function ticketArticlesReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $conn->query("SELECT 1 FROM ticket_knowledge_articles LIMIT 0"); $ready[$k] = true; }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/**
 * The article ids an HTML (or plain-text) body links to: the portal's
 * help-centre.php?id=N and the analyst's knowledge/?article=N (or index.php?article=N).
 * Any host - the address is what was sent, and a moved install's old links still count.
 *
 * TRAP: match the article pages only. A bare "?id=N" would catch every ticket,
 * task and asset link in the body.
 *
 * @return int[]  unique ids, in the order first seen
 */
function ticketArticleIdsInHtml(string $body): array
{
    $ids = [];
    $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');   // &amp; in an href
    if (preg_match_all('~help-centre\.php\?(?:[^"\'\s<>]*&)?id=(\d+)~i', $body, $m)) foreach ($m[1] as $id) $ids[] = (int)$id;
    if (preg_match_all('~knowledge/(?:index\.php)?\?(?:[^"\'\s<>]*&)?article=(\d+)~i', $body, $m)) foreach ($m[1] as $id) $ids[] = (int)$id;
    return array_values(array_unique(array_filter($ids, fn($i) => $i > 0)));
}

/**
 * Records articles against a ticket. Ids that are not articles are ignored; a pair
 * already recorded keeps its first source. Never throws - a failure here must not
 * fail the reply or the note that triggered it; it is logged instead.
 *
 * @param int[]  $articleIds
 * @param string $source  reply, note or manual
 * @return int  how many new rows
 */
function ticketArticlesRecord(PDO $conn, int $ticketId, array $articleIds, string $source, ?int $analystId): int
{
    if (!$articleIds || $ticketId <= 0 || !ticketArticlesReady($conn)) return 0;
    if (!in_array($source, TICKET_ARTICLE_SOURCES, true)) $source = 'manual';
    try {
        $ids = array_values(array_unique(array_map('intval', $articleIds)));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $real = $conn->prepare("SELECT id FROM knowledge_articles WHERE id IN ($ph)");
        $real->execute($ids);
        $n = 0;
        $ins = $conn->prepare("INSERT IGNORE INTO ticket_knowledge_articles (ticket_id, article_id, source, created_by_id, created_datetime)
                               VALUES (?, ?, ?, ?, UTC_TIMESTAMP())");
        foreach ($real->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $ins->execute([$ticketId, (int)$aid, $source, $analystId ?: null]);
            $n += $ins->rowCount();
        }
        return $n;
    } catch (Throwable $e) {
        error_log('ticketArticlesRecord: ' . $e->getMessage());
        return 0;
    }
}

/** Removes one article from a ticket. Returns whether a row went. */
function ticketArticlesUnlink(PDO $conn, int $ticketId, int $articleId): bool
{
    if (!ticketArticlesReady($conn)) return false;
    $d = $conn->prepare("DELETE FROM ticket_knowledge_articles WHERE ticket_id = ? AND article_id = ?");
    $d->execute([$ticketId, $articleId]);
    return $d->rowCount() > 0;
}

/**
 * The articles on a ticket, for the Links strip. Titles only for articles this
 * analyst may read; the others come back with readable = false and no title.
 */
function ticketArticlesFor(PDO $conn, int $ticketId, int $analystId): array
{
    if (!ticketArticlesReady($conn)) return [];
    $s = $conn->prepare("SELECT l.article_id, l.source, l.created_datetime, a.title
                           FROM ticket_knowledge_articles l
                           JOIN knowledge_articles a ON a.id = l.article_id
                          WHERE l.ticket_id = ?
                          ORDER BY l.created_datetime, l.id");
    $s->execute([$ticketId]);
    $viewer = KnowledgeViewer::forAnalyst($conn, $analystId);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $can = knowledgeCanRead($conn, $viewer, (int)$r['article_id']);
        $out[] = ['id' => (int)$r['article_id'], 'title' => $can ? $r['title'] : null, 'readable' => $can,
                  'source' => $r['source'], 'created_datetime' => $r['created_datetime']];
    }
    return $out;
}

/**
 * The tickets that used an article: the total (every ticket - a number says
 * nothing about any one of them) and the list this analyst may open.
 *
 * @return array{total:int, tickets:array}
 */
function ticketArticleTickets(PDO $conn, int $articleId, int $analystId, int $limit = 100): array
{
    if (!ticketArticlesReady($conn)) return ['total' => 0, 'tickets' => []];
    // Tickets in the bin (deleted_datetime set) do not count.
    $c = $conn->prepare("SELECT COUNT(*) FROM ticket_knowledge_articles l JOIN tickets t ON t.id = l.ticket_id
                          WHERE l.article_id = ? AND t.deleted_datetime IS NULL");
    $c->execute([$articleId]);
    $total = (int)$c->fetchColumn();
    require_once __DIR__ . '/../ticket_department_scope.php';
    [$scope, $sp] = ticketScopeFilter($conn, $analystId, 't');
    $s = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, ts.name AS status, l.source, l.created_datetime
                           FROM ticket_knowledge_articles l
                           JOIN tickets t ON t.id = l.ticket_id
                      LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                          WHERE l.article_id = ? AND t.deleted_datetime IS NULL" . $scope . "
                          ORDER BY l.created_datetime DESC, l.id DESC
                          LIMIT " . (int)$limit);
    $s->execute(array_merge([$articleId], $sp));
    return ['total' => $total, 'tickets' => $s->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * The portal company a ticket's requester reads Knowledge as: the requester's own
 * company, else the ticket's (a ticket with no portal user still has a company).
 */
function ticketRequesterKnowledgeTenant(PDO $conn, int $ticketId): ?int
{
    $s = $conn->prepare("SELECT user_id, tenant_id FROM tickets WHERE id = ?");
    $s->execute([$ticketId]);
    $t = $s->fetch(PDO::FETCH_ASSOC);
    if (!$t) return null;
    if ($t['user_id']) {
        $u = portalUserTenantId($conn, (int)$t['user_id']);
        if ($u !== null) return $u;
    }
    return $t['tenant_id'] !== null ? (int)$t['tenant_id'] : null;
}

/**
 * Articles to offer in a ticket's pickers, matching a search.
 *
 * @param string $for  'requester' - only what the ticket's requester can read in the
 *                     portal, with the full portal address; 'analyst' - what this
 *                     analyst may read, with the Knowledge link
 */
function ticketArticleSearch(PDO $conn, int $ticketId, int $analystId, string $for, string $q, int $limit = 40): array
{
    $params = [];
    if ($for === 'requester') {
        [$where, $params] = portalKnowledgeScope($conn, ticketRequesterKnowledgeTenant($conn, $ticketId), 'a');
    } else {
        // knowledgeVisibilitySql gives " AND ..." (or nothing); the portal scope gives a bare fragment.
        [$vis, $params] = knowledgeVisibilitySql($conn, KnowledgeViewer::forAnalyst($conn, $analystId), 'a', ['lifecycle' => 'unarchived']);
        $where = '1=1' . $vis;
    }
    if ($q !== '') {
        $where .= " AND a.title LIKE ?";
        $params[] = '%' . $q . '%';
    }
    $s = $conn->prepare("SELECT a.id, a.title FROM knowledge_articles a WHERE $where ORDER BY a.title LIMIT " . (int)$limit);
    $s->execute($params);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    // Full addresses both ways: a reply is read in a mail client, and a note is plain
    // text an analyst may copy elsewhere.
    require_once __DIR__ . '/../public_url.php';
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['url'] = publicAbsoluteUrl($conn, ($for === 'requester' ? 'self-service/help-centre.php?id=' : 'knowledge/?article=') . $r['id']);
    }
    unset($r);
    return $rows;
}
