<?php
/**
 * THE search function. Nothing else in FreeITSM writes a search query.
 *
 * That is the whole point of this file. If `MATCH ... AGAINST` appears in six
 * endpoints then changing how search works — or changing what answers it — is a
 * rewrite. Behind one function it is a second implementation of one function.
 * See the Full-Text-Search wiki page for the reasoning.
 *
 * TWO RULES CALLERS MUST NOT BREAK
 *
 *  1. THE PERMISSION PREDICATE GOES INTO THE QUERY, NEVER OVER THE RESULTS.
 *     Filtering afterwards starves results: the index returns its top N by
 *     relevance, you discard what the caller may not see, and hand back three
 *     rows while hundreds they were entitled to never made the top N. It fails
 *     worst for the least privileged user, who is also the least likely to be
 *     the one testing it.
 *
 *  2. THE SCOPE IS A DATA STRUCTURE, NOT SQL. A SQL fragment would weld this to
 *     MySQL. FreeITSM computes the predicate; the backend merely applies it.
 *     Replicating POLICY into a second system is dangerous; passing a COMPUTED
 *     FILTER to a dumb store is ordinary.
 *
 * WHAT IT WILL AND WILL NOT MATCH. Word order is irrelevant and phrases work,
 * but MySQL has no stemmer and no fuzzy matching: "printers" will not match
 * "printer" and a typo finds nothing. searchParseQuery() adds a trailing
 * wildcard to soften the first of those. See §4.6 of the wiki page.
 */

require_once __DIR__ . '/corpus.php';
require_once __DIR__ . '/records.php';   // the record-type registry and its visibility clause

/**
 * The shortest word this server will index. Read from the server rather than
 * assumed, because it is not the same everywhere — WAMP ships 0, stock MySQL is
 * 3 — and requiring a term below it in boolean mode returns NOTHING AT ALL
 * rather than ignoring it. That is the difference between "search works" and
 * "search mysteriously returns nothing for that phrase".
 */
function searchMinTokenSize(PDO $conn): int {
    static $n = null;
    if ($n !== null) return $n;
    try {
        $n = (int)$conn->query("SELECT @@innodb_ft_min_token_size")->fetchColumn();
    } catch (Throwable) {
        $n = 3;   // stock MySQL
    }
    return $n;
}

/**
 * The words MySQL leaves out of its full-text index (its stopword list) - "the", "how", "from",
 * "what"... Read from the server, so it matches however the server is set up: none when
 * stopwords are switched off, the server's own table when one is set, else InnoDB's default list.
 *
 * Why it matters: searchParseQuery() makes every word REQUIRED (+word*). A required word that
 * is never indexed can only match by accident - "+the*" happens to find "there" or "these" - so a
 * natural question ("how do I reset my password") found NOTHING while "reset password" found two
 * articles (found 5 Dec 2026, through Talk). Stopwords are dropped like words that are too short.
 *
 * @return string[] lower-case
 */
function searchStopwords(PDO $conn): array {
    static $words = null;
    if ($words !== null) return $words;
    $default = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la',
                'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];
    try {
        if ((string)$conn->query('SELECT @@innodb_ft_enable_stopword')->fetchColumn() === '0') return $words = [];
        $table = (string)$conn->query('SELECT @@innodb_ft_server_stopword_table')->fetchColumn();
        if ($table !== '' && preg_match('~^[A-Za-z0-9_$]+/[A-Za-z0-9_$]+$~', $table)) {
            [$db, $tb] = explode('/', $table);
            $rows = $conn->query("SELECT value FROM `$db`.`$tb`")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $rows = $conn->query('SELECT value FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD')->fetchAll(PDO::FETCH_COLUMN);
        }
        $words = array_values(array_unique(array_map(fn($w) => mb_strtolower((string)$w, 'UTF-8'), $rows)));
    } catch (Throwable) {
        $words = $default;   // no rights to read the list - InnoDB's stock one
    }
    return $words;
}

/**
 * Turn what a person typed into a MySQL boolean-mode query.
 *
 * The user-facing language is deliberately tiny — words, "quoted phrases" and
 * -exclusions — so that it can be translated for a different engine later
 * without the syntax having leaked into the UI.
 *
 * ⚠️ Terms too short to be indexed are DROPPED, not passed through. Requiring
 * one would make the whole query match nothing. They come back in `dropped` so
 * the caller can say so rather than silently returning an empty page.
 *
 * @param string $raw  the search text as the user typed it - untrusted
 * @param int $minToken  the shortest word MySQL indexes (innodb_ft_min_token_size); shorter words are dropped
 * @param string[] $stopwords  words MySQL does not index (searchStopwords()) - dropped too, never required
 * @return array{expr:string,terms:array,phrases:array,excluded:array,dropped:array}
 */
