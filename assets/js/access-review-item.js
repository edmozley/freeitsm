/**
 * One service's access review - who has it, the flags, Keep / Remove, and the record
 * (Access-Module-Design, stage 2). Shared by Access -> Reviews (Access managers) and the
 * portal's Services I own -> Reviews (owners), which pass their own endpoint:
 *
 *   AccessReviewItem.render(hostElement, itemGetResponse, { api, onChanged })
 *
 * The endpoint answers POST {action:'review_decide', decision_id, decision, reason} and
 * {action:'review_keep_all', item_id} - named so, because the portal's endpoint already has a
 * 'decide' (for requests). Every row says whether this viewer may decide it (may_decide).
 * A decision is final: once written the row shows who decided, when and why - never a button.
 * Remove always asks why; Keep asks why only when Access -> Settings requires it.
 * Strings are window.t('access.review.*').
 */
const AccessReviewItem = (function () {
    const T = (k, p) => window.t('access.review.' + k, p);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : String(v).slice(0, 16)) : '';
    const day = v => v ? (window.fmtDate ? window.fmtDate(v) : String(v).slice(0, 10)) : '';
    const FLAG_CLASS = { left: 'bad', moved: 'wait', never: 'quiet', directory: 'info', self: 'quiet' };

    async function post(api, body) {
        const r = await fetch(api, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }

    function decisionCell(p, opts) {
        if (p.decision !== 'pending') {
            const pill = p.decision === 'keep' ? '<span class="asv-pill ok">' + esc(T('kept')) + '</span>'
                : '<span class="asv-pill bad">' + esc(T('removed')) + '</span>';
            const rem = p.decision === 'remove' && p.removal_state !== 'done'
                ? ' <span class="asv-pill wait">' + esc(T('removal_' + (p.removal_state || 'pending'))) + '</span>' : '';
            return pill + rem
                + (p.reason ? '<span class="asv-small">' + esc(p.reason) + '</span>' : '')
                + '<span class="asv-small">' + esc(T('decided_by', { name: p.decided_by || '?', when: when(p.decided) })) + (p.via_keep_all ? ' ' + esc(T('via_keep_all')) : '') + '</span>';
        }
        if (!p.may_decide) {
            return '<span class="asv-pill quiet">' + esc(T('waiting')) + '</span>'
                + (p.flags.includes('self') ? '<span class="asv-small">' + esc(T('self_note')) + '</span>' : '');
        }
        return '<div class="arv-decide" data-id="' + p.id + '">'
            + '<button type="button" class="btn btn-secondary btn-sm" data-act="keep">' + esc(T('keep')) + '</button>'
            + '<button type="button" class="btn btn-secondary btn-sm arv-remove" data-act="remove">' + esc(T('remove')) + '</button>'
            + '<div class="arv-reason" hidden><input type="text" maxlength="500"><button type="button" class="btn btn-primary btn-sm" data-act="confirm"></button>'
            + '<button type="button" class="btn btn-secondary btn-sm" data-act="cancel">' + esc(T('cancel')) + '</button></div></div>';
    }

    function render(host, d, opts) {
        const it = d.item, people = d.people;
        const pending = people.filter(p => p.decision === 'pending').length;
        const mayAny = people.some(p => p.may_decide);
        let html = '<div class="arv-head">'
            + '<div><strong>' + esc(d.service.name) + '</strong> <span class="asv-small" style="display:inline">' + esc(it.campaign) + '</span></div>'
            + '<div class="arv-meta">'
            + (it.state === 'done' ? '<span class="asv-pill ok">' + esc(T('state_done')) + '</span>'
                : (it.overdue ? '<span class="asv-pill bad">' + esc(T('overdue', { date: day(it.due) })) + '</span>'
                              : '<span class="asv-pill wait">' + esc(T('due', { date: day(it.due) })) + '</span>'))
            + ' <span class="asv-small" style="display:inline">' + esc(T('progress', { done: people.length - pending, total: people.length })) + '</span></div></div>';
        // Honesty rule 1: how far the list can be trusted.
        html += '<p class="arv-trust ' + (it.trust === 'directory' ? 'ok' : 'warn') + '">' + esc(T(it.trust === 'directory' ? 'trust_directory' : 'trust_record')) + '</p>';
        if (opts.keepAll && mayAny && pending > 0) {
            html += '<p><button type="button" class="btn btn-secondary" data-act="keep_all">' + esc(T('keep_all')) + '</button></p>';
        }
        html += people.length ? '<table class="asv-table arv-table"><thead><tr><th>' + esc(T('c_person')) + '</th><th>' + esc(T('c_since')) + '</th><th>'
            + esc(T('c_flags')) + '</th><th>' + esc(T('c_decision')) + '</th></tr></thead><tbody>'
            + people.map(p => '<tr><td>' + esc(p.name) + '<span class="asv-small">' + esc(p.email || '') + '</span></td>'
                + '<td>' + esc(day(p.since) || '-') + '<span class="asv-small">' + esc(T('source_' + (p.source || 'analyst'))) + '</span></td>'
                + '<td>' + (p.flags.length ? p.flags.map(f => '<span class="asv-pill ' + (FLAG_CLASS[f] || 'quiet') + '" title="' + esc(T('flag_' + f + '_title')) + '">' + esc(T('flag_' + f)) + '</span>').join('') : '<span class="asv-small">-</span>') + '</td>'
                + '<td>' + decisionCell(p, opts) + '</td></tr>').join('') + '</tbody></table>'
            : '<p class="asv-small">' + esc(T('nobody')) + '</p>';
        host.innerHTML = html;

        host.querySelectorAll('.arv-decide').forEach(box => {
            const id = +box.dataset.id, reasonRow = box.querySelector('.arv-reason'), input = reasonRow.querySelector('input'), confirmBtn = reasonRow.querySelector('[data-act="confirm"]');
            let decision = '';
            const ask = (what) => {
                decision = what;
                input.placeholder = T(what === 'remove' ? 'reason_remove' : 'reason_keep');
                confirmBtn.textContent = T(what);
                reasonRow.hidden = false;
                input.focus();
            };
            const send = async (what, reason) => {
                const r = await post(opts.api, { action: 'review_decide', decision_id: id, decision: what, reason });
                if (!r.success) { showToast(r.error || T('failed'), 'error'); return; }
                showToast(T(what === 'keep' ? 'kept_toast' : 'removed_toast'), 'success');
                opts.onChanged();
            };
            box.querySelector('[data-act="keep"]').addEventListener('click', () => opts.reasonKeep ? ask('keep') : send('keep', ''));
            box.querySelector('[data-act="remove"]').addEventListener('click', () => ask('remove'));
            box.querySelector('[data-act="cancel"]').addEventListener('click', () => { reasonRow.hidden = true; input.value = ''; });
            confirmBtn.addEventListener('click', () => {
                const reason = input.value.trim();
                if (!reason) { showToast(T(decision === 'remove' ? 'reason_remove_needed' : 'reason_keep_needed'), 'error'); input.focus(); return; }
                send(decision, reason);
            });
        });
        const ka = host.querySelector('[data-act="keep_all"]');
        if (ka) ka.addEventListener('click', async () => {
            if (!confirm(T('keep_all_confirm', { n: pending }))) return;
            const r = await post(opts.api, { action: 'review_keep_all', item_id: it.id });
            if (!r.success) { showToast(r.error || T('failed'), 'error'); return; }
            showToast(T('kept_all_toast', { n: r.kept }), 'success');
            opts.onChanged();
        });
    }

    return { render };
})();
