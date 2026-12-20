/**
 * Checklists on a change (GH #558) - the Checklists section of the change view.
 *
 *   ChangeChecklists.mount(element, { changeId })
 *
 * Lists the change's checklists (copies of Checklists templates), each step answered
 * Done / Failed / N/A with a comment - a failed step needs one - and who answered when.
 * Attach and Remove for people with Changes write access; read-only people see the
 * answers and nothing to press. Everything is saved through
 * api/change-management/change_checklists.php and recorded in the change's history.
 * The section draws nothing at all until the tables exist (Database Verification).
 */
(function () {
    'use strict';

    const T = (k, p) => window.t('change-management.checklists.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const api = () => (window.API_BASE || '../api/change-management/') + 'change_checklists.php';
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); else alert(m); };

    async function call(body) {
        const r = await fetch(api(), { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }

    function answerLabel(result) {
        return result === 'pass' ? T('done') : result === 'fail' ? T('failed') : result === 'na' ? T('na') : '';
    }

    function render(el, data) {
        if (!data.ready) { el.innerHTML = ''; el.hidden = true; return; }
        el.hidden = false;
        const canWrite = !!data.can_write;
        let html = `<h3>${esc(T('heading'))}</h3>`;
        if (data.required && data.checklists.length) html += `<p class="chg-chk-note">${esc(T('required_note'))}</p>`;
        if (!data.checklists.length) html += `<p class="chg-chk-empty">${esc(T('none'))}</p>`;
        data.checklists.forEach(c => {
            const bits = [T('progress', { answered: c.answered_items, total: c.total_items })];
            if (c.failed_items) bits.push(T('failed_count', { count: c.failed_items }));
            if (c.na_items) bits.push(T('na_count', { count: c.na_items }));
            html += `<div class="chg-chk" data-id="${c.id}">
                <div class="chg-chk-head">
                    <strong>${esc(c.title)}</strong>
                    <span class="chg-chk-meta${c.failed_items ? ' has-failed' : ''}">${esc(bits.join(' - '))}</span>
                    ${canWrite ? `<button type="button" class="btn btn-secondary btn-sm" data-remove="${c.id}">${esc(T('remove'))}</button>` : ''}
                </div>
                <ol class="chg-chk-steps">${c.items.map(i => `
                    <li class="chg-chk-step${i.result ? ' is-' + i.result : ''}">
                        <div class="chg-chk-step-main">
                            <span class="chg-chk-title">${esc(i.title)}${Number(i.is_mandatory) ? '' : ` <em class="chg-chk-opt">(${esc(T('optional'))})</em>`}</span>
                            ${i.description ? `<div class="chg-chk-desc">${esc(i.description)}</div>` : ''}
                            ${i.result ? `<div class="chg-chk-answer"><span class="chg-chk-badge is-${i.result}">${esc(answerLabel(i.result))}</span>
                                ${i.exception_note ? `<span class="chg-chk-comment">${esc(i.exception_note)}</span>` : ''}
                                <span class="chg-chk-who">${esc(T('answered_by', { name: i.answered_by_name || '', date: (typeof window.formatDateTime === 'function' ? window.formatDateTime(i.answered_datetime) : (i.answered_datetime || '')) }))}</span></div>` : ''}
                        </div>
                        ${canWrite ? `<div class="chg-chk-actions">
                            ${['pass', 'fail', 'na'].map(r => `<button type="button" class="chg-chk-pick is-${r}${i.result === r ? ' is-on' : ''}" aria-pressed="${i.result === r}" data-item="${i.id}" data-result="${r}">${esc(answerLabel(r))}</button>`).join('')}
                            ${i.result ? `<button type="button" class="chg-chk-pick" data-item="${i.id}" data-result="">${esc(T('clear'))}</button>` : ''}
                        </div>` : ''}
                    </li>`).join('')}
                </ol>
            </div>`;
        });
        if (canWrite) {
            html += data.templates.length
                ? `<div class="chg-chk-attach"><select class="form-select" id="chgChkTemplate"><option value="">${esc(T('choose'))}</option>
                    ${data.templates.map(t => `<option value="${t.id}">${esc(t.title)}</option>`).join('')}</select>
                    <button type="button" class="btn btn-primary btn-sm" data-attach="1">${esc(T('attach'))}</button></div>`
                : `<p class="chg-chk-empty">${esc(T('none_templates'))}</p>`;
        }
        el.innerHTML = html;
        renderReviewSummary(data);
    }

    /**
     * The post-implementation review's summary (the design, #558 point 6): each checklist's
     * counts, then every failed and not-applicable step with its comment. The PIR block
     * draws an empty #pirChecklistSummary; nothing shows when the change has no review.
     */
    function renderReviewSummary(data) {
        const box = document.getElementById('pirChecklistSummary');
        if (!box) return;
        const lists = (data && data.ready && data.checklists) || [];
        if (!lists.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.hidden = false;
        box.innerHTML = `<strong>${esc(T('heading'))}</strong>` + lists.map(c => {
            const bits = [T('progress', { answered: c.answered_items, total: c.total_items })];
            if (c.failed_items) bits.push(T('failed_count', { count: c.failed_items }));
            if (c.na_items) bits.push(T('na_count', { count: c.na_items }));
            const odd = c.items.filter(i => i.result === 'fail' || i.result === 'na');
            return `<p>${esc(c.title)}: ${esc(bits.join(' - '))}</p>`
                + (odd.length ? `<ul class="chg-chk-review">${odd.map(i => `<li><span class="chg-chk-badge is-${i.result}">${esc(answerLabel(i.result))}</span> ${esc(i.title)}${i.exception_note ? ' - ' + esc(i.exception_note) : ''}</li>`).join('')}</ul>` : '');
        }).join('');
    }

    async function load(el, changeId) {
        try {
            const r = await fetch(api() + '?change_id=' + encodeURIComponent(changeId));
            const d = await r.json();
            if (!d.success) throw new Error(d.error || '');
            render(el, d);
        } catch (e) {
            el.hidden = false;
            el.innerHTML = `<h3>${esc(T('heading'))}</h3><p class="chg-chk-empty">${esc(T('load_failed'))}</p>`;
        }
    }

    function mount(el, opts) {
        if (!el || !opts || !opts.changeId) return;
        const changeId = opts.changeId;
        el.hidden = true;
        el.addEventListener('click', async ev => {
            const b = ev.target.closest('button');
            if (!b) return;
            let body = null;
            if (b.dataset.attach) {
                const tpl = el.querySelector('#chgChkTemplate');
                if (!tpl || !tpl.value) return;
                body = { action: 'attach', change_id: changeId, template_id: Number(tpl.value) };
            } else if (b.dataset.remove) {
                const title = b.closest('.chg-chk').querySelector('strong').textContent;
                const ok = typeof window.showConfirm === 'function'
                    ? await window.showConfirm({ title: T('remove'), message: T('remove_confirm', { title }), okLabel: T('remove'), okClass: 'danger' })
                    : confirm(T('remove_confirm', { title }));
                if (!ok) return;
                body = { action: 'remove', checklist_id: Number(b.dataset.remove) };
            } else if (b.dataset.item) {
                const result = b.dataset.result;
                let note = null;
                if (result === 'fail' || result === 'pass' || result === 'na') {
                    // A failed step needs a comment (decided with the requester); the others may have one.
                    // The shared dialog's text box (assets/js/confirm.js) - the text
                    // arrives on onConfirm, never on the promise (that stays a boolean).
                    const stepTitle = b.closest('.chg-chk-step').querySelector('.chg-chk-title').firstChild.textContent.trim();
                    let typed = '';
                    const ok = await window.showConfirm({
                        title: answerLabel(result) + ': ' + stepTitle,
                        message: result === 'fail' ? T('fail_prompt') : T('comment_prompt'),
                        okLabel: answerLabel(result),
                        okClass: result === 'fail' ? 'danger' : 'primary',
                        textarea: { label: T('comment_prompt'), focus: true },
                        onConfirm: s => { typed = (s && s.text) || ''; }
                    });
                    if (!ok) return;
                    note = typed;
                    if (result === 'fail' && note === '') { toast(T('fail_prompt'), 'error'); return; }
                }
                body = { action: 'result', item_id: Number(b.dataset.item), result, note };
            }
            if (!body) return;
            b.disabled = true;
            try {
                const d = await call(body);
                if (!d.success) { toast(d.error || T('load_failed'), 'error'); b.disabled = false; return; }
                render(el, d);
                if (typeof window.loadActivityTimeline === 'function') window.loadActivityTimeline(changeId);
            } catch (e) {
                toast(T('load_failed'), 'error');
                b.disabled = false;
            }
        });
        load(el, changeId);
    }

    window.ChangeChecklists = { mount };
})();