function searchParseQuery(string $raw, int $minToken = 3, array $stopwords = []): array {
    $raw = trim($raw);
    $phrases = $terms = $excluded = $dropped = [];

    // Quoted phrases first, so their spaces survive the word split.
    if (preg_match_all('~"([^"]+)"~u', $raw, $m)) {
        foreach ($m[1] as $p) {
            $p = trim(preg_replace('~[+\-><()\~*@"]+~u', ' ', $p));
            if ($p !== '') $phrases[] = $p;
        }
        $raw = preg_replace('~"[^"]*"~u', ' ', $raw);
    }

    foreach (preg_split('~\s+~u', (string)$raw, -1, PREG_SPLIT_NO_EMPTY) as $word) {
        $negate = ($word[0] ?? '') === '-';
        if ($negate) $word = mb_substr($word, 1, null, 'UTF-8');

        // SPLIT on anything that is not a word character — do not DELETE it.
        //
        // This used to strip the punctuation out and glue what was left
        // together, so "05145-8841815" was searched for as the single token
        // "051458841815". MySQL had indexed it as TWO tokens, "05145" and
        // "8841815", because it splits on punctuation exactly like this — so the
        // glued-together string appeared nowhere and the search found nothing,
        // while the very same value typed with a space found it at once (GH #102).
        //
        // The quoted-phrase branch above never had the bug: it replaces the same
        // characters with a SPACE. The two branches differed by one character.
        //
        // Word characters here mirror what InnoDB's default parser treats as one:
        // letters, digits and underscore. Everything else — hyphen, slash, dot,
        // comma, colon, apostrophe, and the boolean operators, which are ours to
        // add rather than the user's to inject — is a separator.
        $bits = preg_split('~[^\p{L}\p{N}_]+~u', (string)$word, -1, PREG_SPLIT_NO_EMPTY);
        if (!$bits) continue;

        foreach ($bits as $clean) {
            if (mb_strlen($clean, 'UTF-8') < max(1, $minToken)) { $dropped[] = $clean; continue; }
            // TRAP: a stopword is never indexed, so requiring it (+how*) made a natural question match nothing.
            if (!$negate && $stopwords && in_array(mb_strtolower($clean, 'UTF-8'), $stopwords, true)) { $dropped[] = $clean; continue; }
            if ($negate) $excluded[] = $clean; else $terms[] = $clean;
        }
    }

    $parts = [];
    foreach ($phrases  as $p) $parts[] = '+"' . $p . '"';
    // Trailing wildcard is the documented mitigation for MySQL having no stemmer:
    // it lets "printer" find "printers". It over-matches on short stems, which is
    // the accepted trade.
    foreach ($terms    as $t) $parts[] = '+' . $t . '*';
    foreach ($excluded as $e) $parts[] = '-' . $e;

    return [
        'expr'     => implode(' ', $parts),
        'terms'    => $terms,
        'phrases'  => $phrases,
        'excluded' => $excluded,
        'dropped'  => $dropped,
    ];
}

/**
 * Build the scope structure for an analyst.
 *
 * Company scoping mirrors ticketTenantFilter() exactly — including that a NULL
 * tenant means "the default company" and is only visible when the analyst's
 * active company IS the default. Ticket search in FreeITSM is not restricted by
 * department or team (see api/tickets/search_tickets.php), so neither is this.
 *
 * @param array $overrides  scope keys to replace after the defaults, e.g. ['include_internal' => false, 'source_types' => [...]]
 */
function searchScopeForAnalyst(PDO $conn, int $analystId, array $overrides = []): array {
    $scope = [
        'tenant_id'         => null,   // null = no company filtering at all
        'include_default'   => true,   // may this caller see rows whose source had a NULL tenant?
        'include_internal'  => true,   // internal notes — false for anything customer-facing
        'include_deleted'   => false,  // trashed tickets stay out
        'exclude_closed'    => false,  // true = drop tickets whose status is flagged closed (#149)
        'source_types'      => null,   // null = every kind
        'ticket_ids'        => null,   // null = no restriction
        'require_ticket'    => false,  // true = only documents attached to a ticket
        // Which modules this caller may read. Attached documents inherit their
        // visibility from the record they hang off, so the corpus row alone
        // cannot answer whether they may be listed — see below.
        // The grants NOW, not the copy taken at sign-in (analystAllowedModulesNow()).
        // Less any module switched off for the install (GH #217).
        'allowed_modules'   => modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, (int)$analystId)),
        // The department rule (includes/ticket_department_scope.php): whose departments' tickets.
        'department_analyst' => (int)$analystId,
    ];

    if (function_exists('isMultiTenant') && isMultiTenant($conn)) {
        $active  = getActiveTenantId($conn, $analystId);
        $default = getDefaultTenantId($conn);
        if (!analystCanAccessTenant($conn, $analystId, $active)) {
            // No company at all: shared entries only, never the Default company's
            // (see activeTenantFilter() in tenancy.php). -1 matches no company.
            $scope['tenant_id']       = -1;
            $scope['include_default'] = false;
        } else {
            $scope['tenant_id']       = $active;
            $scope['include_default'] = ($active === $default);
        }
    }
    $scope = array_merge($scope, $overrides);

    // TRAP: a caller's company list NARROWS, never widens (hardening from the
    // PR #537 review). Global Search passes every company the analyst may see;
    // a later front door (REST, MCP) must not be able to pass more, or a NULL
    // list meaning "every company", or include_default for an analyst without
    // the Default company. Cut down to what the analyst can reach, here, where
    // every scope is built.
    if (function_exists('isMultiTenant') && isMultiTenant($conn)) {
        $reach   = array_map('intval', getAccessibleTenantIds($conn, (int)$analystId));
        $default = getDefaultTenantId($conn);
        if (isset($scope['tenant_ids']) && is_array($scope['tenant_ids'])) {
            $scope['tenant_ids'] = array_values(array_intersect(array_map('intval', $scope['tenant_ids']), $reach));
            $scope['include_default'] = !empty($scope['include_default']) && in_array($default, $scope['tenant_ids'], true);
        } elseif (empty($scope['tenant_id'])) {
            // tenant_id null with no list would render as "no company filter at all".
            $scope['tenant_ids'] = $reach;
            $scope['include_default'] = !empty($scope['include_default']) && in_array($default, $reach, true);
        } elseif ((int)$scope['tenant_id'] !== -1 && !in_array((int)$scope['tenant_id'], $reach, true)) {
            $scope['tenant_id'] = -1;
            $scope['include_default'] = false;
        }
    }

    /*
     * ⚠️ ATTACHED DOCUMENTS NEED MORE THAN THE ROW SAYS (discussion #76).
     *
     * Every other source type can be judged from the corpus row itself: a tenant
     * and an internal flag are the whole rule. A document's visibility lives in
     * OTHER TABLES — it is readable if you can see at least one record it is
     * attached to — and that changes after indexing, so it cannot be baked in.
     *
     * The clause is built here, where the analyst is known, and rendered by
     * searchScopeToSql() with everything else. Computed once per search rather
     * than per row: it is a join, not a loop.
     */
    $scope['document_clause'] = searchDocumentClause($conn, (int)$analystId, $scope);

    // Tasks, changes, problems, contracts, projects and articles: judged on
    // their own table at query time (searchRecordVisibilityClause() fails
    // closed per type on its own).
    $scope['analyst_id']    = (int)$analystId;
    $scope['record_clause'] = searchRecordVisibilityClause($conn, (int)$analystId, $scope, 'sd');

    return $scope;
}

