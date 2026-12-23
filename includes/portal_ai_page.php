<?php
/**
 * The self-service portal's "How AI is used" page (Enterprise readiness roadmap item 5,
 * stage 2 - decided with Ed 22 Dec 2026: the statement lives on the website, the wiki and
 * in the install itself).
 *
 * IN PLAIN TERMS
 * --------------
 * The people a team supports can read, in their own words, which AI features are switched
 * on, which provider each one sends to, whether confidential tickets are kept from AI and
 * what is recorded about AI use. The facts are the SAME ones System -> Trust Center shows
 * (trustCenterAiFacts(), one source, never a copy), worded for a requester instead of an
 * auditor.
 *
 * THE RULES
 * ---------
 *  - OFF unless an administrator switches it on (System -> Self-service portal ->
 *    "Show a How AI is used page"): nothing new appears on a portal by surprise.
 *  - AI facts ONLY. The Trust Center's security facts (who lacks two-step sign-in, the
 *    ways in, flagged doors) are never shown here - they help an auditor and an attacker
 *    alike, and a portal is open to everyone the team supports.
 *    TRAP: do not "simply" call trustCenterFacts() here - it includes the security half.
 *  - Facts, never claims, as on the Trust Center.
 *
 * @wiki AI-Transparency
 */
require_once __DIR__ . '/self_service_settings.php';
require_once __DIR__ . '/trust_center.php';

/** Is the page switched on? Fails closed. (Every signed-in portal user may read it then.) */
function portalAiPageAllowed(PDO $conn): bool
{
    try {
        return !empty(selfServicePortalSettings($conn)['ai_page']);
    } catch (Throwable $e) {
        error_log('portal_ai_page: ' . $e->getMessage());
        return false;
    }
}

/**
 * The facts for the page, in the requester's words:
 *   features: [['label','provider','model','host']] - only those switched on
 *   lines:    [['text','state']] - confidential tickets, the log, prompts kept
 */
function portalAiPageFacts(PDO $conn): array
{
    $ai = trustCenterAiFacts($conn);
    $on = array_values(array_filter($ai['features'], fn($f) => !empty($f['on'])));

    $lines = [];
    $lines[] = ['text' => t('self-service.ai_page.no_telemetry'), 'state' => 'ok'];

    require_once __DIR__ . '/ticket_sensitivity.php';
    $lines[] = ticketAiConfidentialPolicy($conn) === 'allow'
        ? ['text' => t('self-service.ai_page.confidential_allow'), 'state' => 'info']
        : ['text' => t('self-service.ai_page.confidential_block'), 'state' => 'ok'];

    require_once __DIR__ . '/ai_activity.php';
    if (aiActivityReady($conn)) {
        $s = aiActivitySettings($conn);
        $keep = (int)$s['ai_activity_keep_days'];
        $lines[] = ['text' => $keep > 0 ? t('self-service.ai_page.log_on', ['days' => $keep]) : t('self-service.ai_page.log_forever'), 'state' => 'info'];
        $text = (int)$s['ai_activity_text_days'];
        $lines[] = $text > 0
            ? ['text' => t('self-service.ai_page.text_kept', ['days' => $text]), 'state' => 'info']
            : ['text' => t('self-service.ai_page.text_off'), 'state' => 'ok'];
    }
    return ['features' => $on, 'lines' => $lines];
}
