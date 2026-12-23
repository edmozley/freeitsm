/**
 * Virtual machines -> assets (#607): the screens. Every rule is the server's
 * (includes/services/vm_assets.php, through api/assets/vm_assets.php); this draws.
 *
 *   VmAssets.init({ base })                       base = the app root ('../../' on Servers, '../' on the asset page)
 *   VmAssets.openCreate(rows, { tenancy, onDone }) Assets -> Servers: the Create assets dialog for the VMs ticked
 *   VmAssets.loadGoneNotice(el, onChange)          Assets -> Servers: "N assets are for VMs that no longer exist. Review"
 *   VmAssets.mountAsset(assetId, opts)             the asset page: the Virtual machine tab, and the Retire notice
 *                                                  when the VM has gone
 *
 * The Retire dialog is shared by both pages, so retiring from the list and from the
 * asset itself cannot behave differently. Nothing is retired without a person pressing
 * Retire (Ed, 23 December 2026) - the notice offers, it never acts.
 *
 * Dialogs use the canonical .modal / .modal-content / .modal-header / .modal-body /
 * .modal-footer layout from assets/css/inbox.css, which both pages load.
 *
 * @wiki VM-Assets-Developer-Guide
 */
(function () {
    'use strict';
    if (window.VmAssets) return;

    let BASE = '../../';
    const T = (k, p) => window.t('asset-management.vm_assets.' + k, p);
    const esc = v => (v === null || v === undefined) ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); else window.alert(m); };
    const when = s => { if (!s) return ''; try { return window.fmtDateTime(window.parseUTCDate(s)) || s; } catch (e) { return s; } };
    const LAST = 'freeitsm.vmAssets.last';   // the dialog remembers the last type, status, location and company (this browser)

    function styles() {
        if (document.getElementById('vmAssetsCss')) return;
        const s = document.createElement('style');
        s.id = 'vmAssetsCss';
        s.textContent = `
            .vma-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3, 12px); margin-bottom: var(--space-4, 16px); }
            .vma-form label { display: block; font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text-muted, #666); margin-bottom: var(--space-1, 4px); }
            .vma-form select, .vma-form input { width: 100%; box-sizing: border-box; padding: var(--space-2, 8px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); color: var(--text, #333); font-size: var(--font-size-md, 13px); }
            .vma-hint { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); margin-top: var(--space-1, 4px); }
            .vma-intro { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin: 0 0 var(--space-4, 16px); line-height: 1.5; }
            .vma-summary { font-size: var(--font-size-md, 13px); font-weight: 600; margin: 0 0 var(--space-2, 8px); color: var(--text, #333); }
            .vma-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
            .vma-table th { text-align: left; font-weight: 600; color: var(--text-muted, #666); padding: var(--space-2, 8px); border-bottom: 1px solid var(--border, #ddd); }
            .vma-table td { padding: var(--space-2, 8px); border-bottom: 1px solid var(--border-light, #eee); color: var(--text, #333); vertical-align: top; }
            .vma-out-create, .vma-out-created { color: var(--success, #15803d); }
            .vma-out-link, .vma-out-linked_now { color: var(--accent, #2563eb); }
            .vma-out-linked, .vma-out-skip { color: var(--text-muted, #666); }
            .vma-out-failed { color: var(--danger, #b91c1c); }
            .vma-scroll { max-height: 45vh; overflow-y: auto; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); }
            .vma-notice { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, 8px) var(--space-3, 12px); padding: var(--space-3, 12px) var(--space-4, 16px); margin: 0 0 var(--space-3, 12px);
                border-radius: var(--radius-md, 6px); background: var(--warning-bg, #fff7e6); color: var(--warning-text, #92400e); font-size: var(--font-size-md, 13px); }
            .vma-notice.info { background: var(--surface-2, #f3f4f6); color: var(--text-muted, #555); }
            .vma-notice .btn { padding: var(--space-1, 4px) var(--space-3, 12px); font-size: var(--font-size-md, 13px); }
            .vma-linked { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); padding: var(--space-4, 16px) var(--space-5, 20px) 0; }
            .vma-actions { display: flex; gap: var(--space-2, 8px); flex-wrap: wrap; padding: var(--space-4, 16px) var(--space-5, 20px); }
            #vmNotice.vma-notice { margin: var(--space-4, 16px) var(--space-5, 20px) 0; }
            /* TRAP: display:flex above beats the hidden attribute - say it again for hidden. */
            .vma-notice[hidden], .modal-footer .btn[hidden] { display: none; }
        `;
        document.head.appendChild(s);
    }

    async function api(query, body) {
        const opts = body === undefined ? { credentials: 'same-origin' }
            : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
        const r = await fetch(BASE + 'api/assets/vm_assets.php' + (query || ''), opts);
        return r.json();
    }

    /** One dialog in the canonical layout. buttons: [{ label, cls, id, onClick }] - the last is the main one. */
    function modal(id, title, bodyHtml, buttons, wide) {
        styles();
        const old = document.getElementById(id);
        if (old) old.remove();
        const m = document.createElement('div');
        m.className = 'modal';
        m.id = id;
        m.setAttribute('role', 'dialog');
        m.setAttribute('aria-modal', 'true');
        m.innerHTML = `<div class="modal-content" style="max-width:${wide ? '820px' : '520px'}">
            <div class="modal-header">${esc(title)}</div>
            <div class="modal-body">${bodyHtml}</div>
            <div class="modal-footer"></div></div>`;
        const foot = m.querySelector('.modal-footer');
        buttons.forEach(b => {
            const el = document.createElement('button');
            el.type = 'button';
            el.className = 'btn ' + (b.cls || 'btn-secondary');
            if (b.id) el.id = b.id;
            el.textContent = b.label;
            el.addEventListener('click', () => b.onClick(m, el));
            foot.appendChild(el);
        });
        m.addEventListener('click', e => { if (e.target === m) close(m); });
        m.addEventListener('keydown', e => { if (e.key === 'Escape') close(m); });
        document.body.appendChild(m);
        requestAnimationFrame(() => m.classList.add('active'));
        return m;
    }
    function close(m) { m.classList.remove('active'); setTimeout(() => m.remove(), 300); }

    const opt = (v, label, sel) => `<option value="${esc(v)}"${String(v) === String(sel) ? ' selected' : ''}>${esc(label)}</option>`;

    // ── Create assets (Servers page) ─────────────────────────────────────────────

    /**
     * @param {Array} rows  the Servers rows ticked (each has vm_id, name, source)
     * @param {Object} o    { tenancy: {multi, active, all, default}, onDone }
     */
    async function openCreate(rows, o) {
        o = o || {};
        const ten = o.tenancy || { multi: false };
        const last = (() => { try { return JSON.parse(localStorage.getItem(LAST) || '{}'); } catch (e) { return {}; } })();
        let companies = [];
        if (ten.multi) {
            try { const d = await (await fetch(BASE + 'api/system/get_tenants.php?accessible=1')).json(); companies = (d && d.success && d.companies) || []; } catch (e) { companies = []; }
        }
        // Only a VM from a source with no company needs one chosen (Hyper-V's is its own).
        const askCompany = ten.multi && companies.length > 1 && rows.some(r => r.source !== 'hyperv');
        const startCo = last.tenant && companies.some(c => String(c.id) === String(last.tenant)) ? last.tenant : (ten.all ? '' : ten.active);

        const body = `
            <p class="vma-intro">${esc(T('dialog_intro'))}</p>
            <div class="vma-form">
                ${askCompany ? `<div><label for="vmaCompany">${esc(T('company'))}</label>
                    <select id="vmaCompany">${ten.all ? opt('', T('choose'), startCo) : ''}${companies.map(c => opt(c.id, c.name, startCo)).join('')}</select>
                    <div class="vma-hint">${esc(T('company_hint'))}</div></div>` : ''}
                <div><label for="vmaType">${esc(T('type'))}</label><select id="vmaType"></select></div>
                <div><label for="vmaStatus">${esc(T('status'))}</label><select id="vmaStatus"></select></div>
                <div><label for="vmaLocation">${esc(T('location'))}</label><select id="vmaLocation"></select></div>
            </div>
            <div class="vma-summary" id="vmaSummary" aria-live="polite"></div>
            <div class="vma-scroll"><table class="vma-table"><thead><tr>
                <th scope="col">${esc(T('col_vm'))}</th><th scope="col">${esc(T('col_source'))}</th><th scope="col">${esc(T('preview_heading'))}</th>
            </tr></thead><tbody id="vmaRows"></tbody></table></div>`;

        let done = false;
        const m = modal('vmaCreateModal', T('dialog_title'), body, [
            { label: window.t('common.cancel') || 'Cancel', id: 'vmaCancel', onClick: mm => { close(mm); if (done && o.onDone) o.onDone(); } },
            { label: T('btn_create'), cls: 'btn-primary', id: 'vmaGo', onClick: (mm, btn) => done ? (close(mm), o.onDone && o.onDone()) : create(btn) }
        ], true);
        const $ = id => m.querySelector('#' + id);
        const keys = rows.map(r => r.vm_id);
        const sourceOf = {}; rows.forEach(r => { sourceOf[r.vm_id] = r.source_name || r.source; });

        const tenant = () => askCompany ? $('vmaCompany').value : (ten.multi ? (ten.all ? (companies[0] && companies[0].id) || '' : ten.active) : '');
        const choice = () => ({ tenant_id: Number(tenant()) || null, asset_type_id: Number($('vmaType').value) || null,
            asset_status_id: Number($('vmaStatus').value) || null, location_id: Number($('vmaLocation').value) || null });

        async function loadLists() {
            const t = tenant();
            const q = t ? '?for_tenant=' + encodeURIComponent(t) : '';
            let ty = {}, st = {}, lo = {};
            try {
                [ty, st, lo] = await Promise.all(['get_asset_types.php', 'get_asset_status_types.php', 'get_asset_locations.php']
                    .map(f => fetch(BASE + 'api/assets/' + f + q).then(r => r.json())));
            } catch (e) { /* empty lists say it */ }
            const types = (ty.asset_types || []).filter(x => x.is_active !== false && x.is_active !== 0);
            const statuses = (st.asset_status_types || []).filter(x => x.is_active !== false && x.is_active !== 0 && !Number(x.is_retired));
            const locs = lo.locations || [];
            $('vmaType').innerHTML = opt('', T('choose'), '') + types.map(x => opt(x.id, x.name, last.type)).join('');
            $('vmaStatus').innerHTML = opt('', T('none'), '') + statuses.map(x => opt(x.id, x.name, last.status)).join('');
            $('vmaLocation').innerHTML = opt('', T('none'), '') + locs.map(x => opt(x.id, x.name, last.location)).join('');
            preview();
        }

        const outText = p => {
            if (p.outcome === 'create') return T('out_create');
            if (p.outcome === 'link') return T('out_link', { name: p.asset_name });
            if (p.outcome === 'linked') return T('out_linked', { name: p.asset_name });
            if (p.outcome === 'created') return T('out_created');
            if (p.outcome === 'linked_now') return T('out_linked_now', { name: p.asset_name });
            const why = p.reason && window.t('asset-management.vm_assets.reason_' + p.reason) !== 'asset-management.vm_assets.reason_' + p.reason
                ? T('reason_' + p.reason) : (p.reason || '');
            return p.outcome === 'failed' ? T('out_failed', { reason: why }) : why;
        };
        function draw(list) {
            $('vmaRows').innerHTML = list.map(p => `<tr><td>${esc(p.name)}</td><td>${esc(sourceOf[p.vm_key] || p.source_name || p.source)}</td>
                <td class="vma-out-${esc(p.outcome)}">${esc(outText(p))}</td></tr>`).join('');
        }

        let seq = 0;
        async function preview() {
            const c = choice();
            const mine = ++seq;
            $('vmaSummary').textContent = T('preview_loading');
            let d;
            try { d = await api('', Object.assign({ action: 'preview', vm_keys: keys }, c)); } catch (e) { d = null; }
            if (mine !== seq || done) return;
            if (!d || !d.success) { $('vmaSummary').textContent = T('failed', { error: (d && d.error) || '' }); $('vmaGo').disabled = true; return; }
            const n = k => d.rows.filter(p => p.outcome === k).length;
            draw(d.rows);
            $('vmaSummary').textContent = c.asset_type_id
                ? T('preview_summary', { create: n('create'), link: n('link'), skip: d.rows.length - n('create') - n('link') })
                : T('need_type');
            $('vmaGo').disabled = !c.asset_type_id || (n('create') + n('link')) === 0;
        }

        async function create(btn) {
            const c = choice();
            if (!c.asset_type_id) { $('vmaType').focus(); return; }
            btn.disabled = true;
            try { localStorage.setItem(LAST, JSON.stringify({ type: c.asset_type_id, status: c.asset_status_id, location: c.location_id, tenant: c.tenant_id })); } catch (e) { /* private window */ }
            let d;
            try { d = await api('', Object.assign({ action: 'create', vm_keys: keys }, c)); } catch (e) { d = null; }
            if (!d || !d.success) { toast(T('failed', { error: (d && d.error) || '' }), 'error'); btn.disabled = false; return; }
            done = true;
            draw(d.rows);
            $('vmaSummary').textContent = T('done', { created: d.created, linked: d.linked }) + (d.failed ? ' - ' + T('done_failed', { n: d.failed }) : '');
            toast(T('done', { created: d.created, linked: d.linked }), d.failed ? 'warning' : 'success');
            m.querySelectorAll('select').forEach(s => { s.disabled = true; });
            $('vmaCancel').hidden = true;
            btn.textContent = T('close');
            btn.disabled = false;
        }

        ['vmaType', 'vmaStatus', 'vmaLocation'].forEach(id => $(id).addEventListener('change', preview));
        if (askCompany) $('vmaCompany').addEventListener('change', loadLists);
        loadLists();
        setTimeout(() => (askCompany && !$('vmaCompany').value ? $('vmaCompany') : $('vmaType')).focus(), 50);
    }

    // ── Gone (Servers page) ──────────────────────────────────────────────────────

    /** Fills el with "N assets are for VMs that no longer exist. Review" - or hides it. */
    async function loadGoneNotice(el, onChange) {
        if (!el) return;
        styles();
        let d;
        try { d = await api('?gone=1'); } catch (e) { d = null; }
        const list = (d && d.success && d.gone) || [];
        if (!list.length) { el.hidden = true; el.textContent = ''; return; }
        el.hidden = false;
        el.className = 'vma-notice';
        el.setAttribute('role', 'status');
        el.innerHTML = `<span>${esc(list.length === 1 ? T('gone_notice_one') : T('gone_notice', { n: list.length }))}</span>`;
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'btn btn-secondary'; b.textContent = T('review');
        b.addEventListener('click', () => openGone(list, () => { loadGoneNotice(el, onChange); if (onChange) onChange(); }));
        el.appendChild(b);
    }

    function openGone(list, onChange) {
        const body = `<p class="vma-intro">${esc(T('gone_intro'))}</p>
            <div class="vma-scroll"><table class="vma-table"><thead><tr>
                <th scope="col"><input type="checkbox" id="vmaGoneAll" aria-label="${esc(T('select_all'))}"></th>
                <th scope="col">${esc(T('col_asset'))}</th><th scope="col">${esc(T('col_vm'))}</th><th scope="col">${esc(T('col_source'))}</th><th scope="col">${esc(T('col_gone'))}</th>
            </tr></thead><tbody>${list.map((g, i) => `<tr>
                <td><input type="checkbox" class="vma-gone-tick" data-i="${i}" aria-label="${esc(T('select_vm', { name: g.asset_name }))}"></td>
                <td><a href="${esc(BASE)}asset-management/?asset_id=${Number(g.asset_id)}">${esc(g.asset_name)}</a></td>
                <td>${esc(g.vm_name)}</td><td>${esc(g.source_label)}</td>
                <td>${esc(g.since ? when(g.since) : T('since_sync', { date: when(g.linked_datetime) }))}</td></tr>`).join('')}</tbody></table></div>`;
        const picked = mm => [...mm.querySelectorAll('.vma-gone-tick:checked')].map(c => list[Number(c.dataset.i)]);
        const m = modal('vmaGoneModal', T('gone_title'), body, [
            { label: T('close'), onClick: mm => close(mm) },
            { label: T('unlink'), onClick: async mm => {
                const items = picked(mm);
                if (!items.length) return;
                const ok = await window.showConfirm({ title: T('unlink'), message: items.map(g => T('unlink_confirm', { asset: g.asset_name, vm: g.vm_name })).join('\n'), okLabel: T('unlink') });
                if (!ok) return;
                for (const g of items) { await api('', { action: 'unlink', asset_id: g.asset_id }); }
                toast(T('unlinked'));
                close(mm); onChange();
            } },
            { label: T('retire'), cls: 'btn-primary', onClick: async mm => {
                const items = picked(mm);
                if (!items.length) return;
                // The Retired statuses are a company's; the asset page's view of the first asset gives them.
                const d = await api('?asset_id=' + Number(items[0].asset_id));
                const ten = items[0].tenant_id;
                if (items.some(g => g.tenant_id !== ten)) { toast(T('failed', { error: T('reason_company_denied') }), 'error'); return; }
                openRetire(items, (d && d.vm && d.vm.retired_statuses) || [], () => { close(mm); onChange(); });
            } }
        ], true);
        m.querySelector('#vmaGoneAll').addEventListener('change', e => m.querySelectorAll('.vma-gone-tick').forEach(c => { c.checked = e.target.checked; }));
    }

    // ── Retire (both pages) ──────────────────────────────────────────────────────

    /**
     * @param {Array} items     [{asset_id, asset_name, vm_name, source_label}]
     * @param {Array} statuses  the Retired statuses of their company [{id, name}]
     */
    function openRetire(items, statuses, onDone) {
        const title = items.length === 1 ? T('retire_title_one') : T('retire_title', { n: items.length });
        if (!statuses.length) {
            modal('vmaRetireModal', title, `<p class="vma-intro">${esc(T('no_retired_status'))}</p>`, [{ label: T('close'), cls: 'btn-primary', onClick: mm => close(mm) }]);
            return;
        }
        const body = `<p class="vma-intro">${items.map(g => esc(g.asset_name)).join(', ')}</p>
            <div class="vma-form" style="grid-template-columns: 1fr;">
                <div><label for="vmaRetStatus">${esc(T('retire_status'))}</label><select id="vmaRetStatus">${statuses.map(s => opt(s.id, s.name, statuses[0].id)).join('')}</select></div>
                <div><label for="vmaRetReason">${esc(T('retire_reason'))}</label><input type="text" id="vmaRetReason" maxlength="255" value="${esc(T('retire_reason_default', { source: items[0].source_label }))}"></div>
            </div>`;
        modal('vmaRetireModal', title, body, [
            { label: window.t('common.cancel') || 'Cancel', onClick: mm => close(mm) },
            { label: T('retire'), cls: 'btn-primary', onClick: async (mm, btn) => {
                btn.disabled = true;
                let d;
                try {
                    d = await api('', { action: 'retire', asset_ids: items.map(g => g.asset_id),
                        asset_status_id: Number(mm.querySelector('#vmaRetStatus').value), reason: mm.querySelector('#vmaRetReason').value });
                } catch (e) { d = null; }
                if (!d || !d.success) { toast(T('failed', { error: (d && d.error) || '' }), 'error'); btn.disabled = false; return; }
                if (d.failed && d.failed.length) toast(T('failed', { error: d.failed.map(f => f.error).join('; ') }), 'error');
                if (d.retired) toast(T('retired_done', { n: d.retired }));
                close(mm);
                if (onDone) onDone();
            } }
        ]);
    }

    // ── The asset page ───────────────────────────────────────────────────────────

    /**
     * @param {number} assetId
     * @param {Object} o  { tabsEl, bodyEl, noticeEl, switchTab(name), isCurrent(), assetName, onChange }
     */
    async function mountAsset(assetId, o) {
        styles();
        let d;
        try { d = await api('?asset_id=' + Number(assetId)); } catch (e) { d = null; }
        if (!d || !d.success || !d.vm || (o.isCurrent && !o.isCurrent())) return;
        const v = d.vm, vm = v.vm, src = v.source_label;
        const item = { asset_id: Number(assetId), asset_name: o.assetName || '', vm_name: v.link.vm_name, source_label: src };
        const unlink = async () => {
            const ok = await window.showConfirm({ title: T('unlink'), message: T('unlink_confirm', { asset: item.asset_name, vm: item.vm_name }), okLabel: T('unlink') });
            if (!ok) return;
            const r = await api('', { action: 'unlink', asset_id: Number(assetId) });
            if (r && r.success) { toast(T('unlinked')); if (o.onChange) o.onChange(); }
            else toast(T('failed', { error: (r && r.error) || '' }), 'error');
        };

        // The notice above Key info: offered, never acted on.
        if (o.noticeEl && !v.retired && (v.state === 'gone' || v.state === 'source_missing')) {
            const n = o.noticeEl;
            n.hidden = false;
            n.className = 'vma-notice' + (v.state === 'source_missing' ? ' info' : '');
            n.setAttribute('role', 'status');
            n.innerHTML = `<span>${esc(v.state === 'gone'
                ? T('gone_banner', { vm: v.link.vm_name, source: src }) + (v.since ? ' ' + T('gone_banner_since', { date: when(v.since) }) : '')
                : T('source_missing', { source: src }))}</span>`;
            if (v.state === 'gone') {
                const r = document.createElement('button');
                r.type = 'button'; r.className = 'btn btn-primary'; r.textContent = T('retire');
                r.addEventListener('click', () => openRetire([item], v.retired_statuses || [], () => { if (o.onChange) o.onChange(); }));
                n.appendChild(r);
            }
            const u = document.createElement('button');
            u.type = 'button'; u.className = 'btn btn-secondary'; u.textContent = T('unlink');
            u.addEventListener('click', unlink);
            n.appendChild(u);
        }

        // The Virtual machine tab: the VM's facts, read live from its source.
        if (!o.tabsEl || !o.bodyEl) return;
        const tab = document.createElement('button');
        tab.className = 'detail-tab';
        tab.dataset.dtab = 'vm';
        tab.textContent = T('tab');
        tab.onclick = () => o.switchTab && o.switchTab('vm');
        o.tabsEl.appendChild(tab);
        // The asset page's own Key info look (.asset-info-grid / .info-item), as its Intune tab uses.
        const fact = (k, val) => `<div class="info-item"><span class="info-label">${esc(T(k))}</span><span class="info-value">${esc(val === null || val === undefined || val === '' ? '-' : val)}</span></div>`;
        const size = gb => gb ? (gb >= 1024 ? (gb / 1024).toFixed(1) + ' TB' : Math.round(gb) + ' GB') : '';
        const how = { created: 'how_created', matched: 'how_matched', auto: 'how_auto' }[v.link.linked_how] || 'how_created';
        const panel = document.createElement('div');
        panel.className = 'detail-tab-panel detail-tab-panel--scroll';
        panel.dataset.dtabPanel = 'vm';
        panel.innerHTML = `
            <div class="vma-linked">${esc(T(how, { name: v.link.linked_by_name || '', date: when(v.link.linked_datetime) }))}</div>
            <div class="asset-info-grid">
                ${fact('f_source', vm ? vm.source_name : src)}
                ${fact('f_name', vm ? vm.name : v.link.vm_name)}
                ${vm ? fact('f_power', vm.power_state === 'active' ? T('running') : T('stopped')) : ''}
                ${vm ? fact('f_host', vm.host) : ''}
                ${vm ? fact('f_cluster', vm.cluster) : ''}
                ${vm ? fact('f_vcpus', vm.num_cpu) : ''}
                ${vm ? fact('f_memory', size(Number(vm.memory_gb))) : ''}
                ${vm ? fact('f_storage', size(Number(vm.hard_disk_size_gb))) : ''}
                ${vm ? fact('f_ip', vm.ip_address) : ''}
                ${vm ? fact('f_os', vm.guest_os) : ''}
                ${vm ? fact('f_last_synced', when(vm.last_synced)) : ''}
            </div>
            <div class="vma-actions">
                <a class="btn btn-secondary" href="${esc(BASE)}asset-management/servers/?q=${encodeURIComponent(v.link.vm_name || '')}">${esc(T('view_servers'))}</a>
            </div>`;
        const ub = document.createElement('button');
        ub.type = 'button'; ub.className = 'btn btn-secondary'; ub.textContent = T('unlink');
        ub.addEventListener('click', unlink);
        panel.querySelector('.vma-actions').appendChild(ub);
        o.bodyEl.appendChild(panel);
    }

    window.VmAssets = {
        init(o) { if (o && o.base) BASE = o.base; },
        openCreate, loadGoneNotice, openRetire, mountAsset
    };
})();
