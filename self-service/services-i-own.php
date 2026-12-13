<?php
// FIRST: the version guard runs before anything from includes/ is read.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - Services I own (GH #505 stage 3).
 *
 * For an access service's owner, deputy, or a member of its owning people group: each
 * service with its members, the requests waiting for them (approve / reject), Add a
 * person and Remove - at once, or after the owner's line manager approves on a service
 * set to need a second approval. "Keep at least N" applies. Everything is decided by
 * api/self-service/access.php from the session's person; the page only draws it.
 * The guard runs before the header: a hidden tab is not a permission.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/access_portal.php';
require_once __DIR__ . '/../includes/services/access_reviews.php';
if (empty($_SESSION['ss_user_id'])) { header('Location: login.php'); exit; }
// An owner, or a reviewer with an access review waiting (the fallback reviewer owns nothing).
$soConn = connectToDatabase();
if (!AccessPortal::ownedServiceIds($soConn, (int)$_SESSION['ss_user_id']) && !AccessReviewsService::myItems($soConn, (int)$_SESSION['ss_user_id'])) { header('Location: index.php'); exit; }

$pageTitleKey = 'self-service.access.owned_title';
$activeNav    = 'services_i_own';
$translationNamespaces = ['common', 'self-service', 'access'];
$needsAccessReview = true;   // the Reviews section (footer.php loads assets/js/access-review-item.js)
$pageStyles = <<<'CSS'
.so-wrap { width: 100%; box-sizing: border-box; padding: var(--space-6, 24px) 28px 48px; }
.so-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-1, 4px); color: var(--text, #333); }
.so-sub { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); margin: 0 0 var(--space-5, 20px); line-height: 1.55; }
.so-svc { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: var(--space-4, 16px) 18px; margin: 0 0 var(--space-4, 16px); }
.so-svc h2 { margin: 0 0 2px; font-size: var(--font-size-xl, 16px); color: var(--text, #333); }
.so-svc h3 { margin: var(--space-4, 16px) 0 6px; font-size: var(--font-size-md, 13px); text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted, #666); }
.so-dim { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); line-height: 1.5; }
.so-row { display: flex; gap: 10px; align-items: center; padding: var(--space-2, 8px) 0; border-bottom: 1px solid var(--border-soft, #f1f1f1); font-size: var(--font-size-md, 13px); color: var(--text, #333); }
.so-row:last-child { border-bottom: none; }
.so-row .so-who { flex: 1; min-width: 0; }
.so-pill { display: inline-block; font-size: var(--font-size-sm, 12px); padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); background: var(--warning-bg, #fff7e6); color: var(--warning-text, #92400e); margin-left: 6px; }
.so-add { display: flex; gap: var(--space-2, 8px); flex-wrap: wrap; align-items: center; margin-top: 10px; position: relative; }
.so-reason { padding: 7px 10px; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); min-width: 240px; }
.so-add input { padding: 7px 10px; border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); min-width: 220px; }
.so-hits { position: absolute; top: 100%; left: 0; z-index: 5; background: var(--surface, #fff); border: 1px solid var(--border, #d6dde3); border-radius: var(--radius-md, 6px); min-width: 280px; max-height: 240px; overflow-y: auto; box-shadow: 0 6px 18px var(--shadow, rgba(0,0,0,.12)); }
.so-hits button { display: block; width: 100%; text-align: left; background: none; border: none; padding: var(--space-2, 8px) 10px; cursor: pointer; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
.so-hits button:hover { background: var(--surface-3, #f4f6f8); }
.so-empty { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: 22px; color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); }
CSS;
require_once __DIR__ . '/includes/header.php';
?>
    <div class="so-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.access.owned_title')); ?></h1>
        <p class="so-sub"><?php echo htmlspecialchars(t('self-service.access.owned_sub')); ?></p>
        <?php /* Access reviews waiting for this person (Access-Module-Design, stage 2) - above
                 the services, because they have a due date. Hidden when there are none. */ ?>
        <section class="so-svc so-reviews" id="reviews" hidden>
            <h2><?php echo htmlspecialchars(t('access.portal.reviews_title')); ?></h2>
            <div class="so-dim"><?php echo htmlspecialchars(t('access.portal.reviews_sub')); ?></div>
            <div id="soReviews"></div>
        </section>
        <section class="so-svc so-review-open" id="soReviewOpen" hidden>
            <p><a href="#reviews" id="soReviewBack" class="acc-back">&larr; <?php echo htmlspecialchars(t('access.portal.back')); ?></a></p>
            <div id="soReviewBody"></div>
        </section>
        <div id="soList"></div>
    </div>
<?php
$pageScripts = <<<'JS'
const soEsc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
const ST = (k, p) => window.t('self-service.access.' + k, p);
const soApi = '../api/self-service/access.php';
const soDate = v => v ? (window.fmtDate ? window.fmtDate(v) : v) : '';
let soTimer = null;

async function soPost(body) {
    const r = await fetch(soApi, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    return r.json();
}

async function soLoad() {
    let d;
    try { d = await (await fetch(soApi + '?view=owned', { credentials: 'same-origin' })).json(); } catch (e) { d = null; }
    const box = document.getElementById('soList');
    if (!d || !d.success) { box.innerHTML = '<div class="so-empty">' + soEsc(ST('load_failed')) + '</div>'; return; }
    const svcs = d.services || [];
    if (!svcs.length) { box.innerHTML = '<div class="so-empty">' + soEsc(ST('owned_none')) + '</div>'; return; }
    box.innerHTML = svcs.map(s => {
        const notes = [];
        if (s.min_members) notes.push(ST('keep_at_least', { n: s.min_members }));
        if (s.second_approval) notes.push(ST('needs_second'));
        let h = '<section class="so-svc" data-service="' + Number(s.id) + '"><h2>' + soEsc(s.name) + '</h2>'
            + (s.description ? '<div class="so-dim">' + soEsc(s.description) + '</div>' : '')
            + (notes.length ? '<div class="so-dim">' + soEsc(notes.join(' · ')) + '</div>' : '');
        if (s.requests.length) {
            h += '<h3>' + soEsc(ST('waiting_for_you')) + '</h3>' + s.requests.map(r => '<div class="so-row"><div class="so-who">'
                + soEsc(ST(r.action === 'add' ? 'req_add' : 'req_remove', { person: r.person, service: s.name }))
                + '<div class="so-dim">' + soEsc(ST('asked_by', { name: r.asked_by, date: soDate(r.created) })) + (r.reason ? ' · ' + soEsc(r.reason) : '') + '</div></div>'
                + '<button class="btn btn-primary" data-decide="' + Number(r.id) + '" data-approve="1">' + soEsc(ST('approve')) + '</button>'
                + '<button class="btn btn-secondary" data-decide="' + Number(r.id) + '" data-approve="0">' + soEsc(ST('reject')) + '</button></div>').join('');
        }
        h += '<h3>' + soEsc(ST('members', { n: s.members.length })) + '</h3>';
        h += s.members.length ? s.members.map(m => '<div class="so-row"><div class="so-who"><strong>' + soEsc(m.name) + '</strong>'
            + (m.pending ? '<span class="so-pill">' + soEsc(ST('pending_removal')) + '</span>' : (m.state !== 'active' ? '<span class="so-pill">' + soEsc(m.state === 'policy' ? window.t('access.service.st_policy') : ST('state_' + m.state)) + '</span>' : ''))
            + '<div class="so-dim">' + soEsc(m.email || '') + ' · ' + soEsc(ST('since', { date: soDate(m.since) }))
            + (m.ends ? ' · ' + soEsc(ST('ends_on', { date: soDate(m.ends) })) : '') + '</div></div>'
            // Stage 4: when the access ends - not on a service whose changes need a second approval.
            + (s.can_set_end && m.state === 'active' && !m.pending ? '<button class="btn btn-secondary" data-ends="' + Number(m.grant_id) + '" data-date="' + soEsc(m.ends || '') + '">' + soEsc(ST('ends')) + '</button>' : '')
            + ((m.state === 'active' || m.state === 'policy') && !m.pending ? '<button class="btn btn-secondary" data-remove="' + Number(m.grant_id) + '" data-name="' + soEsc(m.name) + '">' + soEsc(ST('remove')) + '</button>' : '')
            + '</div>').join('') : '<div class="so-dim">' + soEsc(ST('no_members')) + '</div>';
        h += '<div class="so-add"><input type="search" data-find="' + Number(s.id) + '" placeholder="' + soEsc(ST('add_placeholder')) + '" autocomplete="off"><div class="so-hits" hidden></div></div>';
        return h + '</section>';
    }).join('');
}

const soBox = document.getElementById('soList');
soBox.addEventListener('input', e => {
    const inp = e.target.closest('[data-find]');
    if (!inp) return;
    clearTimeout(soTimer);
    soTimer = setTimeout(async () => {
        const hits = inp.parentElement.querySelector('.so-hits');
        const q = inp.value.trim();
        if (q.length < 2) { hits.hidden = true; return; }
        const d = await (await fetch(soApi + '?view=people&service=' + encodeURIComponent(inp.dataset.find) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })).json();
        const people = (d && d.people) || [];
        hits.innerHTML = people.length ? people.map(p => '<button type="button" data-add="' + Number(p.id) + '" data-name="' + soEsc(p.name) + '">' + soEsc(p.name) + ' <span class="so-dim">' + soEsc(p.email || '') + '</span></button>').join('')
            : '<div class="so-dim" style="padding:var(--space-2, 8px) 10px;">' + soEsc(ST('no_match')) + '</div>';
        hits.hidden = false;
    }, 250);
});
soBox.addEventListener('click', async e => {
    const svc = e.target.closest('[data-service]');
    const sid = svc ? Number(svc.dataset.service) : 0;
    const add = e.target.closest('[data-add]');
    if (add) {
        const ok = await showConfirm({ title: ST('add'), message: ST('add_confirm', { name: add.dataset.name }), okLabel: ST('add') });
        if (!ok) return;
        const r = await soPost({ action: 'owner_add', service_id: sid, user_id: Number(add.dataset.add), reason: '' });
        if (!r.success) { showToast(r.error || ST('failed'), 'error'); return; }
        showToast(ST(r.pending ? 'sent_to_manager' : 'added'), 'success');
        soLoad(); return;
    }
    // Remove: the button becomes a reason box with Remove / Cancel, in the row.
    const rm = e.target.closest('[data-remove]');
    if (rm) {
        const row = rm.closest('.so-row');
        rm.outerHTML = '<input type="text" class="so-reason" maxlength="500" placeholder="' + soEsc(ST('remove_reason', { name: rm.dataset.name })) + '">'
            + '<button class="btn btn-primary" data-confirm-remove="' + Number(rm.dataset.remove) + '">' + soEsc(ST('remove')) + '</button>'
            + '<button class="btn btn-secondary" data-cancel-remove="1">' + soEsc(ST('cancel')) + '</button>';
        row.querySelector('.so-reason').focus();
        return;
    }
    if (e.target.closest('[data-cancel-remove]')) { soLoad(); return; }
    // Ends (stage 4): the button becomes a date box with Save / No end, in the row.
    const en = e.target.closest('[data-ends]');
    if (en) {
        en.outerHTML = '<input type="date" class="so-reason" value="' + soEsc(en.dataset.date) + '" aria-label="' + soEsc(ST('ends')) + '">'
            + '<button class="btn btn-primary" data-save-ends="' + Number(en.dataset.ends) + '">' + soEsc(ST('ends_save')) + '</button>'
            + '<button class="btn btn-secondary" data-save-ends="' + Number(en.dataset.ends) + '" data-never="1">' + soEsc(ST('ends_never')) + '</button>'
            + '<button class="btn btn-secondary" data-cancel-remove="1">' + soEsc(ST('cancel')) + '</button>';
        return;
    }
    const se = e.target.closest('[data-save-ends]');
    if (se) {
        const until = se.dataset.never ? '' : se.closest('.so-row').querySelector('input[type=date]').value;
        if (!se.dataset.never && !until) { showToast(ST('ends_pick'), 'error'); return; }
        const r = await soPost({ action: 'owner_set_end', grant_id: Number(se.dataset.saveEnds), until });
        if (!r.success) { showToast(r.error || ST('failed'), 'error'); return; }
        showToast(ST('ends_saved'), 'success');
        soLoad(); return;
    }
    const cr = e.target.closest('[data-confirm-remove]');
    if (cr) {
        const reason = cr.closest('.so-row').querySelector('.so-reason').value.trim();
        if (!reason) { showToast(ST('need_reason'), 'error'); return; }
        const r = await soPost({ action: 'owner_remove', service_id: sid, grant_id: Number(cr.dataset.confirmRemove), reason });
        if (!r.success) { showToast(r.error || ST('failed'), 'error'); return; }
        showToast(ST(r.pending ? 'sent_to_manager' : 'removed'), 'success');
        soLoad(); return;
    }
    const dc = e.target.closest('[data-decide]');
    if (dc) {
        const r = await soPost({ action: 'decide', request_id: Number(dc.dataset.decide), approve: dc.dataset.approve === '1' });
        if (!r.success) { showToast(r.error || ST('failed'), 'error'); return; }
        showToast(ST(dc.dataset.approve === '1' ? 'approved' : 'rejected'), 'success');
        soLoad();
    }
});

soLoad();

// ── Access reviews waiting for me ───────────────────────────────────────
const AT = (k, p) => window.t('access.portal.' + k, p);
async function soReviews() {
    let d;
    try { d = await (await fetch(soApi + '?view=reviews', { credentials: 'same-origin' })).json(); } catch (e) { d = null; }
    const sec = document.getElementById('reviews');
    const list = (d && d.success && d.reviews) || [];
    sec.hidden = !list.length;
    document.getElementById('soReviews').innerHTML = list.map(r => '<div class="so-row"><div class="so-who"><strong>' + soEsc(r.service) + '</strong>'
        + (r.overdue ? '<span class="so-pill">' + soEsc(AT('overdue')) + '</span>' : '')
        + '<div class="so-dim">' + soEsc(AT('due', { date: soDate(r.due), left: r.pending, total: r.total })) + '</div></div>'
        + '<button class="btn btn-primary" data-review="' + Number(r.id) + '">' + soEsc(AT('open')) + '</button></div>').join('');
    // Opened from the email's link: straight to the first review.
    if (location.hash === '#reviews' && list.length === 1 && !window.__soOpened) { window.__soOpened = true; soOpenReview(list[0].id); }
}
async function soOpenReview(id) {
    let d;
    try { d = await (await fetch(soApi + '?view=review&item=' + encodeURIComponent(id), { credentials: 'same-origin' })).json(); } catch (e) { d = null; }
    if (!d || !d.success) { showToast((d && d.error) || ST('failed'), 'error'); return; }
    document.getElementById('reviews').hidden = true;
    document.getElementById('soList').hidden = true;
    document.getElementById('soReviewOpen').hidden = false;
    AccessReviewItem.render(document.getElementById('soReviewBody'), d, {
        api: soApi, keepAll: d.options.keep_all, reasonKeep: d.options.reason_keep, onChanged: () => soOpenReview(id),
    });
    window.scrollTo(0, 0);
}
document.getElementById('soReviews').addEventListener('click', e => {
    const b = e.target.closest('[data-review]');
    if (b) soOpenReview(Number(b.dataset.review));
});
document.getElementById('soReviewBack').addEventListener('click', e => {
    e.preventDefault();
    document.getElementById('soReviewOpen').hidden = true;
    document.getElementById('soList').hidden = false;
    soReviews(); soLoad();
});
soReviews();
JS;
require_once __DIR__ . '/includes/footer.php';
