<?php
/**
 * Translate one ticket message into the analyst's language (includes/ticket_ai.php,
 * Enterprise readiness roadmap item 3).
 *
 *   POST {ticket_id, email_id}
 *   -> {success, lang, same, text, stored}   text null when it is already in your language
 *
 * Off until an administrator switches it on (Tickets -> Settings -> General -> AI reading
 * aids). The target is the caller's own FreeITSM language - never one they send. Gates, as
 * "Read it": ticket access (company and department scope), confidential tickets refused
 * unless Tickets -> Settings allows AI, and the ticket AI provider must be set up. Each call
 * is recorded in the AI activity log against the ticket; a stored translation costs nothing.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/ai_settings.php';
require_once '../../includes/ticket_ai.php';
require_once '../../includes/i18n.php';
I18n::initFromSession();
header('Content-Type: application/json');
@set_time_limit(180);

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}
csrfRequireWriteMethod();
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
$ticketId = (int)($input['ticket_id'] ?? 0);
$emailId  = (int)($input['email_id'] ?? 0);
require_once __DIR__ . '/../../includes/ai_activity.php';   // the AI activity log names the record
aiActivityRecordContext('ticket', $ticketId);
if ($ticketId <= 0 || $emailId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Ticket and message required']);
    exit;
}

try {
    $conn      = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    if (!analystCanAccessTicket($conn, $analystId, $ticketId)) {
        echo json_encode(['success' => false, 'error' => 'Ticket not found']);
        exit;
    }
    require_once __DIR__ . '/../../includes/ticket_sensitivity.php';
    if (!ticketAiAllowed($conn, $ticketId)) {
        echo json_encode(['success' => false, 'confidential' => true, 'error' => TICKET_AI_CONFIDENTIAL_ERROR]);
        exit;
    }
    if (!ticketAiSettings($conn)['translate_enabled']) {
        echo json_encode(['success' => false, 'error' => 'disabled']);
        exit;
    }
    require_once __DIR__ . '/../../includes/ai_provider.php';
    if (!aiConfigured(aiSettingsLoad($conn, TICKET_AI_NS))) {
        echo json_encode(['success' => false, 'error' => 'not_configured']);
        exit;
    }
    $r = ticketAiTranslateMessage($conn, $ticketId, $emailId, I18n::getLocale());
    // The source language named in the READER's language ("French" for an English reader).
    $key = ticketAiLangKey($r['lang']);
    $langName = $key !== '' && class_exists('Locale') ? (string)Locale::getDisplayLanguage($key, I18n::getLocale()) : '';
    if ($langName === '' || $langName === $key) $langName = strtoupper($key);
    echo json_encode(['success' => true, 'lang' => $r['lang'], 'lang_name' => $langName,
                      'same' => $r['same'], 'text' => $r['text'], 'stored' => $r['stored']], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    // The provider failed or answered nonsense - the original stays on screen.
    error_log('[tickets/ai_translate] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'provider_failed']);
} catch (Throwable $e) {
    error_log('[tickets/ai_translate] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not translate']);
}
