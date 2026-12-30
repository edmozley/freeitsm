<?php
/**
 * "Was this helpful?" and "Report as outdated" on Knowledge articles (GH #468).
 *
 * A view says nothing about whether the reader found the answer, and a wrong step
 * could not be reported on the article itself. Now:
 *
 *   - VOTES: Yes / No at the end of an article, in Knowledge and in the portal's
 *     Help Centre. One vote per reader per article (an analyst or a signed-in
 *     portal user - never anonymous, so votes cannot be flooded), and a second vote
 *     replaces the first. A No may carry a comment.
 *   - OUTDATED REPORTS: an analyst says a step is wrong or out of date, with a
 *     comment. The article becomes due for review today (next_review_date), so it
 *     shows on the Review page, and its owner is told.
 *   - COMMENTS ARE FOR ANALYSTS ONLY: nothing here is ever shown in the portal.
 *     The owner (or a Knowledge manager) can mark a comment resolved once the
 *     article is fixed.
 *
 * One table, knowledge_feedback; kind 'vote' or 'outdated'. The owner (else the
 * author) is told through the bell (knowledge.feedback) when a No comes with a
 * comment or an article is reported - switchable in Preferences like any other.
 *
 * @wiki Knowledge-Feedback-Developer-Guide
 */

/** Has Database Verification made knowledge_feedback yet? Cached per request. */
function knowledgeFeedbackReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT 1 FROM knowledge_feedback LIMIT 0"); $ready = true; }
        catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/**
 * Who is giving feedback: exactly one of an analyst or a portal user.
 *
 * @param array{analyst_id?:int,user_id?:int} $who
 * @return array{0:string,1:int}  the column and the id
 */
function knowledgeFeedbackWho(array $who): array
{
    if (!empty($who['analyst_id'])) return ['analyst_id', (int)$who['analyst_id']];
    if (!empty($who['user_id']))    return ['user_id', (int)$who['user_id']];
    throw new InvalidArgumentException('Sign in to give feedback.');
}

/**
 * Record or change a reader's vote. The caller has already checked the reader may
 * read the article. Returns the vote as stored.
 *
 * @param array $who  ['analyst_id' => n] or ['user_id' => n]
 */
