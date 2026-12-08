<?php
/**
 * Global Search page header: the waffle (which also brings the Ctrl-K palette),
 * Search and Help. Set $current_page before including.
 */
$path_prefix = $path_prefix ?? '../';
$current_module = '';
$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = $current_page ?? '';

require_once __DIR__ . '/../../includes/waffle-menu.php';
?>
<div class="header search-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars(t('search.title')); ?></span>
    </div>
    <nav class="header-nav">
        <a href="<?php echo BASE_URL; ?>search/" class="nav-btn <?php echo $current_page === 'search' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('search.search')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            <span><?php echo htmlspecialchars(t('search.search')); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>search/help.php" class="nav-btn <?php echo $current_page === 'help' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(t('search.help')); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
            <span><?php echo htmlspecialchars(t('search.help')); ?></span>
        </a>
    </nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>
<?php // TRAP: the waffle button calls toggleWaffleMenu(), defined only here - without it the menu never opens (tests/waffle-script-present.php). ?>
<?php renderWaffleMenuJS(); ?>
