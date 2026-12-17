/**
 * LMS - a policy's page for managers (lms/policy.php; Policies-Design, stage 1).
 *
 * Draws api/lms/policy.php?view=report: the counts, everyone the policy reaches and where they
 * stand for the version in force (overdue first), and the permanent record of every acceptance.
 * "Ask everyone again" makes the article's current version the one that counts, puts everyone
 * back to not started and gives every assignment a new deadline - asked for in days.
 *
 * @wiki Policies-Developer-Guide
 */
(function () {
    'use strict';

    const API = window.API_BASE + 'policy.php';
    let report = null;

    /** HTML-escapes text, quotes included. */
    const esc = (s) => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const T = (k, p) => window.t('lms.policy.' + k, p);

    /** A UTC 'YYYY-MM-DD HH:MM:SS' as the reader's local date and time. */
    function when(utc) {
        if (!utc) return '';
        const d = new Date(String(utc).replace(' ', 'T') + 'Z');
        return isNaN(d) ? String(utc) : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    }
    /** A deadline ('YYYY-MM-DD ...', the install's own day) as a date. */
    function day(s) {
        if (!s) return '';
        const d = new Date(String(s).slice(0, 10) + 'T12:00:00');
        return isNaN(d) ? String(s) : d.toLocaleDateString(undefined, { dateStyle: 'medium' });
    }

    /** Draws the whole page from the report. */
    function render() {
        const c = report.course;
        const meta = [];
        meta.push(T('meta_article', { title: c.article_title || '' }));
        if (c.article_version !== null) meta.push(T('meta_versions', { required: c.policy_version, current: c.article_version }));
        const metaEl = document.getElementById('policyMeta');
        metaEl.innerHTML = esc(meta.join(' · '))
            + (c.policy_article_id ? ` · <a href="${esc(window.KB_BASE + '?article=' + c.policy_article_id)}">${esc(T('open_article'))}</a>` : '');

        // The article is not readable: nobody can accept it until that is fixed in Knowledge.
        document.getElementById('policyWarn').innerHTML = (c.problem
            ? `<div class="policy-warn" role="alert">${esc(T('problem_' + c.problem))}</div>` : '')
            + (c.portal_blocked ? `<div class="policy-warn" role="alert">${esc(T('problem_portal'))}</div>` : '');
        document.getElementById('policyAgainBtn').hidden = !c.may_require_again || !!c.problem;

        const n = report.counts;
        document.getElementById('policyCounts').innerHTML = ['accepted', 'again', 'outstanding', 'overdue'].map(k =>
            `<div class="policy-count"><b>${n[k] || 0}</b><span>${esc(T('state_' + k))}</span></div>`).join('');

        const people = report.people;
        document.getElementById('policyPeople').innerHTML = people.length ? people.map(p => `<tr>
                <td>${esc(p.name || '#' + p.learner_id)}</td>
                <td>${esc(T('kind_' + p.learner_type))}</td>
                <td><span class="policy-state ${esc(p.state)}">${esc(T('state_' + p.state))}</span></td>
                <td>${p.accepted_version ? esc(p.accepted_version) : ''}</td>
                <td>${esc(when(p.accepted_datetime))}</td>
                <td>${esc(day(p.deadline))}</td>
            </tr>`).join('')
            : `<tr><td colspan="6" class="lms-empty">${esc(T('nobody'))}</td></tr>`;

        const hist = report.history;
        document.getElementById('policyHistory').innerHTML = hist.length ? hist.map(h => `<tr>
                <td>${esc(h.learner_name || '#' + h.learner_id)} <small style="color: var(--text-muted, #666);">${esc(T('kind_' + h.learner_type))}</small></td>
                <td>${esc(h.article_version)}</td>
                <td>${esc(when(h.accepted_datetime))}</td>
                <td>${esc(h.ip_address || '')}</td>
            </tr>`).join('')
            : `<tr><td colspan="4" class="lms-empty">${esc(T('no_record'))}</td></tr>`;
    }

    /** Loads the report and draws the page. */
    async function load() {
        try {
            const d = await (await fetch(API + '?course_id=' + encodeURIComponent(window.COURSE_ID) + '&view=report')).json();
            if (!d.success) throw new Error(d.error);
            report = d;
            render();
        } catch (e) {
            document.getElementById('policyPeople').innerHTML = `<tr><td colspan="6" class="lms-empty">${esc(e.message || T('failed'))}</td></tr>`;
        }
    }

    /**
     * Ask everyone to accept again: a small dialog for the deadline in days, then require_again.
     * Shared with Knowledge's new-version question through window.LMSPolicyAgain (below).
     */
    function askAgain() {
        LMSPolicyAgain.open(window.COURSE_ID, report.course.article_version, () => load());
    }

    document.addEventListener('DOMContentLoaded', load);
    window.LMSPolicy = { load, askAgain };
})();

/**
 * The "everyone must accept again" dialog - used by the policy's page and by Knowledge after a new
 * version of a policy article is saved. Asks for the deadline in days (14 unless changed), says
 * what will happen, and calls require_again. onDone(peopleReset) runs after it worked.
 */
window.LMSPolicyAgain = window.LMSPolicyAgain || {
    open(courseId, version, onDone, apiBase) {
        const api = (apiBase || window.API_BASE) + 'policy.php';
        const esc = (s) => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
        const T = (k, p) => window.t('lms.policy.' + k, p);
        const m = document.createElement('div');
        m.className = 'modal active';
        m.setAttribute('role', 'dialog');
        m.setAttribute('aria-modal', 'true');
        m.innerHTML = `<div class="modal-content" style="max-width: 480px;">
                <div class="modal-header">${esc(T('again_title'))}</div>
                <div class="modal-body" style="padding: 18px var(--space-6, 24px);">
                    <p>${esc(T('again_body', { version: version }))}</p>
                    <div class="form-group" style="margin-top: var(--space-3, 12px);">
                        <label for="policyAgainDays">${esc(T('again_days'))}</label>
                        <input type="number" id="policyAgainDays" min="1" max="365" value="14" style="max-width: 120px;">
                    </div>
                    <div class="policy-accept-error" id="policyAgainError" role="alert" hidden></div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" data-act="cancel">${esc(window.t('common.cancel'))}</button>
                    <button class="btn btn-primary" data-act="go">${esc(T('again_go'))}</button>
                </div>
            </div>`;
        document.body.appendChild(m);
        const close = () => m.remove();
        m.querySelector('[data-act="cancel"]').onclick = close;
        m.querySelector('[data-act="go"]').onclick = async () => {
            const btn = m.querySelector('[data-act="go"]'), err = m.querySelector('#policyAgainError');
            btn.disabled = true; err.hidden = true;
            try {
                const r = await fetch(api, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'require_again', course_id: courseId, days: parseInt(m.querySelector('#policyAgainDays').value, 10) || 14 }) });
                const d = await r.json();
                if (!d.success) throw new Error(d.error);
                close();
                if (window.showToast) window.showToast(T('again_done', { n: d.people_reset }), 'success');
                if (onDone) onDone(d.people_reset);
            } catch (e) {
                err.textContent = e.message; err.hidden = false; btn.disabled = false;
            }
        };
        m.querySelector('#policyAgainDays').focus();
    },
};
