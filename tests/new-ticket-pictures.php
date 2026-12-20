<?php
/* 🔴 NEVER OVER THE WEB - see tests/README.md. Run against a TEST database only
   (FREEITSM_TEST_DATABASE): it creates real tickets through TicketsService - so the
   ticket.created events fire - with a ZZ requester at example.invalid, and removes the
   tickets, their emails, pictures (rows and files) and the requester in a finally. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #595: pictures pasted into the New ticket description.
 *
 * The editor's HTML is cleaned through the portal's allow-list, each data: picture
 * is stored as an inline attachment of the ticket's first email and shown through
 * get_attachment.php, and anything else in the HTML (a remote picture, a script, a
 * typed token) never becomes an <img>. A picture that cannot be stored is counted,
 * and the ticket still stands. Without description_html nothing changes.
 *
 * Run:  FREEITSM_TEST_DATABASE=<test db> [FREEITSM_TEST_URL=<test install>] php tests/new-ticket-pictures.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/tickets.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; printf("  PASS  %s\n", $what); }
    else { $fail++; printf("  FAIL  %s%s\n", $what, $detail !== '' ? " - $detail" : ''); }
}

$conn = connectToDatabase();
echo "\nNew ticket pictures (#595)\n" . str_repeat('=', 78) . "\n";

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZNTP Admin');
$active = isMultiTenant($conn) ? getActiveTenantId($conn, $admin) : null;
$tenant = $active ?? (int)getDefaultTenantId($conn);
$email = 'zz-ntp-' . bin2hex(random_bytes(3)) . '@example.invalid';
$attDir = realpath('tickets/attachments');

// A real 1 x 1 PNG - uploadStoreBytes checks the bytes, not just the name.
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$img = fn(?string $b64 = null) => '<img src="data:image/png;base64,' . ($b64 ?? $png) . '" alt="x">';

$tickets = [];
$make = function (array $extra) use ($conn, $ctx, $tenant, $email, $admin, &$tickets) {
    $id = TicketsService::createTicket($conn, $ctx, $tenant,
        ['subject' => 'ZZNTP pictures', 'requester_email' => $email, 'requester_name' => 'ZZNTP Requester'] + $extra,
        $admin, 'ZZ test');
    $tickets[] = $id;
    return $id;
};
$first = fn(int $tid) => $conn->query("SELECT id, body_content, body_preview FROM emails WHERE ticket_id = $tid AND is_initial = 1")->fetch(PDO::FETCH_ASSOC);
$atts = fn(int $eid) => $conn->query("SELECT * FROM email_attachments WHERE email_id = $eid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

try {
    echo "\nA pasted picture, and what must not get through:\n";
    $tid = $make(['description' => 'Hello world', 'description_html' =>
        '<p>Hello <strong>world</strong></p><p>' . $img() . '</p>'
        . '<p><img src="https://zz-tracker.example/beacon.png"></p><script>alert(1)</script>'
        . '<p>[[fitsm-img-deadbeefcafe:0]]</p>']);
    $e = $first($tid);
    $a = $atts((int)$e['id']);
    preg_match_all('~<img\b[^>]*>~i', $e['body_content'], $imgs);
    check('the body has exactly one picture', count($imgs[0]) === 1, json_encode($imgs[0]));
    check('it points at get_attachment.php with the stored id',
          count($a) === 1 && strpos($e['body_content'], 'src="../api/tickets/get_attachment.php?id=' . $a[0]['id'] . '"') !== false, $e['body_content']);
    check('the attachment is inline, a PNG, on the first email', count($a) === 1 && (int)$a[0]['is_inline'] === 1 && $a[0]['content_type'] === 'image/png');
    check('the file is on disk under tickets/attachments', count($a) === 1 && is_file($attDir . '/' . $a[0]['file_path']));
    check('no data: picture is left in the stored body', stripos($e['body_content'], 'data:image') === false);
    check('a remote picture is dropped (no beacon)', stripos($e['body_content'], 'zz-tracker.example') === false);
    check('a script is dropped', stripos($e['body_content'], '<script') === false);
    check('formatting is kept', stripos($e['body_content'], '<strong>world</strong>') !== false);
    check('a token typed into the text stays text, never a picture', strpos($e['body_content'], '[[fitsm-img-deadbeefcafe:0]]') !== false);
    check('the preview is the words, not the picture', strpos($e['body_preview'], 'Hello world') === 0 && stripos($e['body_preview'], 'base64') === false, $e['body_preview']);
    check('the service reports 1 stored, 0 skipped', TicketsService::$lastInlineImages === ['stored' => 1, 'skipped' => 0], json_encode(TicketsService::$lastInlineImages));

    echo "\nPictures that cannot be kept:\n";
    $tid = $make(['description_html' => '<p>Broken</p>' . $img(base64_encode('this is not a picture'))]);
    $e = $first($tid);
    check('bytes that are not a picture are not stored, and say so', count($atts((int)$e['id'])) === 0 && TicketsService::$lastInlineImages['skipped'] === 1, json_encode(TicketsService::$lastInlineImages));
    check('...the ticket is still created, with its text', stripos($e['body_content'], 'Broken') !== false && stripos($e['body_content'], '<img') === false);

    $tid = $make(['description_html' => str_repeat('<p>' . $img() . '</p>', TICKET_INLINE_IMAGES_MAX + 1)]);
    $e = $first($tid);
    check('at most ' . TICKET_INLINE_IMAGES_MAX . ' pictures; the one over is counted',
          count($atts((int)$e['id'])) === TICKET_INLINE_IMAGES_MAX && TicketsService::$lastInlineImages === ['stored' => TICKET_INLINE_IMAGES_MAX, 'skipped' => 1],
          json_encode(TicketsService::$lastInlineImages));

    echo "\nWithout the editor, nothing changes:\n";
    $tid = $make(['description' => "Line one <b>not bold</b>\nLine two"]);
    $e = $first($tid);
    check('plain text is escaped and keeps its line breaks', strpos($e['body_content'], '&lt;b&gt;not bold&lt;/b&gt;<br />') !== false, $e['body_content']);
    check('...and stores no pictures', count($atts((int)$e['id'])) === 0 && TicketsService::$lastInlineImages === ['stored' => 0, 'skipped' => 0]);

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        echo "\nThe endpoint (api/tickets/create_ticket.php):\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzntp' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"ZZNTP";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $ch = curl_init("$base/api/tickets/create_ticket.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $tok, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['from_name' => 'ZZNTP Requester', 'from_email' => $email, 'subject' => 'ZZNTP pictures',
                                               'body' => 'From the form', 'body_html' => '<p>From the form</p>' . $img()])]);
        $r = json_decode((string)curl_exec($ch), true) ?: [];
        @unlink("$sessDir/sess_$sid");
        if (!empty($r['ticket_id'])) $tickets[] = (int)$r['ticket_id'];
        check('the form\'s body_html is stored with its picture', !empty($r['success']) && ($r['pictures'] ?? null) === ['stored' => 1, 'skipped' => 0], json_encode($r));
        if (!empty($r['ticket_id'])) {
            $e = $first((int)$r['ticket_id']);
            check('...and the body shows it', $e && preg_match('~<img src="\.\./api/tickets/get_attachment\.php\?id=\d+"~', $e['body_content']) === 1);
        }
    } else {
        echo "\n  SKIP  the endpoint - set FREEITSM_TEST_URL\n";
    }
} finally {
    if ($tickets) {
        $in = implode(',', array_map('intval', $tickets));
        $emailIds = $conn->query("SELECT id FROM emails WHERE ticket_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($emailIds) {
            $ein = implode(',', array_map('intval', $emailIds));
            foreach ($conn->query("SELECT file_path FROM email_attachments WHERE email_id IN ($ein)")->fetchAll(PDO::FETCH_COLUMN) as $p) {
                if ($attDir && is_file($attDir . '/' . $p)) @unlink($attDir . '/' . $p);
            }
            foreach ($emailIds as $eid) { $d = $attDir . '/' . (int)floor($eid / 1000) . '/' . (int)$eid; if (is_dir($d)) @rmdir($d); }
            $conn->exec("DELETE FROM email_attachments WHERE email_id IN ($ein)");
        }
        foreach (['emails', 'ticket_audit', 'ticket_field_values', 'ticket_watchers', 'notifications'] as $tb) {
            try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($in)"); } catch (Throwable $e) {}
        }
        $conn->exec("DELETE FROM tickets WHERE id IN ($in)");
    }
    $conn->prepare("DELETE FROM users WHERE email = ?")->execute([$email]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject = 'ZZNTP pictures'")->fetchColumn();
    check('nothing left behind', $left === 0, "$left ticket(s)");
}

echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
