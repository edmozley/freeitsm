<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Photos in the ticket conversation (28 Dec 2026): a small photo beside each note's author and
 * each message's sender, through the real endpoints (get_notes.php, get_ticket_thread.php).
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/ticket-conversation-photos.php
 *
 * A ZZ note (by a ZZ analyst with a photo) and a ZZ received message (from a ZZ person with a
 * photo) on an existing test ticket, read by an administrator with a forged session. All rows,
 * the settings and the session are put back in `finally`.
 *
 * The three switches must all agree: System -> Profile photos, Tickets -> Settings -> General
 * (the team), and Preferences -> Display (the analyst's own opt-out).
 *
 * @wiki Profile-Photos-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/person_photos.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    echo "Set FREEITSM_TEST_DATABASE (the database config.php points at) and FREEITSM_TEST_URL.\n"; exit(1);
}
if (!personPhotosReady($conn) || !personPhotoGd()) { echo "  SKIP  photos not ready (Database Verification, GD)\n"; exit(0); }

echo "\nPhotos in the ticket conversation\n" . str_repeat('=', 60) . "\n";

function pic(array $rgb): string {
    $im = imagecreatetruecolor(150, 150);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    ob_start(); imagepng($im); return (string)ob_get_clean();
}
function setSetting(PDO $c, string $k, ?string $v): void {
    $c->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    if ($v !== null) $c->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
}

