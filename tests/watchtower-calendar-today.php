<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Watchtower's Calendar card counts what the Calendar page shows for today. An all-day event
 * with no end date is ONE day (as the Calendar page draws it); it used to be read as
 * "still going", so a one-off all-day event was counted as today on every later day - on the
 * Watchtower page and in the browser extension.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/watchtower-calendar-today.php
 *
 * ZZ calendar events, removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/watchtower_queries.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZWC' . strtoupper(bin2hex(random_bytes(2)));
$made = [];
$event = function (string $title, string $start, ?string $end, int $allDay) use ($conn, $tag, &$made): void {
    $conn->prepare('INSERT INTO calendar_events (title, start_datetime, end_datetime, all_day) VALUES (?, ?, ?, ?)')->execute(["$tag $title", $start, $end, $allDay]);
    $made[] = (int)$conn->lastInsertId();
};
$day = fn(int $offset) => date('Y-m-d', strtotime("$offset days"));
try {
    $event('one-off all day, months ago, no end', $day(-90) . ' 00:00:00', null, 1);
    $event('all day today, no end', $day(0) . ' 00:00:00', null, 1);
    $event('three days, ending tomorrow', $day(-1) . ' 00:00:00', $day(1) . ' 00:00:00', 1);
    $event('three days, ended yesterday', $day(-3) . ' 00:00:00', $day(-1) . ' 00:00:00', 1);
    $event('timed, today', $day(0) . ' 10:00:00', $day(0) . ' 11:00:00', 0);

    $titles = array_column(getWatchtowerData($conn)['calendar']['today_events'], 'title');
    $has = fn(string $t) => in_array("$tag $t", $titles, true);
    ok('a one-off all-day event from months ago is NOT today', !$has('one-off all day, months ago, no end'), $titles);
    ok('POSITIVE CONTROL: an all-day event today with no end is today', $has('all day today, no end'), $titles);
    ok('an all-day event spanning today is today', $has('three days, ending tomorrow'), $titles);
    ok('one that ended yesterday is not', !$has('three days, ended yesterday'), $titles);
    ok('a timed event today is today', $has('timed, today'), $titles);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made as $id) $conn->prepare('DELETE FROM calendar_events WHERE id = ?')->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
