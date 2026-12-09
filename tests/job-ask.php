<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Ask AI about a background job run, and the Problems panel (Job-Logs-Design, point 4).
 *
 *   - the digest is worked out in code: exact counts per level, errors that differ only in a
 *     name, number or address grouped as one, errors before warnings, the last lines, the
 *     job's recent runs - and a secret in a source message never reaches it;
 *   - what goes to an AI is fenced as outsider text, with email addresses taken out;
 *   - the shared job_run tool: Reporting module + job health permission, sensitive (OFF for
 *     Talk until ticked), by run / by job (latest) / the run before;
 *   - Ask AI's own door offers exactly job_run, search_knowledge and read_article;
 *   - jobAsk() against the stand-in AI server (tests/ai-compatible/mock.php): the tools it
 *     offered, the question LAST after the fenced digest, a tool call run through the door;
 *     refused when Reporting AI is not set up;
 *   - over HTTP: view=problems, POST Ask, the log viewer's Problems button, the Reporting AI
 *     panel on Reporting -> Settings for an administrator.
 *
 * Writes into the install's own log folder (the web server reads that one) and deletes
 * what it made; the Reporting AI and AI-tools settings are put back in finally.
 *
 * Run:  FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_SESS_DIR=C:/wamp64/tmp \
 *       php tests/job-ask.php http://localhost/freeitsm-prtest
 *
 * @wiki Background-Jobs-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/job_ask.php';
require_once 'includes/service_context.php';
require_once 'includes/warbot/tools.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/ai_tool_doors.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}

echo "\nAsk AI about a job run\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes runs and settings.\n");
}
$url = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$keys = array_merge(array_values(aiSettingsKeys('reporting_ai')), ['ai_door_tools', 'job_log_files', 'job_log_levels']);
$saved = [];
foreach ($keys as $k) {
    $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $s->execute([$k]);
    $v = $s->fetchColumn();
    $saved[$k] = $v === false ? null : $v;
}
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};

$runs = []; $files = []; $sessFile = null; $server = null;
$LOG = __DIR__ . '/ai-compatible/last-request.json';
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();

