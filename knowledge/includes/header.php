<?php
/**
 * Knowledge Module Header Component
 *
 * Required: $current_page variable should be set before including
 */

// Path prefix for navigation links (can be overridden by including page)
$path_prefix = $path_prefix ?? '../';
$current_module = 'knowledge';
$module_title = function_exists('t') ? t('knowledge.title') : 'Knowledge';

// Ensure user is logged in
if (!isset($_SESSION['analyst_id'])) {
    header('Location: ' . BASE_URL . 'auth/login.php');
    exit;
}

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = $current_page ?? '';

// Include the shared waffle menu component
require_once $path_prefix . 'includes/waffle-menu.php';
?>

<div class="header knowledge-header">
    <div class="waffle-menu-container">
        <?php renderWaffleMenuButton(); ?>
        <?php renderWaffleMenuPanel($modules, $current_module, $path_prefix); ?>
        <span class="module-title"><?php echo htmlspecialchars($module_title); ?></span>
    </div>
    <nav class="header-nav">
        <a href="<?php echo BASE_URL; ?>knowledge/" class="nav-btn <?php echo $current_page === 'knowledge' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav_title.knowledge') : 'Knowledge Base'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav.knowledge') : 'Knowledge'); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>knowledge/review/" class="nav-btn <?php echo $current_page === 'review' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav_title.review') : 'Review Articles'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="16" y1="2" x2="16" y2="6"></line>
                <line x1="8" y1="2" x2="8" y2="6"></line>
                <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav.review') : 'Review'); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>knowledge/assistant/" class="nav-btn <?php echo $current_page === 'assistant' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.assistant_ui.assistant_tip') : 'What the knowledge base is missing', ENT_QUOTES, 'UTF-8'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 2l2.09 6.26L20 9.27l-4 3.9.94 5.83L12 16.25 7.06 19l.94-5.83-4-3.9 5.91-1.01L12 2z"></path>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.assistant.heading') : 'Assistant', ENT_QUOTES, 'UTF-8'); ?></span>
        </a>
        <?php
        // GH #309: only when Knowledge's AI is set up.
        require_once $path_prefix . 'includes/ai_settings.php';
        if (aiFeatureReady(connectToDatabase(), 'knowledge_ai')):
        ?>
        <button class="nav-btn" onclick="openAiChatOrNavigate()" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav_title.ask_ai') : 'Ask AI Assistant'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav.ask_ai') : 'Ask AI'); ?></span>
        </button>
        <?php endif; ?>
        <a href="<?php echo BASE_URL; ?>knowledge/settings/" class="nav-btn <?php echo $current_page === 'settings' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav_title.settings') : 'Settings'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav.settings') : 'Settings'); ?></span>
        </a>
        <a href="<?php echo BASE_URL; ?>knowledge/help.php" class="nav-btn <?php echo $current_page === 'help' ? 'active' : ''; ?>" title="<?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav_title.help') : 'Help'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span><?php echo htmlspecialchars(function_exists('t') ? t('knowledge.nav.help') : 'Help'); ?></span>
        </a>
    </nav>
    <?php renderHeaderRight($analyst_name, $path_prefix); ?>
</div>

<?php renderWaffleMenuJS(); ?>

<script>
// Ask AI button — opens chat if on main page, otherwise navigates there
function openAiChatOrNavigate() {
    if (typeof openAiChat === 'function') {
        openAiChat();
    } else {
        window.location.href = '<?php echo BASE_URL; ?>knowledge/?askai=1';
    }
}
</script>
