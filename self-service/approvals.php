<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - Approvals (GH #160 Part C2, #348 slice 2).
 *
 * Where the requester's manager and a cost centre's owner (or its deputy) approve
 * catalogue requests, signed in as themselves. Budget holders are usually not
 * service desk staff, and a second account with a lot of screens for somebody who
 * approves a few laptops a month is the wrong answer.
 *
 * ⚠️ NOTHING HERE DECIDES WHAT SOMEBODY MAY SEE OR DECIDE. It draws what
 * api/self-service/approvals.php returns, and that asks, of each request's current
 * step and right then, whether this person may decide it. A request id in the address
 * (?id=, from the bell or the email) only scrolls to the card - it grants nothing.
 *
 * Named staff and teams keep deciding in Forms -> Approvals; that page is unchanged.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['ss_user_id'])) {
    header('Location: login.php');
    exit;
}

$pageTitleKey = 'self-service.approvals.title';
$activeNav    = 'approvals';
$translationNamespaces = ['common', 'self-service'];

$pageStyles = <<<'CSS'
.ap-wrap { width: 100%; box-sizing: border-box; padding: var(--space-6, 24px) 28px 48px; max-width: 980px; }
.ap-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-1, 4px); color: var(--text, #333); }
.ap-sub { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); margin: 0 0 18px; line-height: 1.55; }

