<?php
/**
 * Test system: keep a copy of FreeITSM from emailing real people (GH #632).
 *
 * A test install is usually made from a copy of the live database, so a switch kept
 * in the database would arrive from live set to "off" - exactly when it is needed.
 * These switches therefore live with the server, like FREEITSM_FORCE_LOCAL_LOGIN:
 * define() in db_config.php on a hand install, or the environment on Docker
 * (docker/config.php turns FREEITSM_TEST_* into these constants).
 *
 *   FREEITSM_TEST_SYSTEM        true - this is a test system. Every email's subject
 *                               starts "[TEST]", and only allowed addresses get mail.
 *   FREEITSM_TEST_MAIL_ALLOW    addresses that may still receive mail, and/or whole
 *                               domains written "@example.com", separated by commas.
 *   FREEITSM_TEST_MAIL_REDIRECT one address that receives, instead, every email meant
 *                               for anyone else - with a note saying who it was for.
 *                               Not set: those emails are not sent at all (logged).
 *   FREEITSM_TEST_MAIL_READ     true - still check mailboxes for new email. Off by
 *                               default: a copy of live has the live mailboxes'
 *                               sign-ins and would take customers' email out of them.
 *
 * Applied where an email leaves FreeITSM - the transports (imapSmtpSend,
 * gmailSendEmail, templateSendViaGraph, and the few files with a Graph call or
 * mail() of their own) - so every feature that sends is covered, including ones
 * added later that use those transports.
 * TRAP: a new way to send email (a new provider, a new direct sendMail/mail() call)
 * must call testMailGuard() / testMailGuardGraph() first - tests/test-system-mail.php
 * scans for direct sends that do not.
 */

/**
 * A switch from db_config.php (a constant) or, failing that, the environment. Only the
 * four names below - each checked by name, so a mistyped one can never be read (and
 * tests/config-not-load-bearing.php can see each is handled here).
 */
function testSystemValue(string $name): string
{
    switch ($name) {
        case 'FREEITSM_TEST_SYSTEM':        $v = defined('FREEITSM_TEST_SYSTEM') ? FREEITSM_TEST_SYSTEM : null; break;
        case 'FREEITSM_TEST_MAIL_ALLOW':    $v = defined('FREEITSM_TEST_MAIL_ALLOW') ? FREEITSM_TEST_MAIL_ALLOW : null; break;
        case 'FREEITSM_TEST_MAIL_REDIRECT': $v = defined('FREEITSM_TEST_MAIL_REDIRECT') ? FREEITSM_TEST_MAIL_REDIRECT : null; break;
        case 'FREEITSM_TEST_MAIL_READ':     $v = defined('FREEITSM_TEST_MAIL_READ') ? FREEITSM_TEST_MAIL_READ : null; break;
        default: return '';
    }
    if ($v !== null) return is_bool($v) ? ($v ? '1' : '') : trim((string)$v);
    $v = getenv($name);
    return $v === false ? '' : trim((string)$v);
}

/** "1", "true", "yes", "on" (any case) count as on; empty, "0", "false", "no", "off" as off. */
function testSystemTruthy(string $v): bool
{
    return $v !== '' && !in_array(strtolower($v), ['0', 'false', 'no', 'off'], true);
}

/** Is this install marked as a test system? */
function testSystemOn(): bool
{
    return testSystemTruthy(testSystemValue('FREEITSM_TEST_SYSTEM'));
}

/** May a test system still check mailboxes for new email? Always yes on a normal install. */
function testSystemMayReadMail(): bool
{
    return !testSystemOn() || testSystemTruthy(testSystemValue('FREEITSM_TEST_MAIL_READ'));
}

/** The redirect address, or '' when none (or not a valid address). */
function testMailRedirect(): string
{
    $a = strtolower(testSystemValue('FREEITSM_TEST_MAIL_REDIRECT'));
    return filter_var($a, FILTER_VALIDATE_EMAIL) ? $a : '';
}

/** The allow-list: lower-cased addresses and "@domain" entries. */
function testMailAllowList(): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower(testSystemValue('FREEITSM_TEST_MAIL_ALLOW'))) as $e) {
        if ($e === '') continue;
        if ($e[0] === '@' ? preg_match('/^@[a-z0-9.-]+\.[a-z]{2,}$/', $e) : filter_var($e, FILTER_VALIDATE_EMAIL)) $out[] = $e;
    }
    return array_values(array_unique($out));
}

/** The bare address in "Name <a@b.c>" or "a@b.c", lower-cased. */
function testMailBare(string $addr): string
{
    if (preg_match('/<([^>]+)>/', $addr, $m)) $addr = $m[1];
    return strtolower(trim($addr));
}

/**
 * May this address receive mail from a test system? The redirect address and every
 * allow-list entry may. "@example.com" matches that domain exactly, never
 * "x@mail.example.com" or "x@badexample.com".
 */
function testMailAllowed(string $addr): bool
{
    $a = testMailBare($addr);
    if ($a === '') return false;
    if ($a === testMailRedirect()) return true;
    $domain = '@' . substr($a, strrpos($a, '@') + 1);
    foreach (testMailAllowList() as $e) {
        if ($e === $a || ($e[0] === '@' && $e === $domain)) return true;
    }
    return false;
}

/**
 * Sorts recipient lists. Allowed addresses stay where they are; the rest are
 * "diverted": replaced by the redirect address once (in the first list that lost
 * someone), or dropped when there is none. Returns [lists, diverted addresses].
 *
 * @param array $lists  e.g. ['to' => ['a@x'], 'cc' => [...], 'bcc' => [...]], in order of preference
 */
