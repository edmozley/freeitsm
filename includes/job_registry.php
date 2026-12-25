<?php
/**
 * The background job registry (#182) - every scheduled job FreeITSM has, and what is expected of it.
 *
 * ONE list, read by the run recorder (includes/job_runs.php), the health check
 * (includes/job_health.php), the Background jobs tab and the REST health address.
 * A new background job is not finished until it is here AND calls JobRun - the
 * health page can only judge jobs it knows about.
 *
 * Per job:
 *   name_key / affects_key  i18n keys (reporting namespace): its name, and what stops without it
 *   command                 how it is scheduled, as Scheduled-Tasks documents it
 *   web                     whether it also has a token web address (otherwise command line only)
 *   interval                expected minutes between scheduled runs (an administrator can change it)
 *   grace                   minutes of slack before a late run is called overdue
 *   max_runtime             minutes after which a run still marked running is stuck
 *   needed                  fn(PDO): bool - the SAME test the feature uses; false = "Not needed"
 *   sources                 fn(PDO): array of source keys that still exist, or absent when the job has
 *                           none - a failing source that no longer exists stops counting (it is no longer
 *                           expected), which is the "explicit change" Dr4inder asked for
 *   details                 fn(PDO $conn, array $run): array{total:int, items:list<{label,message}>} -
 *                           optional: what failed inside one run (a device, a mailbox message), shown
 *                           as "Failed items" in the run's window. Read from the job's own tables, NOT
 *                           written as sources (health would keep every item that ever failed
 *                           "failing"). Call it through jobRunDetails(). Job-Logs-Design, Stage 1.
 *
 * TRAP: every `needed` and `sources` callable must survive a missing table - an
 * install part-way through an upgrade still opens the health page - AND must NOT
 * survive any other failure. jobNeedOne(), jobSourceKeys() and jobSettingStrict()
 * draw that line for you; use them.
 *
 * 🔴 A FAILED LOOKUP IS NOT AN ANSWER (#182, Dr4inder's review). These used to turn
 * every error into false / empty, so a database that could not be read made every
 * job "Not needed" and the health address said healthy - a monitor stayed green
 * through exactly the failure it is there to catch. Only a table that does not
 * exist (SQLSTATE 42S02: the feature has never been set up here) is an answer;
 * anything else throws JobHealthUnknown and the job's status is "unknown", which
 * counts as unhealthy.
 */

/** The auth_providers rows directory_sync imports from: LDAP, CardDAV, and OIDC providers whose issuer is Microsoft Entra ID. */
const JOB_DSYNC_PROTOCOLS = "(protocol IN ('ldap','carddav') OR (protocol = 'oidc' AND (issuer_url LIKE 'https://login.microsoftonline.%'"
                          . " OR issuer_url LIKE 'https://login.chinacloudapi.cn/%' OR issuer_url LIKE 'https://sts.windows.net/%')))";

/**
 * What failed inside one run - the job's `details` reader - or null when the job has none.
 * A table that does not exist (the feature never set up) is "nothing failed"; any other
 * failure is logged and returned as an error the window shows, never as an empty list
 * (an empty list would say "nothing failed" when it could not be read).
 *
 * @return ?array{total:int, items:list<array{label:string,message:string}>, error?:bool}
 */
function jobRunDetails(PDO $conn, array $run): ?array
{
    $def = jobRegistry()[$run['job_key'] ?? ''] ?? null;
    if (!$def || !isset($def['details'])) return null;
    try {
        return ($def['details'])($conn, $run);
    } catch (Throwable $e) {
        if (jobLookupMissingTable($e)) return ['total' => 0, 'items' => []];
        error_log('job details (' . $run['job_key'] . '): ' . $e->getMessage());
        return ['total' => 0, 'items' => [], 'error' => true];
    }
}

/** A lookup the health check could not make. The job's status becomes "unknown". */
class JobHealthUnknown extends RuntimeException {}

/** Is this failure "the table is not there" (the feature never set up) rather than a read that failed? */
function jobLookupMissingTable(Throwable $e): bool
{
    return $e instanceof PDOException && (string)$e->getCode() === '42S02';
}

/** True when the query returns a row; false when it returns none or its table does not exist. Throws on any other failure. */
function jobNeedOne(PDO $conn, string $sql, array $args = []): bool
{
    try {
        $s = $conn->prepare($sql);
        $s->execute($args);
        return (bool)$s->fetchColumn();
    } catch (Throwable $e) {
        if (jobLookupMissingTable($e)) return false;
        throw new JobHealthUnknown('requirement', 0, $e);
    }
}

