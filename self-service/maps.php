<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal - network maps (discussion #503 - stage 3 of the wiki page
 * Network-Mapper-Viewing-Design).
 *
 *   maps.php              the portal views this person may open, as cards
 *   maps.php?view=N       one view: the Network Mapper editor's own renderer, presenting and
 *                         nothing else (window.NM_PORTAL), fed by api/self-service/maps.php
 *   maps.php?view=N&from=M   opened from a map link on view M - Back returns there
 *
 * Who may see what is NetworkPortalService's decision, on the server, before anything is
 * drawn: a view they may not open sends them back to the list.
 *
 * TRAP: the map is a page of its own (no portal header): Present fills the window, and the
 * editor's styles and markup (network-mapper/includes/editor_*.php) are written for that.
 * "All maps" (the Present exit button) is the way back.
 *
 * @wiki Network-Mapper
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/network_portal.php';

if (empty($_SESSION['ss_user_id'])) {
    header('Location: login.php');
    exit;
}
$nmpConn = connectToDatabase();
$nmpUser = (int)$_SESSION['ss_user_id'];
if (!portalModuleOn('network-mapper') || !NetworkPortalService::enabled($nmpConn) || !NetworkPortalService::ready($nmpConn)) {
    header('Location: index.php');
    exit;
}
$nmpViewId = (int)($_GET['view'] ?? 0);

if ($nmpViewId <= 0) {
    // ── The list ─────────────────────────────────────────────────────────
    $nmpViews = NetworkPortalService::viewsForUser($nmpConn, $nmpUser);
    $pageTitleKey = 'self-service.maps.title';
    $activeNav    = 'maps';
    $pageStyles = <<<'CSS'
.nmp-wrap { width: 100%; max-width: 1100px; box-sizing: border-box; margin: 0 auto; padding: var(--space-6, 24px) var(--space-6, 24px) var(--space-8, 32px); }
.nmp-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-2, 8px); color: var(--text, #333); }
.nmp-intro { color: var(--text-muted, #666); margin: 0 0 var(--space-5, 20px); font-size: var(--font-size-lg, 14px); }
.nmp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: var(--space-4, 16px); }
.nmp-card { display: block; background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px);
    padding: var(--space-4, 16px) var(--space-5, 20px); text-decoration: none; color: var(--text, #333); transition: transform 0.15s, box-shadow 0.15s; }
.nmp-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-md, 0 4px 12px rgba(0,0,0,0.08)); }
.nmp-card-title { font-weight: 600; font-size: var(--font-size-xl, 16px); margin-bottom: var(--space-1, 4px); }
.nmp-card-view { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); }
.nmp-empty { color: var(--text-muted, #666); padding: var(--space-6, 24px) 0; }
CSS;
    require_once __DIR__ . '/includes/header.php';
    ?>
    <div class="nmp-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.maps.title')); ?></h1>
        <p class="nmp-intro"><?php echo htmlspecialchars(t('self-service.maps.intro')); ?></p>
        <?php if (!$nmpViews): ?>
            <div class="nmp-empty"><?php echo htmlspecialchars(t('self-service.maps.none')); ?></div>
        <?php else: ?>
        <div class="nmp-grid">
            <?php foreach ($nmpViews as $v): ?>
            <a class="nmp-card" href="maps.php?view=<?php echo (int)$v['id']; ?>">
                <div class="nmp-card-title"><?php echo htmlspecialchars($v['map_title']); ?></div>
                <div class="nmp-card-view"><?php echo htmlspecialchars($v['name']); ?></div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

// ── One map, presenting ─────────────────────────────────────────────────
require_once __DIR__ . '/../includes/i18n.php';
if (!defined('FREEITSM_SELF_SERVICE')) {
    define('FREEITSM_SELF_SERVICE', true);
}
I18n::initFromSession();   // the portal user's own language (GH #368)
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/timezone.php';
Tz::init();
require_once __DIR__ . '/includes/auth.php';   // a requester marked as left is signed out here

try {
    $nmpView = NetworkPortalService::viewForUser($nmpConn, $nmpUser, $nmpViewId);
} catch (ServiceError $e) {
    header('Location: maps.php');
    exit;
}
// Back to the view this one was opened from - named only if this person may open it.
$nmpFrom = (int)($_GET['from'] ?? 0);
$nmpFromTitle = '';
if ($nmpFrom > 0) {
    foreach (NetworkPortalService::viewsForUser($nmpConn, $nmpUser) as $v) {
        if ($v['id'] === $nmpFrom) { $nmpFromTitle = $v['map_title']; break; }
    }
    if ($nmpFromTitle === '') $nmpFrom = 0;
}
$nmCmdb = false;   // the editor markup's CMDB-only parts (palette, related objects) - never on the portal
$translationNamespaces = ['common', 'network-mapper'];
define('NM_EDITOR_SHELL', true);
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('self-service.maps.title') . ' - ' . t('self-service.portal')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=34">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
<?php include __DIR__ . '/../network-mapper/includes/editor_styles.php'; ?>
</head>
<body class="module-read-only nm-portal">
<?php include __DIR__ . '/../network-mapper/includes/editor_markup.php'; ?>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script src="../assets/js/network-mapper-icons.js"></script>
    <script src="../assets/js/network-mapper-shapes.js?v=2"></script>
    <script>
        // Discussion #503: the editor's renderer, presenting this view and nothing else.
        window.NM_READ_ONLY = true;
        window.NM_FILES = false;
        window.NM_CMDB = false;
        window.NM_CMDB_OFF = '';
        window.NM_PORTAL = {
            view: <?php echo (int)$nmpView['id']; ?>,
            mapUrl: '../api/self-service/maps.php?action=map&view=<?php echo (int)$nmpView['id']; ?>',
            iconUrl: function (id) { return '../api/self-service/maps.php?action=icon&view=<?php echo (int)$nmpView['id']; ?>&id=' + encodeURIComponent(id); },
            viewUrl: function (view, from) { return 'maps.php?view=' + encodeURIComponent(view) + (from ? '&from=' + encodeURIComponent(from) : ''); },
            listUrl: 'maps.php',
            from: <?php echo (int)$nmpFrom; ?>,
            fromTitle: <?php echo json_encode($nmpFromTitle, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };
    </script>
    <script src="../assets/js/network-mapper.js?v=37"></script>
    <script>
        NM.init(0);
        // The Present exit button is "All maps" here (exitPresent() goes to the list).
        (function () {
            var b = document.getElementById('presentExitBtn');
            if (b) { b.textContent = t('network-mapper.portal.all_maps'); b.title = t('network-mapper.portal.all_maps'); }
        })();
    </script>
</body>
</html>