try {
    echo "\nThe shape of a message\n";
    ok('a name, a number and an address fold into one shape',
        jobDigestShape("Mailbox 'zz.one@example.com' user 101 not found at 10.0.0.1") === jobDigestShape("Mailbox 'zz.two@example.com' user 2002 not found at 10.0.0.9"));
    ok('different words stay different', jobDigestShape('user 1 not found') !== jobDigestShape('user 1 locked out'));

    echo "\nThe digest\n";
    $set('job_log_files', '1');
    $set('job_log_levels', 'error,warning,success,info');
    JobLog::reset();
    $prev = $runs[] = JobRun::start($conn, 'sla_breach', 'manual');
    JobRun::finish($conn, $prev, 'ok', [], 'ZZ the run before');
    $id = $runs[] = JobRun::start($conn, 'sla_breach', 'manual', $admin);
    $files[] = (string)JobLog::path('sla_breach', $id);
    JobRun::source($conn, $id, 'sla_breach', 'zz:a', 'ZZ source A', true);
    JobRun::source($conn, $id, 'sla_breach', 'zz:b', 'ZZ source B', false, 'Graph said no, password=hunter2');
    foreach ([101, 2002, 30003, 404, 5] as $i => $n) JobLog::line($conn, $id, 'error', "ZZ mailbox 'zz$i@example.com' user $n not found");
    JobLog::line($conn, $id, 'error', 'ZZ the connection was reset');
    for ($i = 0; $i < 3; $i++) JobLog::line($conn, $id, 'warning', "ZZ slow answer from server $i");
    for ($i = 0; $i < 30; $i++) JobLog::line($conn, $id, 'info', "ZZ step $i");
    JobRun::finish($conn, $id, 'partial', ['sent' => 4]);

    // The exact counts, from the file itself.
    $want = ['error' => 0, 'warning' => 0];
    foreach (file($files[0], FILE_IGNORE_NEW_LINES) as $l) { $p = explode("\t", $l, 3); if (isset($want[$p[1] ?? ''])) $want[$p[1]]++; }
    $d = jobRunDigest($conn, $id);
    ok('the run, with its job name', $d && (int)$d['run']['id'] === $id && $d['run']['job_name'] !== '' && $d['run']['outcome'] === 'partial', json_encode($d['run'] ?? null));
    ok('lines per level are exact', $d['log']['levels']['error'] === $want['error'] && $d['log']['levels']['warning'] === $want['warning'], json_encode([$d['log']['levels'], $want]));
    $g = $d['log']['groups'];
    $big = array_values(array_filter($g, fn($x) => str_contains($x['example'], 'not found')));
    ok('five "not found" lines are ONE group of 5', count($big) === 1 && $big[0]['count'] === 5, json_encode($g));
    ok('errors before warnings', $g && $g[0]['level'] === 'error' && end($g)['level'] === 'warning');
    ok('the warnings are one group of 3', count(array_filter($g, fn($x) => $x['level'] === 'warning' && $x['count'] === 3)) === 1);
    ok('the last 20 lines kept, the newest last', count($d['log']['tail']) === JOB_DIGEST_TAIL && end($d['log']['tail'])['msg'] === JobRun::clean(explode("\t", (string)(($fileLines = file($files[0], FILE_IGNORE_NEW_LINES))[count($fileLines) - 1]), 3)[2] ?? ''), json_encode(end($d['log']['tail'])));
    ok('the failed source, cleaned', count($d['sources']['failed']) === 1 && !str_contains(json_encode($d), 'hunter2') && $d['sources']['ok'] === 1, json_encode($d['sources']));
    ok('the recent runs include the run before', in_array($prev, array_column($d['recent'], 'id'), true));
    $text = jobRunDigestText($d);
    ok('the text says "x5" and that the counts are exact', str_contains($text, 'x5') && str_contains($text, 'exact'));
    $forAi = jobRunDigestForAi($d);
    ok('for an AI: fenced as outsider text', str_starts_with($forAi, AI_UNTRUSTED_OPEN) && str_contains($forAi, AI_UNTRUSTED_CLOSE));
    ok('for an AI: email addresses taken out', !str_contains($forAi, '@example.com'), substr($forAi, 0, 600));
    ok('no such run: null', jobRunDigest($conn, 0) === null);

    echo "\nThe job_run tool\n";
    $t = mcpTools();
    ok('job_run: Reporting, the job health permission, sensitive, not company safe',
        ($t['job_run']['module'] ?? '') === 'reporting' && ($t['job_run']['capability'] ?? '') === 'reporting.job_health'
        && !empty($t['job_run']['sensitive']) && empty($t['job_run']['company_safe']));
    $set('ai_door_tools', null);
    aiDoorToolChoices($conn, true);
    $talk = mcpPersonContext($conn, $admin);
    ok('Talk: OFF until ticked (sensitive)', !mcpToolAllowed($conn, $talk, $t['job_run']));
    $set('ai_door_tools', json_encode(['talk' => ['job_run' => true]]));
    aiDoorToolChoices($conn, true);
    ok('Talk: on once ticked on System -> AI tools', mcpToolAllowed($conn, $talk, $t['job_run']));
    $set('ai_door_tools', null);
    aiDoorToolChoices($conn, true);
    $ask = $talk; $ask['door'] = 'job_ask';
    ok('Ask AI door: job_run, search_knowledge, read_article', mcpToolAllowed($conn, $ask, $t['job_run'])
        && mcpToolAllowed($conn, $ask, $t['search_knowledge']) && mcpToolAllowed($conn, $ask, $t['read_article']));
    ok('Ask AI door: nothing else (my_tickets refused)', !mcpToolAllowed($conn, $ask, $t['my_tickets']));
    $names = array_column(mcpToolsFor($conn, $ask), 'name');
    sort($names);
    ok('Ask AI door lists exactly three tools', $names === ['job_run', 'read_article', 'search_knowledge'], json_encode($names));
    $r = mcpRunTool($conn, $ask, 'job_run', ['run' => $id]);
    ok('by run number', $r && !$r[1] && str_contains($r[0], "RUN #$id"), $r[0] ?? '');
    $r = mcpRunTool($conn, $ask, 'job_run', ['job' => 'sla_breach']);
    ok('by job: its latest run', $r && str_contains($r[0], "RUN #$id"), substr($r[0] ?? '', 0, 200));
    $r = mcpRunTool($conn, $ask, 'job_run', ['before' => $id]);
    ok('before: the run before', $r && str_contains($r[0], "RUN #$prev"), substr($r[0] ?? '', 0, 200));
    $r = mcpRunTool($conn, $ask, 'job_run', ['job' => 'zz no such job']);
    ok('an unknown job lists the jobs', $r && str_contains($r[0], 'No background job'));
    $plain = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND a.is_admin = 0 ORDER BY a.id LIMIT 1")->fetchColumn();
    if ($plain && !jobHealthMayView($conn, $plain)) {
        $pctx = mcpPersonContext($conn, $plain); $pctx['door'] = 'job_ask';
        ok('somebody who may not see job health does not get it', !mcpToolAllowed($conn, $pctx, $t['job_run']));
    }

    echo "\nAsk AI (the stand-in AI server)\n";
    foreach (aiSettingsKeys('reporting_ai') as $k) $set($k, null);
    $refused = null;
    try { jobAsk($conn, $admin, $id); } catch (ServiceError $e) { $refused = $e->errorCode; }
    ok('Reporting AI not set up: refused, and says where', $refused === 'not_configured' && !jobAskReady($conn));
    $port = 19700 + random_int(0, 199);
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
        [1 => ['file', sys_get_temp_dir() . "/job-ask-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/job-ask-$port.err", 'w']], $pipes, getcwd());
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    aiSettingsSave($conn, 'reporting_ai', ['provider' => 'openai_compatible', 'model' => 'script', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    ok('a keyless own server counts as set up', jobAskReady($conn));
    @unlink($LOG);
    $res = jobAsk($conn, $admin, $id, 'CALL job_run {"before": ' . $id . '}');
    $sent = is_file($LOG) ? (json_decode((string)file_get_contents($LOG), true) ?: []) : [];
    $first = $sent[0] ?? [];
    $offered = $first['tools'] ?? []; sort($offered);
    ok('it offered exactly the three tools', $offered === ['job_run', 'read_article', 'search_knowledge'], json_encode($offered));
    $userText = (string)(($first['texts'] ?? [])[1] ?? '');
    ok('the digest went fenced, the question last', str_starts_with($userText, AI_UNTRUSTED_OPEN) && str_ends_with(trim($userText), 'CALL job_run {"before": ' . $id . '}'), substr($userText, -200));
    ok('the system prompt asks it to search Knowledge and say when unsure', str_contains((string)($first['texts'][0] ?? ''), 'search_knowledge') && str_contains((string)($first['texts'][0] ?? ''), 'not sure'));
    ok("the tool call ran through the door (the run before came back)", str_starts_with($res['answer'], 'REPLY:') && str_contains($res['answer'], "RUN #$prev") && $res['tools'] === ['job_run'], json_encode([$res["tools"], mb_substr($res["answer"], 0, 260), $prev]));
    ok('no article cited: no links', $res['articles'] === []);
    ok('an article it may not read is never linked', jobAskArticleLinks($conn, $ask, 'see article 999999999') === []);

    if ($url) {
        echo "\nOver HTTP\n";
        $sid = 'zzjask' . bin2hex(random_bytes(6));
        $csrf = bin2hex(random_bytes(32));
        $sessFile = "$sessDir/sess_$sid";
        file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $get = function (string $path) use ($url, $sid) {
            $ch = curl_init("$url/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
            return (string)curl_exec($ch);
        };
        $pr = json_decode($get("api/reporting/job_ask.php?view=problems&id=$id"), true) ?: [];
        $grp = array_values(array_filter($pr['log']['groups'] ?? [], fn($x) => str_contains($x['example'], 'not found')));
        ok('view=problems: the groups, counts, Ask ready, may write', ($pr['success'] ?? false) && ($grp[0]['count'] ?? 0) === 5
            && ($pr['ask_ready'] ?? false) === true && array_key_exists('can_write', $pr), json_encode($pr));
        $ch = curl_init("$url/api/reporting/job_ask.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['run' => $id, 'question' => 'what happened?']),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf, 'Origin: ' . preg_replace('#^(https?://[^/]+).*$#', '$1', $url)]]);
        $an = json_decode((string)curl_exec($ch), true) ?: [];
        ok('POST: an answer', ($an['success'] ?? false) && str_starts_with((string)($an['answer'] ?? ''), 'REPLY:'), json_encode($an));
        $ch = curl_init("$url/api/reporting/job_ask.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['run' => $id]), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
        $noCsrf = json_decode((string)curl_exec($ch), true) ?: [];
        ok('POST without the CSRF token: refused', empty($noCsrf['success']), json_encode($noCsrf));
        $page = $get("reporting/logs/view/?run=$id");
        ok('the log viewer has Problems and its panel', str_contains($page, 'id="lvProblems"') && str_contains($page, 'id="lvAside"'));
        $set_ = $get('reporting/settings/');
        ok('Reporting -> Settings: the Reporting AI panel for an administrator', str_contains($set_, 'id="rsAi"') && str_contains($set_, 'reporting_ai'));
    } else {
        echo "  SKIP  HTTP checks (pass the install URL as the first argument)\n";
    }
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    @unlink($LOG);
    if ($sessFile) @unlink($sessFile);
    foreach ($keys as $k) $set($k, $saved[$k]);
    foreach ($runs as $rid) if ($rid) {
        @unlink((string)JobLog::path('sla_breach', $rid));
        $conn->prepare("DELETE FROM job_run_sources WHERE run_id = ?")->execute([$rid]);
        $conn->prepare("DELETE FROM job_runs WHERE id = ?")->execute([$rid]);
    }
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
