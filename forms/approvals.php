<?php
/**
 * Catalogue-request approvals inbox (#928).
 *
 * Where a designated approver signs off (or turns down) the catalogue requests waiting
 * on them. Approving raises the ticket; rejecting records the decision. Modelled on the
 * Change Management approvals inbox, scoped to the Forms module.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/version.php';   // named in the diagnostic report below
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
// Forms access, or named as an approver (#180 Part 3): an approver no longer needs the
// whole Forms module to decide the requests sent to them.
require_once '../includes/catalogue_approvals.php';
$caConn = connectToDatabase();
if (!catalogueApproverCanEnter($caConn, (int)$_SESSION['analyst_id'])) {
    requireModuleAccess('forms');   // the ordinary bounce
}
$caFullAccess = analystCanAccessModule($caConn, (int)$_SESSION['analyst_id'], 'forms');

$current_page = 'approvals';
$path_prefix = '../';
$translationNamespaces = ['common', 'forms'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('forms', t('forms.nav.approvals'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <!-- inbox.css carries the shared header/nav styles (.header, .nav-btn); forms.css
         the module chrome. Same set forms/index.php loads. -->
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/forms.css">
    <style>
        .ca-container { display: flex; height: calc(100vh - 48px); background: var(--app-bg, #f5f5f5); }
        .ca-sidebar { width: 260px; background: var(--surface, #fff); border-right: 1px solid var(--border, #ddd); padding: var(--space-5, 20px); display: flex; flex-direction: column; gap: 6px; }
        .ca-sidebar h3 { font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text-dim, #888); text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 10px; }
        .ca-filter { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; border-radius: var(--radius-md, 6px); cursor: pointer; font-size: var(--font-size-lg, 14px); color: var(--text, #333); transition: background 0.15s; }
        .ca-filter:hover { background: var(--surface-hover, #f5f5f5); }
        .ca-filter.active { background: var(--accent-soft, #e8f4fd); color: var(--accent, #0078d4); font-weight: 600; }
        .ca-filter .cnt { font-size: var(--font-size-sm, 12px); background: var(--border-soft, #eee); color: var(--text-muted, #666); padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-weight: 600; min-width: 20px; text-align: center; }
        .ca-filter.active .cnt { background: var(--accent, #0078d4); color: var(--on-accent, #fff); }
        .ca-main { flex: 1; overflow-y: auto; padding: var(--space-6, 24px) 30px; }
        .ca-main h2 { margin: 0 0 var(--space-5, 20px); font-size: var(--font-size-3xl, 20px); color: var(--text, #333); }
        /* 7.0.0 PO stage 2: purchase orders waiting on me, above the requests. */
        .ca-po-waiting { border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); background: var(--surface); padding: var(--space-4, 16px); margin: 0 0 var(--space-6, 24px); }
        .ca-po-waiting h2 { font-size: var(--font-size-xl, 16px); margin: 0 0 var(--space-2, 8px); }
        .ca-po-waiting ul { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: var(--space-2, 8px); }
        .ca-po-step { color: var(--text-muted); font-size: var(--font-size-sm, 12px); margin-left: var(--space-2, 8px); }
        .ca-card { background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); padding: var(--space-4, 16px) var(--space-5, 20px); margin-bottom: var(--space-3, 12px); box-shadow: 0 1px 3px var(--shadow, rgba(0,0,0,0.06)); border-left: 4px solid var(--warning-border, #f0d9a8); }
        .ca-card-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--space-2, 8px); gap: var(--space-3, 12px); }
        .ca-card-title { font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); }
        .ca-card-meta { display: flex; flex-wrap: wrap; gap: var(--space-4, 16px); font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-bottom: var(--space-3, 12px); }
        .ca-card-meta .lbl { font-weight: 600; color: var(--text-faint, #999); }
        .ca-answers { border: 1px solid var(--border-soft, #eee); border-radius: var(--radius-md, 6px); background: var(--surface-2, #fafafa); padding: var(--space-1, 4px) 0; margin-bottom: var(--space-3, 12px); }
        .ca-answer { display: flex; gap: var(--space-3, 12px); padding: 6px var(--space-3, 12px); font-size: var(--font-size-md, 13px); }
        .ca-answer .a-lbl { font-weight: 600; color: var(--text-muted, #666); flex: 0 0 40%; }
        .ca-answer .a-val { color: var(--text, #333); white-space: pre-wrap; }
        .ca-comment { width: 100%; padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-md, 13px); font-family: inherit; background: var(--surface, #fff); color: var(--text, #333); margin-bottom: 10px; resize: vertical; min-height: 38px; }
        .ca-actions { display: flex; gap: 10px; }
        .ca-btn { padding: var(--space-2, 8px) var(--space-4, 16px); border: none; border-radius: 5px; cursor: pointer; font-size: var(--font-size-md, 13px); font-weight: 500; }
        .ca-btn-secondary { background: var(--surface, #fff); color: var(--text, #333); border: 1px solid var(--border, #ddd); }   /* Move (GH #220) */
        .ca-btn-approve { background: var(--success-accent, #16a34a); color: #fff; }
        .ca-btn-reject { background: var(--surface, #fff); color: var(--danger-accent, #d13438); border: 1px solid var(--danger-accent, #d13438); }
        .ca-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .ca-badge { font-size: var(--font-size-xs, 11px); font-weight: 600; padding: 2px 9px; border-radius: var(--radius-xl, 10px); }
        .ca-badge.approved { background: var(--success-bg, #dcfce7); color: var(--success-text, #166534); }
        .ca-badge.rejected { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); }
        .ca-decided-note { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        /* Team approvals (GH #220): progress, the votes so far, a stuck request, the
           administrator's moves and overrides, and the Move panel. */
        .ca-progress { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, 8px); margin: 10px 0 var(--space-1, 4px); font-size: var(--font-size-md, 13px); }
        .ca-progress strong { color: var(--text, #333); }
        .ca-votes { margin: var(--space-1, 4px) 0 var(--space-2, 8px); padding: 0; list-style: none; font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .ca-votes li { padding: 2px 0; }
        .ca-vote-approved { color: var(--success-text, #166534); font-weight: 600; }
        .ca-vote-rejected { color: var(--danger-text, #991b1b); font-weight: 600; }
        .ca-stuck, .ca-override-hint { margin: var(--space-2, 8px) 0; padding: var(--space-2, 8px) 11px; border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
        .ca-event { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); margin: 2px 0; }
        /* GH #160: the step trail - passed, the one it is on, waiting, skipped. */
        .ca-steps { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
        .ca-step { font-size: var(--font-size-sm, 12px); padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); border: 1px solid var(--border, #ddd); color: var(--text-muted, #666); }
        .ca-step-passed { background: var(--success-bg, #dcfce7); color: var(--success-text, #166534); border-color: transparent; }
        .ca-step-current { border-color: var(--accent, #0078d4); color: var(--text, #333); font-weight: 600; }
        .ca-step-skipped { text-decoration: line-through; opacity: 0.7; }
        .ca-move { display: none; gap: var(--space-2, 8px); flex-wrap: wrap; align-items: center; margin-top: 10px; }
        .ca-move.open { display: flex; }
        /* #298: changing a waiting request's answers. */
        .ca-edit { display: none; margin-top: var(--space-3, 12px); padding: var(--space-3, 12px) 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface-2, #fafafa); }
        .ca-edit.open { display: block; }
        .ca-edit-hint { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin: 0 0 10px; }
        .ca-edit-row { display: grid; grid-template-columns: minmax(140px, 220px) 1fr; gap: 10px; align-items: start; padding: 6px 0; }
        .ca-edit-row > label { font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--text, #333); padding-top: 7px; }
        .ca-edit-row input[type="text"], .ca-edit-row input[type="email"], .ca-edit-row input[type="number"],
        .ca-edit-row input[type="date"], .ca-edit-row input[type="time"], .ca-edit-row input[type="datetime-local"],
        .ca-edit-row select, .ca-edit-row textarea, .ca-edit-reason {
            width: 100%; box-sizing: border-box; padding: 7px 9px; border: 1px solid var(--border, #ddd); border-radius: 5px;
            font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); font-family: inherit;
        }
        .ca-edit-row textarea { min-height: 64px; resize: vertical; }
        .ca-edit-ticks { display: flex; flex-wrap: wrap; gap: 6px 14px; padding-top: 6px; }
        .ca-edit-ticks label { display: inline-flex; gap: 5px; align-items: center; font-size: var(--font-size-md, 13px); }
        .ca-edit-locked { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); padding-top: 7px; }
        .ca-edit-locked em { font-style: normal; color: var(--text-dim, #999); margin-left: 6px; }
        .ca-edit-reason { margin-top: var(--space-2, 8px); }
        .ca-event-change { font-size: var(--font-size-md, 13px); }
        .ca-move select, .ca-move input { padding: 7px 9px; border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
        .ca-move input[type=text] { flex: 1; min-width: 160px; }
        .ca-move input[type=number] { width: 70px; }
        .ca-decided-note a { color: var(--accent, #0078d4); }
        .ca-empty { text-align: center; padding: 60px var(--space-5, 20px); color: var(--text-faint, #999); }
        .ca-empty h3 { font-size: var(--font-size-xl, 16px); color: var(--text-muted, #666); margin: 0 0 6px; }
        .ca-empty p { font-size: var(--font-size-md, 13px); margin: 0; }

        /* The list could not be loaded. Left-aligned and plain rather than
           centred like .ca-empty: this is something to read and copy, not a
           decorative "nothing here" state. Every colour is a theme token, so it
           is legible in dark mode too. */
        .ca-error { max-width: 760px; margin: var(--space-6, 24px) auto; background: var(--surface, #fff); border: 1px solid var(--danger-border, #f3c9c9); border-left: 4px solid var(--danger-accent, #d13438); border-radius: var(--radius-lg, 8px); padding: var(--space-5, 20px) 22px; }
        .ca-error h3 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); }
        .ca-error p { margin: 0 0 14px; font-size: var(--font-size-lg, 14px); line-height: 1.5; color: var(--text-muted, #666); }
        .ca-error pre { margin: 0; padding: var(--space-3, 12px) 14px; background: var(--surface-2, #fafafa); border: 1px solid var(--border-soft, #eee); border-radius: var(--radius-md, 6px); font-family: ui-monospace, Consolas, monospace; font-size: var(--font-size-sm, 12px); line-height: 1.5; color: var(--text, #333); white-space: pre-wrap; word-break: break-word; max-height: 320px; overflow-y: auto; }
        .ca-error-actions { display: flex; align-items: center; gap: var(--space-3, 12px); margin-top: var(--space-3, 12px); flex-wrap: wrap; }
        .ca-error-note { font-size: var(--font-size-sm, 12px); color: var(--text-faint, #999); flex: 1 1 260px; }
    </style>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <!-- The diagnostic box offers a Copy button. navigator.clipboard is undefined
         outside a secure context, which a self-hosted install often is. -->
    <script src="../assets/js/clipboard.js?v=1"></script>
    <!-- Mobile layer. Linked AFTER this page's inline <style> on purpose: the
         mobile rules must win on equal specificity, and a link placed above it
         would silently lose to the desktop block below (the load-order trap). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body>
    <?php include 'includes/header.php'; ?>

    <div class="ca-container">
        <div class="ca-sidebar">
            <h3><?php echo htmlspecialchars(t('forms.approval.filter')); ?></h3>
            <div class="ca-filter active" data-filter="mine" onclick="setFilter('mine')">
                <span><?php echo htmlspecialchars(t('forms.approval.filter_mine')); ?></span>
                <span class="cnt" id="cntMine">0</span>
            </div>
            <?php if ($caFullAccess): /* every pending request and its answers - Forms users only (#180) */ ?>
            <div class="ca-filter" data-filter="all" onclick="setFilter('all')">
                <span><?php echo htmlspecialchars(t('forms.approval.filter_all')); ?></span>
                <span class="cnt" id="cntAll">0</span>
            </div>
            <?php endif; ?>
            <div class="ca-filter" data-filter="decided" onclick="setFilter('decided')">
                <span><?php echo htmlspecialchars(t('forms.approval.filter_decided')); ?></span>
                <span class="cnt" id="cntDecided">0</span>
            </div>
        </div>

        <div class="ca-main">
            <?php
            // 7.0.0 PO stage 2: one place for everything waiting on me (decision 4) - purchase
            // orders whose current step I may decide, each opening the PO, where it is decided.
            // Only with the Purchase orders module (the PO page needs it), only when there are some.
            $caPos = [];
            try {
                if (moduleIsEnabled($caConn, 'purchase-orders') && analystCanAccessModule($caConn, (int)$_SESSION['analyst_id'], 'purchase-orders')) {
                    require_once '../includes/services/purchase_orders.php';
                    if (approvalsReady($caConn)) {
                        foreach (approvalWaitingFor($caConn, (int)$_SESSION['analyst_id']) as $w) {
                            if ($w['subject_type'] === 'purchase_order') $caPos[] = $w;
                        }
                    }
                }
            } catch (Throwable $e) { $caPos = []; }
            if ($caPos): ?>
            <div class="ca-po-waiting">
                <h2><?php echo htmlspecialchars(t('forms.approval.po_waiting', ['n' => count($caPos)])); ?></h2>
                <ul>
                <?php foreach ($caPos as $w): ?>
                    <li><a href="../<?php echo htmlspecialchars($w['url']); ?>"><strong><?php echo htmlspecialchars((string)$w['number']); ?></strong> - <?php echo htmlspecialchars($w['title']); ?></a>
                        <span class="ca-po-step"><?php echo htmlspecialchars($w['step']); ?></span></li>
                <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
            <h2 id="caTitle"><?php echo htmlspecialchars(t('forms.approval.inbox_heading')); ?></h2>
            <div id="caList"><div class="ca-empty"><p><?php echo htmlspecialchars(t('forms.approval.loading')); ?></p></div></div>
        </div>
    </div>

    <script>
        // showToast is provided by the shared header (renderWaffleMenuJS loads toast.js).
        const API_BASE = '../api/forms/';
        // Read from includes/version.php, never written out as a literal - a
        // hardcoded number here would still say 2.3.1 three releases from now,
        // and a diagnostic that misreports the version is worse than one that
        // omits it.
        const APP_VERSION = <?php echo json_encode(freeitsmVersion()); ?>;
        let currentFilter = 'mine';

        document.addEventListener('DOMContentLoaded', loadApprovals);

        function setFilter(f) {
            currentFilter = f;
            document.querySelectorAll('.ca-filter').forEach(el => el.classList.toggle('active', el.dataset.filter === f));
            loadApprovals();
        }

        async function loadApprovals() {
            const list = document.getElementById('caList');
            list.innerHTML = '<div class="ca-empty"><p>' + esc(window.t('forms.approval.loading')) + '</p></div>';
            const url = API_BASE + 'catalogue_approvals.php?filter=' + currentFilter;
            let res = null, body = '';
            try {
                res = await fetch(url);
                /* 🔴 TEXT FIRST, THEN PARSE — never res.json() straight off.
                   res.json() throws on a body that is not JSON and throws the
                   body away with it, leaving nothing to show and nothing to
                   send. A body that is not JSON is exactly what #1850 looked
                   like: a PHP warning printed ahead of the JSON, which this
                   screen could only report as the bare word "Error". Reading
                   the text first means the one thing that identifies the fault
                   survives the failure. */
                body = await res.text();
                const data = JSON.parse(body);
                if (!data.success) {
                    showApprovalError(url, res, body, data.error || '');
                    return;
                }
                document.getElementById('cntMine').textContent = data.counts.mine;
                if (document.getElementById('cntAll')) document.getElementById('cntAll').textContent = data.counts.all;
                document.getElementById('cntDecided').textContent = data.counts.decided;
                renderApprovals(data.items);
            } catch (e) {
                showApprovalError(url, res, body, e && e.message ? e.message : String(e));
            }
        }

        /**
         * What to show when the list cannot be loaded.
         *
         * 🔑 The point is not to look tidy, it is to end the round trip in which
         * somebody reports "it says Error" and nobody can act on it. Everything
         * here is what a maintainer would otherwise have to ask for: which
         * screen, which request, the HTTP status, what the server actually sent,
         * and the version it was sent by.
         *
         * ⚠️ The RAW BODY is the valuable part and the part with a cost: a PHP
         * fatal names file paths, and a database failure can name the host and
         * user. It is shown anyway — this screen already requires a signed-in
         * analyst with Forms access, and a diagnostic that hides the diagnosis
         * is not worth having — but the box says plainly that it should be
         * glanced at before being passed on. Truncated, because nobody needs
         * fifty kilobytes of stack trace to identify a fault.
         */
        function showApprovalError(url, res, body, problem) {
            const MAX = 800;
            const raw = (body || '').trim();
            const shown = raw.length > MAX ? raw.slice(0, MAX) + '\n… (' + (raw.length - MAX) + ' more characters)' : raw;

            const report = [
                'FreeITSM ' + APP_VERSION,
                'When:    ' + new Date().toISOString(),
                'Screen:  Forms > Approvals (showing: ' + currentFilter + ')',
                'Request: ' + url,
                'Status:  ' + (res ? res.status + ' ' + res.statusText : 'no response - the request did not complete'),
                'Problem: ' + (problem || 'unknown'),
                'Browser: ' + navigator.userAgent,
                '',
                'Server response:',
                raw === '' ? '(empty)' : shown
            ].join('\n');

            const list = document.getElementById('caList');
            list.innerHTML =
                '<div class="ca-error">'
              +   '<h3>' + esc(window.t('forms.approval.error_heading')) + '</h3>'
              +   '<p>' + esc(window.t('forms.approval.error_intro')) + '</p>'
              +   '<pre id="caErrReport"></pre>'
              +   '<div class="ca-error-actions">'
              +     '<button type="button" class="btn btn-secondary" id="caErrCopy">'
              +       esc(window.t('common.copy')) + '</button>'
              +     '<span class="ca-error-note">' + esc(window.t('forms.approval.error_note')) + '</span>'
              +   '</div>'
              + '</div>';

            // textContent, not innerHTML: the body may be an HTML error page, and
            // pasting a server's HTML into the DOM is how a diagnostic becomes a
            // second bug.
            document.getElementById('caErrReport').textContent = report;

            document.getElementById('caErrCopy').addEventListener('click', function () {
                const btn = this;
                // The one clipboard helper — navigator.clipboard is undefined
                // outside a secure context, which a self-hosted install often is.
                window.copyToClipboard(report).then(function (ok) {
                    btn.textContent = window.t(ok ? 'common.copied' : 'common.copy');
                    setTimeout(function () { btn.textContent = window.t('common.copy'); }, 2000);
                });
            });
        }

        function renderApprovals(items) {
            const list = document.getElementById('caList');
            CA_ITEMS = {};
            items.forEach(it => { CA_ITEMS[it.id] = it; });   // #298: the edit panel reads its fields from here
            if (!items.length) {
                list.innerHTML = `<div class="ca-empty"><h3>${esc(window.t('forms.approval.empty_heading'))}</h3><p>${esc(window.t('forms.approval.empty_text'))}</p></div>`;
                return;
            }
            list.innerHTML = items.map(it => {
                const requester = it.requester_name || it.requester_username || window.t('forms.approval.unknown_requester');
                const answers = (it.answers || []).map(a =>
                    `<div class="ca-answer"><span class="a-lbl">${esc(a.label)}</span><span class="a-val">${esc(a.value)}</span></div>`).join('')
                    || `<div class="ca-answer"><span class="a-val">${esc(window.t('forms.approval.no_answers'))}</span></div>`;

                const decided = it.approval_status === 'approved' || it.approval_status === 'rejected';
                const team = it.mode === 'team';
                const pr = it.progress || {};
                // Team approvals (GH #220): who decides, how far it has got, and the votes.
                let teamBlock = '';
                if (team) {
                    const rej = (pr.rejections_required || 1) > 1
                        ? ` · ${esc(window.t('forms.approval.progress_rejections', { r: pr.rejections || 0, n: pr.rejections_required }))}` : '';
                    const votes = (pr.votes || []).map(v =>
                        `<li>${esc(v.full_name || '—')} — <span class="ca-vote-${esc(v.decision)}">${esc(window.t('forms.approval.voted_' + v.decision))}</span>`
                        + ` · ${esc(formatDate(v.voted_datetime))}${v.comment ? ' · ' + esc(v.comment) : ''}</li>`).join('');
                    teamBlock = `<div class="ca-progress"><span class="lbl">${esc(window.t('forms.approval.team'))}</span> ${esc(it.approval_team_name || '')}`
                        + ` · <strong>${esc(window.t('forms.approval.progress', { a: pr.approvals || 0, n: pr.approvals_required || 1 }))}</strong>${rej}</div>`
                        + (votes ? `<ul class="ca-votes">${votes}</ul>` : '');
                }
                // GH #160 C2: a manager's or a cost centre owner's step - decided in the portal.
                if (it.people && !decided) {
                    const names = (it.people.names || []).join(', ');
                    const whom = it.people.kind === 'manager'
                        ? window.t('forms.steps.people_manager', { names: names || '-' })
                        : it.people.kind === 'svc_owner'   // GH #505
                            ? window.t('forms.steps.people_svc_owner', { service: it.people.service || '-', names: names || '-' })
                            : window.t('forms.steps.people_owner', { cc: it.people.cost_centre || '-', names: names || '-' });
                    teamBlock = `<div class="ca-progress"><span class="lbl">${esc(window.t('forms.steps.people_waiting'))}</span> ${esc(whom)}`
                        + `<div class="ca-event">${esc(window.t('forms.steps.people_portal_hint'))}</div></div>`;
                }
                const stuck = (!decided && pr.stuck) ? `<div class="ca-stuck">${esc(window.t('forms.approval.stuck'))}</div>` : '';
                const events = (it.events || []).map(e => e.action === 'answer_changed' ? changeEventHtml(e) : `<div class="ca-event">${esc(eventText(e))}</div>`).join('');
                // GH #160: where a request with steps has got to - each step, and which it is on.
                let stepsBlock = '';
                if (it.steps) {
                    const trail = it.steps.steps.map(s => `<span class="ca-step ca-step-${esc(s.state)}">${esc(s.no + '. ' + (s.name || window.t('forms.steps.step_n', { n: s.no })))}`
                        + (s.state === 'passed' ? ' &#10003;' : s.state === 'skipped' ? ' (' + esc(window.t('forms.steps.state_skipped')) + ')' : '') + '</span>').join('');
                    stepsBlock = `<div class="ca-progress"><span class="lbl">${esc(window.t('forms.steps.step_label'))}</span> `
                        + (decided ? '' : `<strong>${esc(window.t(it.steps.name ? 'forms.steps.step_of_named' : 'forms.steps.step_of', { p: it.steps.position, n: it.steps.count, name: it.steps.name }))}</strong>`)
                        + `<div class="ca-steps">${trail}</div></div>`;
                }
                let footer;
                if (decided) {
                    const badge = `<span class="ca-badge ${it.approval_status}">${esc(window.t('forms.approval.status_' + it.approval_status))}</span>`;
                    // ⚠️ `?ticket_id=` with the ID. This used to be `?ticket=` with
                    // the ticket NUMBER, which is wrong twice over: the inbox reads
                    // exactly one parameter name and it is not that one, so the link
                    // opened the ticket list and did nothing. `ticket_id` is already
                    // in this response — see catalogueApprovalsList().
                    const ticket = (it.approval_status === 'approved' && it.ticket_number && it.ticket_id)
                        ? ` — <a href="../tickets/?ticket_id=${encodeURIComponent(it.ticket_id)}">${esc(it.ticket_number)}</a>` : '';
                    const cmt = it.approval_comment ? `<div class="ca-decided-note">${esc(it.approval_comment)}</div>` : '';
                    footer = `<div class="ca-decided-note">${badge}${ticket}</div>${cmt}`;
                } else {
                    // Buttons only for someone they will work for (GH #220): a voter, the
                    // named approver - or, on a team request, an administrator, whose
                    // Approve / Reject is an OVERRIDE with the note as its reason.
                    const override = !it.can_vote && !it.can_decide && it.can_override;   // the named approver decides, even when an administrator
                    const canAct = it.can_vote || it.can_decide || override;
                    const placeholder = team || override ? window.t('forms.approval.reason_placeholder') : window.t('forms.approval.comment_placeholder');
                    // #298: change the answers before deciding - every change recorded.
                    const editBtn = it.can_edit
                        ? `<button class="ca-btn ca-btn-secondary" onclick="toggleEdit(${it.id})">${esc(window.t('forms.approval.edit'))}</button>` : '';
                    const moveBtn = it.can_move
                        ? `<button class="ca-btn ca-btn-secondary" title="${escAttr(window.t('forms.approval.move_title'))}" onclick="toggleMove(${it.id})">${esc(window.t('forms.approval.move'))}</button>` : '';
                    footer = (override ? `<div class="ca-override-hint">${esc(window.t(it.people ? 'forms.steps.people_override_hint' : 'forms.approval.override_hint'))}</div>` : '')
                        + (canAct ? `
                        <textarea class="ca-comment" id="cmt-${it.id}" placeholder="${escAttr(placeholder)}"></textarea>
                        <div class="ca-actions">
                            <button class="ca-btn ca-btn-approve" onclick="decide(${it.id}, 'approved', this, ${override}, ${team})">${esc(window.t('forms.approval.approve'))}</button>
                            <button class="ca-btn ca-btn-reject" onclick="decide(${it.id}, 'rejected', this, ${override}, ${team})">${esc(window.t('forms.approval.reject'))}</button>
                            ${editBtn}${moveBtn}
                        </div>` : ((editBtn || moveBtn) ? `<div class="ca-actions">${editBtn}${moveBtn}</div>` : ''))
                        + (it.can_edit ? `<div class="ca-edit" id="edit-${it.id}"></div>` : '')
                        + (it.can_move ? `<div class="ca-move" id="move-${it.id}"></div>` : '');
                }

                return `
                    <div class="ca-card">
                        <div class="ca-card-top"><span class="ca-card-title">${esc(it.form_title)}</span></div>
                        <div class="ca-card-meta">
                            <span><span class="lbl">${esc(window.t('forms.approval.requester'))}</span> ${esc(requester)}</span>
                            ${it.submitted_date ? `<span><span class="lbl">${esc(window.t('forms.approval.submitted'))}</span> ${esc(formatDate(it.submitted_date))}</span>` : ''}
                            ${it.price_label ? `<span><span class="lbl">${esc(window.t('common.catalogue_price.label'))}</span> ${esc(it.price_label)}</span>` : ''}
                            ${it.requester_cost_centre ? `<span><span class="lbl">${esc(window.t('forms.steps.requester_cost_centre'))}</span> ${esc(it.requester_cost_centre)}</span>` : ''}
                            ${(currentFilter !== 'mine' && it.approver_name) ? `<span><span class="lbl">${esc(window.t('forms.approval.approver'))}</span> ${esc(it.approver_name)}</span>` : ''}
                        </div>
                        ${stepsBlock}${teamBlock}
                        <div class="ca-answers">${answers}</div>
                        ${stuck}${events}
                        ${footer}
                    </div>`;
            }).join('');
        }

        async function decide(id, decision, btn, override = false, team = false) {
            const card = btn.closest('.ca-card');
            const comment = (document.getElementById('cmt-' + id) || {}).value || '';
            // A team rejection, and any override, needs a reason (GH #220) - said here
            // before the round trip; the server refuses it regardless.
            if (!comment.trim() && (override || (team && decision === 'rejected'))) {
                showToast(window.t('forms.approval.reason_required'), 'error');
                return;
            }
            card.querySelectorAll('button').forEach(b => b.disabled = true);
            try {
                const res = await fetch(API_BASE + 'decide_catalogue_approval.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ submission_id: id, decision: decision, comment: comment, override: override })
                });
                const data = await res.json();
                if (!data.success) {
                    showToast(data.error || window.t('forms.approval.decide_failed'), 'error');
                    card.querySelectorAll('button').forEach(b => b.disabled = false);
                    return;
                }
                if (data.decision === 'step_passed') {
                    // GH #160: that step is approved; the request has moved on to the next.
                    showToast(window.t('forms.steps.passed_toast', { p: data.step.position, n: data.step.count }), 'success');
                } else if (data.decision === 'recorded') {
                    // One vote of several (GH #220): the request is still waiting.
                    showToast(window.t('forms.approval.vote_toast', { a: data.progress.approvals, n: data.progress.approvals_required }), 'success');
                } else if (decision === 'approved' && data.ticket_number) {
                    showToast(window.t('forms.approval.approved_toast', { ref: data.ticket_number }), 'success');
                } else {
                    showToast(window.t('forms.approval.rejected_toast'), 'success');
                }
                loadApprovals();
            } catch (e) {
                showToast(window.t('forms.approval.decide_failed'), 'error');
                card.querySelectorAll('button').forEach(b => b.disabled = false);
            }
        }

        // ===== Move a waiting request (GH #220, administrators) =====
        let moveChoices = null;   // {teams, people}, fetched the first time a Move panel opens
        /* ── #298: changing a waiting request's answers ─────────────────────────────
           Every question that takes an answer is listed, including ones the requester
           was not shown (the approver often fills those). A lookup or a table cannot be
           changed here. Only the answers actually changed are sent; the server checks
           them by the same rules a submission passes and records each change. */
        let CA_ITEMS = {};

        /** One line of a request's record: a move, an override, or (GH #160) a step that passed, was skipped or went to a fallback. */
        function eventText(e) {
            const p = { name: e.full_name || '', detail: e.detail || '', reason: e.reason || '' };
            switch (e.action) {
                case 'moved':         return window.t('forms.approval.event_moved', p);
                case 'step_passed':   return window.t(p.reason ? 'forms.steps.event_passed_note' : 'forms.steps.event_passed', p);
                case 'step_skipped':  return window.t('forms.steps.event_skipped', p);
                case 'step_fallback': return window.t('forms.steps.event_fallback', p);
                case 'auto_approved': return window.t('forms.steps.event_auto');
                // GH #160 C2: the same person decided the next step too, and Remind.
                case 'step_already_approved': return window.t('forms.steps.event_already', p);
                case 'reminded':      return window.t('forms.steps.event_reminded', p);
            }
            return window.t('forms.approval.event_override', { name: p.name, decision: window.t('forms.approval.voted_' + String(e.action).replace('override_', '')), reason: p.reason });
        }

        function changeEventHtml(e) {
            let d = {};
            try { d = JSON.parse(e.detail || '{}') || {}; } catch (x) { /* an unreadable detail still shows who and when */ }
            const blank = window.t('forms.approval.changed_blank');
            const line = window.t('forms.approval.changed_event', {
                name: e.full_name || '', field: d.label || '',
                old: d.old !== undefined && d.old !== '' ? d.old : blank, new: d.new !== undefined && d.new !== '' ? d.new : blank
            });
            return `<div class="ca-event ca-event-change">${esc(line)} · ${esc(formatDate(e.event_datetime))}${e.reason ? ' · ' + esc(e.reason) : ''}</div>`;
        }

        function editInput(f) {
            const id = `ef-${f.id}`;
            if (!f.editable) return `<div class="ca-edit-locked">${esc(f.text || '—')}<em>${esc(window.t('forms.approval.edit_locked'))}</em></div>`;
            const v = f.value || '';
            switch (f.type) {
                case 'textarea': return `<textarea id="${id}">${esc(v)}</textarea>`;
                case 'email':    return `<input type="email" id="${id}" value="${escAttr(v)}">`;
                case 'number':   return `<input type="number" step="any" id="${id}" value="${escAttr(v)}">`;
                case 'datetime': {
                    const kind = f.date_mode === 'time' ? 'time' : (f.date_mode === 'datetime' ? 'datetime-local' : 'date');
                    return `<input type="${kind}" id="${id}" value="${escAttr(v)}">`;
                }
                case 'dropdown':
                case 'radio':
                    return `<select id="${id}"><option value=""></option>${f.options.map(o =>
                        `<option value="${escAttr(o)}"${o === v ? ' selected' : ''}>${esc(o)}</option>`).join('')}</select>`;
                case 'checkbox':
                    return `<div class="ca-edit-ticks"><label><input type="checkbox" id="${id}"${['1', 'true', 'yes', 'on'].includes(String(v).toLowerCase()) ? ' checked' : ''}></label></div>`;
                case 'checkboxes': {
                    let chosen = [];
                    try { chosen = JSON.parse(v || '[]') || []; } catch (x) { chosen = []; }
                    return `<div class="ca-edit-ticks" id="${id}">${f.options.map(o =>
                        `<label><input type="checkbox" value="${escAttr(o)}"${chosen.includes(o) ? ' checked' : ''}> ${esc(o)}</label>`).join('')}</div>`;
                }
                default:         return `<input type="text" id="${id}" value="${escAttr(v)}">`;
            }
        }

        function toggleEdit(id) {
            const box = document.getElementById('edit-' + id);
            const it = CA_ITEMS[id];
            if (!box || !it) return;
            if (box.classList.toggle('open')) {
                box.innerHTML = `<p class="ca-edit-hint">${esc(window.t('forms.approval.edit_hint'))}</p>`
                    + (it.edit_fields || []).map(f => `<div class="ca-edit-row"><label for="ef-${f.id}">${esc(f.label)}${f.required ? ' *' : ''}</label>${editInput(f)}</div>`).join('')
                    + `<input type="text" class="ca-edit-reason" id="ef-reason-${id}" placeholder="${escAttr(window.t('forms.approval.edit_reason'))}">`
                    + `<div class="ca-actions"><button class="ca-btn ca-btn-approve" onclick="saveEdit(${id}, this)">${esc(window.t('forms.approval.edit_save'))}</button>`
                    + `<button class="ca-btn ca-btn-secondary" onclick="toggleEdit(${id})">${esc(window.t('forms.approval.edit_cancel'))}</button></div>`;
            } else {
                box.innerHTML = '';
            }
        }

        /** What the panel says for one question, in the stored form - or undefined when untouched. */
        function editedValue(f) {
            if (f.type === 'checkboxes') {
                const box = document.getElementById(`ef-${f.id}`);
                const now = Array.from(box.querySelectorAll('input:checked')).map(c => c.value);
                let was = [];
                try { was = JSON.parse(f.value || '[]') || []; } catch (x) { was = []; }
                return JSON.stringify(now) === JSON.stringify(was) ? undefined : now;
            }
            const el = document.getElementById(`ef-${f.id}`);
            if (f.type === 'checkbox') {
                const was = ['1', 'true', 'yes', 'on'].includes(String(f.value || '').toLowerCase());
                return el.checked === was ? undefined : (el.checked ? '1' : '');
            }
            const now = f.type === 'textarea' ? el.value : el.value.trim();
            return now === (f.value || '') ? undefined : now;
        }

        async function saveEdit(id, btn) {
            const it = CA_ITEMS[id];
            const answers = {};
            (it.edit_fields || []).filter(f => f.editable).forEach(f => {
                const v = editedValue(f);
                if (v !== undefined) answers[f.id] = v;
            });
            if (!Object.keys(answers).length) { showToast(window.t('forms.approval.edit_none'), 'info'); return; }
            btn.disabled = true;
            try {
                const r = await fetch('../api/forms/edit_submission_answers.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ submission_id: id, answers, reason: (document.getElementById('ef-reason-' + id) || {}).value || '' })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || window.t('forms.approval.edit_failed'), 'error'); btn.disabled = false; return; }
                showToast(window.t('forms.approval.edit_saved'), 'success');
                loadApprovals();
            } catch (x) {
                showToast(window.t('forms.approval.edit_failed'), 'error');
                btn.disabled = false;
            }
        }

        async function toggleMove(id) {
            const box = document.getElementById('move-' + id);
            if (box.classList.toggle('open') && !box.innerHTML) {
                if (!moveChoices) {
                    const [tRes, pRes] = await Promise.all([
                        fetch(API_BASE + 'approval_teams.php').then(r => r.json()).catch(() => ({})),
                        fetch('../api/tickets/get_analysts.php').then(r => r.json()).catch(() => ({})),
                    ]);
                    moveChoices = { teams: tRes.teams || [], people: (pRes.analysts || []).filter(a => a.is_active) };
                }
                box.innerHTML = `<select id="mvTo-${id}" onchange="document.getElementById('mvN-${id}').hidden = !this.value.startsWith('t')">
                        <option value="">${esc(window.t('forms.approval.move_choose'))}</option>
                        <optgroup label="${escAttr(window.t('forms.approval.move_teams'))}">${moveChoices.teams.map(tm => `<option value="t${tm.id}">${esc(tm.name)}</option>`).join('')}</optgroup>
                        <optgroup label="${escAttr(window.t('forms.approval.move_people'))}">${moveChoices.people.map(a => `<option value="p${a.id}">${esc(a.full_name || a.username)}</option>`).join('')}</optgroup>
                    </select>
                    <input type="number" id="mvN-${id}" min="1" max="20" value="1" title="${escAttr(window.t('forms.approval.approvals_needed'))}" hidden>
                    <input type="text" id="mvWhy-${id}" placeholder="${escAttr(window.t('forms.approval.move_reason'))}">
                    <button class="ca-btn ca-btn-secondary" onclick="moveRequest(${id}, this)">${esc(window.t('forms.approval.move'))}</button>`;
            }
        }

        async function moveRequest(id, btn) {
            const to = document.getElementById('mvTo-' + id).value;
            const reason = document.getElementById('mvWhy-' + id).value.trim();
            if (!to || !reason) { showToast(window.t('forms.approval.move_need'), 'error'); return; }
            btn.disabled = true;
            const body = { submission_id: id, reason };
            if (to[0] === 't') { body.team_id = Number(to.slice(1)); body.approvals_required = parseInt(document.getElementById('mvN-' + id).value, 10) || 1; }
            else body.approver_id = Number(to.slice(1));
            try {
                const data = await (await fetch(API_BASE + 'move_catalogue_approval.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                })).json();
                if (!data.success) { showToast(data.error || window.t('forms.approval.decide_failed'), 'error'); btn.disabled = false; return; }
                showToast(window.t('forms.approval.moved_toast'), 'success');
                loadApprovals();
            } catch (e) {
                showToast(window.t('forms.approval.decide_failed'), 'error');
                btn.disabled = false;
            }
        }

        // Submitted = server UTC timestamp → analyst zone.
        function formatDate(dateStr) {
            if (!dateStr) return '';
            const d = parseUTCDate(dateStr);
            if (!d || isNaN(d.getTime())) return dateStr;
            return fmtDateTime(d);
        }

        function esc(t) { const d = document.createElement('div'); d.textContent = (t == null ? '' : t); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
        function escAttr(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    </script>
    <!-- Mobile layer. Adds the views hamburger and the module drawer on a phone.
         Loaded last so it can wrap the page's own globals rather than edit them. -->
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
