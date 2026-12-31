<?php
/**
 * System - Module Colours
 * Customise the colour theme for each module
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/theme.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

$current_page = 'colours';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.colours.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body {
            /* System is the FIRST module whose DARK accent is a LIGHT colour (#90a4ae).
               inbox.css renders .btn-primary/.add-btn as background:var(--accent) +
               color:var(--on-accent) — and the global --on-accent stays WHITE in dark.
               So pinning --accent alone would put white text on a light button. Pin
               --on-accent too: it flips to near-black in dark. */
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }

        .colours-container {
            height: calc(100vh - 48px);
            overflow-y: auto;
        }

        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */

        .module-row {
            display: flex;
            align-items: center;
            gap: var(--space-4, 16px);
            padding: 14px var(--space-5, 20px);
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.08));
            margin-bottom: 10px;
        }

        .module-preview {
            width: 36px;
            height: 36px;
            border-radius: var(--radius-lg, 8px);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        /* The icon sits ON the module's own saturated gradient preview (DATA) —
           it must stay white in BOTH modes. Do not tokenise. */
        .module-preview svg {
            width: 20px;
            height: 20px;
            color: #fff;
        }

        .module-name {
            font-size: var(--font-size-lg, 14px);
            font-weight: 600;
            color: var(--text, #333);
            width: 120px;
            flex-shrink: 0;
        }

        .colour-field {
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }

        .colour-field label {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            min-width: 60px;
        }

        /* Frame only — the swatch inside is the user's chosen colour (DATA) */
        .colour-picker-wrap {
            position: relative;
            width: 36px;
            height: 36px;
            border-radius: var(--radius-md, 6px);
            overflow: hidden;
            border: 2px solid var(--border, #e0e0e0);
            cursor: pointer;
        }

        .colour-picker-wrap input[type="color"] {
            position: absolute;
            top: -4px;
            left: -4px;
            width: 44px;
            height: 44px;
            border: none;
            cursor: pointer;
            padding: 0;
        }

        .colour-hex {
            width: 80px;
            padding: 6px var(--space-2, 8px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-sm, 12px);
            font-family: monospace;
            text-transform: uppercase;
            background: var(--surface, #fff);
            color: var(--text, #333);
        }

        .colour-hex:focus { outline: none; border-color: var(--sys-accent, #546e7a); }

        .btn-reset {
            background: none;
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            padding: 6px 10px;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            cursor: pointer;
            white-space: nowrap;
            margin-left: auto;
            flex-shrink: 0;
        }

        .btn-reset:hover { border-color: #999; color: var(--text, #555); }

        .save-area {
            margin-top: var(--space-6, 24px);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: var(--space-2, 8px);
            padding: 10px var(--space-5, 20px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            border: none;
            cursor: pointer;
            transition: all 0.15s;
        }

        .btn-primary {
            background: var(--sys-accent, #546e7a);
            color: var(--sys-on-accent, #fff);
        }

        .btn-primary:hover { background: #455a64; }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }

        @media (max-width: 700px) {
            .module-row { flex-wrap: wrap; }
            .module-name { width: 100%; }
        }

        /* ---- Dark mode overrides ---- */
        [data-theme-mode="dark"] .btn-primary:hover { background: #b0bec5; }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-module="system" data-mobile-page="colours">
    <?php include '../includes/header.php'; ?>

    <div class="colours-container sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.colours.title')); ?></h1>
            <p class="sys-subtitle"><?php echo htmlspecialchars(t('system.colours.subtitle')); ?></p>
        </div></div>

        <div id="moduleList"></div>

        <div class="save-area">
            <button type="button" class="btn btn-primary" id="saveBtn" onclick="saveColours()"><?php echo htmlspecialchars(t('system.colours.save')); ?></button>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
    const API_BASE = '<?php echo $path_prefix; ?>api/settings/';

    const defaults = <?php
        require_once '../../includes/module-colors.php';
        echo json_encode($defaultModuleColors);
    ?>;

    const moduleInfo = <?php echo json_encode(
        array_map(function($m) { return ['name' => $m['name'], 'icon' => $m['icon']]; }, $modules)
    ); ?>;

    let currentColors = {};

    function renderModules() {
        const container = document.getElementById('moduleList');
        container.innerHTML = '';

        for (const [key, info] of Object.entries(moduleInfo)) {
            const colors = currentColors[key] || defaults[key] || ['#666666', '#444444'];
            const row = document.createElement('div');
            row.className = 'module-row';
            row.id = 'row-' + key;
            row.innerHTML = `
                <div class="module-preview" id="preview-${key}" style="background: linear-gradient(135deg, ${colors[0]}, ${colors[1]})">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${info.icon}</svg>
                </div>
                <div class="module-name">${info.name}</div>
                <div class="colour-field">
                    <label>${window.t('system.colours.primary')}</label>
                    <div class="colour-picker-wrap">
                        <input type="color" value="${colors[0]}" data-module="${key}" data-index="0" onchange="onColourChange(this)" oninput="onColourChange(this)">
                    </div>
                    <input type="text" class="colour-hex" value="${colors[0]}" data-module="${key}" data-index="0" onchange="onHexChange(this)">
                </div>
                <div class="colour-field">
                    <label>${window.t('system.colours.secondary')}</label>
                    <div class="colour-picker-wrap">
                        <input type="color" value="${colors[1]}" data-module="${key}" data-index="1" onchange="onColourChange(this)" oninput="onColourChange(this)">
                    </div>
                    <input type="text" class="colour-hex" value="${colors[1]}" data-module="${key}" data-index="1" onchange="onHexChange(this)">
                </div>
                <button type="button" class="btn-reset" onclick="resetModule('${key}')">${window.t('system.colours.reset')}</button>
            `;
            container.appendChild(row);
        }
    }

    function onColourChange(input) {
        const key = input.dataset.module;
        const idx = parseInt(input.dataset.index);
        if (!currentColors[key]) currentColors[key] = [...(defaults[key] || ['#666666', '#444444'])];
        currentColors[key][idx] = input.value;

        // Sync hex input
        const row = document.getElementById('row-' + key);
        const hexInputs = row.querySelectorAll('.colour-hex');
        hexInputs[idx].value = input.value;

        updatePreview(key);
    }

    function onHexChange(input) {
        const key = input.dataset.module;
        const idx = parseInt(input.dataset.index);
        let val = input.value.trim();
        if (!val.startsWith('#')) val = '#' + val;
        if (!/^#[0-9a-fA-F]{6}$/.test(val)) return;

        if (!currentColors[key]) currentColors[key] = [...(defaults[key] || ['#666666', '#444444'])];
        currentColors[key][idx] = val;
        input.value = val;

        // Sync colour picker
        const row = document.getElementById('row-' + key);
        const pickers = row.querySelectorAll('input[type="color"]');
        pickers[idx].value = val;

        updatePreview(key);
    }

    function updatePreview(key) {
        const colors = currentColors[key] || defaults[key];
        const preview = document.getElementById('preview-' + key);
        preview.style.background = `linear-gradient(135deg, ${colors[0]}, ${colors[1]})`;
    }

    function resetModule(key) {
        const def = defaults[key];
        if (!def) return;
        currentColors[key] = [...def];

        const row = document.getElementById('row-' + key);
        const pickers = row.querySelectorAll('input[type="color"]');
        const hexes = row.querySelectorAll('.colour-hex');
        pickers[0].value = def[0];
        pickers[1].value = def[1];
        hexes[0].value = def[0];
        hexes[1].value = def[1];

        updatePreview(key);
    }

    async function saveColours() {
        const btn = document.getElementById('saveBtn');
        btn.disabled = true;

        const settings = {};
        for (const [key, colors] of Object.entries(currentColors)) {
            settings['module_color_' + key] = colors[0] + ',' + colors[1];
        }

        try {
            const resp = await fetch(API_BASE + 'save_system_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ settings })
            });
            const data = await resp.json();
            if (data.success) {
                showToast(window.t('system.colours.saved'), 'success');
            } else {
                showToast(window.t('system.colours.error', { error: data.error }), 'error');
            }
        } catch (e) {
            showToast(window.t('system.colours.save_failed'), 'error');
        }

        btn.disabled = false;
    }

    async function loadColours() {
        try {
            const resp = await fetch(API_BASE + 'get_system_settings.php');
            const data = await resp.json();
            if (data.success) {
                for (const [key, val] of Object.entries(data.settings)) {
                    if (key.startsWith('module_color_')) {
                        const moduleKey = key.substring('module_color_'.length);
                        const parts = val.split(',');
                        if (parts.length === 2) {
                            currentColors[moduleKey] = [parts[0].trim(), parts[1].trim()];
                        }
                    }
                }
            }
        } catch (e) {
            console.error('Failed to load colours', e);
        }

        // Fill any modules not in DB with defaults
        for (const key of Object.keys(moduleInfo)) {
            if (!currentColors[key]) {
                currentColors[key] = [...(defaults[key] || ['#666666', '#444444'])];
            }
        }

        renderModules();
    }

    loadColours();
    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
