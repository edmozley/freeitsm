<?php
/**
 * Connect the browser extension (wiki Browser-Extension-Design; includes/extension_keys.php).
 *
 * The extension opens this page with ?return=<its own connected.html>&state=<a nonce>. The
 * analyst is signed in (or signs in - the login keeps this address), reads what the
 * extension will be able to do, and clicks Allow: api/watchtower/extension_keys.php makes
 * THEIR key, and this page hands it to the extension by going to return#key=...&state=...
 *
 * 🔴 The key only ever goes to an extension page: `return` must be a chrome-extension:// /
 * extension:// / moz-extension:// URL of a page called connected.html - never a web page,
 * which is what a phishing link would ask for. An extension that is not the published one
 * is named on the page in a warning, because a malicious extension in the same browser
 * could open this link too.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/extension_keys.php';
requireModuleAccess('watchtower');
I18n::initFromSession();
Tz::init();

$current_page = 'connect';
$translationNamespaces = ['common', 'watchtower'];
$h = fn(string $k, array $p = []) => htmlspecialchars(t('watchtower.extension.' . $k, $p));

/** The published extensions' ids - anything else gets a warning (an unpacked or unknown one). */
const EXT_PUBLISHED_IDS = [
    'okhdbabgfimeikcmfcnkhdoncifpinjl',   // Chrome Web Store
];

$return = (string)($_GET['return'] ?? '');
$state = (string)($_GET['state'] ?? '');
$browser = preg_replace('/[^A-Za-z0-9 ._-]/', '', mb_substr((string)($_GET['browser'] ?? ''), 0, 40));
$validReturn = (bool)preg_match('#^(chrome-extension|extension|moz-extension)://([A-Za-z0-9-]{8,64})/connected\.html$#', $return, $m);
$validState = (bool)preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state);
$extId = $validReturn ? $m[2] : '';
$published = in_array($extId, EXT_PUBLISHED_IDS, true);

$conn = connectToDatabase();
$ready = extKeysReady($conn);
$may = $ready && extMayConnect($conn, (int)$_SESSION['analyst_id']);
$me = (string)($_SESSION['analyst_name'] ?? '');
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('watchtower', t('watchtower.extension.connect_title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=32">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <style>
        body { --accent: var(--wt-accent, #1e293b); }
        .xc-wrap { height: calc(100vh - 48px); overflow-y: auto; display: flex; justify-content: center; padding: 40px var(--space-4, 16px); box-sizing: border-box; }
        .xc-card { width: 100%; max-width: 520px; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-xl, 10px); padding: 28px; align-self: flex-start; }
        .xc-card h1 { margin: 0 0 6px; font-size: var(--font-size-xl, 18px); color: var(--text); }
        .xc-card p { margin: 0 0 var(--space-3, 12px); font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.6; }
        .xc-card ul { margin: 0 0 var(--space-4, 16px); padding-left: var(--space-5, 20px); font-size: var(--font-size-md, 13px); color: var(--text); line-height: 1.7; }
        .xc-who { font-size: var(--font-size-md, 13px); color: var(--text); margin-bottom: 14px; }
        .xc-warn { background: var(--warning-bg); border: 1px solid var(--warning-border); color: var(--warning-text); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) 14px; margin-bottom: 14px; font-size: var(--font-size-md, 13px); line-height: 1.55; }
        .xc-bad { background: var(--danger-bg); border: 1px solid var(--danger-border); color: var(--danger-text); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) 14px; margin-bottom: 14px; font-size: var(--font-size-md, 13px); line-height: 1.55; }
        .xc-ok { color: var(--success-text); font-size: var(--font-size-md, 13px); }
        .xc-actions { display: flex; gap: 10px; margin-top: 18px; }
        .btn { display: inline-flex; align-items: center; padding: 10px 22px; border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); font-weight: 600; border: none; cursor: pointer; }
        .btn-primary { background: var(--accent); color: var(--on-accent, #fff); }
        .btn-secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .btn:disabled { opacity: .55; cursor: progress; }
    </style>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    <div class="xc-wrap">
        <div class="xc-card" id="xcCard">
            <h1><?php echo $h('connect_title'); ?></h1>
            <?php if (!$validReturn || !$validState): ?>
                <div class="xc-bad" id="xcBadLink"><?php echo $h('bad_link'); ?></div>
            <?php elseif (!$ready): ?>
                <div class="xc-bad"><?php echo $h('not_ready'); ?></div>
            <?php elseif (!$may): ?>
                <div class="xc-bad" id="xcNotAllowed"><?php echo $h('not_allowed'); ?></div>
            <?php else: ?>
                <p><?php echo $h('connect_intro'); ?></p>
                <div class="xc-who"><?php echo $h('connect_as', ['name' => $me]); ?></div>
                <ul>
                    <li><?php echo $h('can_read'); ?></li>
                    <li><?php echo $h('cannot_change'); ?></li>
                    <li><?php echo $h('can_remove'); ?></li>
                </ul>
                <?php if (!$published): ?>
                    <div class="xc-warn" id="xcUnknownExt"><?php echo $h('unknown_extension', ['id' => $extId]); ?></div>
                <?php endif; ?>
                <div class="xc-actions">
                    <button class="btn btn-primary" id="xcAllow"><?php echo $h('allow'); ?></button>
                    <button class="btn btn-secondary" id="xcCancel"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                </div>
                <p class="xc-ok" id="xcDone" style="display:none;margin-top:14px;"><?php echo $h('handing_over'); ?></p>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($validReturn && $validState && $may): ?>
    <script>
    (function () {
        const ret = <?php echo json_encode($return, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const state = <?php echo json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const label = <?php echo json_encode(trim(($browser !== '' ? $browser : 'Browser') . ' extension'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const allow = document.getElementById('xcAllow');
        document.getElementById('xcCancel').addEventListener('click', () => { location.href = ret + '#cancelled=1&state=' + encodeURIComponent(state); });
        allow.addEventListener('click', async () => {
            allow.disabled = true;
            try {
                const d = await (await fetch('../api/watchtower/extension_keys.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'connect', label }) })).json();
                if (!d.success || !d.key) { alert(d.error || t('watchtower.extension.connect_failed')); allow.disabled = false; return; }
                document.getElementById('xcDone').style.display = '';
                // The key travels in the fragment, which is never sent to any server.
                location.href = ret + '#key=' + encodeURIComponent(d.key) + '&state=' + encodeURIComponent(state);
            } catch (e) {
                alert(t('watchtower.extension.connect_failed'));
                allow.disabled = false;
            }
        });
    })();
    </script>
    <?php endif; ?>
</body>
</html>
