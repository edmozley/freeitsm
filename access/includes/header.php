<?php
/**
 * Access module header (Access-Module-Design).
 *
 * Services (access services, GH #505), Reviews and Settings (stage 2 of the design), and
 * Help. All but Help show only to someone who may manage access services - everyone with
 * module access can still read the help.
 */

$path_prefix = $path_prefix ?? '../';
$current_module = 'access';
$module_title = function_exists('t') ? t('access.title') : 'Access';

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = $current_page ?? '';

require_once $path_prefix . 'includes/rbac.php';
// GH #566: Services opens for any of the five access grants; Reviews, Leavers and the rest
// stay with "Manage access services and who has them".
require_once $path_prefix . 'includes/access_module.php';
$accessRights = accessRights(connectToDatabase(), (int) $_SESSION['analyst_id']);
$accessCanManage = $accessRights['full'];

require_once $path_prefix . 'includes/waffle-menu.php';
?>

<div class="header access-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav">
        <?php if ($accessRights['any']): ?>
        <a href="<?php echo BASE_URL; ?>access/" class="nav-btn <?php echo $current_page === 'services' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.services')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.services')); ?></span>
        </a>
        <?php endif; ?>
        <?php if ($accessCanManage): ?>
        <a href="<?php echo BASE_URL; ?>access/reviews.php" class="nav-btn <?php echo $current_page === 'reviews' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.reviews')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 11l3 3L22 4"></path>
                <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.reviews')); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>access/leavers.php" class="nav-btn <?php echo $current_page === 'leavers' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.leavers')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                <circle cx="9" cy="7" r="4"></circle>
                <line x1="17" y1="8" x2="22" y2="13"></line>
                <line x1="22" y1="8" x2="17" y2="13"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.leavers')); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>access/settings/" class="nav-btn <?php echo $current_page === 'settings' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.settings')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.settings')); ?></span>
        </a>
        <?php endif; ?>
        <a href="<?php echo BASE_URL; ?>access/help.php" class="nav-btn <?php echo $current_page === 'help' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.help')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.help')); ?></span>
        </a>
    </nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>

<?php renderWaffleMenuJS(); ?>
