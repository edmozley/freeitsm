<?php
/**
 * API Endpoint: create/update a messaging channel (WhatsApp etc.).
 *
 * Credentials are provider-specific and stored as an encrypted JSON blob:
 *   twilio: { account_sid, auth_token }
 *   meta:   { phone_number_id, access_token, app_secret }
 * On update, a blank or masked (***) secret field means "keep the existing value".
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/encryption.php';
require_once '../../includes/messaging/messaging.php';
require_once '../../includes/tenancy.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Messaging settings tab — holds the channel's Twilio/Meta credentials.
// Slack channels are administered from System → Integrations, which is
// administrators-only, so an admin is authorised for those without also holding
// the Tickets messaging capability. Everything else keeps the existing gate
// exactly — an admin without tickets.messaging still cannot touch a WhatsApp
// channel's credentials, which is the point of that capability.
$rawIn = file_get_contents('php://input');
$isSlackRequest = MessagingProviderKind::tryFrom((string)(json_decode($rawIn, true)['provider'] ?? '')) === MessagingProviderKind::Slack;
if (!($isSlackRequest && sessionIsAdmin())) {
    requireModuleAccessJson('tickets');
    requireCapabilityJson(Cap::TICKETS_MESSAGING);
}

/**
 * Treat blank or all-asterisk values as "unchanged" so masked secrets aren't wiped.
 *
 * @param mixed $v  a submitted secret field; blank or all asterisks (the masked value) means unchanged
 */
function provided($v): bool
{
    $v = trim((string) $v);
    return $v !== '' && !preg_match('/^\*+$/', $v);
}

