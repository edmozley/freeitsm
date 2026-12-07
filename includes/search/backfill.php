<?php
/**
 * Rebuild the search corpus from ticket content already in the database.
 *
 * Reads `tickets.subject`, `emails.body_content`, `ticket_notes.note_text` and
 * `knowledge_articles.body` — all already text — and, since #53's tier 1, the
 * text of attachments it can read without help (`.txt`, `.docx`, `.xlsx` and
 * friends; see includes/search/extract.php).
 *
 * ⚠️ It does NOT re-open files it has read before. Extraction is cached in
 * `attachment_text`, so a rebuild of the search index costs no file reads at
 * all — which is the whole reason that table exists, and matters far more once
 * tier 2 is doing OCR on PDFs.
 *
 * It is also not a one-off. The same code is the "rebuild the index" command a
 * grown installation needs after a schema change, after the full-text settings
 * are corrected, or simply when someone suspects the corpus has drifted.
 *
 * SAFE TO RE-RUN. Every write is an upsert keyed on (source_type, source_id), so
 * running it twice updates in place rather than duplicating. It only ever writes
 * to `search_documents` — the source tables are read and never modified.
 *
 * ⚠️ COMMITS AS IT GOES, in batches. It cannot wrap the whole run in one
 * transaction: InnoDB does not expose uncommitted rows to MATCH...AGAINST, so
 * nothing indexed would be searchable until the very end, and a long run would
 * hold a huge transaction open for no benefit.
 */

require_once __DIR__ . '/corpus.php';
require_once __DIR__ . '/indexer.php';   // the shared per-ticket document builder
require_once __DIR__ . '/records.php';   // tasks, changes, problems, contracts, projects (Global Search)

/**
 * Fills the search corpus from existing tickets, emails, notes, attachments and Knowledge
 * articles, in resumable batches.
 *
 * @param array $opts  batch (50-2000), max_body_chars, since_ticket_id (resume point), limit (0 = all), articles (false skips)
 * @param callable|null $progress fn(string $stage, int $done, int $total): void
 * @return array{tickets:int,emails:int,notes:int,articles:int,skipped:int,seconds:float}
 */