function knowledgeFeedbackVote(PDO $conn, int $articleId, array $who, bool $helpful, string $comment = ''): array
{
    [$col, $id] = knowledgeFeedbackWho($who);
    $comment = mb_substr(trim($comment), 0, 2000);
    if ($helpful) $comment = '';   // only a No asks what was missing
    $find = $conn->prepare("SELECT id FROM knowledge_feedback WHERE article_id = ? AND kind = 'vote' AND $col = ? ORDER BY id LIMIT 1");
    $find->execute([$articleId, $id]);
    $existing = $find->fetchColumn();
    if ($existing) {
        // A changed vote is a new opinion: an old resolved mark no longer applies.
        $conn->prepare("UPDATE knowledge_feedback SET helpful = ?, comment = ?, resolved_datetime = NULL, resolved_by_id = NULL,
                               updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
             ->execute([$helpful ? 1 : 0, $comment !== '' ? $comment : null, $existing]);
    } else {
        $conn->prepare("INSERT INTO knowledge_feedback (article_id, $col, kind, helpful, comment, created_datetime, updated_datetime)
                        VALUES (?, ?, 'vote', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([$articleId, $id, $helpful ? 1 : 0, $comment !== '' ? $comment : null]);
    }
    if (!$helpful && $comment !== '') {
        knowledgeFeedbackTellOwner($conn, $articleId, $who, 'no', $comment);
    }
    return ['helpful' => $helpful, 'comment' => $comment];
}

/**
 * An analyst reports an article as outdated: the report is kept, the article is due
 * for review today (an earlier date already set is kept), and its owner is told.
 *
 * @param array $who  ['analyst_id' => n] (or ['user_id' => n] if the portal is ever allowed)
 */
function knowledgeFeedbackReportOutdated(PDO $conn, int $articleId, array $who, string $comment): void
{
    [$col, $id] = knowledgeFeedbackWho($who);
    $comment = mb_substr(trim($comment), 0, 2000);
    if ($comment === '') throw new InvalidArgumentException('Say what is out of date.');
    $conn->prepare("INSERT INTO knowledge_feedback (article_id, $col, kind, comment, created_datetime, updated_datetime)
                    VALUES (?, ?, 'outdated', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([$articleId, $id, $comment]);
    // Due today - unless it was already due earlier, which stays (an overdue article
    // must not look less overdue because somebody reported it).
    $conn->prepare("UPDATE knowledge_articles SET next_review_date = DATE(UTC_TIMESTAMP())
                     WHERE id = ? AND (next_review_date IS NULL OR next_review_date > DATE(UTC_TIMESTAMP()))")
         ->execute([$articleId]);
    knowledgeFeedbackTellOwner($conn, $articleId, $who, 'outdated', $comment);
}

/**
 * Tell the article's owner (else its author) through the bell. Never the person who
 * gave the feedback (the bell's own rule), never for a Yes.
 *
 * @param string $what  'no' or 'outdated'
 */
function knowledgeFeedbackTellOwner(PDO $conn, int $articleId, array $who, string $what, string $comment): void
{
    try {
        $a = $conn->prepare("SELECT title, COALESCE(owner_id, author_id) AS tell FROM knowledge_articles WHERE id = ?");
        $a->execute([$articleId]);
        $row = $a->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['tell'])) return;
        require_once __DIR__ . '/../services/notifications.php';
        NotificationsService::notify($conn, [
            'analyst_id'  => (int)$row['tell'],
            'event_type'  => 'knowledge.feedback',
            'entity_type' => 'knowledge_article',
            'entity_id'   => $articleId,
            'title'       => (string)$row['title'],
            'body' => I18n::tFor(NotificationsService::languages($conn, [$row['tell']])[$row['tell']] ?? 'en',
                $what === 'outdated' ? 'common.bell.outdated' : 'common.bell.unhelpful',
                ['comment' => mb_substr($comment, 0, 300)]),
            'actor_id'    => !empty($who['analyst_id']) ? (int)$who['analyst_id'] : 0,
            'reason'      => 'owner',
        ]);
    } catch (Throwable $e) {
        error_log('knowledge feedback: telling the owner failed: ' . $e->getMessage());
    }
}

/**
 * An article's feedback for analysts: the helpful counts, this reader's own vote,
 * and the comments (No votes with a comment, and outdated reports), open ones first.
 *
 * @param array $who  the reader asking, for "your vote"
 */
function knowledgeFeedbackFor(PDO $conn, int $articleId, array $who = []): array
{
    $c = $conn->prepare("SELECT SUM(helpful = 1) AS yes, SUM(helpful = 0) AS no FROM knowledge_feedback WHERE article_id = ? AND kind = 'vote'");
    $c->execute([$articleId]);
    $counts = $c->fetch(PDO::FETCH_ASSOC) ?: [];
    $mine = null;
    if ($who) {
        [$col, $id] = knowledgeFeedbackWho($who);
        $m = $conn->prepare("SELECT helpful, comment FROM knowledge_feedback WHERE article_id = ? AND kind = 'vote' AND $col = ? LIMIT 1");
        $m->execute([$articleId, $id]);
        if ($r = $m->fetch(PDO::FETCH_ASSOC)) $mine = ['helpful' => (int)$r['helpful'] === 1, 'comment' => (string)$r['comment']];
    }
    $l = $conn->prepare(
        "SELECT f.id, f.kind, f.comment, f.created_datetime, f.updated_datetime, f.resolved_datetime,
                COALESCE(an.full_name, NULLIF(u.display_name, ''), u.email, '') AS who, CASE WHEN f.user_id IS NULL THEN 'analyst' ELSE 'portal' END AS who_kind,
                rb.full_name AS resolved_by
           FROM knowledge_feedback f
           LEFT JOIN analysts an ON an.id = f.analyst_id
           LEFT JOIN users u ON u.id = f.user_id
           LEFT JOIN analysts rb ON rb.id = f.resolved_by_id
          WHERE f.article_id = ? AND f.comment IS NOT NULL AND f.comment <> ''
          ORDER BY (f.resolved_datetime IS NULL) DESC, f.updated_datetime DESC
          LIMIT 200");
    $l->execute([$articleId]);
    $comments = $l->fetchAll(PDO::FETCH_ASSOC);
    $open = count(array_filter($comments, fn($r) => $r['resolved_datetime'] === null));
    return ['yes' => (int)($counts['yes'] ?? 0), 'no' => (int)($counts['no'] ?? 0), 'mine' => $mine,
            'comments' => $comments, 'open' => $open];
}

/**
 * Mark a comment resolved (or open again). The caller checks the analyst may: the
 * article's owner, or a Knowledge manager.
 */
function knowledgeFeedbackResolve(PDO $conn, int $feedbackId, int $articleId, int $analystId, bool $resolved): bool
{
    $st = $conn->prepare($resolved
        ? "UPDATE knowledge_feedback SET resolved_datetime = UTC_TIMESTAMP(), resolved_by_id = ? WHERE id = ? AND article_id = ?"
        : "UPDATE knowledge_feedback SET resolved_datetime = NULL, resolved_by_id = NULL WHERE id = ? AND article_id = ? AND ? > 0");
    $st->execute($resolved ? [$analystId, $feedbackId, $articleId] : [$feedbackId, $articleId, $analystId]);
    return $st->rowCount() > 0;
}

/**
 * SQL condition for the Review page's Feedback tab: articles with an open comment
 * (an unresolved No with a comment, or an unresolved outdated report).
 */
function knowledgeFeedbackOpenSql(string $alias = 'ka'): string
{
    return "EXISTS (SELECT 1 FROM knowledge_feedback kf WHERE kf.article_id = $alias.id AND kf.resolved_datetime IS NULL
                     AND kf.comment IS NOT NULL AND kf.comment <> '' AND (kf.kind = 'outdated' OR kf.helpful = 0))";
}
