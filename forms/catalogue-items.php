<?php
/**
 * Forms -> Catalogue items (#598, wiki Catalogue-Items-Design, stage 1).
 *
 * The items people choose from on the portal - "27-inch monitor", "Notebook" - each
 * pointing at a form they share. Data from api/forms/catalogue_items.php; groups from
 * api/forms/audience.php?form_id=0 (as a form's own audience); pictures uploaded with
 * api/forms/upload_image.php against the item's form.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/money.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
requireModuleAccess('forms');

$current_page = 'catalogue-items';
$path_prefix = '../';
$translationNamespaces = ['common', 'forms'];
$h = fn(string $k, array $p = []) => htmlspecialchars(t('forms.items.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('forms', t('forms.items.heading'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/forms.css">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <style>
        .cit-main { padding: var(--space-6, 24px); background: var(--app-bg, #f5f5f5); }
        .cit-head { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--space-4, 16px); margin-bottom: var(--space-4, 16px); }
        .cit-head h1 { font-size: var(--font-size-3xl, 20px); margin: 0 0 var(--space-1, 4px); color: var(--text); }
        .cit-head p { margin: 0; color: var(--text-muted); font-size: var(--font-size-md, 13px); line-height: 1.5; max-width: 760px; }
        .cit-panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg, 8px); padding: var(--space-2, 8px) 0; margin-bottom: var(--space-5, 20px); overflow-x: auto; }
        .cit-panel h2 { font-size: var(--font-size-lg, 14px); margin: var(--space-2, 8px) var(--space-4, 16px); color: var(--text); }
        .cit-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .cit-table th, .cit-table td { text-align: left; padding: var(--space-2, 8px) var(--space-4, 16px); border-bottom: 1px solid var(--border-soft); vertical-align: middle; }
        .cit-table th { color: var(--text-muted); font-weight: 600; }
        .cit-table tr.cit-row { cursor: pointer; }
        .cit-table tr.cit-row:hover td { background: var(--surface-hover); }
        .cit-thumb { width: 40px; height: 40px; object-fit: cover; border-radius: var(--radius-md, 6px); border: 1px solid var(--border-soft); display: block; }
        .cit-nothumb { width: 40px; height: 40px; border-radius: var(--radius-md, 6px); background: var(--surface-2); }
        .cit-muted { color: var(--text-muted); font-size: var(--font-size-sm, 12px); }
        .cit-warn { color: var(--warning-text); font-size: var(--font-size-sm, 12px); }
        .cit-off { color: var(--text-faint); }
        .cit-empty { padding: var(--space-6, 24px) var(--space-4, 16px); color: var(--text-muted); text-align: center; }
        .btn { display: inline-flex; align-items: center; gap: var(--space-2, 8px); padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; }
        .btn[hidden] { display: none; }   /* .btn sets display, which would beat the hidden attribute */
        .btn-primary { background: var(--accent); color: var(--on-accent); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .btn-danger { background: var(--surface); color: var(--danger-text); border: 1px solid var(--border); }
        .cit-form .form-group { margin-bottom: var(--space-3, 12px); }
        .cit-form label { display: block; font-weight: 600; font-size: var(--font-size-md, 13px); margin-bottom: var(--space-1, 4px); color: var(--text); }
        .cit-form input[type=text], .cit-form input[type=number], .cit-form select, .cit-form textarea { width: 100%; box-sizing: border-box; padding: var(--space-2, 8px); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); background: var(--surface); color: var(--text); font-size: var(--font-size-md, 13px); font-family: inherit; }
        .cit-row2 { display: grid; grid-template-columns: 2fr 1fr 1fr; gap: var(--space-2, 8px); }
        .cit-groups { max-height: 160px; overflow-y: auto; border: 1px solid var(--border-soft); border-radius: var(--radius-md, 6px); padding: var(--space-1, 4px) var(--space-2, 8px); }
        .cit-groups label { display: flex; gap: var(--space-2, 8px); align-items: center; font-weight: 400; padding: var(--space-1, 4px) 0; }
        /* TRAP: the id is deliberate. inbox.css's `.modal .form-group label:not(...)x3` counts as five classes and
           beats any class selector here, so a class-only [hidden] rule left every row showing (GH #648). */
        #citGroups label[hidden] { display: none; }
        .cit-gfilter { width: 100%; box-sizing: border-box; margin-bottom: var(--space-1, 4px); padding: var(--space-1, 4px) var(--space-2, 8px); border: 1px solid var(--border); border-radius: var(--radius-md, 6px); background: var(--surface); color: var(--text); font-size: var(--font-size-md, 13px); }
        .cit-pic { display: flex; align-items: center; gap: var(--space-3, 12px); }
        .cit-pic img { width: 64px; height: 64px; object-fit: cover; border-radius: var(--radius-md, 6px); border: 1px solid var(--border-soft); }
        .cit-hint { font-size: var(--font-size-sm, 12px); color: var(--text-muted); margin-top: var(--space-1, 4px); line-height: 1.5; }
        .cit-error { color: var(--danger-text); font-size: var(--font-size-md, 13px); margin-top: var(--space-2, 8px); }
        .cit-toggle { display: flex; align-items: center; gap: var(--space-2, 8px); font-weight: 400; }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body class="page-shell" data-mobile-module="forms" data-mobile-page="catalogue-items">
    <?php include 'includes/header.php'; ?>
    <div class="page-shell-main cit-main">
        <div class="cit-head">
            <div>
                <h1><?php echo $h('heading'); ?></h1>
                <p><?php echo $h('intro'); ?></p>
            </div>
            <button class="btn btn-primary" id="citAdd" hidden><?php echo htmlspecialchars(t('common.add')); ?></button>
        </div>
        <p class="cit-error" id="citNotReady" hidden><?php echo $h('not_ready'); ?></p>

        <div class="cit-panel">
            <table class="cit-table">
                <thead><tr><th></th><th><?php echo $h('col_name'); ?></th><th><?php echo $h('col_form'); ?></th><th><?php echo $h('col_price'); ?></th><th><?php echo $h('col_who'); ?></th><th><?php echo $h('col_state'); ?></th></tr></thead>
                <tbody id="citRows"><tr><td colspan="6" class="cit-empty"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr></tbody>
            </table>
        </div>

        <div class="cit-panel" id="citFormsPanel" hidden>
            <h2><?php echo $h('forms_heading'); ?></h2>
            <p class="cit-muted" style="margin: 0 var(--space-4, 16px) var(--space-2, 8px);"><?php echo $h('forms_hint'); ?></p>
            <table class="cit-table"><tbody id="citForms"></tbody></table>
        </div>
    </div>

    <div class="modal" id="citModal" role="dialog" aria-modal="true" aria-labelledby="citModalTitle">
        <div class="modal-content" style="max-width: 640px;">
            <div class="modal-header" id="citModalTitle"></div>
            <div class="modal-body cit-form">
                <div class="form-group"><label for="citName"><?php echo $h('name'); ?></label><input type="text" id="citName" maxlength="150" autocomplete="off"></div>
                <div class="form-group"><label for="citForm"><?php echo $h('form'); ?></label><select id="citForm"></select><div class="cit-hint"><?php echo $h('form_hint'); ?></div></div>
                <div class="form-group"><label for="citFill"><?php echo $h('fill'); ?></label><select id="citFill"></select><div class="cit-hint"><?php echo $h('fill_hint'); ?></div></div>
                <!-- GH #647: the item's price into a number or text question, read-only - so a Calculated question can use it. Shown once Database Verification has added the column. -->
                <div class="form-group" id="citFillPriceGroup" hidden><label for="citFillPrice"><?php echo $h('fill_price'); ?></label><select id="citFillPrice"></select><div class="cit-hint"><?php echo $h('fill_price_hint'); ?></div></div>
                <div class="form-group"><label for="citSummary"><?php echo $h('summary'); ?></label><input type="text" id="citSummary" maxlength="255"></div>
                <div class="form-group">
                    <label><?php echo $h('price'); ?></label>
                    <div class="cit-row2">
                        <input type="number" id="citPrice" min="0" step="0.01" aria-label="<?php echo $h('price'); ?>">
                        <select id="citCurrency" aria-label="<?php echo $h('currency'); ?>"></select>
                        <select id="citPeriod" aria-label="<?php echo $h('period'); ?>"><option value=""><?php echo $h('period_once'); ?></option><option value="month"><?php echo $h('period_month'); ?></option></select>
                    </div>
                </div>
                <div class="form-group">
                    <label><?php echo $h('picture'); ?></label>
                    <div class="cit-pic"><img id="citPicImg" alt="" hidden><input type="file" id="citPicFile" accept="image/png,image/jpeg,image/gif,image/webp"><button type="button" class="btn btn-secondary" id="citPicClear" hidden><?php echo htmlspecialchars(t('common.remove')); ?></button></div>
                </div>
                <div class="form-group"><label><?php echo $h('who'); ?></label><div class="cit-hint" style="margin: 0 0 var(--space-1, 4px);"><?php echo $h('who_hint'); ?></div><input type="search" id="citGroupFilter" class="cit-gfilter" placeholder="<?php echo htmlspecialchars(t('forms.audience.dir_filter')); ?>" aria-label="<?php echo htmlspecialchars(t('forms.audience.dir_filter')); ?>" hidden><div class="cit-groups" id="citGroups"></div><div class="cit-hint" id="citChosen"></div></div>
                <div class="form-group"><label class="cit-toggle"><input type="checkbox" id="citActive" checked> <?php echo $h('active'); ?></label></div>
                <div class="form-group" id="citCatGroup" hidden><label for="citCat"><?php echo htmlspecialchars(t('forms.catcat.category')); ?></label><select id="citCat"></select><div class="cit-hint"><?php echo htmlspecialchars(t('forms.catcat.category_hint')); ?></div></div><?php /* #628 */ ?>
                <div class="form-group"><label for="citOrder"><?php echo $h('order'); ?></label><input type="number" id="citOrder" min="0" step="1" value="0" style="max-width: 120px;"></div>
                <div class="cit-error" id="citError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" id="citDelete" style="margin-right: auto;" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
                <button type="button" class="btn btn-secondary" id="citCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="citSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const API = '../api/forms/catalogue_items.php';
        const $ = id => document.getElementById(id);
        const T = (k, p) => t('forms.items.' + k, p);
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let items = [], forms = [], groups = [], dirGroups = [], canDesign = false, editing = null, picPath = null, categories = null;   // #628: categories

        async function load() {
            const d = await (await fetch(API + '?action=list')).json();
            if (!d.success) { $('citRows').innerHTML = '<tr><td colspan="6" class="cit-empty">' + esc(d.error || T('failed')) + '</td></tr>'; return; }
            items = d.items; forms = d.forms; canDesign = d.can_design;
            categories = d.categories;   // #628: null before Database Verification
            $('citNotReady').hidden = d.ready; $('citAdd').hidden = !(d.ready && canDesign);
            const groupName = id => (groups.find(g => g.id === id) || {}).name || ('#' + id);
            const dirName = id => (dirGroups.find(g => g.id === id) || {}).name || ('#' + id);
            $('citRows').innerHTML = items.length ? items.map(it => {
                const who = (it.groups.length || it.dir_groups.length)
                    ? esc(it.groups.map(groupName).concat(it.dir_groups.map(dirName)).join(', '))
                    : '<span class="cit-muted">' + esc(T('who_form')) + '</span>';
                const form = it.form_title ? esc(it.form_title) + (it.form_active ? '' : ' <span class="cit-warn">(' + esc(T('form_inactive')) + ')</span>')
                                           : '<span class="cit-warn">' + esc(T('form_gone')) + '</span>';
                const fill = (it.fill_field_label ? '<div class="' + (it.fill_field_found ? 'cit-muted' : 'cit-warn') + '">' + esc(T(it.fill_field_found ? 'fills' : 'fill_missing', { field: it.fill_field_label })) + '</div>' : '')
                    + (it.fill_price_field_label ? '<div class="' + (it.fill_price_field_found ? 'cit-muted' : 'cit-warn') + '">' + esc(T(it.fill_price_field_found ? 'fills_price' : 'fill_missing', { field: it.fill_price_field_label })) + '</div>' : '');   // GH #647
                return '<tr class="cit-row" data-id="' + it.id + '"><td>' + (it.image_url ? '<img class="cit-thumb" src="' + esc(it.image_url) + '" alt="">' : '<div class="cit-nothumb"></div>') + '</td>'
                    + '<td><strong>' + esc(it.name) + '</strong>' + (it.summary ? '<div class="cit-muted">' + esc(it.summary) + '</div>' : '') + '</td>'
                    + '<td>' + form + fill + '</td><td>' + esc(it.price_label || '-') + '</td><td>' + who + '</td>'
                    + '<td>' + (it.is_active ? esc(T('on')) : '<span class="cit-off">' + esc(T('off')) + '</span>') + '</td></tr>';
            }).join('') : '<tr><td colspan="6" class="cit-empty">' + esc(T('empty')) + '</td></tr>';

            // The forms items use, with "show the form itself too".
            const used = {};
            items.forEach(it => { if (it.form_id) used[it.form_id] = true; });
            const usedForms = forms.filter(f => used[f.id]);
            $('citFormsPanel').hidden = !usedForms.length;
            $('citForms').innerHTML = usedForms.map(f => '<tr><td><strong>' + esc(f.title) + '</strong></td><td><label class="cit-toggle"><input type="checkbox" data-show-form="' + f.id + '"'
                + (f.show_with_items ? ' checked' : '') + (canDesign ? '' : ' disabled') + '> ' + esc(T('show_form')) + '</label></td></tr>').join('');
        }

        async function loadGroups() {
            try {
                const d = await (await fetch('../api/forms/audience.php?form_id=0')).json();
                // TRAP: the endpoint calls them directory_groups. This read dir_groups (the SAVE
                // field's name), so an item never offered a directory group - found on GH #648.
                if (d.success) { groups = d.groups || []; dirGroups = d.directory_groups || []; }
            } catch (e) { /* no groups: every item is for everyone who may use its form */ }
        }

        /** A fill picker: None, the form's fields, and a field that has gone from the form kept selected (with a warning). */
        function fillOptions(sel, labels, selected) {
            sel.innerHTML = '<option value="">' + esc(T('fill_none')) + '</option>';
            labels.forEach(l => sel.insertAdjacentHTML('beforeend', '<option value="' + esc(l) + '"' + (l === selected ? ' selected' : '') + '>' + esc(l) + '</option>'));
            if (selected && !labels.includes(selected)) sel.insertAdjacentHTML('beforeend', '<option value="' + esc(selected) + '" selected>' + esc(T('fill_missing', { field: selected })) + '</option>');
        }
        async function loadFill(formId, selected, selectedPrice) {
            fillOptions($('citFill'), [], '');
            fillOptions($('citFillPrice'), [], '');
            if (!formId) return;
            const d = await (await fetch(API + '?action=fields&form_id=' + encodeURIComponent(formId))).json();
            fillOptions($('citFill'), d.fields || [], selected);
            $('citFillPriceGroup').hidden = !d.price_ready;   // GH #647
            if (d.price_ready) fillOptions($('citFillPrice'), d.price_fields || [], selectedPrice || '');
        }

        function showPic(path, url) {
            picPath = path || null;
            $('citPicImg').hidden = !url; if (url) $('citPicImg').src = url;
            $('citPicClear').hidden = !path;
        }

        function open(item) {
            editing = item || null;
            $('citModalTitle').textContent = T(item ? 'edit_title' : 'add_title');
            $('citName').value = item ? item.name : '';
            $('citForm').innerHTML = '<option value="">' + esc(T('form_choose')) + '</option>' + forms.filter(f => f.is_active || (item && item.form_id === f.id))
                .map(f => '<option value="' + f.id + '"' + (item && item.form_id === f.id ? ' selected' : '') + '>' + esc(f.title) + '</option>').join('');
            $('citSummary').value = item ? (item.summary || '') : '';
            $('citPrice').value = item && item.price !== null ? item.price : '';
            Money.fill($('citCurrency'), (item && item.currency) || Money.def());   // the shared picker, favourites first
            $('citPeriod').value = item ? (item.price_period || '') : '';
            showPic(item ? item.image_path : null, item ? item.image_url : '');
            $('citPicFile').value = '';
            // GH #648: ticked groups first, each kind A-Z after them; the name (data-name) feeds the filter.
            const row = (g, attr, on, extra) => ({ on, html: '<label data-name="' + esc(String(g.name).toLowerCase()) + '"><input type="checkbox" ' + attr + '="' + g.id + '"' + (on ? ' checked' : '') + '> <span class="cit-gname">' + esc(g.name) + '</span>' + extra + '</label>' });
            const all = groups.map(g => row(g, 'data-group', !!(item && item.groups.includes(g.id)), ''))
                .concat(dirGroups.map(g => row(g, 'data-dir-group', !!(item && item.dir_groups.includes(g.id)), ' <span class="cit-muted">' + esc(g.provider_name || '') + '</span>')));
            all.sort((a, b) => (b.on ? 1 : 0) - (a.on ? 1 : 0));
            $('citGroups').innerHTML = all.length ? all.map(r => r.html).join('') : '<span class="cit-muted">' + esc(T('no_groups')) + '</span>';
            $('citGroupFilter').value = '';
            $('citGroupFilter').hidden = all.length <= 8;
            showChosenGroups();
            $('citActive').checked = item ? item.is_active : true;
            $('citOrder').value = item ? item.sort_order : 0;
            // #628: its section of the portal catalogue (a category no longer in use stays offered if it has it).
            $('citCatGroup').hidden = !categories;
            if (categories) {
                const cur = item && item.category_id ? item.category_id : 0;
                $('citCat').innerHTML = '<option value="">' + esc(window.t('forms.catcat.category_none')) + '</option>'
                    + categories.filter(c => c.is_active || c.id === cur).map(c => '<option value="' + c.id + '"' + (c.id === cur ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('');
            }
            $('citDelete').hidden = !item || !canDesign;
            $('citSave').hidden = !canDesign;
            $('citError').hidden = true;
            loadFill(item ? item.form_id : 0, item ? item.fill_field_label : '', item ? item.fill_price_field_label : '');
            $('citModal').classList.add('active');
            $('citName').focus();
        }
        const close = () => $('citModal').classList.remove('active');

        $('citForm').addEventListener('change', () => { loadFill(Number($('citForm').value), '', ''); if (editing && Number($('citForm').value) !== editing.form_id) showPic(null, ''); });
        $('citPicClear').addEventListener('click', () => showPic(null, ''));
        $('citPicFile').addEventListener('change', async () => {
            const file = $('citPicFile').files[0], formId = Number($('citForm').value);
            if (!file) return;
            if (!formId) { $('citError').textContent = T('pick_form_first'); $('citError').hidden = false; $('citPicFile').value = ''; return; }
            const fd = new FormData(); fd.append('form_id', formId); fd.append('image', file);
            const d = await (await fetch('../api/forms/upload_image.php', { method: 'POST', body: fd })).json();
            if (!d.success) { $('citError').textContent = d.error || T('failed'); $('citError').hidden = false; return; }
            showPic(d.image.path, URL.createObjectURL(file));
        });

        async function post(body) {
            const d = await (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();
            if (!d.success) throw new Error(d.error || T('failed'));
            return d;
        }
        /** GH #648: one line naming every ticked group, kept up to date as boxes are ticked. */
        function showChosenGroups() {
            const names = Array.from(document.querySelectorAll('#citGroups input:checked')).map(c => c.parentNode.querySelector('.cit-gname').textContent);
            $('citChosen').textContent = names.length ? t('forms.audience.chosen', { names: names.join(', ') }) : '';
        }
        $('citGroups').addEventListener('change', showChosenGroups);
        /* A ticked group is never hidden by the filter, so it cannot hide what the item is limited to. */
        $('citGroupFilter').addEventListener('input', () => {
            const q = $('citGroupFilter').value.trim().toLowerCase();
            document.querySelectorAll('#citGroups label').forEach(l => { l.hidden = q !== '' && !l.dataset.name.includes(q) && !l.querySelector('input').checked; });
        });
        $('citSave').addEventListener('click', async () => {
            const body = { action: 'save', id: editing ? editing.id : 0, name: $('citName').value, form_id: Number($('citForm').value),
                fill_field_label: $('citFill').value,
                ...(!$('citFillPriceGroup').hidden ? { fill_price_field_label: $('citFillPrice').value } : {}),   // GH #647: only once the column exists
                summary: $('citSummary').value, price: $('citPrice').value, currency: $('citCurrency').value,
                price_period: $('citPeriod').value, image_path: picPath || '', is_active: $('citActive').checked, sort_order: Number($('citOrder').value || 0),
                ...(categories ? { category_id: $('citCat').value } : {}),   // #628
                groups: Array.from(document.querySelectorAll('#citGroups [data-group]:checked')).map(c => Number(c.dataset.group)),
                dir_groups: Array.from(document.querySelectorAll('#citGroups [data-dir-group]:checked')).map(c => Number(c.dataset.dirGroup)) };
            $('citSave').disabled = true;
            try { await post(body); close(); load(); }
            catch (e) { $('citError').textContent = e.message; $('citError').hidden = false; }
            finally { $('citSave').disabled = false; }
        });
        $('citDelete').addEventListener('click', async () => {
            if (!editing || !confirm(T('delete_confirm', { name: editing.name }))) return;
            try { await post({ action: 'delete', id: editing.id }); close(); load(); }
            catch (e) { $('citError').textContent = e.message; $('citError').hidden = false; }
        });
        $('citCancel').addEventListener('click', close);
        $('citModal').addEventListener('mousedown', e => { if (e.target === $('citModal')) close(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('citModal').classList.contains('active')) close(); });
        $('citAdd').addEventListener('click', () => open(null));
        $('citRows').addEventListener('click', e => { const tr = e.target.closest('tr[data-id]'); if (tr) open(items.find(i => i.id === Number(tr.dataset.id))); });
        $('citForms').addEventListener('change', async e => {
            const cb = e.target.closest('[data-show-form]');
            if (!cb) return;
            try { await post({ action: 'show_form', form_id: Number(cb.dataset.showForm), show: cb.checked }); }
            catch (err) { cb.checked = !cb.checked; alert(err.message); }
        });

        loadGroups().then(load);
    })();
    </script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
