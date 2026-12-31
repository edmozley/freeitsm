<?php
/**
 * Global Search - results page.
 *
 * One full-text search across tickets, tasks, changes, problems, contracts,
 * projects, knowledge and documents, in every company the analyst may access.
 * The URL carries only q, so a search can be bookmarked or shared; the
 * keywords (in:, after:, before:, company:) live in q too.
 *
 * Results come from api/search/query.php (GlobalSearchService); this page is
 * the box and the rendering (assets/js/global-search.js), in one of two
 * layouts - each analyst's choice, saved as the user preference search_layout:
 *   list  (default) tabs per type, date and company dropdowns, one column;
 *   split filters on the left, results, and a preview of the picked result on
 *         the right (wide screens only - narrower, it is drawn as list).
 * ?sort=newest sits beside ?q= because it is not a filter: the same words find
 * the same records, only in another order.
 * Hidden - redirected home - until an administrator switches Global Search on
 * in System → Search, and for an analyst with none of the modules it covers.
 */
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/timezone.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/search/global.php';
require_once __DIR__ . '/../includes/services/search.php';

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}
$conn = connectToDatabase();
// Off, or nothing it covers that this analyst may open: there is no page to show.
if (!globalSearchAvailableFor($conn, (int)$_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL);
    exit;
}
Tz::init();
I18n::initFromSession();

$current_page = 'search';
$path_prefix = '../';
$translationNamespaces = ['common', 'search'];
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, GlobalSearchService::MAX_QUERY_LENGTH, 'UTF-8') : '';
$pickerData = globalSearchPickerData($conn, (int)$_SESSION['analyst_id']);
// The analyst's layout (user_preferences.search_layout): anything but 'split' is the list.
$layout = 'list';
try {
    $st = $conn->prepare("SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = 'search_layout'");
    $st->execute([(int)$_SESSION['analyst_id']]);
    if ($st->fetchColumn() === 'split') $layout = 'split';
} catch (Throwable $e) {
    error_log('[search] layout preference: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('search.title') . ($q !== '' ? ': ' . $q : '')); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="<?php echo BASE_URL; ?>assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/global-search.css?v=3">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/record-preview.css?v=1">
    <style>
        /* A neutral accent: Global Search belongs to no one module. */
        body { --accent: var(--gs-accent, #455a64); --accent-hover: var(--gs-accent-hover, #37474f); --on-accent: var(--gs-on-accent, #fff); }
    </style>
    <!-- Mobile layer LAST, after this page's own styles (Techniques §9). -->
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/mobile.css?v=222">
</head>
<body class="gs-results-page gs-view-<?php echo $layout; ?>" data-analyst-id="<?php echo (int)$_SESSION['analyst_id']; ?>">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <div class="gs-scroll">
    <main class="gs-page">
        <div class="gs-top">
            <form class="gs-box" id="gs-form" role="search" autocomplete="off">
                <svg class="gs-box-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                <input type="search" id="gs-input" name="q" value="<?php echo htmlspecialchars($q); ?>"
                       placeholder="<?php echo htmlspecialchars(t('search.placeholder')); ?>"
                       aria-label="<?php echo htmlspecialchars(t('search.heading')); ?>">
                <button type="button" class="gs-clear" id="gs-clear" title="<?php echo htmlspecialchars(t('search.clear')); ?>" aria-label="<?php echo htmlspecialchars(t('search.clear')); ?>">✕</button>
                <button type="submit" class="gs-submit"><?php echo htmlspecialchars(t('search.search')); ?></button>
            </form>
            <div class="gs-views" role="group" aria-label="<?php echo htmlspecialchars(t('search.view_label')); ?>">
                <button type="button" class="gs-view-btn" data-view="list" aria-pressed="<?php echo $layout === 'list' ? 'true' : 'false'; ?>" title="<?php echo htmlspecialchars(t('search.view_list')); ?>" aria-label="<?php echo htmlspecialchars(t('search.view_list')); ?>"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg></button>
                <button type="button" class="gs-view-btn" data-view="split" aria-pressed="<?php echo $layout === 'split' ? 'true' : 'false'; ?>" title="<?php echo htmlspecialchars(t('search.view_split')); ?>" aria-label="<?php echo htmlspecialchars(t('search.view_split')); ?>"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"></rect><line x1="8" y1="4" x2="8" y2="20"></line><line x1="16" y1="4" x2="16" y2="20"></line></svg></button>
            </div>
        </div>
        <div class="gs-refine">
            <span><?php echo htmlspecialchars(t('search.refine_with')); ?></span>
            <?php foreach ($pickerData['multi_company'] ? ['in', 'after', 'before', 'company'] : ['in', 'after', 'before'] as $kw): ?>
            <button type="button" class="gs-kw" data-action="<?php echo $kw; ?>"><?php echo $kw; ?>:</button>
            <?php endforeach; ?>
            <span class="gs-refine-ctrlk">· <?php echo htmlspecialchars(t('search.ctrl_k')); ?></span>
        </div>
        <div class="gs-layout">
            <aside class="gs-filters" id="gs-filters"></aside>
            <div class="gs-main">
                <div class="gs-tabs-row" id="gs-tabs-row">
                    <nav class="gs-tabs" id="gs-tabs"></nav>
                    <div class="gs-dropdowns" id="gs-dropdowns"></div>
                </div>
                <div class="gs-summary-row" id="gs-summary-row" hidden>
                    <span class="gs-summary" id="gs-summary"></span>
                    <label class="gs-sort"><?php echo htmlspecialchars(t('search.sort_label')); ?>:
                        <select id="gs-sort">
                            <option value="relevance"><?php echo htmlspecialchars(t('search.sort_relevance')); ?></option>
                            <option value="newest"><?php echo htmlspecialchars(t('search.sort_newest')); ?></option>
                        </select>
                    </label>
                </div>
                <div class="gs-notices" id="gs-notices" aria-live="polite"></div>
                <div class="gs-results" id="gs-results"></div>
            </div>
            <aside class="gs-preview" id="gs-preview" aria-live="polite"></aside>
        </div>
    </main>
    </div>

    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/tz.js?v=5"></script>
    <script>
        window.GS_BASE = <?php echo json_encode(BASE_URL); ?>;
        window.GS_DATA = <?php echo json_encode($pickerData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    </script>
    <script src="<?php echo BASE_URL; ?>assets/js/record-preview.js?v=4"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/search-box.js?v=2"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/global-search.js?v=6"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/mobile.js?v=106"></script>
</body>
</html>
