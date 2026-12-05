<?php
/**
 * Talk's header (voice assistant stage 2) - the waffle menu, the title and the shared right-hand
 * icons. Talk is not a module of its own (it is a door onto every module's tools), so it has
 * no navigation of its own.
 */
$path_prefix = $path_prefix ?? '../';
$current_module = 'talk';
$module_title = t('talk.title');

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}
$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
require_once $path_prefix . 'includes/waffle-menu.php';
?>
<div class="header talk-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav"></nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>
<?php renderWaffleMenuJS(); ?>
