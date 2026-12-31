<?php
/**
 * System - Links (GH #591): the app launcher's Links tab.
 *
 * The other tools the team uses every day - password manager, tenant admin portals, remote
 * access, monitoring - each with a name, a web address, an icon from the built-in set (drawn
 * like the module icons) and a tile colour, in the order set here, optionally only for some
 * roles. Until the first one is added the waffle menu has no Links tab. Per company: the list
 * is the company chosen in the company switcher. Rules in includes/app_links.php; saved through
 * api/system/app_links.php.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'links';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
requireModuleAccess('system');
$h = fn(string $k, array $p = []) => htmlspecialchars(t('system.links.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.links.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/app-links.css?v=1">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .lnk-container { height: calc(100vh - 48px); overflow-y: auto; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="system" data-mobile-page="links">
    <?php include '../includes/header.php'; ?>

    <div class="lnk-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
            <p class="sys-subtitle" id="lnkCompany" hidden></p>
        </div></div>

        <div class="lnk-bar">
            <?php /* Discussion #599 stage 2: links of your own on or off, and the history of changes. */ ?>
            <label class="lnk-switch" id="lnkPersonalWrap" style="margin-right:auto" hidden><input type="checkbox" id="lnkPersonal"> <?php echo $h('personal_switch'); ?></label>
            <button type="button" class="btn btn-secondary" id="lnkHistory" hidden><?php echo $h('history'); ?></button>
            <button type="button" class="btn btn-secondary" id="lnkAddGroup" hidden><?php echo $h('add_group'); ?></button>
            <button type="button" class="btn btn-primary" id="lnkAdd"><?php echo htmlspecialchars(t('common.add')); ?></button>
        </div>
        <div class="lnk-list" id="lnkList"><div class="lnk-empty">...</div></div>
    </div>

    <div class="modal" id="lnkModal" role="dialog" aria-modal="true" aria-labelledby="lnkModalTitle">
        <div class="modal-content" style="max-width: 560px;">
            <div class="modal-header" id="lnkModalTitle"></div>
            <div class="modal-body">
                <div class="form-group"><label for="lnkName"><?php echo $h('name'); ?></label><input type="text" id="lnkName" maxlength="100" autocomplete="off"></div>
                <div class="form-group"><label for="lnkUrl"><?php echo $h('url'); ?></label><input type="text" id="lnkUrl" maxlength="500" autocomplete="off" placeholder="https://"><div class="lnk-hint"><?php echo $h('url_hint'); ?></div></div>
                <?php /* Discussion #599: these show once Database Verification has added them (data.grouped). */ ?>
                <div class="form-group lnk-v2" hidden><label for="lnkDesc"><?php echo $h('description'); ?></label><input type="text" id="lnkDesc" maxlength="255" autocomplete="off"><div class="lnk-hint"><?php echo $h('description_hint'); ?></div></div>
                <div class="form-group lnk-v2" hidden><label for="lnkGroup"><?php echo $h('group'); ?></label><select id="lnkGroup"></select></div>
                <div class="form-group lnk-v2" hidden><label><?php echo $h('audience'); ?></label>
                    <div class="lnk-radios">
                        <label><input type="radio" name="lnkAud" value="analysts"> <?php echo $h('aud_analysts'); ?></label>
                        <label><input type="radio" name="lnkAud" value="portal"> <?php echo $h('aud_portal'); ?></label>
                        <label><input type="radio" name="lnkAud" value="both"> <?php echo $h('aud_both'); ?></label>
                    </div>
                    <div class="lnk-hint"><?php echo $h('audience_hint'); ?></div>
                </div>
                <div class="form-group"><label><?php echo $h('icon'); ?></label><div class="lnk-icons" id="lnkIcons"></div><div class="lnk-hint"><?php echo $h('icon_hint'); ?></div></div>
                <div class="form-group"><label><?php echo $h('colour'); ?></label><div class="lnk-colours" id="lnkColours"></div></div>
                <div class="form-group" id="lnkRolesGroup"><label><?php echo $h('roles'); ?></label><div class="lnk-role-list" id="lnkRoles"></div><div class="lnk-hint"><?php echo $h('roles_hint'); ?></div></div>
                <div class="form-group" id="lnkLocGroup" hidden><label><?php echo $h('locations'); ?></label><div class="lnk-role-list lnk-scroll" id="lnkLocs"></div><div class="lnk-hint"><?php echo $h('locations_hint'); ?></div></div>
                <div class="form-group" id="lnkDepGroup" hidden><label><?php echo $h('departments'); ?></label><div class="lnk-role-list lnk-scroll" id="lnkDeps"></div><div class="lnk-hint"><?php echo $h('departments_hint'); ?></div></div>
                <div class="lnk-error" id="lnkError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="lnkDelete" style="margin-right:auto" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
                <button type="button" class="btn btn-secondary" id="lnkCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="lnkSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <?php /* Discussion #599: name a group. */ ?>
    <div class="modal" id="lnkGroupModal" role="dialog" aria-modal="true" aria-labelledby="lnkGroupTitle">
        <div class="modal-content" style="max-width: 440px;">
            <div class="modal-header" id="lnkGroupTitle"></div>
            <div class="modal-body">
                <div class="form-group"><label for="lnkGroupName"><?php echo $h('group_name'); ?></label><input type="text" id="lnkGroupName" maxlength="100" autocomplete="off"></div>
                <div class="form-group" id="lnkEditorsGroup" hidden><label><?php echo $h('editors'); ?></label><div class="lnk-role-list lnk-scroll" id="lnkEditors"></div><div class="lnk-hint"><?php echo $h('editors_hint'); ?></div></div>
                <div class="lnk-error" id="lnkGroupError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="lnkGroupDelete" style="margin-right:auto" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
                <button type="button" class="btn btn-secondary" id="lnkGroupCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="lnkGroupSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <?php /* Discussion #599 stage 2: who changed what. */ ?>
    <div class="modal" id="lnkHistoryModal" role="dialog" aria-modal="true" aria-labelledby="lnkHistoryTitle">
        <div class="modal-content" style="max-width: 520px;">
            <div class="modal-header" id="lnkHistoryTitle"><?php echo $h('history'); ?></div>
            <div class="modal-body"><ul class="lnk-history" id="lnkHistoryList"></ul></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" id="lnkHistoryClose"><?php echo htmlspecialchars(t('common.close')); ?></button></div>
        </div>
    </div>

    <script>
    (function () {
        'use strict';
        const API = '../../api/system/app_links.php';
        const T = (k, p) => window.t('system.links.' + k, p);
        const $ = id => document.getElementById(id);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let data = { links: [], icons: {}, colours: [], roles: [], groups: [], locations: [], departments: [], grouped: false, stage2: false, editors: {}, analysts: [] };
        let editing = null, icon = '', colour = 'slate';

        const grad = key => { const c = (data.colours.find(x => x.key === key) || data.colours[data.colours.length - 1] || { gradient: ['', ''] }).gradient; return 'linear-gradient(135deg, ' + c[0] + ', ' + c[1] + ')'; };
        /** A link's tile: its icon, or its first letter - the same drawing the waffle menu uses. */
        const tile = (l, cls) => '<span class="' + cls + '" style="background:' + esc(grad(l.colour)) + '">'
            + (l.icon && data.icons[l.icon] ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + data.icons[l.icon] + '</svg>' : esc((l.name || '?').trim().charAt(0).toUpperCase())) + '</span>';

        async function call(body) {
            const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(x => x.json());
            if (!r.success) throw new Error(r.error || T('save_failed'));
            data.links = r.links;
            if (r.groups) data.groups = r.groups;
            draw();
            return r;
        }

        /** One link's row - its tile, name, audience, description, who sees it, and its buttons. */
        function rowHtml(l, pos, count) {
            const roleName = id => (data.roles.find(r => +r.id === id) || {}).name || ('#' + id);
            const locName = id => (data.locations.find(x => +x.id === id) || {}).path || ('#' + id);
            const who = [];
            if (l.audience !== 'portal') who.push(l.roles.length ? T('only_roles', { roles: l.roles.map(roleName).join(', ') }) : T('everyone'));
            if (l.audience !== 'analysts') {
                const t = l.locations.map(locName).concat(l.departments);
                who.push(T('portal_who', { who: t.length ? t.join(', ') : T('portal_everyone') }));
            }
            return '<div class="lnk-row">' + tile(l, 'lnk-tile')
                + '<div class="lnk-main"><div class="lnk-name">' + esc(l.name)
                + (data.grouped ? '<span class="lnk-aud">' + esc(T('aud_' + l.audience)) + '</span>' : '') + '</div>'
                + (l.description ? '<div class="lnk-desc">' + esc(l.description) + '</div>' : '')
                + '<div class="lnk-url">' + esc(l.url) + '</div>'
                + '<div class="lnk-roles">' + esc(who.join(' · ')) + '</div></div>'
                + '<div class="lnk-acts">'
                + '<button type="button" data-up="' + l.id + '"' + (pos === 0 ? ' disabled' : '') + ' aria-label="' + esc(T('move_up')) + '" title="' + esc(T('move_up')) + '">&uarr;</button>'
                + '<button type="button" data-down="' + l.id + '"' + (pos === count - 1 ? ' disabled' : '') + ' aria-label="' + esc(T('move_down')) + '" title="' + esc(T('move_down')) + '">&darr;</button>'
                + '<button type="button" data-edit="' + l.id + '">' + esc(window.t('common.edit')) + '</button></div></div>';
        }

        /**
         * The list: ungrouped links first, then each group under its heading (discussion #599).
         * Links move up and down within their own group; groups move as a whole.
         */
        function draw() {
            $('lnkAddGroup').hidden = !data.grouped;
            $('lnkPersonalWrap').hidden = $('lnkHistory').hidden = !data.stage2;
            $('lnkPersonal').checked = !!data.personal_on;
            const editorNames = g => (data.editors[g.id] || []).map(id => (data.analysts.find(a => +a.id === id) || {}).name).filter(Boolean);
            const groups = data.grouped ? data.groups : [];
            const sections = [{ id: null, name: groups.length ? T('ungrouped') : '' }].concat(groups);
            const inSection = g => data.links.filter(l => (l.group_id || null) === g.id);
            if (!data.links.length && !groups.length) { $('lnkList').innerHTML = '<div class="lnk-empty">' + esc(T('none')) + '</div>'; return; }
            $('lnkList').innerHTML = sections.map((g, gi) => {
                const ls = inSection(g);
                if (g.id === null && !ls.length) return '';
                const head = g.id === null ? (g.name ? '<div class="lnk-group-head"><span class="lnk-group-name">' + esc(g.name) + '</span></div>' : '')
                    : '<div class="lnk-group-head"><span class="lnk-group-name">' + esc(g.name)
                    + (editorNames(g).length ? '<span class="lnk-note"> - ' + esc(T('looked_after_by', { names: editorNames(g).join(', ') })) + '</span>' : '') + '</span><div class="lnk-acts">'
                    + '<button type="button" data-gup="' + g.id + '"' + (gi === 1 ? ' disabled' : '') + ' aria-label="' + esc(T('move_up')) + '" title="' + esc(T('move_up')) + '">&uarr;</button>'
                    + '<button type="button" data-gdown="' + g.id + '"' + (gi === sections.length - 1 ? ' disabled' : '') + ' aria-label="' + esc(T('move_down')) + '" title="' + esc(T('move_down')) + '">&darr;</button>'
                    + '<button type="button" data-gedit="' + g.id + '">' + esc(window.t('common.edit')) + '</button></div></div>';
                return head + (ls.length ? ls.map((l, i) => rowHtml(l, i, ls.length)).join('') : '<div class="lnk-group-empty">' + esc(T('group_empty')) + '</div>');
            }).join('');
            $('lnkList').querySelectorAll('[data-edit]').forEach(b => b.onclick = () => open(data.links.find(l => l.id === +b.dataset.edit)));
            // Order is one list for the company: swap the link with its neighbour IN ITS GROUP, then send all ids in display order.
            const move = (id, d) => {
                const l = data.links.find(x => x.id === id);
                const ls = data.links.filter(x => (x.group_id || null) === (l.group_id || null));
                const i = ls.indexOf(l), other = ls[i + d];
                if (!other) return;
                const ids = data.links.map(x => x.id);
                const a = ids.indexOf(l.id), b = ids.indexOf(other.id);
                [ids[a], ids[b]] = [ids[b], ids[a]];
                call({ action: 'order', ids }).catch(e => alert(e.message));
            };
            $('lnkList').querySelectorAll('[data-up]').forEach(b => b.onclick = () => move(+b.dataset.up, -1));
            $('lnkList').querySelectorAll('[data-down]').forEach(b => b.onclick = () => move(+b.dataset.down, 1));
            const gmove = (id, d) => {
                const ids = data.groups.map(g => g.id), i = ids.indexOf(id);
                if (i + d < 0 || i + d >= ids.length) return;
                [ids[i], ids[i + d]] = [ids[i + d], ids[i]];
                call({ action: 'group_order', ids }).catch(e => alert(e.message));
            };
            $('lnkList').querySelectorAll('[data-gup]').forEach(b => b.onclick = () => gmove(+b.dataset.gup, -1));
            $('lnkList').querySelectorAll('[data-gdown]').forEach(b => b.onclick = () => gmove(+b.dataset.gdown, 1));
            $('lnkList').querySelectorAll('[data-gedit]').forEach(b => b.onclick = () => openGroup(data.groups.find(g => g.id === +b.dataset.gedit)));
        }

        function pickers() {
            const name = $('lnkName').value || '?';
            $('lnkIcons').innerHTML = '<button type="button" data-icon="" aria-pressed="' + (icon === '') + '" title="' + esc(T('icon_letter')) + '" aria-label="' + esc(T('icon_letter')) + '"><span class="lnk-letter">' + esc(name.trim().charAt(0).toUpperCase() || '?') + '</span></button>'
                + Object.keys(data.icons).map(k => '<button type="button" data-icon="' + k + '" aria-pressed="' + (icon === k) + '" title="' + esc(k) + '" aria-label="' + esc(k) + '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + data.icons[k] + '</svg></button>').join('');
            $('lnkIcons').querySelectorAll('[data-icon]').forEach(b => b.onclick = () => { icon = b.dataset.icon; pickers(); });
            $('lnkColours').innerHTML = data.colours.map(c => '<button type="button" data-colour="' + c.key + '" aria-pressed="' + (colour === c.key) + '" title="' + esc(T('colour_' + c.key)) + '" aria-label="' + esc(T('colour_' + c.key)) + '" style="background:' + esc(grad(c.key)) + '"></button>').join('');
            $('lnkColours').querySelectorAll('[data-colour]').forEach(b => b.onclick = () => { colour = b.dataset.colour; pickers(); });
        }

        function open(l) {
            editing = l || null;
            icon = l ? (l.icon || '') : 'link';
            colour = l ? l.colour : 'blue';
            $('lnkModalTitle').textContent = T(l ? 'edit_title' : 'add_title');
            $('lnkName').value = l ? l.name : '';
            $('lnkUrl').value = l ? l.url : '';
            $('lnkRoles').innerHTML = data.roles.length ? data.roles.map(r => '<label><input type="checkbox" name="lnkRole" value="' + r.id + '"' + (l && l.roles.includes(+r.id) ? ' checked' : '') + '> ' + esc(r.name) + '</label>').join('') : '<span class="lnk-hint">' + esc(T('no_roles')) + '</span>';
            // Discussion #599: description, group, audience and the portal's locations and departments.
            document.querySelectorAll('.lnk-v2').forEach(el => el.hidden = !data.grouped);
            $('lnkDesc').value = l ? (l.description || '') : '';
            $('lnkGroup').innerHTML = '<option value="">' + esc(T('ungrouped')) + '</option>' + data.groups.map(g => '<option value="' + g.id + '"' + (l && l.group_id === g.id ? ' selected' : '') + '>' + esc(g.name) + '</option>').join('');
            const aud = l ? l.audience : 'analysts';
            document.querySelectorAll('input[name=lnkAud]').forEach(r => r.checked = r.value === aud);
            $('lnkLocs').innerHTML = data.locations.length ? data.locations.map(x => '<label><input type="checkbox" name="lnkLoc" value="' + x.id + '"' + (l && l.locations.includes(+x.id) ? ' checked' : '') + '> ' + esc(x.path) + '</label>').join('') : '<span class="lnk-hint">' + esc(T('no_locations')) + '</span>';
            $('lnkDeps').innerHTML = data.departments.length ? data.departments.map(d => '<label><input type="checkbox" name="lnkDep" value="' + esc(d) + '"' + (l && l.departments.some(x => x.toLowerCase() === d.toLowerCase()) ? ' checked' : '') + '> ' + esc(d) + '</label>').join('') : '<span class="lnk-hint">' + esc(T('no_departments')) + '</span>';
            showAudience();
            $('lnkDelete').hidden = !l;
            $('lnkError').hidden = true;
            pickers();
            $('lnkModal').classList.add('active');
            setTimeout(() => $('lnkName').focus(), 50);
        }
        const close = () => $('lnkModal').classList.remove('active');

        /** Roles are for the launcher, locations and departments for the portal - show the ones that apply. */
        function showAudience() {
            const a = (document.querySelector('input[name=lnkAud]:checked') || {}).value || 'analysts';
            $('lnkRolesGroup').hidden = data.grouped && a === 'portal';
            $('lnkLocGroup').hidden = !data.grouped || a === 'analysts';
            $('lnkDepGroup').hidden = !data.grouped || a === 'analysts';
        }
        document.querySelectorAll('input[name=lnkAud]').forEach(r => r.addEventListener('change', showAudience));

        /** The group dialog - add (g null) or rename / delete. */
        let editingGroup = null;
        function openGroup(g) {
            editingGroup = g || null;
            $('lnkGroupTitle').textContent = T(g ? 'group_edit_title' : 'group_add_title');
            $('lnkGroupName').value = g ? g.name : '';
            // Stage 2: editors - analysts who look after this group's links from Preferences -> Links.
            $('lnkEditorsGroup').hidden = !(g && data.stage2);
            const mine = g ? (data.editors[g.id] || []) : [];
            $('lnkEditors').innerHTML = data.analysts.map(a => '<label><input type="checkbox" name="lnkEditor" value="' + a.id + '"' + (mine.includes(+a.id) ? ' checked' : '') + '> ' + esc(a.name) + '</label>').join('');
            $('lnkGroupDelete').hidden = !g;
            $('lnkGroupError').hidden = true;
            $('lnkGroupModal').classList.add('active');
            setTimeout(() => $('lnkGroupName').focus(), 50);
        }
        const closeGroup = () => $('lnkGroupModal').classList.remove('active');
        $('lnkAddGroup').onclick = () => openGroup(null);
        $('lnkGroupCancel').onclick = closeGroup;
        $('lnkGroupModal').addEventListener('mousedown', e => { if (e.target === $('lnkGroupModal')) closeGroup(); });
        $('lnkGroupSave').onclick = async () => {
            $('lnkGroupSave').disabled = true;
            try {
                await call({ action: 'group_save', id: editingGroup ? editingGroup.id : null, name: $('lnkGroupName').value });
                if (editingGroup && data.stage2) {
                    const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'group_editors', id: editingGroup.id, editors: Array.from(document.querySelectorAll('input[name=lnkEditor]:checked')).map(b => +b.value) }) }).then(x => x.json());
                    if (!r.success) throw new Error(r.error || T('save_failed'));
                    data.editors = r.editors; draw();
                }
                closeGroup(); if (window.showToast) window.showToast(T('saved'));
            }
            catch (e) { $('lnkGroupError').textContent = e.message; $('lnkGroupError').hidden = false; }
            finally { $('lnkGroupSave').disabled = false; }
        };
        $('lnkGroupDelete').onclick = async () => {
            const ok = window.showConfirm ? await window.showConfirm({ title: T('group_delete_title', { name: editingGroup.name }), message: T('group_delete_body'), okLabel: window.t('common.delete'), okClass: 'danger' })
                                          : confirm(T('group_delete_title', { name: editingGroup.name }));
            if (!ok) return;
            try { await call({ action: 'group_delete', id: editingGroup.id }); closeGroup(); } catch (e) { $('lnkGroupError').textContent = e.message; $('lnkGroupError').hidden = false; }
        };

        // Stage 2: links of your own on / off (nothing is deleted when off), and the history.
        $('lnkPersonal').onchange = async () => {
            const want = $('lnkPersonal').checked;
            try {
                const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'personal', on: want }) }).then(x => x.json());
                if (!r.success) throw new Error(r.error || T('save_failed'));
                data.personal_on = r.personal_on;
                if (window.showToast) window.showToast(T('saved'));
            } catch (e) { $('lnkPersonal').checked = !want; alert(e.message); }
        };
        const HISTORY = { link_added: 'h_link_added', link_changed: 'h_link_changed', link_removed: 'h_link_removed', links_ordered: 'h_links_ordered',
                          group_added: 'h_group_added', group_renamed: 'h_group_renamed', group_removed: 'h_group_removed', groups_ordered: 'h_groups_ordered', editors_set: 'h_editors_set' };
        $('lnkHistory').onclick = async () => {
            $('lnkHistoryList').innerHTML = '<li>...</li>';
            $('lnkHistoryModal').classList.add('active');
            try {
                const r = await fetch(API + '?history=1').then(x => x.json());
                if (!r.success) throw new Error(r.error);
                $('lnkHistoryList').innerHTML = r.history.length ? r.history.map(h =>
                    '<li>' + esc(T(HISTORY[h.action] || 'h_link_changed', { name: h.name, who: h.who || T('h_someone') }))
                    + '<span class="lnk-when">' + esc(window.fmtDateTime ? fmtDateTime(h.when) : h.when) + '</span></li>').join('')
                    : '<li>' + esc(T('history_none')) + '</li>';
            } catch (e) { $('lnkHistoryList').innerHTML = '<li>' + esc(T('load_failed')) + '</li>'; }
        };
        $('lnkHistoryClose').onclick = () => $('lnkHistoryModal').classList.remove('active');
        $('lnkHistoryModal').addEventListener('mousedown', e => { if (e.target === $('lnkHistoryModal')) $('lnkHistoryModal').classList.remove('active'); });

        $('lnkName').addEventListener('input', () => { if (icon === '') pickers(); });
        $('lnkAdd').onclick = () => open(null);
        $('lnkCancel').onclick = close;
        $('lnkModal').addEventListener('mousedown', e => { if (e.target === $('lnkModal')) close(); });
        document.addEventListener('keydown', e => {
            if (e.key !== 'Escape') return;
            if ($('lnkHistoryModal').classList.contains('active')) $('lnkHistoryModal').classList.remove('active');
            else if ($('lnkGroupModal').classList.contains('active')) closeGroup(); else if ($('lnkModal').classList.contains('active')) close();
        });
        $('lnkSave').onclick = async () => {
            $('lnkSave').disabled = true;
            try {
                const picked = name => Array.from(document.querySelectorAll('input[name=' + name + ']:checked')).map(b => b.value);
                await call({ action: 'save', id: editing ? editing.id : null, name: $('lnkName').value, url: $('lnkUrl').value.trim(), icon, colour,
                             roles: picked('lnkRole').map(Number),
                             // Discussion #599 (ignored by the server before Database Verification):
                             description: $('lnkDesc').value, group_id: +$('lnkGroup').value || null,
                             audience: (document.querySelector('input[name=lnkAud]:checked') || {}).value || 'analysts',
                             locations: picked('lnkLoc').map(Number), departments: picked('lnkDep') });
                close();
                if (window.showToast) window.showToast(T('saved'));
            } catch (e) { $('lnkError').textContent = e.message; $('lnkError').hidden = false; }
            finally { $('lnkSave').disabled = false; }
        };
        $('lnkDelete').onclick = async () => {
            const ok = window.showConfirm ? await window.showConfirm({ title: T('delete_title', { name: editing.name }), message: T('delete_body'), okLabel: window.t('common.delete'), okClass: 'danger' })
                                          : confirm(T('delete_title', { name: editing.name }));
            if (!ok) return;
            try { await call({ action: 'delete', id: editing.id }); close(); } catch (e) { $('lnkError').textContent = e.message; $('lnkError').hidden = false; }
        };

        fetch(API).then(r => r.json()).then(r => {
            if (!r.success) throw new Error(r.error);
            data = r;
            if (r.company) { $('lnkCompany').textContent = T('for_company', { name: r.company }); $('lnkCompany').hidden = false; }
            if (!r.ready) { $('lnkList').innerHTML = '<div class="lnk-empty">' + esc(T('not_ready')) + '</div>'; $('lnkAdd').disabled = true; return; }
            draw();
        }).catch(() => { $('lnkList').innerHTML = '<div class="lnk-empty">' + esc(T('load_failed')) + '</div>'; });
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=103"></script>
</body>
</html>
