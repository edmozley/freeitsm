<?php
/**
 * A background job run, digested for an AI to explain (Job-Logs-Design, point 4: "Ask AI
 * about a run", 9 December 2026).
 *
 * WHY A DIGEST, NOT THE FILE: a language model is good at explaining a failure and saying
 * what to do next, and bad at volume - it cannot read a 40 MB log, and it miscounts when it
 * tries to tally lines itself. So the counting is done HERE, in code, exactly:
 *
 *   - the run: job, what stops without it, how it was started, outcome, times, summary, counts
 *   - its sources (a directory, a server, a connection) - the failed ones with their message
 *   - its failed items, from the job's own `details` reader (jobRunDetails())
 *   - the log file, read once from start to end: lines per level, and every error and
 *     warning GROUPED - "user 1234 not found" and "user 5678 not found" are one problem
 *     seen twice - with how often, first and last time and one real example
 *   - the last lines of the log, for "how did it end"
 *   - the job's recent runs, for "is this new?"
 *
 * The AI is given this and explains it; it never sees the raw file. One digest feeds the
 * shared `job_run` tool (includes/mcp/tools.php - Talk, Warbot and MCP keys), Ask AI on the
 * log viewer (includes/job_ask.php) and the viewer's Problems panel (no AI at all).
 *
 * TRAP: log lines were cleaned when they were written (JobRun::clean() - passwords, tokens
 * and query strings stripped), and the digest cleans every message again: a log written by
 * an older build, or a source message from a job that forgot, must not carry a secret to an
 * AI provider.
 */

require_once __DIR__ . '/job_health.php';
require_once __DIR__ . '/job_runs.php';

/** How many error / warning groups the digest keeps (the commonest first). */
const JOB_DIGEST_GROUPS = 15;
/** How many of the log's last lines it keeps. */
const JOB_DIGEST_TAIL = 20;
/** How much of a log it reads at most - a runaway log is counted up to here and said to be cut. */
const JOB_DIGEST_MAX_BYTES = 50 * 1048576;

/**
 * The shape of a message with its particulars taken out, so one problem seen for many
 * users, devices or servers counts as one group. Numbers, addresses, GUIDs, e-mail
 * addresses, quoted names and paths become placeholders; the words stay.
 *
 * @param string $msg  one log message (already cleaned)
 */
function jobDigestShape(string $msg): string
{
    $s = mb_strtolower($msg);
    $s = preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/', '<id>', $s);
    $s = preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '<email>', $s);
    $s = preg_replace('#\b[a-z]+://\S+#', '<url>', $s);
    $s = preg_replace('/\b\d{1,3}(\.\d{1,3}){3}(:\d+)?\b/', '<ip>', $s);
    $s = preg_replace('/"[^"]*"|\'[^\']*\'/u', '<name>', $s);
    $s = preg_replace('#(?:[a-z]:)?[\\\\/][^\s,;]+#', '<path>', $s);
    $s = preg_replace('/\d+([.,:]\d+)*/', '#', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

/**
 * Everything about one run, worked out - or null when there is no such run.
 *
 * @param int $runId  job_runs.id
 * @return ?array{run:array, sources:array, details:?array, log:array, recent:array}
 */
function jobRunDigest(PDO $conn, int $runId): ?array
{
    $st = $conn->prepare("SELECT r.*, a.full_name AS analyst_name FROM job_runs r LEFT JOIN analysts a ON a.id = r.analyst_id WHERE r.id = ?");
    $st->execute([$runId]);
    $run = $st->fetch(PDO::FETCH_ASSOC);
    if (!$run) return null;

    $key = (string)$run['job_key'];
    $def = jobRegistryAll($conn)[$key] ?? null;
    $run['job_name'] = $def ? jobHealthName($def) : $key;
    $run['affects'] = $def ? jobHealthT($def['affects_key'] ?? '', $def['affects'] ?? '', []) : '';
    $run['counts'] = $run['counts_json'] ? (json_decode((string)$run['counts_json'], true) ?: []) : [];
    unset($run['counts_json']);
    $run['summary'] = JobRun::clean((string)($run['summary'] ?? ''));

    $s = $conn->prepare("SELECT source_label, ok, message FROM job_run_sources WHERE run_id = ? ORDER BY ok, id");
    $s->execute([$runId]);
    $sources = ['ok' => 0, 'failed' => []];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $src) {
        if ((int)$src['ok'] === 1) { $sources['ok']++; continue; }
        $sources['failed'][] = ['label' => (string)$src['source_label'], 'message' => JobRun::clean((string)$src['message'])];
    }

    $details = jobRunDetails($conn, $run);
    if ($details && !empty($details['items'])) {
        $details['items'] = array_map(fn($i) => ['label' => (string)($i['label'] ?? ''), 'message' => JobRun::clean((string)($i['message'] ?? ''))],
                                      array_slice($details['items'], 0, 20));
    }

    $r = $conn->prepare("SELECT id, outcome, started_datetime, duration_ms, summary FROM job_runs WHERE job_key = ? AND id <> ? ORDER BY id DESC LIMIT 5");
    $r->execute([$key, $runId]);
    $recent = array_map(fn($x) => ['id' => (int)$x['id'], 'outcome' => $x['outcome'], 'started' => $x['started_datetime'],
                                   'duration_ms' => $x['duration_ms'] !== null ? (int)$x['duration_ms'] : null,
                                   'summary' => JobRun::clean((string)$x['summary'])], $r->fetchAll(PDO::FETCH_ASSOC));

    return ['run' => $run, 'sources' => $sources, 'details' => $details, 'log' => jobDigestLog($key, $runId), 'recent' => $recent];
}