/** True while offline copies of Files are on the server (Files -> Make available offline). */
function jobOfflineCopiesLeft(PDO $conn): bool
{
    try {
        require_once __DIR__ . '/files/offline.php';
        return filesOfflineHasAnyCopy($conn);
    } catch (Throwable $e) {
        throw new JobHealthUnknown('requirement', 0, $e);
    }
}

/** The source keys a query returns, prefixed; empty when its table does not exist. Throws on any other failure. */
function jobSourceKeys(PDO $conn, string $prefix, string $sql): array
{
    try {
        return array_map(fn($id) => $prefix . $id, $conn->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        if (jobLookupMissingTable($e)) return [];
        throw new JobHealthUnknown('sources', 0, $e);
    }
}

/** A system_settings value, or '' when unset. Throws when it cannot be read - for the health check. */
function jobSettingStrict(PDO $conn, string $key): string
{
    try {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false || $v === null ? '' : (string)$v;
    } catch (Throwable $e) {
        if (jobLookupMissingTable($e)) return '';
        throw new JobHealthUnknown('setting', 0, $e);
    }
}

/**
 * Intune is set up enough to sync (#342): a tenant, a client id and a client secret -
 * what intuneGetSettings() needs before it will run.
 */
function jobIntuneConfigured(PDO $conn): bool
{
    foreach (['intune_tenant_id', 'intune_client_id', 'intune_client_secret'] as $k) {
        if (trim(jobSettingStrict($conn, $k)) === '') return false;
    }
    return true;
}

/** A system_settings value, or '' when unset or unreadable. */
function jobSetting(PDO $conn, string $key): string
{
    try {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false || $v === null ? '' : (string)$v;
    } catch (Throwable) {
        return '';
    }
}

function jobRegistry(): array
{
    static $jobs = null;
    if ($jobs !== null) return $jobs;

    $jobs = [
        'sla_breach' => [
            'command' => 'php cron/sla_breach_check.php', 'web' => true,
            'interval' => 5, 'grace' => 10, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'sla_enforce_from') !== '',
        ],
        'webhook_deliveries' => [
            'command' => 'php cron/webhook_deliveries.php', 'web' => true,
            'interval' => 1, 'grace' => 5, 'max_runtime' => 5,
            // A workflow that can send one, or something already queued.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM workflows WHERE is_active = 1 AND actions LIKE '%send_webhook%' LIMIT 1")
                                     || jobNeedOne($c, "SELECT 1 FROM webhook_deliveries WHERE status IN ('pending','delivering','failed') LIMIT 1"),
        ],
        'workflow_scheduled' => [
            'command' => 'php cron/workflow_scheduled.php', 'web' => true,
            'interval' => 5, 'grace' => 60, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM workflows WHERE is_active = 1 AND trigger_event IN ('contract.expiring','contract.notice_due','asset.warranty_expiring','ticket.waiting') LIMIT 1")
                                     || jobNeedOne($c, "SELECT 1 FROM status_planned WHERE state = 'scheduled' LIMIT 1")
                                     || jobNeedOne($c, "SELECT 1 FROM projects LIMIT 1")
                                     // GH #570: a contract that renews itself or has a worked-out notice date.
                                     || (function () use ($c) { require_once __DIR__ . '/contracts/notice.php';
                                            return contractNoticeReady($c) && jobNeedOne($c, "SELECT 1 FROM contracts WHERE is_active = 1 AND (term_type = 'auto' OR notice_date_override = 0) LIMIT 1"); })(),
            // Its parts, each its own source so one failing part is named.
            'sources' => fn(PDO $c) => ['part:tickets_waiting', 'part:expiries', 'part:contract_terms', 'part:contract_notice', 'part:planned_maintenance', 'part:projects'],
        ],
        'integration_poll' => [
            'command' => 'php cron/integration_poll.php', 'web' => true,
            'interval' => 5, 'grace' => 15, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM integration_connections WHERE is_active = 1 LIMIT 1"),
            'sources' => fn(PDO $c) => jobSourceKeys($c, 'connection:', "SELECT id FROM integration_connections WHERE is_active = 1"),
        ],
        // GH #301: surveys held back by Tickets -> Settings -> CSAT -> "Delay before sending".
        'csat_delayed' => [
            'command' => 'php cron/csat_delayed.php', 'web' => true,
            'interval' => 5, 'grace' => 30, 'max_runtime' => 10,
            // Needed while a delay is set on "auto", while any survey is still queued,
            // or while the optional reminder is on.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM csat_queue LIMIT 1")
                                     || (jobSettingStrict($c, 'csat_mode') === 'auto' && (int)jobSettingStrict($c, 'csat_delay_minutes') > 0)
                                     || (jobSettingStrict($c, 'csat_mode') !== 'off' && jobSettingStrict($c, 'csat_reminder') === '1'),
        ],
        // GH #287: the API activity log's tidy-up - delete, or zip then delete, what is
        // older than System -> API -> Activity keeps. Needed once anything has been logged.
        'api_log_tidy' => [
            'command' => 'php cron/api_log_tidy.php', 'web' => true,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 30,
            // GH #416 / #417: it also deletes expired REST uploads, so an upload is reason enough.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM api_request_log LIMIT 1")
                                     || jobNeedOne($c, "SELECT 1 FROM api_uploads LIMIT 1"),
        ],
        // The AI activity log's tidy-up (includes/ai_activity.php): old rows, stored prompts
        // past their days (all of them once the setting is off), old JSON-line files.
        'ai_activity_tidy' => [
            'command' => 'php cron/ai_activity_tidy.php', 'web' => true,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 30,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM ai_activity_log LIMIT 1"),
        ],
        'task_recurrence' => [
            'command' => 'php cron/task_recurrence.php', 'web' => true,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 10,
            // Only a FIXED SCHEDULE needs it: a repeat on completion makes its next one in the request that completed it.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM task_recurrences WHERE is_active = 1 AND mode = 'schedule' LIMIT 1"),
        ],
        'attachment_extract' => [
            'command' => 'php cron/attachment_extract.php', 'web' => true,
            'interval' => 5, 'grace' => 30, 'max_runtime' => 15,
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'attachment_extract_cron') === '1'
                                     && jobNeedOne($c, "SELECT 1 FROM system_settings WHERE setting_key = 'tika_url' AND setting_value <> '' LIMIT 1"),
        ],
        'calendar_sync_pull' => [
            'command' => 'php cron/calendar_sync_pull.php', 'web' => true,
            'interval' => 5, 'grace' => 15, 'max_runtime' => 10,
            // Only two-way sync reads calendars back. An install that only hands out
            // subscription links has nothing to pull.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM calendar_enrolments WHERE mode = 'push' LIMIT 1"),
            'sources' => fn(PDO $c) => jobSourceKeys($c, 'analyst:', "SELECT analyst_id FROM calendar_enrolments WHERE mode = 'push'"),
        ],
        'domains' => [
            'command' => 'php cron/domains.php', 'web' => true,
            'interval' => 60, 'grace' => 120, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM domains WHERE monitoring_enabled = 1 LIMIT 1"),
        ],
        // Moving Files' stored bytes to a new location (Files -> Settings -> Storage).
        // Only needed while a move is running; each run works for up to 8 minutes.
        // GH #303: keep only the newest N versions of each file (Files -> Settings -> Versions).
        'files_versions_tidy' => [
            'command' => 'php cron/files_versions_tidy.php', 'web' => false,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 30,
            'needed'  => fn(PDO $c) => (int)jobSettingStrict($c, 'files_keep_versions') > 0,
        ],
        // 5.3.0: emailed reports' download links - delete the files of expired and
        // revoked links, and old rows (includes/report_downloads.php).
        'report_downloads_tidy' => [
            'command' => 'php cron/report_downloads_tidy.php', 'web' => false,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM report_downloads WHERE file_deleted_at IS NULL LIMIT 1"),
        ],
        'storage_migrate' => [
            'command' => 'php cron/storage_migrate.php', 'web' => false,
            'interval' => 1, 'grace' => 10, 'max_runtime' => 15,
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'files_storage_previous') !== '',
        ],
        // The Files recycle bin: deletes for good what has been in the bin longer than
        // Files -> Settings -> Recycle bin allows, and retries stored bytes whose
        // deletion found storage unreachable. Never needed until that tab is saved.
        'files_recycle_purge' => [
            'command' => 'php cron/files_recycle_purge.php', 'web' => false,
            'interval' => 60, 'grace' => 180, 'max_runtime' => 15,
            'needed'  => fn(PDO $c) => (int)jobSettingStrict($c, 'files_recycle_bin_days') > 0
                                     || jobNeedOne($c, "SELECT 1 FROM files_purge_pending LIMIT 1"),
        ],
        // Files offline copies: makes the server copies "Make available offline" asks for,
        // removes those nothing covers. Needed while something is marked, while copies are
        // recorded or left on disk, or while an old storage folder (proved to be another
        // place) still holds copies to delete.
        'files_offline_sync' => [
            'command' => 'php cron/files_offline_sync.php', 'web' => false,
            'interval' => 5, 'grace' => 15, 'max_runtime' => 15,
            // Marks only matter while Files is (or is moving) in S3; copies left are tidied whatever.
            'needed'  => fn(PDO $c) => (jobNeedOne($c, "SELECT 1 FROM files_offline LIMIT 1")
                                        && (jobSettingStrict($c, 'files_storage_driver') === 's3' || jobSettingStrict($c, 'files_storage_previous') !== ''))
                                     || jobNeedOne($c, "SELECT 1 FROM files_offline_copies LIMIT 1")
                                     || str_contains(jobSettingStrict($c, 'files_offline_old_roots'), '"proven":true')
                                     || jobOfflineCopiesLeft($c),
        ],
        // GH #469: one reminder per article owner when reviews are due (Knowledge -> Settings -> Reviews).
        'knowledge_review_reminders' => [
            'command' => 'php cron/knowledge_review_reminders.php', 'web' => false,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 5,
            'needed'  => fn(PDO $c) => in_array(jobSettingStrict($c, 'knowledge_review_reminders'), ['daily', 'weekly'], true),
        ],
        // #605 follow-up: describe the pictures in public articles with the optional
        // picture-description model (Knowledge -> Settings -> AI). Needed once one is set up.
        'knowledge_picture_descriptions' => [
            'command' => 'php cron/knowledge_picture_descriptions.php', 'web' => false,
            'interval' => 30, 'grace' => 60, 'max_runtime' => 15,
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'knowledge_vision_api_key') !== ''
                                       || jobSettingStrict($c, 'knowledge_vision_compatible_base_url') !== '',
        ],
        // Discussion #548: Starters & leavers cases whose steps are all finished - the
        // jml.steps_finished trigger and a template's "mark the case done". Most are caught
        // the moment the last step closes (WorkflowEngine::dispatch); this catches the rest.
        // Needed once a template has the tick or a workflow listens for the trigger.
        'starters_finished' => [
            'command' => 'php cron/starters_finished.php', 'web' => false,
            'interval' => 15, 'grace' => 45, 'max_runtime' => 5,
            'needed'  => function (PDO $c) {
                try {
                    return (bool)$c->query("SELECT 1 FROM jml_templates WHERE auto_done = 1 LIMIT 1")->fetchColumn()
                        || (bool)$c->query("SELECT 1 FROM workflows WHERE is_active = 1 AND trigger_event = 'jml.steps_finished' LIMIT 1")->fetchColumn();
                } catch (Throwable $e) {
                    return false;   // before Database Verification
                }
            },
        ],
        // Major incidents stage 3: the "update due" bell. Needed only while a major incident is
        // active - an install that never declares one never runs it.
        'major_incident_updates' => [
            'command' => 'php cron/major_incident_updates.php', 'web' => true,
            'interval' => 5, 'grace' => 15, 'max_runtime' => 5,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM major_incidents WHERE status = 'active' LIMIT 1"),
        ],
        // Major incidents stage 6: the signals that suggest one. Needed while a signal is on - a
        // Service Status major outage suggests by default (the setting unset), so: unless both are off.
        'major_incident_signals' => [
            'command' => 'php cron/major_incident_signals.php', 'web' => true,
            'interval' => 5, 'grace' => 15, 'max_runtime' => 5,
            'needed'  => function (PDO $c) {
                try { $c->query("SELECT 1 FROM major_incident_suggestions LIMIT 0"); } catch (Throwable $e) { return false; }   // before Database Verification
                return jobSettingStrict($c, 'mi_signal_status_outage') !== 'off' || in_array(jobSettingStrict($c, 'mi_signal_cmdb_cluster'), ['suggest', 'declare'], true);
            },
        ],
        'lms_reminders' => [
            'command' => 'php cron/lms_reminders.php', 'web' => true,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 10,
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'lms_reminders_enabled') === '1',
        ],
        // Access reviews (Access-Module-Design): start reviews for due services, finish ones whose
        // removals happened, and the emails. Needed while reviews start by themselves or any is open.
        'access_reviews' => [
            'command' => 'php cron/access_reviews.php', 'web' => false,
            'interval' => 1440, 'grace' => 360, 'max_runtime' => 10,
            // Stage 4: also needed while any access has an end date - it removes it on the day.
            'needed'  => fn(PDO $c) => jobSettingStrict($c, 'access_reviews_enabled') === '1'
                                       || jobNeedOne($c, "SELECT 1 FROM access_review_items WHERE state = 'open' LIMIT 1")
                                       || jobNeedOne($c, "SELECT 1 FROM access_grants WHERE expires_at IS NOT NULL AND state IN ('active', 'adding') LIMIT 1"),
        ],
        'proxmox_sync' => [
            'command' => 'php cron/proxmox_sync.php', 'web' => false,
            'interval' => 15, 'grace' => 30, 'max_runtime' => 30,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM proxmox_connections WHERE is_active = 1 LIMIT 1"),
            'sources' => fn(PDO $c) => jobSourceKeys($c, 'server:', "SELECT id FROM proxmox_connections WHERE is_active = 1"),
        ],
        // Intune (#342): the device sync and the software sync ran only from the
        // buttons on the Intune page (now System -> Integrations -> Microsoft 365 -> Intune). Two jobs, so each has its own
        // schedule: devices are cheap, software is one Graph call per device.
        'intune_sync' => [
            'command' => 'php cron/intune_sync.php', 'web' => false,
            'interval' => 360, 'grace' => 360, 'max_runtime' => 60,
            'needed'  => fn(PDO $c) => jobIntuneConfigured($c),
        ],
        'intune_app_sync' => [
            'command' => 'php cron/intune_app_sync.php', 'web' => false,
            'interval' => 1440, 'grace' => 720, 'max_runtime' => 120,
            'needed'  => fn(PDO $c) => jobIntuneConfigured($c),
            // Which devices failed in a run, and why (Job-Logs-Design, Stage 1).
            'details' => function (PDO $c, array $run) {
                require_once __DIR__ . '/intune.php';
                return intuneAppSyncRunFailures($c, $run);
            },
        ],
        // #296 review: tell the people who manage Hyper-V connections when a collector has
        // gone quiet or a cluster's storage cannot be read (VirtualEstateService::watch()).
        // A collector that stops sends nothing, so only a schedule can notice.
        'virt_watch' => [
            'command' => 'php cron/virt_watch.php', 'web' => false,
            'interval' => 60, 'grace' => 120, 'max_runtime' => 5,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM virt_connections WHERE is_active = 1 LIMIT 1"),
        ],
        'vcloud_sync' => [
            'command' => 'php cron/vcloud_sync.php', 'web' => false,
            'interval' => 15, 'grace' => 30, 'max_runtime' => 30,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM vcloud_connections WHERE is_active = 1 LIMIT 1"),
            'sources' => fn(PDO $c) => jobSourceKeys($c, 'server:', "SELECT id FROM vcloud_connections WHERE is_active = 1"),
        ],
        'documents_maintenance' => [
            'command' => 'php scripts/documents_maintenance.php --quiet', 'web' => false,
            'interval' => 5, 'grace' => 60, 'max_runtime' => 30,
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM documents LIMIT 1"),
            'sources' => fn(PDO $c) => ['part:extract', 'part:tidy'],
        ],
        'directory_sync' => [
            'command' => 'php cron/directory_sync.php --all --quiet', 'web' => false,
            'affects_key' => 'reporting.jobs.affects_directory_sync_entra',
            'interval' => 1440, 'grace' => 720, 'max_runtime' => 60,
            // An OIDC row is a source only when its issuer is Entra - the same
            // test as entraIsEntraIssuer() and cron/directory_sync.php --all.
            'needed'  => fn(PDO $c) => jobNeedOne($c, "SELECT 1 FROM auth_providers WHERE enabled = 1 AND sync_enabled = 1 AND " . JOB_DSYNC_PROTOCOLS . " LIMIT 1"),
            'sources' => fn(PDO $c) => jobSourceKeys($c, 'provider:', "SELECT id FROM auth_providers WHERE enabled = 1 AND sync_enabled = 1 AND " . JOB_DSYNC_PROTOCOLS),
        ],
    ];
    // GH #217. A job whose module is switched off for the install is not needed:
    // it skips by design, and health must not call that overdue.
    $jobModules = [
        'lms_reminders' => 'lms', 'access_reviews' => 'access', 'knowledge_review_reminders' => 'knowledge', 'knowledge_picture_descriptions' => 'knowledge', 'starters_finished' => 'starters', 'domains' => 'domains', 'task_recurrence' => 'tasks',
        'webhook_deliveries' => 'workflow', 'proxmox_sync' => 'assets', 'vcloud_sync' => 'assets',
        'intune_sync' => 'assets', 'intune_app_sync' => 'assets', 'virt_watch' => 'assets',
        'sla_breach' => 'sla',   // a Tickets feature (slice 2)
        'csat_delayed' => 'csat',   // GH #301
    ];
    foreach ($jobs as $k => &$j) {
        $j['key']         = $k;
        $j['name_key']    = 'reporting.jobs.name_' . $k;
        // A job may name its own: the English of a key never changes, so a job that
        // came to do more takes a new one (directory_sync, once it imported Entra too).
        $j['affects_key'] = $j['affects_key'] ?? 'reporting.jobs.affects_' . $k;
        if (isset($jobModules[$k])) {
            $needed = $j['needed'];
            $module = $jobModules[$k];
            $j['needed'] = fn(PDO $c) => moduleIsEnabled($c, $module) && $needed($c);
        }
    }
    unset($j);
    return $jobs;
}

