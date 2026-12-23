<?php
/**
 * Google OAuth 2.0 Callback Handler
 *
 * Receives the authorization code from Google and exchanges it
 * for access + refresh tokens. Mirrors oauth_callback.php for Microsoft.
 */

session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/base_url.php';  // BASE_URL - this file does not load functions.php, see GH #129
require_once __DIR__ . '/../includes/db.php';   // dbConnectionOptions() — NOT in config.php, see GH #129
require_once __DIR__ . '/../includes/ssl.php';  // sslApplyCurl() — this file does not load functions.php, see GH #129
require_once __DIR__ . '/../includes/encryption.php';

if (!isset($_GET['code'])) {
    if (isset($_GET['error'])) {
        die('Google OAuth Error: ' . htmlspecialchars($_GET['error']));
    }
    die('No authorization code received.');
}

$authCode = $_GET['code'];
$state = $_GET['state'] ?? '';

// ⚠️ STATE VALIDATION — see oauth_callback.php for the full explanation.
// The state was generated server-side by api/tickets/mailbox_oauth_start.php
// and stored in the session. It must match exactly and be fresh (< 10 min).
$oauthState = $_SESSION['mailbox_oauth_state'] ?? null;
unset($_SESSION['mailbox_oauth_state']);   // one-time use

if (!$oauthState
    || !hash_equals($oauthState['state'], $state)
    || (time() - (int)($oauthState['created'] ?? 0)) > 600
) {
    die('Invalid or expired OAuth state. Please start the authentication again from Settings > Mailboxes.');
}

$mailboxId = (int)$oauthState['mailbox_id'];

// Consistency check: the state format must encode the same mailbox ID.
if (!preg_match('/^google_mailbox_(\d+)_/', $state, $matches) || (int)$matches[1] !== $mailboxId) {
    die('OAuth state mismatch. Please start the authentication again.');
}

try {
    $dsn = "mysql:host=" . DB_SERVER . ";dbname=" . DB_NAME . ";charset=utf8mb4";
    $conn = new PDO($dsn, DB_USERNAME, DB_PASSWORD, dbConnectionOptions());   // UTC session — includes/db.php
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Get mailbox config
    $stmt = $conn->prepare("SELECT * FROM target_mailboxes WHERE id = ?");
    $stmt->execute([$mailboxId]);
    $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mailbox) {
        die('Mailbox not found.');
    }

    $mailbox = decryptMailboxRow($mailbox);

    // Exchange code for tokens
    // Google uses azure_client_id / azure_client_secret columns (repurposed for Google credentials)
    $postData = [
        'code' => $authCode,
        'client_id' => $mailbox['azure_client_id'],
        'client_secret' => $mailbox['azure_client_secret'],
        'redirect_uri' => $mailbox['oauth_redirect_uri'],
        'grant_type' => 'authorization_code'
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    sslApplyCurl($ch);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch)) {
        throw new Exception('cURL error: ' . curl_error($ch));
    }

    curl_close($ch);

    if ($httpCode !== 200) {
        throw new Exception('Failed to get tokens. HTTP ' . $httpCode . '. Response: ' . $response);
    }

    $tokenData = json_decode($response, true);

    if (!isset($tokenData['access_token'])) {
        throw new Exception('Access token not found in response: ' . $response);
    }

    $tokens = [
        'access_token' => $tokenData['access_token'],
        'refresh_token' => $tokenData['refresh_token'] ?? null,
        'expires_in' => $tokenData['expires_in'] ?? 3600,
        'token_type' => $tokenData['token_type'] ?? 'Bearer',
        'expires_at' => time() + ($tokenData['expires_in'] ?? 3600),
        'created_at' => time()
    ];

    // Save tokens
    $stmt = $conn->prepare("UPDATE target_mailboxes SET token_data = ? WHERE id = ?");
    // Encrypted at rest — see ENCRYPTED_MAILBOX_COLUMNS; decryptMailboxRow() reverses it.
    // This is the Gmail refresh token: durable mailbox access on its own.
    $stmt->execute([encryptValue(json_encode($tokens)), $mailboxId]);

    header('Location: ' . (defined('BASE_URL') ? BASE_URL : '/') . 'tickets/settings/index.php?oauth=success&mailbox_id=' . $mailboxId);
    exit;

} catch (Exception $e) {
    die('Error getting Google tokens: ' . htmlspecialchars($e->getMessage()));
}