/** The document clause that leaves documents out altogether. */
const SEARCH_NO_DOCUMENTS_CLAUSE = " AND sd.source_type <> 'document'";

/**
 * The attached-documents clause for a scope: a document is found when the
 * analyst can see at least one record it is attached to. In the active company,
 * or - for a scope across several companies (tenant_ids) - in any of them.
 * Documents are left out entirely when the clause cannot be built. Fail closed.
 *
 * @param int $analystId  who is searching
 * @param array $scope  the scope so far: allowed_modules, optional tenant_ids
 * @return array{0:string,1:array}
 */
function searchDocumentClause(PDO $conn, int $analystId, array $scope): array {
    try {
        require_once __DIR__ . '/documents_index.php';
        $companies = (isset($scope['tenant_ids']) && is_array($scope['tenant_ids'])) ? $scope['tenant_ids'] : null;
        // document_modules: the modules whose records a document may be found through,
        // when they differ from the types searched (an API key: see searchScopeForApiKey()).
        $modules = array_key_exists('document_modules', $scope) ? $scope['document_modules'] : ($scope['allowed_modules'] ?? null);
        return documentSearchVisibilityClause($conn, $analystId, $modules, 'sd', $companies);
    } catch (Throwable) {
        return [SEARCH_NO_DOCUMENTS_CLAUSE, []];
    }
}

/** Does this scope leave documents out altogether? */
function searchScopeExcludesDocuments(array $scope): bool {
    return ($scope['document_clause'][0] ?? '') === SEARCH_NO_DOCUMENTS_CLAUSE;
}

/**
 * The company rule of a scope for one company column, NULL read as the Default
 * company: " AND (col IN (...) OR col IS NULL)". ['', []] when the scope does
 * no company filtering; " AND 1 = 0" for an empty company set.
 *
 * @param array $scope  a search scope (tenant_ids, else tenant_id, plus include_default)
 * @param string $col  the qualified column, e.g. 't.tenant_id' (trusted); 'NULL' for a table without one
 * @return array{0:string,1:array}
 */
function searchScopeCompanySql(array $scope, string $col): array {
    $nullOk = !empty($scope['include_default']) ? " OR $col IS NULL" : '';
    if (isset($scope['tenant_ids']) && is_array($scope['tenant_ids'])) {
        $ids = array_values(array_unique(array_map('intval', $scope['tenant_ids'])));
        if (!$ids) return [" AND 1 = 0", []];
        return [" AND ($col IN (" . implode(',', array_fill(0, count($ids), '?')) . ")$nullOk)", $ids];
    }
    if (!empty($scope['tenant_id'])) {
        return [" AND ($col = ?$nullOk)", [(int)$scope['tenant_id']]];
    }
    return ['', []];
}

/**
 * The source types a caller with these modules may see, as SQL.
 *
 * Tickets carry their messages, notes and attachments; Knowledge its articles;
 * each record type its own module (searchRecordTypes()). Documents are always
 * listed here because their own clause (documentSearchVisibilityClause) judges
 * them by the records they hang off. Anything else - a type added later and not
 * mapped - is left out. Fail closed.
 *
 * @param ?array $allowedModules  module keys; null = every module
 * @param string $alias  the alias the calling query gives search_documents
 * @return array{0:string,1:array}
 */
function searchModuleTypeClause(?array $allowedModules, string $alias = 'sd'): array {
    if ($allowedModules === null) return ['', []];
    $types = ['document'];   // SEARCH_SOURCE_DOCUMENT; that constant lives in documents_index.php, loaded only when needed
    if (in_array('tickets', $allowedModules, true)) {
        array_push($types, SEARCH_SOURCE_TICKET, SEARCH_SOURCE_EMAIL, SEARCH_SOURCE_NOTE, SEARCH_SOURCE_ATTACHMENT);
    }
    if (in_array('knowledge', $allowedModules, true)) $types[] = SEARCH_SOURCE_KB_ARTICLE;
    foreach (searchRecordTypes() as $type => $def) {
        if (in_array($def['module'], $allowedModules, true)) $types[] = $type;
    }
    return [" AND $alias.source_type IN (" . implode(',', array_fill(0, count($types), '?')) . ")", $types];
}