function testMailSort(array $lists): array
{
    $redirect = testMailRedirect();
    $diverted = [];
    $placed = false;
    foreach ($lists as $k => $addrs) {
        $keep = [];
        $lost = false;
        foreach ($addrs as $a) {
            if (trim($a) === '') continue;
            if (testMailAllowed($a)) $keep[] = $a;
            else { $diverted[] = testMailBare($a); $lost = true; }
        }
        if ($lost && $redirect !== '' && !$placed) { $keep[] = $redirect; $placed = true; }
        $lists[$k] = $keep;
    }
    // A message needs someone in To: move the first copy recipient up if To lost everyone.
    $first = array_key_first($lists);
    if ($first !== null && !$lists[$first]) {
        foreach ($lists as $k => $addrs) {
            if ($k !== $first && $addrs) { $lists[$first][] = array_shift($lists[$k]); break; }
        }
    }
    return [$lists, array_values(array_unique($diverted))];
}

/** "[TEST] " in front of the subject, once. */
function testMailSubject(string $subject): string
{
    return stripos($subject, '[TEST]') === 0 ? $subject : '[TEST] ' . $subject;
}

/** The note put at the top of a redirected email, naming who it was meant for. */
function testMailNoteHtml(array $diverted): string
{
    $who = htmlspecialchars(implode(', ', $diverted), ENT_QUOTES, 'UTF-8');
    $tpl = function_exists('t') ? t('common.test_system.mail_note', ['who' => '{who}']) : '';
    if ($tpl === '' || $tpl === 'common.test_system.mail_note') $tpl = 'Sent from a test system. This email was meant for: {who}';
    $text = str_replace('{who}', $who, htmlspecialchars($tpl, ENT_QUOTES, 'UTF-8'));
    // Inline styles only: an email has no stylesheet or theme tokens.
    return '<div style="border:1px solid #d97706;background:#fef3c7;color:#78350f;padding:8px 12px;margin:0 0 12px 0;font-family:Arial,sans-serif;font-size:13px">'
        . $text . '</div>';
}

/** Records an email a test system did not send to everyone it was for (the PHP error log, as other mail failures). */
function testMailRecord(string $where, array $diverted, string $subject, bool $held): void
{
    if (!$diverted) return;
    error_log('FreeITSM test system: ' . ($held ? 'held' : 'redirected') . " email ($where) \"" . $subject . '" meant for ' . implode(', ', $diverted)
        . ($held ? ' - no FREEITSM_TEST_MAIL_REDIRECT, so it was not sent' : ' - sent to ' . testMailRedirect()));
}

/** Splits "a@x; b@y, c@z" into addresses. */
function testMailSplitList(string $list): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[;,]/', $list)), fn($a) => $a !== ''));
}

/**
 * For a transport that takes To and Cc as strings. Returns [to, cc, subject, body],
 * or null when no one may receive it (the caller then sends nothing and reports
 * success, as the email "went" - to nobody, on purpose). On a normal install it
 * returns everything unchanged.
 */
function testMailGuard(string $to, string $cc, string $subject, string $htmlBody, string $where): ?array
{
    if (!testSystemOn()) return [$to, $cc, $subject, $htmlBody];
    [$lists, $diverted] = testMailSort(['to' => testMailSplitList($to), 'cc' => testMailSplitList($cc)]);
    $subject = testMailSubject($subject);
    if (!$lists['to'] && !$lists['cc']) { testMailRecord($where, $diverted, $subject, true); return null; }
    if ($diverted) { $htmlBody = testMailNoteHtml($diverted) . $htmlBody; testMailRecord($where, $diverted, $subject, false); }
    return [implode(', ', $lists['to']), implode(', ', $lists['cc']), $subject, $htmlBody];
}

/**
 * For a Microsoft Graph sendMail body (['message' => [...], 'saveToSentItems' => ...]).
 * Returns it rewritten, or null when no one may receive it.
 */
function testMailGuardGraph(array $body, string $where): ?array
{
    if (!testSystemOn()) return $body;
    $m = $body['message'] ?? [];
    $read = fn(string $k) => array_map(fn($r) => (string)($r['emailAddress']['address'] ?? ''), $m[$k] ?? []);
    [$lists, $diverted] = testMailSort(['toRecipients' => $read('toRecipients'), 'ccRecipients' => $read('ccRecipients'), 'bccRecipients' => $read('bccRecipients')]);
    $m['subject'] = testMailSubject((string)($m['subject'] ?? ''));
    if (!$lists['toRecipients'] && !$lists['ccRecipients'] && !$lists['bccRecipients']) { testMailRecord($where, $diverted, $m['subject'], true); return null; }
    $orig = [];   // keep a kept recipient's own entry (its display name too)
    foreach (['toRecipients', 'ccRecipients', 'bccRecipients'] as $k) foreach ($m[$k] ?? [] as $r) $orig[testMailBare((string)($r['emailAddress']['address'] ?? ''))] = $r;
    foreach ($lists as $k => $addrs) {
        if ($addrs) $m[$k] = array_map(fn($a) => $orig[testMailBare($a)] ?? ['emailAddress' => ['address' => $a]], $addrs);
        else unset($m[$k]);
    }
    if ($diverted) {
        $isHtml = strtolower((string)($m['body']['contentType'] ?? 'HTML')) === 'html';
        $note = testMailNoteHtml($diverted);
        $m['body']['content'] = ($isHtml ? $note : trim(strip_tags($note)) . "\n\n") . (string)($m['body']['content'] ?? '');
        testMailRecord($where, $diverted, $m['subject'], false);
    }
    $body['message'] = $m;
    return $body;
}
