<?php
/**
 * Access module header (Access-Module-Design).
 *
 * Services (access services, GH #505) and Help. Reviews and Settings join in stage 2 of
 * the design. The Services button shows only to someone who may manage access services -
 * everyone with module access can still read the help.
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
$accessCanManage = analystHasCapability(connectToDatabase(), (int) $_SESSION['analyst_id'], Cap::ACCESS_SERVICES);

require_once $path_prefix . 'includes/waffle-menu.php';
?>

<div class="header access-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav">
        <?php if ($accessCanManage): ?>
        <a href="<?php echo BASE_URL; ?>access/" class="nav-btn <?php echo $current_page === 'services' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('access.nav.services')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('access.nav.services')); ?></span>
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
