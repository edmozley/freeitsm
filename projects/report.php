<?php
/**
 * The project report (discussion #394): ?id=<project id>.
 *
 * One project on paper - overview, plan and milestones, timeline, people, tasks, and (if
 * ticked) the open risks and issues - for managers, stakeholders and suppliers. The choices
 * panel on the left reloads the page; Print opens the browser's print dialog, where "Save as
 * PDF" makes the file (the same route as the ticket case report - every script prints).
 * Opening with ?print=1 records the print in the project's history.
 *
 * Gated on Projects, then the project itself (ProjectReport::build -> loadForActor): a project
 * this person cannot open reads as not found. The data is built in includes/projects/report.php.
 *
 * Paper colours whatever the theme: every colour, size and gap here is a var() with its
 * value as the fallback (the house pattern - UI-Style-Guide), and none of the variables is
 * defined, so the page prints the same on every install.
 *
 * @wiki Project-Report-Developer-Guide
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/rbac.php';
require_once '../includes/branding.php';
require_once '../includes/system_name.php';
require_once '../includes/module-colors.php';
require_once '../includes/projects/report.php';
require_once '../includes/projects/settings.php';
require_once '../includes/task_evidence.php';   // TaskEvidence::when() - a UTC time in the reader's zone and format
I18n::initFromSession();
Tz::init();
requireModuleAccess('projects');

$conn = connectToDatabase();
$viewer = (int)$_SESSION['analyst_id'];
if (function_exists('projectCodeUseConnection')) projectCodeUseConnection($conn);
$opt = ProjectReport::options($_GET);
$r = ProjectReport::build($conn, ActorContext::fromSession($conn), (int)($_GET['id'] ?? 0), $opt);
if (!$r) http_response_code(404);

$print = $r && !empty($_GET['print']);
$recorded = false;
if ($print) {
    try { ProjectReport::recordExport($conn, $r, $viewer); $recorded = true; } catch (Throwable $e) { error_log('project report: ' . $e->getMessage()); }
}

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$T = fn(string $k, array $p = []) => htmlspecialchars(t('projects.' . $k, $p), ENT_QUOTES, 'UTF-8');
/** A Y-m-d (or datetime) as the reader writes dates; '-' for none. Raw - $date() is the escaped one. */
$dateRaw = function ($d): string {
    if (empty($d)) return '-';
    try {
        $dt = new DateTime(substr((string)$d, 0, 10));
        return class_exists('DateFmt') ? DateFmt::render($dt, DateFmt::DATE_TEMPLATES[DateFmt::dateKey()]) : $dt->format('Y-m-d');
    } catch (Throwable $x) {
        return (string)$d;
    }
};
$date = fn($d) => $e($dateRaw($d));
$sys = function_exists('systemName') ? systemName() : 'FreeITSM';
$logo = function_exists('brandingLogoUrl') ? brandingLogoUrl() : '';
$mc = function_exists('getModuleColors') ? (getModuleColors()['projects'] ?? null) : null;
$accent = is_array($mc) ? $mc[1] : '#7c3aed';
$title = $r ? t('projects.report.page_title', ['name' => $r['project']['name']]) : t('projects.report.not_found_title');
?><!doctype html>
<html lang="<?php echo $e(I18n::getLocale()); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $e($title); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo $e(BASE_URL); ?>favicon.svg">
<style>
    :root { color-scheme: light; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', 'Noto Sans', 'Noto Sans Devanagari', 'Noto Sans Tamil', 'Noto Sans Bengali', Tahoma, sans-serif;
           color: var(--pr-ink, #111); background: var(--pr-desk, #e9ecf1); margin: 0; font-size: var(--font-size-md, 13px); line-height: 1.5; }
    .pr-banner { position: sticky; top: 0; z-index: 5; display: flex; align-items: center; gap: var(--space-3, 12px); padding: var(--space-2, 8px) var(--space-5, 20px);
                 background: var(--pr-accent); color: var(--pr-on-accent, #fff); }
    .pr-banner img { height: 30px; max-width: 140px; object-fit: contain; background: var(--pr-paper, #fff); border-radius: var(--radius-sm, 4px); padding: var(--space-1, 4px) var(--space-1, 4px); }
    .pr-banner .pr-brand { font-size: var(--font-size-sm, 12px); opacity: .85; }
    .pr-banner .pr-what { font-size: var(--font-size-xl, 16px); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .pr-grow { flex: 1; min-width: 0; }
    .pr-btn { font: inherit; font-weight: 600; padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-sm, 4px); border: 1px solid var(--pr-paper, #fff);
              background: var(--pr-paper, #fff); color: var(--pr-accent); text-decoration: none; cursor: pointer; white-space: nowrap; }
    .pr-shell { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: var(--space-5, 20px); padding: var(--space-5, 20px); align-items: start; }
    .pr-panel { position: sticky; top: 70px; background: var(--pr-paper, #fff); border: 1px solid var(--pr-rule, #d5dbe5); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) var(--space-4, 16px); }
    .pr-panel h3 { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: .05em; color: var(--pr-soft, #5b6472); margin: 0 0 var(--space-1, 4px); }
    .pr-panel label { display: flex; gap: var(--space-2, 8px); align-items: flex-start; padding: var(--space-1, 4px) 0; cursor: pointer; }
    .pr-panel label input { margin-top: var(--space-1, 4px); accent-color: var(--pr-accent); }
    .pr-panel .pr-print { width: 100%; margin-top: var(--space-3, 12px); background: var(--pr-accent); color: var(--pr-on-accent, #fff); border-color: var(--pr-accent); display: block; text-align: center; }
    .pr-panel .pr-note { margin-top: var(--space-2, 8px); color: var(--pr-soft, #5b6472); font-size: var(--font-size-sm, 12px); }
    .pr-panel .pr-done { margin-top: var(--space-2, 8px); color: var(--pr-good, #1b5e20); font-size: var(--font-size-sm, 12px); }
    .pr-paper { background: var(--pr-paper, #fff); border-radius: var(--radius-sm, 4px); padding: var(--space-8, 32px) var(--space-8, 32px); max-width: 960px; width: 100%; }
    @media (max-width: 860px) {
        .pr-shell { grid-template-columns: 1fr; padding: var(--space-3, 12px); }
        .pr-panel { position: static; }
        .pr-paper { padding: var(--space-5, 20px) var(--space-4, 16px); }
        .pr-banner img, .pr-banner .pr-brand { display: none; }
    }

    .pr-head { border-left: 5px solid var(--pr-accent); padding: var(--space-1, 4px) 0 var(--space-1, 4px) var(--space-3, 12px); margin-bottom: var(--space-4, 16px); }
    .pr-kicker { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: .08em; color: var(--pr-accent); font-weight: 700; }
    h1 { font-size: var(--font-size-4xl, 24px); margin: var(--space-1, 4px) 0; line-height: 1.25; }
    .pr-sub { color: var(--pr-soft, #555); font-size: var(--font-size-sm, 12px); }
    h2.sec { font-size: var(--font-size-2xl, 18px); margin: var(--space-6, 24px) 0 var(--space-2, 8px); padding-bottom: var(--space-1, 4px); border-bottom: 2px solid var(--pr-accent); }
    h2.sec .num { color: var(--pr-accent); margin-right: var(--space-1, 4px); }
    h3.stage { font-size: var(--font-size-lg, 14px); margin: var(--space-4, 16px) 0 var(--space-1, 4px); }
    table { border-collapse: collapse; width: 100%; margin: var(--space-1, 4px) 0 var(--space-3, 12px); }
    th, td { border: 1px solid var(--pr-line, #ccc); padding: var(--space-1, 4px) var(--space-2, 8px); text-align: left; vertical-align: top; overflow-wrap: anywhere; }
    th { background: var(--pr-head, #f3f4f6); }
    table.kv th { width: 28%; }
    .pr-text { white-space: pre-line; }
    /* Every stage's task table lines up with the next. */
    table.fixed { table-layout: fixed; }
    table.tasks col.c-who { width: 18%; } table.tasks col.c-status { width: 14%; } table.tasks col.c-date { width: 13%; }
    table.raid col.c-type { width: 15%; } table.raid col.c-score { width: 9%; } table.raid col.c-owner { width: 17%; }
    .pr-empty { color: var(--pr-soft, #555); font-style: italic; }
    .late { color: var(--pr-bad, #b71c1c); font-weight: 600; }
    .ok { color: var(--pr-good, #1b5e20); font-weight: 600; }
    .foot { margin-top: var(--space-6, 24px); border-top: 1px solid var(--pr-line, #ccc); padding-top: var(--space-1, 4px); font-size: var(--font-size-sm, 12px); color: var(--pr-soft, #555); }

    /* The timeline: a bar per stage and task, a diamond per milestone, across the plan's dates. */
    .tl { border: 1px solid var(--pr-line, #ccc); margin: var(--space-1, 4px) 0 var(--space-3, 12px); }
    .tl-row { display: grid; grid-template-columns: 30% 1fr; border-top: 1px solid var(--pr-faint, #eceef2); min-height: 22px; break-inside: avoid; }
    .tl-row:first-child { border-top: 0; }
    .tl-row.stage { background: var(--pr-band, #f7f8fa); font-weight: 600; }
    .tl-name { padding: var(--space-1, 4px) var(--space-1, 4px); font-size: var(--font-size-sm, 12px); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-right: 1px solid var(--pr-line, #ccc); }
    .tl-row.task .tl-name { padding-left: var(--space-4, 16px); font-weight: 400; }
    .tl-track { position: relative; }
    .tl-bar { position: absolute; top: 5px; height: 12px; border-radius: var(--radius-sm, 4px); background: var(--pr-accent); min-width: 3px; }
    .tl-row.task .tl-bar { top: 7px; height: 8px; opacity: .75; }
    .tl-bar.done { background: var(--pr-good, #2e7d32); }
    .tl-bar.late { background: var(--pr-bad, #c62828); }
    .tl-dot { position: absolute; top: 6px; width: 10px; height: 10px; transform: translateX(-50%) rotate(45deg); background: var(--pr-ink, #111); }
    .tl-dot.met { background: var(--pr-good, #2e7d32); }
    .tl-dot.missed { background: var(--pr-bad, #c62828); }
    .tl-scale .tl-track { height: 20px; }
    .tl-tick { position: absolute; top: 0; bottom: 0; border-left: 1px solid var(--pr-line, #ccc); padding-left: var(--space-1, 4px); font-size: var(--font-size-xs, 11px); color: var(--pr-soft, #555); white-space: nowrap; }
    .tl-today { position: absolute; top: 0; bottom: 0; border-left: 2px dashed var(--pr-bad, #c62828); }
    .tl-key { font-size: var(--font-size-sm, 12px); color: var(--pr-soft, #555); }

    @page { margin: 15mm 12mm; }
    @media print {
        body { background: var(--pr-paper, #fff); }
        .noprint { display: none !important; }
        .pr-shell { display: block; padding: 0; }
        .pr-paper { padding: 0; max-width: none; }
        h2, h3 { break-after: avoid; }
        tr { break-inside: avoid; }
        a { color: var(--pr-ink, #111); }
        * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
</head>
<body style="--pr-accent: <?php echo $e($accent); ?>">
<?php if (!$r): ?>
    <div class="pr-banner"><div class="pr-grow"><div class="pr-what"><?php echo $T('report.not_found_title'); ?></div></div></div>
    <div class="pr-shell" style="display:block"><div class="pr-paper"><p><?php echo $T('view.not_found'); ?></p></div></div>
</body></html>
<?php return; endif;

$p = $r['project'];
$on = fn(string $s) => in_array($s, $opt['sections'], true);
$printed = array_values(array_filter(ProjectReport::SECTIONS, $on));
$num = array_flip($printed);
$secHead = fn(string $s) => '<h2 class="sec" id="sec-' . $s . '"><span class="num">' . ($num[$s] + 1) . '.</span>' . htmlspecialchars(t('projects.report.sec_' . $s), ENT_QUOTES, 'UTF-8') . '</h2>';
$pid = (int)$p['id'];
$qs = http_build_query(['id' => $pid, 'set' => 1, 's' => $opt['sections'], 'done' => $opt['done'] ? 1 : null, 'print' => 1]);
$prio = projectScaleLabels($conn, 'priority');
$prioIdx = array_search($p['priority'] ?? 'medium', ['low', 'medium', 'high', 'critical'], true);
$tb = $p['methodology'] === 'agile' ? 'sprint' : ($p['methodology'] === 'staged' ? 'stage' : 'phase');
$today = date('Y-m-d');
$isLate = fn(array $t) => empty($t['is_closed']) && !empty($t['due_date']) && substr((string)$t['due_date'], 0, 10) < $today;
$stageName = [];
foreach ($r['stages'] as $s) $stageName[(int)$s['id']] = $s['name'];
?>
<div class="pr-banner noprint">
    <?php if ($logo): ?><img src="<?php echo $e($logo); ?>" alt=""><?php endif; ?>
    <div class="pr-grow"><div class="pr-brand"><?php echo $e($sys); ?> - <?php echo $T('report.kicker'); ?></div>
        <div class="pr-what"><?php echo $e($r['code'] . ' ' . $p['name']); ?></div></div>
    <a class="pr-btn" href="view.php?id=<?php echo $pid; ?>" title="<?php echo $e($p['name']); ?>"><?php echo $T('report.back'); ?></a>
</div>

<div class="pr-shell">
    <form class="pr-panel noprint" method="get" id="prChoices">
        <input type="hidden" name="id" value="<?php echo $pid; ?>">
        <input type="hidden" name="set" value="1">
        <h3><?php echo $T('report.choose'); ?></h3>
        <?php foreach (ProjectReport::SECTIONS as $s): ?>
            <label><input type="checkbox" name="s[]" value="<?php echo $e($s); ?>"<?php echo $on($s) ? ' checked' : ''; ?>> <?php echo $T('report.sec_' . $s); ?></label>
        <?php endforeach; ?>
        <label><input type="checkbox" name="done" value="1"<?php echo $opt['done'] ? ' checked' : ''; ?>> <?php echo $T('report.done_tasks'); ?></label>
        <a class="pr-btn pr-print" href="report.php?<?php echo $e($qs); ?>"><?php echo $T('report.print'); ?></a>
        <?php if ($recorded): ?><div class="pr-done"><?php echo $T('report.recorded'); ?></div><?php endif; ?>
        <div class="pr-note"><?php echo $T('report.print_hint'); ?></div>
        <div class="pr-note"><?php echo $T('report.left_out'); ?></div>
    </form>

    <main class="pr-paper">
        <div class="pr-head">
            <div class="pr-kicker"><?php echo $T('report.kicker'); ?></div>
            <h1><?php echo $e($p['name']); ?></h1>
            <div class="pr-sub"><?php echo $e($r['code']); ?> &middot; <?php echo $T('report.produced', ['when' => TaskEvidence::when($r['produced_utc']), 'name' => (string)($_SESSION['analyst_name'] ?? '')]); ?></div>
        </div>
        <?php if (!$printed): ?><p class="pr-empty"><?php echo $T('report.nothing_chosen'); ?></p><?php endif; ?>

<?php if ($on('overview')): ?>
        <?php echo $secHead('overview'); ?>
        <table class="kv">
            <tr><th><?php echo $T('export.status'); ?></th><td><?php echo $T('status.' . $p['status']); ?></td></tr>
            <?php if (!empty($p['shown_health'])): ?><tr><th><?php echo $T('export.health'); ?></th><td><?php echo $T('health.' . $p['shown_health']); ?></td></tr><?php endif; ?>
            <tr><th><?php echo $T('form.priority'); ?></th><td><?php echo $e($prio[$prioIdx === false ? 1 : $prioIdx] ?? ''); ?></td></tr>
            <tr><th><?php echo $T('method.label'); ?></th><td><?php echo $T('method.' . $p['methodology']); ?></td></tr>
            <tr><th><?php echo $T('export.owner'); ?></th><td><?php echo $e($p['owner_name'] ?? '-'); ?></td></tr>
            <tr><th><?php echo $T('export.start'); ?></th><td><?php echo $date($p['start_date']); ?></td></tr>
            <tr><th><?php echo $T('export.target'); ?></th><td><?php echo $date($p['target_end_date']); ?></td></tr>
            <?php if (!empty($p['actual_end_date'])): ?><tr><th><?php echo $T('export.finished'); ?></th><td><?php echo $date($p['actual_end_date']); ?></td></tr><?php endif; ?>
            <tr><th><?php echo $T('export.progress'); ?></th><td><?php echo $T('report.progress_value', ['done' => $r['all_done'], 'total' => $r['all_total'], 'pct' => $r['all_total'] ? (int)round(100 * $r['all_done'] / $r['all_total']) : 0]); ?>
                <?php if ($r['overdue']): ?> &middot; <span class="late"><?php echo $T('report.overdue_value', ['count' => $r['overdue']]); ?></span><?php endif; ?></td></tr>
        </table>
        <?php if (!empty($p['summary'])): ?><h3 class="stage"><?php echo $T('report.summary'); ?></h3><p class="pr-text"><?php echo $e($p['summary']); ?></p><?php endif; ?>
        <?php if (!empty($p['goal'])): ?><h3 class="stage"><?php echo $T('report.goal'); ?></h3><p class="pr-text"><?php echo $e($p['goal']); ?></p><?php endif; ?>
<?php endif; ?>

<?php if ($on('plan')): ?>
        <?php echo $secHead('plan'); ?>
        <?php if (!$r['stages']): ?><p class="pr-empty"><?php echo $T('report.no_stages'); ?></p><?php else: ?>
        <table>
            <tr><th><?php echo $T('timebox.' . $tb); ?></th><th><?php echo $T('report.dates'); ?></th><th><?php echo $T('plan.stage_status'); ?></th><th><?php echo $T('export.tasks_done'); ?></th></tr>
            <?php foreach ($r['stages'] as $s): ?>
            <tr><td><strong><?php echo $e($s['name']); ?></strong><?php if (!empty($s['goal'])): ?><div class="pr-sub pr-text"><?php echo $e($s['goal']); ?></div><?php endif; ?></td>
                <td><?php echo $date($s['start_date']); ?> - <?php echo $date($s['end_date']); ?></td>
                <td><?php echo $T('stage_status.' . ($s['status'] ?? 'planned')); ?></td>
                <td><?php echo (int)$s['task_done']; ?> / <?php echo (int)$s['task_total']; ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
        <h3 class="stage"><?php echo $T('milestones.heading'); ?></h3>
        <?php if (!$r['milestones']): ?><p class="pr-empty"><?php echo $T('report.no_milestones'); ?></p><?php else: ?>
        <table>
            <tr><th><?php echo $T('milestones.name'); ?></th><th><?php echo $T('milestones.stage'); ?></th><th><?php echo $T('milestones.date'); ?></th><th><?php echo $T('report.state'); ?></th></tr>
            <?php foreach ($r['milestones'] as $m):
                $st = (string)($m['state'] ?? 'due');
                $stTxt = $st === 'done' ? (!empty($m['met']) ? t('projects.milestones.state_met') : t('projects.milestones.state_done')) : t('projects.milestones.state_' . ($st === 'missed' ? 'missed' : 'due')); ?>
            <tr><td><?php echo $e($m['name']); ?></td><td><?php echo $e($m['stage_name'] ?? t('projects.milestones.whole_project')); ?></td>
                <td><?php echo $date($m['due_date']); ?><?php if (!empty($m['done_date'])): ?><div class="pr-sub"><?php echo $T('milestones.done_on'); ?> <?php echo $date($m['done_date']); ?></div><?php endif; ?></td>
                <td class="<?php echo $st === 'missed' ? 'late' : ($st === 'done' ? 'ok' : ''); ?>"><?php echo $e($stTxt); ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
<?php endif; ?>

<?php if ($on('timeline')): ?>
        <?php echo $secHead('timeline');
        $span = ProjectReport::span($r);
        if (!$span): ?><p class="pr-empty"><?php echo $T('timeline.empty'); ?></p><?php else:
            [$from, $to] = $span;
            $f0 = strtotime($from); $days = max(1, (strtotime($to) - $f0) / 86400);
            $pos = fn($d) => max(0, min(100, (strtotime(substr((string)$d, 0, 10)) - $f0) / 86400 / $days * 100));
            $bar = function ($a, $b, string $cls) use ($pos) {
                $l = min(99.4, $pos($a)); $w = min(100 - $l, max(0.6, $pos($b) - $l));
                return '<span class="tl-bar ' . $cls . '" style="left:' . round($l, 2) . '%;width:' . round($w, 2) . '%"></span>';
            };
            // Month ticks; their labels in the reader's language where intl is installed.
            $fmt = class_exists('IntlDateFormatter') ? new IntlDateFormatter(str_replace('-', '_', I18n::getLocale()), IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, 'MMM yyyy') : null;
            $ticks = '';
            $m = strtotime(date('Y-m-01', $f0)); if ($m < $f0) $m = strtotime('+1 month', $m);
            $step = $days > 400 ? 3 : 1;
            for (; $m <= strtotime($to); $m = strtotime("+$step month", $m)) {
                $ticks .= '<span class="tl-tick" style="left:' . round($pos(date('Y-m-d', $m)), 2) . '%">' . $e($fmt ? $fmt->format($m) : date('Y-m', $m)) . '</span>';
            }
            $todayMark = ($today >= $from && $today <= $to) ? '<span class="tl-today" style="left:' . round($pos($today), 2) . '%" title="' . $T('timeline.today') . '"></span>' : '';
            $undated = 0; ?>
        <div class="tl">
            <div class="tl-row tl-scale"><div class="tl-name"></div><div class="tl-track"><?php echo $ticks; ?></div></div>
            <?php if ($r['milestones']): ?>
            <div class="tl-row stage"><div class="tl-name"><?php echo $T('milestones.heading'); ?></div><div class="tl-track"><?php echo $todayMark;
                foreach ($r['milestones'] as $m) if (!empty($m['due_date'])) echo '<span class="tl-dot ' . (($m['state'] ?? '') === 'missed' ? 'missed' : (($m['state'] ?? '') === 'done' ? 'met' : '')) . '" style="left:' . round($pos($m['due_date']), 2) . '%" title="' . $e($m['name']) . '"></span>'; ?></div></div>
            <?php endif;
            $groups = $r['stages']; $groups[] = ['id' => 0, 'name' => t('projects.timeline.unassigned', ['timebox' => t('projects.timebox.' . $tb)]), 'start_date' => null, 'end_date' => null];
            foreach ($groups as $s):
                $list = $r['by_stage'][(int)$s['id']] ?? [];
                if ((int)$s['id'] === 0 && !$list) continue; ?>
            <div class="tl-row stage"><div class="tl-name" title="<?php echo $e($s['name']); ?>"><?php echo $e($s['name']); ?></div><div class="tl-track"><?php echo $todayMark;
                if (!empty($s['start_date']) && !empty($s['end_date'])) echo $bar($s['start_date'], $s['end_date'], ($s['status'] ?? '') === 'closed' ? 'done' : ''); ?></div></div>
                <?php foreach ($list as $t):
                    $a = $t['start_date'] ?: $t['due_date']; $b = $t['due_date'] ?: $t['start_date'];
                    if (!$a) { $undated++; continue; } ?>
            <div class="tl-row task"><div class="tl-name" title="<?php echo $e($t['title']); ?>"><?php echo $e($t['title']); ?></div><div class="tl-track"><?php echo $todayMark . $bar($a, $b, !empty($t['is_closed']) ? 'done' : ($isLate($t) ? 'late' : '')); ?></div></div>
                <?php endforeach;
            endforeach; ?>
        </div>
        <div class="tl-key"><?php echo $T('report.timeline_key', ['from' => $dateRaw($from), 'to' => $dateRaw($to)]); ?><?php if ($undated): ?> &middot; <?php echo $T('timeline.undated', ['count' => $undated]); ?><?php endif; ?></div>
        <?php endif; ?>
<?php endif; ?>

<?php if ($on('people')): ?>
        <?php echo $secHead('people'); ?>
        <?php if (!$r['people']): ?><p class="pr-empty"><?php echo $T('report.no_people'); ?></p><?php else: ?>
        <table>
            <tr><th><?php echo $T('export.name'); ?></th><th><?php echo $T('people.role'); ?></th><th><?php echo $T('report.organisation'); ?></th></tr>
            <?php foreach ($r['people'] as $m):
                $kind = t('projects.people.kind_label_' . $m['kind']);
                if ($kind === 'projects.people.kind_label_' . $m['kind']) $kind = ''; ?>
            <tr><td><?php echo $e($m['name']); ?><?php if ($kind !== '' || !empty($m['job_title'])): ?><div class="pr-sub"><?php echo $e(implode(' - ', array_filter([$kind, $m['job_title'] ?? '']))); ?></div><?php endif; ?></td>
                <td><?php echo $e($m['role'] ?? t('projects.people.no_role')); ?></td>
                <td><?php echo $e($m['organisation'] ?? '-'); ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
<?php endif; ?>

<?php if ($on('tasks')): ?>
        <?php echo $secHead('tasks'); ?>
        <?php if (!$r['tasks']): ?><p class="pr-empty"><?php echo $T('report.no_tasks'); ?></p><?php else:
            $groups = $r['stages']; $groups[] = ['id' => 0, 'name' => t('projects.timeline.unassigned', ['timebox' => t('projects.timebox.' . $tb)])];
            foreach ($groups as $s):
                $list = $r['by_stage'][(int)$s['id']] ?? [];
                if (!$list) continue; ?>
        <h3 class="stage"><?php echo $e($s['name']); ?></h3>
        <table class="fixed tasks"><colgroup><col><col class="c-who"><col class="c-status"><col class="c-date"><col class="c-date"></colgroup>
            <tr><th><?php echo $T('report.task'); ?></th><th><?php echo $T('plan.assignee'); ?></th><th><?php echo $T('export.status'); ?></th><th><?php echo $T('export.start'); ?></th><th><?php echo $T('plan.due'); ?></th></tr>
            <?php foreach ($list as $t): ?>
            <tr><td><?php echo $e($t['title']); ?></td>
                <td><?php echo $e($t['assignee_name'] ?: ($t['team_name'] ?: t('projects.plan.unassigned_person'))); ?></td>
                <td class="<?php echo !empty($t['is_closed']) ? 'ok' : ''; ?>"><?php echo $e($t['status_name'] ?? ''); ?><?php if (!empty($t['is_closed']) && !empty($t['completed_datetime'])): ?><div class="pr-sub"><?php echo $date($t['completed_datetime']); ?></div><?php endif; ?></td>
                <td><?php echo $date($t['start_date']); ?></td>
                <td class="<?php echo $isLate($t) ? 'late' : ''; ?>"><?php echo $date($t['due_date']); ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endforeach; endif; ?>
<?php endif; ?>

<?php if ($on('raid')): ?>
        <?php echo $secHead('raid'); ?>
        <?php if (!$r['raid']): ?><p class="pr-empty"><?php echo $T('report.no_raid'); ?></p><?php else: ?>
        <table class="fixed raid"><colgroup><col class="c-type"><col><col class="c-score"><col class="c-owner"><col></colgroup>
            <tr><th><?php echo $T('export.type'); ?></th><th><?php echo $T('raid.title'); ?></th><th><?php echo $T('export.score'); ?></th><th><?php echo $T('raid.owner'); ?></th><th><?php echo $T('raid.plan'); ?></th></tr>
            <?php foreach ($r['raid'] as $x): ?>
            <tr><td><?php echo $T('raid.' . $x['type']); ?></td><td><?php echo $e($x['title']); ?></td>
                <td><?php echo in_array($x['type'], ['risk', 'issue'], true) && (int)($x['score'] ?? 0) > 0 ? (int)$x['score'] : '-'; ?></td>
                <td><?php echo $e($x['owner_name'] ?? t('projects.raid.nobody')); ?></td>
                <td class="pr-text"><?php echo $e($x['response_plan'] ?? ''); ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
<?php endif; ?>

        <div class="foot"><?php echo $e($sys); ?> &middot; <?php echo $e($r['code']); ?> &middot; <?php echo $T('report.produced', ['when' => TaskEvidence::when($r['produced_utc']), 'name' => (string)($_SESSION['analyst_name'] ?? '')]); ?></div>
    </main>
</div>
<script>
// A tick reloads the report with the new choices; Print reloads with ?print=1 (recorded), then prints.
document.querySelectorAll('#prChoices input[type=checkbox]').forEach(function (c) { c.addEventListener('change', function () { document.getElementById('prChoices').submit(); }); });
<?php if ($print): ?>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });<?php endif; ?>
</script>
</body>
</html>
