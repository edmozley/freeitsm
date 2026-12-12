/**
 * System -> API -> MCP sign-in (MCP-OAuth-Design): the settings, the apps, everyone's
 * connections. Reads and writes api/system/api_keys/mcp_signin.php.
 */
const McpSignin = (function () {
    const API = '../../api/system/api_keys/mcp_signin.php';
    const T = (k, p) => window.t('system.mcp_signin.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : String(v).slice(0, 16)) : T('never');
    const SCOPE_LABEL = { 'mcp': 'scope_mcp', 'mcp.ticket_text': 'scope_mcp_ticket_text', 'mcp.ticket_messages': 'scope_mcp_ticket_messages', 'mcp.people': 'scope_mcp_people' };
    let bound = false;

    async function post(body) {
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }

    async function load() {
        let d;
        try { d = await (await fetch(API, { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || 'Error', 'error'); return; }
        $('msNotReady').style.display = d.ready ? 'none' : '';
        $('msBody').style.display = d.ready ? '' : 'none';
        if (!d.ready) return;
        const s = d.settings;
        $('msHttps').style.display = d.https ? 'none' : '';
        $('msEnabled').checked = s.mcp_oauth_enabled === '1';
        $('msEnabled').disabled = !d.https && s.mcp_oauth_enabled !== '1';
        $('msMcpUrl').textContent = d.mcp_url;
        let allowed = []; try { allowed = JSON.parse(s.mcp_oauth_scopes); } catch (e) { allowed = ['mcp']; }
        $('msScopes').innerHTML = d.scopes.map(sc => '<label class="ms-check"><input type="checkbox" data-scope="' + esc(sc) + '"'
            + (allowed.includes(sc) || sc === 'mcp' ? ' checked' : '') + (sc === 'mcp' ? ' disabled' : '') + '> ' + esc(T(SCOPE_LABEL[sc] || sc)) + '</label>').join('');
        document.querySelectorAll('input[name="msPolicy"]').forEach(r => { r.checked = r.value === s.mcp_oauth_app_policy; });
        $('msTtl').value = Math.round((+s.mcp_oauth_access_ttl || 3600) / 60);
        $('msDays').value = s.mcp_oauth_refresh_days;
        $('msNotify').checked = s.mcp_oauth_notify === '1';
        $('msPrivate').checked = s.mcp_oauth_allow_private === '1';

        $('msApps').innerHTML = d.clients.length ? '<table class="ms-table"><thead><tr><th>' + esc(T('app_name')) + '</th><th>' + esc(T('app_returns')) + '</th><th></th></tr></thead><tbody>'
            + d.clients.map(c => '<tr><td><strong>' + esc(c.name) + '</strong><span class="ms-dim">' + esc(c.client_id) + '</span>'
                + '<span class="ms-dim">' + esc(T(c.source === 'cimd' ? 'app_source_cimd' : 'app_source_manual')) + (c.approved ? ' &middot; ' + esc(T('app_approved')) : '') + (c.blocked ? ' &middot; <strong class="ms-blocked">' + esc(T('app_blocked')) + '</strong>' : '')
                + (c.connections ? ' &middot; ' + esc(T('app_connections', { n: c.connections })) : '') + '</span></td>'
                + '<td>' + c.redirect_uris.map(u => '<span class="ms-dim">' + esc(u) + '</span>').join('') + '</td>'
                + '<td><div class="ms-row-actions"><button type="button" class="btn btn-secondary btn-sm" data-app="' + c.id + '" data-act="' + (c.approved ? 'unapprove' : 'approve') + '">'
                + esc(T(c.approved ? 'app_unapprove' : 'app_approve')) + '</button>'
                + '<button type="button" class="btn btn-secondary btn-sm" data-app="' + c.id + '" data-act="' + (c.blocked ? 'unblock' : 'block') + '" data-name="' + esc(c.name) + '">' + esc(T(c.blocked ? 'app_unblock' : 'app_block')) + '</button>'
                + '<button type="button" class="btn btn-secondary btn-sm" data-app="' + c.id + '" data-act="delete" data-name="' + esc(c.name) + '">' + esc(T('app_delete')) + '</button></div></td></tr>').join('')
            + '</tbody></table>' : '<p class="ms-dim">' + esc(T('no_apps')) + '</p>';

        $('msConns').innerHTML = d.connections.length ? '<table class="ms-table"><thead><tr><th>' + esc(T('conn_person')) + '</th><th>' + esc(T('conn_app')) + '</th><th>'
            + esc(T('conn_since')) + '</th><th>' + esc(T('conn_used')) + '</th><th>' + esc(T('conn_can')) + '</th><th></th></tr></thead><tbody>'
            + d.connections.map(c => '<tr><td>' + esc(c.analyst) + '</td><td>' + esc(c.app) + '</td><td>' + esc(when(c.connected)) + '</td><td>' + esc(when(c.last_used)) + '</td>'
                + '<td>' + c.scopes.map(sc => '<span class="ms-dim">' + esc(T(SCOPE_LABEL[sc] || sc)) + '</span>').join('') + '</td>'
                + '<td><div class="ms-row-actions"><button type="button" class="btn btn-secondary btn-sm" data-grant="' + esc(c.id) + '">' + esc(T('conn_end')) + '</button></div></td></tr>').join('')
            + '</tbody></table>' : '<p class="ms-dim">' + esc(T('conn_none')) + '</p>';

        if (!bound) bind();
    }

    function bind() {
        bound = true;
        $('msSave').addEventListener('click', async () => {
            const scopes = [...document.querySelectorAll('#msScopes input[data-scope]')].filter(i => i.checked).map(i => i.dataset.scope);
            const settings = {
                mcp_oauth_enabled: $('msEnabled').checked ? '1' : '0',
                mcp_oauth_scopes: scopes,
                mcp_oauth_app_policy: (document.querySelector('input[name="msPolicy"]:checked') || {}).value || 'any',
                mcp_oauth_access_ttl: String((+$('msTtl').value || 60) * 60),
                mcp_oauth_refresh_days: $('msDays').value,
                mcp_oauth_notify: $('msNotify').checked ? '1' : '0',
                mcp_oauth_allow_private: $('msPrivate').checked ? '1' : '0',
            };
            const d = await post({ action: 'save', settings });
            if (!d.success) { showToast(d.error, 'error'); return; }
            showToast(T('saved'), 'success');
            load();
        });
        $('msAppAdd').addEventListener('click', async () => {
            const d = await post({ action: 'add_app', name: $('msAppName').value, redirect_uris: $('msAppRedirects').value.split(/\r?\n/) });
            if (!d.success) { showToast(d.error, 'error'); return; }
            showToast(T('app_added', { id: d.client_id }), 'success');
            $('msAppName').value = ''; $('msAppRedirects').value = '';
            load();
        });
        $('tabSignin').addEventListener('click', async e => {
            const app = e.target.closest('[data-app]');
            if (app) {
                if (app.dataset.act === 'delete' && !confirm(T('app_delete_confirm', { name: app.dataset.name }))) return;
                if (app.dataset.act === 'block' && !confirm(T('app_block_confirm', { name: app.dataset.name }))) return;
                const d = await post({ action: app.dataset.act, id: +app.dataset.app });
                if (!d.success) { showToast(d.error, 'error'); return; }
                load();
                return;
            }
            const g = e.target.closest('[data-grant]');
            if (g) {
                if (!confirm(T('conn_end_confirm'))) return;
                const d = await post({ action: 'end', grant: g.dataset.grant });
                if (!d.success) { showToast(d.error, 'error'); return; }
                showToast(T('conn_ended'), 'success');
                load();
            }
        });
    }

    return { load };
})();
