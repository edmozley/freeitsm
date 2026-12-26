<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Reporting views (includes/reporting_views.php; wiki Reporting-On-Your-Data).
 *
 *   php tests/reporting-views.php                                   files only (CI)
 *   FREEITSM_TEST_DATABASE=<db> php tests/reporting-views.php       also against that database
 *
 * Files only: every view's SELECT gives exactly the columns its dictionary lists, in
 * order, each written `expression AS name` - so the generated data dictionary can never
 * describe a column that is not there, or miss one that is.
 *
 * With a database (it CREATES the views there, as Database Verification does): the real
 * column list of each view matches; a second apply changes nothing; and ZZ rows prove the
 * rules - a ticket in the trash is left out, a confidential ticket's subject is NULL and
 * flagged, a ticket with no company gets the Default company, the owner comes from
 * owner_id (not the stale assigned_analyst_id), a closed status counts as closed whatever
 * it is called, and minutes_to_close is clock time. Worked ticket queries also run against
 * an isolated fixture proving merged-away rows do not distort open, age, workload or
 * first-time-fix metrics. ZZ rows are removed in finally.
 */

require_once __DIR__ . '/../includes/reporting_views.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

/** The aliases of a view's top-level SELECT, in order (the lines between SELECT and FROM). */
function reportingViewAliases(string $sql): array
{
    $head = substr($sql, 0, (int)strpos($sql, "\nFROM "));
    preg_match_all('/\sAS\s+([a-z_0-9]+),?\s*$/m', $head, $m);
    return $m[1];
}

echo "Files\n";
$views = reportingViews();
ok('four views to start with: tickets, changes, problems, assets',
    array_keys($views) === ['reporting_tickets', 'reporting_changes', 'reporting_problems', 'reporting_assets'], implode(',', array_keys($views)));
foreach ($views as $name => $v) {
    $aliases = reportingViewAliases($v['sql']);
    $cols = array_keys($v['columns']);
    ok("$name: the SELECT gives exactly the documented columns, in order", $aliases === $cols,
        'only in SQL: ' . implode(',', array_diff($aliases, $cols)) . ' | only documented: ' . implode(',', array_diff($cols, $aliases)));
    $lines = preg_split('/\n/', substr($v['sql'], 0, (int)strpos($v['sql'], "\nFROM ")));
    $bare = array_filter(array_slice($lines, 1), function ($l) { return trim($l) !== '' && !preg_match('/\sAS\s+[a-z_0-9]+,?\s*$/', $l); });
    ok("$name: every column line has an alias", !$bare, implode(' | ', $bare));
    $empty = array_filter($v['columns'], function ($d) { return trim($d) === ''; });
    ok("$name: every column has a meaning", !$empty, implode(',', array_keys($empty)));
    ok("$name: no message bodies or descriptions", !preg_match('/\b(description|body|message|note|root_cause|workaround)\b\s+AS/i', $v['sql']));
}
// Positive control for the alias check: a column added to the SQL but not documented.
$broken = $views['reporting_problems'];
$broken['sql'] = str_replace("    p.is_demo AS is_demo\n", "    p.is_demo AS is_demo,\n    p.root_cause AS root_cause\n", $broken['sql']);
ok('(control) an undocumented column is caught', reportingViewAliases($broken['sql']) !== array_keys($broken['columns']));
ok('the fingerprint changes when the SQL does', reportingViewsFingerprint() !== sha1(''));

// The worked queries (includes/reporting_queries.php) read only the views.
require_once __DIR__ . '/../includes/reporting_queries.php';
$queries = [];
foreach (reportingQueries() as $module => $list) foreach ($list as $q) $queries[] = [$module, $q];
ok('worked queries for all four areas', count(array_unique(array_column($queries, 0))) === 4 && count($queries) >= 12, count($queries) . ' queries');
foreach ($queries as [$module, $q]) {
    preg_match_all('/\b(?:FROM|JOIN)\s+([a-z_0-9]+)/i', $q['sql'], $m);
    $notViews = array_filter($m[1], function ($t) use ($views) { return !isset($views[$t]); });
    ok("$module / {$q['title']}: reads only the reporting views", $m[1] && !$notViews, implode(',', $notViews));
    ok("$module / {$q['title']}: has a question", trim($q['question']) !== '');
    if ($module === 'Tickets') {
        ok("{$q['title']}: counts each request once, without merged-away rows",
            preg_match('/\bmerged_into_ticket_id\s+IS\s+NULL\b/i', $q['sql']) === 1);
    }
}

