<?php
// FIRST: this page loads a shared file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../../../includes/php_version_guard.php';
/**
 * Reporting -> Logs -> Background jobs (Health, Job history with ?tab=history).
 * The page itself is the shared view, reporting/logs/includes/log_page.php.
 */
$logView = 'jobs';
require __DIR__ . '/../includes/log_page.php';
