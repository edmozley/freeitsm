/**
 * Projects - nested projects (6.4.0): the breadcrumb in the banner and the Sub-projects tab.
 * Rules: includes/projects/hierarchy.php; data: get.php's `nest`.
 *
 * Everything shown comes from the server already filtered: the breadcrumb names only the
 * projects above that this person may open, and the roll-up adds up only the sub-projects
 * they may open - `hidden` says how many were left out, so a total never claims to be
 * complete when it is not. Budget is in this project's currency; others are counted, not added.
 *
 * @wiki Nested-Projects-Developer-Guide
 */
(function () {
    'use strict';
    const P = window.Prj;
    /** Translates a key under projects.nest.*. */
    const T = (k, p) => P.T('nest.' + k, p);
    const esc = P.esc;

    /** An amount in the project's currency, or "-" (the same rule as the Budget tab). */
    function money(v, cur) {
        if (v === null || v === undefined) return '-';
        if (window.Money) return window.Money.format(v, cur);
        try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur }).format(v); }
        catch (e) { return cur + ' ' + Number(v).toFixed(2); }
    }
    /** "1 Jan 2027 to 31 Dec 2027", one side, or "-". */
    function span(a, b) {
        if (a && b) return T('dates', { start: P.fmtDate(a), end: P.fmtDate(b) });
        if (a || b) return P.fmtDate(a || b);
        return '-';
    }
    const link = (id, text) => '<a href="view.php?id=' + Number(id) + '">' + esc(text) + '</a>';

    /** The breadcrumb above the project's name: the projects it sits inside, top first. */
    function renderCrumb(nest) {
        const el = document.getElementById('pvCrumb');
        if (!el) return;
        const a = (nest && nest.ancestors) || [];
        el.hidden = !a.length;
        el.innerHTML = a.length
            ? '<span class="prj-crumb-label">' + esc(T('crumb_label')) + '</span> '
              + a.map(x => link(x.id, x.code + ' ' + x.name)).join(' <span class="prj-crumb-sep" aria-hidden="true">&rsaquo;</span> ')
            : '';
    }

    /** One row of the roll-up table. */
    function rollRow(label, o, cur, strong) {
        const cls = strong ? ' class="prj-nest-total"' : '';
        return '<tr' + cls + '><th scope="row">' + esc(label) + '</th>'
            + '<td class="num">' + o.progress + '%</td>'
            + '<td class="num">' + esc(T('tasks_of', { done: o.done, total: o.tasks })) + '</td>'
            + '<td>' + esc(span(o.start, o.end)) + '</td>'
            + '<td class="num">' + esc(money(o.planned, cur)) + '</td>'
            + '<td class="num">' + esc(money(o.actual, cur)) + '</td></tr>';
    }

    /** The Sub-projects tab: the roll-up, then the projects directly beneath. */
    function renderPanel(ctx) {
        const nest = ctx.data.nest || {};
        const panel = document.getElementById('pvSubprojects');
        const tabBtn = document.querySelector('#prjTabs [data-tab="subprojects"]');
        const kids = nest.children || [];
        const has = kids.length > 0 || (nest.hidden || 0) > 0;
        if (tabBtn) tabBtn.hidden = !has;
        if (!panel) return;
        if (!has) { panel.innerHTML = ''; return; }
        const canAdd = !!(ctx.data.permissions && ctx.data.permissions.can_change) && nest.can_nest;
        const r = nest.rollup;
        let html = '<div class="prj-panel"><div class="prj-panel-head"><h3>' + esc(T('rollup_title')) + '</h3>'
            + (canAdd ? '<button type="button" class="btn btn-primary prj-btn" id="pnAddSub">' + esc(T('add')) + '</button>' : '') + '</div>'
            + '<p class="prj-muted">' + esc(T('intro')) + '</p>';
        if (r) {
            const cur = r.currency;
            html += '<div class="prj-table-wrap"><table class="prj-budget-table prj-nest-table"><thead><tr><th></th>'
                + '<th class="num">' + esc(T('col_progress')) + '</th><th class="num">' + esc(T('col_tasks')) + '</th>'
                + '<th>' + esc(T('col_dates')) + '</th><th class="num">' + esc(T('col_planned')) + '</th><th class="num">' + esc(T('col_actual')) + '</th></tr></thead><tbody>'
                + rollRow(T('row_own'), r.own, cur, false)
                + rollRow(T('row_beneath'), r.beneath, cur, false)
                + rollRow(T('row_total'), r.total, cur, true)
                + '</tbody></table></div>';
            if (r.over_budget) html += '<p class="prj-nest-warn">' + esc(T('over_budget', { beneath: money(r.beneath.planned, cur), own: money(r.own.planned, cur) })) + '</p>';
            if (r.total.other_currency) html += '<p class="prj-muted">' + esc(T('other_currency', { count: r.total.other_currency })) + '</p>';
        }
        if (nest.hidden) html += '<p class="prj-muted">' + esc(T('hidden_note', { count: nest.hidden })) + '</p>';
        if (!nest.can_nest) html += '<p class="prj-muted">' + esc(T('full', { max: nest.max_depth })) + '</p>';
        html += '</div>';

        if (kids.length) {
            const cur = r ? r.currency : '';
            html += '<div class="prj-panel" style="margin-top:var(--space-4, 16px)"><h3>' + esc(T('list_title')) + '</h3><div class="prj-table-wrap"><table class="prj-budget-table"><thead><tr>'
                + '<th>' + esc(T('col_project')) + '</th><th>' + esc(T('col_status')) + '</th><th class="num">' + esc(T('col_progress')) + '</th>'
                + '<th>' + esc(T('col_dates')) + '</th><th class="num">' + esc(T('col_planned')) + '</th><th class="num">' + esc(T('col_actual')) + '</th></tr></thead><tbody>'
                + kids.map(k => '<tr><td>' + link(k.id, k.code + ' ' + k.name)
                    + (k.sub_count ? '<div class="prj-muted">' + esc(T('sub_count', { count: k.sub_count })) + '</div>' : '') + '</td>'
                    + '<td>' + P.statusPill(k.status) + '</td><td class="num">' + k.progress + '%</td>'
                    + '<td>' + esc(span(k.start_date, k.target_end_date)) + '</td>'
                    + '<td class="num">' + esc(money(k.planned, cur)) + '</td><td class="num">' + esc(money(k.actual, cur)) + '</td></tr>').join('')
                + '</tbody></table></div></div>';
        }
        panel.innerHTML = html;
        const add = document.getElementById('pnAddSub');
        if (add) add.addEventListener('click', () => {
            P.openProjectForm(null, id => { window.location.href = window.PRJ_BASE + 'projects/view.php?id=' + id + '&new=1'; }, { parentId: ctx.projectId });
        });
    }

    window.PrjNest = {
        /** Draws the breadcrumb and the Sub-projects tab from get.php's `nest`. */
        render(ctx) { renderCrumb(ctx.data.nest); renderPanel(ctx); },
    };
})();