$db = getenv('FREEITSM_TEST_DATABASE');
if (!$db) {
    echo "\n(no FREEITSM_TEST_DATABASE: database checks skipped)\n\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $db) { echo "SKIPPED: this config points at another database.\n"; exit(0); }

echo "Database\n";
// Force a refresh, so the views are this file's.
$conn->exec("DELETE FROM system_settings WHERE setting_key = 'reporting_views_fingerprint'");
$r = reportingViewsApply($conn);
ok('the views are created', $r['status'] === 'updated', json_encode($r));
$r2 = reportingViewsApply($conn);
ok('a second run changes nothing', $r2['status'] === 'ok', json_encode($r2));
foreach ($views as $name => $v) {
    $st = $conn->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION");
    $st->execute([$name]);
    ok("$name: the real columns are the documented ones", $st->fetchAll(PDO::FETCH_COLUMN) === array_keys($v['columns']));
}
$conn->exec("DROP VIEW IF EXISTS reporting_problems");
$r3 = reportingViewsApply($conn);
ok('a missing view is made again', $r3['status'] === 'updated'
    && (int)$conn->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reporting_problems'")->fetchColumn() === 1, json_encode($r3));

ok('every ticket not in the trash, no more, no fewer',
    (int)$conn->query("SELECT COUNT(*) FROM reporting_tickets")->fetchColumn()
    === (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE deleted_datetime IS NULL")->fetchColumn());
ok('no row without a company', (int)$conn->query("SELECT COUNT(*) FROM reporting_tickets WHERE company_id IS NULL")->fetchColumn() === 0
    && (int)$conn->query("SELECT COUNT(*) FROM reporting_assets WHERE company_id IS NULL")->fetchColumn() === 0);
ok('every change, problem and asset', (int)$conn->query("SELECT COUNT(*) FROM reporting_changes")->fetchColumn() === (int)$conn->query("SELECT COUNT(*) FROM changes")->fetchColumn()
    && (int)$conn->query("SELECT COUNT(*) FROM reporting_problems")->fetchColumn() === (int)$conn->query("SELECT COUNT(*) FROM problems")->fetchColumn()
    && (int)$conn->query("SELECT COUNT(*) FROM reporting_assets")->fetchColumn() === (int)$conn->query("SELECT COUNT(*) FROM assets")->fetchColumn());

foreach ($queries as [$module, $q]) {
    try { $conn->query($q['sql'])->fetchAll(); $err = ''; } catch (Throwable $e) { $err = $e->getMessage(); }
    ok("$module / {$q['title']}: runs", $err === '', $err);
}

// ZZ tickets written straight to the table (no workflow runs on a direct insert).
$tag = 'ZZrv' . bin2hex(random_bytes(3));
$made = [];
try {
    $owner = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $other = (int)$conn->query("SELECT id FROM analysts WHERE id <> $owner ORDER BY id LIMIT 1")->fetchColumn();
    $closed = $conn->query("SELECT id, name FROM ticket_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
    $defaultId = (int)$conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $ins = $conn->prepare("INSERT INTO tickets (tenant_id, ticket_number, subject, status_id, owner_id, assigned_analyst_id, sensitivity,
                               created_datetime, closed_datetime, deleted_datetime) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $add = function (string $suffix, int $status, string $sens, ?string $closedAt, ?string $deletedAt) use ($conn, $ins, $tag, $owner, $other, &$made): int {
        $ins->execute(["$tag-$suffix", "$tag $suffix subject", $status, $owner, $other ?: null, $sens, '2026-12-01 09:00:00', $closedAt, $deletedAt]);
        return $made[] = (int)$conn->lastInsertId();
    };
    $tOpen   = $add('open', $open, 'normal', null, null);
    $tConf   = $add('conf', $open, 'confidential', null, null);
    $tClosed = $add('closed', (int)$closed['id'], 'normal', '2026-12-01 10:30:00', null);
    $tTrash  = $add('trash', $open, 'normal', null, '2026-12-02 00:00:00');

    $row = function (int $id) use ($conn) { $s = $conn->prepare("SELECT * FROM reporting_tickets WHERE ticket_id = ?"); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: null; };
    $o = $row($tOpen);
    ok('a ticket with no company is the Default company\'s', $o && (int)$o['company_id'] === $defaultId && $o['company_name'] !== null, json_encode($o));
    ok('the owner is owner_id, not the stale assigned-analyst column', $o && (int)$o['owner_id'] === $owner, json_encode($o));
    ok('(control) its subject is there', $o && $o['subject'] === "$tag open subject");
    $c = $row($tConf);
    ok('a confidential ticket is in, flagged, with no subject', $c && (int)$c['is_confidential'] === 1
        && array_key_exists('subject', $c) && $c['subject'] === null, json_encode($c));
    $cl = $row($tClosed);
    ok('a closed status counts as closed, whatever it is called (' . $closed['name'] . ')', $cl && (int)$cl['status_is_closed'] === 1);
    ok('minutes_to_close is clock time: 90', $cl && (int)$cl['minutes_to_close'] === 90, json_encode($cl));
    ok('an open ticket has no minutes_to_close', $o && array_key_exists('minutes_to_close', $o) && $o['minutes_to_close'] === null);
    ok('a ticket in the trash is left out', $row($tTrash) === null);
} finally {
    if ($made) $conn->exec("DELETE FROM tickets WHERE id IN (" . implode(',', $made) . ")");
    ok('cleaned up', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE ticket_number LIKE '$tag-%'")->fetchColumn() === 0);
}

// Execute the worked SQL unchanged except for the table name, against an isolated
// fixture. Each live row has a merged-away twin that must not change the answer.
$fixtureTable = 'zz_reporting_merged_' . bin2hex(random_bytes(4));
$conn->exec("CREATE TEMPORARY TABLE `$fixtureTable` (
    team VARCHAR(255) NULL,
    first_time_fix TINYINT NULL,
    closed_utc DATETIME NULL,
    status VARCHAR(255) NULL,
    status_is_closed TINYINT NOT NULL,
    is_demo TINYINT NOT NULL DEFAULT 0,
    merged_into_ticket_id INT NULL,
    created_utc DATETIME NULL,
    owner_name VARCHAR(255) NULL
)");
try {
    $now = time();
    $created = gmdate('Y-m-d H:i:s', $now - 10 * 86400);
    $closed = gmdate('Y-m-d H:i:s', $now);
    $team = 'ZZ merged team';
    $owner = 'ZZ merged owner';
    $ins = $conn->prepare("INSERT INTO `$fixtureTable`
        (team, first_time_fix, closed_utc, status, status_is_closed, merged_into_ticket_id, created_utc, owner_name)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ([
        [$team, 1, $closed, 'ZZ closed', 1, null, $created, $owner],
        [$team, 0, $closed, 'ZZ closed', 1, 987654321, $created, $owner],
        [$team, null, null, 'ZZ open', 0, null, $created, $owner],
        [$team, null, null, 'ZZ open', 0, 987654321, $created, $owner],
    ] as $fixtureRow) $ins->execute($fixtureRow);

    $controls = $conn->query("SELECT SUM(merged_into_ticket_id IS NULL), SUM(merged_into_ticket_id IS NOT NULL) FROM `$fixtureTable`")->fetch(PDO::FETCH_NUM);
    ok('the merged-query fixture has two live rows and two merged-away controls',
        array_map('intval', $controls) === [2, 2], json_encode($controls));

    $byTitle = [];
    foreach (reportingQueries()['Tickets'] as $q) $byTitle[$q['title']] = $q['sql'];
    $runFixtureQuery = function (string $title) use ($conn, $byTitle, $fixtureTable): array {
        $sql = str_replace('reporting_tickets', $fixtureTable, $byTitle[$title]);
        return $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    };

    $ftf = $runFixtureQuery('First-time fix rate by team');
    ok('first-time fix ignores the merged-away answer',
        count($ftf) === 1 && (int)$ftf[0]['fixed_first_time'] === 1 && (int)$ftf[0]['answered'] === 1 && (int)$ftf[0]['percent'] === 100,
        json_encode($ftf));
    $open = $runFixtureQuery('Open tickets by status');
    ok('open tickets by status ignores the merged-away open row',
        count($open) === 1 && $open[0]['status'] === 'ZZ open' && (int)$open[0]['tickets'] === 1,
        json_encode($open));
    $age = $runFixtureQuery('Age of the open backlog');
    ok('the open-backlog age ignores the merged-away open row',
        count($age) === 1 && $age[0]['age'] === '3. 8 to 30 days' && (int)$age[0]['tickets'] === 1,
        json_encode($age));
    $workload = $runFixtureQuery('Workload by owner');
    ok('workload by owner ignores the merged-away open row',
        count($workload) === 1 && $workload[0]['owner'] === $owner && (int)$workload[0]['open_tickets'] === 1,
        json_encode($workload));
} finally {
    $conn->exec("DROP TEMPORARY TABLE IF EXISTS `$fixtureTable`");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
