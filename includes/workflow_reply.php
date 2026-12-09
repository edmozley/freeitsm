<?php
/**
 * The requester's reply, for a workflow on "The requester replies to a ticket" (discussion #451).
 *
 * The trigger carries only `reply.email_id`. The engine fills the rest when it runs:
 *  - workflowReplyFields()  the short fields - from, from_name, received, subject, has_attachments.
 *    Cheap, always filled, kept in the run history like the ticket's own fields.
 *  - workflowReplyText()    `reply.body` and `reply.new_text`, plain text. Only when the workflow's
 *    conditions or actions mention them, and AFTER the run's payload snapshot is stored, so the text
 *    is not copied into Workflows -> History. It is stored once already: on the ticket.
 *
 * TRAP: `reply.body` is the reply AS IT SHOWS ON THE TICKET - an inbound email is already cut at
 * FreeITSM's own "Please reply above this line" marker (or its first blockquote) before it is
 * stored, by stripInboundThread() in api/tickets/check_mailbox_email.php. `reply.new_text` cuts
 * further, at the quoted-history markers other mail programs write. Cutting REMOVES words, so it
 * is cautious: only at a marker it recognises, never a guess, and never down to nothing.
 *
 * Plain text on purpose: it reads properly in an email, a chat card or a note, and plain text
 * carries nothing from the original email's HTML. A caller putting it into HTML must escape it
 * (action_send_email() does).
 *
 * @wiki Workflow-Reply-Text-Design
 */

/** The longest a reply text code gets before it is cut short. */
const WORKFLOW_REPLY_MAX_CHARS = 10000;

/** The merge codes that need the reply's text loaded. */
const WORKFLOW_REPLY_TEXT_PATHS = ['reply.body', 'reply.new_text'];

/**
 * The stored message a reply event is about, or null.
 *
 * @param int $emailId  emails.id of the reply
 */