.ap-tabs { display: flex; gap: 6px; margin: 0 0 var(--space-4, 16px); flex-wrap: wrap; }
.ap-tab { border: 1px solid var(--border, #e5e7eb); background: var(--surface, #fff); color: var(--text, #333);
          border-radius: var(--radius-pill, 999px); padding: 6px 14px; font-size: var(--font-size-md, 13px); cursor: pointer; }
.ap-tab.active { background: var(--ss-accent, #0078d4); border-color: var(--ss-accent, #0078d4); color: var(--on-accent, #fff); }

.ap-away { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px);
           padding: var(--space-3, 12px) var(--space-4, 16px); margin: 0 0 var(--space-4, 16px); font-size: var(--font-size-md, 13px); color: var(--text, #333);
           display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.ap-away .hint { color: var(--text-muted, #666); flex-basis: 100%; }
.ap-away input[type=date] { padding: 5px var(--space-2, 8px); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 6px);
                            background: var(--surface, #fff); color: var(--text, #333); }

.ap-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px);
           padding: var(--space-4, 16px) 18px; margin: 0 0 14px; }
.ap-card.ap-focus { border-color: var(--ss-accent, #0078d4); box-shadow: 0 0 0 2px var(--ss-accent-soft, #e6f0fa); }
.ap-card h2 { font-size: var(--font-size-xl, 16px); font-weight: 600; margin: 0 0 6px; color: var(--text, #333); }
.ap-meta { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px) 18px; font-size: var(--font-size-md, 13px); color: var(--text, #333); margin: 0 0 10px; }
.ap-meta .lbl { color: var(--text-muted, #666); margin-right: var(--space-1, 4px); }
.ap-as { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin: 0 0 10px; }
.ap-answers { display: grid; grid-template-columns: minmax(120px, max-content) 1fr; gap: var(--space-1, 4px) var(--space-4, 16px);
              font-size: var(--font-size-md, 13px); margin: 0 0 var(--space-3, 12px); }
.ap-answers dt { color: var(--text-muted, #666); }
.ap-answers dd { margin: 0; color: var(--text, #333); word-break: break-word; white-space: pre-wrap; }
.ap-note { width: 100%; box-sizing: border-box; min-height: 60px; padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #e5e7eb);
           border-radius: var(--radius-md, 6px); font: inherit; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
.ap-actions { display: flex; gap: var(--space-2, 8px); margin-top: var(--space-2, 8px); align-items: center; flex-wrap: wrap; }
.ap-actions small { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
.ap-btn { border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 6px); padding: 7px var(--space-4, 16px); font-size: var(--font-size-md, 13px);
          cursor: pointer; background: var(--surface, #fff); color: var(--text, #333); }
.ap-btn:disabled { opacity: .6; cursor: default; }
.ap-btn.approve { background: var(--success-accent, #16a34a); border-color: var(--success-accent, #16a34a); color: var(--on-accent, #fff); }
.ap-btn.reject  { background: var(--danger-accent, #d13438); border-color: var(--danger-accent, #d13438); color: var(--on-accent, #fff); }
.ap-pill { display: inline-block; border-radius: var(--radius-pill, 999px); padding: 2px 10px; font-size: var(--font-size-sm, 12px); font-weight: 600; }
.ap-pill.approved, .ap-pill.step_passed { background: var(--success-bg, #dcfce7); color: var(--success-text, #166534); }
.ap-pill.rejected { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); }
.ap-pill.pending, .ap-pill.cancelled { background: var(--surface-2, #f3f4f6); color: var(--text-muted, #666); }
/* 7.0.0 PO stage 2: with purchase orders listed above, the requests' "nothing waiting" box would contradict them. */
.ap-wrap:has(.ap-tab.active[data-filter="mine"]) #apPoList:not(:empty) ~ #apList .ap-empty { display: none; }
.ap-po-h { font-size: var(--font-size-xl, 16px); font-weight: 600; margin: 0 0 var(--space-3, 12px); color: var(--text, #333); }
.ap-po-lines { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); margin: 0 0 var(--space-3, 12px); }
.ap-po-lines td, .ap-po-lines th { text-align: left; padding: var(--space-1, 4px) var(--space-2, 8px); border-bottom: 1px solid var(--border, #e5e7eb); }
.ap-po-lines .num { text-align: right; }
.ap-po-name { width: 100%; box-sizing: border-box; padding: var(--space-2, 8px) var(--space-3, 12px); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 6px);
              font: inherit; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); margin: 0 0 var(--space-2, 8px); }
.ap-po-hint { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); margin: 0 0 var(--space-2, 8px); }
.ap-empty { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: 28px;
            text-align: center; color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); line-height: 1.6; }
@media (max-width: 600px) {
    .ap-wrap { padding: var(--space-4, 16px) var(--space-4, 16px) 40px; }
    .ap-answers { grid-template-columns: 1fr; gap: 0 0; }
    .ap-answers dd { margin-bottom: 6px; }
}
CSS;

require_once __DIR__ . '/includes/header.php';
?>
    <div class="ap-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.approvals.title')); ?></h1>
        <p class="ap-sub"><?php echo htmlspecialchars(t('self-service.approvals.subtitle')); ?></p>
        <div class="ap-tabs" role="tablist">
            <button type="button" class="ap-tab active" data-filter="mine" onclick="apSetFilter('mine')"></button>
            <button type="button" class="ap-tab" data-filter="decided" onclick="apSetFilter('decided')"></button>
        </div>
        <div id="apPoList"></div><?php /* 7.0.0 PO stage 2: purchase orders waiting on me - drawn by apPoLoad() */ ?>
        <div id="apAway" class="ap-away" style="display:none"></div>
        <?php /* Empty until there is something to say - see my-equipment.php. */ ?>
        <div id="apList"></div>
    </div>
<?php
$pageScripts = <<<'JS'
const apEsc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
const apT = (k, p) => window.t('self-service.approvals.' + k, p);
let apFilter = 'mine';
const apFocusId = Number(new URLSearchParams(location.search).get('id')) || 0;
let apFocused = false;

function apSetFilter(f) {
    apFilter = f;
    document.querySelectorAll('.ap-tab').forEach(b => b.classList.toggle('active', b.dataset.filter === f));
    apLoad();
}

function apDate(s) {
    if (!s) return '';
    const d = new Date(String(s).replace(' ', 'T') + 'Z');
    return isNaN(d) ? s : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

async function apLoad() {
    try {
        const res = await fetch('../api/self-service/approvals.php?filter=' + apFilter, { credentials: 'same-origin' });
        const data = await res.json();
        if (!data.success) { apEmpty(apT('load_failed')); return; }
        const tabs = document.querySelectorAll('.ap-tab');
        tabs[0].textContent = apT('tab_mine', { n: data.counts.mine });
        tabs[1].textContent = apT('tab_decided', { n: data.counts.decided });
        apAway(data);
        apRender(data.items || []);
    } catch (e) {
        apEmpty(apT('load_failed'));
    }
}

function apEmpty(msg) {
    document.getElementById('apList').innerHTML = '<div class="ap-empty">' + apEsc(msg) + '</div>';
}

/** "Away until" - only when the deputy is cover, the one case it changes anything. */
function apAway(data) {
    const box = document.getElementById('apAway');
    if (data.deputy_mode !== 'cover') { box.style.display = 'none'; return; }
    box.style.display = '';
    const today = new Date().toISOString().slice(0, 10);
    box.innerHTML = data.away_until
        ? '<span>' + apEsc(apT('away_on', { date: apDate(data.away_until) })) + '</span>'
          + '<button type="button" class="ap-btn" onclick="apSetAway(\'\')">' + apEsc(apT('away_back')) + '</button>'
          + '<span class="hint">' + apEsc(apT('away_hint')) + '</span>'
        : '<label for="apAwayDate">' + apEsc(apT('away_label')) + '</label>'
          + '<input type="date" id="apAwayDate" min="' + today + '">'
          + '<button type="button" class="ap-btn" onclick="apSetAway(document.getElementById(\'apAwayDate\').value)">' + apEsc(apT('away_save')) + '</button>'
          + '<span class="hint">' + apEsc(apT('away_hint')) + '</span>';
}

async function apSetAway(until) {
    try {
        const res = await fetch('../api/self-service/approvals.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
            body: JSON.stringify({ action: 'away', until: until })
        });
        const data = await res.json();
        if (!data.success) { showToast(data.error || apT('save_failed'), 'error'); return; }
        showToast(data.away_until ? apT('away_saved', { date: apDate(data.away_until) }) : apT('away_cleared'), 'success');
        apLoad();
    } catch (e) { showToast(apT('save_failed'), 'error'); }
}

function apAsText(it) {
    if (it.as === 'manager') return apT('as_manager');
    // GH #505: the owner (or deputy) of an access service rather than a cost centre.
    if (it.as === 'owner') return it.step_service ? apT('as_svc_owner', { service: it.step_service }) : apT('as_owner', { cc: it.step_cost_centre });
    if (it.as === 'approver') return apT('as_svc_approver', { service: it.step_service });   // GH #574
    if (it.as === 'deputy') return it.step_service ? apT('as_svc_deputy', { service: it.step_service }) : apT('as_deputy', { cc: it.step_cost_centre });
    return '';
}

function apRender(items) {
    if (!items.length) { apEmpty(apT(apFilter === 'mine' ? 'none_mine' : 'none_decided')); return; }
    document.getElementById('apList').innerHTML = items.map(it => {
        const meta = [
            [apT('requester'), it.requester],
            [apT('submitted'), apDate(it.submitted_date)],
            it.price_label ? [window.t('common.catalogue_price.label'), it.price_label] : null,
            it.cost_centre ? [apT('cost_centre'), it.cost_centre] : null,
            it.step && it.status === 'pending' && it.step.count > 1
                ? [apT('step'), apT(it.step.name ? 'step_of_named' : 'step_of', { p: it.step.position, n: it.step.count, name: it.step.name })] : null,
        ].filter(Boolean).map(m => '<span><span class="lbl">' + apEsc(m[0]) + '</span>' + apEsc(m[1]) + '</span>').join('');
        const answers = (it.answers || []).length
            ? '<dl class="ap-answers">' + it.answers.map(a => '<dt>' + apEsc(a.label) + '</dt><dd>' + apEsc(a.value || '-') + '</dd>').join('') + '</dl>'
            : '';
        let foot;
        if (apFilter === 'mine' && it.status === 'pending') {
            foot = '<textarea class="ap-note" id="apNote' + it.id + '" maxlength="2000" placeholder="' + apEsc(apT('note_ph')) + '"></textarea>'
                + '<div class="ap-actions">'
                + '<button type="button" class="ap-btn approve" onclick="apDecide(' + it.id + ', \'approved\', this)">' + apEsc(apT('approve')) + '</button>'
                + '<button type="button" class="ap-btn reject" onclick="apDecide(' + it.id + ', \'rejected\', this)">' + apEsc(apT('reject')) + '</button>'
                + '<small>' + apEsc(apT('reject_hint')) + '</small></div>';
        } else {
            const st = it.status === 'pending' ? 'step_passed' : it.status;
            foot = '<div class="ap-actions"><span class="ap-pill ' + apEsc(st) + '">' + apEsc(apT('status_' + st)) + '</span>'
                + (it.ticket_number ? '<span>' + apEsc(it.ticket_number) + '</span>' : '')
                + (it.decided_date ? '<small>' + apEsc(apDate(it.decided_date)) + '</small>' : '') + '</div>'
                + (it.comment ? '<p class="ap-as">' + apEsc(it.comment) + '</p>' : '');
        }
        const as = apFilter === 'mine' ? apAsText(it) : '';
        return '<article class="ap-card' + (it.id === apFocusId ? ' ap-focus' : '') + '" id="apCard' + it.id + '">'
            + '<h2>' + apEsc(it.form_title) + '</h2>'
            + '<div class="ap-meta">' + meta + '</div>'
            + (as ? '<p class="ap-as">' + apEsc(as) + '</p>' : '')
            + answers + foot + '</article>';
    }).join('');
    if (apFocusId && !apFocused) {
        const card = document.getElementById('apCard' + apFocusId);
        if (card) { card.scrollIntoView({ block: 'start', behavior: 'smooth' }); apFocused = true; }
    }
}

async function apDecide(id, decision, btn) {
    const note = (document.getElementById('apNote' + id) || {}).value || '';
    if (decision === 'rejected' && !note.trim()) { showToast(apT('reason_needed'), 'error'); return; }
    const card = btn.closest('.ap-card');
    card.querySelectorAll('button').forEach(b => b.disabled = true);
    try {
        const res = await fetch('../api/self-service/approvals.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
            body: JSON.stringify({ action: 'decide', submission_id: id, decision: decision, comment: note })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || apT('decide_failed'), 'error');
            card.querySelectorAll('button').forEach(b => b.disabled = false);
            return;
        }
        showToast(data.decision === 'step_passed' ? apT('passed_toast')
                : data.decision === 'approved' ? apT('approved_toast') : apT('rejected_toast'), 'success');
        apLoad();
    } catch (e) {
        showToast(apT('decide_failed'), 'error');
        card.querySelectorAll('button').forEach(b => b.disabled = false);
    }
}

// ---- 7.0.0 PO stage 2: purchase orders waiting on me (api/self-service/po_approvals.php) ----
// The server asks the approval engine, of each PO's current step, whether this person may
// decide it - nothing here grants anything. Hidden entirely when there are none.
const apPoMoney = (n, cur) => { if (n == null) return ''; try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur || 'GBP' }).format(n); } catch (e) { return (cur || '') + ' ' + n; } };
async function apPoLoad() {
    const box = document.getElementById('apPoList');
    let data;
    try { data = await (await fetch('../api/self-service/po_approvals.php')).json(); } catch (e) { box.innerHTML = ''; return; }
    if (!data.success || !data.items.length) { box.innerHTML = ''; return; }
    const row = (k, v) => v ? '<dt>' + apEsc(apT(k)) + '</dt><dd>' + apEsc(v) + '</dd>' : '';
    box.innerHTML = '<h2 class="ap-po-h">' + apEsc(apT('po_title')) + '</h2>' + data.items.map(po => {
        const lines = po.lines && po.lines.length ? '<table class="ap-po-lines"><tbody>' + po.lines.map(l => '<tr><td>' + apEsc(l.description) + '</td><td class="num">' + apEsc(l.quantity)
            + '</td><td class="num">' + apEsc(apPoMoney(l.line_total, po.currency)) + '</td></tr>').join('') + '</tbody></table>' : '';
        const earlier = po.signoffs.length ? '<div class="ap-as"><strong>' + apEsc(apT('po_earlier')) + ':</strong> '
            + po.signoffs.map(x => apEsc((x.step || '') + ' - ' + apT('po_decision_' + x.decision) + ' (' + (x.who || '') + ')')).join('; ') + '</div>' : '';
        return '<article class="ap-card" id="apPo' + po.id + '"><h2>' + apEsc(po.number + ' - ' + po.title) + '</h2>'
            + '<div class="ap-as">' + apEsc(apT('po_step', { step: po.step })) + '</div>'
            + '<dl class="ap-answers">' + row('po_from_to', po.party) + row('po_total', apPoMoney(po.total, po.currency)) + row('po_category', po.category)
            + row('po_cost_centre', po.cost_centre) + row('po_requested_by', po.requested_by) + row('po_their_ref', po.their_reference)
            + row('po_date', po.po_date ? (window.fmtDate ? window.fmtDate(po.po_date) : po.po_date) : '') + row('po_notes', po.notes) + '</dl>'
            + lines + earlier
            + (po.files && po.files.length
                ? '<div class="ap-as"><strong>' + apEsc(apT('po_files')) + ':</strong> ' + po.files.map(f => '<a href="../api/self-service/po_approvals.php?action=download&id=' + po.id + '&item=' + f.id + '">'
                    + apEsc(f.name) + '</a>' + (f.original ? ' (' + apEsc(apT('po_original')) + ')' : '')).join(', ') + '</div>'
                : (po.documents ? '<p class="ap-po-hint">' + apEsc(apT('po_documents', { n: po.documents })) + '</p>' : ''))
            + '<input class="ap-po-name" id="apPoName' + po.id + '" maxlength="150" autocomplete="name" placeholder="' + apEsc(apT('po_typed_name')) + '" aria-label="' + apEsc(apT('po_typed_name')) + '">'
            + '<textarea class="ap-note" id="apPoNote' + po.id + '" maxlength="2000" placeholder="' + apEsc(apT('po_note_ph')) + '"></textarea>'
            + '<p class="ap-po-hint">' + apEsc(apT('po_signed_hint')) + '</p>'
            + '<div class="ap-actions"><button type="button" class="ap-btn approve" data-po="' + po.id + '" data-d="approved">' + apEsc(apT('approve')) + '</button>'
            + '<button type="button" class="ap-btn" data-po="' + po.id + '" data-d="returned">' + apEsc(apT('po_return')) + '</button>'
            + '<button type="button" class="ap-btn reject" data-po="' + po.id + '" data-d="rejected">' + apEsc(apT('reject')) + '</button></div></article>';
    }).join('');
    box.querySelectorAll('[data-po]').forEach(b => b.addEventListener('click', () => apPoDecide(Number(b.dataset.po), b.dataset.d)));
}
async function apPoDecide(id, decision) {
    const card = document.getElementById('apPo' + id);
    card.querySelectorAll('button').forEach(b => b.disabled = true);
    try {
        const r = await (await fetch('../api/self-service/po_approvals.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'decide', id: id, decision: decision, typed_name: document.getElementById('apPoName' + id).value,
                                   comment: document.getElementById('apPoNote' + id).value }) })).json();
        if (!r.success) { showToast(r.error || apT('decide_failed'), 'error'); card.querySelectorAll('button').forEach(b => b.disabled = false); return; }
        showToast(apT('po_done_' + r.result), 'success');
        apPoLoad();
    } catch (e) {
        showToast(apT('decide_failed'), 'error');
        card.querySelectorAll('button').forEach(b => b.disabled = false);
    }
}

apPoLoad();
apLoad();
JS;

require_once __DIR__ . '/includes/footer.php';
