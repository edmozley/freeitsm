/**
 * Contracts: the DPA, TOMs and transfers fields (GH #569) - fills and reads the markup
 * from includes/contracts/dp_fields.php on the supplier form ('sup') and the contract
 * form ('con'). Saved through the ordinary save endpoints.
 *
 * On a contract, DPA and TOMs are the SUPPLIER's unless "This contract has its own" is
 * ticked: unticked, the fields show the supplier's values, read only, with where they come
 * from; ticked, they are the contract's own and editable. Only what applies is sent - an
 * unticked override sends no values, so the contract's own are kept for next time.
 */
window.ContractDp = (function () {
    'use strict';
    const T = (k, p) => window.t('contracts.dp.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $ = id => document.getElementById(id);
    const KINDS = { dpa: ['DpaRequired', 'DpaStatus', 'DpaSigned', 'DpaLink'], toms: ['TomsStatus', 'TomsReviewed', 'TomsLink'] };
    const KEYS = { DpaRequired: 'dpa_required', DpaStatus: 'dpa_status', DpaSigned: 'dpa_signed_date', DpaLink: 'dpa_link',
                   TomsStatus: 'toms_status', TomsReviewed: 'toms_reviewed_date', TomsLink: 'toms_link' };
    const DEFAULTS = { dpa_required: 'not_assessed', toms_status: 'not_assessed' };

    function setFields(p, kind, values) {
        KINDS[kind].forEach(f => { const el = $(p + f); if (el) el.value = values[KEYS[f]] ?? DEFAULTS[KEYS[f]] ?? ''; });
    }
    function disable(p, kind, off) {
        KINDS[kind].forEach(f => { const el = $(p + f); if (el) el.disabled = off; });
    }

    /** Supplier form: its own values. */
    function fillSupplier(s) {
        setFields('sup', 'dpa', s || {});
        setFields('sup', 'toms', s || {});
    }
    function readSupplier() {
        const out = {};
        [...KINDS.dpa, ...KINDS.toms].forEach(f => { const el = $('sup' + f); if (el) out[KEYS[f]] = el.value || null; });
        return out;
    }

    /**
     * Contract form. dp = get_contract's data_protection (null before Database
     * Verification: the section is hidden).
     */
    function fillContract(dp, supplierName) {
        const box = $('conDpSection');
        if (!box) return;
        box.hidden = !dp;
        if (!dp) return;
        ['dpa', 'toms'].forEach(kind => {
            const tick = $('conOwn' + kind[0].toUpperCase() + kind.slice(1));
            const own = !!(dp.own && dp.own[kind + '_own']) || !dp.has_supplier;
            if (tick) {
                tick.checked = own;
                tick.disabled = !dp.has_supplier;   // no supplier: it is always the contract's own
                tick.onchange = () => showKind(kind, dp, supplierName);
            }
            showKind(kind, dp, supplierName);
        });
        $('conTransferState').value = dp.transfer_state || 'not_assessed';
        $('conTransferRows').innerHTML = '';
        (dp.transfers || []).forEach(addRow);
        if (!$('conTransferAdd').dataset.wired) {
            $('conTransferAdd').dataset.wired = '1';
            $('conTransferAdd').addEventListener('click', () => addRow({}));
            $('conTransferState').addEventListener('change', syncRows);
        }
        syncRows();
    }

    /** Ticked: the contract's own, editable. Unticked: the supplier's, read only. */
    function showKind(kind, dp, supplierName) {
        const cap = kind[0].toUpperCase() + kind.slice(1);
        const tick = $('conOwn' + cap);
        const own = tick ? tick.checked : true;
        if (own) {
            setFields('con', kind, dp.own || {});
        } else {
            const eff = dp[kind] || {};
            const vals = {};
            Object.keys(eff).forEach(k => { vals[kind + '_' + k] = eff[k]; });
            // The supplier's values are what applies while the box is unticked.
            if (dp[kind] && dp[kind].source === 'supplier') setFields('con', kind, vals);
        }
        disable('con', kind, !own);
        const src = $('conSource' + cap);
        if (src) src.textContent = own ? T('from_contract') : T('from_supplier', { name: supplierName || '' });
    }

    function syncRows() {
        const wrap = $('conTransferRowsWrap');
        if (wrap) wrap.hidden = $('conTransferState').value !== 'yes';
    }

    function addRow(r) {
        const C = (window.CONTRACT_DP && window.CONTRACT_DP.countries) || {};
        const M = (window.CONTRACT_DP && window.CONTRACT_DP.mechanisms) || {};
        const row = document.createElement('div');
        row.className = 'dp-transfer-row';
        row.innerHTML = '<select class="dp-country" aria-label="' + esc(T('country')) + '"><option value="">' + esc(T('choose')) + '</option>'
            + Object.keys(C).map(code => '<option value="' + esc(code) + '"' + (code === r.country ? ' selected' : '') + '>' + esc(C[code]) + '</option>').join('') + '</select>'
            + '<select class="dp-mechanism" aria-label="' + esc(T('mechanism')) + '"><option value="">' + esc(T('choose')) + '</option>'
            + Object.keys(M).map(m => '<option value="' + esc(m) + '"' + (m === r.mechanism ? ' selected' : '') + '>' + esc(M[m]) + '</option>').join('') + '</select>'
            + '<input type="url" class="dp-link" placeholder="https://..." aria-label="' + esc(T('link')) + '" value="' + esc(r.link || '') + '">'
            + '<button type="button" class="btn btn-secondary btn-sm dp-remove">' + esc(T('remove')) + '</button>';
        row.querySelector('.dp-remove').addEventListener('click', () => row.remove());
        $('conTransferRows').appendChild(row);
    }

    /** What the contract form sends: the override flags, the values that apply to the contract, the transfers. */
    function readContract() {
        const box = $('conDpSection');
        if (!box || box.hidden) return {};
        const out = {};
        ['dpa', 'toms'].forEach(kind => {
            const tick = $('conOwn' + kind[0].toUpperCase() + kind.slice(1));
            const own = tick ? tick.checked : true;
            out[kind + '_own'] = own ? 1 : 0;
            if (own) KINDS[kind].forEach(f => { out[KEYS[f]] = $('con' + f).value || null; });
        });
        out.transfer_state = $('conTransferState').value || 'not_assessed';
        out.transfers = out.transfer_state === 'yes'
            ? [...document.querySelectorAll('#conTransferRows .dp-transfer-row')].map(r => ({
                country: r.querySelector('.dp-country').value, mechanism: r.querySelector('.dp-mechanism').value || null,
                link: r.querySelector('.dp-link').value.trim() || null })).filter(r => r.country)
            : [];
        return out;
    }

    /** The contract view: a summary line and the values, read only. */
    function viewHtml(dp, supplierName) {
        if (!dp) return '';
        const C = (window.CONTRACT_DP && window.CONTRACT_DP.countries) || {};
        const M = (window.CONTRACT_DP && window.CONTRACT_DP.mechanisms) || {};
        const v = (x, map) => x ? esc(map ? (T(map + '.' + x)) : x) : T('none');
        // Dates in the analyst's chosen format, as the rest of the contract page writes them.
        const fd = d => (d && typeof window.fmtNaiveDate === 'function') ? window.fmtNaiveDate(new Date(d)) : d;
        const link = u => u ? '<a href="' + esc(u) + '" target="_blank" rel="noopener">' + esc(u) + '</a>' : T('none');
        const src = s => '<span class="dp-src">' + esc(s === 'supplier' ? T('from_supplier', { name: supplierName || '' }) : T('from_contract')) + '</span>';
        const open = (dp.open || []).map(o => '<span class="dp-open-pill">' + esc(T('open.' + o)) + '</span>').join(' ');
        const rows = [
            [T('dpa_required'), v(dp.dpa.required, 'required') + ' ' + src(dp.dpa.source)],
            [T('dpa_status'), v(dp.dpa.status, 'status')],
            [T('dpa_signed_date'), esc(fd(dp.dpa.signed_date) || T('none'))],
            [T('dpa_link'), link(dp.dpa.link)],
            [T('toms_status'), v(dp.toms.status, 'toms_status_opt') + ' ' + src(dp.toms.source)],
            [T('toms_reviewed_date'), esc(fd(dp.toms.reviewed_date) || T('none')) + (dp.toms.review_due ? ' <span class="dp-src">' + esc(T('review_due', { date: fd(dp.toms.review_due) })) + '</span>' : '')],
            [T('toms_link'), link(dp.toms.link)],
            [T('transfer_state'), v(dp.transfer_state, 'required')],
        ];
        (dp.transfers || []).forEach(t => rows.push([esc(C[t.country] || t.country), (t.mechanism ? esc(M[t.mechanism] || t.mechanism) : '<span class="dp-open-pill">' + esc(T('open.transfer_no_mechanism')) + '</span>') + (t.link ? ' - ' + link(t.link) : '')]));
        return '<div class="dp-summary">' + (dp.open && dp.open.length ? open : (dp.assessed ? '<span class="dp-clear-pill">' + esc(T('all_clear')) + '</span>' : '<span class="dp-src">' + esc(T('collapsed_note')) + '</span>')) + '</div>'
            + '<table class="dp-view">' + rows.map(r => '<tr><th>' + r[0] + '</th><td>' + r[1] + '</td></tr>').join('') + '</table>';
    }

    return { fillSupplier, readSupplier, fillContract, readContract, viewHtml };
})();
