/**
 * FreeITSM Asset Management — table view config
 *
 * Supplies the asset-specific pieces to the shared data-table engine
 * (assets/js/data-table.js): the COLUMNS catalogue and asset loading. The table
 * is read-only — clicking a row deep-links to the split-pane view for that
 * asset — and adds PDF export on top of the shared CSV. Everything else
 * (sort/filter/search/columns/preferences) is the shared engine.
 */
(function () {
    'use strict';

    /**
     * Translates a key under asset-management, returning the key itself when
     * translations are not loaded.
     */
    const tt = (k, p) => (window.t ? window.t('asset-management.' + k, p) : k);

    /**
     * CPU speed and memory are stored as the inventory sends them - Hz and bytes - and shown
     * as GHz and GB (GiB, as Windows and the disk sizes count). A small value has no known
     * unit and is shown as it is. Sorting still uses the stored number. Twin of fmtCpuSpeed /
     * fmtMemory in asset-management/index.php.
     */
    const fmtUnit = (v, min, div, digits, unit) => (v === null || v === undefined || v === '') ? ''
        : (Number(v) >= min ? (Number(v) / div).toFixed(digits) + ' ' + unit : String(v));
    const fmtCpuSpeed = v => fmtUnit(v, 1e6, 1e9, 2, 'GHz');
    const fmtMemory = v => fmtUnit(v, 1e6, 1073741824, 1, 'GB');

    const COLUMNS = [
        { key: 'hostname',          label: tt('table.col_hostname'),        type: 'string', defaultVisible: true,  defaultOrder: 0  },
        { key: 'asset_type_name',   label: tt('field.type'),                type: 'string', defaultVisible: true,  defaultOrder: 1  },
        { key: 'asset_status_name', label: tt('field.status'),              type: 'string', defaultVisible: true,  defaultOrder: 2  },
        { key: 'manufacturer',      label: tt('field.manufacturer'),        type: 'string', defaultVisible: true,  defaultOrder: 3  },
        { key: 'model',             label: tt('field.model'),               type: 'string', defaultVisible: true,  defaultOrder: 4  },
        { key: 'operating_system',  label: tt('table.col_os'),              type: 'string', defaultVisible: true,  defaultOrder: 5  },
        { key: 'feature_release',   label: tt('field.feature_release'),     type: 'string', defaultVisible: false, defaultOrder: 6  },
        { key: 'build_number',      label: tt('table.col_build'),           type: 'string', defaultVisible: false, defaultOrder: 7  },
        { key: 'service_tag',       label: tt('detail.service_tag'),        type: 'string', defaultVisible: false, defaultOrder: 8  },
        { key: 'cpu_name',          label: tt('field.cpu'),                 type: 'string', defaultVisible: false, defaultOrder: 9  },
        { key: 'speed',             label: tt('field.cpu_speed'),           type: 'number', defaultVisible: false, defaultOrder: 10, format: fmtCpuSpeed },
        { key: 'memory',            label: tt('field.memory'),              type: 'number', defaultVisible: false, defaultOrder: 11, format: fmtMemory },
        { key: 'bios_version',      label: tt('table.col_bios'),            type: 'string', defaultVisible: false, defaultOrder: 12 },
        { key: 'user_count',        label: tt('table.col_assigned_users'),  type: 'number', defaultVisible: true,  defaultOrder: 13 },
        // GH #310: tickets that name the asset, and how many are open - sort to find the assets (or, with the
        // Model column, the models) that cause the most work. Empty for an analyst without Tickets.
        { key: 'ticket_count',      label: tt('table.col_tickets'),         type: 'number', defaultVisible: true,  defaultOrder: 13.1 },
        { key: 'open_ticket_count', label: tt('table.col_open_tickets'),    type: 'number', defaultVisible: false, defaultOrder: 13.2 },
        { key: 'location_path',     label: tt('field.location'),            type: 'string', defaultVisible: true,  defaultOrder: 14 },
        { key: 'purchase_date',     label: tt('field.purchase_date'),       type: 'date',   defaultVisible: false, defaultOrder: 15 },
        { key: 'purchase_cost',     label: tt('table.col_cost'),            type: 'number', defaultVisible: false, defaultOrder: 16 },
        // GH #403: net / gross beside the amount, so a CSV export cannot mix them up unseen.
        { key: 'purchase_cost_basis', label: tt('table.col_cost_basis'),    type: 'string', defaultVisible: false, defaultOrder: 16.5,
          display: r => r.purchase_cost_basis ? tt('cost_basis.' + r.purchase_cost_basis) : (r.purchase_cost != null ? tt('cost_basis.unspecified') : '') },
        { key: 'supplier_name',     label: tt('field.supplier'),            type: 'string', defaultVisible: false, defaultOrder: 17 },
        // GH #160: "CODE Name" of the cost centre it is charged to - sortable and filterable like any text column.
        { key: 'cost_centre_label', label: tt('field.cost_centre'),         type: 'string', defaultVisible: false, defaultOrder: 17.5 },
        { key: 'warranty_expiry',   label: tt('field.warranty_expiry'),     type: 'date',   defaultVisible: false, defaultOrder: 18 },
        // Sort by Lease ends to see what is due back first (3.5.0).
        { key: 'lease_start',       label: tt('field.lease_start'),         type: 'date',   defaultVisible: false, defaultOrder: 18.1 },
        { key: 'lease_expiry',      label: tt('field.lease_expiry'),        type: 'date',   defaultVisible: false, defaultOrder: 18.2 },
        // When the inventory agent last reported (discussion #97).
        //
        // 🔑 SORTED, not filtered, is the point. The per-column filter is a list
        // of distinct values, which a timestamp defeats — but sorting this
        // column ascending puts the machines that stopped reporting at the top,
        // which is the question people actually bring to it.
        //
        // ⚠️ `display`, not the raw value: these are stored UTC and the reader
        // may be twelve hours from it. `type: 'date'` still sorts on the raw
        // string, which is correct precisely because it is UTC.
        //
        // Last seen ships VISIBLE and first seen hidden: staleness is worth
        // putting in front of people, an install date is worth having available.
        // A saved view or a column layout from before this update keeps its own
        // arrangement and gains these on the end — see applyColumnConfig().
        { key: 'last_seen',         label: tt('field.last_seen'),           type: 'date',   defaultVisible: true,  defaultOrder: 19,
          display: r => r.last_seen ? fmtDateTime(parseUTCDate(r.last_seen)) : tt('field.never_seen') },
        { key: 'first_seen',        label: tt('field.first_seen'),          type: 'date',   defaultVisible: false, defaultOrder: 20,
          display: r => r.first_seen ? fmtDateTime(parseUTCDate(r.first_seen)) : tt('field.never_seen') },
        // Retired assets (they have left the estate): when and why. Filled only with
        // "Show retired" on - the list a transfer to another organisation is made from.
        { key: 'retired_datetime',  label: tt('retired.col_date'),          type: 'date',   defaultVisible: false, defaultOrder: 21,
          display: r => r.retired_datetime ? fmtDateTime(parseUTCDate(r.retired_datetime)) : '' },
        { key: 'retired_reason',    label: tt('retired.reason'),            type: 'string', defaultVisible: false, defaultOrder: 22,
          display: r => r.retired_reason || '' },
    ];

    /**
     * Custom field columns (docs/design/flexible-asset-fields.md §8).
     *
     * Handed over by table.php as a global rather than fetched here: the shared
     * engine boots on DOMContentLoaded, so an await before createDataTable()
     * would mean the event had already fired and the table never built.
     *
     * Hidden by default. Somebody who ticked "offer as a column" said it should
     * be AVAILABLE, not that everybody should have it forced on — the column
     * picker is where it gets turned on, and each analyst's choice is already
     * remembered.
     */
    (window.assetCustomColumns || []).forEach((c, i) => {
        COLUMNS.push({
            key: c.key,
            label: c.label,
            type: c.type,
            defaultVisible: false,
            defaultOrder: 100 + i,   // after every built-in, whatever gets added later
        });
    });

    /**
     * "Not seen in N days", arrived at from the Watchtower assets card (#97).
     *
     * 🔑 THE SAME RULE THE COUNT USED. includes/watchtower_queries.php counts
     * `last_seen IS NOT NULL AND last_seen < now - 7 days` — a machine that has
     * NEVER reported is deliberately not in that number, because it is not a
     * machine that stopped, it is a television somebody typed in. Filtering
     * differently here would land you on a list longer than the badge you
     * clicked, which is the fastest way to stop trusting a dashboard.
     *
     * ⚠️ The banner is required, not decoration. A table quietly showing nine of
     * five hundred assets is indistinguishable from a table showing all of them,
     * and the way out has to be on screen.
     */
    function staleDaysFromUrl() {
        const raw = new URLSearchParams(location.search).get('stale');
        if (raw === null) return null;
        const n = parseInt(raw, 10);
        return Number.isFinite(n) && n > 0 && n <= 3650 ? n : null;
    }

    /**
     * When the page was opened with ?stale=N, keeps only assets last seen more than N
     * days ago (never-seen assets excluded, matching the Watchtower count) and shows the
     * banner with a link back to all assets.
     */
    function applyStaleFilter(rows) {
        const days = staleDaysFromUrl();
        if (days === null) return rows;

        const cutoff = Date.now() - days * 86400000;
        const kept = rows.filter(r => {
            if (!r.last_seen) return false;          // never reported — see above
            const d = parseUTCDate(r.last_seen);
            return d && !isNaN(d.getTime()) && d.getTime() < cutoff;
        });

        const key = kept.length === 1 ? 'table.stale_notice_one' : 'table.stale_notice';
        showFilterNotice(tt(key, { count: kept.length, days: days }));
        return kept;
    }

    /**
     * ?due=warranty / ?due=lease, from the Watchtower assets card (discussion #388).
     * The server does the filtering (api/assets/get_assets.php) with the card's own
     * rule and window - includes/asset_expiry_due.php - so the dates are judged
     * exactly as the count judged them, not by this browser's clock.
     */
    function dueFromUrl() {
        const v = new URLSearchParams(location.search).get('due');
        return v === 'warranty' || v === 'lease' ? v : null;
    }

    /**
     * Shows the banner above the table saying what the list is filtered to, with
     * Show all as the way back to the whole table (#97, discussion #388).
     */
    function showFilterNotice(text) {
        const notice = document.getElementById('assetStaleNotice');
        if (!notice) return;
        notice.innerHTML = '<span></span><a></a>';
        notice.firstChild.textContent = text;
        const link = notice.lastChild;
        link.textContent = tt('table.stale_show_all');
        link.href = location.pathname;
        notice.hidden = false;
        // .dt-layout is height:100% against .dt-page, so a banner above it
        // pushes the table's bottom off the screen. Adjusted here rather
        // than in data-table.css because three other tables share that rule
        // and none of them has a banner.
        const layout = document.querySelector('.dt-layout');
        if (layout) {
            layout.style.height = 'auto';
            layout.style.flex = '1';
            layout.style.minHeight = '0';
        }
        return kept;
    }

    createDataTable({
        accent: '#0078d4',
        prefApi: '../api/system/',
        prefKey: 'asset_table_v1',
        viewsKey: 'assets',   // saved views (#96); viewsApi is derived from prefApi
        noun: 'asset',
        exportName: 'assets',
        defaultSort: { key: 'hostname', dir: 'asc' },
        columns: COLUMNS,
        // `asset_id`, NOT `asset` (issue #84). The split-pane view reads only
        // `asset_id` — the spelling includes/entity_links.php declares canonical
        // and the ticket inbox already uses — so `asset` opened the module and
        // then sat there with nothing selected, which reads as "the asset failed
        // to load" rather than as a bad link.
        onRowClick: row => { window.location.href = `index.php?asset_id=${row.id}`; },
        pdf: { title: tt('nav.assets'), headFill: [0, 120, 212], logo: '../assets/images/CompanyLogo.png' },

        load: async () => {
            // Retired assets only with the switch on - the same choice as the Assets list,
            // remembered in this browser (asset-management/index.php).
            let showRetired = false;
            try { showRetired = localStorage.getItem('assets_show_retired') === '1'; } catch (e) {}
            // A list opened from a Watchtower count leaves retired assets out, as
            // the count does, whatever the switch says (discussion #388).
            const due = dueFromUrl();
            if (due || staleDaysFromUrl() !== null) showRetired = false;
            const qs = due ? '?due=' + due : (showRetired ? '?include_retired=1' : '');
            const d = await fetch('../api/assets/get_assets.php' + qs).then(r => r.json());
            if (!d.success) { console.error('get_assets:', d.error); return []; }
            // GH #200 part D: the table shows and filters the mapped names ("HP"), never the
            // spellings that came in ("HP Inc.", "Hewlett-Packard").
            (d.assets || []).forEach(a => {
                if (a.manufacturer_display !== undefined) a.manufacturer = a.manufacturer_display;
                if (a.model_display !== undefined) a.model = a.model_display;
            });
            if (due) {
                const n = (d.assets || []).length;
                showFilterNotice(tt('table.' + due + '_notice' + (n === 1 ? '_one' : ''), { count: n, days: d.due_days }));
                return d.assets || [];
            }
            return applyStaleFilter(d.assets || []);
        },
    });
})();
