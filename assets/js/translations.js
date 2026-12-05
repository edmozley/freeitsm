/**
 * System -> Translations (GH #329): system/translations/.
 *
 * Shows how complete a language is, downloads the strings it is missing, uploads the
 * translated files (each line checked on the server - includes/lang_overrides.php) and
 * lists what was used and what was not, with the reason. Exports the uploaded strings
 * for the project; removes them. Decides nothing itself.
 *
 * Needs i18n.js; toast.js and confirm.js come with the System header, csrf.js too (it
 * adds the token to the upload's fetch).
 */
(function () {
    'use strict';
    const API = '../../api/system/translations.php';
    const T = (k, p) => window.t('system.translations.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (text, type) => { if (typeof window.showToast === 'function') window.showToast(text, type); };
    const $ = id => document.getElementById(id);
    const locale = () => $('trLocale').value;
    const fmt = n => Number(n).toLocaleString();

    function paint(cov) {
        const t = cov.total;
        const done = t.shipped + t.uploaded;
        const pct = t.english ? Math.floor(done / t.english * 100) : 100;
        $('trSummary').textContent = T('summary', { pct, done: fmt(done), total: fmt(t.english), uploaded: fmt(t.uploaded), missing: fmt(t.missing) });
        $('trBar').innerHTML = t.english
            ? `<span class="shipped" style="width:${(t.shipped / t.english * 100).toFixed(2)}%"></span><span class="uploaded" style="width:${(t.uploaded / t.english * 100).toFixed(2)}%"></span>` : '';
        $('trRemoveAll').hidden = !t.uploaded;
        $('trExport').hidden = !t.uploaded;
        $('trDownload').disabled = !t.missing;
        const rows = cov.namespaces.filter(n => n.missing || n.uploaded);
        $('trTable').innerHTML = rows.length
            ? `<table class="tr"><thead><tr><th>${esc(T('col_part'))}</th><th class="num">${esc(T('col_english'))}</th><th class="num">${esc(T('col_shipped'))}</th><th class="num">${esc(T('col_uploaded'))}</th><th class="num">${esc(T('col_missing'))}</th><th></th></tr></thead><tbody>`
              + rows.map(n => `<tr><td><code>${esc(n.namespace)}</code></td><td class="num">${fmt(n.english)}</td><td class="num">${fmt(n.shipped)}</td>`
                  + `<td class="num">${fmt(n.uploaded)}</td><td class="num${n.missing ? ' tr-missing' : ''}">${fmt(n.missing)}</td>`
                  + `<td>${n.uploaded ? `<button type="button" class="tr-link" data-remove="${esc(n.namespace)}">${esc(T('remove'))}</button>` : ''}</td></tr>`).join('')
              + '</tbody></table>'
            : `<p class="tr-hint">${esc(T('complete'))}</p>`;
    }

    async function load() {
        $('trResults').innerHTML = '';
        const d = await (await fetch(API + '?action=coverage&locale=' + encodeURIComponent(locale()), { credentials: 'same-origin' })).json();
        if (!d.success) { toast(d.error || T('failed'), 'error'); return; }
        if (!d.ready) { $('trSummary').textContent = T('not_ready'); $('trUpload').disabled = true; }
        paint(d.coverage);
        history.replaceState(null, '', '?locale=' + encodeURIComponent(locale()));
    }

    $('trLocale').addEventListener('change', load);
    $('trDownload').addEventListener('click', () => { location.href = API + '?action=download&locale=' + encodeURIComponent(locale()); });
    $('trExport').addEventListener('click', () => { location.href = API + '?action=export&locale=' + encodeURIComponent(locale()); });
    $('trUpload').addEventListener('click', () => $('trFiles').click());

    $('trFiles').addEventListener('change', async () => {
        const files = [...$('trFiles').files];
        if (!files.length) return;
        const fd = new FormData();
        fd.append('action', 'upload');
        fd.append('locale', locale());
        files.forEach(f => fd.append('files[]', f, f.name));
        $('trUpload').disabled = true;
        try {
            const d = await (await fetch(API, { method: 'POST', credentials: 'same-origin', body: fd })).json();
            if (!d.success) { toast(d.error || T('failed'), 'error'); return; }
            const stored = d.results.reduce((s, r) => s + r.stored, 0);
            const failed = d.results.reduce((s, r) => s + r.failed.length, 0);
            toast(T('uploaded', { n: fmt(stored) }), failed ? 'warning' : 'success');
            $('trResults').innerHTML = d.results.map(r => {
                let li = `<li><strong>${esc(r.file)}</strong>: ${esc(T('result_line', { stored: fmt(r.stored), same: fmt(r.same), failed: fmt(r.failed.length) }))}`;
                if (r.failed.length) {
                    li += '<ul>' + r.failed.slice(0, 25).map(f => `<li class="bad">${f.key ? `<code>${esc(f.key)}</code> - ` : ''}${esc(f.error)}</li>`).join('')
                        + (r.failed.length > 25 ? `<li class="tr-dim">${esc(T('and_more', { n: r.failed.length - 25 }))}</li>` : '') + '</ul>';
                }
                return li + '</li>';
            }).join('');
            paint(d.coverage);
        } catch (e) {
            toast(T('failed'), 'error');
        } finally {
            $('trUpload').disabled = false;
            $('trFiles').value = '';
        }
    });

    async function remove(ns) {
        const ok = await window.showConfirm({ title: T('remove'), message: ns ? T('remove_one_confirm', { part: ns }) : T('remove_all_confirm'), okLabel: T('remove'), okClass: 'danger' });
        if (!ok) return;
        const d = await (await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'remove', locale: locale(), namespace: ns || '' }) })).json();
        if (!d.success) { toast(d.error || T('failed'), 'error'); return; }
        toast(T('removed', { n: fmt(d.removed) }), 'success');
        paint(d.coverage);
    }
    $('trRemoveAll').addEventListener('click', () => remove(null));
    $('trTable').addEventListener('click', e => { const b = e.target.closest('[data-remove]'); if (b) remove(b.dataset.remove); });

    load();
})();
