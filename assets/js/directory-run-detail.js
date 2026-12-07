/**
 * "What this import would do / did" - one directory import run, person by person.
 * Shared by System -> Authentication -> Entra (system/sso/entra.php) and the
 * LDAP/AD provider page (system/sso/provider.php); both carry the same modal
 * markup (#runModal, #runFilters, #runPeople, #runFooterNote).
 *
 * TRAP: the filters, the search and the paging are done by the SERVER
 * (api/system/get_directory_sync_log.php). This screen used to load the first
 * 1,000 rows and filter those in the browser, so on a 3,000-person preview the
 * people sorted after the first 1,000 - updates, skips - could never be seen,
 * though their chips showed the right counts (issue #529). Never go back to
 * filtering a capped list on the client.
 */
(function () {
    const API = '../../api/system/get_directory_sync_log.php';
    const PAGE = 500;
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const T = (k, vars) => window.t('system.sso.' + k, vars);
    const num = n => Number(n || 0).toLocaleString();

    /* Every action the engine records, in the order somebody cares about them:
       the things that need attention first, the rows saying "nothing happened"
       last. `on` is whether the filter starts selected - 'unchanged' does not,
       because on a healthy run it is nearly everything and says nothing. */
    const RUN_ACTIONS = [
        { key: 'error', on: true }, { key: 'conflict', on: true }, { key: 'create', on: true },
        { key: 'update', on: true }, { key: 'adopt', on: true }, { key: 'deactivate', on: true },
        { key: 'group_join', on: true }, { key: 'group_leave', on: true },
        { key: 'skip', on: true }, { key: 'unchanged', on: false }
    ];

    /* A preview describes the future and an import describes the past. Labelling
       a preview row "Added" would state as fact something nobody has agreed to
       yet, so the tense follows the mode. */
    const actionLabel = (action, mode) =>
        window.t('system.sso.act_' + (mode === 'preview' ? 'will_' : 'did_') + action) || action;

    let st = null;      // the run on screen: { runId, mode, shown:Set, q, loaded, total }
    let seq = 0;        // a slow reply for an old filter must not overwrite a newer one
    let searchTimer = null;

    function rowHtml(e) {
        return `<tr data-act="${esc(e.action)}">
            <td class="who">${esc(e.display_name || '—')}${e.directory_username ? '<small>' + esc(e.directory_username) + '</small>' : ''}</td>
            <td><span class="act ${esc(e.action)}">${esc(actionLabel(e.action, st.mode))}</span></td>
            <td>${esc(e.detail || '')}</td>
        </tr>`;
    }

    function tableHtml() {
        return '<table class="people"><thead><tr>'
            + '<th style="width:30%;">' + esc(T('run_col_person')) + '</th>'
            + '<th style="width:20%;">' + esc(T('run_col_what')) + '</th>'
            + '<th>' + esc(T('run_col_detail')) + '</th>'
            + '</tr></thead><tbody></tbody></table>';
    }

    function footer() {
        const note = $('runFooterNote');
        note.innerHTML = '';
        if (!st || !st.total || st.loaded >= st.total) {
            if (st && st.total > PAGE) note.textContent = T('run_showing', { n: num(st.loaded), total: num(st.total) });
            return;
        }
        note.appendChild(document.createTextNode(T('run_showing', { n: num(st.loaded), total: num(st.total) }) + ' '));
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-test btn-sm';
        b.textContent = T('run_more');
        b.addEventListener('click', () => { b.disabled = true; load(true); });
        note.appendChild(b);
    }

    async function load(append) {
        const my = ++seq;
        if (!st.shown.size) {
            st.loaded = 0; st.total = 0;
            $('runPeople').innerHTML = '<div class="run-empty">' + esc(T('run_none_shown')) + '</div>';
            footer();
            return;
        }
        const params = new URLSearchParams({
            run_id: st.runId,
            actions: [...st.shown].join(','),
            q: st.q,
            offset: append ? st.loaded : 0,
            limit: PAGE
        });
        try {
            const d = await (await fetch(API + '?' + params)).json();
            if (my !== seq) return;
            if (!d.success) {
                $('runPeople').innerHTML = '<div class="run-empty">' + esc(d.error || 'Failed') + '</div>';
                return;
            }
            st.total = d.total || 0;
            const rows = (d.entries || []).map(rowHtml).join('');
            if (!append) {
                st.loaded = 0;
                $('runPeople').innerHTML = st.total
                    ? tableHtml()
                    : '<div class="run-empty">' + esc(T('run_none_shown')) + '</div>';
            }
            const body = $('runPeople').querySelector('tbody');
            if (body) body.insertAdjacentHTML('beforeend', rows);
            st.loaded += (d.entries || []).length;
            footer();
        } catch (e) {
            if (my !== seq) return;
            $('runPeople').innerHTML = '<div class="run-empty">' + esc(String(e.message || e)) + '</div>';
        }
    }

    window.openRunDetail = async function (runId, mode, startedAt, status) {
        $('runModalTitle').textContent = T('run_modal_' + (mode === 'preview' ? 'preview' : 'live'));
        $('runModalSub').textContent = startedAt && window.fmtDateTime ? window.fmtDateTime(startedAt) : '';
        $('runPreviewBanner').style.display = mode === 'preview' ? '' : 'none';
        $('runFilters').innerHTML = '';
        $('runPeople').innerHTML = '<div class="run-empty">' + esc(T('run_loading')) + '</div>';
        $('runFooterNote').innerHTML = '';
        $('runModal').classList.add('open');
        st = null;
        const my = ++seq;

        try {
            // The counts come with any page; asking for one row gets them cheaply.
            const d = await (await fetch(API + '?run_id=' + encodeURIComponent(runId) + '&limit=1')).json();
            if (my !== seq) return;
            if (!d.success) {
                $('runPeople').innerHTML = '<div class="run-empty">' + esc(d.error || 'Failed') + '</div>';
                return;
            }
            const counts = d.by_action || {};
            // A run the brake stopped has no entries at all - which is correct
            // and needs saying, not an empty table.
            if (!d.total) {
                $('runPeople').innerHTML = '<div class="run-empty">' + esc(T(
                    status === 'stopped' ? 'run_none_stopped' : 'run_none')) + '</div>';
                return;
            }
            st = {
                runId, mode, q: '', loaded: 0, total: 0,
                shown: new Set(RUN_ACTIONS.filter(a => a.on && counts[a.key]).map(a => a.key))
            };
            $('runFilters').innerHTML = RUN_ACTIONS.filter(a => counts[a.key]).map(a =>
                '<button type="button" class="chip' + (st.shown.has(a.key) ? ' on' : '') + '" data-act="' + a.key + '">'
                + esc(actionLabel(a.key, mode)) + '<span class="n">' + num(counts[a.key]) + '</span></button>'
            ).join('') + '<input type="text" class="run-search" id="runSearch" placeholder="'
                + esc(T('run_search')) + '">';

            $('runFilters').querySelectorAll('.chip').forEach(c => c.addEventListener('click', () => {
                const k = c.dataset.act;
                if (st.shown.has(k)) st.shown.delete(k); else st.shown.add(k);
                c.classList.toggle('on');
                load(false);
            }));
            $('runSearch').addEventListener('input', e => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => { st.q = e.target.value.trim(); load(false); }, 250);
            });
            $('runPeople').innerHTML = '<div class="run-empty">' + esc(T('run_loading')) + '</div>';
            await load(false);
        } catch (e) {
            if (my !== seq) return;
            $('runPeople').innerHTML = '<div class="run-empty">' + esc(String(e.message || e)) + '</div>';
        }
    };
})();

