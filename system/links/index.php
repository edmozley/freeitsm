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
    <link rel="stylesheet" href="../../assets/css/theme.css?v=32">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
    <style>
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }
        .lnk-container { height: calc(100vh - 48px); overflow-y: auto; }
        .lnk-list { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); }
        .lnk-row { display: flex; align-items: center; gap: var(--space-3, 12px); padding: var(--space-3, 12px) var(--space-4, 16px); border-bottom: 1px solid var(--border-soft); }
        .lnk-row:last-child { border-bottom: none; }
        .lnk-tile { flex: 0 0 auto; width: 36px; height: 36px; border-radius: var(--radius-lg, 8px); display: flex; align-items: center; justify-content: center; color: var(--on-accent, #fff); font-weight: 700; font-size: var(--font-size-lg, 14px); }
        .lnk-tile svg { width: 20px; height: 20px; }
        .lnk-main { flex: 1 1 auto; min-width: 0; }
        .lnk-name { font-weight: 600; color: var(--text); font-size: var(--font-size-md, 13px); }
        .lnk-url { color: var(--text-muted); font-size: var(--font-size-sm, 12px); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .lnk-roles { color: var(--text-muted); font-size: var(--font-size-sm, 12px); }
        .lnk-acts { display: flex; gap: var(--space-1, 4px); flex: 0 0 auto; }
        .lnk-acts button { background: var(--surface); border: 1px solid var(--border); color: var(--text); border-radius: var(--radius-md, 6px); padding: var(--space-1, 4px) var(--space-2, 8px); cursor: pointer; font-size: var(--font-size-md, 13px); }
        .lnk-acts button:disabled { opacity: .4; cursor: default; }
        .lnk-empty { padding: var(--space-6, 24px); text-align: center; color: var(--text-muted); font-size: var(--font-size-md, 13px); line-height: 1.6; }
        .lnk-bar { display: flex; justify-content: flex-end; margin-bottom: var(--space-3, 12px); }
        .lnk-icons { display: grid; grid-template-columns: repeat(auto-fill, minmax(40px, 1fr)); gap: var(--space-1, 4px); }
        .lnk-icons button, .lnk-colours button { border: 2px solid transparent; border-radius: var(--radius-md, 6px); cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .lnk-icons button { background: var(--surface-hover); color: var(--text); height: 40px; }
        .lnk-icons button svg { width: 20px; height: 20px; }
        .lnk-icons button[aria-pressed="true"], .lnk-colours button[aria-pressed="true"] { border-color: var(--accent); box-shadow: 0 0 0 2px var(--accent-soft, var(--border)); }
        .lnk-icons .lnk-letter { font-weight: 700; font-size: var(--font-size-md, 13px); }
        .lnk-colours { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); }
        .lnk-colours button { width: 32px; height: 32px; }
        .lnk-role-list { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px) var(--space-4, 16px); }
        .lnk-role-list label { display: flex; gap: var(--space-1, 4px); align-items: center; font-weight: 400 !important; margin: 0 !important; }
        .lnk-hint { color: var(--text-muted); font-size: var(--font-size-sm, 12px); margin-top: var(--space-1, 4px); }
        .lnk-error { color: var(--danger-text); font-size: var(--font-size-md, 13px); margin-top: var(--space-2, 8px); }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=196">
</head>
<body data-mobile-module="system" data-mobile-page="links">
    <?php include '../includes/header.php'; ?>

    <div class="lnk-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo $h('heading'); ?></h1>
            <p class="sys-subtitle"><?php echo $h('intro'); ?></p>
            <p class="sys-subtitle" id="lnkCompany" hidden></p>
        </div></div>

        <div class="lnk-bar"><button type="button" class="btn btn-primary" id="lnkAdd"><?php echo htmlspecialchars(t('common.add')); ?></button></div>
        <div class="lnk-list" id="lnkList"><div class="lnk-empty">...</div></div>
    </div>

    <div class="modal" id="lnkModal" role="dialog" aria-modal="true" aria-labelledby="lnkModalTitle">
        <div class="modal-content" style="max-width: 560px;">
            <div class="modal-header" id="lnkModalTitle"></div>
            <div class="modal-body">
                <div class="form-group"><label for="lnkName"><?php echo $h('name'); ?></label><input type="text" id="lnkName" maxlength="100" autocomplete="off"></div>
                <div class="form-group"><label for="lnkUrl"><?php echo $h('url'); ?></label><input type="text" id="lnkUrl" maxlength="500" autocomplete="off" placeholder="https://"><div class="lnk-hint"><?php echo $h('url_hint'); ?></div></div>
                <div class="form-group"><label><?php echo $h('icon'); ?></label><div class="lnk-icons" id="lnkIcons"></div><div class="lnk-hint"><?php echo $h('icon_hint'); ?></div></div>
                <div class="form-group"><label><?php echo $h('colour'); ?></label><div class="lnk-colours" id="lnkColours"></div></div>
                <div class="form-group"><label><?php echo $h('roles'); ?></label><div class="lnk-role-list" id="lnkRoles"></div><div class="lnk-hint"><?php echo $h('roles_hint'); ?></div></div>
                <div class="lnk-error" id="lnkError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="lnkDelete" style="margin-right:auto" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
                <button type="button" class="btn btn-secondary" id="lnkCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="lnkSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <script>
    (function () {
        'use strict';
        const API = '../../api/system/app_links.php';
        const T = (k, p) => window.t('system.links.' + k, p);
        const $ = id => document.getElementById(id);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let data = { links: [], icons: {}, colours: [], roles: [] };
        let editing = null, icon = '', colour = 'slate';

        const grad = key => { const c = (data.colours.find(x => x.key === key) || data.colours[data.colours.length - 1] || { gradient: ['', ''] }).gradient; return 'linear-gradient(135deg, ' + c[0] + ', ' + c[1] + ')'; };
        /** A link's tile: its icon, or its first letter - the same drawing the waffle menu uses. */
        const tile = (l, cls) => '<span class="' + cls + '" style="background:' + esc(grad(l.colour)) + '">'
            + (l.icon && data.icons[l.icon] ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + data.icons[l.icon] + '</svg>' : esc((l.name || '?').trim().charAt(0).toUpperCase())) + '</span>';

        async function call(body) {
            const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(x => x.json());
            if (!r.success) throw new Error(r.error || T('save_failed'));
            data.links = r.links;
            draw();
            return r;
        }

        function draw() {
            const roleName = id => (data.roles.find(r => +r.id === id) || {}).name || ('#' + id);
            $('lnkList').innerHTML = !data.links.length ? '<div class="lnk-empty">' + esc(T('none')) + '</div>'
                : data.links.map((l, i) => '<div class="lnk-row">' + tile(l, 'lnk-tile')
                    + '<div class="lnk-main"><div class="lnk-name">' + esc(l.name) + '</div><div class="lnk-url">' + esc(l.url) + '</div>'
                    + '<div class="lnk-roles">' + esc(l.roles.length ? T('only_roles', { roles: l.roles.map(roleName).join(', ') }) : T('everyone')) + '</div></div>'
                    + '<div class="lnk-acts">'
                    + '<button type="button" data-up="' + i + '"' + (i === 0 ? ' disabled' : '') + ' aria-label="' + esc(T('move_up')) + '" title="' + esc(T('move_up')) + '">&uarr;</button>'
                    + '<button type="button" data-down="' + i + '"' + (i === data.links.length - 1 ? ' disabled' : '') + ' aria-label="' + esc(T('move_down')) + '" title="' + esc(T('move_down')) + '">&darr;</button>'
                    + '<button type="button" data-edit="' + l.id + '">' + esc(window.t('common.edit')) + '</button></div></div>').join('');
            $('lnkList').querySelectorAll('[data-edit]').forEach(b => b.onclick = () => open(data.links.find(l => l.id === +b.dataset.edit)));
            const move = (i, d) => { const ids = data.links.map(l => l.id); [ids[i], ids[i + d]] = [ids[i + d], ids[i]]; call({ action: 'order', ids }).catch(e => alert(e.message)); };
            $('lnkList').querySelectorAll('[data-up]').forEach(b => b.onclick = () => move(+b.dataset.up, -1));
            $('lnkList').querySelectorAll('[data-down]').forEach(b => b.onclick = () => move(+b.dataset.down, 1));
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
            $('lnkDelete').hidden = !l;
            $('lnkError').hidden = true;
            pickers();
            $('lnkModal').classList.add('active');
            setTimeout(() => $('lnkName').focus(), 50);
        }
        const close = () => $('lnkModal').classList.remove('active');

        $('lnkName').addEventListener('input', () => { if (icon === '') pickers(); });
        $('lnkAdd').onclick = () => open(null);
        $('lnkCancel').onclick = close;
        $('lnkModal').addEventListener('mousedown', e => { if (e.target === $('lnkModal')) close(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('lnkModal').classList.contains('active')) close(); });
        $('lnkSave').onclick = async () => {
            $('lnkSave').disabled = true;
            try {
                await call({ action: 'save', id: editing ? editing.id : null, name: $('lnkName').value, url: $('lnkUrl').value.trim(), icon, colour,
                             roles: Array.from(document.querySelectorAll('input[name=lnkRole]:checked')).map(b => +b.value) });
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
    <script src="../../assets/js/mobile.js?v=87"></script>
</body>
</html>
