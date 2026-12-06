<?php
/**
 * Talk's header button (voice assistant stage 2) - a microphone beside the help assistant's,
 * linking to talk/. Called from renderHeaderRight() (includes/waffle-menu.php), so it is on
 * every module's header. Draws nothing unless Talk is on for the install and this analyst
 * (talkAllowed()) - and nothing at all before Database Verification. Any failure draws
 * nothing: a header button is never worth an error on every page.
 */
require_once __DIR__ . '/talk.php';

function talkWidgetRender(): void
{
    try {
        if (empty($_SESSION['analyst_id'])) return;
        if (!function_exists('connectToDatabase')) require_once __DIR__ . '/functions.php';
        if (!talkAllowed(connectToDatabase(), (int)$_SESSION['analyst_id'])) return;
    } catch (Throwable $e) {
        return;
    }
    $base = defined('BASE_URL') ? BASE_URL : '/';
    $label = htmlspecialchars(t('talk.button'));
    $on = ($GLOBALS['current_module'] ?? '') === 'talk' ? ' tk-launch-on' : '';
    ?>
    <link rel="stylesheet" href="<?php echo $base; ?>assets/css/talk-launch.css?v=1">
    <a class="tk-launch<?php echo $on; ?>" href="<?php echo $base; ?>talk/" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"></path><path d="M19 10v2a7 7 0 0 1-14 0v-2"></path><line x1="12" y1="19" x2="12" y2="23"></line><line x1="8" y1="23" x2="16" y2="23"></line></svg>
    </a>
    <?php
}
