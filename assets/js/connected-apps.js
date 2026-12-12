/**
 * Preferences -> Connected apps (MCP-OAuth-Design): the AI apps this analyst has connected to
 * FreeITSM by signing in, and End for each. api/system/my_connected_apps.php.
 */
(function () {
    const API = '../../api/system/my_connected_apps.php';
    const T = (k, p) => window.t('system.mcp_signin.' + k, p);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : String(v).slice(0, 16)) : T('never');
    const SCOPE = { 'mcp': 'scope_mcp', 'mcp.ticket_text': 'scope_mcp_ticket_text', 'mcp.ticket_messages': 'scope_mcp_ticket_messages', 'mcp.people': 'scope_mcp_people' };
    const host = document.getElementById('connectedApps');
    if (!host) return;

    async function load() {
        let d;
        try { d = await (await fetch(API, { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
        if (!d.success) { host.innerHTML = ''; return; }
        const list = d.connections || [];
        host.innerHTML = list.length ? '<table class="ca-table"><thead><tr><th>' + esc(T('conn_app')) + '</th><th>' + esc(T('conn_since')) + '</th><th>'
            + esc(T('conn_used')) + '</th><th>' + esc(T('conn_can')) + '</th><th></th></tr></thead><tbody>'
            + list.map(c => '<tr><td><strong>' + esc(c.app) + '</strong></td><td>' + esc(when(c.connected)) + '</td><td>' + esc(when(c.last_used)) + '</td><td>'
                + c.scopes.map(s => '<div>' + esc(T(SCOPE[s] || s)) + '</div>').join('') + '</td>'
                + '<td><button type="button" class="btn btn-secondary btn-sm" data-grant="' + esc(c.id) + '">' + esc(T('conn_end')) + '</button></td></tr>').join('')
            + '</tbody></table>' : '<p>' + esc(T('pref_none')) + '</p>';
    }
    host.addEventListener('click', async e => {
        const b = e.target.closest('[data-grant]');
        if (!b || !confirm(T('conn_end_confirm'))) return;
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'end', grant: b.dataset.grant }) });
        const d = await r.json();
        if (!d.success) { showToast(d.error || 'Error', 'error'); return; }
        showToast(T('conn_ended'), 'success');
        load();
    });
    load();
})();
