<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Analyst photos (28 Dec 2026, after discussion #545): an analyst with no photo of their own
 * shows their person's (the People record with the same email address), and an analyst who
 * signed in with Microsoft can copy their Microsoft 365 photo from Preferences.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/person-photos-analyst.php
 *
 * ZZ person, analysts and an Entra provider; Microsoft Graph is faked (personPhotoFromEntra's
 * $get). Everything made, and the two photo settings, are put back in `finally`.
 *
 * The control: with the stand-in lookup in personPhotoAnalystStandIns() returning nothing,
 * the fallback checks fail.
 *
 * @wiki Profile-Photos-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/person_photos.php';
require_once __DIR__ . '/../includes/entra_sync.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/i18n.php';   // personPhotoControlsHtml() labels its buttons

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    echo "Set FREEITSM_TEST_DATABASE (the database config.php points at).\n"; exit(1);
}
if (!personPhotosReady($conn)) { echo "  SKIP  run Database Verification first (person_photos)\n"; exit(0); }
if (!personPhotoGd()) { echo "  SKIP  the PHP GD extension is not on\n"; exit(0); }

echo "\nAnalyst photos: the person's photo as a stand-in, and Microsoft 365\n" . str_repeat('=', 60) . "\n";

function pic(int $w, int $h, array $rgb): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    ob_start(); imagepng($im); return (string)ob_get_clean();
}
function setSetting(PDO $c, string $k, ?string $v): void {
    $c->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    if ($v !== null) $c->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
}
/** A fake ID token carrying only an oid - the session's copy is read for nothing else. */
function fakeIdToken(string $oid): string {
    $b = fn($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
    return $b(['alg' => 'none']) . '.' . $b(['oid' => $oid, 'sub' => 'zz']) . '.sig';
}

$tag = 'zzpa' . bin2hex(random_bytes(3));
$made = ['users' => [], 'analysts' => [], 'providers' => []];
$sessionFiles = [];
$old = [];
foreach (['people_photos_show', 'people_photos_self'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $old[$k] = $v === false ? null : (string)$v;
}
$mkAnalyst = function (string $email) use ($conn, $tag, &$made): int {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, ?, ?, ?, 1, 0)")
         ->execute([$tag . count($made['analysts']), password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), "ZZ $tag analyst", $email]);
    $id = (int)$conn->lastInsertId(); $made['analysts'][] = $id; return $id;
};
$mkUser = function (string $email) use ($conn, $tag, &$made): int {
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$email, "ZZ $tag person"]);
    $id = (int)$conn->lastInsertId(); $made['users'][] = $id; return $id;
};

