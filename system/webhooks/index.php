<?php
/**
 * System — Webhooks.
 *
 * Admin view over the outbound-webhook delivery queue (webhook_deliveries):
 *   1. A prominent SETUP card that makes it unmistakable what has to be in place
 *      for webhooks to actually leave the building — chiefly the background
 *      delivery worker (cron/webhook_deliveries.php). We detect live whether that
 *      worker is running (webhook_cron_last_run) and show the exact command to
 *      schedule if not.
 *   2. An OVERVIEW dashboard — 7-day success rate / volume / avg delivery time /
 *      queued / dead-letter KPIs, a 14-day delivered-vs-failed volume chart, and
 *      top target endpoints + source workflows with per-row success rates. All
 *      computed server-side from webhook_deliveries on page load.
 *   3. The delivery log — every queued webhook, its full request payload, the
 *      full response from the endpoint, and a Replay button.
 *
 * Read/replay data comes from api/workflow/deliveries.php + deliveries_replay.php
 * (shared with the Workflows nav link, which points here).
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';   // settingsGetDecrypted() for the cron token
require_once '../../includes/theme.php';

$current_page = 'webhooks';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix  = '../../';
$translationNamespaces = ['common', 'system'];

$conn = connectToDatabase();

// --- Load the delivery-cron settings -------------------------------------
// ⚠️ Through settingsGetDecrypted(), not a bare SELECT. webhook_cron_token ends in
// _token, so isEncryptedSettingKey() covers it and Database Verify has encrypted it in
// place — a raw read put "ENC:…" into the copy-paste cron URL below, and the worker then
// answered 403 to an admin following our own instructions. The cron workers themselves
// were always fine; it was only this screen, which is why nothing logged an error.
$settings = settingsGetDecrypted($conn, [
    'webhook_cron_token', 'webhook_cron_last_run',
    'webhook_cron_min_interval_seconds', 'webhook_delivery_retention_days',
    'webhook_payload_retention_days',
]);
$cronToken     = $settings['webhook_cron_token'] ?? '';
$retentionDays = (int)($settings['webhook_delivery_retention_days'] ?? 30);

// Data protection: payload-body retention (distinct from the row retention above)
// and whether webhook credentials are actually being encrypted at rest.
require_once __DIR__ . '/../../includes/webhook_delivery.php';
$payloadRetention = webhookPayloadRetentionDays($conn);
$deliveryCfg      = webhookDeliverySettings($conn);

// The retry fact: the waits a delivery actually gets, from the backoff schedule
// and the attempts setting - one wait between each pair of tries.
$retryWaits = [];
for ($i = 1; $i < $deliveryCfg['max_attempts']; $i++) {
    $sec = webhookBackoffSeconds($i);
    $retryWaits[] = $sec >= 3600 ? ($sec / 3600) . 'h' : ($sec / 60) . 'm';
}
$encryptionOn     = webhookEncryptionAvailable();

// Age of the last cron run, computed in the DB so UTC comparison is exact.
$lastRun    = $settings['webhook_cron_last_run'] ?? null;
$lastRunAge = null; // seconds since last run, or null if never
if ($lastRun) {
    $ageStmt = $conn->prepare("SELECT TIMESTAMPDIFF(SECOND, ?, UTC_TIMESTAMP())");
    $ageStmt->execute([$lastRun]);
    $lastRunAge = (int)$ageStmt->fetchColumn();
}

// How many webhooks are waiting to go out right now.
$pendingCount = (int)$conn->query(
    "SELECT COUNT(*) FROM webhook_deliveries WHERE status IN ('pending','failed')"
)->fetchColumn();

// Worker health: cron runs every minute, so <3min = healthy, <15min = stale, else down.
if ($lastRunAge === null)      { $cronState = 'never'; }
elseif ($lastRunAge <= 180)    { $cronState = 'running'; }
elseif ($lastRunAge <= 900)    { $cronState = 'stale'; }
else                           { $cronState = 'down'; }

// --- Dashboard metrics ---------------------------------------------------
// One aggregate pass for the KPI strip (all-time + rolling windows). Booleans
// summed as 0/1; AVG latency is NULL when nothing has been delivered yet.
$m = $conn->query(
    "SELECT
        COUNT(*)                                                                      AS total_all,
        SUM(status='delivered')                                                       AS delivered_all,
        SUM(status IN ('pending','delivering'))                                        AS inflight_all,
        SUM(status='failed')                                                          AS retrying_all,
        SUM(status='dead')                                                            AS dead_all,
        SUM(created_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY)                       AS total_7d,
        SUM(status='delivered' AND created_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY)  AS delivered_7d,
        SUM(status='dead'      AND created_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY)  AS dead_7d,
        SUM(created_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR)                     AS total_24h,
        AVG(CASE WHEN status='delivered' AND delivered_datetime IS NOT NULL
                  AND created_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY
                 THEN TIMESTAMPDIFF(SECOND, created_datetime, delivered_datetime) END) AS avg_latency_7d
     FROM webhook_deliveries"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$hasData = ((int)($m['total_all'] ?? 0)) > 0;

// 7-day success rate = delivered vs terminal (delivered + dead); in-flight excluded.
$term7    = (int)($m['delivered_7d'] ?? 0) + (int)($m['dead_7d'] ?? 0);
$success7 = $term7 > 0 ? (int)round(100 * (int)$m['delivered_7d'] / $term7) : null;

// 14-day volume series, delivered vs failed (failed = retrying + dead), gap-filled.
$volRaw = [];
foreach ($conn->query(
    "SELECT DATE(created_datetime) d,
            SUM(status='delivered')            AS delivered,
            SUM(status IN ('dead','failed'))   AS failed,
            COUNT(*)                           AS total
       FROM webhook_deliveries
      WHERE created_datetime >= UTC_TIMESTAMP() - INTERVAL 13 DAY
      GROUP BY DATE(created_datetime)"
) as $r) { $volRaw[$r['d']] = $r; }

$vol = [];
$today = strtotime(gmdate('Y-m-d'));            // UTC midnight — matches the UTC-stored rows
for ($i = 13; $i >= 0; $i--) {
    $day = gmdate('Y-m-d', strtotime("-$i day", $today));
    $row = $volRaw[$day] ?? [];
    $vol[] = [
        'day'       => $day,
        'delivered' => (int)($row['delivered'] ?? 0),
        'failed'    => (int)($row['failed'] ?? 0),
        'total'     => (int)($row['total'] ?? 0),
    ];
}
$volMax = 1;
foreach ($vol as $v) { if ($v['total'] > $volMax) $volMax = $v['total']; }

// Top target endpoints (by host) and top source workflows — with success rates.
$byHost = $conn->query(
    "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(url,'/',3),'/',-1) AS host,
            COUNT(*) AS total, SUM(status='delivered') AS delivered,
            SUM(status='dead') AS dead,
            SUM(status IN ('pending','delivering','failed')) AS inflight,
            MAX(created_datetime) AS last_at
       FROM webhook_deliveries
      GROUP BY host ORDER BY total DESC LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC);

$byWorkflow = $conn->query(
    "SELECT COALESCE(w.name,
              CASE WHEN d.workflow_id IS NULL THEN '(direct send)'
                   ELSE CONCAT('workflow #', d.workflow_id, ' (deleted)') END) AS name,
            COUNT(*) AS total, SUM(d.status='delivered') AS delivered, SUM(d.status='dead') AS dead
       FROM webhook_deliveries d
       LEFT JOIN workflows w ON w.id = d.workflow_id
      GROUP BY d.workflow_id, w.name ORDER BY total DESC LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC);

/**
 * A delivery latency in seconds as translated text (under a second, seconds, minutes or hours); a dash when there is none.
 *
 * @param mixed $s  the latency in seconds; null for none
 */
