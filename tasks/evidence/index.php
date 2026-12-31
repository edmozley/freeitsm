<?php
/**
 * Tasks -> Evidence (#181) - every repeating series, and the way into its evidence report.
 *
 * Lists series from their rule history as well as their tasks, so a series that was
 * stopped, finished, or whose every occurrence has been deleted is still here and its
 * evidence still reachable (Dr4inder on #181: removed records must stay accessible if
 * the series is removed). The task window links to the same report for one series.
 *
 * Gated like the report: module access, then "Run the evidence report" where Tasks ->
 * Settings -> Evidence restricts it. Series in companies the viewer cannot see are left out.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/rbac.php';
require_once '../../includes/task_evidence.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('tasks');
$conn = connectToDatabase();
$analystId = (int)$_SESSION['analyst_id'];
$mayRun = analystMayAct($conn, $analystId, Cap::TASKS_EVIDENCE_REPORT);
$series = $mayRun ? TaskEvidence::seriesList($conn, $analystId) : [];

$current_page = 'evidence';
$path_prefix = '../../';
$translationNamespaces = ['common', 'tasks'];
$T = fn($k, $p = []) => htmlspecialchars(t('tasks.evidence.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tasks', t('tasks.nav.evidence'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/tasks.css?v=68">
    <link rel="stylesheet" href="../../assets/css/task-evidence.css?v=2">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-analyst-id="<?php echo $analystId; ?>">
    <?php include '../includes/header.php'; ?>

    <div class="ev-page">
        <h2><?php echo $T('list_heading'); ?></h2>
        <p class="ev-intro"><?php echo $T('list_intro'); ?></p>

        <?php if (!$mayRun): ?>
            <div class="ev-empty"><?php echo $T('no_permission'); ?></div>
        <?php elseif (!$series): ?>
            <div class="ev-empty"><?php echo $T('list_none'); ?></div>
        <?php else:
            /* GH #642: find a series - by name or schedule, state, how often, and who has its newest
               occurrence. Filtered in the page (the list is already here), kept in the address. The
               choices offered are only the ones the list contains. */
            $states = array_values(array_unique(array_column($series, 'state')));
            $freqs = array_values(array_filter(array_unique(array_column($series, 'freq'))));
            $people = [];
            foreach ($series as $s) { if ($s['assignee_id']) $people[$s['assignee_id']] = $s['assignee_name'] ?: ('#' . $s['assignee_id']); }
            asort($people, SORT_NATURAL | SORT_FLAG_CASE);
            $anyUnassigned = (bool)array_filter($series, fn($s) => !$s['assignee_id']);
        ?>
        <div class="ev-filters" id="evFilters">
            <input type="search" id="evQ" autocomplete="off" placeholder="<?php echo $T('filter_search'); ?>" aria-label="<?php echo $T('filter_search'); ?>">
            <label><?php echo $T('filter_state'); ?> <select id="evState"><option value=""><?php echo $T('filter_any'); ?></option>
                <?php foreach ($states as $st): ?><option value="<?php echo htmlspecialchars($st); ?>"><?php echo $T('state_' . $st); ?></option><?php endforeach; ?></select></label>
            <label><?php echo $T('filter_freq'); ?> <select id="evFreq"><option value=""><?php echo $T('filter_any'); ?></option>
                <?php foreach (['daily', 'weekly', 'monthly', 'yearly'] as $f): if (in_array($f, $freqs, true)): ?><option value="<?php echo $f; ?>"><?php echo htmlspecialchars(t('tasks.recur.freq_' . $f)); ?></option><?php endif; endforeach; ?></select></label>
            <label><?php echo $T('filter_assignee'); ?> <select id="evWho"><option value=""><?php echo $T('filter_any'); ?></option>
                <?php foreach ($people as $pid => $pname): ?><option value="<?php echo (int)$pid; ?>"><?php echo htmlspecialchars($pname); ?></option><?php endforeach; ?>
                <?php if ($anyUnassigned): ?><option value="0"><?php echo $T('filter_unassigned'); ?></option><?php endif; ?></select></label>
            <button type="button" class="btn btn-secondary btn-sm" id="evClear" hidden><?php echo $T('filter_clear'); ?></button>
            <span class="ev-sub" id="evCount"></span>
        </div>
        <div class="ev-empty" id="evNone" hidden><?php echo $T('filter_none'); ?></div>
        <div class="ev-table-wrap" id="evWrap">
        <table class="ev-table">
            <thead><tr>
                <th><?php echo $T('col_series'); ?></th>
                <th><?php echo $T('col_rule'); ?></th>
                <th><?php echo $T('col_state'); ?></th>
                <th><?php echo $T('col_occurrences'); ?></th>
                <th><?php echo $T('col_last_due'); ?></th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($series as $s): ?>
                <tr class="ev-series" data-text="<?php echo htmlspecialchars(mb_strtolower($s['title'] . ' ' . TaskEvidence::describeRule($s['rule']))); ?>" data-state="<?php echo htmlspecialchars($s['state']); ?>" data-freq="<?php echo htmlspecialchars((string)$s['freq']); ?>" data-who="<?php echo (int)$s['assignee_id']; ?>">
                    <td><strong><?php echo htmlspecialchars($s['title']); ?></strong></td>
                    <td class="ev-sub"><?php echo htmlspecialchars(TaskEvidence::describeRule($s['rule'])); ?></td>
                    <td><span class="ev-pill ev-state-<?php echo htmlspecialchars($s['state']); ?>"><?php echo $T('state_' . $s['state']); ?></span></td>
                    <td><?php echo (int)$s['occurrences']; ?><?php if ($s['removed']): ?> <span class="ev-sub"><?php echo $T('n_removed', ['n' => $s['removed']]); ?></span><?php endif; ?></td>
                    <td class="ev-sub"><?php echo $s['last_due'] ? htmlspecialchars(TaskEvidence::day($s['last_due'])) : '-'; ?></td>
                    <td><a class="btn btn-secondary btn-sm" href="report.php?series=<?php echo (int)$s['id']; ?>"><?php echo $T('open'); ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <script>
        /* GH #642: the list's filters - every word typed must match the name or the schedule; the
           choices are kept in the address (?q=&state=&freq=&who=) so a filtered list can be bookmarked. */
        (function () {
            const $ = id => document.getElementById(id);
            const els = { q: $('evQ'), state: $('evState'), freq: $('evFreq'), who: $('evWho') };
            const rows = Array.from(document.querySelectorAll('tr.ev-series'));
            const url = new URL(location.href);
            Object.keys(els).forEach(k => {
                const v = url.searchParams.get(k);
                if (v !== null && (k === 'q' || Array.from(els[k].options).some(o => o.value === v))) els[k].value = v;
            });
            function apply() {
                const words = els.q.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
                let shown = 0;
                rows.forEach(r => {
                    const ok = words.every(w => r.dataset.text.includes(w))
                        && (!els.state.value || r.dataset.state === els.state.value)
                        && (!els.freq.value || r.dataset.freq === els.freq.value)
                        && (els.who.value === '' || r.dataset.who === els.who.value);
                    r.hidden = !ok;
                    if (ok) shown++;
                });
                const filtered = Object.values(els).some(e => e.value !== '');
                $('evCount').textContent = filtered ? window.t('tasks.evidence.filter_count', { shown: shown, total: rows.length }) : '';
                $('evClear').hidden = !filtered;
                $('evNone').hidden = shown > 0;
                $('evWrap').hidden = shown === 0;
                const u = new URL(location.href);
                Object.keys(els).forEach(k => { if (els[k].value !== '') u.searchParams.set(k, els[k].value); else u.searchParams.delete(k); });
                history.replaceState(null, '', u);
            }
            Object.values(els).forEach(e => e.addEventListener(e.tagName === 'SELECT' ? 'change' : 'input', apply));
            $('evClear').addEventListener('click', () => { Object.values(els).forEach(e => { e.value = ''; }); apply(); els.q.focus(); });
            apply();
        })();
        </script>
        <?php endif; ?>
    </div>
</body>
</html>
