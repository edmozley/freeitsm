<?php
/**
 * Purchase orders module header (7.0.0, discussion #559 - wiki Purchase-Orders-Design).
 *
 * Purchase orders (the list), Settings (anyone holding one of the settings permissions) and
 * Help. Seeing POs is module access; each page calls requireModuleAccess() itself, as every
 * module's pages do - the header only draws.
 */

$path_prefix = $path_prefix ?? '../';
$current_module = 'purchase-orders';
$module_title = function_exists('t') ? t('purchase-orders.title') : 'Purchase orders';

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = $current_page ?? '';

require_once $path_prefix . 'includes/rbac.php';
$poHeaderAnalyst = (int) $_SESSION['analyst_id'];
$poHeaderConn = connectToDatabase();
$poCanSettings = analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_GENERAL)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_NUMBERING)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_STATUSES)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_APPROVALS)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_CATEGORIES)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_ORG_ROLES)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_TAX)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_BUDGET_SETTINGS)
    || analystHasCapability($poHeaderConn, $poHeaderAnalyst, Cap::PURCHASE_ORDERS_AI);

require_once $path_prefix . 'includes/waffle-menu.php';
?>

<div class="header purchase-orders-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav">
        <?php /* 7.0.0: the Dashboard - the tiles and every PO at a glance (dashboard.php); the list stays the module's front page */ ?>
        <a href="<?php echo BASE_URL; ?>purchase-orders/dashboard.php" class="nav-btn <?php echo $current_page === 'dashboard' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('purchase-orders.nav.dashboard')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="9"></rect>
                <rect x="14" y="3" width="7" height="5"></rect>
                <rect x="14" y="12" width="7" height="9"></rect>
                <rect x="3" y="16" width="7" height="5"></rect>
            </svg>
            <span><?php echo htmlspecialchars(t('purchase-orders.nav.dashboard')); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>purchase-orders/" class="nav-btn <?php echo $current_page === 'list' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('purchase-orders.nav.list')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"></path>
                <line x1="9" y1="7" x2="15" y2="7"></line>
                <line x1="9" y1="11" x2="15" y2="11"></line>
                <line x1="9" y1="15" x2="13" y2="15"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('purchase-orders.nav.list')); ?></span>
        </a>
        <?php /* 7.0.0 stage 3 (#533): everyone with the module sees the budgets; changing them is Cap::PURCHASE_ORDERS_BUDGETS */ ?>
        <a href="<?php echo BASE_URL; ?>purchase-orders/budgets.php" class="nav-btn <?php echo $current_page === 'budgets' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('purchase-orders.nav.budgets')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path>
                <path d="M22 12A10 10 0 0 0 12 2v10z"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('purchase-orders.nav.budgets')); ?></span>
        </a>
        <?php if ($poCanSettings): ?>
        <a href="<?php echo BASE_URL; ?>purchase-orders/settings/" class="nav-btn <?php echo $current_page === 'settings' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('purchase-orders.nav.settings')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
            </svg>
            <span><?php echo htmlspecialchars(t('purchase-orders.nav.settings')); ?></span>
        </a>
        <?php endif; ?>
        <a href="<?php echo BASE_URL; ?>purchase-orders/help.php" class="nav-btn <?php echo $current_page === 'help' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('purchase-orders.nav.help')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(t('purchase-orders.nav.help')); ?></span>
        </a>
    </nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>

<?php renderWaffleMenuJS(); ?>
