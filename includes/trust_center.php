<?php
/**
 * System -> Trust Center (Enterprise readiness roadmap item 5, decided with Ed 22 Dec 2026).
 *
 * IN PLAIN TERMS
 * --------------
 * One page of FACTS about this install for the people who have to vouch for it - an
 * auditor, a data protection officer, a security lead: which AI features are switched on,
 * which provider each one sends to and where, what the AI activity log keeps, whether
 * confidential tickets are kept from AI, and the security picture (two-step sign-in,
 * encryption of stored secrets, the ways in). Each line links to the setting behind it.
 *
 * THE RULES
 * ---------
 *  - READ ONLY. Every fact is read from the settings at the moment the page opens, so it can
 *    never disagree with them. Nothing here changes a setting except who may open the page.
 *  - Facts, never claims. The page says "prompts are not kept", never "compliant with ..." -
 *    the organisation running FreeITSM is the one with the obligations and makes the judgement.
 *  - Who may open it: System -> Trust Center -> "Who can open this page" -
 *    'admins' (default), 'named' (administrators and the people chosen), or 'all' (every
 *    active analyst). Admins only by default because the page lists security gaps as well as
 *    strengths - useful to an auditor, and to anyone looking for a way in.
 *    TRAP: an administrator may ALWAYS open it - a named list that leaves admins out would
 *    lock the people who can fix what it shows out of seeing it.
 *
 * @wiki Trust-Center
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/tenancy.php';   // tenancyColumnExists()

const TRUST_CENTER_ACCESS_CHOICES = ['admins', 'named', 'all'];

/** The access settings with their defaults: ['access' => 'admins', 'people' => [ids]]. */
function trustCenterSettings(PDO $conn): array
{
    $s = ['access' => 'admins', 'people' => []];
    try {
        $st = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('trust_center_access', 'trust_center_people')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['setting_key'] === 'trust_center_access' && in_array($r['setting_value'], TRUST_CENTER_ACCESS_CHOICES, true)) $s['access'] = $r['setting_value'];
            if ($r['setting_key'] === 'trust_center_people') {
                $ids = json_decode((string)$r['setting_value'], true);
                if (is_array($ids)) $s['people'] = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
            }
        }
    } catch (Throwable $e) { /* defaults: administrators only - the safe direction */ }
    return $s;
}

/** May this analyst open the Trust Center? Administrators always (see the TRAP above). */
function trustCenterAllowed(PDO $conn, int $analystId): bool
{
    if ($analystId <= 0) return false;
    try {
        $st = $conn->prepare('SELECT is_active FROM analysts WHERE id = ?');
        $st->execute([$analystId]);
        if ((int)$st->fetchColumn() !== 1) return false;
        if (analystIsAdmin($conn, $analystId)) return true;
    } catch (Throwable $e) {
        return false;   // fail closed
    }
    $s = trustCenterSettings($conn);
    if ($s['access'] === 'all') return true;
    if ($s['access'] === 'named') return in_array($analystId, $s['people'], true);
    return false;
}

/** One fact line. $state: ok | warn | off | info. */
function trustCenterRow(string $text, string $state = 'info', ?string $link = null, ?string $detail = null): array
{
    return ['text' => $text, 'state' => $state, 'link' => $link, 'detail' => $detail];
}

/** A translated string from system.trust.*. */
function trustT(string $k, array $p = []): string
{
    return t('system.trust.' . $k, $p);
}

/** The host a configured AI feature sends to - shown, so "where does it go" has an answer. */
function trustCenterAiHost(array $cfg): string
{
    try {
        $url = AiProvider::fromConfig($cfg)->chatUrl($cfg);
        $host = (string)parse_url($url, PHP_URL_HOST);
        return $host !== '' ? $host : '-';
    } catch (Throwable $e) {
        return '-';
    }
}

/**
 * The AI facts: every AI feature (the one registry, aiSettingsRegistry()) with whether it is
 * set up, its provider, model and the host it sends to; then confidential tickets, and what
 * the AI activity log keeps.
 */