/**
 * Translate the scope structure into SQL. The ONLY place this happens.
 *
 * @param array $scope  the scope structure built by searchScopeForAnalyst()
 * @param string $alias  the alias the calling query gives search_documents
 * @return array{0:string,1:array} [sql fragment, params]
 */
function searchScopeToSql(array $scope, string $alias = 'sd'): array {
    $sql = '';
    $params = [];

    if (isset($scope['tenant_ids']) && is_array($scope['tenant_ids'])) {
        // Every company this caller may see (Global Search). An empty set is a
        // caller with no company at all: nothing, not even shared rows. Fail closed.
        $ids = array_values(array_unique(array_map('intval', $scope['tenant_ids'])));
        if (!$ids) {
            $sql .= " AND 1 = 0";
        } else {
            $clause = "($alias.tenant_scope = 'shared' OR $alias.tenant_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
            $params = array_merge($params, $ids);
            if (!empty($scope['include_default'])) $clause .= " OR $alias.tenant_scope = 'default'";
            $sql .= " AND " . $clause . ")";
        }
    } elseif (!empty($scope['tenant_id'])) {
        // 'shared' is always visible; 'default' only when this caller is in the
        // default company; otherwise the company must match exactly.
        $clause = "($alias.tenant_scope = 'shared' OR $alias.tenant_id = ?";
        $params[] = (int)$scope['tenant_id'];
        if (!empty($scope['include_default'])) $clause .= " OR $alias.tenant_scope = 'default'";
        $sql .= " AND " . $clause . ")";
    }

    // Module access: only source types whose module this caller may open. Only
    // when the scope names its modules - a scope without the key (a test, a
    // script) filters no types, as it always has.
    if (array_key_exists('allowed_modules', $scope)) {
        [$mSql, $mParams] = searchModuleTypeClause($scope['allowed_modules'], $alias);
        $sql .= $mSql;
        $params = array_merge($params, $mParams);
    }

    // Records that are not tickets (and knowledge articles): judged on their own
    // table NOW - its company, members-only projects, knowledge visibility.
    // Built in searchScopeForAnalyst(), where the reader is known.
    if (!empty($scope['record_clause']) && is_array($scope['record_clause'])) {
        $sql .= $scope['record_clause'][0];
        foreach ($scope['record_clause'][1] as $p) $params[] = $p;
    }
    // TRAP: a scope WITHOUT record_clause (built by hand - a test, a script) judges
    // no task, change, problem, contract or project at all, members-only projects
    // included. Never search for a PERSON with a hand-built scope: always
    // searchScopeForAnalyst() / searchScopeForAnalystAllCompanies(), which always
    // add the clause (noted in the PR #537 review).

    if (empty($scope['include_internal'])) {
        $sql .= " AND $alias.is_internal = 0";
    } elseif (!empty($scope['exclude_internal_notes'])) {
        // Internal NOTES out, everything else as it is. is_internal also marks an
        // internal-audience knowledge article, whose visibility is the article
        // clause's job - so this only touches a ticket's own rows (an API key
        // without ticket_notes.read).
        $sql .= " AND NOT ($alias.is_internal = 1 AND $alias.source_type IN ('"
              . implode("','", searchTicketSourceTypes()) . "'))";
    }

    // Attached documents: "not a document, OR a document you can see". Built in
    // searchScopeForAnalyst(), where the analyst is known.
    if (!empty($scope['document_clause']) && is_array($scope['document_clause'])) {
        $sql .= $scope['document_clause'][0];
        foreach ($scope['document_clause'][1] as $p) $params[] = $p;
    }

    if (!empty($scope['source_types']) && is_array($scope['source_types'])) {
        $sql .= " AND $alias.source_type IN (" . implode(',', array_fill(0, count($scope['source_types']), '?')) . ")";
        foreach ($scope['source_types'] as $t) $params[] = (string)$t;
    }
    // Kinds of row this reader may not search at all, whatever the groups asked
    // for (an MCP key below mcp.ticket_messages: no customer messages). Kept
    // apart from source_types, which the service sets per group.
    if (!empty($scope['exclude_source_types']) && is_array($scope['exclude_source_types'])) {
        $sql .= " AND $alias.source_type NOT IN (" . implode(',', array_fill(0, count($scope['exclude_source_types']), '?')) . ")";
        foreach ($scope['exclude_source_types'] as $t) $params[] = (string)$t;
    }
    // A search whose answer goes to an AI (MCP, Talk): no row of a confidential ticket - its
    // subject, messages, notes or attachments. Even a reference alone would tell the AI which
    // tickets hold the words searched for. Set by searchScopeForApiKey() under Tickets ->
    // Settings' 'block' policy (ticketAiExclusionSql(), the rule every AI feature reading
    // many tickets follows). TRAP: keep it - a search is a way to READ by asking.
    if (!empty($scope['exclude_confidential_tickets'])) {
        $sql .= " AND ($alias.ticket_id IS NULL OR NOT EXISTS (SELECT 1 FROM tickets ct WHERE ct.id = $alias.ticket_id AND ct.sensitivity = 'confidential'))";
    }

    // "Only things that belong to a ticket." Used by the search-inside-tickets
    // endpoint, which renders ticket rows and nothing else: a knowledge article
    // matches with ticket_id NULL, and was counted in the total and then silently
    // dropped from the list — "4 tickets found" above three rows.
    //
    // Deliberately NOT expressed as a source_types list. Enumerating the types that
    // happen to hang off a ticket today means a new one added later is silently
    // excluded, which hides real results instead of merely miscounting them.
    if (!empty($scope['require_ticket'])) {
        $sql .= " AND $alias.ticket_id IS NOT NULL";
    }

    if (!empty($scope['ticket_ids']) && is_array($scope['ticket_ids'])) {
        $sql .= " AND $alias.ticket_id IN (" . implode(',', array_fill(0, count($scope['ticket_ids']), '?')) . ")";
        foreach ($scope['ticket_ids'] as $t) $params[] = (int)$t;
    }

    return [$sql, $params];
}