/**
 * The run's log file, read once: lines per level, the error and warning groups, the last lines.
 *
 * @return array{exists:bool, lines:int, levels:array<string,int>, groups:list<array>, tail:list<array>, cut:bool}
 */
function jobDigestLog(string $job, int $runId): array
{
    $out = ['exists' => false, 'lines' => 0, 'levels' => array_fill_keys(JobLog::LEVELS, 0), 'groups' => [], 'tail' => [], 'cut' => false];
    $from = 0;
    $groups = [];
    while (true) {
        $read = JobLog::read($job, $runId, $from);
        if (!$read['exists']) return $out;
        $out['exists'] = true;
        foreach ($read['lines'] as $l) {
            $out['lines']++;
            $out['levels'][$l['level']]++;
            $msg = JobRun::clean($l['msg']);
            $out['tail'][] = ['t' => $l['t'], 'level' => $l['level'], 'msg' => $msg];
            if (count($out['tail']) > JOB_DIGEST_TAIL) array_shift($out['tail']);
            if ($l['level'] !== 'error' && $l['level'] !== 'warning') continue;
            $k = $l['level'] . "\x1f" . jobDigestShape($msg);
            if (!isset($groups[$k])) $groups[$k] = ['level' => $l['level'], 'count' => 0, 'first' => $l['t'], 'last' => $l['t'], 'example' => $msg];
            $groups[$k]['count']++;
            $groups[$k]['last'] = $l['t'];
        }
        if ($read['next'] <= $from || $read['next'] >= $read['size']) break;
        $from = $read['next'];
        if ($from >= JOB_DIGEST_MAX_BYTES) { $out['cut'] = true; break; }
    }
    // Errors before warnings, then the commonest.
    uasort($groups, fn($a, $b) => [$a['level'] !== 'error', -$a['count']] <=> [$b['level'] !== 'error', -$b['count']]);
    $out['groups_total'] = count($groups);
    $out['groups'] = array_values(array_slice($groups, 0, JOB_DIGEST_GROUPS));
    return $out;
}

/**
 * The digest as plain text, for an AI to read. Times are UTC, as stored.
 *
 * @param array $d  from jobRunDigest()
 */
