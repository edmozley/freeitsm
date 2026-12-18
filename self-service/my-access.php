<?php
// FIRST: the version guard runs before anything from includes/ is read.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - My access (GH #505 stage 3).
 *
 * The access services the signed-in person has, since when and why, with "Give it up"
 * - which follows the service's choice (straight away / the owner approves / a
 * catalogue item). Below, any second approvals waiting for them as somebody's line
 * manager. Everything is decided by api/self-service/access.php from the session's
 * person; the page only draws the answer.
 *
 * The guard runs before the header (see my-equipment.php for why): a hidden tab is not
 * a permission.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/access_portal.php';
if (empty($_SESSION['ss_user_id'])) { header('Location: login.php'); exit; }
if (!AccessPortal::hasMyAccess(connectToDatabase(), (int)$_SESSION['ss_user_id'])) { header('Location: index.php'); exit; }

$pageTitleKey = 'self-service.access.mine_title';
$activeNav    = 'my_access';
$translationNamespaces = ['common', 'self-service'];
$pageStyles = <<<'CSS'
.ac-wrap { width: 100%; box-sizing: border-box; padding: var(--space-6, 24px) 28px 48px; }
.ac-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-1, 4px); color: var(--text, #333); }
.ac-wrap h2 { font-size: var(--font-size-xl, 16px); font-weight: 600; margin: 28px 0 10px; color: var(--text, #333); }
.ac-sub { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); margin: 0 0 var(--space-5, 20px); line-height: 1.55; }
.ac-list { display: flex; flex-direction: column; gap: 10px; }
.ac-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: 14px var(--space-4, 16px); display: flex; gap: 14px; align-items: flex-start; }
.ac-card .ac-main { flex: 1; min-width: 0; }
.ac-card h3 { margin: 0 0 2px; font-size: var(--font-size-lg, 14px); color: var(--text, #333); }
.ac-dim { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); line-height: 1.5; }
.ac-dim a { color: var(--accent, #155e75); text-decoration: none; }   /* How to use it, accept the policy (stage 4) */
.ac-dim a:hover { text-decoration: underline; }
.ac-pill { display: inline-block; font-size: var(--font-size-sm, 12px); padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); background: var(--surface-3, #f1f3f5); color: var(--text-muted, #666); margin-left: 6px; }
.ac-pill.wait { background: var(--warning-bg, #fff7e6); color: var(--warning-text, #92400e); }
.ac-actions { display: flex; gap: 6px; flex-shrink: 0; }
.ac-empty { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: 22px; color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); }
CSS;
require_once __DIR__ . '/includes/header.php';
?>
    <div class="ac-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.access.mine_title')); ?></h1>
        <p class="ac-sub"><?php echo htmlspecialchars(t('self-service.access.mine_sub')); ?></p>
        <div id="acList"></div>
        <div id="acApprovals"></div>
    </div>
<?php
$pageScripts = <<<'JS'
const acEsc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
const AT = (k, p) => window.t('self-service.access.' + k, p);
const acApi = '../api/self-service/access.php';
const acDate = v => v ? (window.fmtDate ? window.fmtDate(v) : v) : '';

async function acPost(body) {
    const r = await fetch(acApi, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    return r.json();
}

async function acLoad() {
    let d;
    try { d = await (await fetch(acApi + '?view=mine', { credentials: 'same-origin' })).json(); } catch (e) { d = null; }
    const list = document.getElementById('acList');
    if (!d || !d.success) { list.innerHTML = '<div class="ac-empty">' + acEsc(AT('load_failed')) + '</div>'; return; }
    const rows = d.access || [];
    list.innerHTML = rows.length ? '<div class="ac-list">' + rows.map(a => {
        let state = '';
        if (a.pending) state = '<span class="ac-pill wait">' + acEsc(AT('pending_removal')) + '</span>';
        else if (a.state === 'adding') state = '<span class="ac-pill wait">' + acEsc(AT('state_adding')) + '</span>';
        else if (a.state === 'removing') state = '<span class="ac-pill wait">' + acEsc(AT('state_removing')) + '</span>';
        else if (a.state === 'failed') state = '<span class="ac-pill wait">' + acEsc(AT('state_failed')) + '</span>';
        else if (a.state === 'policy') state = '<span class="ac-pill wait">' + acEsc(AT('state_policy')) + '</span>';
        const can = a.state === 'active' && !a.pending;
        return '<div class="ac-card"><div class="ac-main"><h3>' + acEsc(a.name) + state + '</h3>'
            + (a.description ? '<div class="ac-dim">' + acEsc(a.description) + '</div>' : '')
            + '<div class="ac-dim">' + acEsc(AT('since', { date: acDate(a.since) })) + ' &middot; '
            // GH #572: somebody asked for it for this person.
            + acEsc(a.requested_by ? AT('source_request_for', { name: a.requested_by, id: a.request_id }) : AT('source_' + (a.source || 'analyst')))
            + (a.ends ? ' &middot; ' + acEsc(AT('ends_on', { date: acDate(a.ends) })) : '') + '</div>'
            // Stage 4: the service's how-to article, only when this person may read it (the server decides).
            + (a.article_id ? '<div class="ac-dim"><a href="help-centre.php?article=' + Number(a.article_id) + '">' + acEsc(AT('how_to')) + '</a></div>' : '')
            // Stage 4: the policy to accept before the access is given.
            + (a.policy_course_id ? '<div class="ac-dim"><a href="course.php?id=' + Number(a.policy_course_id) + '">' + acEsc(AT('accept_policy')) + '</a></div>' : '')
            + '</div>'
            + (can ? '<div class="ac-actions"><button class="btn btn-secondary" data-giveup="' + Number(a.grant_id) + '" data-name="' + acEsc(a.name) + '" data-mode="' + acEsc(a.removal) + '">' + acEsc(AT('remove')) + '</button></div>' : '')
            + '</div>';
    }).join('') + '</div>' : '<div class="ac-empty">' + acEsc(AT('none')) + '</div>';

    const ap = d.approvals || [];
    document.getElementById('acApprovals').innerHTML = ap.length
        ? '<h2>' + acEsc(AT('waiting_for_you')) + '</h2><div class="ac-list">' + ap.map(acRequestCard).join('') + '</div>' : '';
}

function acRequestCard(r) {
    const what = AT(r.action === 'add' ? 'req_add' : 'req_remove', { person: r.person, service: r.service });
    return '<div class="ac-card"><div class="ac-main"><h3>' + acEsc(what) + '</h3>'
        + '<div class="ac-dim">' + acEsc(AT('asked_by', { name: r.asked_by, date: acDate(r.created) })) + (r.reason ? ' &middot; ' + acEsc(r.reason) : '') + '</div></div>'
        + '<div class="ac-actions"><button class="btn btn-primary" data-decide="' + Number(r.id) + '" data-approve="1">' + acEsc(AT('approve')) + '</button>'
        + '<button class="btn btn-secondary" data-decide="' + Number(r.id) + '" data-approve="0">' + acEsc(AT('reject')) + '</button></div></div>';
}

async function acGiveUp(grantId, name, mode) {
    const ok = await showConfirm({ title: AT('give_up'), message: AT(mode === 'none' ? 'give_up_now' : (mode === 'form' ? 'give_up_form' : 'give_up_owner'), { service: name }), okLabel: AT('remove'), okClass: 'danger' });
    if (!ok) return;
    const r = await acPost({ action: 'give_up', grant_id: grantId });
    if (!r.success) { showToast(r.error || AT('failed'), 'error'); return; }
    if (r.form_id) { location.href = 'catalogue.php?id=' + encodeURIComponent(r.form_id); return; }
    showToast(AT(r.pending ? 'sent_to_owner' : 'given_up'), 'success');
    acLoad();
}

async function acDecide(id, approve) {
    const r = await acPost({ action: 'decide', request_id: id, approve });
    if (!r.success) { showToast(r.error || AT('failed'), 'error'); return; }
    showToast(AT(approve ? 'approved' : 'rejected'), 'success');
    acLoad();
}

document.querySelector('.ac-wrap').addEventListener('click', e => {
    const g = e.target.closest('[data-giveup]');
    if (g) { acGiveUp(Number(g.dataset.giveup), g.dataset.name, g.dataset.mode); return; }
    const d = e.target.closest('[data-decide]');
    if (d) acDecide(Number(d.dataset.decide), d.dataset.approve === '1');
});

acLoad();
JS;
require_once __DIR__ . '/includes/footer.php';