/**
 * Starting an import - shared by the same two pages (Preview and Import now).
 *
 * TRAP: a LIVE import is not waited for in one request. On a few thousand people
 * it can outlast whatever sits in front of PHP (a reverse proxy, php-fpm), which
 * then answers with its own HTML error page - the page showed "Unexpected token
 * '<', "<!DOCTYPE "... is not valid JSON" while the import was still running.
 * So the server replies at once ({background: true}) and carries on, and this
 * follows the run's own record (directory_sync_runs) until it is finished.
 */
(function () {
    const T = (k, vars) => window.t('system.sso.' + k, vars);
    const sleep = ms => new Promise(r => setTimeout(r, ms));

    /** A response as JSON - or, when the server sent something else, an error that says what came back. */
    async function readJson(res) {
        const text = await res.text();
        try { return JSON.parse(text); } catch (e) {
            const title = (text.match(/<title[^>]*>([^<]*)<\/title>/i) || [])[1]
                || text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
            throw new Error(T('sync_not_json', { status: (res.status + ' ' + (res.statusText || '')).trim(), page: title || '-' }));
        }
    }
    window.directoryReadJson = readJson;

    /** The newest LIVE run of this source after id `afterId`, or null. */
    async function newestLiveRun(api, providerId, afterId) {
        const d = await readJson(await fetch(api + 'get_directory_sync_log.php?provider_id=' + encodeURIComponent(providerId)));
        return ((d && d.runs) || []).find(r => r.mode === 'live' && Number(r.id) > afterId) || null;
    }

    /**
     * Runs a Preview or an Import now and resolves to the finished run row (the
     * same shape run_directory_sync.php returns). onWait(text) is called with a
     * "still working (m:ss)" line while a live import runs.
     */
    window.runDirectorySync = async function (api, providerId, mode, onWait) {
        const send = extra => fetch(api + 'run_directory_sync.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ provider_id: providerId, mode: mode }, extra || {}))
        });
        if (mode !== 'live') {
            const d = await readJson(await send());
            if (!d.success) throw new Error(d.error || 'Failed');
            return d.run || {};
        }
        let lastId = 0;
        try {
            const d = await readJson(await fetch(api + 'get_directory_sync_log.php?provider_id=' + encodeURIComponent(providerId)));
            lastId = Math.max(0, ...((d && d.runs) || []).map(r => Number(r.id) || 0));
        } catch (e) { /* no history yet - any new run counts */ }

        let sendErr = null;
        try {
            const d = await readJson(await send({ background: 1 }));
            if (!d.success) throw Object.assign(new Error(d.error || 'Failed'), { final: true });
            if (d.run) return d.run;   // a server that finished in one go
        } catch (e) {
            if (e.final) throw e;
            sendErr = e;               // the connection gave up; the import may well be running - follow it
        }
        const started = Date.now();
        for (;;) {
            await sleep(3000);
            const waited = Math.round((Date.now() - started) / 1000);
            let r = null;
            try { r = await newestLiveRun(api, providerId, lastId); } catch (e) { /* try again */ }
            if (r && r.status !== 'running') return r;
            if (!r && waited > 90) throw sendErr || new Error(T('sync_no_start'));
            if (waited > 4 * 3600) throw new Error(T('sync_still_running'));
            if (onWait) onWait(T('sync_working_for', { time: Math.floor(waited / 60) + ':' + String(waited % 60).padStart(2, '0') }));
        }
    };
})();
