<?php
/**
 * Verbose import logs - Reporting -> Logs -> Imports (GH #557, asked for by Ed 17 Dec 2026).
 *
 * WHAT
 * ----
 * With "Log every import in detail" on (Reporting -> Settings -> Imports), each spreadsheet
 * upload to an import (System -> Cost centres, System -> Accounts) writes one run and a line
 * for every step:
 *
 *   file      what the browser sent: the name, the type it said, the size, when the file was
 *             last saved on the person's computer (the browser's lastModified)
 *   server    where PHP put it (the temporary path and the upload folder), that it is a real
 *             upload, its size on disk and its SHA-256 fingerprint - two uploads with the same
 *             fingerprint are the same bytes, whatever the file is called
 *   workbook  for .xlsx: the sheets, which one was read, and the date and person Excel stamped
 *             into it when it was saved; that it was read in memory with no copy written
 *   columns   each heading in the file: which column it was recognised as, or ignored; the
 *             columns the import knows that the file does not have
 *   row       every row under the headings: skipped (empty), created, updated (and which
 *             fields), unchanged or refused (and why) - with the values that were read
 *   end       the outcome, and that the temporary file was deleted and is gone
 *
 * WHY
 * ---
 * "I uploaded the fixed file and it still used the old one" (#557) cannot be answered from the
 * screen. The log says which bytes arrived, what was read from them, and what happened to each
 * row - and that nothing was kept from one upload to the next.
 *
 * RULES
 * -----
 * - Off by default. When off, ImportLog::start() returns null and nothing is written.
 * - Who may read it: administrators (the imports themselves are administrators only).
 * - Kept for the number of days set beside the switch (default 30); older runs are deleted
 *   when a new one is written.
 * - Logging never breaks an import: a failure to write the log goes to the PHP error log.
 * - TRAP: the values read from a row are stored as they were read (emails included). That is
 *   the point of a verbose log, and why it is off by default and administrators only.
 *
 * @wiki Import-Logs
 */

const IMPORT_LOG_DEFAULT_KEEP_DAYS = 30;
const IMPORT_LOG_MAX_LINES = 20000;          // a run's lines stop here (the end line still comes)

/** Is verbose import logging on, and for how many days are runs kept? */
function importLogSettings(PDO $conn): array
{
    $out = ['on' => false, 'keep_days' => IMPORT_LOG_DEFAULT_KEEP_DAYS];
    try {
        $st = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('import_log_verbose', 'import_log_keep_days')");
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            if ($k === 'import_log_verbose') $out['on'] = $v === '1';
            if ($k === 'import_log_keep_days' && (int)$v >= 1) $out['keep_days'] = min(3650, (int)$v);
        }
    } catch (Throwable $e) {
        error_log('import_log settings: ' . $e->getMessage());
    }
    return $out;
}

/** May this analyst read import logs, or change the switch? Administrators, as for the imports. */
function importLogMayView(PDO $conn, int $analystId): bool
{
    if ($analystId <= 0) return false;
    require_once __DIR__ . '/rbac.php';
    return analystIsAdmin($conn, $analystId);
}

/** Is the schema there (before Database Verification has run, it may not be)? */
function importLogReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT 1 FROM import_log_lines LIMIT 0');
        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * One import run being logged. Lines are kept in memory and written once, at finish().
 */
class ImportLog
{
    private PDO $conn;
    private array $run;
    private array $lines = [];
    private float $t0;
    private bool $truncated = false;
    private ?string $tmp = null;
    private bool $done = false;

    /**
     * Start logging an import, or null when logging is off (or the tables are not there yet).
     *
     * @param string $kind  'cost_centres' | 'accounts'
     * @param bool $apply   true for Import, false for Preview
     */
    public static function start(PDO $conn, string $kind, bool $apply, int $tenantId, int $analystId): ?ImportLog
    {
        if (!importLogReady($conn) || !importLogSettings($conn)['on']) return null;
        $log = new ImportLog();
        $log->conn = $conn;
        $log->t0 = microtime(true);
        $log->run = [
            'kind' => $kind, 'mode' => $apply ? 'import' : 'preview', 'tenant_id' => $tenantId ?: null,
            'analyst_id' => $analystId ?: null, 'started' => gmdate('Y-m-d H:i:s'),
            'file_name' => null, 'file_type' => null, 'file_size' => null, 'file_modified' => null,
            'file_sha256' => null, 'row_count' => null,
        ];
        return $log;
    }

