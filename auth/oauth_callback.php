<?php
/**
 * OAuth 2.0 Callback Handler
 *
 * This script receives the authorization code from Azure AD
 * and exchanges it for an access token and refresh token.
 *
 * Supports mailbox-specific authentication via state parameter.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/base_url.php';  // BASE_URL - this file does not load functions.php, see GH #129
require_once __DIR__ . '/../includes/db.php';   // dbConnectionOptions() — NOT in config.php, see GH #129
require_once __DIR__ . '/../includes/safe_errors.php';  // ServiceError + safeErrorMessage(): what a failure may show
require_once __DIR__ . '/../includes/ssl.php';  // sslApplyCurl() — this file does not load functions.php, see GH #129
require_once __DIR__ . '/../includes/encryption.php';
require_once __DIR__ . '/../includes/mailbox_graph.php';

// Check if we received an authorization code
if (!isset($_GET['code'])) {
    if (isset($_GET['error'])) {
        die('OAuth Error: ' . htmlspecialchars($_GET['error']) . '<br>' .
            'Description: ' . htmlspecialchars($_GET['error_description'] ?? 'No description'));
    }
    die('No authorization code received.');
}

$authCode = $_GET['code'];
$state = $_GET['state'] ?? '';

// 🔴 The state must be one api/tickets/mailbox_oauth_start.php issued to the
// analyst signed in here, unused and in date. It used to be parsed for the
// mailbox id and otherwise ignored, with no sign-in needed at all. The mailbox
// id now comes from what was issued, never from the URL.
require_once __DIR__ . '/../includes/mailbox_oauth_state.php';
session_start();
$mailboxId = preg_match('/^mailbox_\d+_/', (string)$state) ? mailboxOAuthConsumeState((string)$state) : null;
session_write_close();
if (!$mailboxId) {
    die('Security check failed: this sign-in was not started from Tickets &rarr; Settings &rarr; Mailboxes in this browser, or it took too long. Please start it again from there.');
}

try {
    // Connect to database
    $conn = connectToDatabase();

    if ($mailboxId) {
        // Mailbox-specific authentication
        $mailbox = getMailboxConfig($conn, $mailboxId);

        if (!$mailbox) {
            die('Mailbox not found.');
        }

        // Exchange authorization code for tokens using mailbox config
        $tokens = getTokensFromAuthCodeForMailbox($authCode, $mailbox);

        // Capture WHO actually signed in, with EVERY address that account owns (primary
        // SMTP, UPN and aliases). In delegated mode the app reads this account's inbox —
        // so we record it and compare against the configured target_mailbox to catch
        // "you authenticated the wrong account" (issue #26), while still accepting a
        // target that is merely an alias of the signed-in mailbox.
        $record = mailboxIdentityRecord($tokens['access_token']);

        // Save tokens + the authenticated identity (primary for display, full set for matching)
        saveTokensToDatabase($conn, $mailboxId, $tokens, $record);

        // Flag an immediate mismatch warning if the target isn't one of the account's addresses.
        $target = strtolower(trim($mailbox['target_mailbox'] ?? ''));
        $addresses = $record['addresses'] ?: ($record['primary'] ? [$record['primary']] : []);
        $mismatch = ($addresses && $target && !in_array($target, $addresses, true)) ? 1 : 0;

        // Redirect back to settings page with success message
        header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'tickets/settings/index.php?oauth=success&mailbox_id=' . $mailboxId
            . ($mismatch ? '&auth_mismatch=1' : ''));
        exit;
    } else {
        // Legacy: File-based authentication (for backwards compatibility)
        // This shouldn't be used anymore but keeping for safety
        die('Missing mailbox ID in state parameter. Please use mailbox-specific authentication.');
    }

} catch (Exception $e) {
    die('Error getting tokens: ' . htmlspecialchars(safeErrorMessage($e, 'auth/oauth_callback', 'Something went wrong while connecting the mailbox. The details are in the server log.')));
}

/**
 * Connect to MySQL database using PDO
 */
