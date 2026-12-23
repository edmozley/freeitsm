<?php
/**
 * API Endpoint: create/update a website chat widget.
 *
 * A widget is stored as two rows kept in step inside one transaction:
 *   messaging_channels  — the channel spine (name, company routing, active flag).
 *                         channel_type='webchat', provider='freeitsm' (no external
 *                         provider, no credentials).
 *   webchat_widgets     — the browser-facing config (public key, origins, greeting,
 *                         colour, launcher text, offline message, email gate).
 *
 * The widget_key is generated once on create and never changes (it's baked into the
 * customer's embed snippet). There are no secrets here, so nothing is encrypted.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/webchat/webchat.php';
require_once '../../includes/tenancy.php';   // tenancyColumnExists (GH #525)
require_once '../../includes/tenancy.php';
require_once '../../includes/i18n.php';
require_once '../../includes/ticket_priorities.php';
I18n::initFromSession();

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Web chat settings tab.
requireModuleAccessJson('tickets');
requireCapabilityJson(Cap::TICKETS_WEBCHAT);

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!$data) {
        throw new Exception('Invalid request data');
    }

    $id        = $data['id'] ?? null;              // webchat_widgets.id (edit only)
    $name      = trim((string) ($data['name'] ?? ''));
    $greeting  = trim((string) ($data['greeting'] ?? ''));
    $accent    = trim((string) ($data['accent_colour'] ?? ''));
    $launcher  = trim((string) ($data['launcher_text'] ?? ''));
    $offline   = trim((string) ($data['offline_message'] ?? ''));
    $origins   = trim((string) ($data['allowed_origins'] ?? ''));
    $reqEmail  = !empty($data['require_email']) ? 1 : 0;
    $isActive  = !empty($data['is_active']) ? 1 : 0;

    // Availability + email + AI controls.
    $calendarId  = $data['business_calendar_id'] ?? null;
    $calendarId  = ($calendarId === '' || $calendarId === 0 || $calendarId === '0') ? null : (int) $calendarId;
    $emailAway   = !empty($data['email_when_away']) ? 1 : 0;
    $aiEnabled   = !empty($data['ai_enabled']) ? 1 : 0;
    $aiMode      = ($data['ai_mode'] ?? 'assist') === 'deflect' ? 'deflect' : 'assist';
    $aiOfferAgent = !empty($data['ai_offer_agent']) ? 1 : 0;
    $aiOfferEmail = !empty($data['ai_offer_email']) ? 1 : 0;
    // GH #525: the AI's answers before it offers a person (0 = no limit), and whose name an analyst's reply shows.
    $aiMaxReplies  = max(0, min(50, (int) ($data['ai_max_replies'] ?? 0)));
    $agentNameMode = in_array($data['agent_name_mode'] ?? '', ['first', 'full', 'widget'], true) ? $data['agent_name_mode'] : 'first';
    // Written apart, and only once Database Verification has added the columns.
    // GH #605: may the visitor end the chat, and the status the ticket takes then (null = leave it).
    $allowEndChat = !empty($data['allow_end_chat']) ? 1 : 0;
    $showPictures = !empty($data['show_article_images']) ? 1 : 0;   // GH #605: pictures from the articles
    // Tell visitors an answer came from AI. Missing from the body = on (the default).
    $aiLabel      = (!array_key_exists('ai_label', $data) || !empty($data['ai_label'])) ? 1 : 0;
    $endStatusId  = (int) ($data['end_chat_status_id'] ?? 0);
    if ($endStatusId > 0) {
        $chk = $conn->prepare('SELECT id FROM ticket_statuses WHERE id = ? AND is_active = 1');
        $chk->execute([$endStatusId]);
        if (!$chk->fetchColumn()) throw new Exception('That ticket status no longer exists');
    }
    $saveHandoffSettings = function (int $widgetId) use ($conn, $aiMaxReplies, $agentNameMode, $allowEndChat, $endStatusId, $showPictures, $aiLabel): void {
        if (!tenancyColumnExists($conn, 'webchat_widgets', 'agent_name_mode')) return;
        $conn->prepare("UPDATE webchat_widgets SET ai_max_replies = ?, agent_name_mode = ? WHERE id = ?")
             ->execute([$aiMaxReplies, $agentNameMode, $widgetId]);
        if (!tenancyColumnExists($conn, 'webchat_widgets', 'allow_end_chat')) return;
        $conn->prepare("UPDATE webchat_widgets SET allow_end_chat = ?, end_chat_status_id = ? WHERE id = ?")
             ->execute([$allowEndChat, $endStatusId > 0 ? $endStatusId : null, $widgetId]);
        if (!tenancyColumnExists($conn, 'webchat_widgets', 'show_article_images')) return;
        $conn->prepare("UPDATE webchat_widgets SET show_article_images = ? WHERE id = ?")->execute([$showPictures, $widgetId]);
        if (!tenancyColumnExists($conn, 'webchat_widgets', 'ai_label')) return;
        $conn->prepare("UPDATE webchat_widgets SET ai_label = ? WHERE id = ?")->execute([$aiLabel, $widgetId]);
    };

    if ($name === '') {
        throw new Exception('Name is required');
    }
    // Accent, if given, must look like a hex colour so it's safe to drop into CSS later.
    if ($accent !== '' && !preg_match('/^#?[0-9a-fA-F]{3,8}$/', $accent)) {
        throw new Exception('Accent colour must be a hex value like #2563eb');
    }
    if ($accent !== '' && $accent[0] !== '#') {
        $accent = '#' . $accent;
    }
    // Normalise the origin list before storing, so the public gate can match exactly.
    $origins = implode("\n", webchatParseOrigins($origins));

    $conn = connectToDatabase();

    // Validate the chosen business-hours calendar actually exists (else treat as none).
    if ($calendarId !== null) {
        try {
            $ck = $conn->prepare("SELECT COUNT(*) FROM sla_calendars WHERE id = ?");
            $ck->execute([$calendarId]);
            if ((int) $ck->fetchColumn() === 0) {
                $calendarId = null;
            }
        } catch (Exception $e) { $calendarId = null; }
    }

    // Pinned company (NULL = shared / single-company install). Validate it's real.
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
    // ...and it must be a company this analyst can reach. Refuse rather than
    // silently falling back to shared, which would widen the widget instead of
    // failing — a widget is embedded on one client's website.
    if (!analystCanAssignTenant($conn, (int) $_SESSION['analyst_id'], $tenantId)) {
        echo json_encode(['success' => false, 'error' => 'You do not have access to that company']);
        exit;
    }
    // The business hours must be a calendar the widget's company can use: shared, or its own.
    if ($calendarId !== null && !in_array($calendarId, array_column(slaCalendarsFor($conn, $tenantId), 'id'), true)) {
        echo json_encode(['success' => false, 'error' => t('tickets.settings.sla_calendars.not_for_widget')]);
        exit;
    }

    $conn->beginTransaction();

    if ($id) {
        // Edit: find the existing widget + its channel, then update both rows.
        $cur = $conn->prepare("SELECT channel_id FROM webchat_widgets WHERE id = ?");
        $cur->execute([(int) $id]);
        $channelId = $cur->fetchColumn();
        if (!$channelId) {
            throw new Exception('Widget not found');
        }
        $channelId = (int) $channelId;

        // The widget being edited must belong to a company this analyst may
        // administer, or they could re-point another client's live widget.
        if (!analystCanAccessChannel($conn, (int) $_SESSION['analyst_id'], $channelId)) {
            throw new Exception('Widget not found');
        }

        $conn->prepare(
            "UPDATE messaging_channels
             SET name = ?, tenant_id = ?, is_active = ?
             WHERE id = ? AND channel_type = 'webchat'"
        )->execute([$name, $tenantId, $isActive, $channelId]);

        $conn->prepare(
            "UPDATE webchat_widgets
             SET allowed_origins = ?, greeting = ?, accent_colour = ?,
                 launcher_text = ?, offline_message = ?, require_email = ?,
                 business_calendar_id = ?, email_when_away = ?, ai_enabled = ?,
                 ai_mode = ?, ai_offer_agent = ?, ai_offer_email = ?
             WHERE id = ?"
        )->execute([
            $origins ?: null, $greeting ?: null, $accent ?: null,
            $launcher ?: null, $offline ?: null, $reqEmail,
            $calendarId, $emailAway, $aiEnabled, $aiMode, $aiOfferAgent, $aiOfferEmail,
            (int) $id,
        ]);
        $saveHandoffSettings((int) $id);

        $conn->commit();
        echo json_encode(['success' => true, 'id' => (int) $id, 'message' => 'Widget saved']);
    } else {
        // Create: the channel spine first, then the widget config with a fresh key.
        $conn->prepare(
            "INSERT INTO messaging_channels
                 (name, channel_type, provider, tenant_id, is_active)
             VALUES (?, 'webchat', 'freeitsm', ?, ?)"
        )->execute([$name, $tenantId, $isActive]);
        $channelId = (int) $conn->lastInsertId();

        // Vanishingly unlikely, but loop until the generated key is unique.
        do {
            $widgetKey = webchatGenerateKey();
            $exists = $conn->prepare("SELECT 1 FROM webchat_widgets WHERE widget_key = ?");
            $exists->execute([$widgetKey]);
        } while ($exists->fetchColumn());

        $conn->prepare(
            "INSERT INTO webchat_widgets
                 (channel_id, widget_key, allowed_origins, greeting, accent_colour,
                  launcher_text, offline_message, require_email, business_calendar_id,
                  email_when_away, ai_enabled, ai_mode, ai_offer_agent, ai_offer_email)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $channelId, $widgetKey, $origins ?: null, $greeting ?: null,
            $accent ?: null, $launcher ?: null, $offline ?: null, $reqEmail,
            $calendarId, $emailAway, $aiEnabled, $aiMode, $aiOfferAgent, $aiOfferEmail,
        ]);
        $newId = (int) $conn->lastInsertId();
        $saveHandoffSettings($newId);

        $conn->commit();
        echo json_encode([
            'success'       => true,
            'id'            => $newId,
            'widget_key'    => $widgetKey,
            'embed_snippet' => webchatEmbedSnippet($conn, $widgetKey),
            'message'       => 'Widget created',
        ]);
    }

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
