/**
 * Contracts edit form: the term, the notice period and the last day to give notice (GH #570).
 *
 * The form only COLLECTS the terms and SHOWS the answer: the date itself is worked out on the
 * server, by contractNoticeCalc() through api/contracts/notice_preview.php - the same function
 * the save uses, so what this shows is what gets stored. Typing waits 250 ms before asking.
 *
 *   ContractNotice.init(apiBase)   wire the controls (once)
 *   ContractNotice.fill(contract)  the saved values (contract.notice from get_contract.php)
 *   ContractNotice.read()          the request fields for save_contract.php
 *
 * An older contract (no notice terms yet) opens with its days in the amount box and "Set the
 * date by hand" ticked, so its typed date is shown and kept until someone unticks it.
 *
 * @wiki Contracts-Notice-Developer-Guide
 */
window.ContractNotice = (function () {
    const $ = id => document.getElementById(id);
    const T = (k, p) => window.t('contracts.notice.' + k, p);
    let api = '', timer = null, seq = 0;

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const day = s => s ? (window.fmtNaiveDate ? fmtNaiveDate(new Date(s + 'T00:00:00')) : s) : '';
    const period = c => T('period_' + c.unit + (c.amount === 1 ? '_one' : ''), { n: c.amount });   // 1 month, not 1 months

    function showRenewal() {
        $('noticeRenewalWrap').hidden = $('noticeTerm').value !== 'auto';
    }
    function showOverride() {
        const on = $('noticeOverride').checked;
        $('noticeDateWrap').hidden = !on;
    }

    /** The worked-out answer, in words, under "Last day to give notice". */
    function render(calc) {
        const box = $('noticeCalc');
        if (!calc) { box.innerHTML = '<span class="notice-muted">' + esc(T('not_enough')) + '</span>'; return; }
        if (!calc.deadline) { box.innerHTML = esc(T('any_time', { period: period(calc) })); return; }
        let html = '<strong>' + esc(day(calc.deadline)) + '</strong>';
        let working = T('working', { end: day(calc.termination), period: period(calc), deadline: day(calc.deadline) });
        if (calc.end_of) working = T('working_end_of', { end: day(calc.termination), endof: T('end_of_' + calc.end_of) }) + '; ' + working;
        html += '<div class="notice-muted">' + esc(working) + '</div>';
        if (calc.next_term) html += '<div class="notice-warn">' + esc(T('next_term', { deadline: day(calc.deadline), end: day(calc.termination) })) + '</div>';
        box.innerHTML = html;
    }

    function preview() {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            const mine = ++seq;
            const q = new URLSearchParams();
            const f = read();
            ['term_type', 'renewal_months', 'notice_amount', 'notice_unit', 'notice_end_of'].forEach(k => { if (f[k] !== null && f[k] !== '') q.set(k, f[k]); });
            const end = $('contractEnd').value; if (end) q.set('contract_end', end);
            try {
                const r = await fetch(api + 'notice_preview.php?' + q.toString());
                const d = await r.json();
                if (mine === seq) render(d.success ? d.calc : null);
            } catch (e) { if (mine === seq) render(null); }
        }, 250);
    }

    function init(apiBase) {
        api = apiBase;
        if (!$('noticeTerm')) return;
        ['noticeTerm', 'noticeRenewal', 'noticeAmount', 'noticeUnit', 'noticeEndOf', 'contractEnd'].forEach(id => {
            const el = $(id); if (!el) return;
            el.addEventListener('input', () => { showRenewal(); preview(); });
            el.addEventListener('change', () => { showRenewal(); preview(); });
        });
        $('noticeOverride').addEventListener('change', showOverride);
        showRenewal(); showOverride(); preview();
    }

    function fill(c) {
        if (!$('noticeTerm')) return;
        const n = c.notice || {};
        $('noticeTerm').value = n.term_type || 'fixed';
        $('noticeRenewal').value = n.renewal_months || '';
        // An older contract: its days go in the amount box, its typed date stays (override).
        $('noticeAmount').value = n.notice_amount != null ? n.notice_amount : (c.notice_period_days || '');
        $('noticeUnit').value = n.notice_unit || 'days';
        $('noticeEndOf').value = n.notice_end_of || '';
        // Set by hand and there is a date: show it and keep it. Everything else is worked out.
        $('noticeOverride').checked = n.override !== false && !!c.notice_date;
        $('noticeDate').value = c.notice_date || '';
        showRenewal(); showOverride(); preview();
    }

    /** The request fields. Without the controls (before Database Verification) nothing. */
    function read() {
        if (!$('noticeTerm')) return {};
        const num = id => $(id).value === '' ? null : $(id).value;
        const term = $('noticeTerm').value;
        return {
            term_type: term,
            renewal_months: term === 'auto' ? num('noticeRenewal') : null,
            notice_amount: num('noticeAmount'),
            notice_unit: $('noticeUnit').value,
            notice_end_of: $('noticeEndOf').value || null,
            notice_date_override: $('noticeOverride').checked ? 1 : 0,
            notice_date: $('noticeOverride').checked ? ($('noticeDate').value || null) : null,
        };
    }

    return { init, fill, read };
})();
