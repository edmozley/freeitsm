<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A test system's mail guard (GH #632) - includes/test_system.php.
 *
 *   php tests/test-system-mail.php
 *
 * Needs no database and sends nothing. The switches are set with putenv() for each
 * case (a db_config.php define() would win, so the test stops if one is defined).
 *
 *  1. Off: every email goes out exactly as it was.
 *  2. On: allowed addresses and @domains keep their mail, the rest goes to the redirect
 *     address once, with a note naming them; a domain matches exactly; no redirect =
 *     they are dropped, and nobody left = nothing sent; the subject starts [TEST] once;
 *     To is never left empty when a copy recipient remains.
 *  3. Microsoft Graph messages: the same, with To/Cc/Bcc and display names kept.
 *  4. Mailboxes are not checked on a test system unless FREEITSM_TEST_MAIL_READ says so.
 *  5. The SMTP sender really stops: with nobody allowed it returns before connecting
 *     (a mailbox pointed at a closed port would otherwise fail).
 *  6. Scan: every file that hands an email to a provider calls the guard. A new direct
 *     sendMail/mail()/Gmail send without it fails here.
 *
 * @wiki Test-System-Developer-Guide
 */
$root = dirname(__DIR__);
require_once $root . '/includes/test_system.php';
require_once $root . '/includes/mailbox_imap.php';

$pass = 0; $fail = 0;
function tsOk(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] $what\n"; }
    else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
foreach (['FREEITSM_TEST_SYSTEM', 'FREEITSM_TEST_MAIL_ALLOW', 'FREEITSM_TEST_MAIL_REDIRECT', 'FREEITSM_TEST_MAIL_READ'] as $k) {
    if (defined($k)) { echo "(skipped: $k is defined in a config file, so putenv() cannot set the cases)\n"; exit(0); }
}
function tsSet(array $env): void
{
    foreach (['FREEITSM_TEST_SYSTEM', 'FREEITSM_TEST_MAIL_ALLOW', 'FREEITSM_TEST_MAIL_REDIRECT', 'FREEITSM_TEST_MAIL_READ'] as $k) {
        putenv(isset($env[$k]) ? "$k=" . $env[$k] : $k);
    }
}

echo "Test system mail guard (GH #632)\n" . str_repeat('=', 60) . "\n";

// 1. Off
tsSet([]);
$g = testMailGuard('cust@client.example, other@client.example', 'boss@client.example', 'Your ticket', '<p>Hi</p>', 'test');
tsOk('off: the email is unchanged', $g === ['cust@client.example, other@client.example', 'boss@client.example', 'Your ticket', '<p>Hi</p>'], json_encode($g));
tsOk('off: mailboxes are checked as normal', testSystemMayReadMail());
tsOk('off: "0" also means off', (function () { tsSet(['FREEITSM_TEST_SYSTEM' => '0']); return !testSystemOn(); })());

// 2. On, with a redirect and an allow-list
$on = ['FREEITSM_TEST_SYSTEM' => '1', 'FREEITSM_TEST_MAIL_REDIRECT' => 'IT-Test@Example.com', 'FREEITSM_TEST_MAIL_ALLOW' => 'alex@example.com, @test.example.com'];
tsSet($on);
$g = testMailGuard('Cust <cust@client.example>; Alex@Example.com', 'boss@client.example', 'Your ticket', '<p>Hi</p>', 'test');
tsOk('on: an allowed address keeps its mail and the others become the redirect address, once', $g !== null && $g[0] === 'Alex@Example.com, it-test@example.com' && $g[1] === '', json_encode($g));
tsOk('on: the subject starts [TEST]', $g !== null && $g[2] === '[TEST] Your ticket', $g[2] ?? '');
tsOk('on: the body starts with a note naming who it was meant for', $g !== null && strpos($g[3], 'cust@client.example, boss@client.example') !== false && substr($g[3], -9) === '<p>Hi</p>', $g[3] ?? '');
tsOk('on: [TEST] is not added twice', testMailSubject('[TEST] Re: x') === '[TEST] Re: x');
$g = testMailGuard('dev@test.example.com', '', 'S', 'B', 'test');
tsOk('on: an allowed domain keeps its mail, with no note', $g !== null && $g[0] === 'dev@test.example.com' && $g[3] === 'B', json_encode($g));
tsOk('on: a domain matches exactly - not a sub-domain', !testMailAllowed('x@mail.test.example.com'));
tsOk('on: a domain matches exactly - not a longer name ending the same', !testMailAllowed('x@badtest.example.com'));
tsOk('POSITIVE CONTROL: the redirect address itself may always get mail', testMailAllowed('it-test@example.com'));
$g = testMailGuard('cust@client.example', 'alex@example.com', 'S', 'B', 'test');
tsOk('on: To that lost everyone gets the redirect address; the allowed copy stays a copy', $g !== null && $g[0] === 'it-test@example.com' && $g[1] === 'alex@example.com', json_encode($g));

// ... without a redirect address
tsSet(['FREEITSM_TEST_SYSTEM' => 'yes', 'FREEITSM_TEST_MAIL_ALLOW' => 'alex@example.com']);
tsOk('no redirect: an email only for others is not sent at all', testMailGuard('cust@client.example', 'boss@client.example', 'S', 'B', 'test') === null);
$g = testMailGuard('cust@client.example', 'alex@example.com', 'S', 'B', 'test');
tsOk('no redirect: the allowed copy recipient is moved up to To, the rest dropped', $g !== null && $g[0] === 'alex@example.com' && $g[1] === '', json_encode($g));
tsSet(['FREEITSM_TEST_SYSTEM' => '1']);
tsOk('nothing configured but the switch: nobody gets email', testMailGuard('alex@example.com', '', 'S', 'B', 'test') === null);
tsSet(['FREEITSM_TEST_SYSTEM' => '1', 'FREEITSM_TEST_MAIL_REDIRECT' => 'not an address', 'FREEITSM_TEST_MAIL_ALLOW' => 'junk, @nodot, ok@example.com']);
tsOk('a redirect that is not an address is ignored', testMailRedirect() === '');
tsOk('allow-list entries that are not addresses or @domains are ignored', testMailAllowList() === ['ok@example.com'], json_encode(testMailAllowList()));

