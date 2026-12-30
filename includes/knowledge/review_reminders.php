<?php
/**
 * Knowledge - review reminders (GH #469).
 *
 * An article has an owner and a next review date. Before this, a date passing was shown
 * on Knowledge -> Review and counted by Watchtower, and nobody was told. This tells each
 * owner, in ONE bell notification ("3 articles are due for review, 1 overdue"), linked to
 * Knowledge -> Review, which lists them with the reader's own permissions.
 *
 * Off by default. Knowledge -> Settings -> Reviews:
 *   knowledge_review_reminders   'off' | 'weekly' | 'daily'        default 'off'
 *   knowledge_review_warn_days   '0' | '7' | '14' | '30'           default '7' - also tell about
 *                                                                  reviews due within this many days
 *   knowledge_review_unowned_to  an analyst id, or ''              who hears about articles with no owner
 *                                                                  (or an owner who has left); '' = nobody
 *
 * Once per owner per period (the first run of the day, or of the ISO week), however often
 * the job runs - the workflow_scheduled_emissions ledger, as the Projects overdue digest
 * does. Nothing due, nothing sent. Archived articles and articles with no review date never
 * count.
 *
 * TRAP: the notification names no article. The unowned recipient may not be allowed to read
 * every unowned article, and the Review page they land on already applies permissions - so
 * counts only, never titles, and nothing restricted leaks through the bell.
 *
 * Delivered through NotificationsService::notify() as 'knowledge.review_due', so each analyst
 * can switch it off in Preferences -> Notifications like any other type. A workflow can email
 * it on from there if a team wants email too.
 */

require_once __DIR__ . '/../services/notifications.php';

const KB_REVIEW_MODES     = ['off', 'weekly', 'daily'];
const KB_REVIEW_WARN_DAYS = ['0', '7', '14', '30'];

/** The three settings, each checked against the values the settings page offers. */
function knowledgeReviewReminderSettings(PDO $conn): array
{
    $out = ['mode' => 'off', 'warn' => 7, 'unowned' => 0];
    try {
        $st = $conn->query("SELECT setting_key, setting_value FROM system_settings
                             WHERE setting_key IN ('knowledge_review_reminders', 'knowledge_review_warn_days', 'knowledge_review_unowned_to')");
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            $v = trim((string)$v);
            if ($k === 'knowledge_review_reminders' && in_array($v, KB_REVIEW_MODES, true)) $out['mode'] = $v;
            if ($k === 'knowledge_review_warn_days' && in_array($v, KB_REVIEW_WARN_DAYS, true)) $out['warn'] = (int)$v;
            if ($k === 'knowledge_review_unowned_to' && ctype_digit($v)) $out['unowned'] = (int)$v;
        }
    } catch (Throwable $e) {
        // No settings table yet: off.
    }
    return $out;
}

/**
 * Send this period's reminders. Returns ['notified' => n, 'articles' => n, 'unowned' => n].
 * $today is injectable for the tests ('Y-m-d', UTC).
 */
function knowledgeReviewRemindersRun(PDO $conn, ?string $today = null): array
{
    $s = knowledgeReviewReminderSettings($conn);
    $result = ['notified' => 0, 'articles' => 0, 'unowned' => 0];
    if ($s['mode'] === 'off') return $result;

    $today  = $today ?? gmdate('Y-m-d');
    $todayTs = strtotime($today . ' 00:00:00 UTC');
    $until  = gmdate('Y-m-d', $todayTs + $s['warn'] * 86400);
    $period = $s['mode'] === 'daily' ? $today : gmdate('o-\WW', $todayTs);

    // Owner who has left (inactive or deleted) = no owner: somebody still has to hear.
    $st = $conn->prepare(
        "SELECT ka.id, ka.next_review_date, an.id AS owner
           FROM knowledge_articles ka
      LEFT JOIN analysts an ON an.id = ka.owner_id AND an.is_active = 1
          WHERE COALESCE(ka.is_archived, 0) = 0
            AND ka.next_review_date IS NOT NULL
            AND ka.next_review_date <= ?"
    );
    $st->execute([$until]);

    $byRecipient = [];   // analyst id => ['due' => n, 'overdue' => n, 'unowned' => n]
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $owner = $a['owner'] !== null ? (int)$a['owner'] : 0;
        $to = $owner ?: $s['unowned'];
        if ($owner === 0) $result['unowned']++;
        if ($to <= 0) continue;
        $result['articles']++;
        $row = &$byRecipient[$to];
        $row = $row ?? ['due' => 0, 'overdue' => 0, 'unowned' => 0];
        $row[$a['next_review_date'] < $today ? 'overdue' : 'due']++;
        if ($owner === 0) $row['unowned']++;
        unset($row);
    }
    if (!$byRecipient) return $result;

    // The unowned recipient must still be an active analyst.
    if ($s['unowned'] > 0 && isset($byRecipient[$s['unowned']])) {
        $ok = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_active = 1");
        $ok->execute([$s['unowned']]);
        if (!$ok->fetchColumn()) unset($byRecipient[$s['unowned']]);
    }

    $claim = $conn->prepare("INSERT IGNORE INTO workflow_scheduled_emissions (trigger_event, entity_key, fingerprint, emitted_datetime)
                             VALUES ('knowledge.review_due', ?, ?, UTC_TIMESTAMP())");
    $languages = NotificationsService::languages($conn, array_keys($byRecipient));
    foreach ($byRecipient as $analystId => $n) {
        try {
            $claim->execute(['kb_review:' . $analystId, $s['mode'] . ':' . $period]);
        } catch (Throwable $e) {
            break;   // no ledger: sending without one would repeat every run
        }
        if ($claim->rowCount() !== 1) continue;   // already told this period
        $locale = $languages[$analystId] ?? 'en';
        $text = knowledgeReviewReminderText($n, $s['warn'], $locale);
        $id = NotificationsService::notify($conn, [
            'analyst_id'  => (int)$analystId,
            'event_type'  => 'knowledge.review_due',
            'entity_type' => 'knowledge_review',
            'entity_id'   => (int)$analystId,   // one row per person: next period's reminder updates it
            'entity_ref'  => I18n::tFor($locale, 'knowledge.settings.tab_reviews'),
            'title'       => $text['title'],
            'body'        => $text['body'],
            'actor_id'    => null,
            'actor_name'  => null,   // nobody's action: the schedule's
        ]);
        if ($id !== null) $result['notified']++;
    }
    return $result;
}

/** Only counts go into the bell, never titles of articles the reader may not be able to open. */
function knowledgeReviewReminderText(array $n, int $warn, string $locale): array
{
    $tr = fn(string $key, array $args) => I18n::tFor($locale, 'knowledge.reminder.' . $key, $args);
    $total = $n['due'] + $n['overdue'];
    $parts = [];
    if ($n['overdue']) $parts[] = $tr('overdue', ['count' => $n['overdue']]);
    if ($n['due']) $parts[] = $tr($warn > 0 ? 'within' : 'today', ['count' => $n['due'], 'days' => $warn]);
    if ($n['unowned']) $parts[] = $tr('unowned', ['count' => $n['unowned']]);
    return [
        'title' => $tr($total === 1 ? 'one' : 'many', ['count' => $total]),
        'body' => $tr('detail', ['parts' => implode(', ', $parts)]),
    ];
}
