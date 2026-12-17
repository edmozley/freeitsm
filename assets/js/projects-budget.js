/**
 * Projects - the Budget tab (3.2.0). Rules: includes/projects/budget.php.
 *
 * Planned against actual in the PROJECT's currency, with labour worked out from
 * the time logged on its tasks. Amounts in another currency (a contract) are
 * shown and never added; changing the project's currency is a relabel, and the
 * page says so before anyone confirms. Rates have dates, so a new rate never
 * re-prices the past - the panel shows the project's own rate history.
 *
 * @wiki Projects-Internals-6-Governance
 */
(function () {
    'use strict';
    const P = window.Prj;
    /** Translates a key under projects.budget.*. */
    const T = (k, p) => P.T('budget.' + k, p);
    const esc = P.esc;
    let ctx = null;
    let wired = false;
    // 6.4.0: which view the By-account panel shows - our accounts or the second catalogue. Kept
    // for the browser, so the person who reports by the catalogue does not have to switch every time.
    let accView = (() => { try { return localStorage.getItem('prjAccView') === 'catalogue' ? 'catalogue' : 'accounts'; } catch (e) { return 'accounts'; } })();

    /** An amount formatted in the given currency in the viewer's format (System -> Currencies, GH #189), or "-" when empty. */
    function money(v, cur) {
        if (v === null || v === undefined || v === '') return '-';
        if (window.Money) return window.Money.format(v, cur);
        try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur }).format(v); }
        catch (e) { return cur + ' ' + Number(v).toFixed(2); }
    }
    /** Minutes shown as hours to one decimal place, such as "2.5 h". */
    function hours(min) {
        const h = (min || 0) / 60;
        return (Math.round(h * 10) / 10).toLocaleString() + ' h';
    }
    /** "2.0.3.0.4 Software Licences" - with "(inactive)" for one since switched off (#282). */
    const accLabel = a => a.code + ' ' + a.name + (a.is_active === false ? ' (' + T('inactive') + ')' : '');
    /** True when this project's company has accounts to choose from, or the budget already names some (#282). */
    const hasAccounts = b => b.accounts !== null && b.accounts !== undefined
        && (b.accounts.length > 0 || b.lines.some(l => (l.accounts || []).length) || !!(b.default_accounts && (b.default_accounts.labour || b.default_accounts.other)));
    /** True when the viewer may change this project. */
    const canChange = () => !!(ctx.data.permissions && ctx.data.permissions.can_change);
    /** Posts a budget action to tools.php for the current project. */
    const call = body => P.api('tools.php', Object.assign({ project_id: ctx.projectId }, body));

    /** Draws the Budget tab - the planned / actual / forecast / remaining / used tiles, the chart boxes, the currency line, the budget lines table and the labour panel with its rates. */
    function render() {
        const box = document.getElementById('pvBudget');
        const b = ctx.data.budget;
        if (!box) return;
        if (!b) { box.innerHTML = '<div class="prj-plan-empty">' + esc(T('not_ready')) + '</div>'; return; }
        const cur = b.currency;
        const used = b.planned > 0 ? Math.round(b.actual * 100 / b.planned) : null;
        const cls = used === null ? '' : used > 100 ? 'bad' : used >= 90 ? 'warn' : '';
        const tiles = [
            { n: money(b.planned, cur), l: T('planned') },
            { n: money(b.actual, cur), l: T('actual') },
            // 3.3.0: what it is now expected to cost in the end.
            { n: money(b.forecast, cur), l: T('forecast'), cls: b.planned > 0 && b.forecast > b.planned ? 'bad' : '',
              sub: b.planned > 0 && b.forecast !== b.planned ? T(b.forecast > b.planned ? 'forecast_over' : 'forecast_under', { amount: money(Math.abs(b.forecast - b.planned), cur) }) : '' },
            { n: money(b.remaining, cur), l: T('remaining'), cls: b.remaining < 0 ? 'bad' : '' },
            { n: used === null ? '-' : used + '%', l: T('used'), cls: cls },
        ];
        let html = '<p class="prj-muted" style="margin-top:0">' + esc(T('intro')) + '</p>';
        html += '<div class="prj-ov-tiles prj-budget-tiles">' + tiles.map(t => '<div class="prj-tile ' + (t.cls || '') + '"><span class="prj-tile-num">' + esc(t.n) + '</span><span class="prj-tile-label">' + esc(t.l) + '</span>' + (t.sub ? '<span class="prj-tile-sub">' + esc(t.sub) + '</span>' : '') + '</div>').join('') + '</div>';
        if (b.cost_basis === 'forecast') html += '<p class="prj-muted sm" style="margin:-6px 0 10px">' + esc(T('basis_forecast')) + '</p>';
        if (used !== null) html += '<div class="prj-budget-bar ' + cls + '"><span style="width:' + Math.min(100, used) + '%"></span></div>';
        // Where the money goes (3.3.0): planned against actual, by category - drawn below once on the page.
        // Earned value (3.3.0) - drawn by drawEarned() once the tab shows.
        html += '<div class="prj-panel prj-budget-chart" id="pbEarned" hidden><h3>' + esc(T('ev_title')) + '</h3><div class="prj-ev-tiles"></div><p class="prj-muted sm prj-ev-note"></p><div class="prj-budget-chart-body"></div></div>';
        html += '<div class="prj-panel prj-budget-chart" id="pbSpend" hidden><h3>' + esc(T('spend_title')) + '</h3><p class="prj-muted sm prj-spend-note"></p><div class="prj-budget-chart-body"></div></div>';
        html += '<div class="prj-panel prj-budget-chart" id="pbChart" hidden><h3>' + esc(T('chart_title')) + '</h3><div class="prj-budget-chart-body"></div></div>';

        // Currency
        html += '<div class="prj-budget-cur">' + esc(T('currency_line', { currency: cur }))
            + (b.per_project_currency && canChange() ? ' <button type="button" class="btn btn-secondary sm" data-budget-currency>' + esc(T('change_currency')) + '</button>' : '')
            // One currency for every project, but this one was created under an earlier default: offer the current one.
            + (!b.per_project_currency && canChange() && b.install_currency && b.currency !== b.install_currency ? ' <button type="button" class="btn btn-secondary sm" data-budget-currency-install>' + esc(T('use_install_currency', { currency: b.install_currency })) + '</button>' : '') + '</div>';

        // #282: where this project's time and other spending count in the chart of accounts.
        if (hasAccounts(b)) {
            const d = b.default_accounts || {};
            /** One default, as a sentence part - with "(the default for every project)" when it comes from Settings. */
            const part = a => a ? '<strong>' + esc(accLabel(a)) + '</strong>' + (a.source === 'install' ? ' <span class="prj-muted">' + esc(T('accounts_install')) + '</span>' : '') : '<em>' + esc(T('accounts_unset')) + '</em>';
            html += '<div class="prj-budget-accounts" id="pbAccounts"><span>' + T('accounts_labour', { account: part(d.labour) }) + '; ' + T('accounts_other', { account: part(d.other) }) + '</span>'
                + (canChange() ? '<button type="button" class="btn btn-secondary sm" data-accounts-change>' + esc(T('accounts_change')) + '</button>' : '') + '</div>';
        }

        // Lines
        html += '<div class="prj-panel"><div class="prj-panel-head"><h3>' + esc(T('lines')) + '</h3>'
            + (canChange() ? '<button type="button" class="btn btn-primary prj-btn sm" data-budget-add>' + esc(T('add')) + '</button>' : '') + '</div>';
        if (!b.lines.length) html += '<p class="prj-muted">' + esc(T('no_lines')) + '</p>';
        else {
            html += '<div class="prj-table-wrap"><table class="prj-budget-table"><thead><tr><th>' + esc(T('col_line')) + '</th><th>' + esc(T('col_category')) + '</th>'
                + '<th class="num">' + esc(T('planned')) + '</th><th class="num">' + esc(T('actual')) + '</th><th class="num">' + esc(T('forecast')) + '</th><th class="num" title="' + esc(T('variance_hint')) + '">' + esc(T('col_variance')) + '</th></tr></thead><tbody>';
            /** One line's row - its task shown under its name when the name says something else. */
            const lineRow = l => {
                const sub = [];
                if (l.task && l.task.title !== l.title) sub.push(T('task_of', { task: l.task.title }));
                if (l.contract) sub.push(T('from_contract', { name: (l.contract.number ? l.contract.number + ' ' : '') + l.contract.title }));
                if (l.cost_centre) sub.push(l.cost_centre.code + ' ' + l.cost_centre.name);
                // #282: the account, or the split as "70% 3.0.1.0.2 Professional Services, 30% ...".
                if ((l.accounts || []).length === 1) sub.push(accLabel(l.accounts[0]));
                else if ((l.accounts || []).length > 1) sub.push(l.accounts.map(a => T('split_list', { pct: +a.percent.toFixed(2), account: accLabel(a) })).join(', '));
                if (l.notes) sub.push(l.notes);
                // 3.3.0: when, and what it is now expected to cost (planned less forecast: negative = dearer than planned).
                if (l.planned_date) sub.push(T('planned_for', { date: P.fmtDate(l.planned_date) }));
                if (l.spent_date) sub.push(T('spent_on', { date: P.fmtDate(l.spent_date) }));
                const variance = (l.planned !== null && l.forecast !== null) ? l.planned - l.forecast : null;
                const act = l.currency_mismatch
                    ? '<span class="prj-budget-warn" title="' + esc(T('mismatch_hint', { currency: l.contract.currency })) + '">' + esc(money(l.contract.value, l.contract.currency)) + ' *</span>'
                    : esc(money(l.actual, cur)) + (l.actual_source === 'contract' ? ' <small class="prj-muted">' + esc(T('contract_value')) + '</small>' : '');
                return '<tr data-line-id="' + l.id + '"' + (canChange() ? ' class="click" data-budget-line="' + l.id + '"' : '') + '><td><strong>' + esc(l.title) + '</strong>' + (sub.length ? '<div class="prj-muted sm">' + esc(sub.join(' - ')) + '</div>' : '') + '</td>'
                    + '<td>' + esc(T('cat_' + l.category)) + '</td><td class="num">' + esc(money(l.planned, cur)) + '</td><td class="num">' + act + '</td>'
                    + '<td class="num">' + esc(money(l.forecast, cur)) + (l.forecast_typed !== null ? '' : ' <small class="prj-muted" title="' + esc(T(l.covers_labour ? 'forecast_labour_hint' : 'forecast_auto_hint')) + '">*</small>') + '</td>'
                    + '<td class="num' + (variance !== null && variance < 0 ? ' bad' : '') + '">' + esc(variance === null ? '-' : money(variance, cur)) + '</td></tr>';
            };
            html += b.lines.some(l => l.task) ? groupedRows(b, lineRow, cur) : b.lines.map(lineRow).join('');
            html += '</tbody></table></div>';
            if (b.lines.some(l => l.currency_mismatch)) html += '<p class="prj-muted sm">* ' + esc(T('mismatch_note')) + '</p>';
            if (b.lines.some(l => l.forecast_typed === null && l.forecast !== null)) html += '<p class="prj-muted sm">* ' + esc(T('forecast_note')) + '</p>';
        }
        html += '</div>';

        // #282 slice 4: income - beside the budget, never added to it.
        if (b.income) {
            const inc = b.income;
            html += '<div class="prj-panel" style="margin-top:var(--space-4, 16px)"><div class="prj-panel-head"><h3>' + esc(T('income')) + '</h3>'
                + (canChange() ? '<button type="button" class="btn btn-primary prj-btn sm" data-income-add>' + esc(T('income_add')) + '</button>' : '') + '</div>'
                + '<p class="prj-muted sm" style="margin-top:0">' + esc(T('income_intro')) + '</p>';
            if (!inc.lines.length) html += '<p class="prj-muted">' + esc(T('income_none')) + '</p>';
            else {
                html += '<div class="prj-table-wrap"><table class="prj-budget-table"><thead><tr><th>' + esc(T('col_line')) + '</th><th class="num">' + esc(T('planned')) + '</th><th class="num">' + esc(T('income_received')) + '</th></tr></thead><tbody>'
                    + inc.lines.map(l => {
                        const sub = [];
                        if (l.account) sub.push(accLabel(l.account));
                        if (l.planned_date) sub.push(T('expected_on', { date: P.fmtDate(l.planned_date) }));
                        if (l.received_date) sub.push(T('received_on', { date: P.fmtDate(l.received_date) }));
                        if (l.notes) sub.push(l.notes);
                        return '<tr' + (canChange() ? ' class="click" data-income-line="' + l.id + '"' : '') + '><td><strong>' + esc(l.title) + '</strong>' + (sub.length ? '<div class="prj-muted sm">' + esc(sub.join(' - ')) + '</div>' : '') + '</td>'
                            + '<td class="num">' + esc(money(l.planned, cur)) + '</td><td class="num">' + esc(money(l.received, cur)) + '</td></tr>';
                    }).join('')
                    + '<tr class="prj-total"><td><strong>' + esc(T('income_total')) + '</strong></td><td class="num"><strong>' + esc(money(inc.planned, cur)) + '</strong></td><td class="num"><strong>' + esc(money(inc.received, cur)) + '</strong></td></tr>'
                    // Income less costs: planned income against the planned budget, received against the actual spend.
                    + '<tr class="prj-total"><td title="' + esc(T('income_net_hint')) + '">' + esc(T('income_less_costs')) + '</td>'
                    + '<td class="num' + (inc.planned - b.planned < 0 ? ' bad' : '') + '">' + esc(money(Math.round((inc.planned - b.planned) * 100) / 100, cur)) + '</td>'
                    + '<td class="num' + (inc.received - b.actual < 0 ? ' bad' : '') + '">' + esc(money(Math.round((inc.received - b.actual) * 100) / 100, cur)) + '</td></tr>'
                    + '</tbody></table></div>';
            }
            html += '</div>';
        }

        // #282 slice 5: costs and income by account - shown once anything names an account.
        if (window.PrjAccounts && b.by_account && (hasAccounts(b) || (b.income && b.income.lines.some(l => l.account))) && window.PrjAccounts.any(b.by_account)) {
            // 6.4.0: "Our accounts" or the second catalogue - the same figures, regrouped by its mapping.
            const cat = !!(b.by_catalogue && b.catalogue_name);
            const view = cat && accView === 'catalogue' ? 'catalogue' : 'accounts';
            const ex = f => window.PRJ_BASE + 'api/projects/export.php?what=accounts&project_id=' + ctx.projectId + '&format=' + f + (view === 'catalogue' ? '&by=catalogue' : '');
            html += '<div class="prj-panel" style="margin-top:var(--space-4, 16px)"><div class="prj-panel-head"><h3>' + esc(T('ba_title')) + '</h3><span class="prj-acc-export">'
                + (cat ? '<span class="prj-seg prj-acc-view" role="group" aria-label="' + esc(T('ba_view')) + '">'
                    + '<button type="button" data-acc-view="accounts" class="' + (view === 'accounts' ? 'active' : '') + '" aria-pressed="' + (view === 'accounts') + '">' + esc(T('ba_view_ours')) + '</button>'
                    + '<button type="button" data-acc-view="catalogue" class="' + (view === 'catalogue' ? 'active' : '') + '" aria-pressed="' + (view === 'catalogue') + '">' + esc(b.catalogue_name) + '</button></span> ' : '')
                + '<a class="btn btn-secondary sm" href="' + esc(ex('xlsx')) + '">' + esc(T('ba_export_xlsx')) + '</a> <a class="btn btn-secondary sm" href="' + esc(ex('csv')) + '">CSV</a></span></div>'
                + '<p class="prj-muted sm" style="margin-top:0">' + esc(T(b.labour_mode === 'hours' ? 'ba_intro_hours' : 'ba_intro')) + (view === 'catalogue' ? ' ' + esc(T('ba_catalogue_note', { name: b.catalogue_name })) : '') + '</p>'
                + window.PrjAccounts.table(view === 'catalogue' ? b.by_catalogue : b.by_account, { esc, T, money, hours }) + '</div>';
        }

        // Labour
        const lab = b.labour;
        html += '<div class="prj-panel" style="margin-top:var(--space-4, 16px)"><h3>' + esc(T('labour')) + '</h3>';
        html += '<p>' + esc(T('labour_logged', { hours: hours(lab.minutes) })) + (lab.cost !== null ? ' - <strong>' + esc(money(lab.cost, cur)) + '</strong>' : '') + '</p>';
        html += '<p class="prj-muted">' + esc(T('labour_mode_' + b.labour_mode)) + '</p>';
        if (lab.unpriced_minutes > 0 && b.labour_mode !== 'hours') html += '<p class="prj-budget-warn">' + esc(T('unpriced', { hours: hours(lab.unpriced_minutes), currency: cur })) + '</p>';
        // 3.3.0: what the open tasks' estimates say is still to come.
        const tc = b.labour_to_come;
        if (tc && (tc.hours > 0 || tc.open_unestimated > 0)) {
            html += '<p>' + esc(T('to_come', { hours: hours(tc.hours * 60) })) + (tc.cost !== null && tc.cost > 0 ? ' - <strong>' + esc(money(tc.cost, cur)) + '</strong>' : '')
                + (tc.counted ? '' : ' <span class="prj-muted">(' + esc(T('to_come_not_counted')) + ')</span>') + '</p>';
            if (tc.open_unestimated > 0) html += '<p class="prj-muted sm">' + esc(T('to_come_unestimated', { count: tc.open_unestimated })) + '</p>';
            if (tc.unpriced_hours > 0 && b.labour_mode !== 'hours') html += '<p class="prj-budget-warn">' + esc(T('to_come_unpriced', { hours: hours(tc.unpriced_hours * 60) })) + '</p>';
        }
        // #282 slice 3: where the time counts, account by account - shown once a task names an account.
        const lba = b.labour_by_account || [];
        if (hasAccounts(b) && lba.some(r => r.account && !r.default)) {
            html += '<h4>' + esc(T('time_by_account')) + '</h4><table class="prj-budget-table prj-time-accounts"><tbody>'
                + lba.map(r => '<tr><td>' + (r.account ? esc(accLabel(r.account)) : '<em>' + esc(T('not_assigned')) + '</em>')
                    + (r.default && r.account ? ' <span class="prj-muted sm">' + esc(T('time_default_note')) + '</span>' : '') + '</td>'
                    + '<td class="num">' + esc(hours(r.minutes)) + '</td>'
                    + (b.labour_mode !== 'hours' ? '<td class="num">' + esc(money(r.cost, cur)) + '</td>' : '') + '</tr>').join('')
                + '</tbody></table><p class="prj-muted sm">' + esc(T(b.account_resplit === 'from_then' ? 'time_resplit_from_then' : 'time_resplit_all')) + '</p>';
        }
        if (b.labour_mode === 'rate') {
            html += '<h4>' + esc(T('project_rate')) + '</h4><p class="prj-muted sm">' + esc(T('project_rate_hint', { currency: cur })) + '</p>';
            if (b.project_rates.length) html += '<ul class="prj-budget-rates">' + b.project_rates.map(r => '<li>' + esc(T('rate_from', { rate: money(r.rate, cur), date: P.fmtDate(r.from) }))
                + (canChange() ? ' <button type="button" class="prj-task-remove" data-rate-delete="' + esc(r.from) + '" aria-label="' + esc(P.TC('delete')) + '">&times;</button>' : '') + '</li>').join('') + '</ul>';
            else html += '<p class="prj-muted sm">' + esc(b.default_rate_now !== null && cur === b.install_currency ? T('uses_default', { rate: money(b.default_rate_now, cur) }) : T('no_rate')) + '</p>';
            if (canChange()) html += '<div class="prj-budget-rate-add"><input type="number" min="0" step="0.01" id="pbRate" placeholder="' + esc(T('rate_ph')) + '">'
                + '<input type="date" id="pbRateFrom" value="' + esc(P.todayStr()) + '"><button type="button" class="btn btn-secondary sm" data-rate-add>' + esc(T('add_rate')) + '</button></div>';
        }
        html += '</div>';
        box.innerHTML = html;
        drawChart(b, cur);
        drawSpend(b, cur);
        drawEarned(b, cur);
    }

    /**
     * The lines grouped by where their cost belongs: each stage in plan order (its tasks' costs,
     * with a subtotal), tasks in no stage, then costs of the project as a whole. Only once a line
     * names a task - a budget with none looks exactly as it always did. The subtotals are the same
     * sums as the tiles above, cut by stage: nothing is added twice.
     */
    function groupedRows(b, lineRow, cur) {
        const stages = (ctx.data.stages || []).slice();
        const groups = stages.map(s => ({ key: 's' + s.id, name: s.name, lines: [] }));
        const noStage = { key: 's0', name: noStageName(), lines: [] };
        const whole = { key: 'p', name: T('group_project'), lines: [] };
        b.lines.forEach(l => {
            if (!l.task) { whole.lines.push(l); return; }
            const g = l.task.stage_id ? groups.find(x => x.key === 's' + l.task.stage_id) : null;
            (g || noStage).lines.push(l);
        });
        const sum = (ls, k) => Math.round(ls.reduce((a, l) => a + (l.currency_mismatch ? 0 : Number(l[k] || 0)), 0) * 100) / 100;
        return groups.concat([noStage, whole]).filter(g => g.lines.length).map(g =>
            '<tr class="prj-budget-group" data-budget-group="' + esc(g.key) + '"><td colspan="2"><strong>' + esc(g.name) + '</strong></td>'
                + '<td class="num"><strong>' + esc(money(sum(g.lines, 'planned'), cur)) + '</strong></td><td class="num"><strong>' + esc(money(sum(g.lines, 'actual'), cur)) + '</strong></td>'
                + '<td class="num"><strong>' + esc(money(sum(g.lines, 'forecast'), cur)) + '</strong></td><td></td></tr>'
                // In plan order within the stage, so a stage reads like its lane on the Plan tab.
                + g.lines.slice().sort((x, y) => taskOrder(x) - taskOrder(y)).map(lineRow).join('')).join('');
    }
    /** "Not in a phase yet" - the Plan tab's own words, in the project's word for a stage (phase, sprint...). */
    function noStageName() {
        const m = ((ctx.L && ctx.L.methodologies) || []).find(x => x.key === ctx.data.project.methodology);
        return P.T('plan.unassigned', { timebox: P.timeboxWord(m ? m.timebox : 'phase') });
    }
    function taskOrder(l) {
        const i = l.task ? (ctx.data.tasks || []).findIndex(t => t.id === l.task.id) : -1;
        return i < 0 ? 1e9 : i;
    }

    /** The "A cost of" choices: the whole project, then each stage's tasks in plan order. */
    function fillTaskSelect(selectedId) {
        const wrap = document.getElementById('pbTaskWrap');
        const tasks = (ctx.data.tasks || []).filter(t => !t.parent_task_id);
        const b = ctx.data.budget;
        wrap.hidden = !b.task_costs || !tasks.length;
        if (wrap.hidden) return;
        const opt = t => '<option value="' + t.id + '"' + (String(t.id) === String(selectedId) ? ' selected' : '') + '>' + esc(t.title) + '</option>';
        let html = '<option value="">' + esc(T('cost_of_project')) + '</option>';
        (ctx.data.stages || []).forEach(s => {
            const ts = tasks.filter(t => String(t.project_stage_id) === String(s.id));
            if (ts.length) html += '<optgroup label="' + esc(s.name) + '">' + ts.map(opt).join('') + '</optgroup>';
        });
        const loose = tasks.filter(t => !t.project_stage_id || !(ctx.data.stages || []).some(s => String(s.id) === String(t.project_stage_id)));
        if (loose.length) html += '<optgroup label="' + esc(noStageName()) + '">' + loose.map(opt).join('') + '</optgroup>';
        document.getElementById('pbTask').innerHTML = html;
    }

    /**
     * Earned value (3.3.0): planned value (orange - the plan, as on Spend over time),
     * actual cost (blue - what was spent, likewise) and earned value (aqua - the
     * work done, valued at its budget), with today's indices in words as well as numbers.
     */
    function drawEarned(b, cur) {
        const wrap = document.getElementById('pbEarned');
        const tabPanel = document.getElementById('pvBudget');
        const e = b.earned;
        if (!wrap || !window.PrjCharts || !tabPanel || tabPanel.hidden) return;
        wrap.hidden = !e;
        if (!e) return;
        /** The good or bad word for an earned-value index - good at 1 or more - or "unknown" when there is none. */
        const word = (v, good, bad) => v === null ? T('ev_unknown') : (v >= 1 ? good : bad);
        const tiles = [
            { n: e.cpi === null ? '-' : e.cpi.toFixed(2), l: T('ev_cpi'), sub: word(e.cpi, T('ev_cpi_good'), T('ev_cpi_bad')), cls: e.cpi !== null && e.cpi < 1 ? 'bad' : '' },
            { n: e.spi === null ? '-' : e.spi.toFixed(2), l: T('ev_spi'), sub: word(e.spi, T('ev_spi_good'), T('ev_spi_bad')), cls: e.spi !== null && e.spi < 1 ? 'warn' : '' },
            { n: money(e.ev, cur), l: T('ev_ev'), sub: T('ev_of', { bac: money(e.bac, cur) }) },
            { n: e.eac === null ? '-' : money(e.eac, cur), l: T('ev_eac'), sub: e.vac === null ? '' : T(e.vac < 0 ? 'ev_vac_over' : 'ev_vac_under', { amount: money(Math.abs(e.vac), cur) }), cls: e.vac !== null && e.vac < 0 ? 'bad' : '' },
        ];
        wrap.querySelector('.prj-ev-tiles').innerHTML = '<div class="prj-ov-tiles">' + tiles.map(t => '<div class="prj-tile ' + (t.cls || '') + '"><span class="prj-tile-num">' + esc(t.n) + '</span><span class="prj-tile-label">' + esc(t.l) + '</span>'
            + (t.sub ? '<span class="prj-tile-sub">' + esc(t.sub) + '</span>' : '') + '</div>').join('') + '</div>';
        wrap.querySelector('.prj-ev-note').textContent = T(e.measure === 'hours' ? 'ev_note_hours' : 'ev_note_tasks');
        let tick;
        try { const nf = new Intl.NumberFormat(undefined, { style: 'currency', currency: cur, notation: 'compact', maximumFractionDigits: 1 }); tick = v => nf.format(v); }
        catch (er) { tick = v => Math.round(v).toLocaleString(); }
        window.PrjCharts.lines(wrap.querySelector('.prj-budget-chart-body'), {
            points: e.points.map(p => ({ d: p.d, values: [p.pv, p.ev, p.d <= b.timeline.today ? p.ac : null] })),
            series: [{ name: T('ev_pv'), slot: 2 }, { name: T('ev_ev'), slot: 3 }, { name: T('ev_ac'), slot: 1 }],
            refs: [{ v: e.bac, label: T('ev_bac') }], today: b.timeline.today, step: true,
            fmt: v => money(v, cur), fmtTick: tick, fmtDate: P.fmtDate,
            labels: { table: T('chart_table'), chart: T('chart_chart'), date: T('col_date'), today: T('today'),
                aria: T('ev_aria', { pv: money(e.pv, cur), ev: money(e.ev, cur), ac: money(e.ac, cur) }) },
        });
    }

    /** Spend over time (3.3.0): cumulative planned and actual, the forecast, and what to measure them against. */
    function drawSpend(b, cur) {
        const wrap = document.getElementById('pbSpend');
        const tabPanel = document.getElementById('pvBudget');
        if (!wrap || !window.PrjCharts || !tabPanel || tabPanel.hidden || !b.timeline) return;
        const tl = b.timeline;
        const any = tl.points.some(p => p.planned > 0 || (p.actual || 0) > 0);
        wrap.hidden = !any;
        if (!any) return;
        const refs = [];
        if (b.planned > 0) refs.push({ v: b.planned, label: T('ref_budget') });
        // The latest baseline's budget, when change control is on and it differs from the budget now.
        const bl = ctx.data.control && ctx.data.control.baselines && ctx.data.control.baselines[0];
        if (bl && bl.plan.budget_planned !== null && Math.abs(bl.plan.budget_planned - b.planned) >= 0.01) refs.push({ v: bl.plan.budget_planned, label: T('ref_baseline', { n: bl.number }) });
        const tol = ctx.data.tolerances && ctx.data.tolerances.cost;
        if (tol !== null && tol !== undefined && b.planned > 0) refs.push({ v: Math.round(b.planned * (1 + tol / 100) * 100) / 100, label: T('ref_tolerance', { pct: tol }) });
        let tick;
        try { const nf = new Intl.NumberFormat(undefined, { style: 'currency', currency: cur, notation: 'compact', maximumFractionDigits: 1 }); tick = v => nf.format(v); }
        catch (e) { tick = v => Math.round(v).toLocaleString(); }
        const note = wrap.querySelector('.prj-spend-note');
        note.textContent = T('spend_intro') + (tl.undated ? ' ' + T('spend_undated', { count: tl.undated }) : '');
        window.PrjCharts.spend(wrap.querySelector('.prj-budget-chart-body'), {
            points: tl.points, forecast: tl.forecast, refs: refs, today: tl.today, target: tl.target,
            fmt: v => money(v, cur), fmtTick: tick, fmtDate: P.fmtDate,
            series: { actual: T('actual'), planned: T('planned'), forecast: T('forecast') },
            labels: { table: T('chart_table'), chart: T('chart_chart'), date: T('col_date'), today: T('today'), target: T('target'), at_finish: T('at_finish'),
                aria: T('spend_aria', { planned: money(b.planned, cur), actual: money(b.actual, cur), forecast: money(b.forecast, cur) }) },
        });
    }

    /** Planned against actual per category; labour's actual is the costed time (3.3.0). */
    function drawChart(b, cur) {
        const wrap = document.getElementById('pbChart');
        // It measures its width, so it draws once the Budget TAB is showing (shown()). Not wrap.offsetParent:
        // the chart box itself starts hidden until there is something to draw.
        const tabPanel = document.getElementById("pvBudget");
        if (!wrap || !window.PrjCharts || !tabPanel || tabPanel.hidden) return;
        const by = {};
        b.categories.forEach(c => { by[c] = { a: 0, b: 0, any: false }; });
        b.lines.forEach(l => {
            const r = by[l.category]; if (!r) return;
            if (l.planned !== null) { r.a += l.planned; r.any = true; }
            if (l.actual !== null && !l.currency_mismatch) { r.b += l.actual; r.any = true; }
        });
        if (b.labour && b.labour.cost !== null && b.labour.cost > 0 && by.labour) { by.labour.b += b.labour.cost; by.labour.any = true; }
        const rows = b.categories.filter(c => by[c].any).map(c => ({ label: T('cat_' + c), a: by[c].a || null, b: by[c].b || null }));
        wrap.hidden = rows.length === 0;
        if (!rows.length) return;
        window.PrjCharts.bars(wrap.querySelector('.prj-budget-chart-body'), {
            rows: rows, series: [T('planned'), T('actual')], fmt: v => money(v, cur),
            labels: { table: T('chart_table'), chart: T('chart_chart'), category: T('col_category'), aria: T('chart_aria', { planned: money(b.planned, cur), actual: money(b.actual, cur) }) },
        });
    }

    /** Opens the budget line dialog filled from line, or empty for a new one, with the contract and cost centre lists (keeping a switched-off cost centre the line already uses). */
    function openLine(line, presetTaskId) {
        const b = ctx.data.budget;
        document.getElementById('pbTitle').textContent = line ? T('edit_line') : T('new_line');
        document.getElementById('pbId').value = line ? line.id : '';
        document.getElementById('pbName').value = line ? line.title : '';
        document.getElementById('pbCategory').innerHTML = b.categories.map(c => '<option value="' + c + '"' + (line && line.category === c ? ' selected' : '') + '>' + esc(T('cat_' + c)) + '</option>').join('');
        document.getElementById('pbPlanned').value = line && line.planned !== null ? line.planned : '';
        document.getElementById('pbActual').value = line && line.actual_typed !== null ? line.actual_typed : '';
        document.getElementById('pbPlannedDate').value = line && line.planned_date ? line.planned_date : '';
        document.getElementById('pbSpentDate').value = line && line.spent_date ? line.spent_date : '';
        document.getElementById('pbForecast').value = line && line.forecast_typed !== null ? line.forecast_typed : '';
        const cwrap = document.getElementById('pbContractWrap');
        cwrap.hidden = b.contracts === null;
        if (b.contracts !== null) document.getElementById('pbContract').innerHTML = '<option value="">' + esc(T('none')) + '</option>'
            + b.contracts.map(c => '<option value="' + c.id + '"' + (line && line.contract && line.contract.id === c.id ? ' selected' : '') + '>' + esc((c.number ? c.number + ' ' : '') + c.title + (c.value !== null ? ' (' + money(c.value, c.currency || b.currency) + ')' : '')) + '</option>').join('');
        const ccs = b.cost_centres.slice();
        if (line && line.cost_centre && !ccs.some(c => c.id === line.cost_centre.id)) ccs.push(line.cost_centre);   // keep a switched-off one
        document.getElementById('pbCostCentre').innerHTML = '<option value="">' + esc(T('none')) + '</option>'
            + ccs.map(c => '<option value="' + c.id + '"' + (line && line.cost_centre && line.cost_centre.id === c.id ? ' selected' : '') + '>' + esc(c.code + ' ' + c.name) + '</option>').join('');
        document.getElementById('pbNotes').value = line ? (line.notes || '') : '';
        fillTaskSelect(line ? (line.task ? line.task.id : '') : (presetTaskId || ''));
        // A new cost of a task starts with the task's name - a supplier's quote is usually for exactly that.
        if (!line && presetTaskId) {
            const t = (ctx.data.tasks || []).find(x => String(x.id) === String(presetTaskId));
            if (t) document.getElementById('pbName').value = t.title;
        }
        openAccounts(line);
        document.getElementById('pbDelete').hidden = !line;
        document.getElementById('pbError').hidden = true;
        P.openModal('prjBudgetModal');
    }

    // ── #282: accounts on a budget line ────────────────────────────────────
    // One account (a select), or a split (rows of account + percentage or amount).
    // The server stores percentages; an amount split is shown back as amounts of the
    // line's base (planned, else actual, else forecast) - see includes/projects/accounts.php.
    let accChoices = [];   // what the selects offer for the open line

    /** The amount a split by amount must add up to: the planned, else actual, else forecast typed in the dialog. */
    function splitBase() {
        for (const id of ['pbPlanned', 'pbActual', 'pbForecast']) {
            const v = document.getElementById(id).value.replace(/[\s,]/g, '');
            if (v !== '' && !isNaN(Number(v))) return Number(v);
        }
        return null;
    }
    /** The split's mode: 'percent' or 'amount'. */
    const splitMode = () => (document.querySelector('input[name="pbSplitMode"]:checked') || {}).value || 'percent';
    /** The option list of accounts, with the chosen one selected. */
    const accOptions = (sel, blank) => (blank !== null ? '<option value="">' + esc(blank) + '</option>' : '')
        + accChoices.map(a => '<option value="' + a.id + '"' + (a.id === sel ? ' selected' : '') + '>' + esc(accLabel(a)) + '</option>').join('');

    /** Fills the account part of the dialog for a line (null = new). Hidden when the company has no accounts. */
    function openAccounts(line) {
        const b = ctx.data.budget;
        const wrap = document.getElementById('pbAccountWrap');
        wrap.hidden = !hasAccounts(b);
        if (wrap.hidden) return;
        accChoices = b.accounts.slice();
        (line && line.accounts || []).forEach(a => { if (!accChoices.some(c => c.id === a.id)) accChoices.push(a); });   // keep a switched-off one
        const other = b.default_accounts && b.default_accounts.other;
        document.getElementById('pbAccount').innerHTML = accOptions(line && line.accounts && line.accounts.length === 1 ? line.accounts[0].id : null,
            other ? T('account_default', { account: accLabel(other) }) : T('account_none'));
        document.getElementById('pbAccountHint').textContent = other ? T('account_hint_default', { account: accLabel(other) }) : T('account_hint_none');
        const accs = line && line.accounts || [];
        if (accs.length > 1) {
            document.querySelector('input[name="pbSplitMode"][value="' + (line.account_split === 'amount' ? 'amount' : 'percent') + '"]').checked = true;
            const base = line.account_split === 'amount' ? splitBase() : null;
            showSplit(accs.map(a => ({ id: a.id, v: base !== null ? Math.round(a.percent * base) / 100 : +a.percent.toFixed(4) })));
        } else {
            document.querySelector('input[name="pbSplitMode"][value="percent"]').checked = true;
            showSingle();
        }
    }
    /** Shows the single-account select. */
    function showSingle() {
        document.getElementById('pbAccountSingle').hidden = false;
        document.getElementById('pbSplit').hidden = true;
        document.getElementById('pbAccountHint').hidden = false;   // "with none chosen..." is about the single select
    }
    /** Shows the split with these rows ([{id, v}]). */
    function showSplit(rows) {
        document.getElementById('pbAccountSingle').hidden = true;
        document.getElementById('pbSplit').hidden = false;
        document.getElementById('pbAccountHint').hidden = true;
        document.getElementById('pbSplitRows').innerHTML = '';
        rows.forEach(r => addSplitRow(r.id, r.v));
        splitTotal();
    }
    /** Adds one row to the split. */
    function addSplitRow(id, v) {
        const row = document.createElement('div');
        row.className = 'prj-acc-row';
        row.innerHTML = '<select aria-label="' + esc(T('account')) + '">' + accOptions(id || null, T('split_choose')) + '</select>'
            + '<input type="text" inputmode="decimal" aria-label="' + esc(T(splitMode() === 'amount' ? 'split_amount' : 'split_percent')) + '" value="' + esc(v === null || v === undefined ? '' : v) + '">'
            + '<button type="button" class="prj-task-remove" data-split-remove aria-label="' + esc(T('split_remove')) + '">&times;</button>';
        document.getElementById('pbSplitRows').appendChild(row);
    }
    /** The running total under the split - green when it adds up, red when it does not. */
    function splitTotal() {
        const out = document.getElementById('pbSplitTotal');
        if (document.getElementById('pbSplit').hidden) return;
        const vals = [...document.querySelectorAll('#pbSplitRows .prj-acc-row input')].map(i => Number(i.value.replace(/[\s,%]/g, '')) || 0);
        const sum = Math.round(vals.reduce((a, v) => a + v, 0) * 10000) / 10000;
        if (splitMode() === 'amount') {
            const base = splitBase();
            if (base === null) { out.textContent = T('split_no_base'); out.className = 'prj-acc-total bad'; return; }
            const cur = ctx.data.budget.currency;
            out.textContent = T('split_total_amount', { total: money(sum, cur), line: money(base, cur) });
            out.className = 'prj-acc-total ' + (Math.abs(sum - base) < 0.005 ? 'ok' : 'bad');
        } else {
            out.textContent = T('split_total_pct', { total: sum });
            out.className = 'prj-acc-total ' + (Math.abs(sum - 100) < 0.01 ? 'ok' : 'bad');
        }
    }
    /** Switching percentage <-> amount converts what is typed, so nothing has to be entered twice. */
    function convertSplit(to) {
        const base = splitBase();
        document.querySelectorAll('#pbSplitRows .prj-acc-row input').forEach(i => {
            const v = Number(i.value.replace(/[\s,%]/g, ''));
            if (i.value === '' || isNaN(v) || base === null || base === 0) return;
            i.value = to === 'amount' ? String(Math.round(v * base) / 100) : String(Math.round(v / base * 1000000) / 10000);
            i.setAttribute('aria-label', T(to === 'amount' ? 'split_amount' : 'split_percent'));
        });
        splitTotal();
    }
    /** What the dialog says about accounts, for the save: {accounts, account_split}, or {} when the part is hidden. */
    function collectAccounts() {
        if (document.getElementById('pbAccountWrap').hidden) return {};
        if (document.getElementById('pbSplit').hidden) {
            const v = document.getElementById('pbAccount').value;
            return { accounts: v ? [{ account_id: Number(v) }] : [] };
        }
        const mode = splitMode();
        const rows = [...document.querySelectorAll('#pbSplitRows .prj-acc-row')]
            .map(r => ({ account_id: Number(r.querySelector('select').value) || 0, v: r.querySelector('input').value.trim() }))
            .filter(r => r.account_id || r.v !== '');
        return { account_split: mode, accounts: rows.map(r => ({ account_id: r.account_id, [mode]: r.v.replace(/%/g, '') })) };
    }

    /** Turns the "Accounts" line into two selects and a Save button: time, and other spending. */
    function editDefaults() {
        const b = ctx.data.budget, d = b.default_accounts || {};
        const box = document.getElementById('pbAccounts');
        if (!box) return;
        /** One select: the project's own account, or blank for the default for every project. */
        const sel = (which, label) => {
            const cur = d[which] && d[which].source === 'project' ? d[which].id : null;
            const opts = b.accounts.slice();
            if (d[which] && d[which].source === 'project' && !opts.some(a => a.id === d[which].id)) opts.push(d[which]);
            return '<label>' + esc(label) + ' <select data-accounts-pick="' + which + '"><option value="">' + esc(T('accounts_use_default')) + '</option>'
                + opts.map(a => '<option value="' + a.id + '"' + (a.id === cur ? ' selected' : '') + '>' + esc(accLabel(a)) + '</option>').join('') + '</select></label>';
        };
        box.innerHTML = sel('labour', T('accounts_label_labour')) + sel('other', T('accounts_label_other'))
            + '<button type="button" class="btn btn-primary prj-btn sm" data-accounts-save>' + esc(P.TC('save')) + '</button>';
    }
    /** Saves the project's two default accounts and redraws. */
    async function saveDefaults() {
        const v = w => document.querySelector('[data-accounts-pick="' + w + '"]').value || null;
        try { await call({ action: 'budget_accounts', labour_account_id: v('labour'), other_account_id: v('other') }); P.toast(T('saved')); await ctx.refresh(); }
        catch (e) { P.toast(e.message, 'error'); }
    }

    // ── #282 slice 4: income lines ─────────────────────────────────────────
    /** Opens the income dialog filled from a line, or empty for a new one; the account list is the company's income accounts. */
    function openIncome(line) {
        const b = ctx.data.budget;
        document.getElementById('pinTitle').textContent = T(line ? 'income_edit' : 'income_new');
        document.getElementById('pinId').value = line ? line.id : '';
        document.getElementById('pinName').value = line ? line.title : '';
        document.getElementById('piPlanned').value = line && line.planned !== null ? line.planned : '';
        document.getElementById('piReceived').value = line && line.received !== null ? line.received : '';
        document.getElementById('piPlannedDate').value = line && line.planned_date ? line.planned_date : '';
        document.getElementById('piReceivedDate').value = line && line.received_date ? line.received_date : '';
        document.getElementById('piNotes').value = line ? (line.notes || '') : '';
        const accs = (b.income_accounts || []).slice();
        if (line && line.account && !accs.some(a => a.id === line.account.id)) accs.push(line.account);   // keep a switched-off one
        document.getElementById('piAccountWrap').hidden = !accs.length;
        document.getElementById('piAccount').innerHTML = '<option value="">' + esc(T('none')) + '</option>'
            + accs.map(a => '<option value="' + a.id + '"' + (line && line.account && line.account.id === a.id ? ' selected' : '') + '>' + esc(accLabel(a)) + '</option>').join('');
        document.getElementById('pinDelete').hidden = !line;
        document.getElementById('pinError').hidden = true;
        P.openModal('prjIncomeModal');
    }
    /** Saves the income dialog through tools.php and redraws. */
    async function saveIncome() {
        const err = document.getElementById('pinError');
        const body = { action: 'income_line_save', id: document.getElementById('pinId').value || undefined,
            title: document.getElementById('pinName').value.trim(), planned: document.getElementById('piPlanned').value, received: document.getElementById('piReceived').value,
            planned_date: document.getElementById('piPlannedDate').value, received_date: document.getElementById('piReceivedDate').value,
            account_id: document.getElementById('piAccount').value || null, notes: document.getElementById('piNotes').value.trim() };
        try { await call(body); P.closeModal('prjIncomeModal'); P.toast(T('saved')); await ctx.refresh(); }
        catch (e) { err.textContent = e.message; err.hidden = false; }
    }
    /** Asks, then deletes the income line open in the dialog. */
    async function deleteIncome() {
        const ok = await window.showConfirm({ title: T('income_delete_title'), message: T('income_delete_body'), okLabel: P.TC('delete'), okClass: 'danger' });
        if (!ok) return;
        try { await call({ action: 'income_line_delete', id: document.getElementById('pinId').value }); P.closeModal('prjIncomeModal'); await ctx.refresh(); }
        catch (e) { P.toast(e.message, 'error'); }
    }

    /** Saves the budget line dialog through tools.php and redraws the project. */
    async function saveLine() {
        const err = document.getElementById('pbError');
        const body = { action: 'budget_line_save', id: document.getElementById('pbId').value || undefined,
            title: document.getElementById('pbName').value.trim(), category: document.getElementById('pbCategory').value,
            planned: document.getElementById('pbPlanned').value, actual: document.getElementById('pbActual').value,
            planned_date: document.getElementById('pbPlannedDate').value, spent_date: document.getElementById('pbSpentDate').value, forecast: document.getElementById('pbForecast').value,
            cost_centre_id: document.getElementById('pbCostCentre').value || null, notes: document.getElementById('pbNotes').value.trim() };
        if (!document.getElementById('pbContractWrap').hidden) body.contract_id = document.getElementById('pbContract').value || null;
        if (!document.getElementById('pbTaskWrap').hidden) body.task_id = document.getElementById('pbTask').value || null;
        Object.assign(body, collectAccounts());   // #282
        try { await call(body); P.closeModal('prjBudgetModal'); P.toast(T('saved')); await ctx.refresh(); }
        catch (e) { err.textContent = e.message; err.hidden = false; }
    }

    /** Asks, then deletes the budget line open in the dialog. */
    async function deleteLine() {
        const ok = await window.showConfirm({ title: T('delete_title'), message: T('delete_body'), okLabel: P.TC('delete'), okClass: 'danger' });
        if (!ok) return;
        try { await call({ action: 'budget_line_delete', id: document.getElementById('pbId').value }); P.closeModal('prjBudgetModal'); await ctx.refresh(); }
        catch (e) { P.toast(e.message, 'error'); }
    }

    /**
     * Swaps the Change button for the currency dropdown (favourites first, GH #189) - a list, not a
     * typed code, so a typo can never relabel a budget.
     */
    function pickCurrency() {
        const box = document.querySelector('#pvBudget .prj-budget-cur');
        const btn = box && box.querySelector('[data-budget-currency]');
        if (!btn) return;
        const sel = document.createElement('select');
        sel.setAttribute('data-budget-cur-pick', '');
        sel.setAttribute('aria-label', T('change_currency'));
        sel.innerHTML = Money.optionsHtml(ctx.data.budget.currency);
        btn.replaceWith(sel);
        sel.focus();
    }

    /**
     * After a warning that amounts are relabelled and not converted, changes the project's currency.
     *
     * @param {string} code  the currency picked
     */
    async function changeCurrency(code) {
        const b = ctx.data.budget;
        if (!code || code === b.currency) return;
        const ok = await window.showConfirm({ title: T('relabel_title', { currency: code }), message: T('relabel_body', { from: b.currency, to: code }), okLabel: T('relabel_ok'), okClass: 'danger' });
        if (!ok) { await ctx.refresh(); return; }
        try { await call({ action: 'budget_currency', currency: code }); await ctx.refresh(); } catch (e) { P.toast(e.message, 'error'); }
    }

    /** Wires the tab's buttons (add line, change currency, open a line, add and delete a rate) and the dialog's save and delete, once. */
    function wire() {
        if (wired) return;
        wired = true;
        document.getElementById('pvBudget').addEventListener('change', e => {
            if (e.target.matches('[data-budget-cur-pick]')) changeCurrency(e.target.value);
        });
        document.getElementById('pvBudget').addEventListener('click', async e => {
            if (e.target.closest('[data-budget-add]')) { openLine(null); return; }
            const av = e.target.closest('[data-acc-view]');
            if (av) { accView = av.dataset.accView; try { localStorage.setItem('prjAccView', accView); } catch (err) { /* private mode */ } render(); return; }
            if (e.target.closest('[data-budget-currency]')) { pickCurrency(); return; }
            if (e.target.closest('[data-budget-currency-install]')) { changeCurrency(ctx.data.budget.install_currency); return; }
            const row = e.target.closest('[data-budget-line]');
            if (row) { openLine(ctx.data.budget.lines.find(l => String(l.id) === row.dataset.budgetLine)); return; }
            if (e.target.closest('[data-rate-add]')) {
                try { await call({ action: 'budget_rate_add', rate: document.getElementById('pbRate').value, from: document.getElementById('pbRateFrom').value }); P.toast(T('saved')); await ctx.refresh(); }
                catch (err) { P.toast(err.message, 'error'); }
                return;
            }
            const rd = e.target.closest('[data-rate-delete]');
            if (rd) { try { await call({ action: 'budget_rate_delete', from: rd.dataset.rateDelete }); await ctx.refresh(); } catch (err) { P.toast(err.message, 'error'); } }
        });
        // #282: the split editor in the line dialog.
        document.getElementById('pbSplitOn').addEventListener('click', () => {
            const cur = Number(document.getElementById('pbAccount').value) || null;
            showSplit([{ id: cur, v: cur ? 100 : '' }, { id: null, v: '' }]);
        });
        document.getElementById('pbSplitAdd').addEventListener('click', () => { addSplitRow(null, ''); splitTotal(); });
        document.getElementById('pbSplitRows').addEventListener('click', e => {
            if (!e.target.closest('[data-split-remove]')) return;
            e.target.closest('.prj-acc-row').remove();
            const left = [...document.querySelectorAll('#pbSplitRows .prj-acc-row')];
            // Down to one account: back to the single select, with that account chosen.
            if (left.length <= 1) {
                const id = left.length ? Number(left[0].querySelector('select').value) || '' : '';
                document.getElementById('pbAccount').value = id ? String(id) : '';
                showSingle();
            } else splitTotal();
        });
        document.getElementById('pbSplitRows').addEventListener('input', splitTotal);
        document.querySelectorAll('input[name="pbSplitMode"]').forEach(r => r.addEventListener('change', () => convertSplit(r.value)));
        ['pbPlanned', 'pbActual', 'pbForecast'].forEach(id => document.getElementById(id).addEventListener('input', splitTotal));
        // ...and the project's default accounts on the tab.
        document.getElementById('pvBudget').addEventListener('click', e => {
            if (e.target.closest('[data-accounts-change]')) editDefaults();
            else if (e.target.closest('[data-accounts-save]')) saveDefaults();
            // #282 slice 4: income.
            else if (e.target.closest('[data-income-add]')) openIncome(null);
            else {
                const row = e.target.closest('[data-income-line]');
                if (row) openIncome(ctx.data.budget.income.lines.find(l => String(l.id) === row.dataset.incomeLine));
            }
        });
        document.getElementById('pinSave').addEventListener('click', saveIncome);
        document.getElementById('pinDelete').addEventListener('click', deleteIncome);
        document.getElementById('pbSave').addEventListener('click', saveLine);
        document.getElementById('pbDelete').addEventListener('click', deleteLine);
    }

    window.PrjBudget = {
        /** Draws the Budget tab when the project has the budget tool switched on. */
        render(c) {
            ctx = c;
            if (!(c.data.project.tools || []).includes('budget')) return;
            wire();
            render();
        },
        /** The Plan tab's cost button: a new cost of this task, with its name filled in. */
        addCost(taskId) {
            if (!ctx || !ctx.data.budget || !canChange()) return;
            wire();
            openLine(null, taskId);
        },
        /** The Plan tab's cost pill: the Budget tab, scrolled to this task's costs, which flash once. */
        showTask(taskId) {
            const tab = document.querySelector('[data-tab="budget"]');
            if (tab) tab.click();
            const ids = (ctx.data.budget.lines || []).filter(l => l.task && String(l.task.id) === String(taskId)).map(l => String(l.id));
            const rows = ids.map(id => document.querySelector('#pvBudget [data-line-id="' + id + '"]')).filter(Boolean);
            if (!rows.length) return;
            rows[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
            rows.forEach(r => { r.classList.add('prj-flash'); setTimeout(() => r.classList.remove('prj-flash'), 1800); });
        },
        /** The tab was shown: the chart measures its width, so it draws now (3.3.0). */
        shown() {
            if (ctx && ctx.data.budget) { drawChart(ctx.data.budget, ctx.data.budget.currency); drawSpend(ctx.data.budget, ctx.data.budget.currency); drawEarned(ctx.data.budget, ctx.data.budget.currency); }
        },
    };
})();
