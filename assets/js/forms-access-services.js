/**
 * Access -> Services (GH #505, wiki Access-Services-Design). Until the Access module
 * (Access-Module-Design) this was the Access services tab on Forms -> Settings; it moved
 * unchanged, so the file keeps its name and its forms.svc.* strings.
 *
 * The list of services, the editor (owner, deputy, the groups that give the access
 * and how each one is changed), and the members window: who has it, Add and Remove,
 * and every change FreeITSM made or tried - with Try again, Mark done and Cancel.
 *
 * Talks to api/forms/access_services.php. Every string is window.t('forms.svc.*').
 */
const AccessServices = (function () {
    // Set by the page (access/index.php, access/service.php), because paths are relative to it.
    const API = window.ACCESS_SERVICES_API || '../api/forms/access_services.php';
    // The app root from the page. TRAP: links to other modules (a catalogue item, a request,
    // a task) are built from this, never '../' - they were written for Forms -> Settings,
    // two folders deep, and pointed nowhere once the screen moved.
    const ROOT = window.ACCESS_ROOT || '../';
    // The service page (access/service.php?id=) shows one service in full; 0 = the list.
    const SERVICE_PAGE = +(window.ACCESS_SERVICE_ID || 0);
    // The New page (access/service.php?new=1): just the editor, on the page.
    const NEW_PAGE = !!window.ACCESS_NEW;
    const ON_PAGE = !!(SERVICE_PAGE || NEW_PAGE);
    const pageOf = id => ROOT + 'access/service.php?id=' + encodeURIComponent(id);
    // GH #566: what this analyst may change (accessRights() on the page). Buttons they cannot
    // use are left out; the server refuses them anyway. No flags = the old pages: everything.
    const RIGHTS = window.ACCESS_RIGHTS || { configure: true, configure_high: true, members: true, members_high: true, full: true };
    const canCfg = s => (s && s.sensitivity === 'high') ? !!RIGHTS.configure_high : !!RIGHTS.configure;
    const canMem = s => (s && s.sensitivity === 'high') ? !!RIGHTS.members_high : !!RIGHTS.members;
    const svcById = id => ((data && data.services) || []).find(x => x.id === id) || null;
    const T = (k, p) => window.t('forms.svc.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ICON_EDIT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const ICON_PEOPLE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>';
    const ICON_DELETE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>';

    let data = null;          // the list GET
    let editing = null;       // the service being edited (null = new)
    let groupRows = [];       // the editor's group rows
    let membersOf = 0;        // the service whose members window is open
    let removing = 0;         // the grant being removed
    let ownerPick, deputyPick, addPick;
    let approverPick = null;   // GH #574: adds a person to the access approvers
    let approvers = [];        // GH #574: [{type: 'user'|'group', id, name}]
    let approversShown = false;

    const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : String(v).slice(0, 16)) : '';
    const day = v => v ? (window.fmtDate ? window.fmtDate(v) : String(v).slice(0, 10)) : '';   // a bare date (an end date)

    async function getJson(url) {
        const r = await fetch(url, { credentials: 'same-origin' });
        return r.json();
    }
    async function post(body) {
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }

    // ── The list ──────────────────────────────────────────────────────────
    async function load() {
        try {
            data = await getJson(API + '?action=list');
        } catch (e) {
            showToast(T('load_failed'), 'error');
            return;
        }
        if (!data.success) { showToast(data.error || T('load_failed'), 'error'); return; }
        $('asUnavailable').style.display = data.ready ? 'none' : '';
        $('asBody').style.display = data.ready ? '' : 'none';
        if (!data.ready) return;
        if (NEW_PAGE) {
            $('asSvcHead').innerHTML = '<div class="acc-svc-title"><h2>' + esc(window.t('access.service.new_title')) + '</h2></div>';
            openEdit(0);
            return;
        }
        if (SERVICE_PAGE) { renderServiceHead(); openEdit(SERVICE_PAGE); return; }
        render();
    }

    function ownerText(s) {
        const left = x => x && x.left ? '<span class="asv-left">' + esc(T('left')) + '</span>' : '';
        let out = s.owner ? esc(s.owner.name) + left(s.owner) : s.owner_group ? esc(s.owner_group.name) + ' <small class="asv-small" style="display:inline">(' + esc(T('a_group')) + ')</small>' + left(s.owner_group) : '';
        if (s.deputy) out += '<span class="asv-small">' + esc(T('deputy_short', { name: s.deputy.name })) + left(s.deputy) + '</span>';
        if (s.needs_owner) out += '<div><span class="asv-pill bad">' + esc(T('needs_owner')) + '</span></div>';
        return out || '<span class="asv-small">-</span>';
    }

    // GH #505 stage 2: the four ways a group is changed, as shown.
    const METHOD_LABEL = { entra: 'method_entra', ldap: 'method_ldap', workflow: 'method_workflow', manual: 'method_manual' };
    /** Which directory groups a method can change: Entra's for Entra, AD's for Active Directory, any for the rest. */
    const methodSource = m => (m === 'entra' ? 'entra' : (m === 'ldap' ? 'ldap' : null));

    function groupText(g) {
        let how = g.method === 'manual' ? T('method_manual_team', { team: g.team_name || '?' }) : T(METHOD_LABEL[g.method] || 'method_manual');
        let warn = '';
        if (g.method === 'entra' && g.on_prem_synced) warn = '<span class="asv-pill bad">' + esc(T('w_synced_short')) + '</span>';
        else if ((g.method === 'entra' || g.method === 'ldap') && !g.writes_on) warn = '<span class="asv-pill wait">' + esc(T('w_writes_off_short')) + '</span>';
        if (g.group_active === false) warn += '<span class="asv-pill bad">' + esc(T('w_group_gone_short')) + '</span>';
        return '<span class="asv-group">' + esc(g.display) + ' <small>- ' + esc(how) + '</small> ' + warn + '</span>';
    }

    function render() {
        const q = ($('asSearch').value || '').trim().toLowerCase();
        const list = (data.services || []).filter(s => !q || [s.name, s.description, s.owner && s.owner.name, s.owner_group && s.owner_group.name,
            s.deputy && s.deputy.name, ...s.groups.map(g => g.display)].join(' ').toLowerCase().includes(q));
        $('asTable').style.display = list.length ? '' : 'none';
        $('asEmpty').style.display = list.length ? 'none' : '';
        const many = (data.companies || []).length > 1;
        $('asRows').innerHTML = list.map(s => {
            const pills = [];
            if (s.failed_count) pills.push('<span class="asv-pill bad">' + esc(T('n_failed', { n: s.failed_count })) + '</span>');
            if (s.grant_without_approval) pills.push('<span class="asv-pill quiet" title="' + esc(T('no_approval_title')) + '">' + esc(T('no_approval_pill')) + '</span>');
            if (s.waiting_count) pills.push('<span class="asv-pill wait">' + esc(T('n_waiting', { n: s.waiting_count })) + '</span>');
            if (s.found_count) pills.push('<span class="asv-pill info" title="' + esc(T('found_title')) + '">' + esc(T('n_found', { n: s.found_count })) + '</span>');
            return '<tr class="' + (s.is_active ? '' : 'asv-row-retired') + '">'
                + '<td><div class="asv-name"><a href="' + pageOf(s.id) + '">' + esc(s.name) + '</a>' + (s.sensitivity === 'high' ? ' ' + privPill() : '') + (s.is_active ? '' : ' <span class="asv-pill quiet">' + esc(T('retired')) + '</span>') + '</div>'
                + (s.description ? '<div class="asv-desc">' + esc(s.description) + '</div>' : '')
                + (many ? '<span class="asv-small">' + esc(s.company_name || '') + '</span>' : '') + '</td>'
                + '<td>' + ownerText(s) + '</td>'
                + '<td>' + (s.groups.length ? s.groups.map(groupText).join('') : '<span class="asv-pill bad">' + esc(T('no_groups')) + '</span>') + '</td>'
                + '<td class="asv-num"><a href="#" onclick="AccessServices.openMembers(' + s.id + ');return false;">' + esc(T('n_members', { n: s.member_count })) + '</a><div>' + pills.join('') + '</div></td>'
                + '<td>' + (s.forms.length ? s.forms.map(f => '<div><a href="' + ROOT + 'forms/edit/?id=' + f.id + '">' + esc(f.title) + '</a></div>').join('') : '<span class="asv-small">' + esc(T('no_items')) + '</span>') + '</td>'
                + '<td class="coll-actions">'
                + '<button class="action-btn" title="' + esc(T('members_title')) + '" onclick="AccessServices.openMembers(' + s.id + ')">' + ICON_PEOPLE + '</button>'
                + (canCfg(s) ? '<button class="action-btn" title="' + esc(T('edit_title_short')) + '" onclick="location.href=\'' + pageOf(s.id) + '#details\'">' + ICON_EDIT + '</button>'
                  + '<button class="action-btn delete" title="' + esc(T('delete')) + '" onclick="AccessServices.remove(' + s.id + ')">' + ICON_DELETE + '</button>' : '')
                + '</td></tr>';
        }).join('');
    }

    // GH #574: the access approvers as chips, each with a remove button.
    function paintApprovers() {
        const host = $('asApproverChips');
        if (!host) return;
        host.innerHTML = approvers.length
            ? approvers.map((a, n) => '<span class="asv-chip">' + esc(a.name) + (a.type === 'group' ? ' <small>' + esc(window.t('access.service.approvers_is_group')) + '</small>' : '')
                + '<button type="button" data-n="' + n + '" aria-label="' + esc(T('clear')) + '" title="' + esc(T('clear')) + '">&times;</button></span>').join('')
            : '<span class="asv-small">' + esc(window.t('access.service.approvers_none')) + '</span>';
        host.querySelectorAll('button[data-n]').forEach(b => b.addEventListener('click', () => { approvers.splice(+b.dataset.n, 1); paintApprovers(); }));
    }
    function addApprover(type, id, name) {
        if (!id || approvers.some(a => a.type === type && String(a.id) === String(id))) return;
        approvers.push({ type, id: +id, name });
        paintApprovers();
    }

    // ── The person picker (the cost centres one) ──────────────────────────
    function personPicker(host, companyFn) {
        const pk = { value: '', person: null };
        let timer = null;
        pk.set = function (p) {
            pk.value = p ? String(p.id) : '';
            pk.person = p || null;
            if (p) {
                host.innerHTML = '<div class="asv-picked"><span></span><button type="button" aria-label="' + esc(T('clear')) + '" title="' + esc(T('clear')) + '">&times;</button></div>';
                host.querySelector('span').textContent = p.name + (p.email && p.email !== p.name ? ' (' + p.email + ')' : '');
                host.querySelector('button').addEventListener('click', () => { pk.set(null); host.querySelector('input').focus(); });
                return;
            }
            host.innerHTML = '<input type="text" autocomplete="off" placeholder="' + esc(T('person_search')) + '"><div class="asv-pick-results" hidden></div>';
            const box = host.querySelector('input'), res = host.querySelector('.asv-pick-results');
            const search = async () => {
                try {
                    const d = await getJson(API + '?action=people&company_id=' + encodeURIComponent(companyFn()) + '&q=' + encodeURIComponent(box.value.trim()));
                    const list = d.success ? d.people : [];
                    res.innerHTML = list.length ? list.map((p, n) => '<button type="button" data-n="' + n + '">' + esc(p.name) + (p.email !== p.name ? '<small>' + esc(p.email) + '</small>' : '') + '</button>').join('')
                        : '<div class="asv-pick-empty">' + esc(T('person_none')) + '</div>';
                    res.hidden = false;
                    res.querySelectorAll('button').forEach(b => b.addEventListener('mousedown', ev => { ev.preventDefault(); pk.set(list[+b.dataset.n]); }));
                } catch (e) { res.hidden = true; }
            };
            box.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 220); });
            box.addEventListener('focus', search);
            box.addEventListener('blur', () => setTimeout(() => { res.hidden = true; }, 200));
        };
        pk.set(null);
        return pk;
    }

    /**
     * The Knowledge article picker (stage 4): the analyst's own article list
     * (api/knowledge/knowledge_articles.php - their Knowledge visibility applies).
     */
    function articlePicker(host) {
        const pk = { value: '', article: null };
        let timer = null;
        const KB = ROOT + 'api/knowledge/knowledge_articles.php';
        pk.set = function (a) {
            pk.value = a ? String(a.id) : '';
            pk.article = a || null;
            if (a) {
                host.innerHTML = '<div class="asv-picked"><span></span><button type="button" aria-label="' + esc(T('clear')) + '" title="' + esc(T('clear')) + '">&times;</button></div>';
                host.querySelector('span').textContent = a.title || ('#' + a.id);
                host.querySelector('button').addEventListener('click', () => { pk.set(null); host.querySelector('input').focus(); });
                return;
            }
            host.innerHTML = '<input type="text" autocomplete="off" placeholder="' + esc(window.t('access.service.article_ph')) + '"><div class="asv-pick-results" hidden></div>';
            const box = host.querySelector('input'), res = host.querySelector('.asv-pick-results');
            const search = async () => {
                try {
                    const d = await getJson(KB + '?limit=10&search=' + encodeURIComponent(box.value.trim()));
                    const list = d.success ? (d.articles || []) : [];
                    res.innerHTML = list.length ? list.map((x, n) => '<button type="button" data-n="' + n + '">' + esc(x.title) + '</button>').join('')
                        : '<div class="asv-pick-empty">' + esc(window.t('access.service.article_none')) + '</div>';
                    res.hidden = false;
                    res.querySelectorAll('button').forEach(b => b.addEventListener('mousedown', ev => { ev.preventDefault(); pk.set(list[+b.dataset.n]); }));
                } catch (e) { res.hidden = true; }
            };
            box.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 220); });
            box.addEventListener('focus', search);
            box.addEventListener('blur', () => setTimeout(() => { res.hidden = true; }, 200));
        };
        pk.set(null);
        return pk;
    }
    let kbPick = null;

    // ── The editor ────────────────────────────────────────────────────────
    function editCompany() {
        if (editing) return editing.tenant_id;
        const sel = $('asCompany');
        return sel && sel.value ? sel.value : ((data.companies || [])[0] || {}).id || 0;
    }

    function paintOwnerKind() {
        const kind = (document.querySelector('input[name="asOwnerKind"]:checked') || {}).value || 'none';
        $('asOwnerPick').hidden = kind !== 'person';
        $('asOwnerGroup').hidden = kind !== 'group';
    }

    document.addEventListener('change', e => {
        if (e.target && e.target.id === 'asRemoval') $('asRemovalForm').hidden = e.target.value !== 'form';
    });

    function openEdit(id) {
        if (!data || !data.ready) return;
        editing = id ? data.services.find(s => s.id === id) || null : null;
        $('asEditTitle').textContent = editing ? T('edit_title', { name: editing.name }) : T('new_title');
        const companies = data.companies || [];
        $('asCompanyRow').style.display = !editing && companies.length > 1 ? '' : 'none';
        $('asCompany').innerHTML = companies.map(c => '<option value="' + c.id + '"' + (c.is_default ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('');
        $('asName').value = editing ? editing.name : '';
        $('asDesc').value = editing ? (editing.description || '') : '';
        $('asActive').checked = editing ? editing.is_active : true;
        $('asNoApproval').checked = editing ? !!editing.grant_without_approval : false;
        // GH #505 stage 3: giving it up, keep at least N, the owner's own changes.
        $('asRemoval').value = editing ? (editing.removal_mode || 'owner') : 'owner';
        $('asRemovalForm').innerHTML = '<option value="">' + esc(T('pick_removal_form')) + '</option>'
            + (data.forms || []).map(f => '<option value="' + f.id + '"' + (editing && editing.removal_form_id === f.id ? ' selected' : '') + '>' + esc(f.title) + '</option>').join('');
        $('asRemovalForm').hidden = $('asRemoval').value !== 'form';
        $('asMinMembers').value = editing && editing.min_members ? editing.min_members : '';
        $('asOwnerChange').value = editing ? (editing.owner_change_mode || 'immediate') : 'immediate';
        // GH #574: access approvers and "Changes need an approved request" - hidden before Verification.
        approversShown = !!data.approvers_ready && !!$('asApproversRow');
        if ($('asApproversRow')) {
            $('asApproversRow').hidden = !approversShown;
            $('asNeedsRequestRow').hidden = !approversShown;
            const a = editing && editing.approvers ? editing.approvers : { users: [], groups: [] };
            approvers = a.users.map(u => ({ type: 'user', id: u.id, name: u.name + (u.left ? ' (' + T('left') + ')' : '') }))
                .concat(a.groups.map(g => ({ type: 'group', id: g.id, name: g.name })));
            $('asNeedsRequest').checked = !!(editing && editing.changes_need_request);
            $('asApproverGroup').innerHTML = '<option value="">' + esc(window.t('access.service.approvers_group')) + '</option>'
                + (data.people_groups || []).map(g => '<option value="' + g.id + '">' + esc(g.name) + '</option>').join('');
            paintApprovers();
        }
        // Access reviews: how often. Null from the list = the column is not there yet - hide it.
        if ($('asReviewRow')) {
            const rm = editing ? editing.review_months : 3;
            $('asReviewRow').hidden = editing && rm === null;
            $('asReviewMonths').value = String(rm === null || rm === undefined ? 3 : rm);
        }
        // A policy to accept first (stage 4). null from the service = the column is not there yet.
        if ($('asPolicyRow')) {
            const pc = editing ? editing.policy_course_id : 0;
            $('asPolicyRow').hidden = !!editing && (pc === null || pc === undefined);
            $('asPolicy').innerHTML = '<option value="0">' + esc(window.t('access.service.policy_none')) + '</option>'
                + (data.policies || []).map(x => '<option value="' + x.id + '"' + (pc === x.id ? ' selected' : '') + '>' + esc(x.title) + '</option>').join('');
        }
        // Access lasts (stage 4). null from the service = the column is not there yet - hide it.
        if ($('asDaysRow')) {
            const dd = editing ? editing.default_days : 0;
            $('asDaysRow').hidden = !!editing && (dd === null || dd === undefined);
            $('asDefaultDays').value = String(dd || 0);
        }
        // The how-to article (stage 4). false = the column is not there yet - hide it.
        if ($('asKbRow')) {
            const ka = editing ? editing.knowledge_article : null;
            $('asKbRow').hidden = ka === false;
            if (!kbPick) kbPick = articlePicker($('asKbPick'));
            kbPick.set(ka || null);
        }
        // Sensitivity (stage 3). Null from the list = the column is not there yet - hide it.
        if ($('asSensRow')) {
            const sv = editing ? editing.sensitivity : (data && data.new_sensitivity) || 'medium';
            $('asSensRow').hidden = !!editing && !sv;
            $('asSensitivity').value = sv || 'medium';
        }
        const kind = editing && editing.owner_group ? 'group' : (editing && !editing.owner ? 'none' : 'person');
        document.querySelector('input[name="asOwnerKind"][value="' + kind + '"]').checked = true;
        ownerPick.set(editing && editing.owner ? editing.owner : null);
        deputyPick.set(editing && editing.deputy ? editing.deputy : null);
        const gid = editing && editing.owner_group ? editing.owner_group.id : 0;
        const pg = data.people_groups || [];
        $('asOwnerGroup').innerHTML = '<option value="">' + esc(T('group_pick')) + '</option>'
            + pg.map(g => '<option value="' + g.id + '"' + (g.id === gid ? ' selected' : '') + '>' + esc(g.name) + '</option>').join('')
            + (gid && !pg.some(g => g.id === gid) ? '<option value="' + gid + '" selected>' + esc(editing.owner_group.name) + '</option>' : '');
        paintOwnerKind();
        groupRows = editing ? editing.groups.map(g => ({ id: g.id, method: g.method, directory_group_id: g.directory_group_id || '',
            label: g.label || '', manual_team_id: g.manual_team_id || '' })) : [];
        if (!groupRows.length) groupRows.push({ id: 0, method: 'entra', directory_group_id: '', label: '', manual_team_id: '' });
        renderGroups();
        // On a page the editor IS the Details tab - nothing to open, and its heading is the page's.
        $('asEditTitle').textContent = ON_PAGE ? '' : $('asEditTitle').textContent;
        if (!ON_PAGE) $('asEditModal').classList.add('active');
        if (!ON_PAGE || NEW_PAGE) $('asName').focus();
    }

    /** Cancel: back to the list from New; on a service's page, put the form back as saved and show Members. */
    function closeEdit() {
        if (NEW_PAGE) { location.href = ROOT + 'access/'; return; }
        if (SERVICE_PAGE) { openEdit(SERVICE_PAGE); showTab('members'); return; }
        $('asEditModal').classList.remove('active'); editing = null;
    }

    function addGroup() {
        readGroups();
        groupRows.push({ id: 0, method: 'entra', directory_group_id: '', label: '', manual_team_id: '' });
        renderGroups();
    }

    /** What a group choice can be, for a method: Entra -> Entra groups, Active Directory -> AD groups; Workflow / By hand -> any imported group. */
    function groupOptions(method, selected) {
        const src = methodSource(method);
        const list = (data.groups || []).filter(g => !src || g.source === src);
        const opt = g => '<option value="' + g.id + '"' + (String(g.id) === String(selected) ? ' selected' : '') + '>'
            + esc(g.name + ' (' + T('n_in_group', { n: g.member_count }) + (g.provider_name ? ', ' + g.provider_name : '') + ')') + '</option>';
        return '<option value="">' + esc(method === 'entra' ? T('pick_entra_group') : (method === 'ldap' ? T('pick_ldap_group') : T('pick_group_optional'))) + '</option>' + list.map(opt).join('');
    }

    function groupNotes(row) {
        const g = (data.groups || []).find(x => String(x.id) === String(row.directory_group_id));
        if (row.method === 'ldap') {   // GH #505 stage 2
            if (!g) return '';
            return g.writes_on ? '' : '<p class="asv-note">' + esc(T('w_ldap_writes_off', { name: g.provider_name || '' })) + '</p>';
        }
        if (row.method !== 'entra') {
            return row.directory_group_id ? '<p class="asv-note info">' + esc(T('n_manual_follows')) + '</p>' : '';
        }
        if (!g) return '';
        if (g.on_prem_synced && (data.groups || []).some(x => x.source === 'ldap')) return '<p class="asv-note bad">' + esc(T('w_synced_use_ldap')) + '</p>';
        if (g.on_prem_synced) return '<p class="asv-note bad">' + esc(T('w_synced')) + '</p>';
        if (g.role_assignable) return '<p class="asv-note bad">' + esc(T('w_role')) + '</p>';
        if (!g.writes_on) return '<p class="asv-note">' + esc(T('w_writes_off', { name: g.provider_name || '' })) + '</p>';
        if (g.on_prem_synced === null) return '<p class="asv-note">' + esc(T('w_unknown_kind')) + '</p>';
        return '';
    }

    function renderGroups() {
        const teams = data.teams || [];
        $('asGroups').innerHTML = groupRows.map((r, i) => '<div class="asv-grow" data-i="' + i + '">'
            + '<select data-f="method" aria-label="' + esc(T('f_method')) + '">'
            + ['entra', 'ldap', 'workflow', 'manual'].map(m => '<option value="' + m + '"' + (r.method === m ? ' selected' : '') + '>' + esc(T(METHOD_LABEL[m])) + '</option>').join('')
            + '</select>'
            + '<div class="asv-gfields">'
            + '<select data-f="directory_group_id" aria-label="' + esc(T('f_group')) + '">' + groupOptions(r.method, r.directory_group_id) + '</select>'
            + (r.method === 'manual'
                ? (r.directory_group_id ? '' : '<input type="text" data-f="label" maxlength="255" placeholder="' + esc(T('f_label_ph')) + '" value="' + esc(r.label) + '" aria-label="' + esc(T('f_label')) + '">')
                  + '<select data-f="manual_team_id" aria-label="' + esc(T('f_team')) + '"><option value="">' + esc(T('pick_team')) + '</option>'
                  + teams.map(t => '<option value="' + t.id + '"' + (String(t.id) === String(r.manual_team_id) ? ' selected' : '') + '>' + esc(t.name) + '</option>').join('') + '</select>'
                  + '<small class="asv-hint" style="margin:0">' + esc(T('method_manual_hint')) + '</small>'
                : r.method === 'workflow'
                ? (r.directory_group_id ? '' : '<input type="text" data-f="label" maxlength="255" placeholder="' + esc(T('f_label_ph_workflow')) + '" value="' + esc(r.label) + '" aria-label="' + esc(T('f_label')) + '">')
                  + '<small class="asv-hint" style="margin:0">' + esc(T('method_workflow_hint')) + '</small>'
                : '<small class="asv-hint" style="margin:0">' + esc(T(r.method === 'ldap' ? 'method_ldap_hint' : 'method_entra_hint')) + '</small>')
            + groupNotes(r)
            + '</div>'
            + '<button type="button" class="asv-gremove" title="' + esc(T('remove_group')) + '" aria-label="' + esc(T('remove_group')) + '"' + (groupRows.length > 1 ? '' : ' hidden') + '>&times;</button>'
            + '</div>').join('');
        $('asGroups').querySelectorAll('.asv-grow').forEach(el => {
            const i = +el.dataset.i;
            el.querySelectorAll('select, input').forEach(c => c.addEventListener('change', () => {
                readGroups();
                if (c.dataset.f === 'method' || c.dataset.f === 'directory_group_id') renderGroups();
            }));
            el.querySelector('.asv-gremove').addEventListener('click', () => { readGroups(); groupRows.splice(i, 1); renderGroups(); });
        });
    }

    function readGroups() {
        $('asGroups').querySelectorAll('.asv-grow').forEach(el => {
            const r = groupRows[+el.dataset.i];
            if (!r) return;
            el.querySelectorAll('[data-f]').forEach(c => { r[c.dataset.f] = c.value; });
        });
    }

    async function save() {
        readGroups();
        const name = $('asName').value.trim();
        if (!name) { showToast(T('need_name'), 'error'); $('asName').focus(); return; }
        const kind = (document.querySelector('input[name="asOwnerKind"]:checked') || {}).value || 'none';
        const body = {
            action: 'save', id: editing ? editing.id : undefined, tenant_id: editing ? undefined : +editCompany(),
            name, description: $('asDesc').value, is_active: $('asActive').checked ? 1 : 0,
            grant_without_approval: $('asNoApproval').checked ? 1 : 0,
            removal_mode: $('asRemoval').value,
            removal_form_id: $('asRemoval').value === 'form' ? ($('asRemovalForm').value || null) : null,
            min_members: $('asMinMembers').value === '' ? null : Math.max(0, parseInt($('asMinMembers').value, 10) || 0),
            owner_change_mode: $('asOwnerChange').value,
            ...(approversShown ? { approvers: approvers.map(a => ({ type: a.type, id: a.id })), changes_need_request: $('asNeedsRequest').checked ? 1 : 0 } : {}),   // GH #574
            ...($('asReviewRow') && !$('asReviewRow').hidden ? { review_months: +$('asReviewMonths').value } : {}),
            ...($('asSensRow') && !$('asSensRow').hidden ? { sensitivity: $('asSensitivity').value } : {}),
            ...($('asKbRow') && !$('asKbRow').hidden && kbPick ? { knowledge_article_id: +kbPick.value || 0 } : {}),
            ...($('asDaysRow') && !$('asDaysRow').hidden ? { default_days: +$('asDefaultDays').value } : {}),
            ...($('asPolicyRow') && !$('asPolicyRow').hidden ? { policy_course_id: +$('asPolicy').value } : {}),
            owner_user_id: kind === 'person' ? (ownerPick.value || null) : null,
            owner_group_id: kind === 'group' ? ($('asOwnerGroup').value || null) : null,
            deputy_user_id: deputyPick.value || null,
            groups: groupRows.map(r => ({ id: r.id || 0, method: r.method, directory_group_id: r.directory_group_id || null,
                label: (r.method === 'manual' || r.method === 'workflow') && !r.directory_group_id ? r.label : '', manual_team_id: r.method === 'manual' ? (r.manual_team_id || null) : null })),
        };
        const btn = $('asSaveBtn');
        btn.disabled = true;
        try {
            const d = await post(body);
            if (!d.success) { showToast(d.error, 'error'); return; }
            showToast(T('saved'), 'success');
            if (NEW_PAGE) { location.href = pageOf(d.id); return; }
            if (SERVICE_PAGE) { await load(); return; }   // the header and the form, as saved
            closeEdit();
            await load();
        } catch (e) {
            showToast(T('save_failed'), 'error');
        } finally {
            btn.disabled = false;
        }
    }

    async function remove(id) {
        const s = data.services.find(x => x.id === id);
        if (!s || !confirm(T('delete_confirm', { name: s.name }))) return;
        const d = await post({ action: 'delete', id });
        if (!d.success) { showToast(d.error, 'error'); return; }
        showToast(T('deleted'), 'success');
        if (SERVICE_PAGE) { location.href = ROOT + 'access/'; return; }
        load();
    }

    // ── The members window ────────────────────────────────────────────────
    const STATE_PILL = {
        active: 'ok', adding: 'wait', removing: 'wait', failed: 'bad', removed: 'quiet',
        done: 'ok', pending: 'wait', waiting: 'wait', cancelled: 'quiet',
    };
    function statePill(state, action) {
        // Stage 4: waiting for the person to accept the service's policy (an Access string).
        if (state === 'policy') return '<span class="asv-pill info">' + esc(window.t('access.service.st_policy')) + '</span>';
        const key = state === 'failed' && action ? 'st_failed_' + action : 'st_' + state;
        return '<span class="asv-pill ' + (STATE_PILL[state] || 'quiet') + '">' + esc(T(key)) + '</span>';
    }

    /** "Request #496" as a link that opens the request itself (Forms -> its submissions). */
    function requestLink(id, formId) {
        const text = esc(T('why_request', { n: id }));
        return formId ? '<a href="' + ROOT + 'forms/submissions.php?id=' + formId + '&sub=' + id + '">' + text + '</a>' : text;
    }
    /** Why somebody has the access, as HTML: the request (linked, with who approved it), who added them, or the directory. */
    function whyHtml(g) {
        if (g.source === 'directory') return esc(T('why_directory'));
        if (g.source === 'request' && g.submission_id) {
            return requestLink(g.submission_id, g.request_form_id)
                + (g.approved_by ? '<span class="asv-small">' + esc(T('approved_by', { name: g.approved_by })) + '</span>' : '');
        }
        if (g.source === 'owner') return esc(T('why_owner', { name: g.granted_by || '?' }));
        return esc(T('why_analyst', { name: g.granted_by || '?' }));
    }

    /** A service opens on its own page (access/service.php) - it outgrew a window. */
    function openMembers(id) {
        location.href = ROOT + 'access/service.php?id=' + encodeURIComponent(id);
    }

    // ── The service page ──────────────────────────────────────────────────
    /** The header: name, owner, groups and what can be checked against the directory. */
    function renderServiceHead() {
        const s = (data.services || []).find(x => x.id === SERVICE_PAGE);
        if (!s) { $('asSvcHead').innerHTML = '<p class="asv-note bad">' + esc(window.t('access.service.not_found')) + '</p>'; $('asSvcBody').hidden = true; return; }
        document.title = s.name + ' - ' + document.title.split(' - ').slice(-1)[0];
        const pills = [];
        if (!s.is_active) pills.push('<span class="asv-pill quiet">' + esc(T('retired')) + '</span>');
        if (s.sensitivity === 'high') pills.push(privPill());
        if (s.grant_without_approval) pills.push('<span class="asv-pill quiet" title="' + esc(T('no_approval_title')) + '">' + esc(T('no_approval_pill')) + '</span>');
        $('asSvcHead').innerHTML = '<div class="acc-svc-title"><h2>' + esc(s.name) + '</h2>' + pills.join('') + '</div>'
            + (s.description ? '<p class="asv-intro">' + esc(s.description) + '</p>' : '')
            + '<div class="acc-svc-facts">'
            + '<div><span class="acc-fact-label">' + esc(T('col_owner')) + '</span>' + ownerText(s) + '</div>'
            + '<div><span class="acc-fact-label">' + esc(T('col_groups')) + '</span>' + (s.groups.length ? s.groups.map(groupText).join('') : '<span class="asv-pill bad">' + esc(T('no_groups')) + '</span>') + '</div>'
            + '<div><span class="acc-fact-label">' + esc(T('col_items')) + '</span>' + (s.forms.length ? s.forms.map(f => '<div><a href="' + ROOT + 'forms/edit/?id=' + f.id + '">' + esc(f.title) + '</a></div>').join('') : '<span class="asv-small">' + esc(T('no_items')) + '</span>') + '</div>'
            + '</div>';
        $('asAddBtn').disabled = !s.is_active;
        $('asAddBtn').hidden = !canMem(s);   // GH #566
        // GH #574: adds need an approved request - only an emergency add here, by a full Access administrator.
        const needs = !!s.changes_need_request;
        if ($('asAddReason')) $('asAddReason').hidden = !(needs && RIGHTS.emergency && canMem(s));
        if (needs && !RIGHTS.emergency) $('asAddBtn').hidden = true;
        if ($('asNeedsRequestNote')) {
            $('asNeedsRequestNote').hidden = !needs;
            $('asNeedsRequestNote').textContent = needs ? window.t(RIGHTS.emergency ? 'access.service.needs_request_note_emergency' : 'access.service.needs_request_note') : '';
        }
        if ($('asSaveBtn')) $('asSaveBtn').hidden = !canCfg(s);   // GH #566: Details read only
    }

    /** Tabs on the service page: Members, Changes, Who had it before, Details, Audit trail. */
    function showTab(name) {
        document.querySelectorAll('.acc-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
        document.querySelectorAll('.acc-pane').forEach(p => { p.hidden = p.dataset.pane !== name; });
        if (!NEW_PAGE) history.replaceState(null, '', location.pathname + location.search + '#' + name);
        if (name === 'audit') loadAudit();
    }

    /** The pill a high-sensitivity (privileged) service carries. */
    function privPill() {
        return '<span class="asv-pill bad" title="' + esc(window.t('access.service.privileged_title')) + '">' + esc(window.t('access.service.privileged')) + '</span>';
    }

    // ── The audit trail: every change to the service's own settings (access_audit) ──
    const AT = (k, p) => window.t('access.service.' + k, p);
    const AUDIT_LABEL = {
        name: () => T('f_name'), description: () => T('f_desc'), owner: () => T('f_owner'), deputy: () => T('f_deputy'),
        groups: () => T('f_groups'), removal_mode: () => T('f_removal'), removal_form: () => AT('audit_removal_form'),
        min_members: () => T('f_min_members'), owner_change_mode: () => T('f_owner_change'), is_active: () => T('f_active'),
        grant_without_approval: () => T('f_no_approval'), review_months: () => AT('review_every'), sensitivity: () => AT('sensitivity'),
        knowledge_article: () => AT('article'), default_days: () => AT('lasts'), access_ends: () => AT('audit_access_ends'), policy: () => AT('policy'),
        emergency_add: () => AT('audit_emergency_add'),   // GH #574
    };
    /** A stored value as the editor words it: modes by their option label, ticks as On / Off. */
    function auditValue(field, v) {
        if (v === null || v === undefined || v === '') return '<span class="asv-small">' + esc(AT('audit_empty_value')) + '</span>';
        if (field === 'removal_mode') return esc(T('removal_' + v));
        if (field === 'owner_change_mode') return esc(T('owner_change_' + v));
        if (field === 'is_active' || field === 'grant_without_approval') return esc(AT(v === '1' ? 'audit_on' : 'audit_off'));
        if (field === 'review_months') return esc(v === '0' ? AT('review_never') : (v === '1' ? AT('review_1') : AT('review_months', { n: v })));
        if (field === 'sensitivity') return esc(AT('sensitivity_' + v));
        if (field === 'default_days') return esc(v === '0' ? AT('lasts_forever') : AT('lasts_days', { n: v }));
        return esc(v);
    }
    async function loadAudit() {
        const pane = $('asAuditPane');
        if (!pane || !SERVICE_PAGE) return;
        let d;
        try { d = await getJson(API + '?action=history&id=' + SERVICE_PAGE); } catch (e) { d = { success: false }; }
        if (!d.success) { pane.innerHTML = '<p class="asv-note bad">' + esc(d.error || T('load_failed')) + '</p>'; return; }
        if (!d.ready) { pane.innerHTML = '<p class="asv-note">' + esc(AT('audit_not_ready')) + '</p>'; return; }
        if (!d.history.length) { pane.innerHTML = '<p class="asv-small">' + esc(AT('audit_none')) + '</p>'; return; }
        pane.innerHTML = '<p class="asv-small">' + esc(AT('audit_intro')) + '</p><table class="asv-table"><thead><tr><th>' + esc(AT('audit_when')) + '</th><th>' + esc(AT('audit_by'))
            + '</th><th>' + esc(AT('audit_what')) + '</th><th>' + esc(AT('audit_from')) + '</th><th>' + esc(AT('audit_to')) + '</th></tr></thead><tbody>'
            + d.history.map(h => {
                const by = esc(h.by || AT('audit_by_nobody')) + (h.source === 'api' ? '<span class="asv-small">' + esc(AT('audit_api')) + '</span>' : '');
                if (h.field === 'created' || h.field === 'deleted') {
                    return '<tr><td>' + esc(when(h.when)) + '</td><td>' + by + '</td><td colspan="3"><strong>' + esc(AT('audit_' + h.field)) + '</strong></td></tr>';
                }
                return '<tr><td>' + esc(when(h.when)) + '</td><td>' + by + '</td><td>' + esc((AUDIT_LABEL[h.field] || (() => h.field))())
                    + '</td><td>' + auditValue(h.field, h.old) + '</td><td>' + auditValue(h.field, h.new) + '</td></tr>';
            }).join('') + '</tbody></table>';
    }

    let lastMembers = null;   // the members GET, kept so the search and filter redraw without asking again

    async function refreshMembers() {
        if (!membersOf) return;
        let d;
        try { d = await getJson(API + '?action=members&id=' + membersOf); } catch (e) { d = { success: false }; }
        if (!d.success) { $('asMembersPane').innerHTML = '<p class="asv-note bad">' + esc(d.error || T('load_failed')) + '</p>'; return; }
        lastMembers = d;
        paintServicePanes();
    }

    /** The three tabs from the last members GET; the Members tab follows its search box and state filter. */
    function paintServicePanes() {
        const d = lastMembers;
        if (!d) return;
        const current = d.grants.filter(g => g.state !== 'removed');
        const past = d.grants.filter(g => g.state === 'removed');
        const A = k => window.t('access.service.' + k);
        $('asTabMembersN').textContent = current.length;
        $('asTabChangesN').textContent = d.changes.length;
        $('asTabHistoryN').textContent = past.length;

        // Members - searchable, filterable by state.
        const q = ($('asMemberSearch').value || '').trim().toLowerCase();
        const st = $('asMemberState').value;
        // The changes still needing someone: failed, or waiting on a task.
        const lastChange = {};
        d.changes.forEach(c => { if (!(c.grant_id in lastChange)) lastChange[c.grant_id] = c; });
        const shown = current.filter(g => (!q || (g.name + ' ' + (g.email || '')).toLowerCase().includes(q))
            && (!st || (st === 'pending' ? (g.state === 'adding' || g.state === 'removing') : g.state === st)));
        $('asMembersTable').innerHTML = shown.length ? '<table class="asv-table"><thead><tr><th>' + esc(T('c_person')) + '</th><th>' + esc(T('c_since')) + '</th><th>'
            + esc(T('c_why')) + '</th><th>' + esc(T('c_state')) + '</th><th></th></tr></thead><tbody>'
            + shown.map(g => {
                const lc = lastChange[g.id];
                return '<tr><td>' + esc(g.name) + (g.person_left ? '<span class="asv-left">' + esc(T('left')) + '</span>' : '') + '<span class="asv-small">' + esc(g.email || '') + '</span></td>'
                    + '<td>' + esc(g.granted ? when(g.granted) : '-') + '</td>'   // only once the access was actually given
                    + '<td>' + whyHtml(g) + '</td>'
                    + '<td>' + statePill(g.state, lc ? lc.action : '')
                        + (g.ends ? '<span class="asv-small">' + esc(window.t('access.service.ends_on', { date: day(g.ends) })) + '</span>' : '') + '</td>'
                    + '<td class="asv-act">' + (!canMem(svcById(membersOf)) ? '' : (g.state === 'active' || g.state === 'adding'
                        ? '<button class="btn btn-secondary btn-sm" onclick="AccessServices.openEnd(' + g.id + ')">' + esc(A('ends_btn')) + '</button> ' : '')
                        // 'policy' too (stage 4): someone still waiting for the policy can be taken off - it just closes.
                        + (g.state === 'active' || g.state === 'failed' || g.state === 'policy'
                        ? '<button class="btn btn-secondary btn-sm" onclick="AccessServices.openRemove(' + g.id + ')">' + esc(T('m_remove')) + '</button>' : '')) + '</td></tr>';
            }).join('') + '</tbody></table>'
            : '<p class="asv-small">' + esc(current.length ? A('no_match') : T('m_none')) + '</p>';

        // Changes.
        $('asChangesPane').innerHTML = d.changes.length ? '<table class="asv-table"><thead><tr><th>' + esc(T('c_when')) + '</th><th>' + esc(T('c_change')) + '</th><th>'
            + esc(T('c_state')) + '</th><th>' + esc(T('c_message')) + '</th><th></th></tr></thead><tbody>'
            + d.changes.map(c => {
                const verb = T(c.action === 'add' ? 'ch_add' : 'ch_remove', { person: c.person || '?', group: c.group || '?' });
                const how = T(METHOD_LABEL[c.method] || 'method_manual');
                let acts = '';
                if (!canMem(svcById(membersOf))) { /* GH #566: read only */ } else if (c.state === 'failed') acts += '<button class="btn btn-primary btn-sm" onclick="AccessServices.changeAct(' + c.id + ',\'retry\')">' + esc(T('retry')) + '</button>';
                if (c.state === 'failed' || c.state === 'waiting') {
                    acts += '<button class="btn btn-secondary btn-sm" onclick="AccessServices.changeAct(' + c.id + ',\'done\')" title="' + esc(T('mark_done_title')) + '">' + esc(T('mark_done')) + '</button>';
                    acts += '<button class="btn btn-secondary btn-sm" onclick="AccessServices.changeAct(' + c.id + ',\'cancel\')">' + esc(T('cancel_change')) + '</button>';
                }
                const task = c.task_id ? ' <a href="' + ROOT + 'tasks/?task=' + c.task_id + '">' + esc(T('task_n', { n: c.task_id })) + '</a>' : '';
                const req = c.submission_id ? '<span class="asv-small">' + requestLink(c.submission_id, c.request_form_id)
                    + (c.approved_by ? ', ' + esc(T('approved_by', { name: c.approved_by })) : '') + '</span>' : '';
                return '<tr><td>' + esc(when(c.created)) + '<span class="asv-small">' + esc(c.by ? T('by', { name: c.by }) : '') + '</span></td>'
                    + '<td>' + esc(verb) + '<span class="asv-small">' + esc(how) + '</span>' + req + '</td>'
                    + '<td>' + statePill(c.state, c.action) + '</td>'
                    + '<td><div class="asv-msg">' + esc(c.message || '') + task + '</div>'
                    + (c.response ? '<details><summary class="asv-small">' + esc(T('raw_reply', { code: c.http_status || '' })) + '</summary><div class="asv-raw">' + esc(c.response) + '</div></details>' : '') + '</td>'
                    + '<td class="asv-act">' + acts + '</td></tr>';
            }).join('') + '</tbody></table>'
            : '<p class="asv-small">' + esc(T('m_no_changes')) + '</p>';

        // Who had it before.
        $('asHistoryPane').innerHTML = past.length ? '<table class="asv-table"><thead><tr><th>'
            + esc(T('c_person')) + '</th><th>' + esc(T('c_had')) + '</th><th>' + esc(T('c_removed_why')) + '</th></tr></thead><tbody>'
            + past.map(g => '<tr><td>' + esc(g.name) + '<span class="asv-small">' + esc(g.email || '') + '</span></td>'
                + '<td>' + esc(T('from_to', { from: when(g.granted || g.created), to: when(g.removed) })) + '<span class="asv-small">' + whyHtml(g) + '</span></td>'
                + '<td>' + esc(g.removal_source === 'directory' ? T('removed_in_directory') : (g.removed_reason || '')) + (g.removed_by ? '<span class="asv-small">' + esc(T('by', { name: g.removed_by })) + '</span>' : '') + '</td></tr>').join('')
            + '</tbody></table>'
            : '<p class="asv-small">' + esc(A('no_history')) + '</p>';
    }

    async function addPerson() {
        if (!addPick.value) { showToast(T('pick_person_first'), 'error'); return; }
        const btn = $('asAddBtn');
        btn.disabled = true;
        try {
            const until = $('asAddUntil') ? $('asAddUntil').value : '';
            // GH #574: an emergency add needs its reason.
            const emergency = $('asAddReason') && !$('asAddReason').hidden;
            if (emergency && !$('asAddReason').value.trim()) { showToast(window.t('access.service.emergency_reason_needed'), 'error'); $('asAddReason').focus(); return; }
            const d = await post({ action: 'grant', service_id: membersOf, user_id: +addPick.value, until,
                                   ...(emergency ? { emergency: 1, reason: $('asAddReason').value.trim() } : {}) });
            if (!d.success) { showToast(d.error, 'error'); return; }
            showToast(d.already ? T('already') : (d.ok ? (d.state === 'active' ? T('added') : (d.state === 'policy' ? window.t('access.service.add_policy') : T('add_waiting'))) : T('add_failed')), d.ok ? 'success' : 'error');
            addPick.set(null);
            if ($('asAddUntil')) $('asAddUntil').value = '';
            if ($('asAddReason')) $('asAddReason').value = '';
            await refreshMembers();
        } finally {
            btn.disabled = false;
        }
    }

    function openRemove(grantId) {
        removing = grantId;
        $('asRemoveTitle').textContent = T('r_title');
        $('asRemoveReason').value = '';
        $('asRemoveModal').classList.add('active');
        $('asRemoveReason').focus();
    }
    function closeRemove() { $('asRemoveModal').classList.remove('active'); removing = 0; }

    // ── When one person's access ends (stage 4) ──
    let ending = 0;
    function openEnd(grantId) {
        const g = ((lastMembers && lastMembers.grants) || []).find(x => x.id === grantId);
        if (!g) return;
        ending = grantId;
        $('asEndTitle').textContent = window.t('access.service.ends_title', { name: g.name });
        $('asEndDate').value = g.ends || '';
        $('asEndModal').classList.add('active');
        $('asEndDate').focus();
    }
    function closeEnd() { $('asEndModal').classList.remove('active'); ending = 0; }
    async function saveEnd(never) {
        if (!ending) return;
        const until = never ? '' : $('asEndDate').value;
        if (!never && !until) { showToast(window.t('access.service.ends_pick'), 'error'); return; }
        const d = await post({ action: 'set_end', grant_id: ending, until });
        if (!d.success) { showToast(d.error, 'error'); return; }
        showToast(window.t('access.service.ends_saved'), 'success');
        closeEnd();
        await refreshMembers();
    }

    async function confirmRemove() {
        const reason = $('asRemoveReason').value.trim();
        if (!reason) { showToast(T('r_need_reason'), 'error'); $('asRemoveReason').focus(); return; }
        const btn = $('asRemoveBtn');
        btn.disabled = true;
        try {
            const d = await post({ action: 'remove', grant_id: removing, reason });
            if (!d.success) { showToast(d.error, 'error'); return; }
            showToast(d.ok ? (d.state === 'removed' ? T('removed') : T('remove_waiting')) : T('remove_failed'), d.ok ? 'success' : 'error');
            closeRemove();
            await refreshMembers();
        } finally {
            btn.disabled = false;
        }
    }

    async function changeAct(changeId, act) {
        let note = '';
        if (act === 'done') {
            if (!confirm(T('mark_done_confirm'))) return;
        } else if (act === 'cancel') {
            if (!confirm(T('cancel_confirm'))) return;
        }
        const d = await post({ action: act, change_id: changeId, note });
        if (!d.success) { showToast(d.error, 'error'); return; }
        if (act === 'retry') showToast(d.state === 'done' ? T('retry_ok') : d.state === 'waiting' ? T('add_waiting') : T('retry_failed'), d.state === 'failed' ? 'error' : 'success');
        await refreshMembers();
    }

    function init() {
        if (!$('asRows') && !$('asSvcHead')) return;
        if ($('asOwnerPick')) {   // the editor - on a service's page and the New page, not the list
            ownerPick = personPicker($('asOwnerPick'), editCompany);
            deputyPick = personPicker($('asDeputyPick'), editCompany);
            if ($('asApproverPick')) {   // GH #574: a picked person joins the chips, and the box empties again
                approverPick = personPicker($('asApproverPick'), editCompany);
                const reset = approverPick.set;
                approverPick.set = p => { if (p) addApprover('user', p.id, p.name); reset(null); };
                $('asApproverGroup').addEventListener('change', e => {
                    const o = e.target.selectedOptions[0];
                    if (e.target.value) addApprover('group', e.target.value, o ? o.textContent : '');
                    e.target.value = '';
                });
            }
        }
        document.querySelectorAll('input[name="asOwnerKind"]').forEach(r => r.addEventListener('change', paintOwnerKind));
        if (ON_PAGE) {
            membersOf = SERVICE_PAGE;
            addPick = personPicker($('asAddPick'), () => ((data && data.services || []).find(s => s.id === membersOf) || {}).tenant_id || 0);
            document.querySelectorAll('.acc-tab').forEach(b => b.addEventListener('click', () => showTab(b.dataset.tab)));
            $('asMemberSearch').addEventListener('input', paintServicePanes);
            $('asMemberState').addEventListener('change', paintServicePanes);
            const want = location.hash.slice(1);
            showTab(NEW_PAGE ? 'details' : (['members', 'changes', 'history', 'details', 'audit'].includes(want) ? want : 'members'));
            load();
            if (SERVICE_PAGE) refreshMembers();
            return;
        }
        $('asSearch').addEventListener('input', render);
        load();
    }

    return { init, load, openEdit, closeEdit, addGroup, save, remove, openMembers, addPerson, showTab,
             openRemove, closeRemove, confirmRemove, changeAct, openEnd, closeEnd, saveEnd };
})();
document.addEventListener('DOMContentLoaded', AccessServices.init);
