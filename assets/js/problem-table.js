/**
 * FreeITSM Problem Management - table view config (GH #514)
 *
 * Supplies the problem-specific pieces to the shared data-table engine
 * (assets/js/data-table.js): the COLUMNS catalogue, loading, and inline editing
 * of the two list fields, priority and assignee.
 *
 * Why only those two edit inline: the list endpoint returns a summary of each
 * problem, so a generic cell-save would blank the long texts it does not carry.
 * Each edit posts ONE field to update_field.php (ProblemsService, so the audit
 * line is the form's). Status is not editable here: closing a problem in its own
 * form offers to tell and close its tickets (#513), which a table cell cannot.
 * Click any row to open the problem.
 */
(function () {
    'use strict';

    const API_BASE = '../api/problem-management/';

    let priorities = [], analysts = [];
    let lookupsLoaded = false;

    /** A server-stamped UTC time in the analyst's zone and format; the sort value stays the raw string. */
    function fmt(raw) {
        if (!raw) return '';
        const d = parseUTCDate(raw);
        if (!d || isNaN(d.getTime())) return String(raw).replace('T', ' ').slice(0, 16);
        return fmtDateTime(d);
    }

    /** Whole days from opening to closing - or to now while it is open. */
    function daysOpen(p) {
        const from = parseUTCDate(p.created_datetime);
        if (!from || isNaN(from.getTime())) return null;
        const to = p.closed_datetime ? parseUTCDate(p.closed_datetime) : new Date();
        return Math.max(0, Math.floor((to.getTime() - from.getTime()) / 86400000));
    }

    /** Translates a key under problem-management.table. */
    const T = (k, p) => (window.t ? window.t('problem-management.table.' + k, p) : k);
    const yesNo = (v) => (Number(v) ? T('yes') : T('no'));
    const changeRefs = (p) => (p.change_ids ? String(p.change_ids).split(',').map(id => 'CHG-' + String(id).padStart(4, '0')).join(', ') : '');

    const COLUMNS = [
        { key: 'problem_number', label: T('col_ref'), type: 'string', defaultVisible: true, defaultOrder: 0,
          display: p => p.problem_number || ('#' + p.id) },
        { key: 'title', label: T('col_title'), type: 'string', defaultVisible: true, defaultOrder: 1,
          display: p => p.title || '' },
        { key: 'status_name', label: T('col_status'), type: 'string', defaultVisible: true, defaultOrder: 2,
          display: p => p.status_name || '',
          // Read-only on purpose - see the header comment.
          cellTitle: () => T('status_readonly') },
        // Keyed on the id: the inline drop-down matches the row's value under the column key against valueKey.
        { key: 'priority_id', label: T('col_priority'), type: 'string', defaultVisible: true, defaultOrder: 3,
          display: p => p.priority_name || '',
          editable: { kind: 'lookup', listKey: 'priorities', valueKey: 'id', labelKey: 'name', colourKey: 'colour', allowNull: true, nullLabel: '-' } },
        { key: 'assigned_analyst_id', label: T('col_assignee'), type: 'string', defaultVisible: true, defaultOrder: 4,
          display: p => p.assignee_name || '',
          editable: { kind: 'lookup', listKey: 'analysts', valueKey: 'id', labelKey: 'name', allowNull: true, nullLabel: '-' } },
        { key: 'is_known_error', label: T('col_known_error'), type: 'string', defaultVisible: true, defaultOrder: 5,
          display: p => yesNo(p.is_known_error) },
        { key: 'has_workaround', label: T('col_workaround'), type: 'string', defaultVisible: false, defaultOrder: 6,
          display: p => yesNo(p.has_workaround) },
        { key: 'has_root_cause', label: T('col_root_cause'), type: 'string', defaultVisible: false, defaultOrder: 7,
          display: p => yesNo(p.has_root_cause) },
        { key: 'incident_count', label: T('col_tickets'), type: 'number', defaultVisible: true, defaultOrder: 8,
          value: p => Number(p.incident_count || 0), display: p => String(Number(p.incident_count || 0)) },
        { key: 'change_ids', label: T('col_changes'), type: 'string', defaultVisible: true, defaultOrder: 9,
          display: changeRefs },
        { key: 'created_datetime', label: T('col_created'), type: 'date', defaultVisible: true, defaultOrder: 10,
          value: p => p.created_datetime || '', display: p => fmt(p.created_datetime) },
        { key: 'closed_datetime', label: T('col_closed'), type: 'date', defaultVisible: false, defaultOrder: 11,
          value: p => p.closed_datetime || '', display: p => fmt(p.closed_datetime) },
        { key: 'days_open', label: T('col_days_open'), type: 'number', defaultVisible: true, defaultOrder: 12,
          value: p => { const d = daysOpen(p); return d === null ? -1 : d; },
          display: p => { const d = daysOpen(p); return d === null ? '' : String(d); } },
        { key: 'updated_datetime', label: T('col_updated'), type: 'date', defaultVisible: false, defaultOrder: 13,
          value: p => p.updated_datetime || '', display: p => fmt(p.updated_datetime) },
    ];

    /** The active priorities and the analysts the inline drop-downs offer; a failure leaves them empty. */
    async function loadLookups() {
        try {
            const [pRes, aRes] = await Promise.all([
                fetch(API_BASE + 'get_problem_priorities.php').then(r => r.json()),
                fetch('../api/tickets/get_analysts.php').then(r => r.json()).catch(() => ({})),
            ]);
            if (pRes.success) priorities = (pRes.priorities || []).filter(p => Number(p.is_active) !== 0);
            if (aRes && aRes.success) analysts = (aRes.analysts || []).filter(a => Number(a.is_active) !== 0)
                .map(a => ({ id: a.id, name: a.full_name || a.name || a.username }));
        } catch (e) { console.error('Failed to load problem lookups:', e); }
    }

    createDataTable({
        accent: '#dc2626',
        prefApi: '../api/system/',
        prefKey: 'problem_table_v1',
        viewsKey: 'problems',   // saved views - includes/table_views.php TABLE_VIEW_KEYS
        noun: 'problem',
        exportName: 'problems',
        defaultSort: { key: 'updated_datetime', dir: 'desc' },
        columns: COLUMNS,
        getLookups: () => ({ priorities, analysts }),
        onRowClick: row => { window.location.href = `index.php?problem_id=${row.id}`; },

        load: async () => {
            if (!lookupsLoaded) { await loadLookups(); lookupsLoaded = true; }
            const d = await fetch(API_BASE + 'list.php').then(r => r.json());
            if (!d.success) { console.error('problem list:', d.error); return []; }
            return d.problems || [];
        },

        onSaveCell: async (row, col, value) => {
            const field = col.key;   // priority_id or assigned_analyst_id - update_field.php allows only these
            if (field === 'priority_id') {
                const p = priorities.find(x => x.id == value);
                row.priority_id = value; row.priority_name = p ? p.name : null;
            } else {
                const a = analysts.find(x => x.id == value);
                row.assigned_analyst_id = value; row.assignee_name = a ? a.name : null;
            }
            const d = await fetch(API_BASE + 'update_field.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: row.id, field, value }),
            }).then(r => r.json());
            if (!d.success) throw new Error(d.error || T('save_failed'));
        },
    });
})();