try {
    // Already read above for the authorisation decision — php://input can only
    // be consumed once, so re-reading it here would give an empty string.
    $data = json_decode($rawIn, true);
    if (!$data) {
        throw new Exception('Invalid request data');
    }

    $id          = $data['id'] ?? null;
    $name        = trim((string) ($data['name'] ?? ''));
    // The provider, as a MessagingProviderKind (4.0); null when the form sent an unknown one.
    $kind        = MessagingProviderKind::tryFrom((string)($data['provider'] ?? 'twilio'));
    $channelType = $data['channel_type'] ?? 'whatsapp';
    $phone       = trim((string) ($data['phone_number'] ?? ''));
    $ingress     = ($data['ingress_mode'] ?? 'direct') === 'relay' ? 'relay' : 'direct';
    $verifyToken = trim((string) ($data['verify_token'] ?? ''));
    $relaySecret = trim((string) ($data['relay_secret'] ?? ''));
    $isActive    = !empty($data['is_active']) ? 1 : 0;

    if ($name === '') {
        throw new Exception('Name is required');
    }
    // Web chat channels are made on Tickets -> Web chat, never here.
    if ($kind === null || !$kind->isUserCreatable()) {
        throw new Exception('Unknown provider');
    }
    // Slack and Telegram are each always their own channel type; nothing else
    // may claim either type (same reasoning as the Slack-only rule below).
    if ($kind === MessagingProviderKind::Slack) {
        $channelType = 'slack';
    } elseif ($channelType === 'slack') {
        throw new Exception('Only the Slack provider can create a Slack channel');
    } elseif ($kind === MessagingProviderKind::Telegram) {
        $channelType = 'telegram';
    } elseif ($channelType === 'telegram') {
        throw new Exception('Only the Telegram provider can create a Telegram channel');
    } elseif ($kind === MessagingProviderKind::Teams) {
        $channelType = 'teams';
    } elseif ($channelType === 'teams') {
        throw new Exception('Only the Teams provider can create a Teams channel');
    } elseif ($kind === MessagingProviderKind::Mattermost) {
        $channelType = 'mattermost';
    } elseif ($channelType === 'mattermost') {
        throw new Exception('Only the Mattermost provider can create a Mattermost channel');
    }

    // Mattermost: the support channel id is the reply/filter target, not a secret.
    $mmChannelId = trim((string)($data['mm_channel_id'] ?? ''));
    if ($kind === MessagingProviderKind::Mattermost && !preg_match('/^[a-z0-9]{26}$/', $mmChannelId)) {
        throw new Exception('The Mattermost channel ID must be 26 letters and digits (copy it from the channel\'s details).');
    }

    $conn = connectToDatabase();

    // On edit, the channel must be one this analyst may administer — otherwise an
    // analyst restricted to company A could re-point company B's channel (or its
    // credentials) at themselves. Shared-intake channels are administerable by
    // anyone holding the capability; see analystCanAccessChannel().
    if ($id && !analystCanAccessChannel($conn, (int) $_SESSION['analyst_id'], (int) $id)) {
        echo json_encode(['success' => false, 'error' => 'Channel not found']);
        exit;
    }

    // Pinned company (NULL = shared intake). Validate it's a real company.
    $tenantId = $data['tenant_id'] ?? null;
    if ($tenantId === '' || $tenantId === 0 || $tenantId === '0') {
        $tenantId = null;
    }
    if ($tenantId !== null) {
        $tenantId = (int) $tenantId;
        $chk = $conn->prepare("SELECT COUNT(*) FROM tenants WHERE id = ?");
        $chk->execute([$tenantId]);
        if ((int) $chk->fetchColumn() === 0) {
            $tenantId = null;
        }
    }
    // ...and it must be a company this analyst can actually reach. Refuse rather
    // than silently falling back to shared intake, which would quietly widen the
    // channel instead of failing.
    if (!analystCanAssignTenant($conn, (int) $_SESSION['analyst_id'], $tenantId)) {
        echo json_encode(['success' => false, 'error' => 'You do not have access to that company']);
        exit;
    }

    // Load existing (on edit) so blank/masked secret fields are preserved, not wiped.
    $cur = $id ? loadMessagingChannel($conn, (int) $id) : null;

    // Merge credentials: start from existing, overwrite only provided fields.
    $creds = $cur['credentials'] ?? [];
    if ($kind === MessagingProviderKind::Twilio) {
        if (provided($data['account_sid'] ?? '')) $creds['account_sid'] = trim($data['account_sid']);
        if (provided($data['auth_token'] ?? ''))  $creds['auth_token']  = trim($data['auth_token']);
    } elseif ($kind === MessagingProviderKind::Slack) {
        if (provided($data['bot_token'] ?? ''))      $creds['bot_token']      = trim($data['bot_token']);
        if (provided($data['signing_secret'] ?? '')) $creds['signing_secret'] = trim($data['signing_secret']);
        // Which Slack channel to listen to. NOT a secret, and blank must mean
        // "any channel the app is in" — so it is set from the raw value rather
        // than through provided(), which would treat blank as "leave as it was"
        // and make the setting impossible to clear.
        $watch = strtoupper(trim((string) ($data['watch_channel'] ?? '')));
        if ($watch !== '') {
            $creds['watch_channel'] = $watch;
        } else {
            unset($creds['watch_channel']);
        }
    } elseif ($kind === MessagingProviderKind::Telegram) {
        if (provided($data['bot_token'] ?? '')) $creds['bot_token'] = trim($data['bot_token']);
    } elseif ($kind === MessagingProviderKind::Mattermost) {
        $serverIn = rtrim(trim((string)($data['mm_server_url'] ?? '')), '/');
        // TRAP: the kept bot token goes only to the server it was saved for (includes/secret_targets.php).
        require_once __DIR__ . '/../../includes/secret_targets.php';
        secretTargetGuard(($creds['bot_token'] ?? '') !== '', provided($data['mm_bot_token'] ?? ''),
            ['server' => rtrim((string)($creds['server_url'] ?? ''), '/')], ['server' => $serverIn]);
        if ($serverIn !== '') $creds['server_url'] = $serverIn; else unset($creds['server_url']);
        if (provided($data['mm_bot_token'] ?? '')) $creds['bot_token'] = trim($data['mm_bot_token']);
    } elseif ($kind === MessagingProviderKind::Teams) {
        // Azure Bot App ID and tenant are identifiers; only the secret is write-only.
        $appIdIn = trim((string)($data['teams_app_id'] ?? ''));
        if ($appIdIn !== '') $creds['app_id'] = $appIdIn; else unset($creds['app_id']);
        $tenantIn = trim((string)($data['teams_tenant_id'] ?? ''));
        if ($tenantIn !== '') $creds['tenant_id'] = $tenantIn; else unset($creds['tenant_id']);
        if (provided($data['teams_app_secret'] ?? '')) $creds['app_secret'] = trim($data['teams_app_secret']);
    } else { // meta
        if (provided($data['phone_number_id'] ?? '')) $creds['phone_number_id'] = trim($data['phone_number_id']);
        if (provided($data['access_token'] ?? ''))     $creds['access_token']     = trim($data['access_token']);
        if (provided($data['app_secret'] ?? ''))       $creds['app_secret']       = trim($data['app_secret']);
    }
    // Optional Graph API version override (Meta only; not a secret). Blank = use the
    // built-in default, so an admin can bump it when Meta retires a version.
    $gv = trim((string) ($data['graph_version'] ?? ''));
    if ($gv !== '') {
        $creds['graph_version'] = $gv;
    } else {
        unset($creds['graph_version']);
    }
    $credsEncrypted = empty($creds) ? null : encryptValue(json_encode($creds));

    // verify_token + relay_secret are secrets too — encrypt at rest, and keep the
    // existing value if the field came in blank/masked on edit (write-only fields).
    $verifyPlain = provided($verifyToken) ? $verifyToken : (string) ($cur['verify_token'] ?? '');
    $relayPlain  = provided($relaySecret) ? $relaySecret : (string) ($cur['relay_secret'] ?? '');

    // Telegram's secret token (stored in verify_token): required, because
    // TelegramProvider::verifyWebhook() refuses every message without one, and
    // checked against Telegram's own rule (1-256 of A-Z a-z 0-9 _ -) here, where
    // the admin can fix it, rather than at Connect time as a Telegram error.
    if ($kind === MessagingProviderKind::Telegram) {
        if ($verifyPlain === '') {
            throw new Exception('A secret token is required for Telegram - type one or click Generate.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/', $verifyPlain)) {
            throw new Exception('The secret token may only use letters, numbers, - and _ (Telegram\'s rule), up to 256 characters.');
        }
        if (!$id && !provided($data['bot_token'] ?? '')) {
            throw new Exception('The bot token is required - copy it from @BotFather.');
        }
    }
    if ($kind === MessagingProviderKind::Mattermost) {
        if ($verifyPlain === '') {
            throw new Exception('An outgoing webhook token is required for Mattermost - copy it from the webhook you created, or click Generate.');
        }
        if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $verifyPlain)) {
            throw new Exception('The webhook token must be 8-64 letters and digits.');
        }
        if (!$id && !provided($data['mm_bot_token'] ?? '')) {
            throw new Exception('The bot access token is required.');
        }
    }
    $verifyToken = $verifyPlain === '' ? null : encryptValue($verifyPlain);
    $relaySecret = $relayPlain === ''  ? null : encryptValue($relayPlain);

    // channel_ref: Mattermost's support channel id.
    // TRAP: only write channel_ref for a provider that owns it here. Other
    //   providers keep their own value in it (Slack's workspace id), and a save
    //   that blanked it for them would quietly break a working channel.
    $setRef = $kind === MessagingProviderKind::Mattermost;

    if ($id) {
        $sql = "UPDATE messaging_channels SET
                    name = ?, channel_type = ?, provider = ?, phone_number = ?,
                    credentials = ?, verify_token = ?, ingress_mode = ?,
                    relay_secret = ?, tenant_id = ?, is_active = ?" . ($setRef ? ", channel_ref = ?" : "") . "
                WHERE id = ?";
        $args = [$name, $channelType, $kind->value, $phone, $credsEncrypted, $verifyToken,
                 $ingress, $relaySecret, $tenantId, $isActive];
        if ($setRef) $args[] = $mmChannelId;
        $args[] = (int) $id;
        $conn->prepare($sql)->execute($args);
        messagingSaveReplySignature($conn, (int) $id, $data);
        echo json_encode(['success' => true, 'id' => (int) $id, 'message' => 'Channel saved']);
    } else {
        $sql = "INSERT INTO messaging_channels
                    (name, channel_type, provider, phone_number, credentials,
                     verify_token, ingress_mode, relay_secret, tenant_id, is_active, channel_ref)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $conn->prepare($sql)->execute([
            $name, $channelType, $kind->value, $phone, $credsEncrypted, $verifyToken,
            $ingress, $relaySecret, $tenantId, $isActive, $setRef ? $mmChannelId : null,
        ]);
        $newId = (int) $conn->lastInsertId();
        messagingSaveReplySignature($conn, $newId, $data);
        echo json_encode(['success' => true, 'id' => $newId, 'message' => 'Channel created']);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

/**
 * GH #452: whether this channel's replies start with the analyst's name. Its own UPDATE,
 * only when sent and only once Database Verification has added the column, so a save on
 * an install part-way through an upgrade still saves everything else.
 */
function messagingSaveReplySignature(PDO $conn, int $channelId, array $data): void
{
    if (!array_key_exists('reply_signature', $data) || $channelId <= 0) return;
    require_once __DIR__ . '/../../includes/reply_sender.php';
    if (!replySenderReady($conn)) return;
    $mode = in_array($data['reply_signature'], ['none', 'name', 'name_team'], true) ? $data['reply_signature'] : 'none';
    $conn->prepare("UPDATE messaging_channels SET reply_signature = ? WHERE id = ?")->execute([$mode, $channelId]);
}
