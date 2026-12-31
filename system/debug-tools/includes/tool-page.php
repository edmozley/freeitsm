<?php
/**
 * Shared renderer for a single Debug Tool page. A per-tool page is just:
 *
 *   <?php $DEBUG_TOOL_SLUG = 'd001'; require __DIR__ . '/../includes/tool-page.php';
 *
 * Included at top-level scope (NOT inside a function) so the header/waffle-menu
 * globals resolve correctly. Looks the tool up in the registry, renders its
 * detail + run UI, and wires the run/copy behaviour against its API script.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../../includes/i18n.php';
require_once __DIR__ . '/tools.php';
require_once __DIR__ . '/../../../includes/timezone.php';
require_once __DIR__ . '/../../../includes/theme.php';
require_once __DIR__ . '/../../../includes/version.php';
I18n::initFromSession();
Tz::init();

$current_page = 'debug-tools';
require_once __DIR__ . '/../../includes/page_gate.php';
$path_prefix  = '../../../';
$translationNamespaces = ['common', 'system'];

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . $path_prefix . 'auth/login.php');
    exit;
}

// Debug tools are part of the administrators-only System module.
require_once __DIR__ . '/../../../includes/functions.php';
if (!sessionIsAdmin()) {
    header('Location: ' . $path_prefix);
    exit;
}

$tool = isset($DEBUG_TOOL_SLUG) ? getDebugToolBySlug($DEBUG_TOOL_SLUG) : null;
if (!$tool) {
    http_response_code(404);
    header('Location: ' . $path_prefix . 'system/debug-tools/');
    exit;
}

// A tool declares either a single `input` (legacy, GET) or an `inputs` list
// (text / password / select fields). A tool with sensitive fields (passwords)
// sets 'method' => 'POST' so values never land in the URL / server logs.
$toolFields = !empty($tool['inputs']) ? $tool['inputs'] : (!empty($tool['input']) ? [$tool['input']] : []);
$toolMethod = strtoupper($tool['method'] ?? 'GET');
// A tool that has to run in the BROWSER (D019 page health - a server cannot run
// JavaScript) names a runner: system/debug-tools/runners/<runner>.php draws its own
// panel inside the card ($RUNNER_PART = 'html') and its own script after i18n.js
// ($RUNNER_PART = 'script'), in place of the plain-text Run / output panel.
$toolRunner = !empty($tool['runner']) ? preg_replace('/[^a-z0-9-]/', '', (string) $tool['runner']) : '';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.debug.heading'), $tool['id'] . ' · ' . $tool['title'])); ?></title>
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo $path_prefix; ?>assets/css/inbox.css?v=99">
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

        .debug-container { height: calc(100vh - 48px); overflow-y: auto; padding: 0 var(--space-5, 20px) 40px; }
        .debug-back { display: inline-flex; align-items: center; gap: 6px; font-size: var(--font-size-md, 13px); color: var(--sys-accent, #546e7a); text-decoration: none; margin: 18px 0 14px; }
        .debug-back:hover { text-decoration: underline; }
        .diag-card { background: var(--surface, #fff); border-radius: var(--radius-xl, 10px); padding: var(--space-6, 24px) 26px; box-shadow: 0 1px 6px var(--shadow, rgba(0,0,0,0.08)); border: 1px solid var(--border-soft, #eee); }
        .diag-head { display: flex; align-items: center; gap: 14px; margin-bottom: 6px; }
        .diag-id { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); font-size: var(--font-size-xs, 11px); font-weight: 700; letter-spacing: 0.5px; padding: var(--space-1, 4px) 10px; border-radius: var(--radius-sm, 4px); font-family: 'Consolas', monospace; }
        .diag-title { font-size: var(--font-size-3xl, 20px); color: var(--text, #333); margin: 0; flex: 1; }
        .diag-category { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 1px; color: var(--text-dim, #888); background: var(--surface-3, #f5f5f5); padding: var(--space-1, 4px) var(--space-2, 8px); border-radius: var(--radius-sm, 4px); }
        .diag-when { font-size: var(--font-size-lg, 14px); color: var(--text-muted, #555); line-height: 1.55; margin: 10px 0 var(--space-4, 16px); }
        .diag-section-label { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 1px; color: var(--text-dim, #888); margin: 14px 0 6px; font-weight: 600; }
        .diag-checks { margin: 0 0 6px 18px; padding: 0; font-size: var(--font-size-md, 13px); color: var(--text-muted, #555); line-height: 1.6; }
        .diag-meta { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #777); display: flex; gap: 22px; flex-wrap: wrap; padding: var(--space-3, 12px) 0; border-top: 1px solid var(--border-soft, #f0f0f0); margin-top: 14px; }
        .diag-meta strong { color: var(--text, #333); }
        /* Destructive-tool warning: pale red wash. Light values don't match the
           --danger-* trio exactly, so they stay put and dark is overridden below. */
        .diag-destructive { font-size: var(--font-size-md, 13px); color: #b71c1c; background: #fdecea; border: 1px solid #f5c6cb; border-radius: var(--radius-md, 6px); padding: 10px 14px; margin: 14px 0 0; }
        .diag-fields { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--border-soft, #f0f0f0); }
        .diag-input-row { display: flex; align-items: center; gap: 10px; margin: 0 0 10px; }
        .diag-input-row:last-child { margin-bottom: 0; }
        .diag-input-label { font-size: var(--font-size-md, 13px); color: var(--text, #444); font-weight: 500; white-space: nowrap; min-width: 150px; }
        .diag-input { flex: 1; max-width: 360px; padding: var(--space-2, 8px) 11px; border: 1px solid var(--border, #ccc); border-radius: 5px; font-size: var(--font-size-md, 13px); font-family: 'Consolas', monospace; background: var(--surface, #fff); color: var(--text, #333); }
        .diag-input::placeholder { color: var(--text-faint, #999); }
        select.diag-input { font-family: inherit; }
        .diag-input:focus { outline: none; border-color: var(--sys-accent, #546e7a); }
        .diag-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-top: var(--space-4, 16px); }
        .run-btn { background: var(--sys-accent, #546e7a); color: var(--sys-on-accent, #fff); border: none; padding: 9px 22px; border-radius: 5px; font-size: var(--font-size-md, 13px); font-weight: 500; cursor: pointer; transition: background 0.2s; display: inline-flex; align-items: center; gap: var(--space-2, 8px); }
        .run-btn:hover { background: var(--sys-accent-hover, #37474f); }
        .run-btn:disabled { background: #bbb; cursor: not-allowed; }
        .copy-btn { background: var(--surface-3, #f5f5f5); color: var(--text, #333); border: 1px solid var(--border, #ddd); padding: var(--space-2, 8px) var(--space-4, 16px); border-radius: 5px; font-size: var(--font-size-sm, 12px); font-weight: 500; cursor: pointer; display: none; }
        .copy-btn:hover { background: var(--surface-hover, #eee); }
        /* Solid green "copied" confirmation — white on saturated green reads in both modes. */
        .copy-btn.copied { background: #2e7d32; color: #fff; border-color: #2e7d32; }
        /* The tool output is a terminal-style viewer: dark box IS the data. Left alone. */
        .output-panel { display: none; margin-top: var(--space-4, 16px); background: #1e1e1e; border-radius: var(--radius-md, 6px); padding: 14px var(--space-4, 16px); color: #d4d4d4; font-family: 'Consolas', 'Courier New', monospace; font-size: var(--font-size-sm, 12px); line-height: 1.5; max-height: 520px; overflow: auto; white-space: pre-wrap; word-break: break-word; }
        .spinner-inline { display: inline-block; width: 12px; height: 12px; border: 2px solid rgba(255,255,255,0.3); border-top-color: #fff; border-radius: 50%; animation: spin 0.6s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ---- Dark overrides ---- */
        /* Pale red destructive banner would glow on a dark card. */
        [data-theme-mode="dark"] .diag-destructive { background: #3a1a1d; border-color: #6b2b30; color: #fca5a5; }
        /* Disabled run button: #bbb is a bright grey against a dark card. */
        [data-theme-mode="dark"] .run-btn:disabled { background: #3a4148; color: #79818b; }
        /* The dark accent is a LIGHT blue-grey, so a white spinner on it is invisible. */
        [data-theme-mode="dark"] .spinner-inline { border-color: rgba(0,0,0,0.25); border-top-color: var(--sys-on-accent, #263238); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="system" data-mobile-page="debug-tool">
    <?php include __DIR__ . '/../../includes/header.php'; ?>

    <div class="main-container" style="display: block; background: var(--app-bg, #f5f7fa);">
        <div class="debug-container">
            <a href="<?php echo $path_prefix; ?>system/debug-tools/" class="debug-back">&larr; <?php echo htmlspecialchars(t('system.debug.heading')); ?></a>

            <div class="diag-card" data-diag-file="<?php echo htmlspecialchars($tool['file']); ?>" data-method="<?php echo htmlspecialchars($toolMethod); ?>">
                <div class="diag-head">
                    <span class="diag-id"><?php echo htmlspecialchars($tool['id']); ?></span>
                    <h2 class="diag-title"><?php echo htmlspecialchars($tool['title']); ?></h2>
                    <span class="diag-category"><?php echo htmlspecialchars($tool['category']); ?></span>
                </div>

                <p class="diag-when"><?php echo htmlspecialchars($tool['when']); ?></p>

                <div class="diag-section-label"><?php echo htmlspecialchars(t('system.debug.checks_label')); ?></div>
                <ul class="diag-checks">
                    <?php foreach ($tool['checks'] as $c): ?>
                        <li><?php echo htmlspecialchars($c); ?></li>
                    <?php endforeach; ?>
                </ul>

                <div class="diag-meta">
                    <span><strong><?php echo htmlspecialchars(t('system.debug.runtime_label')); ?></strong> <?php echo htmlspecialchars($tool['duration']); ?></span>
                    <span><strong><?php echo htmlspecialchars(t('system.debug.side_effects_label')); ?></strong> <?php echo htmlspecialchars($tool['persists']); ?></span>
                </div>

                <?php if (!empty($tool['destructive'])): ?>
                    <div class="diag-destructive">⚠ <?php echo htmlspecialchars($tool['persists']); ?></div>
                <?php endif; ?>

                <?php if ($toolFields): ?>
                    <div class="diag-fields">
                        <?php foreach ($toolFields as $f):
                            $ftype = $f['type'] ?? 'text';
                            $fid = 'diag_' . preg_replace('/[^a-z0-9_]/i', '', $f['name']);
                            $optAttr = !empty($f['optional']) ? ' data-optional="1"' : '';
                        ?>
                            <div class="diag-input-row">
                                <label class="diag-input-label" for="<?php echo $fid; ?>"><?php echo htmlspecialchars($f['label']); ?></label>
                                <?php if ($ftype === 'select'): ?>
                                    <select class="diag-input" id="<?php echo $fid; ?>" data-input-name="<?php echo htmlspecialchars($f['name']); ?>"<?php echo $optAttr; ?>>
                                        <?php foreach (($f['options'] ?? []) as $opt): ?>
                                            <option value="<?php echo htmlspecialchars($opt['value']); ?>"<?php echo (isset($_GET[$f['name']]) && (string)$_GET[$f['name']] === (string)$opt['value']) ? ' selected' : ''; ?>><?php echo htmlspecialchars($opt['label']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="<?php echo $ftype === 'password' ? 'password' : 'text'; ?>" class="diag-input" id="<?php echo $fid; ?>"
                                           data-input-name="<?php echo htmlspecialchars($f['name']); ?>"<?php echo $optAttr; ?>
                                           autocomplete="<?php echo $ftype === 'password' ? 'new-password' : 'off'; ?>"
                                           placeholder="<?php echo htmlspecialchars($f['placeholder'] ?? ''); ?>"
                                           <?php if ($ftype !== 'password' && isset($_GET[$f['name']])): ?>value="<?php echo htmlspecialchars((string)$_GET[$f['name']]); ?>"<?php endif; ?>>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($toolRunner): ?>
                    <?php $RUNNER_PART = 'html'; include __DIR__ . '/../runners/' . $toolRunner . '.php'; ?>
                <?php else: ?>
                <div class="diag-actions">
                    <button class="copy-btn"><?php echo htmlspecialchars(t('system.debug.copy')); ?></button>
                    <button class="run-btn"><?php echo htmlspecialchars(t('system.debug.run')); ?></button>
                </div>

                <div class="output-panel"></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo $path_prefix; ?>assets/js/tz.js?v=5"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/i18n.js?v=4"></script>
    <?php if ($toolRunner): ?>
    <?php $RUNNER_PART = 'script'; include __DIR__ . '/../runners/' . $toolRunner . '.php'; ?>
    <?php else: ?>
    <script>
    (function () {
        var card    = document.querySelector('.diag-card');
        var runBtn  = card.querySelector('.run-btn');
        var copyBtn = card.querySelector('.copy-btn');
        var panel   = card.querySelector('.output-panel');
        var file    = card.getAttribute('data-diag-file');
        var method  = (card.getAttribute('data-method') || 'GET').toUpperCase();
        var fields  = Array.prototype.slice.call(card.querySelectorAll('[data-input-name]'));
        var API     = <?php echo json_encode($path_prefix . 'api/system/debug-tools/'); ?>;
        var VERSION_STAMP = <?php echo json_encode('FreeITSM ' . freeitsmVersion() . "\n\n"); ?>;

        function enc(o) { return Object.keys(o).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(o[k]); }).join('&'); }

        runBtn.addEventListener('click', async function () {
            // Collect every field; required (non-optional) ones must be filled.
            var params = {}, firstEmpty = null;
            for (var i = 0; i < fields.length; i++) {
                var f = fields[i], name = f.getAttribute('data-input-name'), val = (f.value || '').trim();
                if (!val && f.getAttribute('data-optional') !== '1' && !firstEmpty) firstEmpty = f;
                params[name] = val;
            }
            if (firstEmpty) {
                panel.style.display = 'block';
                panel.textContent = window.t('system.debug.input_required');
                firstEmpty.focus();
                return;
            }

            runBtn.disabled = true;
            var original = runBtn.innerHTML;
            runBtn.innerHTML = '<span class="spinner-inline"></span> ' + window.t('system.debug.running');
            panel.style.display = 'block';
            panel.textContent = window.t('system.debug.output_running');
            copyBtn.style.display = 'none';

            var url = API + file, opts = { method: method, credentials: 'same-origin', headers: { 'Cache-Control': 'no-cache' } };
            if (method === 'POST') {
                // POST keeps sensitive fields (passwords) out of the URL / logs.
                opts.headers['Content-Type'] = 'application/x-www-form-urlencoded';
                opts.body = enc(params);
            } else {
                var get = {};
                Object.keys(params).forEach(function (k) { if (params[k] !== '') get[k] = params[k]; });
                var qs = enc(get);
                if (qs) url += '?' + qs;
            }
            try {
                var res = await fetch(url, opts);
                // Discussion #92: stamp the version on the output, not just the page.
                // This panel is what people paste into a bug report, and the first
                // question about any report is which version it came from.
                panel.textContent = VERSION_STAMP + await res.text();
                copyBtn.style.display = 'inline-block';
            } catch (e) {
                panel.textContent = window.t('system.debug.fetch_failed', { message: e.message });
            } finally {
                runBtn.disabled = false;
                runBtn.innerHTML = original;
            }
        });

        copyBtn.addEventListener('click', async function () {
            try {
                // copyToClipboard(), not navigator.clipboard directly - see clipboard.js.
                if (!(await copyToClipboard(panel.textContent))) throw new Error('copy refused');
                copyBtn.classList.add('copied');
                copyBtn.textContent = window.t('system.debug.copied');
                setTimeout(function () { copyBtn.classList.remove('copied'); copyBtn.textContent = window.t('system.debug.copy'); }, 1800);
            } catch (e) {
                var range = document.createRange();
                range.selectNodeContents(panel);
                var sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
            }
        });
    })();
    </script>
    <?php endif; ?>
    <script src="../../../assets/js/mobile.js?v=101"></script>
</body>
</html>
