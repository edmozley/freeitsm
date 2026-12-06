<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search: records of any type ranked as records, counted per module,
 * filtered by the parent record's created date.
 *
 * The counts and the drilled-in lists must come from the same filtered set, so
 * every group's count is checked against the total of its own list while
 * records the reader may not see (a members-only project, an archived article)
 * are present in the index.
 *
 *   php tests/global-search-query.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

$W = 'zzgsorbit';
$f = [];
$ticketId = 0;
try {
    $f = gsFixtures($conn, $W);
    $full = $f['analyst']['full'];

    // A Default-company ticket created 10 Jan, with the word in its subject and
    // in three messages dated 1 March.
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, NULL, '2026-01-10 10:00:00')")
         ->execute(['ZZGS-' . bin2hex(random_bytes(3)), "ZZgs $W ticket"]);
    $ticketId = (int)$conn->lastInsertId();
    searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_TICKET, 'source_id' => $ticketId, 'ticket_id' => $ticketId,
        'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => "ZZgs $W ticket", 'body' => '', 'source_datetime' => '2026-01-10 10:00:00']);
    for ($i = 1; $i <= 3; $i++) {
        searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_EMAIL, 'source_id' => 2000000000 + $ticketId * 10 + $i, 'ticket_id' => $ticketId,
            'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'title' => 'Re: ZZgs', 'body' => "message $i about $W", 'source_datetime' => '2026-03-01 09:00:00']);
    }

    $scope = gsAllCompaniesScope($conn, $full);

    echo "Ticket grouping (existing callers)\n";
    $r = searchCorpusQuery($conn, $W, $scope, ['limit' => 100]);
    check('ticket_grouping_unchanged: result keys', array_keys($r['results'][0] ?? []), ['ticket_id', 'score', 'matched', 'hits']);

    echo "Record grouping\n";
    $r = searchCorpusQuery($conn, $W, $scope, ['limit' => 100, 'group_by' => 'record']);
    $tick = array_values(array_filter($r['results'], fn($x) => $x['record_type'] === 'ticket' && $x['record_id'] === $ticketId));
    check('record_grouping_collapses_ticket_hits: once', count($tick), 1);
    check('...with all 4 hits', count($tick[0]['hits'] ?? []), 4);
    check('a task is its own record', count(array_filter($r['results'], fn($x) => $x['record_type'] === 'task' && $x['record_id'] === $f['task']['A'])), 1);

    echo "Counts per group\n";
    $c = searchCorpusModuleCounts($conn, $W, $scope);
    $totals = array_map(fn($g) => $g['total'], $c['groups']);
    ksort($totals);
    // full: every company and Default; not the members-only project; not the
    // archived article, nor the one on an access list without full; the live
    // documents on company A's and company B's tasks, found through their parents
    // in every company - not the one in the bin.
    check('counts_per_group', $totals, ['changes' => 2, 'contracts' => 2, 'documents' => 2, 'knowledge' => 3, 'problems' => 2, 'projects' => 2, 'tasks' => 3, 'tickets' => 1]);
    $best = array_map(fn($g) => $g['best'], array_values($c['groups']));
    $sorted = $best; rsort($sorted);
    check('group_order_by_best_score', $best, $sorted);

    foreach ($c['groups'] as $g => $info) {
        $list = searchCorpusQuery($conn, $W, array_merge($scope, ['source_types' => searchSourceTypesForGroup($g)]), ['group_by' => 'record']);
        check("counts_equal_drilldown_totals: $g", $list['total'], $info['total']);
    }
    $cA = searchCorpusModuleCounts($conn, $W, gsAllCompaniesScope($conn, $f['analyst']['onlyA']));
    check('onlyA sees the live document (active company A)', $cA['groups']['documents']['total'] ?? 0, 1);
    $listA = searchCorpusQuery($conn, $W, array_merge(gsAllCompaniesScope($conn, $f['analyst']['onlyA']), ['source_types' => searchSourceTypesForGroup('documents')]), ['group_by' => 'record']);
    check('...and its documents list agrees', $listA['total'], 1);

    echo "Created date = the parent record's\n";
    $after = searchCorpusModuleCounts($conn, $W, gsAllCompaniesScope($conn, $full, ['created_from_utc' => '2026-02-01 00:00:00']));
    check('date_is_parent_created_date: after Feb, the ticket is gone (its March emails too)', isset($after['groups']['tickets']), false);
    check('...the tasks made today remain', $after['groups']['tasks']['total'] ?? 0, 3);
    $beforeScope = gsAllCompaniesScope($conn, $full, ['created_to_utc' => '2026-01-11 00:00:00']);
    $before = searchCorpusModuleCounts($conn, $W, $beforeScope);
    check('before 11 Jan: only the ticket', array_keys($before['groups']), ['tickets']);
    $rb = searchCorpusQuery($conn, $W, $beforeScope, ['group_by' => 'record']);
    check('...with all 4 hits', count($rb['results'][0]['hits'] ?? []), 4);

    echo "Reasons\n";
    check('no usable terms is explained', searchCorpusModuleCounts($conn, 'to', $scope)['reason'], 'no_usable_terms');
} finally {
    if ($ticketId) {
        $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$ticketId]);
        $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$ticketId]);
    }
    if ($f) gsFixturesDrop($conn, $f);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
