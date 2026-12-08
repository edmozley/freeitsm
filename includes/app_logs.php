<?php
/**
 * The logs/ folder - where background jobs write their own log files (today the Intune device
 * and software syncs). One place that says where it is and makes sure it can never be fetched
 * over the web.
 *
 * TRAP: every writer into logs/ goes through appLogPath(). The folder ships with its own
 * .htaccess and web.config (deny everything) - but a folder that does not exist yet (a new
 * Docker container, an install whose logs/ was deleted) is created here, and the deny files
 * are written before the first line, so a log is never readable at its own URL. Until after
 * 6.1.0 the Intune syncs created logs/ with a bare mkdir() and their logs - device names,
 * error text, server paths - answered 200 to anyone. tests/app-logs-protected.php holds this.
 *
 * @wiki Background-Jobs-Developer-Guide
 */

/** The logs folder (absolute, no trailing slash). */
function appLogDir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs';
}

/**
 * The full path of a log file in logs/, with the folder created and protected first.
 * Never throws: a log that cannot be written must not stop the job that writes it.
 *
 * @param string $file  a plain file name, e.g. 'intune_app_sync.log' (no folders)
 */
function appLogPath(string $file): string
{
    $dir = appLogDir();
    $file = basename($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    appLogProtect($dir);
    return $dir . DIRECTORY_SEPARATOR . $file;
}

/** Writes the deny-everything .htaccess (Apache) and web.config (IIS) into $dir if either is missing. */
function appLogProtect(string $dir): void
{
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "# Logs written by background jobs (includes/app_logs.php) - never served directly.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n");
    }
    $wc = $dir . DIRECTORY_SEPARATOR . 'web.config';
    if (!file_exists($wc)) {
        // denyUrlSequences "." refuses every file here with a 404.5; no <handlers><clear/> - that
        // section is locked on a default IIS install and would turn the folder into a 500.19.
        @file_put_contents($wc, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n"
            . "      <requestFiltering>\n        <denyUrlSequences>\n          <add sequence=\".\" />\n        </denyUrlSequences>\n"
            . "      </requestFiltering>\n    </security>\n  </system.webServer>\n</configuration>\n");
    }
}