/**
 * Search the corpus.
 *
 * Two bounded queries rather than one clever one: rank the TICKETS, then fetch
 * the matching documents for just that page of tickets. Doing it the other way
 * round — fetch documents, collapse afterwards — reintroduces a top-N
 * distortion, because the top 200 documents may collapse to a handful of
 * tickets.
 *
 * @param string $rawQuery  the search text as the user typed it - untrusted
 * @param array $scope  the scope structure built by searchScopeForAnalyst()
 * @param array $opts limit, offset, title_only, snippet_chars, group_by ('ticket' | 'record'),
 *                    skip_count (true: no COUNT query and total is null - for a caller that already counted),
 *                    order ('score' default | 'newest': the record's created date, newest first - group_by 'record' only)
 * @return array{total:?int,results:array,query:array,ok:bool,reason:?string}
 */
function searchCorpusQuery(PDO $conn, string $rawQuery, array $scope, array $opts = []): array {
    $limit   = max(1, min(100, (int)($opts['limit']  ?? 20)));
    $offset  = max(0, (int)($opts['offset'] ?? 0));
    $snipLen = max(60, min(600, (int)($opts['snippet_chars'] ?? 220)));
    $empty   = ['total' => 0, 'results' => [], 'query' => [], 'ok' => false, 'reason' => null];

    if (!searchCorpusReady($conn)) {
        return array_merge($empty, ['reason' => 'not_ready']);   // Database Verification not run
    }

    $parsed = searchParseQuery($rawQuery, searchMinTokenSize($conn), searchStopwords($conn));
    $empty['query'] = $parsed;
    if ($parsed['expr'] === '' || ($parsed['terms'] === [] && $parsed['phrases'] === [])) {
        // Nothing searchable survived. Saying so beats returning "no results",
        // which would read as "that isn't in your tickets".
        return array_merge($empty, ['reason' => 'no_usable_terms']);
    }

    $titleOnly = !empty($opts['title_only']);
    $cols = $titleOnly ? 'sd.title' : 'sd.title, sd.body';
    ['join' => $joinSql, 'where' => $where, 'args' => $args] = searchCorpusWhere($conn, $parsed, $scope, $titleOnly);

    // What one result is: a ticket (every row on it collapses to the ticket, and
    // a row on no ticket stands alone) - or, for Global Search, a record of any
    // type, where documents stay documents even when attached to a ticket.
    $byRecord = ($opts['group_by'] ?? 'ticket') === 'record';
    $grpExpr  = $byRecord ? searchRecordKeySql('sd') : 'COALESCE(sd.ticket_id, -sd.id)';

    // --- 1. how many match, and which page of them ---------------------------
    $total = null;
    if (empty($opts['skip_count'])) {
        $countSql = "SELECT COUNT(DISTINCT $grpExpr)
                       FROM search_documents sd $joinSql WHERE $where";
        $st = $conn->prepare($countSql);
        $st->execute($args);
        $total = (int)$st->fetchColumn();
    }
    if ($total === 0) return array_merge($empty, ['ok' => true, 'query' => $parsed]);

    // 'newest' orders by the RECORD's created date, read the way a results row
    // shows it (searchRecordCreatedSql), not by the date of the row that matched:
    // a ticket found by last week's note was still raised when it was raised.
    $newest  = $byRecord && ($opts['order'] ?? 'score') === 'newest';
    $orderBy = $newest ? 'created DESC, score DESC, grp DESC' : 'score DESC, grp DESC';
    $rankSql = "SELECT $grpExpr AS grp,
                       MAX(MATCH($cols) AGAINST (? IN BOOLEAN MODE)) AS score"
             . ($newest ? ', MAX(' . searchRecordCreatedSql('sd') . ') AS created' : '') . "
                  FROM search_documents sd $joinSql
                 WHERE $where
                 GROUP BY grp
                 ORDER BY $orderBy
                 LIMIT $limit OFFSET $offset";
    $st = $conn->prepare($rankSql);
    $st->execute(array_merge([$parsed['expr']], $args));
    $groups = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$groups) return array_merge($empty, ['ok' => true, 'query' => $parsed, 'total' => $total]);

    // --- 2. the matching rows for just that page -----------------------------
    $grpIds = array_map(fn($g) => $byRecord ? (string)$g['grp'] : (int)$g['grp'], $groups);
    $in     = implode(',', array_fill(0, count($grpIds), '?'));
    $hitSql = "SELECT sd.id, sd.source_type, sd.source_id, sd.ticket_id, sd.title, sd.body,
                      sd.is_internal, sd.source_datetime,
                      $grpExpr AS grp,
                      MATCH($cols) AGAINST (? IN BOOLEAN MODE) AS score
                 FROM search_documents sd $joinSql
                WHERE $where AND $grpExpr IN ($in)
                ORDER BY score DESC";
    $st = $conn->prepare($hitSql);
    $st->execute(array_merge([$parsed['expr']], $args, $grpIds));

    $byGroup = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $g = $byRecord ? (string)$r['grp'] : (int)$r['grp'];
        $byGroup[$g][] = [
            'source_type'     => $r['source_type'],
            'source_id'       => (int)$r['source_id'],
            'title'           => (string)$r['title'],
            'snippet'         => searchSnippet((string)$r['body'], $parsed, $snipLen),
            'is_internal'     => (bool)$r['is_internal'],
            'source_datetime' => $r['source_datetime'],
            'score'           => (float)$r['score'],
        ];
    }

    $results = [];
    foreach ($groups as $g) {
        $id   = $byRecord ? (string)$g['grp'] : (int)$g['grp'];
        $hits = $byGroup[$id] ?? [];
        if ($byRecord) {
            [$rType, $rId] = explode(':', $id, 2);
            $results[] = [
                'record_type' => $rType,
                'record_id'   => (int)$rId,
                'ticket_id'   => $rType === SEARCH_SOURCE_TICKET ? (int)$rId : null,
                'score'       => (float)$g['score'],
                'matched'     => array_values(array_unique(array_column($hits, 'source_type'))),
                'hits'        => $hits,
            ];
            continue;
        }
        $results[] = [
            'ticket_id' => $id > 0 ? $id : null,
            'score'     => (float)$g['score'],
            'matched'   => array_values(array_unique(array_column($hits, 'source_type'))),
            'hits'      => $hits,
        ];
    }

    return ['total' => $total, 'results' => $results, 'query' => $parsed, 'ok' => true, 'reason' => null];
}