function trustCenterAiFacts(PDO $conn): array
{
    require_once __DIR__ . '/ai_settings.php';
    require_once __DIR__ . '/ai_activity.php';
    $features = [];
    $on = 0;
    foreach (aiSettingsRegistry() as $ns => $entry) {
        $label = t('system.ai_activity.features.' . $ns);
        if ($label === 'system.ai_activity.features.' . $ns) $label = (string)($entry['label'] ?? $ns);
        $row = ['ns' => $ns, 'label' => $label, 'on' => false, 'provider' => null, 'model' => null, 'host' => null];
        try {
            $cfg = aiSettingsLoad($conn, $ns);
            if (aiConfigured($cfg)) {
                $on++;
                $row = ['on' => true, 'provider' => AiProvider::fromConfig($cfg)->label(), 'model' => (string)$cfg['model'], 'host' => trustCenterAiHost($cfg)] + $row;
            }
        } catch (Throwable $e) { /* counts as not set up */ }
        $features[] = $row;
    }

    $rows = [];
    $rows[] = trustCenterRow(trustT('ai.no_telemetry'), 'ok');
    $rows[] = trustCenterRow($on ? trustT('ai.features_on', ['n' => $on, 'of' => count($features)]) : trustT('ai.features_none'), $on ? 'info' : 'ok');

    require_once __DIR__ . '/ticket_sensitivity.php';
    $rows[] = ticketAiConfidentialPolicy($conn) === 'allow'
        ? trustCenterRow(trustT('ai.confidential_allow'), 'warn', 'tickets/settings/?tab=general')
        : trustCenterRow(trustT('ai.confidential_block'), 'ok', 'tickets/settings/?tab=general');

    // Roadmap item 5 stage 2: are the people talking to AI told so? Web chat widgets that answer
    // with AI, and whether each says an answer came from AI; then the portal's own AI page.
    try {
        $hasLabel = tenancyColumnExists($conn, 'webchat_widgets', 'ai_label');
        $w = $conn->query('SELECT COUNT(*) AS n' . ($hasLabel ? ', SUM(w.ai_label = 0) AS unlabelled' : ', 0 AS unlabelled')
            . ' FROM webchat_widgets w JOIN messaging_channels c ON c.id = w.channel_id WHERE c.is_active = 1 AND w.ai_enabled = 1')->fetch(PDO::FETCH_ASSOC);
        $n = (int)($w['n'] ?? 0);
        $unlabelled = (int)($w['unlabelled'] ?? 0);
        if ($n) {
            $rows[] = $unlabelled
                ? trustCenterRow(trustT('ai.webchat_unlabelled', ['n' => $unlabelled, 'of' => $n]), 'warn', 'tickets/settings/?tab=webchat')
                : trustCenterRow(trustT('ai.webchat_labelled', ['n' => $n]), 'ok', 'tickets/settings/?tab=webchat');
        }
    } catch (Throwable $e) { /* no web chat tables yet: nothing to say */ }
    try {
        require_once __DIR__ . '/self_service_settings.php';
        $rows[] = !empty(selfServicePortalSettings($conn)['ai_page'])
            ? trustCenterRow(trustT('ai.portal_page_on'), 'ok', 'system/self-service/')
            : trustCenterRow(trustT('ai.portal_page_off'), 'info', 'system/self-service/');
    } catch (Throwable $e) { /* the portal settings could not be read */ }

    if (aiActivityReady($conn)) {
        $s = aiActivitySettings($conn);
        $keep = (int)$s['ai_activity_keep_days'];
        $rows[] = trustCenterRow($keep > 0 ? trustT('ai.log_on', ['days' => $keep]) : trustT('ai.log_forever'), 'ok', 'system/ai-activity/');
        $text = (int)$s['ai_activity_text_days'];
        $readers = count(aiActivityTextReaders($s));
        $rows[] = $text > 0
            ? trustCenterRow(trustT('ai.text_kept', ['days' => $text, 'n' => $readers]), 'info', 'system/ai-activity/#settings')
            : trustCenterRow(trustT('ai.text_off'), 'ok', 'system/ai-activity/#settings');
        if ($s['ai_activity_file'] === '1') $rows[] = trustCenterRow(trustT('ai.siem_on'), 'info', 'system/ai-activity/#settings');
    } else {
        $rows[] = trustCenterRow(trustT('ai.log_not_ready'), 'warn', 'system/db-verify/');
    }
    return ['rows' => $rows, 'features' => $features];
}

