<?php
/**
 * Job logs (Job-Logs-Design, Stage 2): one plain-text file per background job run,
 * the detail behind a row of Reporting -> Logs -> Background jobs -> Job history.
 *
 *   JobLog::line($conn, $runId, 'error', 'Device PC-0042: Graph said 403');
 *
 * JobRun calls it at start, per source, and at finish, so EVERY job has a log with
 * no change to the job; a job adds its own detail lines on top (the Intune syncs
 * name each device).
 *
 * Where the lines go - settings on Reporting -> Settings (Ed, 8 Dec 2026):
 *   job_log_files   '1'/'0'  write the file              (default on)
 *   job_log_output  '1'/'0'  also the server's output     (default off) - stderr on
 *                            the command line (docker logs), the PHP error log on the web
 *   job_log_levels  CSV      what is written, for every job that has no choice of its
 *                            own (default error,warning,success,info); a job's own choice
 *                            is job_health_config[<job>]['log_levels']
 *   job_log_keep_days / job_log_max_mb   retention (default 30 / 500), see prune()
 *
 * The folder is NOT a setting on a screen (Ed, option B): logs/ in the install, or
 * FREEITSM_LOG_DIR from the server side (a Docker volume). A path typed on a page would
 * let the web server write anywhere it can, the web root included.
 *
 * File: <dir>/jobs/<job_key>/<run id>.log, one line per entry:
 *   2026-12-08T15:51:02Z<TAB>error<TAB>the message
 * The path is built from the run's own row (job key checked against the registry and the
 * numeric id) - never from anything a request sends.
 *
 * 🔴 LOGGING MUST NEVER BREAK A JOB, like JobRun: every method swallows its own errors.
 * TRAP: failures are ALWAYS written, whatever is ticked (Ed: "failures should always be
 * logged") - levels() adds 'error' back, so no saved setting can turn it off.
 * TRAP: every message goes through JobRun::clean() - log files are read on a page by
 * anyone with "View background job health", and an exception can carry a token.
 *
 * @wiki Background-Jobs-Developer-Guide
 */

require_once __DIR__ . '/app_logs.php';
require_once __DIR__ . '/job_registry.php';

final class JobLog
{
    /** The levels, most serious first. 'error' (a failure) can never be switched off. */
    const LEVELS = ['error', 'warning', 'success', 'info', 'detail'];
    const DEFAULT_LEVELS = ['error', 'warning', 'success', 'info'];
    const DEFAULT_KEEP_DAYS = 30;
    const DEFAULT_MAX_MB = 500;

    /** run id => job key, for runs started in this process (JobRun::start() registers them). */
    private static $jobs = [];
    /** Settings read once per process. */
    private static $settings = null;

    /** JobRun::start() says which job a run belongs to, so line() needs only the run id. */
    public static function register(int $runId, string $job): void
    {
        self::$jobs[$runId] = $job;
    }

    /** For tests: forget cached settings. */
    public static function reset(): void
    {
        self::$settings = null;
    }

    /**
     * Writes one line for a run, if its job logs that level.
     *
     * @param ?int $runId  from JobRun::start(); null (recording off) writes nothing
     * @param string $level  one of LEVELS; anything else is 'info'
     * @param string $msg  the line; cleaned of anything secret-looking
     */
    public static function line(PDO $conn, ?int $runId, string $level, string $msg): void
    {
        if (!$runId) return;
        try {
            $job = self::$jobs[$runId] ?? self::jobOfRun($conn, $runId);
            if ($job === null) return;
            if (!in_array($level, self::LEVELS, true)) $level = 'info';
            if (!in_array($level, self::levels($conn, $job), true)) return;
            $msg = JobRun::clean($msg);
            $s = self::settings($conn);
            if ($s['files']) {
                $path = self::path($job, $runId, true);
                if ($path !== null) @file_put_contents($path, gmdate('Y-m-d\TH:i:s\Z') . "\t" . $level . "\t" . $msg . "\n", FILE_APPEND | LOCK_EX);
            }
            if ($s['output']) {
                $out = '[freeitsm] ' . $job . ' #' . $runId . ' ' . strtoupper($level) . ' ' . $msg;
                if (PHP_SAPI === 'cli' && defined('STDERR')) fwrite(STDERR, $out . "\n");
                else error_log($out);
            }
        } catch (Throwable) {
            // never break the job
        }
    }

    /**
     * The levels a job writes: its own choice, else the install's default - always with 'error'.
     *
     * @return string[]  in LEVELS order
     */
    public static function levels(PDO $conn, string $job): array
    {
        $s = self::settings($conn);
        $own = $s['per_job'][$job] ?? null;
        $chosen = is_array($own) ? $own : $s['levels'];
        $chosen[] = 'error';
        return array_values(array_intersect(self::LEVELS, $chosen));
    }

    /**
     * The settings, read once per process. Missing or unreadable = the defaults.
     *
     * @return array{files:bool, output:bool, levels:string[], per_job:array<string,string[]>, keep_days:int, max_mb:int}
     */
    public static function settings(PDO $conn): array
    {
        if (self::$settings !== null) return self::$settings;
        $files = jobSetting($conn, 'job_log_files');
        $levels = jobSetting($conn, 'job_log_levels');
        $perJob = [];
        try {
            foreach (jobHealthConfig($conn) as $k => $cfg) {
                if (isset($cfg['log_levels']) && is_array($cfg['log_levels'])) $perJob[$k] = self::cleanLevels($cfg['log_levels']);
            }
        } catch (Throwable) {
            // the defaults
        }
        $keep = (int)jobSetting($conn, 'job_log_keep_days');
        $max  = (int)jobSetting($conn, 'job_log_max_mb');
        return self::$settings = [
            'files'     => $files !== '0',
            'output'    => jobSetting($conn, 'job_log_output') === '1',
            'levels'    => $levels === '' ? self::DEFAULT_LEVELS : self::cleanLevels(explode(',', $levels)),
            'per_job'   => $perJob,
            'keep_days' => $keep >= 1 ? min(3650, $keep) : self::DEFAULT_KEEP_DAYS,
            'max_mb'    => $max >= 1 ? min(1048576, $max) : self::DEFAULT_MAX_MB,
        ];
    }