/**
 * The WHERE every corpus query shares: the MATCH, the scope, and the rules
 * judged on the live tickets table (deleted, closed, company, department,
 * created date). searchCorpusQuery() and searchCorpusModuleCounts() both use it,
 * so a count can never be taken over a different set from its list.
 *
 * @param array $parsed  searchParseQuery()'s result (its expr is the first arg)
 * @param array $scope  the scope structure
 * @param bool $titleOnly  match the title index only
 * @return array{join:string, where:string, args:array}
 */
function searchCorpusWhere(PDO $conn, array $parsed, array $scope, bool $titleOnly = false): array {
    // MATCH must name exactly the columns of a FULLTEXT index — hence two indexes.
    $cols = $titleOnly ? 'sd.title' : 'sd.title, sd.body';
    [$scopeSql, $scopeParams] = searchScopeToSql($scope, 'sd');

    // Deleted tickets stay out. The join is also what keeps ticket-level truth in
    // the tickets table rather than duplicated into the corpus.
    $joinSql = " LEFT JOIN tickets t ON t.id = sd.ticket_id";
    $delSql  = empty($scope['include_deleted']) ? " AND (sd.ticket_id IS NULL OR t.deleted_datetime IS NULL)" : '';
    // Closed tickets out (#149), on the same join and for the same reason: here,
    // inside the WHERE, the total and the page are counted from one filtered set.
    // Dropping them afterwards would print "12 found" above nine rows.
    // Documents with no ticket are untouched - "closed" is not a thing they can be.
    if (!empty($scope['exclude_closed'])) {
        $delSql .= " AND (sd.ticket_id IS NULL OR NOT EXISTS (SELECT 1 FROM ticket_statuses vf_ts"
                 . " WHERE vf_ts.id = t.status_id AND vf_ts.is_closed = 1))";
    }

    // 🔴 A ticket's row is judged by the ticket's company NOW, not the copy taken
    // when it was indexed. Moving a ticket to another company, and routing it out
    // of triage, write only tickets.tenant_id and re-index nothing, so the old
    // company kept finding it - with snippets of its messages and internal notes -
    // until the next reply happened to re-index it. Every move path (the move
    // button, PATCH, the bulk triage sweeps) is covered here, in the one query they
    // all go through. Reported privately, October 2026.
    $liveParams = [];
    [$cSql, $cParams] = searchScopeCompanySql($scope, 't.tenant_id');
    if ($cSql !== '') {
        $delSql .= " AND (sd.ticket_id IS NULL OR (1 = 1" . $cSql . "))";
        $liveParams = array_merge($liveParams, $cParams);
    }
    // The department rule, judged on the ticket NOW, like the company above.
    if (!empty($scope['department_analyst'])) {
        require_once __DIR__ . '/../ticket_department_scope.php';
        [$dSql, $dParams] = ticketDepartmentScopeSql($conn, (int)$scope['department_analyst'], 't');
        if ($dSql !== '') {
            $delSql .= " AND (sd.ticket_id IS NULL OR (1 = 1" . $dSql . "))";
            $liveParams = array_merge($liveParams, $dParams);
        }
    }

    // The created date of the PARENT record (Global Search's after:/before:):
    // for a ticket's messages, notes and attachments that is the ticket's, so one
    // ticket is never split across a date range. Records, articles and documents
    // apply theirs inside record_clause (searchRecordVisibilityClause()).
    [$dtSql, $dtParams] = searchScopeDateSql($scope, 't.created_datetime');
    if ($dtSql !== '') {
        $delSql .= " AND (sd.source_type NOT IN ('" . implode("','", searchTicketSourceTypes()) . "') OR (1 = 1" . $dtSql . "))";
        $liveParams = array_merge($liveParams, $dtParams);
    }

    $where = "MATCH($cols) AGAINST (? IN BOOLEAN MODE)" . $scopeSql . $delSql;
    $args  = array_merge([$parsed['expr']], $scopeParams, $liveParams);
    return ['join' => $joinSql, 'where' => $where, 'args' => $args];
}

