<?php
/**
 * Major incidents module header (wiki Major-Incidents-Design).
 *
 * Dashboard, Major incidents (the list), Settings (anyone holding one of its permissions) and
 * Help. Seeing major incidents is module access; each page calls requireModuleAccess() itself -
 * the header only draws.
 */

$path_prefix = $path_prefix ?? '../';
$current_module = 'major-incidents';
$module_title = function_exists('t') ? t('major-incidents.title') : 'Major incidents';

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = $current_page ?? '';

require_once $path_prefix . 'includes/rbac.php';
$miHeaderAnalyst = (int) $_SESSION['analyst_id'];
$miHeaderConn = connectToDatabase();
$miCanSettings = analystHasCapability($miHeaderConn, $miHeaderAnalyst, Cap::MAJOR_INCIDENTS_GENERAL)
    || analystHasCapability($miHeaderConn, $miHeaderAnalyst, Cap::MAJOR_INCIDENTS_CRITERIA)
    || analystHasCapability($miHeaderConn, $miHeaderAnalyst, Cap::MAJOR_INCIDENTS_ROLES)
    || analystHasCapability($miHeaderConn, $miHeaderAnalyst, Cap::MAJOR_INCIDENTS_REVIEW)
    || analystHasCapability($miHeaderConn, $miHeaderAnalyst, Cap::MAJOR_INCIDENTS_PLAYBOOKS);

require_once $path_prefix . 'includes/waffle-menu.php';
?>

<div class="header major-incidents-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav">
        <a href="<?php echo BASE_URL; ?>major-incidents/dashboard.php" class="nav-btn <?php echo $current_page === 'dashboard' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('major-incidents.nav.dashboard')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="9"></rect>
                <rect x="14" y="3" width="7" height="5"></rect>
                <rect x="14" y="12" width="7" height="9"></rect>
                <rect x="3" y="16" width="7" height="5"></rect>
            </svg>
            <span><?php echo htmlspecialchars(t('major-incidents.nav.dashboard')); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>major-incidents/" class="nav-btn <?php echo $current_page === 'list' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('major-incidents.nav.list')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('major-incidents.nav.list')); ?></span>
        </a>
        <?php if ($miCanSettings): ?>
        <a href="<?php echo BASE_URL; ?>major-incidents/settings/" class="nav-btn <?php echo $current_page === 'settings' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('major-incidents.nav.settings')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('major-incidents.nav.settings')); ?></span>
        </a>
        <?php endif; ?>
        <a href="<?php echo BASE_URL; ?>major-incidents/help.php" class="nav-btn <?php echo $current_page === 'help' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('major-incidents.nav.help')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('major-incidents.nav.help')); ?></span>
        </a>
    </nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>

<?php renderWaffleMenuJS(); ?>
