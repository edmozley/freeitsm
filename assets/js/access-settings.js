/**
 * Access -> Settings -> Reviews (Access-Module-Design, stage 2).
 *
 * Reads api/access/settings.php, fills the form, and saves it back. Two parts are more than a
 * field: the reviewer RULES, an ordered list moved with up/down (never typed - no typed
 * config), and the FALLBACK reviewer, one person per company, chosen with a search box.
 * The line at the top is the scheduled job's own dry run: what would happen right now.
 */
const AccessSettings = (function () {
    const ROOT = window.ACCESS_ROOT || '../../';
    const API = ROOT + 'api/access/settings.php';
    const PEOPLE = ROOT + 'api/forms/access_services.php?action=people';
    const T = (k, p) => window.t('access.settings.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    let rules = [];
    let fallback = {};   // company id -> {id, name}

    async function load() {
        let d;
        try { d = await (await fetch(API, { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || T('load_failed'), 'error'); return; }
        $('arsUnavailable').hidden = d.ready;
        $('arsBody').hidden = !d.ready;
        if (!d.ready) return;
        const s = d.settings;
        $('arsEnabled').checked = s.access_reviews_enabled === '1';
        document.querySelectorAll('input[name="arsMode"]').forEach(r => { r.checked = r.value === s.access_review_schedule_mode; });
        $('arsAllMonths').value = s.access_review_all_months;
        $('arsDays').value = s.access_review_days;
        $('arsKeepAll').checked = s.access_review_keep_all === '1';
        $('arsReasonKeep').checked = s.access_review_reason_keep === '1';
        $('arsRemoval').value = s.access_review_removal;
        $('arsAnalysts').checked = s.access_review_analysts_decide === '1';
        $('arsRemind').value = s.access_review_remind_before;
        $('arsChase').value = s.access_review_chase_every;
        $('arsManager').checked = s.access_review_manager === '1';
        $('arsManagerDays').value = s.access_review_manager_days;
        $('arsNewSens').value = s.access_new_sensitivity;
        $('arsHighReason').checked = s.access_high_reason_keep === '1';
        $('arsHighNoKeepAll').checked = s.access_high_no_keep_all === '1';
        $('arsExpiryRemind').value = s.access_expiry_remind_days;
        $('arsExpiryPerson').checked = s.access_expiry_tell_person === '1';
        rules = d.rules.slice();
        renderRules();
        fallback = {};
        d.companies.forEach(c => { if (c.fallback) fallback[c.id] = c.fallback; });
        renderFallback(d.companies, d.multi);
        const p = d.preview || {};
        $('arsPreview').textContent = s.access_reviews_enabled === '1'
            ? T('preview', { services: p.started || 0, emails: p.sent || 0 })
            : T('preview_off', { emails: p.sent || 0 });
    }

    // ── The reviewer rules: an ordered list ──────────────────────────────
    function renderRules() {
        $('arsRules').innerHTML = rules.map((r, i) => '<li><span>' + esc(T('rule_' + r)) + '</span>'
            + '<span class="acc-rule-btns">'
            + '<button type="button" class="btn btn-secondary btn-sm" ' + (i === 0 ? 'disabled' : '') + ' data-move="' + i + ':-1" aria-label="' + esc(T('up')) + '">&uarr;</button>'
            + '<button type="button" class="btn btn-secondary btn-sm" ' + (i === rules.length - 1 ? 'disabled' : '') + ' data-move="' + i + ':1" aria-label="' + esc(T('down')) + '">&darr;</button>'
            + '</span></li>').join('');
        $('arsRules').querySelectorAll('button[data-move]').forEach(b => b.addEventListener('click', () => {
            const [i, dir] = b.dataset.move.split(':').map(Number);
            const j = i + dir;
            [rules[i], rules[j]] = [rules[j], rules[i]];
            renderRules();
        }));
    }

    // ── The fallback reviewer, per company ───────────────────────────────
    function renderFallback(companies, multi) {
        const host = $('arsFallback');
        host.innerHTML = '';
        // One company: one picker, no company name. Several: one per company.
        (multi ? companies : companies.slice(0, 1)).forEach(c => {
            const row = document.createElement('div');
            row.className = 'acc-fallback-row';
            row.innerHTML = (multi ? '<span class="acc-fallback-co">' + esc(c.name) + '</span>' : '')
                + '<div class="asv-pick"><input type="text" autocomplete="off" placeholder="' + esc(T('fallback_ph')) + '"><div class="asv-pick-results" hidden></div></div>'
                + '<span class="acc-fallback-who"></span>';
            host.appendChild(row);
            const input = row.querySelector('input'), results = row.querySelector('.asv-pick-results'), who = row.querySelector('.acc-fallback-who');
            const show = () => {
                const f = fallback[c.id];
                who.innerHTML = f ? esc(f.name) + ' <button type="button" class="btn btn-secondary btn-sm">' + esc(T('clear')) + '</button>' : '<span class="asv-small">' + esc(T('fallback_none')) + '</span>';
                const clr = who.querySelector('button');
                if (clr) clr.addEventListener('click', () => { delete fallback[c.id]; show(); });
            };
            show();
            let timer = 0;
            input.addEventListener('input', () => {
                clearTimeout(timer);
                const q = input.value.trim();
                if (q.length < 2) { results.hidden = true; return; }
                timer = setTimeout(async () => {
                    let d;
                    try { d = await (await fetch(PEOPLE + '&company_id=' + c.id + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
                    const people = (d.success && d.people) || [];
                    results.innerHTML = people.map(p => '<button type="button" data-id="' + p.id + '" data-name="' + esc(p.name || p.display_name) + '">' + esc(p.name || p.display_name) + ' <small>' + esc(p.email || '') + '</small></button>').join('')
                        || '<div class="asv-small">' + esc(T('nobody_found')) + '</div>';
                    results.hidden = false;
                    results.querySelectorAll('button').forEach(b => b.addEventListener('click', () => {
                        fallback[c.id] = { id: +b.dataset.id, name: b.dataset.name };
                        input.value = ''; results.hidden = true; show();
                    }));
                }, 250);
            });
        });
    }

    async function save() {
        const mode = (document.querySelector('input[name="arsMode"]:checked') || {}).value || 'service';
        const fb = {};
        Object.keys(fallback).forEach(cid => { fb[cid] = fallback[cid].id; });
        const settings = {
            access_reviews_enabled: $('arsEnabled').checked ? '1' : '0',
            access_review_schedule_mode: mode,
            access_review_all_months: $('arsAllMonths').value,
            access_review_days: $('arsDays').value,
            access_review_keep_all: $('arsKeepAll').checked ? '1' : '0',
            access_review_reason_keep: $('arsReasonKeep').checked ? '1' : '0',
            access_review_removal: $('arsRemoval').value,
            access_review_analysts_decide: $('arsAnalysts').checked ? '1' : '0',
            access_review_remind_before: $('arsRemind').value,
            access_review_chase_every: $('arsChase').value,
            access_review_manager: $('arsManager').checked ? '1' : '0',
            access_review_manager_days: $('arsManagerDays').value,
            access_review_fallback: fb,
            access_review_rules: rules,
            access_new_sensitivity: $('arsNewSens').value,
            access_high_reason_keep: $('arsHighReason').checked ? '1' : '0',
            access_high_no_keep_all: $('arsHighNoKeepAll').checked ? '1' : '0',
            access_expiry_remind_days: $('arsExpiryRemind').value,
            access_expiry_tell_person: $('arsExpiryPerson').checked ? '1' : '0',
        };
        const btns = document.querySelectorAll('[data-ars-save]');
        btns.forEach(b => { b.disabled = true; });
        try {
            const d = await (await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'save', settings }) })).json();
            if (!d.success) { showToast(d.error || T('save_failed'), 'error'); return; }
            showToast(T('saved'), 'success');
            load();
            loadHistory();
        } catch (e) {
            showToast(T('save_failed'), 'error');
        } finally {
            btns.forEach(b => { b.disabled = false; });
        }
    }

    // ── History: the audit trail of these settings, newest first ─────────────────
    const LABEL = {
        access_reviews_enabled: 'enabled', access_review_schedule_mode: 'schedule', access_review_all_months: 'history_all_months',
        access_review_days: 'days', access_review_keep_all: 'keep_all', access_review_reason_keep: 'reason_keep',
        access_review_removal: 'removal', access_review_analysts_decide: 'analysts_decide', access_review_remind_before: 'remind_before',
        access_review_chase_every: 'chase_every', access_review_manager: 'manager', access_review_manager_days: 'history_manager_days',
        access_review_fallback: 'fallback', access_review_rules: 'rules',
        access_new_sensitivity: 'new_sensitivity', access_high_reason_keep: 'high_reason_keep', access_high_no_keep_all: 'high_no_keep_all',
        access_expiry_remind_days: 'expiry_remind', access_expiry_tell_person: 'expiry_person',
    };
    const TOGGLES = ['access_reviews_enabled', 'access_review_keep_all', 'access_review_reason_keep', 'access_review_analysts_decide', 'access_review_manager',
                     'access_high_reason_keep', 'access_high_no_keep_all', 'access_expiry_tell_person'];
    function historyValue(key, v) {
        if (v === null || v === undefined || v === '') return '<span class="asv-small">' + esc(T('history_empty')) + '</span>';
        if (TOGGLES.includes(key)) return esc(T(v === '1' ? 'history_on' : 'history_off'));
        if (key === 'access_review_schedule_mode') return esc(T(v === 'all' ? 'history_schedule_all' : 'schedule_service'));
        if (key === 'access_review_removal') return esc(T('removal_' + v));
        if (key === 'access_new_sensitivity') return esc(window.t('access.service.sensitivity_' + v));
        if (key === 'access_review_rules') {
            let r = []; try { r = JSON.parse(v); } catch (e) { /* shown as stored */ }
            return Array.isArray(r) ? r.map((x, i) => (i + 1) + '. ' + esc(T('rule_' + x))).join('<br>') : esc(v);
        }
        return esc(v);
    }
    async function loadHistory() {
        const host = $('arsHistory');
        if (!host) return;
        let d;
        try { d = await (await fetch(API + '?view=history', { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
        if (!d.success || !d.ready) { host.innerHTML = ''; return; }
        if (!d.history.length) { host.innerHTML = '<p class="asv-small">' + esc(T('history_none')) + '</p>'; return; }
        const when = v => window.fmtDateTime ? window.fmtDateTime(v) : String(v).slice(0, 16);
        host.innerHTML = '<table class="asv-table"><thead><tr><th>' + esc(T('history_when')) + '</th><th>' + esc(T('history_by')) + '</th><th>'
            + esc(T('history_what')) + '</th><th>' + esc(T('history_from')) + '</th><th>' + esc(T('history_to')) + '</th></tr></thead><tbody>'
            + d.history.map(h => '<tr><td>' + esc(when(h.when)) + '</td><td>' + esc(h.by || T('history_by_nobody')) + '</td><td>'
                + esc(LABEL[h.field] ? T(LABEL[h.field]) : h.field) + '</td><td>' + historyValue(h.field, h.old) + '</td><td>' + historyValue(h.field, h.new) + '</td></tr>').join('')
            + '</tbody></table>';
    }

    /** The tab bar (renderSettingsTabBar() calls switchTab), within this page's settings only. */
    window.switchTab = function (tab) {
        document.querySelectorAll('#arsBody .tab').forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
        document.querySelectorAll('#arsBody .tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };

    function init() {
        if (!$('arsBody')) return;
        document.querySelectorAll('[data-ars-save]').forEach(b => b.addEventListener('click', save));
        load();
        loadHistory();
    }
    return { init, load };
})();
document.addEventListener('DOMContentLoaded', AccessSettings.init);
