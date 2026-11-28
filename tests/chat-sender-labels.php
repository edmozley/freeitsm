<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Chat ids are not shown as if they were addresses (GH #444).
 *
 * A Teams ticket showed "Name <a:1K_...>" on every received message, and the requester
 * as "Name <...@teams.local>" - a platform id and FreeITSM's own placeholder address,
 * neither of which anybody can read or use. Runs the shipped senderLabel() and
 * addressWorthShowing() from assets/js/inbox.js in Chrome.
 *
 * The controls: an email address and a phone number are still shown, and a contact
 * with no name still shows its id (never a blank).
 * Run: php tests/chat-sender-labels.php (PHP and Chrome/Edge only).
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$source = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__) . '/assets/js/inbox.js'));
$code = '';
foreach (['senderLabel', 'addressWorthShowing', 'escapeHtml'] as $name) {
    if (!preg_match('/^function ' . $name . '\([^\n]*\).*?^\}/ms', $source, $m)) throw new RuntimeException("$name not found in inbox.js");
    $code .= $m[0] . "\n";
}

$html = '<!doctype html><html><body><pre id="result">RUNNING</pre><script>'
    . "window.t = k => k;\n" . $code . <<<'JS'
const checks = [];
const check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const plain = s => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>');
try {
    const cases = [
        ['Teams: a conversation id beside a name', 'Ana Lima', 'a:1K_xYz9-abcdEFGhij', 'Ana Lima'],
        ['Teams: the placeholder address beside a name', 'Ana Lima', 'a1KxYz9abcdEFGhij@teams.local', 'Ana Lima'],
        ['Slack: a user id beside a name', 'Ana Lima', 'U0123ABCD', 'Ana Lima'],
        ['Telegram: a chat id beside a name', 'Ana Lima', '909429936', 'Ana Lima'],
        ['CONTROL email: an address is still shown', 'Ana Lima', 'ana@example.com', 'Ana Lima <ana@example.com>'],
        ['CONTROL WhatsApp: a phone number is still shown', 'Ana Lima', '+447700900123', 'Ana Lima <+447700900123>'],
        ['CONTROL: no name - the id is shown, never a blank', '', 'a:1K_xYz9-abcdEFGhij', 'a:1K_xYz9-abcdEFGhij'],
    ];
    for (const [label, name, addr, want] of cases) {
        const got = plain(senderLabel(name, addr, true));
        check(label, got === want, got);
    }
} catch (error) {
    check('inbox.js functions execute: ' + error.message, false);
}
document.getElementById('result').textContent = JSON.stringify(checks);
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