function searchBackfillRun(PDO $conn, array $opts = [], ?callable $progress = null): array {
    $batch     = max(50, min(2000, (int)($opts['batch'] ?? 500)));
    $maxBody   = max(1000, (int)($opts['max_body_chars'] ?? 200000));
    $sinceId   = (int)($opts['since_ticket_id'] ?? 0);
    $limit     = (int)($opts['limit'] ?? 0);          // 0 = everything; used for a quick sample
    $started   = microtime(true);
    // Articles are a separate pass. A CHUNKED caller (the Search screen rebuilds
    // in slices so a large install cannot hit max_execution_time) turns them off
    // for every slice but the last, or every slice would redo all of them.
    $doArticles = !isset($opts['articles']) || $opts['articles'];

    // last_ticket_id is what makes the run resumable: the caller passes it back
    // as since_ticket_id to continue where this one stopped.
    $counts    = ['tickets' => 0, 'emails' => 0, 'notes' => 0, 'attachments' => 0, 'articles' => 0,
                  'skipped' => 0, 'last_ticket_id' => $sinceId, 'tickets_remaining' => 0];

    if (!searchCorpusReady($conn)) {
        throw new RuntimeException('search_documents does not exist — run Database Verification first.');
    }

    // Deleted tickets are skipped rather than indexed-then-hidden: a trashed
    // ticket's words should not sit in a searchable table at all.
    $where = "t.deleted_datetime IS NULL AND t.id > ?";
    $args  = [$sinceId];
    $limitSql = $limit > 0 ? " LIMIT $limit" : '';

    $cnt = $conn->prepare("SELECT COUNT(*) FROM tickets t WHERE $where");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();

    $sel = $conn->prepare("SELECT t.id, t.subject, t.tenant_id, t.created_datetime
                             FROM tickets t
                            WHERE $where
                            ORDER BY t.id$limitSql");
    $sel->execute($args);
    $tickets = $sel->fetchAll(PDO::FETCH_ASSOC);

    $done = 0;
    $conn->beginTransaction();
    foreach ($tickets as $t) {
        // ONE definition of what a ticket's corpus rows are, shared with the live
        // indexer (includes/search/indexer.php). It used to be written out again
        // here; if the two ever drifted, a search result would depend on whether
        // a ticket happened to be indexed live or by a rebuild, which is close to
        // undebuggable. The subject/message/note construction now lives there.
        $one = searchIndexTicket($conn, (int)$t['id'], $maxBody);
        $counts['tickets'] += $one['tickets'];
        $counts['attachments'] += $one['attachments'];
        $counts['emails']  += $one['emails'];
        $counts['notes']   += $one['notes'];
        $counts['skipped'] += $one['skipped'];
        $counts['last_ticket_id'] = (int)$t['id'];

        if (++$done % $batch === 0) {
            $conn->commit();
            $conn->beginTransaction();
            if ($progress) $progress('tickets', $done, $total);
        }
    }
    $conn->commit();
    if ($progress) $progress('tickets', $done, $total);

    // How many tickets a resuming caller still has to go. Counted after the pass
    // so a chunked rebuild can show honest progress and know when to stop.
    try {
        $rem = $conn->prepare("SELECT COUNT(*) FROM tickets
                                WHERE deleted_datetime IS NULL AND id > ?");
        $rem->execute([$counts['last_ticket_id']]);
        $counts['tickets_remaining'] = (int)$rem->fetchColumn();
    } catch (Exception $e) { $counts['tickets_remaining'] = 0; }

    // Records that are not tickets (Global Search) follow the articles' switch
    // unless told otherwise: a chunked caller walks them in their own stages
    // (searchRebuildSlice()).
    $doRecords = isset($opts['records']) ? (bool)$opts['records'] : $doArticles;
    $counts['records'] = [];

    if ($doArticles) {
    // ── Knowledge articles ──────────────────────────────────────────────────
    // A separate pass, not part of the ticket loop, because an article hangs off
    // no ticket. Archived ones are skipped for the same reason trashed tickets
    // are: the command palette has always excluded them, so indexing them would
    // put results in one search that the rest of the product hides.
    try {
        // ⚠️ Every article, on purpose — see searchIndexArticle(). A backfill that
        // indexed only what the person running it can read would silently build a
        // partial index for the whole install.
        $aSel = $conn->query(
            "SELECT id FROM knowledge_articles
              WHERE is_archived = 0 OR is_archived IS NULL
              ORDER BY id"
        );
        $articleIds = array_map('intval', $aSel->fetchAll(PDO::FETCH_COLUMN));

        $aDone = 0;
        $conn->beginTransaction();
        foreach ($articleIds as $aid) {
            if (searchIndexArticle($conn, $aid, $maxBody)) $counts['articles']++;
            if (++$aDone % $batch === 0) {
                $conn->commit();
                $conn->beginTransaction();
                if ($progress) $progress('articles', $aDone, count($articleIds));
            }
        }
        $conn->commit();
        if ($progress) $progress('articles', $aDone, count($articleIds));
    } catch (Exception $e) {
        // An install without the knowledge module, or a part-migrated one, simply
        // contributes no articles. Tickets are already indexed and committed.
        if ($conn->inTransaction()) $conn->commit();
        error_log('[searchBackfillRun] articles: ' . $e->getMessage());
    }
    }

    if ($doRecords) {
        foreach (array_keys(searchRecordTypes()) as $type) {
            $counts['records'][$type] = 0;
            $since = 0;
            try {
                do {
                    $one = searchBackfillRecords($conn, $type, $since, $batch, $maxBody);
                    $counts['records'][$type] += $one['indexed'];
                    $since = $one['last_id'];
                    if ($progress) $progress($type, $counts['records'][$type], $counts['records'][$type] + $one['remaining']);
                } while ($one['remaining'] > 0 && $one['indexed'] > 0);
            } catch (Throwable $e) {
                // A module whose table is missing contributes nothing; the rest go on.
                error_log('[searchBackfillRun] ' . $type . ': ' . $e->getMessage());
            }
        }
    }

    // A whole run - every ticket, article and record type - has written what
    // Global Search needs, so the index is current (as the staged rebuild's
    // final stage records it). A sample or a partial run proves nothing.
    if ($sinceId === 0 && $limit === 0 && $doArticles && $doRecords) {
        require_once __DIR__ . '/global.php';
        globalSearchSettingPut($conn, SEARCH_INDEX_VERSION_SETTING, (string)SEARCH_INDEX_VERSION);
    }

    $counts['seconds'] = round(microtime(true) - $started, 2);
    return $counts;
}

/**
 * Index one slice of a record type (tasks, changes, …), in id order from
 * $sinceId. Every record, whoever is running it - see searchIndexRecord().
 * Commits as it goes, for the same reason searchBackfillRun() does.
 *
 * @param string $type  a key of searchRecordTypes()
 * @param int $sinceId  resume point: only ids above it
 * @param int $limit  how many records this slice
 * @param int $maxBody  the most characters of each text field
 * @return array{indexed:int, last_id:int, remaining:int}
 */
function searchBackfillRecords(PDO $conn, string $type, int $sinceId, int $limit, int $maxBody = SEARCH_INDEX_MAX_BODY): array {
    $def = searchRecordTypes()[$type] ?? null;
    if ($def === null) throw new InvalidArgumentException("Unknown search record type '$type'");
    $limit = max(1, $limit);

    $st = $conn->prepare("SELECT id FROM `{$def['table']}` WHERE id > ? ORDER BY id LIMIT $limit");
    $st->execute([$sinceId]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

    $out = ['indexed' => 0, 'last_id' => $sinceId, 'remaining' => 0];
    $conn->beginTransaction();
    try {
        foreach ($ids as $i => $id) {
            if (searchIndexRecord($conn, $type, $id, $maxBody)) $out['indexed']++;
            $out['last_id'] = $id;
            if (($i + 1) % 200 === 0) { $conn->commit(); $conn->beginTransaction(); }
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }

    $rem = $conn->prepare("SELECT COUNT(*) FROM `{$def['table']}` WHERE id > ?");
    $rem->execute([$out['last_id']]);
    $out['remaining'] = (int)$rem->fetchColumn();
    return $out;
}

/** The order the System screen's rebuild walks, one slice per call. */
const SEARCH_REBUILD_STAGES = ['tickets', 'task', 'change', 'problem', 'contract', 'project', 'final'];
/** Rows per slice: small enough that one call cannot time out on a slow box. */
const SEARCH_REBUILD_SLICE = 200;

/**
 * One slice of the System → Search rebuild.
 *
 * Stages: tickets (resumed by ticket id, as it always was), then each record
 * type, then 'final': knowledge articles, the prune, and the index version that
 * tells Global Search the corpus holds every type. The caller passes back the
 * stage and since_id it is given until done is true.
 *
 * @param string $stage  one of SEARCH_REBUILD_STAGES; unknown is treated as 'tickets'
 * @param int $sinceId  the resume point within the stage
 * @return array  done, stage, since_id (next call), remaining (this stage), last_ticket_id,
 *                tickets_remaining, indexed{tickets,emails,notes,articles,records}, seconds
 */
function searchRebuildSlice(PDO $conn, string $stage, int $sinceId): array {
    if (!in_array($stage, SEARCH_REBUILD_STAGES, true)) $stage = 'tickets';
    $started = microtime(true);
    $out = ['done' => false, 'stage' => $stage, 'since_id' => $sinceId, 'remaining' => 0,
            'last_ticket_id' => 0, 'tickets_remaining' => 0,
            'indexed' => ['tickets' => 0, 'emails' => 0, 'notes' => 0, 'articles' => 0, 'records' => 0]];
    $next = SEARCH_REBUILD_STAGES[array_search($stage, SEARCH_REBUILD_STAGES, true) + 1] ?? 'final';

    if ($stage === 'tickets') {
        $res = searchBackfillRun($conn, ['since_ticket_id' => $sinceId, 'limit' => SEARCH_REBUILD_SLICE,
                                         'articles' => false, 'records' => false]);
        foreach (['tickets', 'emails', 'notes'] as $k) $out['indexed'][$k] = $res[$k];
        $out['last_ticket_id']    = $res['last_ticket_id'];
        $out['tickets_remaining'] = $res['tickets_remaining'];
        $out['remaining']         = $res['tickets_remaining'];
        [$out['stage'], $out['since_id']] = $res['tickets_remaining'] === 0 ? [$next, 0] : ['tickets', $res['last_ticket_id']];
    } elseif ($stage !== 'final') {
        $res = searchBackfillRecords($conn, $stage, $sinceId, SEARCH_REBUILD_SLICE);
        $out['indexed']['records'] = $res['indexed'];
        $out['remaining'] = $res['remaining'];
        [$out['stage'], $out['since_id']] = $res['remaining'] === 0 ? [$next, 0] : [$stage, $res['last_id']];
    } else {
        // A ticket id beyond the end: this pass is only here for the articles.
        $res = searchBackfillRun($conn, ['since_ticket_id' => PHP_INT_MAX, 'articles' => true, 'records' => false]);
        $out['indexed']['articles'] = $res['articles'];
        searchBackfillPrune($conn);
        require_once __DIR__ . '/global.php';
        globalSearchSettingPut($conn, SEARCH_INDEX_VERSION_SETTING, (string)SEARCH_INDEX_VERSION);
        $out['done'] = true;
        $out['since_id'] = 0;
    }
    $out['seconds'] = round(microtime(true) - $started, 2);
    return $out;
}

/**
 * Remove every corpus row whose source has gone: tickets deleted or trashed
 * (the foreign key handles a hard DELETE; this covers the soft delete), and
 * records whose row no longer exists.
 */
function searchBackfillPrune(PDO $conn): int {
    $sql = "DELETE sd FROM search_documents sd
            JOIN tickets t ON t.id = sd.ticket_id
            WHERE t.deleted_datetime IS NOT NULL";
    $st = $conn->prepare($sql);
    $st->execute();
    $n = $st->rowCount();
    foreach (searchRecordTypes() as $type => $def) {
        try {
            $st = $conn->prepare("DELETE sd FROM search_documents sd
                                   WHERE sd.source_type = ?
                                     AND NOT EXISTS (SELECT 1 FROM `{$def['table']}` x WHERE x.id = sd.source_id)");
            $st->execute([$type]);
            $n += $st->rowCount();
        } catch (Throwable $e) {
            error_log('[searchBackfillPrune] ' . $type . ': ' . $e->getMessage());
        }
    }
    // Knowledge articles deleted without being taken out of the index (a direct
    // delete, an old test fixture): never shown - visibility is judged on the live
    // table - but they made System -> Search read "202 indexed of 2" and bloated
    // the corpus. Same sweep as the record types above (PR #537 review).
    try {
        $st = $conn->prepare("DELETE sd FROM search_documents sd
                               WHERE sd.source_type = ?
                                 AND NOT EXISTS (SELECT 1 FROM knowledge_articles x WHERE x.id = sd.source_id)");
        $st->execute([SEARCH_SOURCE_KB_ARTICLE]);
        $n += $st->rowCount();
    } catch (Throwable $e) {
        error_log('[searchBackfillPrune] kb_article: ' . $e->getMessage());
    }
    return $n;
}