function workflowReplyRow(PDO $conn, int $emailId): ?array
{
    static $cache = [];
    if ($emailId <= 0) return null;
    if (array_key_exists($emailId, $cache)) return $cache[$emailId];
    try {
        $st = $conn->prepare("SELECT id, ticket_id, subject, from_address, from_name, received_datetime,
                                     body_content, body_type, has_attachments, direction
                                FROM emails WHERE id = ? LIMIT 1");
        $st->execute([$emailId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable) {
        $row = null;
    }
    return $cache[$emailId] = $row;
}

/**
 * The reply's short fields: from, from_name, received (install's time zone), subject, has_attachments.
 *
 * @param int $emailId  emails.id of the reply
 * @return array<string,string>  [] when the message cannot be found
 */
function workflowReplyFields(PDO $conn, int $emailId): array
{
    $row = workflowReplyRow($conn, $emailId);
    if (!$row) return [];
    require_once __DIR__ . '/timezone.php';
    return [
        'email_id'        => (int)$row['id'],
        'from'            => (string)($row['from_address'] ?? ''),
        'from_name'       => (string)($row['from_name'] ?? ''),
        'received'        => fmt_datetime($row['received_datetime'] ?? null),
        'subject'         => (string)($row['subject'] ?? ''),
        'has_attachments' => !empty($row['has_attachments']) ? 'Yes' : 'No',
    ];
}

/**
 * The reply's text: ['body' => as it shows on the ticket, 'new_text' => without quoted history].
 * Both plain text, both capped at WORKFLOW_REPLY_MAX_CHARS.
 *
 * @param int $emailId  emails.id of the reply
 * @return array{body: string, new_text: string}
 */
function workflowReplyText(PDO $conn, int $emailId): array
{
    $row = workflowReplyRow($conn, $emailId);
    if (!$row) return ['body' => '', 'new_text' => ''];
    $html = (string)($row['body_content'] ?? '');
    $type = (string)($row['body_type'] ?? 'html');
    $isPortal = strcasecmp((string)($row['direction'] ?? ''), 'Portal') === 0;

    $body = workflowReplyPlain($html, $type);
    // A portal reply has no quoted history: it was typed into a box, not replied to.
    $new  = $isPortal ? $body : workflowReplyPlain(workflowReplyCutHtml($html), $type);
    $new  = workflowReplyCutText($new);
    if ($new === '') $new = $body;
    return ['body' => workflowReplyCap($body), 'new_text' => workflowReplyCap($new)];
}

/** HTML (or text) to plain text, uncapped - the cap is applied once, at the end. */
function workflowReplyPlain(string $raw, string $type): string
{
    $s = $raw;
    if ($s === '') return '';
    if (strcasecmp($type, 'text') !== 0 || preg_match('/<(html|div|p|br|span|table)\b/i', $s)) {
        // Elements whose content is not text at all go entirely, not just their tags.
        $s = preg_replace('#<(style|script|head|title)\b[^>]*>.*?</\1>#is', ' ', $s) ?? $s;
        $s = preg_replace('#<!--.*?-->#s', '', $s) ?? $s;
        // Paragraphs and line breaks stay; a list item keeps a bullet.
        $s = preg_replace('#<li\b[^>]*>#i', "\n- ", $s) ?? $s;
        $s = preg_replace('#<(br|/p|/div|/tr|/ul|/ol|/h[1-6]|/blockquote)\b[^>]*>#i', "\n", $s) ?? $s;
        $s = preg_replace('#<p\b[^>]*>#i', "\n", $s) ?? $s;
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $s = str_replace(["\xC2\xA0", "\r\n", "\r"], [' ', "\n", "\n"], $s);
    $s = preg_replace('/[ \t]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/ *\n */u', "\n", $s) ?? $s;
    $s = preg_replace('/\n{3,}/u', "\n\n", $s) ?? $s;
    return trim($s);
}

/** Cut short at the cap, saying so. */
function workflowReplyCap(string $s): string
{
    if (mb_strlen($s) <= WORKFLOW_REPLY_MAX_CHARS) return $s;
    return rtrim(mb_substr($s, 0, WORKFLOW_REPLY_MAX_CHARS)) . "\n\n... (cut short - the whole reply is on the ticket)";
}

/**
 * Cut an HTML reply at the first quoted-history block a mail program marks, if there is
 * something before it. Unchanged when there is none.
 */
function workflowReplyCutHtml(string $html): string
{
    $markers = [
        '/<div[^>]*\bid=["\']?(appendonsend|divRplyFwdMsg)\b/i',            // Outlook (new and web)
        '/<div[^>]*\bclass=["\'][^"\']*\bgmail_quote\b/i',                  // Gmail
        '/<div[^>]*\bclass=["\'][^"\']*\b(moz-cite-prefix|yahoo_quoted)\b/i', // Thunderbird, Yahoo
        '/<blockquote[^>]*\btype=["\']?cite\b/i',                          // Apple Mail, Thunderbird
        // Outlook desktop: the reply header sits in a div with a top border only.
        '/<div[^>]*style=["\'][^"\']*border:\s*none;\s*border-top:\s*solid[^"\']*["\'][^>]*>\s*(<p[^>]*>)?\s*(<b>|<strong>)?\s*(<span[^>]*>)?\s*From:/i',
    ];
    $cut = null;
    foreach ($markers as $re) {
        if (preg_match($re, $html, $m, PREG_OFFSET_CAPTURE) && ($cut === null || $m[0][1] < $cut)) $cut = $m[0][1];
    }
    if ($cut === null) return $html;
    $before = substr($html, 0, $cut);
    return trim(strip_tags($before)) === '' ? $html : $before;
}

/**
 * Cut plain text at the first line that starts quoted history: "On ... wrote:", an Outlook
 * "From: / Sent:" header, "-----Original Message-----", or a run of "> " lines. Never to nothing:
 * '' back means "found nothing before the quote", and the caller keeps the whole text.
 */
function workflowReplyCutText(string $text): string
{
    $lines = explode("\n", $text);
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = trim($lines[$i]);
        $starts =
            preg_match('/^-{2,}\s*Original Message\s*-{2,}$/i', $line)
            || (preg_match('/^_{10,}$/', $line) && $i + 1 < $n && preg_match('/^From:\s/i', trim($lines[$i + 1])))
            || (preg_match('/^From:\s.+/i', $line) && workflowReplyHeaderFollows($lines, $i))
            // "On Mon, 28 Nov 2026 at 10:02, Jo <jo@example.com> wrote:" - sometimes wrapped over two lines.
            || preg_match('/^On\s.{6,200}\swrote:$/i', $line)
            || ($i + 1 < $n && preg_match('/^On\s.{6,200}$/i', $line) && preg_match('/^.{0,120}\swrote:$/i', trim($lines[$i + 1])))
            || (str_starts_with($line, '>') && $i + 1 < $n && str_starts_with(trim($lines[$i + 1]), '>'));
        if ($starts) {
            return trim(implode("\n", array_slice($lines, 0, $i)));
        }
    }
    return trim($text);
}

/** True when a "From:" line is followed within three lines by Sent:/Date: and To:/Subject: - an Outlook header. */
function workflowReplyHeaderFollows(array $lines, int $i): bool
{
    $next = implode("\n", array_map('trim', array_slice($lines, $i + 1, 4)));
    return (bool)preg_match('/^(Sent|Date):\s/im', $next) && (bool)preg_match('/^(To|Subject):\s/im', $next);
}

/**
 * Do these saved conditions/actions use the reply's text?
 *
 * @param mixed ...$parts  the workflow's conditions and actions, decoded or as JSON text
 */
function workflowReplyTextWanted(...$parts): bool
{
    foreach ($parts as $p) {
        $s = is_string($p) ? $p : json_encode($p);
        foreach (WORKFLOW_REPLY_TEXT_PATHS as $path) {
            if ($s !== false && str_contains((string)$s, $path)) return true;
        }
    }
    return false;
}

/** GH #504: the merge codes for the last message an analyst sent on the ticket. */
const WORKFLOW_LAST_MESSAGE_PATHS = ['last_message.text', 'last_message.from_name', 'last_message.sent', 'last_message.subject'];

/** Does the workflow use any last_message code? Same shape as workflowReplyTextWanted(). */
function workflowLastMessageWanted(...$parts): bool
{
    foreach ($parts as $p) {
        $s = is_string($p) ? $p : json_encode($p);
        if ($s !== false && str_contains((string)$s, 'last_message.')) return true;
    }
    return false;
}

/** Discussion #539: the ticket's first message - the request it was raised with. */
const WORKFLOW_FIRST_MESSAGE_PATHS = ['first_message.text', 'first_message.from_name', 'first_message.received', 'first_message.subject'];

/** Does the workflow use any first_message code? Same shape as workflowLastMessageWanted(). */
function workflowFirstMessageWanted(...$parts): bool
{
    foreach ($parts as $p) {
        $s = is_string($p) ? $p : json_encode($p);
        if ($s !== false && str_contains((string)$s, 'first_message.')) return true;
    }
    return false;
}

/**
 * Discussion #539 (marek557: "a way to get the initial ticket body in a workflow email"): the
 * message the ticket was raised with - the row marked is_initial, whether it came by email,
 * the portal or an analyst logging a call. `text` is plain text with any quoted emails
 * underneath cut, as {{last_message.text}} is; the whole message when nothing is quoted.
 *
 * @return array{text:string, from_name:string, received:string, subject:string}  all '' when there is none
 */
function workflowFirstMessage(PDO $conn, int $ticketId): array
{
    $none = ['text' => '', 'from_name' => '', 'received' => '', 'subject' => ''];
    if ($ticketId <= 0) return $none;
    try {
        $st = $conn->prepare(
            "SELECT subject, received_datetime, body_content, body_type, from_name, from_address
               FROM emails WHERE ticket_id = ? AND is_initial = 1 ORDER BY id ASC LIMIT 1"
        );
        $st->execute([$ticketId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return $none;
    }
    if (!$row) return $none;
    require_once __DIR__ . '/timezone.php';
    $html = (string)($row['body_content'] ?? '');
    $type = (string)($row['body_type'] ?? 'html');
    $text = workflowReplyCutText(workflowReplyPlain(workflowReplyCutHtml($html), $type));
    if ($text === '') $text = workflowReplyPlain($html, $type);
    return [
        'text'      => workflowReplyCap($text),
        'from_name' => (string)(($row['from_name'] ?? '') !== '' ? $row['from_name'] : ($row['from_address'] ?? '')),
        'received'  => fmt_datetime($row['received_datetime'] ?? null),
        'subject'   => (string)($row['subject'] ?? ''),
    ];
}

/**
 * GH #504: the last message an ANALYST sent on a ticket - an email or chat reply
 * (emails.sent_by_analyst_id, GH #452). FreeITSM's own messages (acknowledgements,
 * workflow emails such as reminders) are never it, so a second reminder quotes what
 * the analyst asked, not the first reminder. `text` is plain text without the quoted
 * emails underneath, cut exactly as {{reply.new_text}} is.
 *
 * @return array{text:string, from_name:string, sent:string, subject:string}  all '' when there is none
 */
function workflowLastAnalystMessage(PDO $conn, int $ticketId): array
{
    $none = ['text' => '', 'from_name' => '', 'sent' => '', 'subject' => ''];
    if ($ticketId <= 0) return $none;
    try {
        $st = $conn->prepare(
            "SELECT e.subject, e.received_datetime, e.body_content, e.body_type, a.full_name
               FROM emails e
          LEFT JOIN analysts a ON a.id = e.sent_by_analyst_id
              WHERE e.ticket_id = ? AND e.sent_by_analyst_id IS NOT NULL
           ORDER BY e.received_datetime DESC, e.id DESC LIMIT 1"
        );
        $st->execute([$ticketId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return $none;   // before Database Verification added the column
    }
    if (!$row) return $none;
    require_once __DIR__ . '/timezone.php';
    $html = (string)($row['body_content'] ?? '');
    $type = (string)($row['body_type'] ?? 'html');
    $text = workflowReplyCutText(workflowReplyPlain(workflowReplyCutHtml($html), $type));
    if ($text === '') $text = workflowReplyPlain($html, $type);
    return [
        'text'      => workflowReplyCap($text),
        'from_name' => (string)($row['full_name'] ?? ''),
        'sent'      => fmt_datetime($row['received_datetime'] ?? null),
        'subject'   => (string)($row['subject'] ?? ''),
    ];
}