$tag = 'zzcp' . bin2hex(random_bytes(3));
$old = [];
foreach (['people_photos_show', 'ticket_conversation_photos'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $old[$k] = $v === false ? null : (string)$v;
}
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ticket = (int)$conn->query("SELECT id FROM tickets ORDER BY id LIMIT 1")->fetchColumn();
$made = ['analyst' => 0, 'user' => 0, 'note' => 0, 'email' => 0, 'silent' => 0];
$sessFile = '';

try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, ?, ?, ?, 1, 0)")
         ->execute([$tag, password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), "ZZ $tag Analyst", "$tag.analyst@example.test"]);
    $made['analyst'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, ?, UTC_TIMESTAMP())")->execute(["$tag.person@example.test", "ZZ $tag Person"]);
    $made['user'] = (int)$conn->lastInsertId();
    personPhotoSetByHand($conn, 'analyst', $made['analyst'], pic([200, 50, 50]), 'manual', $admin);
    personPhotoSetByHand($conn, 'user', $made['user'], pic([50, 50, 200]), 'manual', $admin);
    $conn->prepare("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal, created_datetime) VALUES (?, ?, ?, 1, UTC_TIMESTAMP())")
         ->execute([$ticket, $made['analyst'], "ZZ $tag note"]);
    $made['note'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO emails (ticket_id, from_address, from_name, direction, received_datetime, subject, body_content, body_type)
                    VALUES (?, ?, ?, 'Inbound', UTC_TIMESTAMP(), ?, 'ZZ body', 'text')")
         ->execute([$ticket, strtoupper("$tag.person@example.test"), "ZZ $tag Person", "ZZ $tag message"]);
    $made['email'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO emails (ticket_id, from_address, from_name, direction, received_datetime, subject, body_content, body_type)
                    VALUES (?, ?, ?, 'Inbound', UTC_TIMESTAMP(), ?, 'ZZ body', 'text')")
         ->execute([$ticket, "$tag.stranger@example.test", "ZZ Stranger", "ZZ $tag stranger"]);
    $made['silent'] = (int)$conn->lastInsertId();

    // A forged administrator session (the forged-session pattern of the other HTTP tests).
    $dir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: session_save_path()), '/\\');
    $sid = 'zzcp' . bin2hex(random_bytes(6));
    $sessFile = "$dir/sess_$sid";
    $name = "ZZ $tag";
    file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';analyst_name|s:' . strlen($name) . ':"' . $name . '";is_admin|i:1;csrf_token|s:64:"' . str_repeat('c', 64) . '";');
    $get = function (string $path) use ($url, $sid): array {
        $ch = curl_init($url . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $read = function () use ($get, $ticket, $made): array {
        $n = $get('api/tickets/get_notes.php?ticket_id=' . $ticket);
        $t = $get('api/tickets/get_ticket_thread.php?ticket_id=' . $ticket);
        $note = current(array_filter($n['notes'] ?? [], fn($x) => (int)$x['id'] === $made['note'])) ?: [];
        $msg = current(array_filter($t['emails'] ?? [], fn($x) => (int)$x['id'] === $made['email'])) ?: [];
        $silent = current(array_filter($t['emails'] ?? [], fn($x) => (int)$x['id'] === $made['silent'])) ?: [];
        return [$n, $t, $note, $msg, $silent];
    };
    $pref = function (?string $v) use ($conn, $admin): void {
        $conn->prepare("DELETE FROM user_preferences WHERE analyst_id = ? AND preference_key = 'tickets_conversation_photos'")->execute([$admin]);
        if ($v !== null) $conn->prepare("INSERT INTO user_preferences (analyst_id, preference_key, preference_value, updated_datetime) VALUES (?, 'tickets_conversation_photos', ?, UTC_TIMESTAMP())")->execute([$admin, $v]);
    };
    $origPref = $conn->prepare("SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = 'tickets_conversation_photos'");
    $origPref->execute([$admin]);
    $origPref = $origPref->fetchColumn();

    // 1. Photos not shown at all: nothing, whatever the rest says.
    setSetting($conn, 'people_photos_show', '0');
    setSetting($conn, 'ticket_conversation_photos', null);
    $pref(null);
    [$n, $t, $note, $msg] = $read();
    ok('control: the ZZ note and message are on the ticket', $note && $msg, json_encode([count($n['notes'] ?? []), count($t['emails'] ?? [])]));
    ok('photos off (System -> Profile photos): no photos flag and no addresses', empty($n['photos']) && empty($t['photos']) && !array_key_exists('author_photo', $note) && !array_key_exists('sender_photo', $msg));

    // 2. Photos shown, team setting never saved, no preference: on.
    setSetting($conn, 'people_photos_show', '1');
    [$n, $t, $note, $msg, $silent] = $read();
    ok('photos on, team setting never saved: the notes say so', ($n['photos'] ?? null) === true && ($t['photos'] ?? null) === true);
    ok('a note carries its author\'s photo address', str_contains((string)($note['author_photo'] ?? ''), 'type=analyst&id=' . $made['analyst']), json_encode($note['author_photo'] ?? null));
    ok('a received message carries its sender\'s (the person with that address, any case)', str_contains((string)($msg['sender_photo'] ?? ''), 'type=user&id=' . $made['user']), json_encode($msg['sender_photo'] ?? null));
    ok('a sender nobody knows has no address (the browser draws initials)', array_key_exists('sender_photo', $silent) && $silent['sender_photo'] === null);
    // The address is site-absolute (the web server's BASE_URL), so it goes on the host alone.
    $ch = curl_init(preg_replace('#^(https?://[^/]+).*#', '$1', $url) . (string)($note['author_photo'] ?? ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid]);
    $img = (string)curl_exec($ch);
    ok('the address it gives really serves the photo', (int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && strlen($img) > 100, (string)curl_getinfo($ch, CURLINFO_HTTP_CODE));

    // 3. The analyst's own opt-out.
    $pref('off');
    [$n, $t, $note, $msg] = $read();
    ok('Preferences -> Display off: no photos for this analyst', empty($n['photos']) && empty($t['photos']) && !array_key_exists('author_photo', $note));
    $pref(null);

    // 4. The team's switch.
    setSetting($conn, 'ticket_conversation_photos', '0');
    [$n, $t, $note] = $read();
    ok('Tickets -> Settings off: no photos for anyone', empty($n['photos']) && empty($t['photos']) && !array_key_exists('author_photo', $note));
    ok('...and the personal switch is not offered', !personPhotoConversationTeamOn(connectToDatabase()));
    setSetting($conn, 'ticket_conversation_photos', '1');
    [$n] = $read();
    ok('POSITIVE CONTROL: team setting saved on: photos again', ($n['photos'] ?? null) === true);

    // 5. Every page that shows the switch is a real setting the General tab may save.
    require_once __DIR__ . '/../includes/settings_keys.php';
    ok('the team setting is a key Tickets -> Settings -> General owns', (settingKeyOwner('ticket_conversation_photos')['tab'] ?? '') === 'general');

    if ($origPref !== false) $pref((string)$origPref); else $pref(null);
} catch (Throwable $e) {
    ok('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $c = connectToDatabase();
    foreach (['email', 'silent'] as $k) if ($made[$k]) $c->prepare("DELETE FROM emails WHERE id = ?")->execute([$made[$k]]);
    if ($made['note']) $c->prepare("DELETE FROM ticket_notes WHERE id = ?")->execute([$made['note']]);
    if ($made['analyst']) { $c->prepare("DELETE FROM person_photos WHERE owner_type = 'analyst' AND owner_id = ?")->execute([$made['analyst']]); $c->prepare("DELETE FROM analysts WHERE id = ?")->execute([$made['analyst']]); }
    if ($made['user']) { $c->prepare("DELETE FROM person_photos WHERE owner_type = 'user' AND owner_id = ?")->execute([$made['user']]); $c->prepare("DELETE FROM users WHERE id = ?")->execute([$made['user']]); }
    foreach ($old as $k => $v) setSetting($c, $k, $v);
    if ($sessFile) @unlink($sessFile);
    $left = (int)$c->query("SELECT (SELECT COUNT(*) FROM analysts WHERE username = '$tag') + (SELECT COUNT(*) FROM users WHERE email LIKE '$tag.%') + (SELECT COUNT(*) FROM ticket_notes WHERE note_text LIKE 'ZZ $tag%') + (SELECT COUNT(*) FROM emails WHERE subject LIKE 'ZZ $tag%')")->fetchColumn();
    ok('all ZZ rows removed', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