    /** Only known level names, in LEVELS order. */
    public static function cleanLevels(array $levels): array
    {
        return array_values(array_intersect(self::LEVELS, array_map('strval', $levels)));
    }

    /**
     * The folder logs go in: FREEITSM_LOG_DIR from the server side, else logs/ in the install.
     * Never a value from the database or a request (see the file comment).
     */
    public static function dir(): string
    {
        $env = getenv('FREEITSM_LOG_DIR');
        return is_string($env) && trim($env) !== '' ? rtrim(trim($env), '/\\') : appLogDir();
    }

    /** True when the folder came from FREEITSM_LOG_DIR (Reporting -> Settings says so). */
    public static function dirFromServer(): bool
    {
        $env = getenv('FREEITSM_LOG_DIR');
        return is_string($env) && trim($env) !== '';
    }

    /**
     * A run's log file.
     *
     * @param string $job  a job key - refused unless it is a plain key (letters, digits, _ -)
     * @param bool $create  make the folders (protected) first
     * @return ?string  null for a key that could escape the folder
     */
    public static function path(string $job, int $runId, bool $create = false): ?string
    {
        if ($runId <= 0 || !preg_match('/^[a-z0-9_-]{1,40}$/i', $job)) return null;
        $base = self::dir();
        $dir = $base . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . $job;
        if ($create && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
            appLogProtect($base);   // the deny files go on the top folder; they cover everything below it
        }
        return $dir . DIRECTORY_SEPARATOR . $runId . '.log';
    }

    /** The job a run belongs to, from its row (for a run started in another process). */
    private static function jobOfRun(PDO $conn, int $runId): ?string
    {
        try {
            $s = $conn->prepare("SELECT job_key FROM job_runs WHERE id = ?");
            $s->execute([$runId]);
            $k = $s->fetchColumn();
            if ($k === false) return null;
            return self::$jobs[$runId] = (string)$k;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Reads a run's lines from a byte offset - the viewer's first load and each Follow live poll.
     *
     * @param int $from  the byte offset the previous read ended at (0: the start)
     * @param int $maxBytes  read at most this much at once
     * @return array{exists:bool, lines:array<int,array{t:string,level:string,msg:string}>, next:int, size:int}
     */
    public static function read(string $job, int $runId, int $from = 0, int $maxBytes = 1048576): array
    {
        $path = self::path($job, $runId);
        $out = ['exists' => false, 'lines' => [], 'next' => max(0, $from), 'size' => 0];
        if ($path === null || !is_file($path)) return $out;
        $out['exists'] = true;
        clearstatcache(true, $path);   // TRAP: PHP caches filesize() per process - a second read in one process would miss new lines
        $size = (int)@filesize($path);
        $out['size'] = $size;
        if ($from >= $size) { $out['next'] = $size; return $out; }
        $fh = @fopen($path, 'rb');
        if (!$fh) return $out;
        fseek($fh, max(0, $from));
        $chunk = (string)fread($fh, $maxBytes);
        fclose($fh);
        // Only whole lines: a line being written right now is read on the next poll.
        $end = strrpos($chunk, "\n");
        if ($end === false) return $out;
        $chunk = substr($chunk, 0, $end + 1);
        $out['next'] = $from + strlen($chunk);
        foreach (explode("\n", rtrim($chunk, "\n")) as $l) {
            $p = explode("\t", $l, 3);
            if (count($p) === 3) $out['lines'][] = ['t' => $p[0], 'level' => in_array($p[1], self::LEVELS, true) ? $p[1] : 'info', 'msg' => $p[2]];
            else $out['lines'][] = ['t' => '', 'level' => 'info', 'msg' => $l];
        }
        return $out;
    }

    /**
     * Retention: deletes run logs older than keep_days, then the oldest until the folder is
     * under max_mb. Called now and then from JobRun::finish(), so it runs on every install
     * without logrotate.
     *
     * @return int  files deleted
     */
    public static function prune(PDO $conn): int
    {
        $deleted = 0;
        try {
            $s = self::settings($conn);
            $root = self::dir() . DIRECTORY_SEPARATOR . 'jobs';
            if (!is_dir($root)) return 0;
            $files = [];
            foreach (glob($root . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.log') ?: [] as $f) {
                $files[] = ['path' => $f, 'mtime' => (int)@filemtime($f), 'size' => (int)@filesize($f)];
            }
            $cutoff = time() - $s['keep_days'] * 86400;
            usort($files, fn($a, $b) => $a['mtime'] <=> $b['mtime']);   // oldest first
            $total = array_sum(array_column($files, 'size'));
            $limit = $s['max_mb'] * 1048576;
            foreach ($files as $f) {
                if ($f['mtime'] >= $cutoff && $total <= $limit) break;
                if (@unlink($f['path'])) { $deleted++; $total -= $f['size']; }
            }
        } catch (Throwable) {
            // never break the job
        }
        return $deleted;
    }
}
