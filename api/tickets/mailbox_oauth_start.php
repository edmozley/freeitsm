<?php
/**
 * API Endpoint: Start mailbox OAuth flow
 *
 * Generates a cryptographically secure state parameter, stores it in the
 * session bound to the mailbox ID, and returns the provider authorization
 * URL. The callback (auth/oauth_callback.php / auth/google_oauth_callback.php)
 * validates the returned state against the session value.
 *
 * WHY THIS EXISTS
 * ---------------
 * The flow used to be built entirely in JavaScript: the state was generated
 * with Math.random() (not cryptographically secure) and never stored server-
 * side, so the callback could only check its FORMAT — never its validity.
 * Anyone who obtained an auth code for the app's public client ID could bind
 * their own Microsoft/Google account tokens to ANY mailbox by crafting the
 * callback URL. The state must be generated and validated server-side.
 *
 * POST JSON: { "mailbox_id": N }
 * Returns:   { "success": true, "auth_url": "https://..." }
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/encryption.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');
requireCapabilityJson(Cap::TICKETS_MAILBOXES);

$data = json_decode(file_get_contents('php://input'), true);
$mailboxId = (int)($data['mailbox_id'] ?? 0);

if ($mailboxId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Mailbox ID required']);
    exit;
}

try {
    $conn = connectToDatabase();

    $stmt = $conn->prepare("SELECT * FROM target_mailboxes WHERE id = ?");
    $stmt->execute([$mailboxId]);
    $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mailbox) {
        echo json_encode(['success' => false, 'error' => 'Mailbox not found']);
        exit;
    }
    $mailbox = decryptMailboxRow($mailbox);

    $provider = $mailbox['provider'] ?? 'microsoft';

    // Cryptographically secure state — random_bytes(), not Math.random().
    $random = bin2hex(random_bytes(16));
    $state  = ($provider === 'google' ? 'google_mailbox_' : 'mailbox_') . $mailboxId . '_' . $random;

    // Store in the session for the callback to validate. Ten minutes is ample
    // for an interactive OAuth round trip; a stale state is refused.
    $_SESSION['mailbox_oauth_state'] = [
        'state'      => $state,
        'mailbox_id' => $mailboxId,
        'created'    => time(),
    ];

    if ($provider === 'google') {
        $params = http_build_query([
            'client_id'     => $mailbox['azure_client_id'],
            'redirect_uri'  => $mailbox['oauth_redirect_uri'],
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/gmail.modify https://www.googleapis.com/auth/gmail.send',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $state,
        ]);
        $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . $params;
    } else {
        $params = http_build_query([
            'client_id'     => $mailbox['azure_client_id'],
            'response_type' => 'code',
            'redirect_uri'  => $mailbox['oauth_redirect_uri'],
            'response_mode' => 'query',
            'scope'         => $mailbox['oauth_scopes'],
            'state'         => $state,
        ]);
        $authUrl = 'https://login.microsoftonline.com/' . $mailbox['azure_tenant_id'] . '/oauth2/v2.0/authorize?' . $params;
    }

    echo json_encode(['success' => true, 'auth_url' => $authUrl]);

} catch (Exception $e) {
    error_log('mailbox_oauth_start error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Failed to start OAuth flow']);
}
