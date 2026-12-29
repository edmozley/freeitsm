<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Finding series and narrowing a report in Tasks -> Evidence (GH #642).
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<that install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/task-evidence-filters.php
 *       [keep]     leave the ZZ-EVF series in place (for screenshots); [cleanup] only remove them
 *
 * Three ZZ-EVF series - weekly and assigned to one analyst, monthly and assigned to another,
 * monthly, stopped and unassigned. Proves: each series carries how often it repeats and who has
 * its newest occurrence; the list page offers only the choices it contains and tags each row for
 * the filters; the report narrows its occurrences by outcome and by assignee (and "unassigned"),
 * ignores a choice the period does not contain, says how many of how many it shows - and the
 * print-out and the CSV links never carry the filters (evidence must stay whole).
 *
 * Control: on the 7.13.0 files 12 of the 18 fail (no freq/assignee on a series, no filters on the
 * pages; the unfiltered report and the CSV links were already right).
 *
 * @wiki Tasks-Evidence-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/service_context.php';
require_once 'includes/task_evidence.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300)) . "\n";
    $cond ? $pass++ : $fail++;
}
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
$mode = $argv[1] ?? '';

$cleanup = function () use ($conn): int {
    $rids = $conn->query("SELECT DISTINCT recurrence_id FROM tasks WHERE title LIKE 'ZZ-EVF %' AND recurrence_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $rids = array_merge($rids, $conn->query("SELECT recurrence_id FROM task_recurrence_versions WHERE title LIKE 'ZZ-EVF %'")->fetchAll(PDO::FETCH_COLUMN));
    $rids = array_values(array_unique(array_map('intval', $rids)));
    $tids = $conn->query("SELECT id FROM tasks WHERE title LIKE 'ZZ-EVF %'")->fetchAll(PDO::FETCH_COLUMN);
    if ($tids) {
        $in = implode(',', array_map('intval', $tids));
        $conn->exec("DELETE FROM task_audit WHERE task_id IN ($in)");
        $conn->exec("DELETE FROM task_events WHERE task_id IN ($in)");
        $conn->exec("UPDATE tasks SET previous_occurrence_id = NULL WHERE id IN ($in)");
        $conn->exec("DELETE FROM tasks WHERE id IN ($in)");
    }
    if ($rids) {
        $in = implode(',', $rids);
        $conn->exec("DELETE FROM task_events WHERE recurrence_id IN ($in)");
        $conn->exec("DELETE FROM task_recurrence_versions WHERE recurrence_id IN ($in)");
        $conn->exec("DELETE FROM task_recurrences WHERE id IN ($in)");
    }
    return (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE 'ZZ-EVF %'")->fetchColumn();
};
if ($mode === 'cleanup') { echo 'left: ', $cleanup(), "\n"; exit; }
$cleanup();   // a previous kept run

$analysts = $conn->query("SELECT id, full_name FROM analysts WHERE is_active = 1 AND full_name IS NOT NULL AND full_name <> '' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_KEY_PAIR);
[$aId, $bId] = array_keys($analysts) + [0, 0];
$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_active=1 AND is_closed=0 ORDER BY is_default DESC, display_order, id LIMIT 1")->fetchColumn();
$closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_active=1 AND is_closed=1 ORDER BY display_order, id LIMIT 1")->fetchColumn();

/** A series, its version row (so the title survives), and occurrences: [scheduled, completed or null, assignee]. */
$series = function (string $title, string $freq, bool $active, array $occ) use ($conn, $open, $closed, $admin): int {
    $conn->prepare("INSERT INTO task_recurrences (mode, freq, interval_n, month_mode, day_of_month, weekdays, ends_mode, occurrences_created, is_active, created_by_id, created_datetime, updated_datetime)
                    VALUES ('schedule', ?, 1, ?, ?, ?, 'never', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([$freq, $freq === 'monthly' ? 'dom' : null, $freq === 'monthly' ? 1 : null, $freq === 'weekly' ? '1' : null, count($occ), $active ? 1 : 0, $admin]);
    $rid = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO task_recurrence_versions (recurrence_id, version_no, change_kind, title, rule_json, created_datetime) VALUES (?, 1, ?, ?, ?, UTC_TIMESTAMP())")
         ->execute([$rid, $active ? 'created' : 'stopped', $title, json_encode(['mode' => 'schedule', 'freq' => $freq])]);
    foreach ($occ as [$day, $done, $who]) {
        $conn->prepare("INSERT INTO tasks (title, status_id, due_date, scheduled_date, recurrence_id, created_via, assigned_analyst_id, completed_datetime, created_by_id, created_datetime, updated_datetime)
                        VALUES (?, ?, ?, ?, ?, 'repeat_schedule', ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$title, $done ? $closed : $open, $day, $day, $rid, $who ?: null, $done, $admin, $day . ' 06:00:00']);
    }
    return $rid;
};
$d = fn(int $daysAgo) => date('Y-m-d', strtotime("-$daysAgo days"));

try {
    echo "\nTasks -> Evidence filters (GH #642)\n" . str_repeat('=', 60) . "\n";
    ok('CONTROL: two analysts to assign', $aId > 0 && $bId > 0);
    $weekly = $series('ZZ-EVF Backup check', 'weekly', true, [
        [$d(21), $d(21) . ' 09:00:00', $aId],          // on time
        [$d(14), $d(10) . ' 09:00:00', $aId],          // late
        [$d(7),  $d(7) . ' 09:00:00', $bId],           // on time, someone else
        [$d(2),  null, null],                          // overdue, unassigned
    ]);
    $monthly = $series('ZZ-EVF Patch review', 'monthly', true, [[$d(40), $d(40) . ' 10:00:00', $bId]]);
    $stopped = $series('ZZ-EVF Fire alarm test', 'monthly', false, [[$d(60), $d(59) . ' 10:00:00', null]]);

    echo "\nThe series\n";
    $h = TaskEvidence::seriesHeader($conn, $weekly);
    ok('a series says how often it repeats', ($h['freq'] ?? null) === 'weekly', $h['freq'] ?? null);
    ok('and who has its newest occurrence (none here)', array_key_exists('assignee_id', $h) && $h['assignee_id'] === null, $h);
    $m = TaskEvidence::seriesHeader($conn, $monthly);
    ok('...or the analyst who has it', ($m['assignee_id'] ?? 0) === $bId && ($m['assignee_name'] ?? '') === $analysts[$bId], $m);

    $sid = 'zzevf' . bin2hex(random_bytes(6));
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $get = function (string $path) use ($url, $sid): string {
        $ch = curl_init("$url/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        return (string)curl_exec($ch);
    };

    echo "\nThe list page\n";
    $list = $get('tasks/evidence/');
    ok('it has the search box and the three filters', strpos($list, 'id="evQ"') !== false && strpos($list, 'id="evState"') !== false && strpos($list, 'id="evFreq"') !== false && strpos($list, 'id="evWho"') !== false);
    ok('each row is tagged for them', (bool)preg_match('/class="ev-series" data-text="zz-evf backup check[^"]*" data-state="active" data-freq="weekly" data-who="0"/', $list));
    ok('the stopped one is tagged stopped, monthly', (bool)preg_match('/data-text="zz-evf fire alarm test[^"]*" data-state="stopped" data-freq="monthly"/', $list));
    ok('"Repeats" offers what the list contains', strpos($list, '<option value="weekly">') !== false && strpos($list, '<option value="monthly">') !== false);
    ok('"Assigned to" offers the analyst with a newest occurrence', strpos($list, '<option value="' . $bId . '">') !== false);

    echo "\nThe report\n";
    $rep = fn(string $extra = '') => $get("tasks/evidence/report.php?series=$weekly&from=" . $d(30) . '&to=' . $d(0) . $extra);
    $rows = fn(string $html) => preg_match_all('/<tr class="ev-row-([a-z_]+)">/', $html, $mm) ? $mm[1] : [];
    $all = $rows($rep());
    $n = count($all);   // the four made, plus any expected occurrence not created yet (the schedule runs to today)
    ok('unfiltered: every occurrence, made or expected', $n >= 4 && count(array_filter($all, fn($o) => $o !== 'not_created_yet')) === 4, $all);
    $late = $rep('&outcome=late');
    ok('Outcome = Late shows only the late one', $rows($late) === ['late'], $rows($late));
    ok('...and says 1 of 4, and that the summary and exports stay whole', strpos($late, 'Showing 1 of ' . $n . ' occurrences') !== false);
    ok('Assigned to an analyst shows theirs', count($rows($rep('&who=' . $aId))) === 2, $rows($rep('&who=' . $aId)));
    ok('Unassigned shows the one with nobody', $rows($rep('&who=0')) === ['overdue'], $rows($rep('&who=0')));
    ok('a choice the period does not contain is ignored', count($rows($rep('&outcome=missing&who=999999'))) === $n);
    $print = $rep('&outcome=late&print=1');
    ok('the print-out ignores the filters (evidence stays whole)', count($rows($print)) === $n, $rows($print));
    ok('the CSV links never carry them', (bool)preg_match_all('/evidence_export\.php\?([^"]+)"/', $late, $cm) && !array_filter($cm[1], fn($q) => strpos($q, 'outcome') !== false || strpos($q, 'who') !== false));
    @unlink("$sessDir/sess_$sid");
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($mode !== 'keep') ok('nothing left behind', $cleanup() === 0);
    else echo "  (kept: series $weekly, $monthly, $stopped)\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