try {
    setSetting($conn, 'people_photos_show', '1');
    setSetting($conn, 'people_photos_self', '1');
    $conn = connectToDatabase();   // the settings are cached per connection

    // ── 1. the stand-in ─────────────────────────────────────────────────────
    $email = "$tag@example.test";
    $aid = $mkAnalyst(strtoupper($email));          // the case differs on purpose
    $uid = $mkUser(" $email ");
    $lonely = $mkAnalyst("$tag.nobody@example.test");
    $mkUser("$tag.nobody@example.test");            // a person with that address but no photo
    ok('control: no photo anywhere = nothing for the analyst', personPhotoVersions($conn, 'analyst', [$aid]) === []);

    personPhotoSetFromSync($conn, 'user', $uid, pic(200, 200, [10, 200, 10]), 'entra', 999999, 'e1');
    $personBytes = personPhotoGet($conn, 'user', $uid, 96)['data'] ?? '';
    $v = personPhotoVersions($conn, 'analyst', [$aid, $lonely]);
    ok('an analyst with no photo shows their person\'s (same email, any case or spaces)', isset($v[$aid]), json_encode($v));
    ok('...and the served square is the person\'s', ($personBytes !== '') && (personPhotoGet($conn, 'analyst', $aid, 96)['data'] ?? '') === $personBytes);
    ok('an analyst whose person has no photo still shows initials', !isset($v[$lonely]));
    ok('the avatar prints the photo, not the initials', str_contains(personPhotoAvatarInner($conn, 'analyst', $aid, 'ZZ'), 'type=analyst'));
    ok('nothing is copied: the analyst still has no photo row of their own', personPhotoRow($conn, 'analyst', $aid) === null);
    ok('no Remove button for a borrowed photo (there is nothing of theirs to remove)', !str_contains(personPhotoControlsHtml($conn, $aid, 'analyst', $aid), 'data-pp-remove'));

    personPhotoSetByHand($conn, 'analyst', $aid, pic(200, 200, [200, 10, 10]), 'self', $aid);
    $own = personPhotoGet($conn, 'analyst', $aid, 96)['data'] ?? '';
    ok('the analyst\'s own photo wins over their person\'s', $own !== '' && $own !== $personBytes);
    personPhotoRemove($conn, 'analyst', $aid);
    ok('removing it brings the person\'s back', (personPhotoGet($conn, 'analyst', $aid, 32)['data'] ?? '') === (personPhotoGet($conn, 'user', $uid, 32)['data'] ?? 'x'));
    setSetting($conn, 'people_photos_show', '0');
    $off = connectToDatabase();
    ok('photos switched off: no stand-in printed either', personPhotoVersions($off, 'analyst', [$aid]) === []);
    setSetting($conn, 'people_photos_show', '1');
    $conn = connectToDatabase();

    // ── 2. Microsoft 365, from Preferences ─────────────────────────────────
    $tenant = '11111111-2222-3333-4444-555555555555';
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES (?, 'oidc', ?, 'zz-client', 1)")
         ->execute(["ZZ $tag Entra", "https://login.microsoftonline.com/$tenant/v2.0"]);
    $pid = (int)$conn->lastInsertId(); $made['providers'][] = $pid;
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES (?, 'oidc', 'https://zz.example.test/realms/x', 'zz', 1)")
         ->execute(["ZZ $tag Keycloak"]);
    $kc = (int)$conn->lastInsertId(); $made['providers'][] = $kc;
    $oid = 'aaaaaaaa-bbbb-cccc-dddd-' . substr(bin2hex(random_bytes(6)), 0, 12);
    $me = $mkAnalyst("$tag.entra@example.test");

    $_SESSION = [];
    ok('not signed in with SSO: not offered', personPhotoEntraSelf($conn) === null);
    $_SESSION = ['sso_provider_id' => $kc, 'sso_id_token' => fakeIdToken($oid)];
    ok('signed in with a provider that is not Microsoft: not offered', personPhotoEntraSelf($conn) === null);
    $_SESSION = ['sso_provider_id' => $pid, 'sso_id_token' => fakeIdToken('not-a-guid')];
    ok('a token with no proper object id: not offered', personPhotoEntraSelf($conn) === null);
    $_SESSION = ['sso_provider_id' => $pid, 'sso_id_token' => fakeIdToken($oid)];
    $offer = personPhotoEntraSelf($conn);
    ok('POSITIVE CONTROL: signed in with Microsoft = offered, with their object id', $offer && $offer['oid'] === $oid && (int)$offer['provider']['id'] === $pid);

    $calls = [];
    $graph = function (array $answers) use (&$calls) {
        return function (string $path) use ($answers, &$calls) { $calls[] = $path; foreach ($answers as $re => $a) if (preg_match($re, $path)) return $a; return [404, '']; };
    };
    $code = function (callable $fn): string { try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; } };

    ok('no photo in Microsoft 365: says so', $code(fn() => personPhotoFromEntra($conn, $me, $graph([]))) === 'no_photo');
    ok('the app may not read photos (403): says what to add', $code(fn() => personPhotoFromEntra($conn, $me, $graph(['#/photos/240x240/#' => [403, '']]))) === 'no_permission');
    ok('nothing stored after a refusal', personPhotoRow($conn, 'analyst', $me) === null);
    $calls = [];
    personPhotoFromEntra($conn, $me, $graph(['#/photos/240x240/#' => [200, pic(240, 240, [30, 30, 220])]]));
    $row = personPhotoRow($conn, 'analyst', $me);
    ok('the Microsoft 365 photo becomes the analyst\'s own (source self - no import replaces it)', $row && $row['source'] === 'self', json_encode($row));
    ok('...fetched for their own object id', ($calls[0] ?? '') === '/users/' . $oid . '/photos/240x240/$value', json_encode($calls));
    $calls = [];
    personPhotoRemove($conn, 'analyst', $me);
    personPhotoFromEntra($conn, $me, $graph(['#/photo/\$value#' => [200, pic(120, 120, [30, 30, 220])]]));
    ok('no 240 size in Microsoft 365: falls back to the full photo', personPhotoRow($conn, 'analyst', $me) !== null && count($calls) === 2, json_encode($calls));
    $_SESSION = [];

    // ── 3. the endpoint: one's own photo only ──────────────────────────────
    if ($url !== '') {
        $dir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: session_save_path()), '/\\');
        $sess = 'zzppa' . bin2hex(random_bytes(6));
        $token = bin2hex(random_bytes(16));
        $file = "$dir/sess_$sess"; $sessionFiles[] = $file;
        $name = "ZZ $tag";
        file_put_contents($file, 'analyst_id|i:' . $me . ';analyst_name|s:' . strlen($name) . ':"' . $name . '";csrf_token|s:' . strlen($token) . ':"' . $token . '";'
            . 'sso_provider_id|i:' . $pid . ';sso_id_token|s:' . strlen(fakeIdToken($oid)) . ':"' . fakeIdToken($oid) . '";');
        $post = function (array $body) use ($url, $sess, $token): array {
            $ch = curl_init($url . '/api/people/photo.php');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_COOKIE => 'PHPSESSID=' . $sess, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $token]]);
            $b = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($b, true) ?: $b];
        };
        [$st, $j] = $post(['action' => 'from_entra', 'type' => 'analyst', 'id' => $aid]);
        ok('HTTP: fetching someone else\'s Microsoft photo is refused', $st === 403 && ($j['success'] ?? true) === false, "status=$st " . json_encode($j));
        [$st, $j] = $post(['action' => 'from_entra', 'type' => 'user', 'id' => $uid]);
        ok('HTTP: ...and for a person, too', $st === 403, "status=$st");
        [$st, $j] = $post(['action' => 'from_entra', 'type' => 'analyst', 'id' => $me]);
        ok('HTTP: one\'s own reaches Microsoft (no client secret here, so it says what is missing)', $st === 409 && str_contains((string)($j['error'] ?? ''), 'Microsoft 365'), "status=$st " . json_encode($j));
    } else {
        echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL)\n";
    }
} catch (Throwable $e) {
    ok('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $c = connectToDatabase();
    foreach ($made['analysts'] as $id) { $c->prepare("DELETE FROM person_photos WHERE owner_type = 'analyst' AND owner_id = ?")->execute([$id]); $c->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
    foreach ($made['users'] as $id) { $c->prepare("DELETE FROM person_photos WHERE owner_type = 'user' AND owner_id = ?")->execute([$id]); $c->prepare("DELETE FROM users WHERE id = ?")->execute([$id]); }
    foreach ($made['providers'] as $id) $c->prepare("DELETE FROM auth_providers WHERE id = ?")->execute([$id]);
    foreach ($old as $k => $v) setSetting($c, $k, $v);
    foreach ($sessionFiles as $f) @unlink($f);
    $left = (int)$c->query("SELECT (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM users WHERE email LIKE '%$tag%') + (SELECT COUNT(*) FROM auth_providers WHERE display_name LIKE 'ZZ $tag%')")->fetchColumn();
    ok('all ZZ rows removed', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
