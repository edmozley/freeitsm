<?php
/**
 * API: background job health (#182) - the Background jobs tab, the Watchtower card and the System notice.
 *
 * @input view  GET: health (every job, worked out now), runs (the history, filtered), run (one run with its
 *     sources, and its failed items when the job has a details reader) or summary (only what needs attention - for Watchtower and the System page)
 * @input job, outcome, trigger, days, limit, offset  GET filters for view=runs
 * @input id  GET: the run for view=run, view=log and view=log_download
 * @input from  GET: view=log - the byte offset the last read ended at (Follow live asks for what came after)
 * @input action  POST JSON: config - {job, interval (minutes, empty = the default), not_used (bool)}
 * @output JSON {success, ...}
 *
 * Gated on "View background job health" (an administrator holds it), and on reaching every
 * company - see jobHealthMayView(). The summary view answers {visible:false} rather than an
 * error to somebody without it, because Watchtower asks on every load and must stay quiet.
 * Changing a job's expectations needs "Change what background jobs are expected to do".
 *
 * @wiki Background-Jobs-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/job_health.php';
require_once '../../includes/job_runs.php';      // JobRun::TRIGGERS for the filter; JobLog (Stage 2)
I18n::initFromSession();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    $view = (string)($_GET['view'] ?? 'health');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $view === 'summary') {
        if (!jobHealthMayView($conn, $analystId)) {
            echo json_encode(['success' => true, 'visible' => false]);
            exit;
        }
        $s = jobHealthSummary($conn);
        echo json_encode(['success' => true, 'visible' => true, 'healthy' => $s['healthy'], 'checked_utc' => $s['checked_utc'],
            'unhealthy' => array_map(fn($j) => ['key' => $j['key'], 'name' => $j['name'], 'affects' => $j['affects'],
                                                 'status' => $j['status']], $s['unhealthy'])]);
        exit;
    }

    requireModuleAccessJson('reporting');
    if (!jobHealthMayView($conn, $analystId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('reporting.jobs.no_permission'), 'code' => 'forbidden']);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!in_array($in['action'] ?? '', ['config', 'fallback', 'run_now', 'logging'], true)) throw new InvalidArgumentException('Unknown action.');
        if (!jobHealthMayConfigure($conn, $analystId)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('reporting.jobs.no_config_permission'), 'code' => 'forbidden']);
            exit;
        }
        if ($in['action'] === 'run_now') {
            // Run now: start one scheduled job at once, recorded as manual with who pressed it.
            require_once '../../includes/job_scheduler.php';
            $result = jobRunNow($conn, (string)($in['job'] ?? ''), $analystId);
            echo json_encode(['success' => $result === 'started', 'result' => $result,
                              'error' => $result === 'started' ? null : t('reporting.jobs.run_now_' . $result)]);
            exit;
        }
        if ($in['action'] === 'fallback') {
            // #233: start due jobs from analysts' pages when no scheduled task runs them. Off by default.
            require_once '../../includes/job_scheduler.php';
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                 ->execute([JOB_SCHEDULER_FALLBACK, !empty($in['on']) ? '1' : '0']);
            echo json_encode(['success' => true]);
            exit;
        }
        if ($in['action'] === 'logging') {
            // Job logs (Stage 2): the install-wide choices on Reporting -> Settings. Ticks and
            // whole numbers only; the folder is never sent - it is set on the server.
            $levels = JobLog::cleanLevels((array)($in['levels'] ?? []));
            if (!in_array('error', $levels, true)) array_unshift($levels, 'error');   // failures are always logged
            $keep = (int)($in['keep_days'] ?? 0);
            $max  = (int)($in['max_mb'] ?? 0);
            if ($keep < 1 || $keep > 3650 || $max < 1 || $max > 1048576) {
                echo json_encode(['success' => false, 'error' => t('reporting.logging.bad_numbers')]);
                exit;
            }
            $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $put->execute(['job_log_levels', implode(',', $levels)]);
            $put->execute(['job_log_files', !empty($in['files']) ? '1' : '0']);
            $put->execute(['job_log_output', !empty($in['output']) ? '1' : '0']);
            $put->execute(['job_log_keep_days', (string)$keep]);
            $put->execute(['job_log_max_mb', (string)$max]);
            echo json_encode(['success' => true]);
            exit;
        }
        $job = (string)($in['job'] ?? '');
        $registry = jobRegistryAll($conn);
        if (!isset($registry[$job])) throw new InvalidArgumentException('Unknown job.');

        $cfg = jobHealthConfig($conn);
        $mine = $cfg[$job] ?? [];
        $interval = (int)($in['interval'] ?? 0);
        $notUsed = !empty($in['not_used']);
        // #233: a scheduled job's schedule IS what health expects of it - one setting, not two.
        // Daily is expected once a day; off is "not used here".
        $mode = (string)($in['mode'] ?? '');
        $atTime = (string)($in['at_time'] ?? '');
        if ($mode !== '') {
            require_once '../../includes/job_scheduler.php';
            if (!isset(jobRegistry()[$job]) || !in_array($mode, JOB_SCHEDULE_MODES, true)) throw new InvalidArgumentException('Unknown schedule.');
            if ($mode === 'daily' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $atTime)) {
                echo json_encode(['success' => false, 'error' => t('reporting.jobs.time_invalid')]);
                exit;
            }
            if ($mode === 'daily') $interval = 1440;
            $notUsed = $mode === 'off';
        }
        if ($interval > 0 && $interval !== (int)$registry[$job]['interval']) $mine['interval'] = max(1, min(60 * 24 * 31, $interval));
        elseif ($mode !== 'off') unset($mine['interval']);
        if ($notUsed && empty($mine['not_used'])) {
            // Who said so, and when - "not used here" silences a job's alarm, so it is on the record.
            $mine['not_used'] = true;
            $mine['not_used_by'] = (string)($_SESSION['analyst_name'] ?? ('#' . $analystId));
            $mine['not_used_at'] = gmdate('Y-m-d H:i:s');
        } elseif (!$notUsed) {
            unset($mine['not_used'], $mine['not_used_by'], $mine['not_used_at']);
        }
        // Job logs (Stage 2): what this job writes - absent/null = the install's default,
        // a list = its own ticks (failures always added back by JobLog::levels()).
        if (array_key_exists('log_levels', $in)) {
            if (is_array($in['log_levels'])) $mine['log_levels'] = JobLog::cleanLevels($in['log_levels']);
            else unset($mine['log_levels']);
        }
        if ($mine) $cfg[$job] = $mine; else unset($cfg[$job]);
        $conn->beginTransaction();
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('job_health_config', ?)
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($cfg)]);
        if ($mode !== '') {
            jobScheduleSave($conn, $job, $mode, $mode === 'interval' ? ($mine['interval'] ?? (int)$registry[$job]['interval']) : null,
                            $mode === 'daily' ? $atTime : null, $analystId);
        }
        $conn->commit();
        echo json_encode(['success' => true, 'job' => jobHealthOne($conn, $registry[$job], $cfg[$job] ?? [])]);
        exit;
    }

    if ($view === 'health') {
        require_once '../../includes/job_scheduler.php';
        // #233: whether the one-line scheduler is running, and each job's schedule.
        require_once '../../includes/storage_persistence.php';
        $beat = jobSetting($conn, JOB_SCHEDULER_BEAT);
        // In the Docker image the container runs the scheduler itself (docker/entrypoint.sh)
        // unless FREEITSM_SCHEDULER turns it off, and the timezone comes from TZ, UTC when unset.
        $container = storagePersistenceInContainer();
        $tz = getenv('TZ');
        echo json_encode([
            'success'         => true,
            'jobs'            => array_values(jobHealthAll($conn)),
            'scheduler'       => [
                'last_beat' => $beat ?: null,
                'running'   => jobSchedulerRunning($conn),
                'line'      => jobSchedulerLine(),
                'timezone'  => date_default_timezone_get(),
                'builtin'   => $container && !in_array(strtolower((string)getenv('FREEITSM_SCHEDULER')), ['0', 'false', 'no', 'off'], true),
                'tz_unset'  => $container && (!is_string($tz) || !in_array($tz, timezone_identifiers_list(), true)),
                'fallback'        => jobSetting($conn, JOB_SCHEDULER_FALLBACK) === '1',
                'fallback_beat'   => jobSetting($conn, JOB_SCHEDULER_FALLBACK_BEAT) ?: null,
                'fallback_error'  => jobSetting($conn, JOB_SCHEDULER_FALLBACK_ERROR) ?: null,
            ],
            'schedules'       => jobSchedules($conn),
            'can_configure'   => jobHealthMayConfigure($conn, $analystId),
            'recording_since' => jobSetting($conn, 'job_runs_recording_since') ?: null,
            'retention_months'=> jobHealthRetentionMonths($conn),
            // Job logs (Stage 2): the install's default levels, and each job's own choice (absent = the default).
            'log_levels'      => ['default' => JobLog::settings($conn)['levels'], 'jobs' => (object)JobLog::settings($conn)['per_job'], 'all' => JobLog::LEVELS],
            'checked_utc'     => gmdate('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($view === 'runs') {
        $where = [];
        $args = [];
        $job = (string)($_GET['job'] ?? '');
        if ($job !== '' && isset(jobRegistryAll($conn)[$job])) { $where[] = 'job_key = ?'; $args[] = $job; }
        $outcome = (string)($_GET['outcome'] ?? '');
        if (in_array($outcome, ['running', 'ok', 'partial', 'failed', 'skipped'], true)) { $where[] = 'outcome = ?'; $args[] = $outcome; }
        $trigger = (string)($_GET['trigger'] ?? '');
        if (in_array($trigger, JobRun::TRIGGERS, true)) { $where[] = 'trigger_kind = ?'; $args[] = $trigger; }
        $days = (int)($_GET['days'] ?? 0);
        if ($days > 0) { $where[] = 'started_datetime >= UTC_TIMESTAMP() - INTERVAL ? DAY'; $args[] = min($days, 3660); }
        $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $limit  = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));

        $c = $conn->prepare("SELECT COUNT(*) FROM job_runs{$sqlWhere}");
        $c->execute($args);
        $s = $conn->prepare("SELECT r.id, r.job_key, r.trigger_kind, r.outcome, r.started_datetime, r.finished_datetime,
                                    r.duration_ms, r.counts_json, r.summary, a.full_name AS analyst_name,
                                    (SELECT COUNT(*) FROM job_run_sources s WHERE s.run_id = r.id AND s.ok = 0) AS failed_sources
                               FROM job_runs r LEFT JOIN analysts a ON a.id = r.analyst_id{$sqlWhere}
                              ORDER BY r.id DESC LIMIT {$limit} OFFSET {$offset}");
        $s->execute($args);
        $names = [];
        foreach (jobRegistryAll($conn) as $k => $d) $names[$k] = jobHealthName($d);
        $runs = array_map(function ($r) use ($names) {
            $r['job_name'] = $names[$r['job_key']] ?? $r['job_key'];
            $lp = JobLog::path((string)$r['job_key'], (int)$r['id']);
            $r['has_log'] = $lp !== null && is_file($lp);
            $r['counts'] = $r['counts_json'] ? (json_decode($r['counts_json'], true) ?: []) : [];
            unset($r['counts_json']);
            return $r;
        }, $s->fetchAll(PDO::FETCH_ASSOC));
        echo json_encode(['success' => true, 'runs' => $runs, 'total' => (int)$c->fetchColumn()]);
        exit;
    }

    if ($view === 'run') {
        $id = (int)($_GET['id'] ?? 0);
        $r = $conn->prepare("SELECT r.*, a.full_name AS analyst_name FROM job_runs r LEFT JOIN analysts a ON a.id = r.analyst_id WHERE r.id = ?");
        $r->execute([$id]);
        $run = $r->fetch(PDO::FETCH_ASSOC);
        if (!$run) throw new InvalidArgumentException('Run not found.');
        $run['counts'] = $run['counts_json'] ? (json_decode($run['counts_json'], true) ?: []) : [];
        unset($run['counts_json']);
        $s = $conn->prepare("SELECT source_key, source_label, ok, message, created_datetime FROM job_run_sources WHERE run_id = ? ORDER BY ok, id");
        $s->execute([$id]);
        $lp = JobLog::path((string)$run['job_key'], (int)$run['id']);
        echo json_encode(['success' => true, 'run' => $run, 'sources' => $s->fetchAll(PDO::FETCH_ASSOC),
                          'details' => jobRunDetails($conn, $run), 'has_log' => $lp !== null && is_file($lp)]);
        exit;
    }

    if ($view === 'log' || $view === 'log_download') {
        // A run's log (Stage 2). The file is found from the run's OWN row - its job key and
        // id - never from a name in the request (JobLog::path() refuses anything else).
        $id = (int)($_GET['id'] ?? 0);
        $r = $conn->prepare("SELECT id, job_key, outcome, started_datetime, finished_datetime, trigger_kind FROM job_runs WHERE id = ?");
        $r->execute([$id]);
        $run = $r->fetch(PDO::FETCH_ASSOC);
        if (!$run) throw new InvalidArgumentException('Run not found.');
        if ($view === 'log_download') {
            $lp = JobLog::path((string)$run['job_key'], (int)$run['id']);
            if ($lp === null || !is_file($lp)) throw new InvalidArgumentException('This run has no log.');
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $run['job_key'] . '-run-' . (int)$run['id'] . '.log"');
            header('X-Content-Type-Options: nosniff');
            readfile($lp);
            exit;
        }
        $names = [];
        foreach (jobRegistryAll($conn) as $k => $d) $names[$k] = jobHealthName($d);
        $read = JobLog::read((string)$run['job_key'], (int)$run['id'], (int)($_GET['from'] ?? 0));
        echo json_encode(['success' => true, 'run' => $run + ['job_name' => $names[$run['job_key']] ?? $run['job_key']]] + $read);
        exit;
    }

    if ($view === 'logging') {
        // Reporting -> Settings: the logging choices, and where the folder is (read-only).
        $set = JobLog::settings($conn);
        $canConfigure = jobHealthMayConfigure($conn, $analystId);
        $root = JobLog::dir() . DIRECTORY_SEPARATOR . 'jobs';
        $bytes = 0; $count = 0;
        foreach (glob($root . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.log') ?: [] as $f) { $bytes += (int)@filesize($f); $count++; }
        echo json_encode(['success' => true, 'levels' => $set['levels'], 'files' => $set['files'], 'output' => $set['output'],
            'keep_days' => $set['keep_days'], 'max_mb' => $set['max_mb'], 'all_levels' => JobLog::LEVELS,
            // A server path is for the people who look after the install, not every viewer.
            'dir' => $canConfigure ? JobLog::dir() : null, 'dir_from_server' => JobLog::dirFromServer(),
            'used_bytes' => $bytes, 'file_count' => $count, 'can_configure' => $canConfigure]);
        exit;
    }

    throw new InvalidArgumentException('Unknown view.');
} catch (InvalidArgumentException $e) {
    // Written here, for the caller: "Unknown job.", "Run not found." - nothing from the database.
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    // Never the exception's own text: it can carry SQL, table names or paths.
    error_log('job_health: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Background job health could not be read or saved.']);
}
