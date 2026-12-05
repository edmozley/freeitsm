/**
 * System -> Maintenance -> Delete records (GH #530): system/delete-records/.
 *
 * Find an asset or a person, show what deleting it touches (api/system/delete_records.php
 * ?action=preview), then Retire it or Delete it into the bin with its name typed; the Bin
 * tab lists deletes and Restores them. It decides nothing - every rule, and every refusal
 * with its reason, is the server's (includes/record_delete.php).
 *
 * Needs i18n.js, tz.js, toast.js and confirm.js (the System header brings the last two).
 */
(function () {
    'use strict';
    const API = '../../api/system/delete_records.php';
    const T = (k, p) => window.t('system.delete_records.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (text, type) => { if (typeof window.showToast === 'function') window.showToast(text, type); };
    const $ = id => document.getElementById(id);
    let binDays = 30;

    async function get(qs) {
        const r = await fetch(API + '?' + qs, { credentials: 'same-origin' });
        return r.json();
    }
    async function post(body) {
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }

    // ── Tabs ────────────────────────────────────────────────────────────
    document.querySelectorAll('.dr-tab').forEach(b => b.addEventListener('click', () => {
        document.querySelectorAll('.dr-tab').forEach(x => x.classList.toggle('active', x === b));
        $('drDelete').hidden = b.dataset.tab !== 'delete';
        $('drBin').hidden = b.dataset.tab !== 'bin';
        if (b.dataset.tab === 'bin') loadBin();
    }));

    // ── Find ────────────────────────────────────────────────────────────
    let findTimer = null;
    function find() {
        clearTimeout(findTimer);
        findTimer = setTimeout(async () => {
            const q = $('drSearch').value.trim();
            const box = $('drResults');
            if (!q) { box.innerHTML = ''; return; }
            const d = await get('action=find&type=' + encodeURIComponent($('drKind').value) + '&q=' + encodeURIComponent(q));
            if (!d.success) { box.innerHTML = `<div class="dr-empty">${esc(d.error || T('failed'))}</div>`; return; }
            box.innerHTML = d.records.length ? d.records.map(r =>
                `<button type="button" class="dr-result" data-id="${Number(r.id)}">#${Number(r.id)} <strong>${esc(r.name)}</strong>`
                + (r.sub ? ` <span class="dr-dim">${esc(r.sub)}</span>` : '')
                + (r.inactive ? ` <span class="dr-dim">(${esc(T('inactive'))})</span>` : '') + '</button>').join('')
                : `<div class="dr-empty">${esc(T('no_match'))}</div>`;
        }, 250);
    }
    $('drSearch').addEventListener('input', find);
    $('drKind').addEventListener('change', () => { $('drPreview').innerHTML = ''; find(); });
    $('drResults').addEventListener('click', e => {
        const b = e.target.closest('.dr-result');
        if (!b) return;
        document.querySelectorAll('.dr-result').forEach(x => x.classList.toggle('active', x === b));
        preview($('drKind').value, Number(b.dataset.id));
    });

    // ── Preview, Retire, Delete ─────────────────────────────────────────
    async function preview(type, id) {
        const box = $('drPreview');
        const d = await get('action=preview&type=' + encodeURIComponent(type) + '&id=' + id);
        if (!d.success) { box.innerHTML = `<div class="dr-card dr-empty">${esc(d.error || T('failed'))}</div>`; return; }
        const p = d.preview;
        let html = `<div class="dr-card"><div class="dr-head"><h2>${esc(p.name)}</h2>`
            + `<a href="${esc((window.APP_BASE || '/') + p.link)}" target="_blank" rel="noopener">${esc(T('open'))}</a></div>`;
        (p.warnings || []).forEach(w => { if (w === 'inventory_reports') html += `<div class="dr-warn">${esc(T('warn_inventory'))}</div>`; });
        html += `<h3>${esc(T('touches_heading'))}</h3>`;
        html += p.touches.length
            ? `<table class="dr"><thead><tr><th>${esc(T('col_table'))}</th><th>${esc(T('col_effect'))}</th><th>${esc(T('col_rows'))}</th></tr></thead><tbody>`
              + p.touches.map(t => `<tr><td><code>${esc(t.table)}.${esc(t.column)}</code></td><td>${esc(T(t.action === 'delete' ? 'effect_delete' : 'effect_null'))}</td><td>${Number(t.rows)}</td></tr>`).join('')
              + '</tbody></table>'
            : `<p class="dr-empty">${esc(T('touches_none'))}</p>`;
        html += '</div>';
        // A company: what is still in it. It is deleted only when this is empty.
        if (p.type === 'company' && (p.contents || []).length) {
            html += `<div class="dr-card"><h3>${esc(T('contents_heading'))}</h3><p class="dr-hint">${esc(T('contents_hint'))}</p>`
                + `<table class="dr"><thead><tr><th>${esc(T('col_table'))}</th><th>${esc(T('col_rows'))}</th></tr></thead><tbody>`
                + p.contents.map(c => `<tr><td><code>${esc(c.table)}.${esc(c.column)}</code></td><td>${Number(c.rows)}</td></tr>`).join('')
                + '</tbody></table></div>';
        }
        if (p.retire) {
            html += `<div class="dr-card"><h3>${esc(T('retire_heading'))}</h3>`
                + `<p class="dr-hint">${esc(p.retire.kind === 'asset_status' ? T('retire_asset', { status: p.retire.status }) : (p.retire.kind === 'company_inactive' ? T('retire_company') : T('retire_person')))}</p>`
                + `<button type="button" class="btn btn-primary" id="drRetire">${esc(T('retire'))}</button></div>`;
        }
        else if (p.retire_why) {
            html += `<div class="dr-card"><h3>${esc(T('retire_heading'))}</h3><p class="dr-hint">${esc(T(p.retire_why === 'already' ? 'retire_already' : 'retire_no_status'))}</p></div>`;
        }
        html += `<div class="dr-card"><h3>${esc(T('delete_heading'))}</h3>`;
        if (p.blocked === 'default_company') {
            html += `<div class="dr-stop">${esc(T('blocked_default_company'))}</div>`;
        } else if (p.blocked === 'not_empty') {
            html += `<div class="dr-stop">${esc(T('blocked_not_empty'))}</div>`;
        } else if (p.blocked) {
            const src = String(p.blocked).replace(/^source_imports:/, '');
            html += `<div class="dr-stop">${esc(T('blocked_source', { source: src }))}</div>`;
        } else {
            html += `<p class="dr-hint">${esc(T('delete_hint', { name: p.name, days: binDays }))}</p>`
                + `<div class="dr-confirm"><input type="text" id="drConfirm" autocomplete="off" aria-label="${esc(p.name)}">`
                + `<button type="button" class="btn dr-danger" id="drDeleteBtn" disabled>${esc(T('delete'))}</button></div>`;
        }
        html += '</div>';
        box.innerHTML = html;

        const retire = $('drRetire');
        if (retire) retire.addEventListener('click', async () => {
            retire.disabled = true;
            const r = await post({ action: 'retire', type, id });
            if (!r.success) { retire.disabled = false; toast(r.error || T('failed'), 'error'); return; }
            toast(T('retired'), 'success');
            preview(type, id);
        });
        const input = $('drConfirm'), del = $('drDeleteBtn');
        if (input && del) {
            const same = () => input.value.trim().toLowerCase() === String(p.name).trim().toLowerCase();
            input.addEventListener('input', () => { del.disabled = !same(); });
            del.addEventListener('click', async () => {
                if (!same()) return;
                del.disabled = true;
                const r = await post({ action: 'delete', type, id, confirm: input.value });
                if (!r.success) { del.disabled = false; toast(r.error || T('failed'), 'error'); return; }
                toast(T('deleted'), 'success');
                box.innerHTML = '';
                find();
            });
        }
    }

    // ── Bin ─────────────────────────────────────────────────────────────
    const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : v) : '';
    async function loadBin() {
        const d = await get('action=bin');
        const list = $('drBinList');
        if (!d.success) { list.innerHTML = `<div class="dr-empty">${esc(d.error || T('failed'))}</div>`; return; }
        if (!d.ready) { list.innerHTML = `<div class="dr-empty">${esc(T('not_ready'))}</div>`; return; }
        binDays = d.days;
        $('drKeep').innerHTML = d.choices.map(n => `<option value="${Number(n)}"${n === d.days ? ' selected' : ''}>${esc(T('bin_days', { n }))}</option>`).join('');
        if (!d.entries.length) { list.innerHTML = `<div class="dr-empty">${esc(T('bin_empty'))}</div>`; return; }
        list.innerHTML = `<table class="dr"><thead><tr><th>${esc(T('col_record'))}</th><th>${esc(T('col_deleted'))}</th><th>${esc(T('col_state'))}</th><th></th></tr></thead><tbody>`
            + d.entries.map(b => {
                const kind = T(b.type === 'asset' ? 'kind_asset' : (b.type === 'company' ? 'kind_company' : 'kind_person'));
                const state = b.restored ? T('state_restored', { date: when(b.restored), name: b.restored_by || '' })
                    : b.purged ? T('state_purged', { date: when(b.purged) })
                    : T('state_in_bin', { date: window.fmtNaiveDate ? window.fmtNaiveDate(b.purge_on) : b.purge_on });
                const can = !b.restored && !b.purged;
                return `<tr><td><strong>${esc(b.name)}</strong><div class="dr-dim">${esc(kind)} #${Number(b.record_id)} · ${esc(T('rows_touched', { n: b.rows }))}</div></td>`
                    + `<td>${esc(when(b.deleted))}<div class="dr-dim">${esc(b.deleted_by || '')}</div></td>`
                    + `<td>${esc(state)}</td>`
                    + `<td>${can ? `<button type="button" class="btn btn-primary dr-restore" data-id="${Number(b.id)}" data-name="${esc(b.name)}">${esc(T('restore'))}</button>` : ''}</td></tr>`;
            }).join('') + '</tbody></table>';
    }
    $('drBinList').addEventListener('click', async e => {
        const b = e.target.closest('.dr-restore');
        if (!b) return;
        const ok = await window.showConfirm({ title: T('restore'), message: T('restore_confirm', { name: b.dataset.name }), okLabel: T('restore'), okClass: 'primary' });
        if (!ok) return;
        b.disabled = true;
        const r = await post({ action: 'restore', bin_id: Number(b.dataset.id) });
        if (!r.success) { b.disabled = false; toast(r.error || T('failed'), 'error'); return; }
        toast(T('restored'), 'success');
        loadBin();
    });
    $('drKeep').addEventListener('change', async e => {
        const r = await post({ action: 'settings', days: Number(e.target.value) });
        if (!r.success) { toast(r.error || T('failed'), 'error'); return; }
        binDays = r.days;
        toast(T('saved'), 'success');
        loadBin();
    });

    // The bin's days, for the delete hint, before anything is picked.
    get('action=bin').then(d => { if (d && d.success) binDays = d.days; }).catch(() => {});
})();
