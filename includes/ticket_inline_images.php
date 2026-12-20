<?php
/**
 * Pictures pasted into a new ticket's description (GH #595).
 *
 * The New ticket view's editor turns a pasted or dropped picture into a data: image
 * inside the HTML. Stored like that, the body would be megabytes of base64 in
 * emails.body_content, every list query that reads it would carry it, and mail
 * clients refuse data: images when the ticket is replied to. So a picture is
 * stored the way an INBOUND email's picture is (check_mailbox_email.php): a file in
 * tickets/attachments/{floor(emailId/1000)}/{emailId}/, a row in email_attachments
 * with is_inline = 1, and an <img> in the body that points at get_attachment.php.
 * From there the reading pane shows it, the analyst's access check guards it, and a
 * reply re-sends it as a real inline picture (send_email.php processInlineImages)
 * - with nothing new in any of those places.
 *
 * In two steps, because the pictures need the email row's id and the HTML must be
 * cleaned before it is stored:
 *   1. ticketHtmlTakeImages()  - before sanitising: each data: picture becomes a
 *      text token the sanitiser keeps (it drops every <img>, which is also what
 *      stops a remote picture beaconing the reader's address).
 *   2. ticketStoreInlineImages() - after the email row exists: each picture is
 *      stored through uploadStoreBytes() (the same type and content checks as any
 *      attachment) and its token becomes an <img> WE write, with an integer id.
 *
 * TRAP: the token carries a random nonce per request. A token typed into the text
 * ("[[...:0]]") cannot match another request's nonce, so the only <img> tags in a
 * stored body are the ones step 2 wrote.
 */

/** Most pictures one description may carry, and the largest one (decoded bytes). */
const TICKET_INLINE_IMAGES_MAX = 20;
const TICKET_INLINE_IMAGE_MAX_BYTES = 10485760;   // 10 MB

/**
 * Step 1: pull the data: pictures out of editor HTML.
 *
 * @return array{0: string, 1: array<int, array{type: string, bytes: string}>, 2: string, 3: int}
 *         [html with tokens, pictures by index, the nonce, pictures left out (too many / unreadable)]
 */
function ticketHtmlTakeImages(string $html): array
{
    $nonce = bin2hex(random_bytes(6));
    $images = [];
    $dropped = 0;
    $html = preg_replace_callback(
        '~<img\b[^>]*?\bsrc\s*=\s*(["\'])data:(image/(?:png|jpe?g|gif|webp));base64,([A-Za-z0-9+/=\s]+)\1[^>]*>~i',
        function ($m) use (&$images, &$dropped, $nonce) {
            $bytes = base64_decode(preg_replace('/\s+/', '', $m[3]), true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > TICKET_INLINE_IMAGE_MAX_BYTES
                || count($images) >= TICKET_INLINE_IMAGES_MAX) {
                $dropped++;
                return '';
            }
            $i = count($images);
            $images[$i] = ['type' => strtolower($m[2]), 'bytes' => $bytes];
            return '[[fitsm-img-' . $nonce . ':' . $i . ']]';
        },
        $html
    );
    return [(string)$html, $images, $nonce, $dropped];
}

/**
 * Step 2: store the pictures against the ticket's first email and put them in its body.
 * Never throws: a picture that cannot be stored is left out and counted, the ticket stands.
 *
 * @param array  $images  from ticketHtmlTakeImages()
 * @return array{html: string, stored: int, skipped: int}
 */
function ticketStoreInlineImages(PDO $conn, int $emailId, string $html, array $images, string $nonce): array
{
    $stored = 0; $skipped = 0;
    $urls = [];
    if ($images) {
        require_once __DIR__ . '/uploads.php';
        $base = realpath(dirname(__DIR__) . '/tickets/attachments');
        $dir = $base === false ? null : $base . '/' . (int)floor($emailId / 1000) . '/' . $emailId;
        if ($dir !== null && !is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) $dir = null;
        $ins = $conn->prepare(
            "INSERT INTO email_attachments (email_id, filename, content_type, content_id, file_path, file_size, is_inline, created_datetime)
             VALUES (?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())"
        );
        foreach ($images as $i => $img) {
            try {
                if ($dir === null) throw new RuntimeException('tickets/attachments is missing or not writable');
                $ext = ['image/jpeg' => 'jpg', 'image/jpg' => 'jpg'][$img['type']] ?? substr($img['type'], 6);
                $r = uploadStoreBytes($img['bytes'], 'picture' . ($i + 1) . '.' . $ext, $dir,
                                      attachmentRejectPolicy($conn), attachmentAllowedTypes($conn));
                // Only a picture that is really a picture, and servable: a quarantined
                // file is kept for an administrator, never shown in a body.
                if (!$r['stored'] || $r['quarantined'] || strpos((string)$r['mime'], 'image/') !== 0) {
                    throw new RuntimeException($r['reason'] ?: 'not a picture');
                }
                $path = (int)floor($emailId / 1000) . '/' . $emailId . '/' . $r['stored_name'];
                $ins->execute([$emailId, $r['original_name'], $r['mime'], 'ntimg' . $i . '_' . $nonce, $path, $r['size']]);
                $urls[$i] = '../api/tickets/get_attachment.php?id=' . (int)$conn->lastInsertId();
                $stored++;
            } catch (Throwable $e) {
                error_log('New ticket picture ' . ($i + 1) . ' on email ' . $emailId . ' not stored: ' . $e->getMessage());
                $skipped++;
            }
        }
    }
    $html = preg_replace_callback('~\[\[fitsm-img-' . preg_quote($nonce, '~') . ':(\d+)\]\]~', function ($m) use ($urls) {
        $i = (int)$m[1];
        return isset($urls[$i])
            ? '<img src="' . htmlspecialchars($urls[$i], ENT_QUOTES) . '" alt="" style="max-width:100%;height:auto;">'
            : '';
    }, $html);
    return ['html' => (string)$html, 'stored' => $stored, 'skipped' => $skipped];
}