/**
 * Every job health judges: the scheduled jobs above, plus one entry per active PUSHED source
 * (GH #199) - a Hyper-V connection whose collector should have reported by now. A pushed
 * source has no command for FreeITSM to run; it is healthy when its reports arrive on time,
 * so each entry carries its own interval and grace from the connection, its own name, and
 * 'pushed' => true. Its runs are recorded with trigger 'push' when a report arrives
 * (VirtualEstateService::submit()), and the freshness rule counts those as scheduled runs.
 *
 * TRAP: anything that lists or looks up jobs must use this, not jobRegistry(), or a pushed
 *   connection is invisible on System -> Background jobs and in the REST health address.
 *
 * @return array<string,array> keyed by job, the scheduled ones first
 */
function jobRegistryAll(PDO $conn): array
{
    $jobs = jobRegistry();
    // GH #217. Hyper-V collectors report into Assets; with Assets switched off they
    // are refused, so they are not jobs to judge.
    if (!moduleIsEnabled($conn, 'assets')) return $jobs;
    try {
        $rows = $conn->query("SELECT id, name, expected_interval_minutes, grace_minutes FROM virt_connections WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        if (jobLookupMissingTable($e)) return $jobs;   // the virtual estate has never been set up here
        throw new JobHealthUnknown('pushed sources', 0, $e);
    }
    foreach ($rows as $r) {
        $key = 'virt_push_' . (int)$r['id'];
        $jobs[$key] = [
            'key' => $key, 'pushed' => true, 'connection_id' => (int)$r['id'],
            'name' => 'Hyper-V reports: ' . $r['name'],
            'affects' => 'What Assets -> Servers shows for this estate goes stale, and nothing marks VMs that have gone.',
            'name_key' => 'reporting.jobs.name_virt_push', 'affects_key' => 'reporting.jobs.affects_virt_push',
            'name_params' => ['name' => $r['name']],
            'command' => 'scripts/Invoke-HyperVInventory.ps1 (a scheduled task on your Windows management server)', 'web' => false,
            'interval' => max(1, (int)$r['expected_interval_minutes']), 'grace' => max(0, (int)$r['grace_minutes']), 'max_runtime' => 5,
            'needed' => fn(PDO $c) => true,   // listed only while the connection is switched on
        ];
    }
    return $jobs;
}

/**
 * The administrator's changes to the defaults: per job, an interval in minutes and whether it is
 * "not used here". Stored as one JSON setting, job_health_config.
 *
 * @return array<string,array{interval?:int,not_used?:bool,not_used_by?:string,not_used_at?:string}>
 */
function jobHealthConfig(PDO $conn, bool $strict = false): array
{
    // Strict for the health check: whether a job is "not used here", and its interval,
    // are part of the verdict - a failed read must not pass for "no changes".
    $raw = $strict ? jobSettingStrict($conn, 'job_health_config') : jobSetting($conn, 'job_health_config');
    $cfg = $raw !== '' ? json_decode($raw, true) : null;
    return is_array($cfg) ? $cfg : [];
}

/** Months of run history kept (not counting skipped runs, which go after 30 days). 13 by default; 1 to 60. */
function jobHealthRetentionMonths(PDO $conn): int
{
    $v = (int)jobSetting($conn, 'job_runs_retention_months');
    return $v >= 1 ? min(60, $v) : 13;
}