    /** Add a line. $step: file | server | workbook | columns | row | end. */
    public function line(string $step, string $outcome, string $message, ?int $lineNo = null, array $detail = []): void
    {
        if (count($this->lines) >= IMPORT_LOG_MAX_LINES && $step !== 'end') { $this->truncated = true; return; }
        $this->lines[] = [$step, $outcome, mb_substr($message, 0, 1000), $lineNo, $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                          (int)round((microtime(true) - $this->t0) * 1000)];
    }

    /**
     * The upload: what the browser said about it, and where it is on this server.
     *
     * @param array $f  the $_FILES entry
     * @param mixed $clientModified  the browser's lastModified for the file, in milliseconds (or null)
     */
    public function upload(array $f, $clientModified): void
    {
        $name = (string)($f['name'] ?? '');
        $this->run['file_name'] = mb_substr($name, 0, 255);
        $this->run['file_type'] = mb_substr((string)($f['type'] ?? ''), 0, 100);
        $this->run['file_size'] = isset($f['size']) ? (int)$f['size'] : null;
        $ms = is_numeric($clientModified) ? (float)$clientModified : 0;
        if ($ms > 0) $this->run['file_modified'] = gmdate('Y-m-d H:i:s', (int)floor($ms / 1000));
        $this->line('file', 'info', 'Received "' . $name . '"', null, [
            'name' => $name, 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'type_from_browser' => $f['type'] ?? '', 'size_bytes' => $this->run['file_size'],
            'last_saved_on_their_computer' => $this->run['file_modified'] ? $this->run['file_modified'] . ' UTC' : 'not sent',
            'upload_error_code' => $f['error'] ?? null,
        ]);

        $tmp = (string)($f['tmp_name'] ?? '');
        $this->tmp = $tmp !== '' ? $tmp : null;
        $dir = ini_get('upload_tmp_dir') ?: sys_get_temp_dir();
        $real = $tmp !== '' && is_uploaded_file($tmp);
        $detail = [
            'temporary_file' => $tmp, 'upload_folder' => $dir,
            'upload_folder_from' => ini_get('upload_tmp_dir') ? 'php.ini upload_tmp_dir' : 'the system temp folder',
            'is_a_real_upload' => $real,
        ];
        if ($real) {
            $detail['size_on_disk_bytes'] = @filesize($tmp);
            $detail['sha256'] = @hash_file('sha256', $tmp) ?: null;
            $this->run['file_sha256'] = $detail['sha256'];
        }
        $this->line('server', $real ? 'info' : 'error', $real
            ? 'Stored by PHP as ' . $tmp . ' (' . $detail['size_on_disk_bytes'] . ' bytes, SHA-256 ' . substr((string)$detail['sha256'], 0, 16) . '...)'
            : 'No uploaded file arrived', null, $detail);
    }