// 3. Microsoft Graph
tsSet($on);
$msg = ['message' => [
    'subject' => 'Closed',
    'body' => ['contentType' => 'HTML', 'content' => '<p>Done</p>'],
    'toRecipients' => [['emailAddress' => ['address' => 'cust@client.example', 'name' => 'Cust']], ['emailAddress' => ['address' => 'alex@example.com', 'name' => 'Alex']]],
    'ccRecipients' => [['emailAddress' => ['address' => 'boss@client.example']]],
    'bccRecipients' => [['emailAddress' => ['address' => 'dev@test.example.com', 'name' => 'Dev']]],
], 'saveToSentItems' => true];
$g = testMailGuardGraph($msg, 'test');
$addr = fn($k) => array_map(fn($r) => $r['emailAddress']['address'], $g['message'][$k] ?? []);
tsOk('Graph: To keeps the allowed address (with its name) and gains the redirect', $g !== null && $addr('toRecipients') === ['alex@example.com', 'it-test@example.com'] && ($g['message']['toRecipients'][0]['emailAddress']['name'] ?? '') === 'Alex', json_encode($g['message']['toRecipients'] ?? null));
tsOk('Graph: a Cc that lost everyone is removed', $g !== null && !isset($g['message']['ccRecipients']));
tsOk('Graph: an allowed Bcc stays', $g !== null && $addr('bccRecipients') === ['dev@test.example.com']);
tsOk('Graph: subject [TEST], note first, other fields kept', $g !== null && $g['message']['subject'] === '[TEST] Closed' && strpos($g['message']['body']['content'], 'cust@client.example, boss@client.example') !== false && $g['saveToSentItems'] === true);
$text = $msg; $text['message']['body'] = ['contentType' => 'Text', 'content' => 'Done'];
$g = testMailGuardGraph($text, 'test');
tsOk('Graph: a plain-text body gets a plain-text note', $g !== null && strpos($g['message']['body']['content'], '<') === false && substr($g['message']['body']['content'], -4) === 'Done', $g['message']['body']['content'] ?? '');
tsSet(['FREEITSM_TEST_SYSTEM' => '1', 'FREEITSM_TEST_MAIL_ALLOW' => 'alex@example.com']);
$only = ['message' => ['subject' => 'x', 'toRecipients' => [['emailAddress' => ['address' => 'cust@client.example']]]]];
tsOk('Graph: nobody allowed and no redirect = not sent', testMailGuardGraph($only, 'test') === null);
tsSet([]);
tsOk('Graph off: unchanged', testMailGuardGraph($msg, 'test') === $msg);

// 4. Reading mailboxes
tsSet(['FREEITSM_TEST_SYSTEM' => '1']);
tsOk('on: mailboxes are not checked by default', !testSystemMayReadMail());
tsSet(['FREEITSM_TEST_SYSTEM' => '1', 'FREEITSM_TEST_MAIL_READ' => '1']);
tsOk('on: FREEITSM_TEST_MAIL_READ=1 checks them again', testSystemMayReadMail());

// 5. The SMTP sender stops before connecting. Port 9 on 127.0.0.1: nothing listens, so
//    any attempt to connect fails - the control proves that.
$box = ['smtp_server' => '127.0.0.1', 'smtp_port' => 9, 'smtp_encryption' => 'none', 'target_mailbox' => 'desk@example.com'];
tsSet(['FREEITSM_TEST_SYSTEM' => '1']);
$err = null;
try { imapSmtpSend($box, 'cust@client.example', '', 'S', 'B'); } catch (Throwable $e) { $err = $e->getMessage(); }
tsOk('SMTP: with nobody allowed, imapSmtpSend() returns without connecting', $err === null, (string)$err);
tsSet([]);
$err = null;
try { imapSmtpSend($box, 'cust@client.example', '', 'S', 'B'); } catch (Throwable $e) { $err = $e->getMessage(); }
tsOk('CONTROL: switched off, the same call tries to connect (and fails on the closed port)', $err !== null);

// 6. Scan: every file that hands mail to a provider calls the guard.
$sendPatterns = ["/sendMail'", '/sendMail"', '@mail(', 'gmail/v1/users/me/messages/send', "imapSmtpCommand(\$fp, 'DATA'"];
$dirs = ['api', 'includes', 'cron', 'self-service', 'system', 'scripts'];
$senders = [];
foreach ($dirs as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (substr($f->getFilename(), -4) !== '.php') continue;
        $src = (string)file_get_contents($f->getPathname());
        foreach ($sendPatterns as $p) {
            if (strpos($src, $p) !== false) { $senders[str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1))] = $src; break; }
        }
    }
}
$unguarded = [];
foreach ($senders as $file => $src) {
    if (strpos($src, 'testMailGuard(') === false && strpos($src, 'testMailGuardGraph(') === false) $unguarded[] = $file;
}
tsOk('scan: found the known senders (SMTP, Gmail, Graph, replies, password reset, sharing)', count($senders) >= 6, implode(', ', array_keys($senders)));
tsOk('scan: every file that sends email calls the test-system guard', !$unguarded, 'unguarded: ' . implode(', ', $unguarded));

tsSet([]);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
