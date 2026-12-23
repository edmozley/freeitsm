<?php
/**
 * Legacy logout route — redirects to the real handler.
 *
 * This file used to remove file-based token storage (TOKEN_STORAGE_FILE),
 * which was removed from the codebase long ago. The constant is defined
 * nowhere, so on PHP 8 the old code threw "Undefined constant" and fataled
 * instead of logging out. The real logout handler is analyst_logout.php;
 * this file exists only because .htaccess still rewrites ^logout\.php$ here.
 */
require_once __DIR__ . '/../config.php';

header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'auth/analyst_logout.php');
exit;
?>