function whLatency($s) {
    if ($s === null) return '—';
    $s = (float)$s;
    if ($s < 1)    return t('system.webhooks.lat_under_1s');
    if ($s < 90)   return t('system.webhooks.lat_seconds', ['n' => round($s)]);
    if ($s < 5400) return t('system.webhooks.lat_minutes', ['n' => round($s / 60)]);
    return t('system.webhooks.lat_hours', ['n' => round($s / 3600, 1)]);
}
// Success-rate cell: delivered vs terminal (delivered + dead); in-flight ignored.
// @param mixed $delivered  how many deliveries were delivered
// @param mixed $dead  how many gave up (dead); in-flight ones are not counted
function whRate($delivered, $dead) {
    $term = (int)$delivered + (int)$dead;
    if ($term === 0) return '<span class="pct">—</span>';
    $pct = (int)round(100 * (int)$delivered / $term);
    $cls = $pct >= 95 ? '' : ($pct >= 80 ? 'warn' : 'bad');
    return '<span class="rate"><span class="track"><span class="fill ' . $cls . '" style="width:' . $pct . '%"></span></span>'
         . '<span class="pct">' . $pct . '%</span></span>';
}

// Exact commands for this install.
$scriptPath = realpath(__DIR__ . '/../../cron/webhook_deliveries.php') ?: 'cron/webhook_deliveries.php';
$scheme     = requestScheme();
$httpUrl    = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL
            . 'cron/webhook_deliveries.php?token=' . urlencode($cronToken);
$cliCmd     = 'php ' . $scriptPath;

/**
 * An age in seconds as translated "n seconds/minutes/hours/days ago" text; empty when there is none.
 *
 * @param mixed $s  the age in seconds; null for none
 */