    /** How the file was read: for a workbook, its sheets, which was read, and Excel's own stamp. */
    public function workbook(string $path, string $name, int $rowsRead): void
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $detail = ['format' => $ext, 'rows_read_including_headings' => $rowsRead,
                   'how' => 'read into memory and unpacked there - no copy written anywhere'];
        if ($ext === 'xlsx' && function_exists('spreadsheetZipOpen')) {
            try {
                $zip = spreadsheetZipOpen($path);
                $wb = spreadsheetXml(spreadsheetZipGet($zip, 'xl/workbook.xml'));
                // GH #557: the same choice the import made - spreadsheetChooseSheet().
                $pick = spreadsheetChooseSheet($wb);
                $detail['sheets'] = array_map(fn($x) => $x['name'] . ($x['hidden'] ? ' (hidden)' : ''), $pick['sheets']);
                $detail['sheet_read'] = $pick['name'] !== '' ? $pick['name'] : 'sheet1';
                $detail['sheet_chosen_because'] = $pick['why'];
                $core = spreadsheetZipGet($zip, 'docProps/core.xml');
                if ($core && preg_match('#<dcterms:modified[^>]*>([^<]+)<#', $core, $m)) $detail['saved_by_excel_at'] = $m[1];
                if ($core && preg_match('#<cp:lastModifiedBy>([^<]*)<#', $core, $m)) $detail['last_saved_by'] = $m[1];
                if ($core && preg_match('#<dc:creator>([^<]*)<#', $core, $m)) $detail['created_by'] = $m[1];
            } catch (Throwable $e) {
                $detail['workbook_details'] = 'could not be read: ' . $e->getMessage();
            }
        }
        $this->run['row_count'] = max(0, $rowsRead - 1);
        $this->line('workbook', 'info', 'Read ' . $rowsRead . ' rows (' . max(0, $rowsRead - 1) . ' under the headings)'
            . (isset($detail['sheet_read']) ? ' from the sheet "' . $detail['sheet_read'] . '"' : ''), null, $detail);
    }

    /**
     * The heading row: each heading recognised as a column, or ignored; the known columns not in the file.
     *
     * @param array $headings  the first row as read
     * @param array $map       field => column index, as the import matched them
     * @param array $known     field => [recognised headings], the import's own list
     * @param array $required  fields the import cannot run without
     */
    public function columns(array $headings, array $map, array $known, array $required = ['code']): void
    {
        $byIndex = array_flip($map);
        $cols = [];
        foreach ($headings as $i => $h) $cols[] = ['column' => spreadsheetColName($i), 'heading' => (string)$h, 'read_as' => $byIndex[$i] ?? 'ignored'];
        $missing = array_values(array_diff(array_keys($known), array_keys($map)));
        $lacking = array_values(array_intersect($required, $missing));
        $this->line('columns', $lacking ? 'error' : 'ok', $lacking
            ? 'Missing required column: ' . implode(', ', $lacking)
            : 'Columns recognised: ' . implode(', ', array_keys($map)) . ($missing ? ' - not in this file (left as they are): ' . implode(', ', $missing) : ''),
            1, ['headings' => $cols, 'not_in_file' => $missing]);
    }

    /**
     * Every data row and what happened to it, from the rows as read and the import's report.
     *
     * @param array $rows    the rows sent to the import: each ['line' => n, field => value, ...]
     * @param array $report  what sync() returned: rows (plan), errors, counts, applied
     */
    public function rows(array $rows, array $report): void
    {
        $plan = []; $refused = [];
        foreach ($report['rows'] ?? [] as $p) if ($p['line'] !== null) $plan[(int)$p['line']] = $p;
        foreach ($report['errors'] ?? [] as $e) $refused[(int)($e['line'] ?? 0)][] = $e['message'];
        $verb = !empty($report['applied']) ? ['create' => 'Created', 'update' => 'Updated'] : ['create' => 'Would create', 'update' => 'Would update'];
        foreach ($rows as $r) {
            $n = (int)$r['line'];
            $values = $r; unset($values['line']);
            if (implode('', array_map('trim', array_map('strval', $values))) === '') {
                $this->line('row', 'skipped', 'Empty row - skipped', $n);
                continue;
            }
            if (isset($refused[$n])) { $this->line('row', 'refused', implode(' ', $refused[$n]), $n, $values); continue; }
            $p = $plan[$n] ?? null;
            if (!$p) { $this->line('row', 'skipped', 'Not used by the import', $n, $values); continue; }
            $msg = match ($p['action']) {
                'create' => $verb['create'] . ' ' . $p['code'],
                'update' => $verb['update'] . ' ' . $p['code'] . ': ' . implode(', ', $p['changes']),
                default  => 'Unchanged: ' . $p['code'],
            };
            $this->line('row', $p['action'], $msg, $n, $values);
        }
        foreach ($report['rows'] ?? [] as $p) {
            if ($p['line'] === null && $p['action'] === 'deactivate') {
                $this->line('row', 'deactivate', (!empty($report['applied']) ? 'Made inactive: ' : 'Would make inactive: ') . $p['code'] . ' (not in the file)');
            }
        }
        // Errors with no line of their own (a whole-file problem)
        foreach ($refused[0] ?? [] as $m) $this->line('row', 'refused', $m);
    }

    /** The end: the outcome, the temporary file deleted and checked gone, and the run written. */
    public function finish(string $outcome, string $summary, array $counts = []): void
    {
        if ($this->done) return;
        $this->done = true;
        if ($this->tmp !== null) {
            $was = is_file($this->tmp);
            if ($was) @unlink($this->tmp);
            clearstatcache();
            $gone = !is_file($this->tmp);
            $this->line('end', $gone ? 'ok' : 'error', $gone
                ? ($was ? 'Temporary file deleted: ' . $this->tmp . ' is gone' : 'Temporary file already gone: ' . $this->tmp)
                : 'Temporary file could NOT be deleted: ' . $this->tmp, null,
                ['temporary_file' => $this->tmp, 'existed_at_end' => $was, 'gone' => $gone,
                 'kept_between_preview_and_import' => 'nothing on the server - Import sends the file again']);
        }
        if ($this->truncated) $this->line('end', 'warn', 'Only the first ' . IMPORT_LOG_MAX_LINES . ' lines were kept');
        $ms = (int)round((microtime(true) - $this->t0) * 1000);
        $this->line('end', $outcome === 'failed' ? 'error' : ($outcome === 'refused' ? 'warn' : 'ok'), ucfirst($outcome) . ': ' . $summary . ' (' . $ms . ' ms)');
        try {
            $c = $this->conn;
            $c->beginTransaction();
            $r = $this->run;
            $c->prepare('INSERT INTO import_logs (kind, mode, outcome, tenant_id, analyst_id, started_datetime, finished_datetime, duration_ms,
                             file_name, file_type, file_size, file_modified, file_sha256, row_count, counts_json, summary)
                         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?, ?, ?, ?)')
              ->execute([$r['kind'], $r['mode'], $outcome, $r['tenant_id'], $r['analyst_id'], $r['started'], $ms,
                         $r['file_name'], $r['file_type'], $r['file_size'], $r['file_modified'], $r['file_sha256'], $r['row_count'],
                         $counts ? json_encode($counts) : null, mb_substr($summary, 0, 500)]);
            $id = (int)$c->lastInsertId();
            $ins = $c->prepare('INSERT INTO import_log_lines (log_id, seq, step, outcome, line_no, message, detail_json, at_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($this->lines as $i => [$step, $out, $msg, $line, $detail, $at]) $ins->execute([$id, $i + 1, $step, $out, $line, $msg, $detail, $at]);
            $c->commit();
            // Keep only the days asked for
            $days = importLogSettings($c)['keep_days'];
            $old = $c->prepare('SELECT id FROM import_logs WHERE started_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY');
            $old->execute([$days]);
            $ids = array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN));
            if ($ids) {
                $in = implode(',', $ids);
                $c->exec("DELETE FROM import_log_lines WHERE log_id IN ($in)");
                $c->exec("DELETE FROM import_logs WHERE id IN ($in)");
            }
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            error_log('import_log: could not write the log of a ' . $this->run['kind'] . ' import: ' . $e->getMessage());
        }
    }
}

/**
 * The end of an import request, logged or not: the temporary upload is deleted now (PHP would
 * at the end of the request anyway - doing it here is what lets the log prove it), and the run
 * is written when there is one.
 */
function importLogDone(?ImportLog $log, ?string $tmp, string $outcome, string $summary, array $counts = []): void
{
    if ($log) { $log->finish($outcome, $summary, $counts); return; }
    if ($tmp && is_file($tmp)) @unlink($tmp);
}

/** 0 -> "A", 26 -> "AA": the spreadsheet column a heading was in. */
function spreadsheetColName(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}
