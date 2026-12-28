<?php
/**
 * Database Configuration SAMPLE - Store outside web root for security
 *
 * SETUP INSTRUCTIONS:
 * 1. Copy this file to: C:\wamp64\db_config.php (outside the web root)
 * 2. Update the values below with your actual database credentials
 * 3. Make sure config.php points to this file location
 */

// MySQL Connection Settings
define('DB_SERVER', 'localhost');                     // MySQL server hostname
define('DB_NAME', 'freeitsm');                       // Database name
define('DB_USERNAME', 'your_mysql_username');         // MySQL username
define('DB_PASSWORD', 'your_secure_password');        // MySQL password

// Show PHP errors in the browser - development boxes only. Errors are always
// logged, and the command line always shows them; this only decides whether a
// web page prints them too. It lives here rather than in config.php because
// config.php is replaced on every upgrade and this file is not.
// define('FREEITSM_DISPLAY_ERRORS', true);

// Locked out by single sign-on? Uncomment this to bring the password form back:
// any active administrator can then sign in with their FreeITSM password, even
// one moved onto single sign-on. Remove it again once you are back in - System
// -> Security overview shows a warning while it is on.
// define('FREEITSM_FORCE_LOCAL_LOGIN', true);

// A test system, made from a copy of live? Keep it from emailing real people:
// subjects start [TEST], only the allowed addresses or @domains get email, the
// rest goes to the redirect address (or nowhere), and mailboxes are not checked
// unless FREEITSM_TEST_MAIL_READ is true. Help: System -> Docker -> A test system.
// define('FREEITSM_TEST_SYSTEM', true);
// define('FREEITSM_TEST_MAIL_REDIRECT', 'it-test@example.com');
// define('FREEITSM_TEST_MAIL_ALLOW', 'alex@example.com,@test.example.com');
// define('FREEITSM_TEST_MAIL_READ', true);
?>