function whAgo($s) {
    if ($s === null) return '';
    if ($s < 90)    return t('system.webhooks.ago_seconds', ['n' => $s]);
    if ($s < 5400)  return t('system.webhooks.ago_minutes', ['n' => round($s / 60)]);
    if ($s < 129600) return t('system.webhooks.ago_hours', ['n' => round($s / 3600)]);
    return t('system.webhooks.ago_days', ['n' => round($s / 86400)]);
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.webhooks.browser_title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        /* Module accent: System = blue-grey. Pinned so shared components pick it up. */
        body {
            /* System is the FIRST module whose DARK accent is a LIGHT colour (#90a4ae).
               inbox.css renders .btn-primary/.add-btn as background:var(--accent) +
               color:var(--on-accent) — and the global --on-accent stays WHITE in dark.
               So pinning --accent alone would put white text on a light button. Pin
               --on-accent too: it flips to near-black in dark. */
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */
        .wh-container { height: calc(100vh - 48px); overflow-y: auto; }

        .card { background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); padding: 22px var(--space-6, 24px); box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08)); margin-bottom: 22px; }
        .card h3 { font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); margin: 0 0 var(--space-1, 4px) 0; }
        .card .desc { font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); margin: 0 0 var(--space-4, 16px) 0; line-height: 1.5; }

        /* ---- Setup / status banner ---- */
        .setup { border-left: 4px solid #90a4ae; }
        .setup.running { border-left-color: #2e7d32; }
        .setup.stale   { border-left-color: #f39c12; }
        .setup.down, .setup.never { border-left-color: #c0392b; }
        .setup-head { display: flex; align-items: center; gap: var(--space-3, 12px); margin-bottom: var(--space-1, 4px); }
        .setup-pill { display: inline-flex; align-items: center; gap: 7px; padding: 5px 13px; border-radius: 16px; font-size: var(--font-size-md, 13px); font-weight: 600; }
        .setup-pill .dot { width: 8px; height: 8px; border-radius: 50%; }
        .setup-pill.running { background: #e6f4ea; color: #1e7e34; } .setup-pill.running .dot { background: #1e7e34; }
        .setup-pill.stale   { background: #fef6e7; color: #b26a00; } .setup-pill.stale .dot { background: #f39c12; }
        .setup-pill.down, .setup-pill.never { background: #fce8e8; color: #c0392b; } .setup-pill.down .dot, .setup-pill.never .dot { background: #c0392b; }
        .setup-when { font-size: var(--font-size-md, 13px); color: #78909c; }

        .setup-explain { font-size: var(--font-size-md, 13px); color: var(--text-muted, #55606a); line-height: 1.6; margin: var(--space-3, 12px) 0 0; }
        .setup-explain strong { color: var(--text, #333); }
        .steps { margin: var(--space-4, 16px) 0 0; padding: 0; list-style: none; counter-reset: step; }
        .steps li { position: relative; padding: 0 0 var(--space-4, 16px) 34px; font-size: var(--font-size-md, 13px); color: var(--text, #444); line-height: 1.55; }
        .steps li:last-child { padding-bottom: 0; }
        .steps li::before { counter-increment: step; content: counter(step); position: absolute; left: 0; top: -1px; width: 22px; height: 22px; border-radius: 50%; background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); font-size: var(--font-size-sm, 12px); font-weight: 700; display: flex; align-items: center; justify-content: center; }
        .steps li strong { color: var(--text, #333); }
        .cmd-row { display: flex; align-items: stretch; gap: var(--space-2, 8px); margin: var(--space-2, 8px) 0 var(--space-1, 4px); }
        .cmd-row code { flex: 1; background: #263238; color: #eceff1; border-radius: 5px; padding: 9px var(--space-3, 12px); font-size: var(--font-size-sm, 12px); font-family: Consolas, Monaco, monospace; overflow-x: auto; white-space: nowrap; }
        .copy-btn { padding: 6px 14px; background: var(--sys-accent-soft, #eceff1); color: #455a64; border: none; border-radius: 5px; font-size: var(--font-size-sm, 12px); font-weight: 600; cursor: pointer; white-space: nowrap; }
        .copy-btn:hover { background: #cfd8dc; }
        .sub { font-size: var(--font-size-sm, 12px); color: #90a4ae; margin: 2px 0 0; }
        .sub a { color: var(--sys-accent, #546e7a); }

        .facts { display: flex; flex-wrap: wrap; gap: 26px; margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--border-soft, #eef2f4); }
        .fact { font-size: var(--font-size-sm, 12px); color: #90a4ae; }
        .fact b { display: block; font-size: var(--font-size-md, 13px); color: var(--text, #37474f); font-weight: 600; margin-top: 2px; }

        /* ---- Queue table ---- */
        .wh-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .wh-filters { display: flex; gap: var(--space-2, 8px); flex-wrap: wrap; }
        .wh-chip { padding: 5px var(--space-3, 12px); border: 1px solid var(--border, #d7dce1); border-radius: 16px; background: var(--surface, #fff); font-size: var(--font-size-md, 13px); color: var(--text, #445); cursor: pointer; }
        .wh-chip.active { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); border-color: var(--sys-accent, #546e7a); }
        .wh-chip .n { opacity: 0.7; margin-left: var(--space-1, 4px); }
        .add-btn { display: inline-flex; align-items: center; gap: 6px; padding: var(--space-2, 8px) var(--space-4, 16px); background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); border: none; border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; cursor: pointer; }
        .add-btn:hover { background: #455a64; }
        table.wh { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        table.wh th { text-align: left; color: #78909c; font-weight: 600; font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 0.4px; padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border, #e8ecef); }
        table.wh td { padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border-soft, #f2f4f6); vertical-align: middle; }
        .st { display: inline-block; padding: 2px 9px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; }
        .st.delivered { background: #e6f4ea; color: #1e7e34; }
        .st.pending, .st.delivering { background: #e8eef2; color: #465a66; }
        .st.failed { background: #fdf0e2; color: #b26a00; }
        .st.dead { background: #fce8e8; color: #c0392b; }
        .wh-url { font-family: Consolas, Monaco, monospace; font-size: var(--font-size-sm, 12px); color: var(--text, #37474f); max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: inline-block; vertical-align: bottom; }
        .table-action-btn { padding: var(--space-1, 4px) 10px; background: var(--surface-3, #f4f6f7); border: 1px solid var(--border, #e0e5e8); border-radius: 5px; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #455a64); cursor: pointer; }
        .table-action-btn:hover { background: #e8ecef; }
        .wh-empty { padding: 30px; text-align: center; color: #90a4ae; font-size: var(--font-size-md, 13px); }
        .modal-body pre { background: #263238; color: #eceff1; border-radius: var(--radius-md, 6px); padding: var(--space-3, 12px); font-size: var(--font-size-sm, 12px); overflow: auto; max-height: 300px; white-space: pre-wrap; word-break: break-word; }

        /* ---- Overview dashboard ---- */
        .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(148px, 1fr)); gap: 14px; margin: var(--space-1, 4px) 0 22px; }
        .kpi { border: 1px solid var(--border-soft, #eef2f4); border-radius: var(--radius-lg, 8px); padding: 13px var(--space-4, 16px); background: var(--surface-2, #fbfcfd); }
        .kpi .k-label { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 0.4px; color: #90a4ae; font-weight: 600; }
        .kpi .k-value { font-size: 25px; font-weight: 700; color: var(--text, #37474f); margin-top: 5px; line-height: 1; }
        .kpi .k-sub { font-size: var(--font-size-sm, 12px); color: #a3adb5; margin-top: 6px; }
        .kpi.good .k-value { color: #1e7e34; }
        .kpi.warn .k-value { color: #b26a00; }
        .kpi.bad  .k-value { color: #c0392b; }

        .ov-grid { display: grid; grid-template-columns: 1.15fr 1fr; gap: 22px; }
        @media (max-width: 880px) { .ov-grid { grid-template-columns: 1fr; } }
        .ov-panel h4 { font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--text-muted, #55606a); margin: 0 0 var(--space-3, 12px); }

        .chart { display: flex; align-items: flex-end; gap: 5px; height: 132px; }
        .chart .bar { flex: 1; display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end; gap: 5px; }
        .chart .col { width: 62%; max-width: 24px; display: flex; flex-direction: column; justify-content: flex-end; }
        .chart .col .seg { width: 100%; }
        .chart .col .seg-fail { background: #ef9a9a; border-radius: 3px 3px 0 0; }
        .chart .col .seg-ok   { background: #66bb6a; }
        .chart .col .seg-ok.top { border-radius: 3px 3px 0 0; }
        .chart .col .seg-zero { height: 2px; background: #e4e9ec; border-radius: 2px; }
        .chart .cap { font-size: var(--font-size-xs, 11px); color: #b0bec5; white-space: nowrap; }
        .chart-legend { display: flex; gap: var(--space-4, 16px); margin-top: 10px; font-size: var(--font-size-sm, 12px); color: #90a4ae; }
        .chart-legend .sw { display: inline-block; width: 10px; height: 10px; border-radius: 2px; vertical-align: -1px; margin-right: 5px; }

        table.mini { width: 100%; border-collapse: collapse; font-size: var(--font-size-sm, 12px); }
        table.mini th { text-align: left; color: #90a4ae; font-weight: 600; font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 0.3px; padding: var(--space-1, 4px) var(--space-2, 8px); border-bottom: 1px solid var(--border-soft, #eef2f4); }
        table.mini td { padding: 6px var(--space-2, 8px); border-bottom: 1px solid var(--border-soft, #f4f6f8); vertical-align: middle; }
        table.mini td.name { font-weight: 500; color: var(--text, #37474f); max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        table.mini td.mono { font-family: Consolas, Monaco, monospace; font-size: var(--font-size-xs, 11px); color: var(--text-muted, #455a64); max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        table.mini td.num { text-align: right; color: var(--text-muted, #607d8b); font-variant-numeric: tabular-nums; }
        .rate { display: flex; align-items: center; gap: 7px; justify-content: flex-end; }
        .rate .track { width: 42px; height: 5px; border-radius: 3px; background: #eef2f4; overflow: hidden; }
        .rate .fill { height: 100%; background: #66bb6a; }
        .rate .fill.warn { background: #ffb74d; }
        .rate .fill.bad { background: #e57373; }
        .rate .pct { font-size: var(--font-size-xs, 11px); color: var(--text-muted, #607d8b); min-width: 30px; text-align: right; font-variant-numeric: tabular-nums; }
        .ov-empty { padding: 26px; text-align: center; color: #b0bec5; font-size: var(--font-size-md, 13px); }

        /* ---- Dark mode ----------------------------------------------------
           Delivery state (delivered / retrying / dead-lettered) is DATA: the hues
           stay green / amber / red. But the light versions are pale washes with
           saturated text, which glow on a dark surface — so in dark we sink the
           wash and lift the text. Same trick for the worker-health banner, which
           must stay alarming and legible. Chart series + traffic-light fills are
           left alone; they already read on dark. */
        [data-theme-mode="dark"] .setup.running { border-left-color: #4ade80; }
        [data-theme-mode="dark"] .setup.stale   { border-left-color: #fbbf24; }
        [data-theme-mode="dark"] .setup.down,
        [data-theme-mode="dark"] .setup.never   { border-left-color: #f87171; }

        [data-theme-mode="dark"] .setup-pill.running { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .setup-pill.running .dot { background: #4ade80; }
        [data-theme-mode="dark"] .setup-pill.stale { background: #3a2e12; color: #fcd34d; }
        [data-theme-mode="dark"] .setup-pill.stale .dot { background: #fbbf24; }
        [data-theme-mode="dark"] .setup-pill.down,
        [data-theme-mode="dark"] .setup-pill.never { background: #3a1a1d; color: #fca5a5; }
        [data-theme-mode="dark"] .setup-pill.down .dot,
        [data-theme-mode="dark"] .setup-pill.never .dot { background: #f87171; }

        [data-theme-mode="dark"] .copy-btn { color: #cfd8dc; }
        [data-theme-mode="dark"] .copy-btn:hover { background: #37474f; }
        [data-theme-mode="dark"] .add-btn:hover { background: #b0bec5; }
        [data-theme-mode="dark"] .table-action-btn:hover { background: #2c333d; }

        [data-theme-mode="dark"] .st.delivered { background: #16331f; color: #86efac; }
        [data-theme-mode="dark"] .st.pending,
        [data-theme-mode="dark"] .st.delivering { background: #2c333d; color: #b0bec5; }
        [data-theme-mode="dark"] .st.failed { background: #3a2e12; color: #fcd34d; }
        [data-theme-mode="dark"] .st.dead { background: #3a1a1d; color: #fca5a5; }

        [data-theme-mode="dark"] .kpi.good .k-value { color: #4ade80; }
        [data-theme-mode="dark"] .kpi.warn .k-value { color: #fbbf24; }
        [data-theme-mode="dark"] .kpi.bad  .k-value { color: #f87171; }

        [data-theme-mode="dark"] .chart .col .seg-zero { background: #2c333d; }
        [data-theme-mode="dark"] .rate .track { background: #2c333d; }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-module="system" data-mobile-page="webhooks">
    <?php include '../includes/header.php'; ?>

    <div class="wh-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.webhooks.title')); ?></h1>
            <p class="sys-subtitle">
                <?php echo t('system.webhooks.subtitle'); ?>
            </p>
        </div></div>

        <!-- ============ SETUP / STATUS ============ -->
        <div class="card setup <?php echo $cronState; ?>">
            <div class="setup-head">
                <?php
                    $pillLabel = ['running' => t('system.webhooks.pill_running'),
                                  'stale'   => t('system.webhooks.pill_stale'),
                                  'down'    => t('system.webhooks.pill_down'),
                                  'never'   => t('system.webhooks.pill_never')][$cronState];
                ?>
                <span class="setup-pill <?php echo $cronState; ?>"><span class="dot"></span><?php echo $pillLabel; ?></span>
                <?php if ($lastRun): ?>
                    <span class="setup-when"><?php echo htmlspecialchars(t('system.webhooks.last_ran', ['when' => whAgo($lastRunAge)])); ?></span>
                <?php endif; ?>
            </div>

            <?php if ($cronState === 'running'): ?>
                <p class="setup-explain">
                    <?php echo htmlspecialchars(t('system.webhooks.running_ok')); ?>
                    <?php if ($pendingCount > 0): ?>
                        <?php echo $pendingCount === 1
                            ? t('system.webhooks.waiting_one')
                            : t('system.webhooks.waiting_many', ['n' => $pendingCount]); ?>
                    <?php else: ?>
                        <?php echo htmlspecialchars(t('system.webhooks.nothing_waiting')); ?>
                    <?php endif; ?>
                </p>
            <?php else: ?>
                <p class="setup-explain">
                    <?php if ($cronState === 'never'): ?>
                        <?php echo t('system.webhooks.never_explain'); ?>
                    <?php elseif ($cronState === 'down'): ?>
                        <?php echo t('system.webhooks.down_explain', ['when' => htmlspecialchars(whAgo($lastRunAge))]); ?>
                    <?php else: ?>
                        <?php echo t('system.webhooks.stale_explain', ['when' => htmlspecialchars(whAgo($lastRunAge))]); ?>
                    <?php endif; ?>
                    <?php if ($pendingCount > 0): ?>
                        <?php echo $pendingCount === 1
                            ? t('system.webhooks.queued_one')
                            : t('system.webhooks.queued_many', ['n' => $pendingCount]); ?>
                    <?php endif; ?>
                </p>

                <ol class="steps">
                    <li>
                        <?php echo t('system.webhooks.step1'); ?>
                        <div class="cmd-row">
                            <code id="cliCmd"><?php echo htmlspecialchars($cliCmd); ?></code>
                            <button class="copy-btn" data-copy="cliCmd" type="button"><?php echo htmlspecialchars(t('common.copy')); ?></button>
                        </div>
                        <p class="sub"><?php echo htmlspecialchars(t('system.webhooks.step1_http')); ?></p>
                        <div class="cmd-row">
                            <code id="httpCmd"><?php echo htmlspecialchars($httpUrl); ?></code>
                            <button class="copy-btn" data-copy="httpCmd" type="button"><?php echo htmlspecialchars(t('common.copy')); ?></button>
                        </div>
                    </li>
                    <li>
                        <?php echo t('system.webhooks.step2', ['url' => BASE_URL . 'workflow/']); ?>
                    </li>
                    <li>
                        <?php echo t('system.webhooks.step3'); ?>
                    </li>
                </ol>
            <?php endif; ?>

            <div class="facts">
                <div class="fact"><?php echo htmlspecialchars(t('system.webhooks.fact_worker')); ?><b>cron/webhook_deliveries.php</b></div>
                <div class="fact"><?php echo htmlspecialchars(t('system.webhooks.fact_retry')); ?><b><?php echo $retryWaits
                    ? t('system.webhooks.fact_retry_sched', ['schedule' => implode(' &middot; ', $retryWaits), 'n' => $deliveryCfg['max_attempts']])
                    : t('system.webhooks.fact_retry_once'); ?></b></div>
                <div class="fact"><?php echo htmlspecialchars(t('system.webhooks.fact_retention')); ?><b><?php echo htmlspecialchars(t('system.webhooks.days', ['n' => $retentionDays])); ?></b></div>
                <?php if ($cronState !== 'never'): ?>
                    <div class="fact"><?php echo htmlspecialchars(t('system.webhooks.fact_queued')); ?><b><?php echo $pendingCount; ?></b></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ============ DELIVERY ============ -->
        <div class="card">
            <h3 id="delivery"><?php echo htmlspecialchars(t('system.webhooks.del_title')); ?></h3>
            <p class="desc"><?php echo htmlspecialchars(t('system.webhooks.del_desc')); ?></p>

            <div class="form-group" style="max-width: 520px; margin-top: var(--space-4, 16px);" data-sys-cap="one select">
                <label for="whMaxAttempts" style="display:block; font-weight:600; font-size:var(--font-size-md, 13px); margin-bottom:var(--space-1, 4px);"><?php echo htmlspecialchars(t('system.webhooks.del_attempts_label')); ?></label>
                <select id="whMaxAttempts" class="form-input" onchange="saveDeliverySetting('max_attempts', parseInt(this.value, 10), 'whMaxAttemptsStatus')">
                    <?php foreach (WEBHOOK_ATTEMPTS_ALLOWED as $n):
                        $label = $n === 1 ? t('system.webhooks.del_attempts_one') : t('system.webhooks.del_attempts_opt', ['n' => $n]);
                        if ($n === WEBHOOK_ATTEMPTS_DEFAULT) $label = t('system.webhooks.opt_default', ['label' => $label]); ?>
                        <option value="<?php echo $n; ?>" <?php echo $deliveryCfg['max_attempts'] === $n ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <span id="whMaxAttemptsStatus" style="display:block; font-size:var(--font-size-sm, 12px); margin-top:6px; min-height:16px;"></span>
                <small style="display:block; color:var(--text-muted,#666); margin-top:6px; line-height:1.55;"><?php echo t('system.webhooks.del_attempts_help'); ?></small>
            </div>

            <div class="form-group" style="max-width: 520px; margin-top: var(--space-4, 16px);" data-sys-cap="one select">
                <label for="whTimeout" style="display:block; font-weight:600; font-size:var(--font-size-md, 13px); margin-bottom:var(--space-1, 4px);"><?php echo htmlspecialchars(t('system.webhooks.del_timeout_label')); ?></label>
                <select id="whTimeout" class="form-input" onchange="saveDeliverySetting('timeout', parseInt(this.value, 10), 'whTimeoutStatus')">
                    <?php foreach (WEBHOOK_TIMEOUT_ALLOWED as $n):
                        $label = t('system.webhooks.del_timeout_opt', ['n' => $n]);
                        if ($n === WEBHOOK_TIMEOUT_DEFAULT) $label = t('system.webhooks.opt_default', ['label' => $label]); ?>
                        <option value="<?php echo $n; ?>" <?php echo $deliveryCfg['timeout'] === $n ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <span id="whTimeoutStatus" style="display:block; font-size:var(--font-size-sm, 12px); margin-top:6px; min-height:16px;"></span>
                <small style="display:block; color:var(--text-muted,#666); margin-top:6px; line-height:1.55;"><?php echo t('system.webhooks.del_timeout_help'); ?></small>
            </div>

            <div class="form-group" style="max-width: 520px; margin-top: var(--space-4, 16px);" data-sys-cap="one select">
                <label for="whInterrupted" style="display:block; font-weight:600; font-size:var(--font-size-md, 13px); margin-bottom:var(--space-1, 4px);"><?php echo htmlspecialchars(t('system.webhooks.del_int_label')); ?></label>
                <select id="whInterrupted" class="form-input" onchange="saveDeliverySetting('interrupted', this.value, 'whInterruptedStatus')">
                    <option value="<?php echo WEBHOOK_INTERRUPTED_RETRY; ?>" <?php echo $deliveryCfg['interrupted'] === WEBHOOK_INTERRUPTED_RETRY ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.opt_default', ['label' => t('system.webhooks.del_int_retry')])); ?></option>
                    <option value="<?php echo WEBHOOK_INTERRUPTED_STOP; ?>" <?php echo $deliveryCfg['interrupted'] === WEBHOOK_INTERRUPTED_STOP ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.del_int_stop')); ?></option>
                </select>
                <span id="whInterruptedStatus" style="display:block; font-size:var(--font-size-sm, 12px); margin-top:6px; min-height:16px;"></span>
                <small style="display:block; color:var(--text-muted,#666); margin-top:6px; line-height:1.55;"><?php echo t('system.webhooks.del_int_help'); ?></small>
            </div>

            <div class="form-group" style="max-width: 520px; margin-top: var(--space-4, 16px);" data-sys-cap="one select">
                <label for="whLocal" style="display:block; font-weight:600; font-size:var(--font-size-md, 13px); margin-bottom:var(--space-1, 4px);"><?php echo htmlspecialchars(t('system.webhooks.del_local_label')); ?></label>
                <select id="whLocal" class="form-input" onchange="saveDeliverySetting('local_network', this.value, 'whLocalStatus')">
                    <option value="<?php echo WEBHOOK_LOCAL_BLOCK; ?>" <?php echo $deliveryCfg['local_network'] === WEBHOOK_LOCAL_BLOCK ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.opt_default', ['label' => t('system.webhooks.del_local_block')])); ?></option>
                    <option value="<?php echo WEBHOOK_LOCAL_ALLOW; ?>" <?php echo $deliveryCfg['local_network'] === WEBHOOK_LOCAL_ALLOW ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.del_local_allow')); ?></option>
                </select>
                <span id="whLocalStatus" style="display:block; font-size:var(--font-size-sm, 12px); margin-top:6px; min-height:16px;"></span>
                <small style="display:block; color:var(--text-muted,#666); margin-top:6px; line-height:1.55;"><?php echo t('system.webhooks.del_local_help'); ?></small>
            </div>
        </div>

        <!-- ============ DATA PROTECTION ============ -->
        <div class="card">
            <h3 id="data-protection"><?php echo htmlspecialchars(t('system.webhooks.dp_title')); ?></h3>
            <p class="desc"><?php echo htmlspecialchars(t('system.webhooks.dp_desc')); ?></p>

            <?php if ($encryptionOn): ?>
                <div class="wf-diagnosis" style="background:var(--success-bg,#e6f4ea); color:var(--success-text,#1e7e34); border-color:var(--success-border,#b7e1c4);">
                    <strong><?php echo t('system.webhooks.enc_on_title'); ?></strong>
                    <div class="wf-diagnosis-body">
                        <?php echo t('system.webhooks.enc_on_body'); ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="wf-diagnosis">
                    <strong><?php echo t('system.webhooks.enc_off_title'); ?></strong>
                    <div class="wf-diagnosis-body">
                        <?php echo t('system.webhooks.enc_off_body'); ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-group" style="max-width: 520px; margin-top: var(--space-4, 16px);" data-sys-cap="one select">
                <label for="payloadRetention" style="display:block; font-weight:600; font-size:var(--font-size-md, 13px); margin-bottom:var(--space-1, 4px);"><?php echo htmlspecialchars(t('system.webhooks.ret_label')); ?></label>
                <select id="payloadRetention" class="form-input" onchange="savePayloadRetention(this.value)">
                    <option value="0"  <?php echo $payloadRetention === 0  ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.ret_none')); ?></option>
                    <option value="1"  <?php echo $payloadRetention === 1  ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.ret_1')); ?></option>
                    <option value="7"  <?php echo $payloadRetention === 7  ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.ret_7')); ?></option>
                    <option value="30" <?php echo $payloadRetention === 30 ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.ret_30')); ?></option>
                    <option value="-1" <?php echo $payloadRetention === -1 ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system.webhooks.ret_forever')); ?></option>
                </select>
                <span id="payloadRetentionStatus" style="display:block; font-size:var(--font-size-sm, 12px); margin-top:6px; min-height:16px;"></span>
                <small style="display:block; color:var(--text-muted,#666); margin-top:6px; line-height:1.55;">
                    <?php echo t('system.webhooks.ret_help', ['days' => $retentionDays]); ?>
                    <br><br>
                    <?php echo t('system.webhooks.ret_tradeoff'); ?>
                </small>
            </div>
        </div>

        <!-- ============ OVERVIEW DASHBOARD ============ -->
        <div class="card">
            <h3><?php echo htmlspecialchars(t('system.webhooks.ov_title')); ?></h3>
            <p class="desc"><?php echo t('system.webhooks.ov_desc'); ?></p>

            <?php
                $srClass = $success7 === null ? '' : ($success7 >= 99 ? 'good' : ($success7 >= 90 ? 'warn' : 'bad'));
                $deadAll = (int)($m['dead_all'] ?? 0);
            ?>
            <div class="kpis">
                <div class="kpi <?php echo $srClass; ?>">
                    <div class="k-label"><?php echo t('system.webhooks.kpi_success'); ?></div>
                    <div class="k-value"><?php echo $success7 === null ? '—' : $success7 . '%'; ?></div>
                    <div class="k-sub"><?php echo htmlspecialchars(t('system.webhooks.kpi_success_sub', ['delivered' => (int)($m['delivered_7d'] ?? 0), 'total' => $term7])); ?></div>
                </div>
                <div class="kpi">
                    <div class="k-label"><?php echo t('system.webhooks.kpi_sent'); ?></div>
                    <div class="k-value"><?php echo (int)($m['total_7d'] ?? 0); ?></div>
                    <div class="k-sub"><?php echo htmlspecialchars(t('system.webhooks.kpi_sent_sub', ['n' => (int)($m['total_24h'] ?? 0)])); ?></div>
                </div>
                <div class="kpi">
                    <div class="k-label"><?php echo htmlspecialchars(t('system.webhooks.kpi_latency')); ?></div>
                    <div class="k-value"><?php echo htmlspecialchars(whLatency($m['avg_latency_7d'] ?? null)); ?></div>
                    <div class="k-sub"><?php echo t('system.webhooks.kpi_latency_sub'); ?></div>
                </div>
                <div class="kpi <?php echo $pendingCount > 0 ? 'warn' : ''; ?>">
                    <div class="k-label"><?php echo htmlspecialchars(t('system.webhooks.fact_queued')); ?></div>
                    <div class="k-value"><?php echo $pendingCount; ?></div>
                    <div class="k-sub"><?php echo t('system.webhooks.kpi_queued_sub', ['inflight' => (int)($m['inflight_all'] ?? 0), 'retrying' => (int)($m['retrying_all'] ?? 0)]); ?></div>
                </div>
                <div class="kpi <?php echo $deadAll > 0 ? 'bad' : ''; ?>">
                    <div class="k-label"><?php echo htmlspecialchars(t('system.webhooks.kpi_dead')); ?></div>
                    <div class="k-value"><?php echo $deadAll; ?></div>
                    <div class="k-sub"><?php echo $deadAll > 0 ? t('system.webhooks.kpi_dead_some') : t('system.webhooks.kpi_dead_none'); ?></div>
                </div>
            </div>

            <?php if (!$hasData): ?>
                <div class="ov-empty"><?php echo t('system.webhooks.ov_empty'); ?></div>
            <?php else: ?>
                <div class="ov-grid">
                    <!-- 14-day volume -->
                    <div class="ov-panel">
                        <h4><?php echo t('system.webhooks.vol_title'); ?></h4>
                        <div class="chart">
                            <?php foreach ($vol as $v):
                                $okpx   = $v['delivered'] > 0 ? max(2, (int)round(110 * $v['delivered'] / $volMax)) : 0;
                                $failpx = $v['failed']    > 0 ? max(2, (int)round(110 * $v['failed']    / $volMax)) : 0;
                                $dd = (int)substr($v['day'], 8, 2);
                            ?>
                                <div class="bar" title="<?php echo htmlspecialchars(t('system.webhooks.bar_title', ['day' => $v['day'], 'delivered' => $v['delivered'], 'failed' => $v['failed']])); ?>">
                                    <div class="col">
                                        <?php if ($v['total'] === 0): ?>
                                            <div class="seg seg-zero"></div>
                                        <?php else: ?>
                                            <?php if ($failpx > 0): ?><div class="seg seg-fail" style="height:<?php echo $failpx; ?>px;"></div><?php endif; ?>
                                            <?php if ($okpx > 0): ?><div class="seg seg-ok <?php echo $failpx > 0 ? '' : 'top'; ?>" style="height:<?php echo $okpx; ?>px;"></div><?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                    <div class="cap"><?php echo $dd; ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="chart-legend">
                            <span><span class="sw" style="background:#66bb6a;"></span><?php echo htmlspecialchars(t('system.webhooks.legend_ok')); ?></span>
                            <span><span class="sw" style="background:#ef9a9a;"></span><?php echo htmlspecialchars(t('system.webhooks.legend_fail')); ?></span>
                        </div>
                    </div>

                    <!-- breakdowns -->
                    <div class="ov-panel">
                        <h4><?php echo htmlspecialchars(t('system.webhooks.top_endpoints')); ?></h4>
                        <table class="mini">
                            <thead><tr><th><?php echo htmlspecialchars(t('system.webhooks.col_endpoint')); ?></th><th class="num"><?php echo htmlspecialchars(t('system.webhooks.col_sent')); ?></th><th class="num"><?php echo htmlspecialchars(t('system.webhooks.col_success')); ?></th></tr></thead>
                            <tbody>
                                <?php foreach ($byHost as $h): ?>
                                    <tr>
                                        <td class="mono" title="<?php echo htmlspecialchars($h['host']); ?>"><?php echo htmlspecialchars($h['host']); ?></td>
                                        <td class="num"><?php echo (int)$h['total']; ?></td>
                                        <td class="num"><?php echo whRate($h['delivered'], $h['dead']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <h4 style="margin-top:18px;"><?php echo htmlspecialchars(t('system.webhooks.top_workflows')); ?></h4>
                        <table class="mini">
                            <thead><tr><th><?php echo htmlspecialchars(t('system.webhooks.col_workflow')); ?></th><th class="num"><?php echo htmlspecialchars(t('system.webhooks.col_sent')); ?></th><th class="num"><?php echo htmlspecialchars(t('system.webhooks.col_success')); ?></th></tr></thead>
                            <tbody>
                                <?php foreach ($byWorkflow as $w): ?>
                                    <tr>
                                        <td class="name" title="<?php echo htmlspecialchars($w['name']); ?>"><?php echo htmlspecialchars($w['name']); ?></td>
                                        <td class="num"><?php echo (int)$w['total']; ?></td>
                                        <td class="num"><?php echo whRate($w['delivered'], $w['dead']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- ============ DELIVERY LOG ============ -->
        <div class="card">
            <div class="wh-head">
                <div class="wh-filters" id="filters"></div>
                <button class="add-btn" id="refreshBtn" type="button"><?php echo htmlspecialchars(t('system.webhooks.refresh')); ?></button>
            </div>
            <div id="tableWrap">
                <table class="wh">
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(t('system.webhooks.col_when')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_workflow')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_format')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_url')); ?></th>
                            <th><?php echo htmlspecialchars(t('system.webhooks.col_status')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_attempts')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_last_code')); ?></th><th><?php echo htmlspecialchars(t('system.webhooks.col_next_retry')); ?></th><th style="text-align:right;"><?php echo htmlspecialchars(t('system.webhooks.col_actions')); ?></th>
                        </tr>
                    </thead>
                    <tbody id="rows"></tbody>
                </table>
                <div class="wh-empty" id="empty" style="display:none;"><?php echo t('system.webhooks.log_empty'); ?></div>
            </div>
        </div>
    </div>

    <!-- Payload modal -->
    <div class="modal" id="payloadModal" style="display:none;">
        <div class="modal-content sys-modal" role="dialog" aria-modal="true">
            <div class="modal-header sys-modal-head"><span id="pmTitle"><?php echo htmlspecialchars(t('system.webhooks.modal_title')); ?></span><button class="modal-close sys-modal-x" id="pmClose" type="button">&times;</button></div>
            <div class="modal-body sys-modal-body" id="pmBody"></div>
        </div>
    </div>

    <script>
    const API = '<?php echo htmlspecialchars(BASE_URL . 'api/workflow'); ?>';
    /** Shorthand for this page's namespace; window.t() comes from i18n.js. */
    const wh = (k, p) => t('system.webhooks.' + k, p);
    let filter = '';
    let cache = [];
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const host = u => { try { return new URL(u).host; } catch (e) { return u; } };
    // Server-stamped UTC delivery timestamps (kind-1): render in the analyst's zone.
    const fmt = s => {
        const d = parseUTCDate(s);
        return d ? fmtDateTime(d) : '';
    };

    async function load() {
        const res = await fetch(API + '/deliveries.php' + (filter ? '?status=' + filter : ''), { credentials: 'same-origin' });
        const data = await res.json();
        if (!data.success) { document.getElementById('rows').innerHTML = '<tr><td colspan="9">' + esc(data.error || wh('error')) + '</td></tr>'; return; }
        cache = data.deliveries;
        renderFilters(data.summary);
        renderRows(data.deliveries);
    }

    function renderFilters(summary) {
        const total = Object.values(summary).reduce((a, b) => a + b, 0);
        const defs = [['', wh('f_all'), total], ['pending', wh('f_pending'), summary.pending || 0], ['delivered', wh('f_delivered'), summary.delivered || 0],
                      ['failed', wh('f_retrying'), summary.failed || 0], ['dead', wh('f_failed'), summary.dead || 0]];
        document.getElementById('filters').innerHTML = defs.map(([v, l, n]) =>
            `<button class="wh-chip ${filter === v ? 'active' : ''}" data-f="${v}">${esc(l)}<span class="n">${n}</span></button>`).join('');
        document.querySelectorAll('.wh-chip').forEach(c => c.onclick = () => { filter = c.dataset.f; load(); });
    }

    function renderRows(rows) {
        document.getElementById('empty').style.display = rows.length ? 'none' : 'block';
        document.getElementById('rows').innerHTML = rows.map(r => {
            const statusLabel = r.status === 'failed' ? wh('st_retrying')
                : r.status === 'dead' ? wh('st_failed')
                : r.status === 'delivered' ? wh('st_delivered')
                : r.status === 'pending' ? wh('st_pending') : r.status;
            const replay = (r.status === 'delivered' || r.status === 'failed' || r.status === 'dead')
                ? `<button class="table-action-btn" data-replay="${r.id}" title="${esc(wh('replay_title'))}">${esc(wh('replay'))}</button>` : '';
            return `<tr>
                <td>${esc(fmt(r.created))}</td>
                <td>${esc(r.workflow)}</td>
                <td>${esc(r.preset || wh('custom'))}</td>
                <td><span class="wh-url" title="${esc(r.url)}">${esc(host(r.url))}</span></td>
                <td><span class="st ${r.status}">${esc(statusLabel)}</span></td>
                <td>${r.attempts}/${r.max_attempts}</td>
                <td>${r.last_status !== null ? r.last_status : '—'}</td>
                <td>${r.status === 'failed' && r.next_attempt ? esc(fmt(r.next_attempt)) : '—'}</td>
                <td style="text-align:right; white-space:nowrap;">
                    <button class="table-action-btn" data-view="${r.id}">${esc(wh('view'))}</button> ${replay}
                </td></tr>`;
        }).join('');
        document.querySelectorAll('[data-view]').forEach(b => b.onclick = () => view(+b.dataset.view));
        document.querySelectorAll('[data-replay]').forEach(b => b.onclick = () => replay(+b.dataset.replay));
    }

    function view(id) {
        const r = cache.find(x => x.id === id);
        if (!r) return;
        document.getElementById('pmTitle').textContent = wh('modal_delivery', { id: r.id, format: r.preset || wh('custom') });
        // (diagnosisHtml is defined below — same shape the workflow editor renders.)
        document.getElementById('pmBody').innerHTML =
            '<p style="font-size:var(--font-size-sm, 12px);color:var(--text-muted, #667);margin:0 0 var(--space-2, 8px);">' + esc(r.method) + ' ' + esc(r.url) + '</p>'
            + '<strong style="font-size:var(--font-size-sm, 12px);">' + esc(wh('req_headers')) + '</strong><pre>' + esc((r.headers || []).join('\n')) + '</pre>'
            + '<strong style="font-size:var(--font-size-sm, 12px);">' + esc(wh('req_body')) + '</strong>'
            // An empty body here would otherwise look like a bug. Say why it's gone.
            + (r.purged
                ? '<div class="wf-diagnosis"><strong>' + esc(wh('purged_title')) + '</strong>'
                  + '<div class="wf-diagnosis-body">' + esc(wh('purged_body')) + '</div></div>'
                : '<pre>' + esc(r.body || '') + '</pre>')
            + (r.response ? '<strong style="font-size:var(--font-size-sm, 12px);">' + esc(r.last_status ? wh('response_http', { code: r.last_status }) : wh('response')) + '</strong><pre>' + esc(r.response) + '</pre>' : '')
            + (r.last_error ? '<strong style="font-size:var(--font-size-sm, 12px);color:var(--danger-text, #c0392b);">' + esc(wh('last_error')) + '</strong><pre>' + esc(r.last_error) + '</pre>' : '')
            // The raw cURL error says what broke, not what to do about it. Where the
            // server recognised the cause, show the plain-English version + the fix.
            + (r.diagnosis ? diagnosisHtml(r.diagnosis) : '');
        // TRAP: inbox.css's .modal is opacity:0 / visibility:hidden until it has
        // .active - display:flex alone opens an invisible dialog (View did nothing).
        document.getElementById('payloadModal').style.display = 'flex';
        document.getElementById('payloadModal').classList.add('active');
    }

    /**
     * Plain-English explanation of a transport failure + a link to the fix.
     * Server-diagnosed (webhookDiagnoseError) so this is just presentation.
     */
    function diagnosisHtml(dg) {
        let h = '<div class="wf-diagnosis">';
        h += '<strong>' + esc(dg.title) + '</strong>';
        h += '<div class="wf-diagnosis-body">' + esc(dg.summary) + '</div>';
        if (dg.help) {
            h += '<a class="wf-diagnosis-link" href="' + esc(dg.help) + '" target="_blank" rel="noopener">' + esc(wh('how_to_fix')) + '</a>';
        }
        return h + '</div>';
    }

    /** Persist one Delivery setting; the worker reads it on its next run. */
    async function saveDeliverySetting(key, value, statusId) {
        const el = document.getElementById(statusId);
        el.style.color = 'var(--text-muted, #666)';
        el.textContent = t('common.saving');
        try {
            const res = await fetch(API + '/save_delivery_settings.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ [key]: value })
            });
            const d = await res.json();
            if (!d.success) {
                el.style.color = 'var(--danger-text, #c0392b)';
                el.textContent = d.error || wh('save_failed');
                return;
            }
            el.style.color = 'var(--success-text, #1e7e34)';
            el.textContent = wh('saved');
        } catch (e) {
            el.style.color = 'var(--danger-text, #c0392b)';
            el.textContent = wh('save_failed');
        }
    }

    /** Persist the payload-retention choice; applies immediately, not on next cron. */
    async function savePayloadRetention(days) {
        const el = document.getElementById('payloadRetentionStatus');
        el.style.color = 'var(--text-muted, #666)';
        el.textContent = t('common.saving');
        try {
            const res = await fetch(API + '/save_payload_retention.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ days: parseInt(days, 10) })
            });
            const d = await res.json();
            if (!d.success) {
                el.style.color = 'var(--danger-text, #c0392b)';
                el.textContent = d.error || wh('save_failed');
                return;
            }
            el.style.color = 'var(--success-text, #1e7e34)';
            el.textContent = d.scrubbed > 0
                ? (d.scrubbed === 1 ? wh('scrubbed_one') : wh('scrubbed_many', { n: d.scrubbed }))
                : wh('saved');
            load();   // refresh the log: purged rows lose their payload + Replay
        } catch (e) {
            el.style.color = 'var(--danger-text, #c0392b)';
            el.textContent = wh('save_failed');
        }
    }

    async function replay(id) {
        const res = await fetch(API + '/deliveries_replay.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id })
        });
        const data = await res.json();
        if (!data.success) alert(data.error || wh('replay_failed'));
        load();
    }

    document.querySelectorAll('[data-copy]').forEach(b => b.onclick = () => {
        const t = document.getElementById(b.dataset.copy).textContent;
        // copyToClipboard(), not navigator.clipboard directly - see clipboard.js.
        copyToClipboard(t).then(ok => { const o = b.textContent; b.textContent = ok ? t('common.copied') : wh('copy_failed'); setTimeout(() => b.textContent = o, 1600); });
    });
    document.getElementById('refreshBtn').onclick = load;
    document.getElementById('pmClose').onclick = () => { const m = document.getElementById('payloadModal'); m.classList.remove('active'); m.style.display = 'none'; };
    document.getElementById('payloadModal').onclick = e => { if (e.target.id === 'payloadModal') { e.target.classList.remove('active'); e.target.style.display = 'none'; } };
    load();
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