function jobRunDigestText(array $d): string
{
    $run = $d['run'];
    $o = [];
    $o[] = "BACKGROUND JOB RUN #{$run['id']} - {$run['job_name']} (job key {$run['job_key']})";
    if ($run['affects'] !== '') $o[] = "What stops working without this job: {$run['affects']}";
    $o[] = "Outcome: {$run['outcome']}. Started by: {$run['trigger_kind']}" . ($run['analyst_name'] ? " ({$run['analyst_name']})" : '') . '.';
    $o[] = "Started {$run['started_datetime']} UTC" . ($run['finished_datetime'] ? ", finished {$run['finished_datetime']} UTC" : ', not finished')
         . ($run['duration_ms'] !== null ? ', took ' . round(((int)$run['duration_ms']) / 1000, 1) . ' s' : '') . '.';
    if ($run['summary'] !== '') $o[] = "The job's own summary: {$run['summary']}";
    if ($run['counts']) $o[] = 'Counts the job recorded: ' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($run['counts']), $run['counts'])) . '.';

    $src = $d['sources'];
    if ($src['ok'] || $src['failed']) {
        $o[] = '';
        $o[] = "SOURCES: {$src['ok']} worked, " . count($src['failed']) . ' failed.';
        foreach ($src['failed'] as $f) $o[] = "- FAILED {$f['label']}: {$f['message']}";
    }
    if ($d['details'] && ($d['details']['total'] ?? 0) > 0) {
        $o[] = '';
        $o[] = "FAILED ITEMS: {$d['details']['total']}" . (count($d['details']['items']) < $d['details']['total'] ? ' (the first ' . count($d['details']['items']) . ' below)' : '') . '.';
        foreach ($d['details']['items'] as $i) $o[] = "- {$i['label']}: {$i['message']}";
    } elseif ($d['details'] && !empty($d['details']['error'])) {
        $o[] = '';
        $o[] = 'FAILED ITEMS: could not be read.';
    }

    $log = $d['log'];
    $o[] = '';
    if (!$log['exists']) {
        $o[] = 'LOG: this run has no log file (logging was off for it, or the file has been tidied away).';
    } else {
        $lv = array_filter($log['levels']);
        $o[] = "LOG: {$log['lines']} lines" . ($lv ? ' - ' . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($lv), $lv)) : '') . '. These counts are exact.'
             . ($log['cut'] ? ' The log is very large; only its first 50 MB were read.' : '');
        if ($log['groups']) {
            $o[] = 'Distinct errors and warnings (lines that differ only in a name, number or address are counted together):';
            foreach ($log['groups'] as $g) {
                $o[] = "- {$g['level']} x{$g['count']}, first {$g['first']}, last {$g['last']}: {$g['example']}";
            }
            if (($log['groups_total'] ?? 0) > count($log['groups'])) $o[] = '- and ' . ($log['groups_total'] - count($log['groups'])) . ' rarer kinds not listed.';
        } else {
            $o[] = 'No errors or warnings in the log.';
        }
        if ($log['tail']) {
            $o[] = 'The last ' . count($log['tail']) . ' lines:';
            foreach ($log['tail'] as $l) $o[] = "  {$l['t']} {$l['level']} {$l['msg']}";
        }
    }

    if ($d['recent']) {
        $o[] = '';
        $o[] = 'THE SAME JOB\'S RECENT RUNS (newest first):';
        foreach ($d['recent'] as $r) {
            $o[] = "- #{$r['id']} {$r['started']} UTC: {$r['outcome']}" . ($r['summary'] !== '' ? " - {$r['summary']}" : '');
        }
    }
    return implode("\n", $o);
}

/**
 * The digest ready for an AI: fenced as outsider text (includes/ai_untrusted.php). A log
 * line can carry what an outsider wrote - a mailbox subject, a directory attribute, a device
 * name - so links and addresses are taken out and instruction-like sentences replaced, as
 * for ticket text. The counts and groups survive; the AI works from the shape of a problem.
 *
 * @param array $d  from jobRunDigest()
 */
function jobRunDigestForAi(array $d): string
{
    require_once __DIR__ . '/ai_untrusted.php';
    return aiUntrustedWrap(jobRunDigestText($d), 'run');
}