/** The source types that belong to a ticket: its subject, messages, notes and attachment text. */
function searchTicketSourceTypes(): array {
    return [SEARCH_SOURCE_TICKET, SEARCH_SOURCE_EMAIL, SEARCH_SOURCE_NOTE, SEARCH_SOURCE_ATTACHMENT];
}

/**
 * The results-page groups and the source types in each. Documents are their own
 * group: they belong to no single module, so they are not counted under the
 * record they hang off.
 *
 * @return array<string,string[]>  group => source types, in display order
 */
function searchGroups(): array {
    $groups = ['tickets' => searchTicketSourceTypes()];
    foreach (searchRecordTypes() as $type => $def) $groups[$def['group']][] = $type;
    $groups['knowledge'] = [SEARCH_SOURCE_KB_ARTICLE];
    $groups['documents'] = ['document'];   // SEARCH_SOURCE_DOCUMENT
    return $groups;
}

/** @return string[] the source types of one group; [] for an unknown group */
function searchSourceTypesForGroup(string $group): array {
    return searchGroups()[$group] ?? [];
}

/** @return ?string the group a source type belongs to, or null */
function searchGroupForSourceType(string $type): ?string {
    foreach (searchGroups() as $g => $types) if (in_array($type, $types, true)) return $g;
    return null;
}

/**
 * SQL naming the record a corpus row belongs to, e.g. 'ticket:42', 'task:7',
 * 'document:3'. A ticket's own rows collapse to the ticket; a document stays a
 * document even when it is attached to one.
 *
 * @param string $alias  the alias the calling query gives search_documents
 */
function searchRecordKeySql(string $alias = 'sd'): string {
    $t = "'" . implode("','", searchTicketSourceTypes()) . "'";
    return "(CASE WHEN $alias.source_type IN ($t) AND $alias.ticket_id IS NOT NULL"
         . " THEN CONCAT('ticket:', $alias.ticket_id)"
         . " ELSE CONCAT($alias.source_type, ':', $alias.source_id) END)";
}

/**
 * A search_documents row's RECORD created date, for ordering newest first.
 *
 * TRAP: not sd.source_datetime alone. A ticket's email and note rows carry their
 * own dates and a knowledge article's row carries its MODIFIED date, so sorting
 * by those would put an old ticket with a new note above a ticket raised today,
 * under a row that says "Created" months ago. Tickets and articles are read from
 * their own tables (primary-key lookups); task, change, problem, contract,
 * project and document rows already carry their created date.
 *
 * @param string $alias  the search_documents alias (trusted)
 */
function searchRecordCreatedSql(string $alias = 'sd'): string {
    $t = "'" . implode("','", searchTicketSourceTypes()) . "'";
    return "(CASE WHEN $alias.source_type IN ($t) AND $alias.ticket_id IS NOT NULL"
         . " THEN (SELECT tk.created_datetime FROM tickets tk WHERE tk.id = $alias.ticket_id)"
         . " WHEN $alias.source_type = '" . SEARCH_SOURCE_KB_ARTICLE . "'"
         . " THEN (SELECT ka.created_datetime FROM knowledge_articles ka WHERE ka.id = $alias.source_id)"
         . " ELSE $alias.source_datetime END)";
}

/**
 * The created-date range of a scope for one column: created_from_utc
 * (inclusive) and created_to_utc (exclusive), both 'Y-m-d H:i:s' UTC.
 *
 * @param array $scope  a search scope
 * @param string $col  the qualified column (trusted)
 * @return array{0:string,1:array}
 */
function searchScopeDateSql(array $scope, string $col): array {
    $sql = ''; $params = [];
    if (!empty($scope['created_from_utc'])) { $sql .= " AND $col >= ?"; $params[] = (string)$scope['created_from_utc']; }
    if (!empty($scope['created_to_utc']))   { $sql .= " AND $col < ?";  $params[] = (string)$scope['created_to_utc']; }
    return [$sql, $params];
}

/**
 * How many RECORDS match in each results-page group, and the best score in
 * each, in one query over the same WHERE as searchCorpusQuery(). Groups are
 * sorted strongest first.
 *
 * @param string $rawQuery  the search text - untrusted
 * @param array $scope  the scope structure
 * @return array{ok:bool, reason:?string, query:array, groups:array<string, array{total:int, best:float}>}
 */