/** The security facts: two-step sign-in, encryption of stored secrets, the connection, the ways in. */
function trustCenterSecurityFacts(PDO $conn): array
{
    $rows = [];
    try {
        $n = (int)$conn->query('SELECT COUNT(*) FROM analysts WHERE is_active = 1')->fetchColumn();
        $mfa = (int)$conn->query('SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND totp_enabled = 1')->fetchColumn();
        $adminsNoMfa = (int)$conn->query('SELECT COUNT(*) FROM analysts WHERE is_active = 1 AND is_admin = 1 AND (totp_enabled = 0 OR totp_enabled IS NULL)')->fetchColumn();
        $rows[] = trustCenterRow(trustT('sec.mfa', ['n' => $mfa, 'of' => $n]), $mfa === $n ? 'ok' : 'info', 'system/analysts/');
        if ($adminsNoMfa) $rows[] = trustCenterRow(trustT('sec.admins_no_mfa', ['n' => $adminsNoMfa]), 'warn', 'system/security-overview/');
    } catch (Throwable $e) {
        $rows[] = trustCenterRow(trustT('could_not_read'), 'warn');
    }

    require_once __DIR__ . '/encryption.php';
    $keyOk = false;
    try { $keyOk = strlen((string)getEncryptionKey()) === 32; } catch (Throwable $e) { $keyOk = false; }
    $rows[] = $keyOk ? trustCenterRow(trustT('sec.encryption_on'), 'ok', 'system/encryption/')
                     : trustCenterRow(trustT('sec.encryption_off'), 'warn', 'system/encryption/');

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (PHP_SAPI !== 'cli') $rows[] = $https ? trustCenterRow(trustT('sec.https_on'), 'ok') : trustCenterRow(trustT('sec.https_off'), 'warn');

    // The ways in, summarised from System -> Security overview (one source, never a copy).
    try {
        require_once __DIR__ . '/security_overview.php';
        $doors = securityOverview($conn)['doors'];
        $open = count(array_filter($doors, fn($d) => ($d['state'] ?? 'on') !== 'off'));
        $flagged = count(array_filter($doors, fn($d) => !empty($d['warn'])));
        $rows[] = trustCenterRow(trustT('sec.doors', ['n' => $open, 'of' => count($doors)]), 'info', 'system/security-overview/');
        $rows[] = $flagged ? trustCenterRow(trustT('sec.doors_warn', ['n' => $flagged]), 'warn', 'system/security-overview/')
                           : trustCenterRow(trustT('sec.doors_clean'), 'ok', 'system/security-overview/');
    } catch (Throwable $e) {
        error_log('[trust_center] security overview: ' . $e->getMessage());
    }
    $rows[] = trustCenterRow(trustT('sec.signins_logged'), 'ok', 'reporting/logs/logins/');
    return ['rows' => $rows];
}

/** The whole page: the install, then AI and security. */
function trustCenterFacts(PDO $conn): array
{
    $version = '';
    try { require_once __DIR__ . '/version.php'; $version = freeitsmVersion(); } catch (Throwable $e) {}
    return [
        'version'   => $version,
        'generated' => gmdate('Y-m-d H:i:s'),
        'ai'        => trustCenterAiFacts($conn),
        'security'  => trustCenterSecurityFacts($conn),
    ];
}
