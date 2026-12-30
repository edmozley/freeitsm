<?php
/**
 * Forms debug mode (GH #673) - who it is on for.
 *
 * Forms -> Settings -> Access -> Debug mode is switched on by an ADMIN, and is then
 * on for THAT admin only: system_settings `forms_debug_analyst` holds their analyst id,
 * or '' when off. Everybody else sees nothing - no toggle, no script - because a
 * recording holds everything typed into a form, unmasked, and the fewer people who can
 * start one the better. Another admin turning it on takes it over; turning it off
 * clears it for everyone.
 *
 * The portal asks the same question: a portal page and the analyst side share one PHP
 * session (ss_user_id and analyst_id sit side by side in it), so an admin signed in to
 * both in one browser is recognised on the portal by their analyst_id - no account
 * linking, and a portal user who is not that admin never qualifies.
 *
 * @wiki Form-Debug-Mode-Developer-Guide
 */

const FORM_DEBUG_SETTING = 'forms_debug_analyst';

/** The analyst debug mode is on for, or 0 when it is off. */
function formDebugOwner(PDO $conn): int
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([FORM_DEBUG_SETTING]);
        return (int)$st->fetchColumn();
    } catch (PDOException $e) {
        return 0;   // no settings table yet: off
    }
}

/**
 * Is debug mode on for this analyst? Only when they are the one who switched it on AND
 * are still an active administrator - a demoted or disabled admin loses it at once.
 *
 * @param ?int $analystId  the signed-in analyst, or null when there is none
 */
function formDebugAllowed(PDO $conn, ?int $analystId): bool
{
    if (!$analystId || formDebugOwner($conn) !== $analystId) return false;
    $st = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_admin = 1 AND is_active = 1");
    $st->execute([$analystId]);
    return (bool)$st->fetchColumn();
}

/**
 * Switch debug mode on (for this admin) or off. The caller has checked they are an admin.
 */
function formDebugSet(PDO $conn, int $analystId, bool $on): void
{
    $value = $on ? (string)$analystId : '';
    $st = $conn->prepare("UPDATE system_settings SET setting_value = ?, updated_datetime = UTC_TIMESTAMP() WHERE setting_key = ?");
    $st->execute([$value, FORM_DEBUG_SETTING]);
    if ($st->rowCount() === 0) {
        $chk = $conn->prepare("SELECT 1 FROM system_settings WHERE setting_key = ?");
        $chk->execute([FORM_DEBUG_SETTING]);
        if (!$chk->fetchColumn()) {
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_datetime) VALUES (?, ?, UTC_TIMESTAMP())")
                 ->execute([FORM_DEBUG_SETTING, $value]);
        }
    }
}

/**
 * The tags a page prints when debug mode is on for the person looking at it: the
 * recorder and its settings. Prints nothing otherwise, so a page without debug mode
 * is byte-for-byte what it was.
 *
 * @param string $page     'fill' (analyst) or 'portal'
 * @param string $apiBase  the path to api/forms/ from this page
 * @param string $jsBase   the path to assets/js/ from this page
 */
function formDebugTags(PDO $conn, ?int $analystId, string $page, string $apiBase, string $jsBase): string
{
    if (!formDebugAllowed($conn, $analystId)) return '';
    require_once __DIR__ . '/version.php';
    // Translated here, not through window.t(): the portal page does not load the
    // Forms strings, and the recorder must read the same on both sides.
    $strings = [];
    foreach (['record', 'record_title', 'stop', 'stop_title', 'banner', 'file_warning'] as $k) {
        $strings[$k] = t('forms.debug.' . $k);
    }
    // The file's warning in English too: whoever the file is sent to may not read
    // the language of the person who recorded it.
    $strings['file_warning_en'] = 'NOT MASKED: this file contains everything typed into the form while it was being recorded - names, addresses, anything - so that the problem can be traced. Only send it to someone if you are authorised to share that information.';
    $cfg = ['page' => $page, 'api' => $apiBase . 'debug.php', 'version' => FREEITSM_VERSION, 'strings' => $strings];
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
    $css = dirname(rtrim($jsBase, '/')) . '/css/form-debug.css?v=1';
    return '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES) . '">'
         . '<script>window.FORM_DEBUG = ' . json_encode($cfg, $flags) . ';</script>'
         . '<script src="' . htmlspecialchars($jsBase, ENT_QUOTES) . 'form-debug.js?v=2"></script>';
}
