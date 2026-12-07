<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search: the rebuild indexes the new record types in resumable stages,
 * prunes rows whose record is gone, and records the index version; the System
 * switch is administrators only.
 *
 * The HTTP checks need FREEITSM_TEST_URL (this install's address as seen from
 * where the test runs, e.g. http://localhost inside the app container).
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
foreach ([GLOBAL_SEARCH_SETTING, SEARCH_INDEX_VERSION_SETTING] as $k) {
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

    echo "Switch over HTTP\n";
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base === '') {
        echo "  skip (set FREEITSM_TEST_URL)\n";
    } else {
        $admin = (int)$conn->query("SELECT MIN(id) FROM analysts WHERE is_admin = 1 AND is_active = 1")->fetchColumn();
        $post = function (int $analystId, array $body) use ($base): array {
            $sid = 'zzgs' . bin2hex(random_bytes(8)); $token = bin2hex(random_bytes(16));
            $dir = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\');
            file_put_contents("$dir/sess_$sid", 'analyst_id|i:' . $analystId . ';csrf_token|s:32:"' . $token . '";');
            $ch = curl_init("$base/api/system/global_search_settings.php");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Cookie: PHPSESSID=$sid", "X-CSRF-Token: $token"]]);
            $out = (string)curl_exec($ch); @unlink("$dir/sess_$sid");
            return json_decode($out, true) ?: ['raw' => substr($out, 0, 200)];
        };
        $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
        $r = $post($f['analyst']['full'], ['action' => 'save', 'enabled' => true]);
        check('settings_save_requires_admin: a non-admin is refused', !empty($r['success']), false);
        check('...and nothing changed', globalSearchEnabled($conn), false);
        $r = $post($admin, ['action' => 'save', 'enabled' => true]);
        check('POSITIVE CONTROL: an admin switches it on', [!empty($r['success']), globalSearchEnabled($conn)], [true, true]);
        $r = $post($admin, ['action' => 'get']);
        check('get reports the switch and the index', [$r['enabled'] ?? null, $r['index_current'] ?? null], [true, true]);
        $post($admin, ['action' => 'save', 'enabled' => false]);
        check('...and off again', globalSearchEnabled($conn), false);
    }
} finally {
    if ($f) gsFixturesDrop($conn, $f);
    foreach ($snap as $k => $v) {
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        if ($v !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
