<?php
/**
 * Network Mapper — Diagram editor (chunk B).
 *
 * Renders the editor shell and hands off to assets/js/network-mapper.js for
 * data loading, autosave, save-as-new-version, and (in later chunks) the
 * drag/bind/connector logic. The PHP side here is intentionally thin — most
 * of the live behaviour lives client-side.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

requireModuleAccess('network-mapper');
// Discussion #503: Network Mapper at Read only (System -> Modules) - open, present, export, change nothing.
$nmReadOnly = analystModuleLevel(connectToDatabase(), (int)$_SESSION['analyst_id'], 'network-mapper') === 'read';

$diagramId = (int)($_GET['id'] ?? 0);
if ($diagramId <= 0) {
    header('Location: index.php');
    exit;
}

$current_page = 'diagrams';
$path_prefix = '../';
$translationNamespaces = ['common', 'network-mapper'];
// GH #217: every node is a CMDB object - with CMDB switched off (or not granted) there
// is no palette, no picker, no properties and no link into it.
$nmCmdb = analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'cmdb');
// Discussion #503: the styles and markup live in includes/ so the portal map shows the same editor, presenting.
define('NM_EDITOR_SHELL', true);
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('network-mapper', t('network-mapper.editor.browser_title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/save-to-files.css?v=1">   <?php /* PNG / PDF -> Save to Files */ ?>
<?php include __DIR__ . '/includes/editor_styles.php'; ?>
    <!-- Mobile layer LAST, after this page's own <style>, or every rule that
         targets the same selector at the same specificity loses on document
         order (Techniques §9). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="network-mapper" data-mobile-page="nm-diagram"<?php echo $nmReadOnly ? ' class="module-read-only"' : ''; ?>>
    <?php include 'includes/header.php'; ?>
<?php include __DIR__ . '/includes/editor_markup.php'; ?>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script src="../assets/js/vendor/html2canvas.min.js"></script>
    <script src="../assets/js/pdf-writer.js?v=4"></script>   <!-- the shared PDF writer: PDFKit + bundled fonts (GH #254) -->
    <script src="../assets/js/network-mapper-icons.js"></script>
    <script>window.NM_FILES = <?php echo analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'files') ? 'true' : 'false'; ?>;</script>   <?php /* exports can go to Files */ ?>
    <script src="../assets/js/save-to-files.js?v=3"></script>
    <script>window.NM_CMDB = <?php echo $nmCmdb ? 'true' : 'false'; ?>; window.NM_CMDB_OFF = <?php echo json_encode(moduleIsEnabled(connectToDatabase(), 'cmdb') ? '' : moduleDisabledMessage('cmdb')); ?>;   // GH #217</script>
    <script src="../assets/js/network-mapper-shapes.js?v=2"></script>   <!-- GH #433: shape library -->
    <script src="../assets/js/network-mapper-background.js?v=2"></script>   <!-- discussion #434: PDF page + big pictures, in the browser -->
    <script>window.NM_READ_ONLY = <?php echo $nmReadOnly ? 'true' : 'false'; ?>;</script>   <?php /* discussion #503: canEdit() reads it; the server refuses writes anyway */ ?>
    <script src="../assets/js/network-mapper.js?v=37"></script>
    <script src="../assets/js/network-mapper-portal.js?v=2"></script>   <?php /* discussion #503: Portal views */ ?>
    <script>
        NM.init(<?php echo $diagramId; ?>);

        // Keyboard shortcuts
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                NM.save();
            }
            if (e.key === 'Escape') {
                NM.closeNewVersionModal();
                NM.closeDetailsModal();
                NM.closeLibraryBrowser();
                NM.closeObjectPicker();
                NM.closeRelatedModal();
                NM.closeVersionsDropdown();
                NM.closePageDropdown();
                NM.closeIconPicker();
                NM.closeBrandingModal();
            }
        });

        // Click-out to close modals
        document.getElementById('newVersionModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeNewVersionModal();
        });
        document.getElementById('detailsModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeDetailsModal();
        });
        document.getElementById('iconLibModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeLibraryBrowser();
        });
        document.getElementById('dtTitle').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); NM.saveDetails(); }
        });
        document.getElementById('objectPickerModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeObjectPicker();
        });
        document.getElementById('relatedObjectsModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeRelatedModal();
        });
        document.getElementById('iconPickerModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeIconPicker();
        });
        document.getElementById('brandingModal').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) NM.closeBrandingModal();
        });

        // Warn on unload if there are unsaved changes — guard against the user
        // hitting back/refresh after editing without saving
        window.addEventListener('beforeunload', function (e) {
            // The flag lives in the JS module; we ask it via a quick lookup.
            // No public getter — we rely on the autosave status DOM as a proxy.
            const status = document.getElementById('saveStatus');
            if (status && status.classList.contains('nm-status-unsaved')) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
    </script>
    <!-- After network-mapper.js, so mobile.js can read/wrap the globals it
         exposes rather than edit it (Techniques §1). -->
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
