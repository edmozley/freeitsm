<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search: the rebuild indexes the new record types in resumable stages,
 * prunes rows whose record is gone, and records the index version.
 *
 *   php tests/global-search-rebuild.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/backfill.php';
require_once __DIR__ . '/../includes/search/global.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
$rowCount = function (string $type, int $id) use ($conn): int {
    $st = $conn->prepare("SELECT COUNT(*) FROM search_documents WHERE source_type = ? AND source_id = ?");
    $st->execute([$type, $id]);
    return (int)$st->fetchColumn();
};

$snap = [];
foreach ([SEARCH_INDEX_VERSION_SETTING] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $snap[$k] = $st->fetchColumn();
}
$f = [];
try {
    $before = (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM tasks")->fetchColumn();
    $f = gsFixtures($conn, 'zzgsrebuild');

    echo "Backfill\n";
    $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id IN (?, ?)")->execute([$f['task']['A'], $f['task']['B']]);
    $res = searchBackfillRecords($conn, 'task', $before, 1000);
    check('backfill_records_indexes_existing: A', $rowCount('task', $f['task']['A']), 1);
    check('...B', $rowCount('task', $f['task']['B']), 1);
    check('...nothing left after the slice', $res['remaining'], 0);
    check('...last_id is the newest task', $res['last_id'], (int)$conn->query("SELECT MAX(id) FROM tasks")->fetchColumn());
    $one = searchBackfillRecords($conn, 'task', $before, 1);
    check('a 1-row slice reports what is left', [$one['indexed'], $one['remaining'] > 0], [1, true]);

    echo "Prune\n";
    $conn->prepare("DELETE FROM problems WHERE id = ?")->execute([$f['problem']['A']]);
    check('setup: the problem row is still indexed', $rowCount('problem', $f['problem']['A']), 1);
    searchBackfillPrune($conn);
    check('prune_removes_orphans', $rowCount('problem', $f['problem']['A']), 0);
    check('...and keeps a live one', $rowCount('problem', $f['problem']['B']), 1);

    echo "Rebuild in stages\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . SEARCH_INDEX_VERSION_SETTING . "'");
    check('setup: the index is not current', searchIndexCurrent($conn), false);
    $stage = 'tickets'; $since = 0; $seen = []; $guard = 0;
    do {
        $r = searchRebuildSlice($conn, $stage, $since);
        if (!in_array($stage, $seen, true)) $seen[] = $stage;
        $stage = $r['stage']; $since = $r['since_id'];
    } while (!$r['done'] && ++$guard < 10000);
    check('rebuild_stages_walk_to_final', $seen, ['tickets', 'task', 'change', 'problem', 'contract', 'project', 'final']);
    check('...the index is current', searchIndexCurrent($conn), true);
    check('...records were indexed', $rowCount('change', $f['change']['B']), 1);

    echo "One-call backfill (scripts/search_backfill.php)\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . SEARCH_INDEX_VERSION_SETTING . "'");
    searchBackfillRun($conn, ['limit' => 1]);
    check('a sample run leaves the index not current', searchIndexCurrent($conn), false);
    searchBackfillRun($conn, ['records' => false]);
    check('...nor does a run without the record types', searchIndexCurrent($conn), false);
    searchBackfillRun($conn);
    check('full_backfill_run_marks_index_current', searchIndexCurrent($conn), true);

    $legacy = searchRebuildSlice($conn, 'tickets', 0);
    check('old_client_since_ticket_id_still_works', array_key_exists('last_ticket_id', $legacy) && array_key_exists('tickets_remaining', $legacy), true);

} finally {
    if ($f) gsFixturesDrop($conn, $f);
    foreach ($snap as $k => $v) {
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        if ($v !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
