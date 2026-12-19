/**
 * Purchase orders - Ask AI on a PO (7.0.0 stage 4, discussion #559).
 *
 * The same slide-in panel as the Projects and CMDB assistants (the .ai-chat-* styles in
 * inbox.css; this module's extras are .po-pa-* in purchase-orders.css), talking to
 * api/purchase-orders/assistant.php. The rules, the sense checks and what the model is
 * told are in includes/services/purchase_order_assistant.php.
 *
 *   PoAssistant.bind({poId})  purchase-orders.js, once the PO page is drawn
 *   PoAssistant.open()        the Ask AI button in the PO's action row
 *
 * Opening the panel loads the conversation and the SENSE CHECKS (worked out on the server,
 * not by the AI - shown at the top), then asks the server to 'open' it: a greeting that goes
 * through the checks for an empty conversation, a catch-up after a while, or nothing.
 * An answer that proposes changes gets a card: a box per change, Apply and Dismiss. Apply
 * runs them through the ordinary save AS THE PERSON; the page reloads to show the result.
 *
 * @wiki Purchase-Orders-Stage-4-Developer-Guide
 */
(function () {
    'use strict';
    const T = (k, p) => window.t('purchase-orders.assistant.' + k, p);
    const esc = (v) => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const toast = (m, type) => window.showToast ? window.showToast(m, type || 'success') : null;
    const $ = (id) => document.getElementById(id);
    const API = (window.PO_ROOT || '../') + 'api/purchase-orders/assistant.php';
    let ctx = null, state = null, busy = false, opened = false;

    /** The assistant's Markdown, kept to what the prompt allows: "## " headings, "- " bullets, **bold** and *italics*. Everything is escaped first. */
    function md(text) {
        const out = []; let list = false;
        String(text || '').split(/\r?\n/).forEach(line => {
            const bold = s => esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/(^|[^*])\*([^*\s][^*]*?)\*(?!\*)/g, '$1<em>$2</em>');
            const li = line.match(/^\s*[-*]\s+(.*)$/);
            if (li) { if (!list) { out.push('<ul>'); list = true; } out.push('<li>' + bold(li[1]) + '</li>'); return; }
            if (list) { out.push('</ul>'); list = false; }
            const h = line.match(/^#{1,4}\s+(.*)$/);
            if (h) out.push('<h4>' + bold(h[1]) + '</h4>');
            else if (line.trim() !== '') out.push('<p>' + bold(line) + '</p>');
        });
        if (list) out.push('</ul>');
        return out.join('');
    }

    /** GET the state, or POST an action for the bound PO; resolves to the JSON, throws on a refusal. */
    async function api(body) {
        const opts = { credentials: 'same-origin' };
        if (body) Object.assign(opts, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ po_id: ctx.poId }, body)) });
        const r = await fetch(API + (body ? '' : '?po_id=' + encodeURIComponent(ctx.poId)), opts);
        let d = null;
        try { d = await r.json(); } catch (e) { d = null; }
        if (!d || !d.success) throw new Error((d && d.error) || T('no_answer'));
        return d;
    }

    /** Shows a not-configured or unreachable note when the reply carries an AI error; true when it did. */
    function aiError(r) {
        if (!r || !r.ai_error) return false;
        note(r.ai_error === 'not_configured' ? T('not_configured') : T('unreachable', { detail: r.detail || '' }), true);
        return true;
    }
    /** Adds a plain or error note to the bottom of the conversation. */
    function note(text, bad) {
        const box = $('paMessages');
        const d = document.createElement('div');
        d.className = bad ? 'ai-chat-error' : 'po-pa-note';
        d.textContent = text;
        box.appendChild(d);
        box.scrollTop = box.scrollHeight;
    }

    /** The sense checks at the top of the panel - each with a link when it names another PO. */
    function drawChecks() {
        const el = $('paChecks');
        const list = (state && state.checks) || [];
        el.hidden = !state || !state.ready;
        el.innerHTML = '<div class="po-pa-checks-h">' + esc(T('checks')) + '</div>'
            + (list.length ? '<ul>' + list.map(c => '<li class="' + (c.level === 'warn' ? 'warn' : 'info') + '">' + esc(c.text)
                + (c.po_id ? ' <a href="view.php?id=' + encodeURIComponent(c.po_id) + '">' + esc(T('open')) + '</a>' : '') + '</li>').join('') + '</ul>'
                : '<div class="po-pa-ok">' + esc(T('checks_none')) + '</div>');
    }

    /** The card under an answer that proposes changes - a box per pending change, the state of the rest, Apply / Dismiss for people who may change the PO. */
    function proposalCard(msg) {
        const props = msg.proposals || [];
        const pending = props.some(p => p.status === 'pending');
        return '<div class="po-pa-card" data-pa-msg="' + msg.id + '"><div class="po-pa-card-h">' + esc(T('card_title', { count: props.length })) + '</div>'
            + '<ul>' + props.map((p, i) => '<li class="pa-' + esc(p.status) + '"><label>'
                + (p.status === 'pending' ? '<input type="checkbox" data-pa-item="' + i + '" checked>' : '<span class="po-pa-state">' + esc(T('st_' + p.status)) + '</span>')
                + '<span>' + esc(p.summary) + (p.error ? '<small class="po-pa-err">' + esc(p.error) + '</small>' : '') + '</span></label></li>').join('') + '</ul>'
            + (pending && state.can_change ? '<div class="po-pa-card-a"><button type="button" class="btn btn-secondary" data-pa-dismiss>' + esc(T('dismiss')) + '</button>'
                + '<button type="button" class="btn btn-primary" data-pa-apply>' + esc(T('apply')) + '</button></div>' : '')
            + '</div>';
    }

    /** Redraws the panel: not-ready and not-set-up states, the checks, messages by day, proposal cards, the thinking dots, the chips. */
    function draw() {
        const box = $('paMessages');
        if (!state) { box.innerHTML = ''; return; }
        drawChecks();
        if (!state.ready) { box.innerHTML = '<div class="ai-chat-welcome"><p>' + esc(T('not_ready')) + '</p></div>'; return; }
        if (!state.ai_ready) {
            box.innerHTML = '<div class="ai-chat-welcome"><p>' + esc(T('not_configured')) + '</p>'
                + (state.can_set_up ? '<p><a href="settings/?tab=ai">' + esc(T('set_up')) + '</a></p>' : '') + '</div>';
            $('paInput').disabled = true;
            return;
        }
        $('paInput').disabled = false;
        const msgs = state.messages || [];
        let html = msgs.length ? '' : '<div class="ai-chat-welcome"><p>' + esc(T('welcome')) + '</p></div>';
        let day = '';
        msgs.forEach(m => {
            const d = String(m.created_at || '').slice(0, 10);
            if (d && d !== day) { day = d; html += '<div class="po-pa-day">' + esc(window.fmtDate ? window.fmtDate(d) : d) + '</div>'; }
            html += '<div class="ai-chat-message ' + (m.role === 'user' ? 'user' : 'assistant') + '">'
                + '<div class="ai-chat-bubble">' + (m.role === 'user' ? esc(m.content) : '<div class="po-pa-md">' + md(m.content) + '</div>') + '</div>'
                + (m.role === 'user' && state.shared && m.analyst_name ? '<div class="ai-chat-meta">' + esc(m.analyst_name) + '</div>' : '')
                + (m.looked_at && m.looked_at.length ? '<div class="ai-chat-meta">' + esc(T('looked_at', { what: m.looked_at.map(x => T('tool_' + x)).join(', ') })) + '</div>' : '')
                + '</div>';
            if (m.proposals && m.proposals.length) html += proposalCard(m);
        });
        if (busy) html += '<div class="ai-chat-thinking"><span></span><span></span><span></span> ' + esc(T('thinking')) + '</div>';
        box.innerHTML = html;
        $('paChips').innerHTML = busy ? '' : ['chip_attention', 'chip_supplier', 'chip_budget', 'chip_next']
            .map(k => '<button type="button" class="po-pa-chip" data-pa-chip="' + k + '">' + esc(T(k)) + '</button>').join('');
        $('paMemory').hidden = !state.remembers;
        $('paShared').hidden = !state.shared;
        box.scrollTop = box.scrollHeight;
    }

    /** Loads the conversation and the checks, and redraws. */
    async function load() {
        try { state = await api(null); } catch (e) { state = null; toast(e.message, 'error'); }
        draw();
    }

    /** Asks the server to open the conversation: a greeting with the checks, a catch-up, or nothing. */
    async function openTurn() {
        if (!state || !state.ready || !state.ai_ready) return;
        busy = true; draw();
        try {
            const r = await api({ action: 'open' });
            if (!aiError(r)) { state.messages = r.messages; state.checks = r.checks; }
        } catch (e) { note(e.message, true); }
        busy = false; draw();
    }

    /** Sends the typed (or chip) question, showing it at once, then the server's answer. */
    async function send(text) {
        text = String(text || '').trim();
        if (!text || busy || !state) return;
        $('paInput').value = '';
        state.messages = (state.messages || []).concat([{ id: 0, role: 'user', content: text, created_at: new Date().toISOString().slice(0, 19).replace('T', ' ') }]);
        busy = true; draw();
        try {
            const r = await api({ action: 'send', text: text });
            if (!aiError(r)) { state.messages = r.messages; state.checks = r.checks; }
        } catch (e) { note(e.message, true); }
        busy = false; draw();
        $('paInput').focus();
    }

    /** Applies the ticked changes on a card (or dismisses them all); reloads the page when any applied, so the PO shows them. */
    async function act(card, dismiss) {
        const id = Number(card.dataset.paMsg);
        const items = [...card.querySelectorAll('[data-pa-item]:checked')].map(c => Number(c.dataset.paItem));
        const all = [...card.querySelectorAll('[data-pa-item]')].map(c => Number(c.dataset.paItem));
        if (!items.length && !dismiss) { toast(T('tick_one'), 'error'); return; }
        card.querySelectorAll('button').forEach(b => { b.disabled = true; });
        try {
            const r = await api({ action: dismiss ? 'dismiss' : 'apply', message_id: id, items: dismiss ? all : items });
            const m = state.messages.find(x => x.id === id);
            if (m) m.proposals = r.proposals;
            state.checks = r.checks;
            if (!dismiss) {
                const ok = r.proposals.filter((p, i) => items.includes(i) && p.status === 'applied').length;
                const bad = r.proposals.filter((p, i) => items.includes(i) && p.status === 'failed').length;
                toast(bad ? T('applied_some', { ok: ok, bad: bad }) : T('applied', { count: ok }), bad ? 'error' : undefined);
                if (ok) { setTimeout(() => { location.href = 'view.php?id=' + encodeURIComponent(ctx.poId) + '&ask=1'; }, 900); }
            }
        } catch (e) { toast(e.message, 'error'); }
        draw();
    }

    /** Asks, then clears the conversation and its memory and opens a fresh one. */
    async function clear() {
        const ok = window.showConfirm
            ? await window.showConfirm({ title: T('clear_title'), message: T(state && state.shared ? 'clear_body_shared' : 'clear_body'), okLabel: T('clear'), okClass: 'danger' })
            : window.confirm(T('clear_body'));
        if (!ok) return;
        try { await api({ action: 'clear' }); state.messages = []; state.remembers = false; draw(); openTurn(); } catch (e) { toast(e.message, 'error'); }
    }

    /** Opens the panel, loading and opening the conversation the first time. */
    async function open() {
        if (!ctx) return;
        $('paOverlay').classList.add('active');
        $('paPanel').classList.add('active');
        if (!opened) { opened = true; await load(); await openTurn(); }
        else draw();
        setTimeout(() => $('paInput').focus(), 50);
    }
    /** Closes the panel. */
    function close() {
        $('paOverlay').classList.remove('active');
        $('paPanel').classList.remove('active');
    }

    /** Wires close, send, Enter, Restart, the chips, Apply and Dismiss, and Escape to close. */
    function wire() {
        $('paClose').addEventListener('click', close);
        $('paOverlay').addEventListener('click', close);
        $('paSend').addEventListener('click', () => send($('paInput').value));
        $('paInput').addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send($('paInput').value); } });
        $('paClear').addEventListener('click', clear);
        $('paPanel').addEventListener('click', e => {
            const c = e.target.closest('[data-pa-chip]');
            if (c) { send(T(c.dataset.paChip + '_ask')); return; }
            const a = e.target.closest('[data-pa-apply]');
            if (a) { act(a.closest('[data-pa-msg]'), false); return; }
            const d = e.target.closest('[data-pa-dismiss]');
            if (d) act(d.closest('[data-pa-msg]'), true);
        });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('paPanel').classList.contains('active')) close(); });
    }

    document.addEventListener('DOMContentLoaded', () => { if ($('paPanel')) wire(); });

    window.PoAssistant = {
        open: open,
        /** purchase-orders.js, once the PO is drawn. ?ask=1 opens the panel straight away (after Apply reloads the page). */
        bind(c) { const first = !ctx; ctx = c; if (first && /[?&]ask=1\b/.test(location.search)) open(); },
    };
})();
