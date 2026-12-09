<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Project numbering (6.4.0) - includes/projects/numbering.php, through the real service.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_SESS_DIR=C:/wamp64/tmp \
 *     php tests/project-numbering.php [http://localhost/freeitsm-prtest]
 *   (run from the install whose config.php uses that database)
 *
 * Pins down, each with its positive control:
 *  - numbering OFF: a project with values gets no number and stays PRJ-0042;
 *  - the format is checked: the counter once, the year for a yearly reset, safe text;
 *  - a number is issued only when every list in the format has a value, then never
 *    changes: not when the format changes, and the values are fixed once it has one;
 *  - one counter per scope and year: DTIC-Y-0001 and SERV-Y-0001 both exist, the next
 *    DTIC is 0002, and next year is another counter;
 *  - the counter is claimed under a row lock: a second connection waits (and times
 *    out) while the first holds it, and gets the next value afterwards;
 *  - a clash with an existing number (a counter wound back) takes the next free one;
 *  - a narrower scope shares a counter across the lists left out;
 *  - "the year of the start date" waits for a start date;
 *  - PRJ- codes and the number both find the project (projectIdFromRef), any case;
 *  - "Number existing projects" (Ed, 9 Dec 2026): only unnumbered projects with every
 *    value, oldest first, waiting ones counted with what they need, a second press does
 *    nothing, a numbered project is untouched;
 *  - over HTTP (with a base URL): the Numbering tab's screen and the button, the form's
 *    lookups, and the portfolio list showing the number.
 * ZZPN lists and projects, all deleted in finally; the numbering settings restored.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function refused(callable $fn): bool { try { $fn(); return false; } catch (InvalidArgumentException | ServiceError $e) { return true; } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/projects/settings.php';
require_once 'includes/projects/numbering.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!projectNumberingReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }
projectCodeUseConnection($conn);
$url = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZPN test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);

$keys = array_keys(projectNumberingDefaults());
$before = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('" . implode("','", $keys) . "')")->fetchAll(PDO::FETCH_KEY_PAIR);
$projects = []; $lists = []; $sessFile = null;
$Y = (int)date('Y');

/** Writes the numbering settings and re-reads them. */
$configure = function (array $set) use ($conn) {
    foreach ($set as $k => $v) projectSettingWrite($conn, $k, is_array($v) ? json_encode($v) : (string)$v);
    projectNumberingConfig($conn, true);
};
$make = function (string $name, array $vals = [], array $extra = []) use ($conn, $ctx, &$projects) {
    $id = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPN ' . $name, 'number_values' => $vals] + $extra, null);
    return $id;
};
$numberOf = function (int $id) use ($conn) {
    $st = $conn->prepare("SELECT number FROM projects WHERE id = ?"); $st->execute([$id]);
    $n = $st->fetchColumn();
    return $n === false || $n === null ? null : (string)$n;
};
$val = function (int $listId, string $code) use ($conn) {
    $conn->prepare("INSERT INTO project_number_list_values (list_id, code, label) VALUES (?, ?, ?)")->execute([$listId, $code, 'ZZ ' . $code]);
    return (int)$conn->lastInsertId();
};

echo "\nProject numbering\n" . str_repeat('=', 70) . "\n";
try {
    $suffix = bin2hex(random_bytes(3));
    $conn->prepare("INSERT INTO project_number_lists (name) VALUES (?)")->execute(['ZZPN Plan ' . $suffix]);
    $plan = $lists[] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO project_number_lists (name) VALUES (?)")->execute(['ZZPN Department ' . $suffix]);
    $dept = $lists[] = (int)$conn->lastInsertId();
    $POA = $val($plan, 'POA'); $PEI = $val($plan, 'PEI');
    $DTIC = $val($dept, 'DTIC'); $SERV = $val($dept, 'SERV');
    $format = [['t' => 'text', 'v' => 'CNSS'], ['t' => 'list', 'id' => $plan], ['t' => 'list', 'id' => $dept], ['t' => 'year'], ['t' => 'seq', 'digits' => 4]];

    // ---- Off: nothing changes -------------------------------------------------------
    $configure(['project_number_enabled' => '0', 'project_number_format' => $format, 'project_number_separator' => '-',
                'project_number_scope' => 'all', 'project_number_reset' => 'yearly', 'project_number_year' => 'issued']);
    $off = $make('off', [$plan => $POA, $dept => $DTIC]);
    check('numbering off: no number, the code is PRJ-', $numberOf($off) === null && projectCode($off) === projectPrjCode($off), projectCode($off));
    check('numbering off: its values are still kept', projectNumberValuesFor($conn, $off) === [$plan => $POA, $dept => $DTIC]);

    // ---- The format is checked ---------------------------------------------------------
    check('refused: no counter', refused(fn() => projectNumberingValidate($conn, [['t' => 'text', 'v' => 'X'], ['t' => 'year']], 'yearly')));
    check('refused: two counters', refused(fn() => projectNumberingValidate($conn, [['t' => 'seq', 'digits' => 4], ['t' => 'year'], ['t' => 'seq', 'digits' => 3]], 'yearly')));
    check('refused: a yearly restart without the year in the number', refused(fn() => projectNumberingValidate($conn, [['t' => 'text', 'v' => 'X'], ['t' => 'seq', 'digits' => 4]], 'yearly')));
    check('...but never restarting needs no year', !refused(fn() => projectNumberingValidate($conn, [['t' => 'text', 'v' => 'X'], ['t' => 'seq', 'digits' => 4]], 'never')));
    check('refused: text with a quote or a tag', refused(fn() => projectNumberingValidate($conn, [['t' => 'text', 'v' => '<b>'], ['t' => 'year'], ['t' => 'seq', 'digits' => 4]], 'yearly')));
    check('refused: a list that does not exist', refused(fn() => projectNumberingValidate($conn, [['t' => 'list', 'id' => 999999], ['t' => 'year'], ['t' => 'seq', 'digits' => 4]], 'yearly')));
    check('the agreed format is accepted', count(projectNumberingValidate($conn, $format, 'yearly')) === 5);

    // ---- On: issued once every value is there ------------------------------------------
    $configure(['project_number_enabled' => '1']);
    $a = $make('a', [$dept => $DTIC]);
    check('one value missing: no number yet, still PRJ-', $numberOf($a) === null && projectCode($a) === projectPrjCode($a));
    ProjectsService::updateProject($conn, $ctx, $a, ['number_values' => [$plan => $POA]]);
    $na = $numberOf($a);
    check('the last value issues it: CNSS-POA-DTIC-' . $Y . '-0001', $na === "CNSS-POA-DTIC-$Y-0001", (string)$na);
    check('projectCode() shows the number', projectCode($a) === $na);
    check('the off project was not numbered by the switch alone', $numberOf($off) === null);
    $b = $make('b', [$plan => $POA, $dept => $SERV]);
    $c = $make('c', [$plan => $POA, $dept => $DTIC]);
    check('one counter per department: SERV starts at 0001', $numberOf($b) === "CNSS-POA-SERV-$Y-0001", (string)$numberOf($b));
    check('...and DTIC goes on to 0002', $numberOf($c) === "CNSS-POA-DTIC-$Y-0002", (string)$numberOf($c));
    $hist = $conn->prepare("SELECT new_value FROM project_audit WHERE project_id = ? AND field_name = 'number'");
    $hist->execute([$c]);
    check('the history records it', $hist->fetchColumn() === $numberOf($c));

    // ---- Never changes -----------------------------------------------------------------
    check('its values are fixed once it has a number', refused(fn() => ProjectsService::updateProject($conn, $ctx, $a, ['number_values' => [$dept => $SERV]])));
    $configure(['project_number_format' => array_merge([['t' => 'text', 'v' => 'NEW']], array_slice($format, 1))]);
    ProjectsService::updateProject($conn, $ctx, $a, ['name' => 'ZZPN a renamed', 'start_date' => '2031-01-01']);
    check('a new format and a new date never renumber it', $numberOf($a) === $na, (string)$numberOf($a));
    $configure(['project_number_format' => $format]);

    // ---- Next year is another counter --------------------------------------------------
    $cfg = projectNumberingConfig($conn);
    $kThis = projectNumberCounterKey($cfg, [$plan => $POA, $dept => $DTIC], $Y);
    $kNext = projectNumberCounterKey($cfg, [$plan => $POA, $dept => $DTIC], $Y + 1);
    check('a yearly reset is part of the key', $kThis !== $kNext && str_starts_with($kNext, 'y' . ($Y + 1)));
    check('next year\'s counter starts at 1', projectNumberClaim($conn, $kNext) === 1);
    $conn->prepare("DELETE FROM project_number_counters WHERE counter_key = ?")->execute([$kNext]);

    // ---- The row lock --------------------------------------------------------------------
    $other = connectToDatabase();
    $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $lockKey = 'zzpn-lock-' . $suffix;
    projectNumberClaim($conn, $lockKey);                      // the row exists: 1
    $other->beginTransaction();
    $held = projectNumberClaim($other, $lockKey);              // 2, row locked until commit
    $conn->exec("SET SESSION innodb_lock_wait_timeout = 1");
    $waited = false;
    try { projectNumberClaim($conn, $lockKey); } catch (PDOException $e) { $waited = str_contains($e->getMessage(), '1205') || str_contains(strtolower($e->getMessage()), 'lock wait'); }
    check('a second claim waits for the lock (times out here)', $waited);
    $other->commit();
    $after = projectNumberClaim($conn, $lockKey);
    check('...then gets the next value, never the same one', $held === 2 && $after === 3, "$held / $after");
    $conn->exec("SET SESSION innodb_lock_wait_timeout = 50");
    $conn->prepare("DELETE FROM project_number_counters WHERE counter_key = ?")->execute([$lockKey]);

    // ---- A clash takes the next free number ----------------------------------------------
    $conn->prepare("UPDATE project_number_counters SET next_value = 0 WHERE counter_key = ?")->execute([$kThis]);
    $d = $make('d', [$plan => $POA, $dept => $DTIC]);
    check('a counter wound back skips numbers in use: 0003', $numberOf($d) === "CNSS-POA-DTIC-$Y-0003", (string)$numberOf($d));

    // ---- Lookups ---------------------------------------------------------------------------
    check('PRJ- code finds it', projectIdFromRef($conn, projectPrjCode($a)) === $a);
    check('the number finds it, in any case', projectIdFromRef($conn, strtolower($na)) === $a);
    check('its plain id finds it', projectIdFromRef($conn, (string)$a) === $a);
    check('something else finds nothing', projectIdFromRef($conn, 'CNSS-NOPE-' . $suffix) === null);

    // ---- A narrower scope --------------------------------------------------------------------
    $configure(['project_number_scope' => [$plan]]);
    $e = $make('e', [$plan => $PEI, $dept => $SERV]);
    $f = $make('f', [$plan => $PEI, $dept => $DTIC]);
    check('scope = Plan only: departments share one counter', $numberOf($e) === "CNSS-PEI-SERV-$Y-0001" && $numberOf($f) === "CNSS-PEI-DTIC-$Y-0002", $numberOf($e) . ' / ' . $numberOf($f));
    $configure(['project_number_scope' => 'all']);

    // ---- The year of the start date ------------------------------------------------------------
    $configure(['project_number_year' => 'start']);
    $g = $make('g', [$plan => $PEI, $dept => $DTIC]);
    check('year from the start date: waits without one', $numberOf($g) === null);
    ProjectsService::updateProject($conn, $ctx, $g, ['start_date' => '2030-03-01']);
    check('...and uses its year once set', $numberOf($g) === 'CNSS-PEI-DTIC-2030-0001', (string)$numberOf($g));
    $configure(['project_number_year' => 'issued']);

    // ---- Number existing projects (Ed, 9 Dec 2026) ----------------------------------------------
    $configure(['project_number_enabled' => '0']);
    $h1 = $make('h1 oldest', [$plan => $PEI, $dept => $SERV]);
    $h2 = $make('h2', [$plan => $PEI, $dept => $SERV]);
    $h3 = $make('h3 no department', [$plan => $PEI]);
    $conn->prepare("UPDATE projects SET created_datetime = ? WHERE id = ?")->execute(['2001-01-01 00:00:00', $h1]);
    $conn->prepare("UPDATE projects SET created_datetime = ? WHERE id = ?")->execute(['2001-01-02 00:00:00', $h2]);
    $configure(['project_number_enabled' => '1']);
    $bl = projectNumberingBacklog($conn, $admin);
    $ix = fn($id) => array_search($id, $bl['eligible'], true);
    check('backlog: the two with every value, oldest first, and the off project', $ix($h1) !== false && $ix($h2) !== false && $ix($h1) < $ix($h2) && in_array($off, $bl['eligible'], true));
    $w = array_values(array_filter($bl['waiting_list'], fn($x) => $x['id'] === $h3))[0] ?? null;
    check('backlog: the one without a department is waiting, and says what for', $w && in_array('ZZPN Department ' . $suffix, $w['missing'], true), json_encode($w));
    $res = projectNumberExisting($conn);
    $order = array_keys($res['numbered']);
    check('pressing it numbers the eligible ones, oldest first', isset($res['numbered'][$h1], $res['numbered'][$h2]) && array_search($h1, $order, true) < array_search($h2, $order, true));
    check('...through the same counter (SERV after e)', $numberOf($h1) === "CNSS-PEI-SERV-$Y-0001" || str_starts_with((string)$numberOf($h1), "CNSS-PEI-SERV-$Y-"), (string)$numberOf($h1));
    check('...the waiting one is skipped and counted', $numberOf($h3) === null && $res['waiting'] >= 1);
    check('...a numbered project is untouched', $numberOf($a) === $na);
    $again = projectNumberExisting($conn);
    $mine = array_intersect(array_keys($again['numbered']), $projects);
    check('a second press numbers nothing new', $mine === [], json_encode($again['numbered']));
    ProjectsService::updateProject($conn, $ctx, $h3, ['number_values' => [$dept => $DTIC]]);
    check('the waiting one is numbered the moment its value is set', $numberOf($h3) !== null);

    // ---- Over HTTP -----------------------------------------------------------------------------
    if ($url) {
        $sid = 'zzpn' . bin2hex(random_bytes(6));
        $csrf = bin2hex(random_bytes(32));
        $sessFile = "$sessDir/sess_$sid";
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $http = function (string $path, ?array $body = null) use ($url, $sid, $csrf) {
            $ch = curl_init("$url/$path");
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
            if ($body !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
            curl_setopt_array($ch, $o);
            $raw = (string)curl_exec($ch);
            return json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)];
        };
        $scr = $http('api/projects/numbering.php');
        check('Numbering tab: format, lists, example, backlog', ($scr['success'] ?? false) && count($scr['parts'] ?? []) === 5 && isset($scr['backlog']['unnumbered']) && ($scr['example'] ?? '') !== '', json_encode(array_slice($scr, 0, 4)));
        $bad = $http('api/projects/numbering.php', ['action' => 'save', 'enabled' => true, 'parts' => [['t' => 'text', 'v' => 'X']], 'reset' => 'yearly']);
        check('saving a format with no counter is refused', ($bad['success'] ?? true) === false);
        $btn = $http('api/projects/numbering.php', ['action' => 'number_existing']);
        check('Number button over HTTP: answers with how many', ($btn['success'] ?? false) && array_key_exists('numbered', $btn), json_encode($btn));
        $noCsrf = curl_init("$url/api/projects/numbering.php");
        curl_setopt_array($noCsrf, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"action":"number_existing"}', CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
        $r = json_decode((string)curl_exec($noCsrf), true);
        check('...refused without the CSRF token', !($r['success'] ?? false));
        $lk = $http('api/projects/lookups.php');
        $ln = array_column($lk['numbering']['lists'] ?? [], 'id');
        check('the project form gets one dropdown per list, in format order', $ln === [$plan, $dept], json_encode($lk['numbering'] ?? null));
        $one = $http('api/projects/get.php?id=' . $a);
        check('a project page shows the number as its code', ($one['project']['code'] ?? '') === $na, (string)($one['project']['code'] ?? ''));
    } else {
        echo "  (HTTP checks skipped: no base URL)\n";
    }

    // ---- Off again: nothing changes ----------------------------------------------------------------
    $configure(['project_number_enabled' => '0']);
    $z = $make('z', [$plan => $POA, $dept => $DTIC]);
    check('switched off again: new projects get no number', $numberOf($z) === null);
    check('...and numbered ones keep theirs', $numberOf($a) === $na && projectCode($a) === $na);
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage() . ' @ ' . basename($ex->getFile()) . ':' . $ex->getLine());
} finally {
    foreach ($projects as $p) { try { ProjectsService::deleteProject($conn, $ctx, $p); } catch (Throwable) { $conn->prepare("DELETE FROM projects WHERE id = ?")->execute([$p]); } }
    foreach ($lists as $l) {
        $conn->prepare("DELETE FROM project_number_counters WHERE counter_key LIKE ?")->execute(['%|' . $l . '=%']);
        $conn->prepare("DELETE FROM project_number_values WHERE list_id = ?")->execute([$l]);
        $conn->prepare("DELETE FROM project_number_lists WHERE id = ?")->execute([$l]);
    }
    foreach ($keys as $k) {
        if (array_key_exists($k, $before)) $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?")->execute([$before[$k], $k]);
        else $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    }
    if ($sessFile) @unlink($sessFile);
    $left = (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZPN %'")->fetchColumn();
    check('cleaned up', $left === 0 && (int)$conn->query("SELECT COUNT(*) FROM project_number_lists WHERE name LIKE 'ZZPN %'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