function connectToDatabase() {
    $dsn = "mysql:host=" . DB_SERVER . ";dbname=" . DB_NAME . ";charset=utf8mb4";
    $conn = new PDO($dsn, DB_USERNAME, DB_PASSWORD, dbConnectionOptions());   // UTC session — includes/db.php
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $conn;
}

/**
 * Get mailbox configuration from database
 */
function getMailboxConfig($conn, $mailboxId) {
    $sql = "SELECT * FROM target_mailboxes WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$mailboxId]);
    $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);
    return decryptMailboxRow($mailbox);
}

/**
 * Exchange authorization code for access token and refresh token (mailbox-specific)
 */
function getTokensFromAuthCodeForMailbox($authCode, $mailbox) {
    $tokenUrl = 'https://login.microsoftonline.com/' . $mailbox['azure_tenant_id'] . '/oauth2/v2.0/token';

    $postData = [
        'client_id' => $mailbox['azure_client_id'],
        'client_secret' => $mailbox['azure_client_secret'],
        'code' => $authCode,
        'redirect_uri' => $mailbox['oauth_redirect_uri'],
        'grant_type' => 'authorization_code',
        'scope' => $mailbox['oauth_scopes']
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $tokenUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    sslApplyCurl($ch);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch)) {
        throw new ServiceError('conflict', 'oauth_network', 'Could not reach the sign-in service: ' . curl_error($ch));
    }


    if ($httpCode !== 200) {
        // TRAP: never the raw reply in a message - it is shown, and its content is the provider's.
        throw new ServiceError('conflict', 'oauth_token', oauthTokenErrorText((int)$httpCode, $response));
    }

    $tokenData = json_decode($response, true);

    if (!isset($tokenData['access_token'])) {
        throw new ServiceError('conflict', 'oauth_token', 'The sign-in service answered without an access token.');
    }

    return [
        'access_token' => $tokenData['access_token'],
        'refresh_token' => $tokenData['refresh_token'] ?? null,
        'expires_in' => $tokenData['expires_in'] ?? 3600,
        'token_type' => $tokenData['token_type'] ?? 'Bearer',
        'expires_at' => time() + ($tokenData['expires_in'] ?? 3600),
        'created_at' => time()
    ];
}

/**
 * Who does the freshly-issued token belong to (the account the user signed in as)?
 * Returns the lowercased email, or null if it can't be determined. Reads the token's
 * own JWT claims first (offline, no permission needed) and only falls back to Graph
 * /me — the mailbox scopes don't include User.Read, so /me usually 403s.
 */
function getGraphSignedInEmail($accessToken) {
    $identity = mailboxDelegatedIdentity($accessToken);
    return $identity !== '' ? $identity : null;
}

/**
 * Save tokens + the authenticated identity to database for a specific mailbox.
 * $record is the ['primary' => ..., 'addresses' => [...]] from mailboxIdentityRecord():
 * 'primary' goes in authenticated_as (display); 'addresses' (primary + aliases) in
 * authenticated_addresses (the set we match the target against). A bare string is also
 * accepted for backward compatibility.
 */
function saveTokensToDatabase($conn, $mailboxId, $tokens, $record = null) {
    // Encrypted at rest — see ENCRYPTED_MAILBOX_COLUMNS; decryptMailboxRow() reverses it.
    // This is the Microsoft refresh token: durable delegated mailbox access on its own,
    // needing neither the client secret nor the tenant ID to use.
    $jsonData = encryptValue(json_encode($tokens));

    if (is_array($record)) {
        $primary   = $record['primary'] ?: null;
        $addresses = !empty($record['addresses']) ? json_encode($record['addresses']) : null;
    } else {
        $primary   = $record ?: null;                       // legacy: a plain identity string
        $addresses = $primary ? json_encode([$primary]) : null;
    }

    $sql = "UPDATE target_mailboxes SET token_data = ?, authenticated_as = ?, authenticated_addresses = ? WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$jsonData, $primary, $addresses, $mailboxId]);

    if ($stmt->rowCount() === 0) {
        throw new ServiceError('conflict', 'oauth_save', 'Failed to save tokens to database');
    }
}
?>