function searchCorpusModuleCounts(PDO $conn, string $rawQuery, array $scope): array {
    $out = ['ok' => false, 'reason' => null, 'query' => [], 'groups' => []];
    if (!searchCorpusReady($conn)) return array_merge($out, ['reason' => 'not_ready']);
    // Parsed exactly as searchCorpusQuery() parses it (stopwords included), or a
    // count and the list under it would be taken over different queries.
    $parsed = searchParseQuery($rawQuery, searchMinTokenSize($conn), searchStopwords($conn));
    $out['query'] = $parsed;
    if ($parsed['expr'] === '' || ($parsed['terms'] === [] && $parsed['phrases'] === [])) {
        return array_merge($out, ['reason' => 'no_usable_terms']);
    }

    $case = 'CASE';
    $caseArgs = [];
    foreach (searchGroups() as $g => $types) {
        $case .= " WHEN sd.source_type IN (" . implode(',', array_fill(0, count($types), '?')) . ") THEN ?";
        $caseArgs = array_merge($caseArgs, $types, [$g]);
    }
    $case .= ' END';

    ['join' => $joinSql, 'where' => $where, 'args' => $args] = searchCorpusWhere($conn, $parsed, $scope);
    $sql = "SELECT $case AS grp, COUNT(DISTINCT " . searchRecordKeySql('sd') . ") AS total,
                   MAX(MATCH(sd.title, sd.body) AGAINST (? IN BOOLEAN MODE)) AS best
              FROM search_documents sd $joinSql
             WHERE $where
             GROUP BY grp
             HAVING grp IS NOT NULL
             ORDER BY best DESC";
    $st = $conn->prepare($sql);
    $st->execute(array_merge($caseArgs, [$parsed['expr']], $args));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['groups'][(string)$r['grp']] = ['total' => (int)$r['total'], 'best' => (float)$r['best']];
    }
    $out['ok'] = true;
    return $out;
}

/**
 * A readable fragment of the body around the first matching term.
 *
 * MySQL has no highlighting function, so this is done here. Returns PLAIN TEXT —
 * the caller escapes it. Never build HTML in this file; a snippet is user
 * content and the one place it must not be trusted is on its way to a page.
 *
 * @param string $body  the matched document's plain-text body
 * @param array $parsed  the parsed query from searchParseQuery(); its phrases and terms locate the excerpt
 * @param int $len  the most characters to return, before any ellipses
 */
function searchSnippet(string $body, array $parsed, int $len = 220): string {
    $body = trim(preg_replace('~\s+~u', ' ', $body));
    if ($body === '') return '';
    if (mb_strlen($body, 'UTF-8') <= $len) return $body;

    $needles = array_merge($parsed['phrases'] ?? [], $parsed['terms'] ?? []);
    $at = 0;
    foreach ($needles as $n) {
        $pos = mb_stripos($body, $n, 0, 'UTF-8');
        if ($pos !== false) { $at = max(0, $pos - (int)($len / 4)); break; }
    }
    $out = mb_substr($body, $at, $len, 'UTF-8');
    if ($at > 0) $out = '…' . ltrim($out);
    if ($at + $len < mb_strlen($body, 'UTF-8')) $out = rtrim($out) . '…';
    return $out;
}

/**
 * Rank Knowledge articles for Knowledge's own search box (GH #477).
 *
 * Knowledge's list used to search with `title LIKE ? OR body LIKE ?` on the whole
 * input as one string, ordered by date: two words matched only side by side and in
 * that order, a title hit sat below a passing mention, and a word that only
 * appeared inside the article's HTML matched too. The articles are already in the
 * corpus as text (searchIndexArticle()), so the ranking comes from here, the one
 * place a search query is written.
 *
 * Returned as a JOIN for the caller's own query rather than a list of ids, so
 * Knowledge's visibility clause (knowledgeVisibilitySql()) stays INSIDE the same
 * query - rule 1 above: never filter a ranked list afterwards.
 *
 *   [$join, $params, $parsed] = searchKnowledgeRankJoin($conn, $raw, 'a');
 *   ... FROM knowledge_articles a $join WHERE ... ORDER BY kr.title_score DESC, kr.score DESC
 *
 * The join exposes kr.title_score (the words in the title), kr.score (title and
 * body) and kr.kb_text (the indexed text, for searchSnippet()). Returns null when
 * the corpus is not ready or nothing searchable is left of the input - the caller
 * then falls back to its old LIKE search, so a search never goes blank.
 *
 * @param string $alias  the caller's alias for knowledge_articles
 * @return array{0:string,1:array,2:array}|null  join SQL, its params, searchParseQuery()'s result
 */
function searchKnowledgeRankJoin(PDO $conn, string $rawQuery, string $alias = 'a'): ?array {
    if (!searchCorpusReady($conn)) return null;
    $parsed = searchParseQuery($rawQuery, searchMinTokenSize($conn), searchStopwords($conn));
    if ($parsed['expr'] === '' || ($parsed['terms'] === [] && $parsed['phrases'] === [])) return null;
    $alias = preg_replace('/[^a-z_]/i', '', $alias) ?: 'a';
    $join = " JOIN (SELECT sd.source_id AS kb_id,
                           MATCH(sd.title) AGAINST (? IN BOOLEAN MODE) AS title_score,
                           MATCH(sd.title, sd.body) AGAINST (? IN BOOLEAN MODE) AS score,
                           sd.body AS kb_text
                      FROM search_documents sd
                     WHERE sd.source_type = ?
                       AND MATCH(sd.title, sd.body) AGAINST (? IN BOOLEAN MODE)) kr ON kr.kb_id = $alias.id";
    return [$join, [$parsed['expr'], $parsed['expr'], SEARCH_SOURCE_KB_ARTICLE, $parsed['expr']], $parsed];
}
