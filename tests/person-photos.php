<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Profile photos (discussion #545) - the store, the precedence rule, the directory imports,
 * the permission, the REST API, and that a photo goes when its person does.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/person-photos.php
 *
 * Makes a ZZ person, a ZZ analyst without the photo permission and two ZZ API keys, sets
 * System -> Profile photos for the run, and puts every row and setting back in `finally`.
 *
 * The control: with personPhotoSetFromSync() written without THE RULE (a directory always
 * writing), "a directory never replaces a photo set by hand" fails.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/person_photos.php';
require_once __DIR__ . '/../includes/entra_sync.php';
require_once __DIR__ . '/../includes/directory_sync.php';
require_once __DIR__ . '/../includes/users.php';
require_once __DIR__ . '/../includes/analyst_lifecycle.php';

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
if (!personPhotosReady($conn)) { echo "  SKIP  run Database Verification first (person_photos)\n"; exit(0); }
if (!personPhotoGd()) { echo "  SKIP  the PHP GD extension is not on\n"; exit(0); }

echo "\nProfile photos (discussion #545)\n" . str_repeat('=', 60) . "\n";

/** A picture of the given size and format, as bytes. */
function pic(int $w, int $h, string $fmt = 'png', array $rgb = [40, 120, 200]): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    ob_start();
    $fmt === 'jpeg' ? imagejpeg($im) : ($fmt === 'webp' ? imagewebp($im) : imagepng($im));
    return (string)ob_get_clean();
}
/** A fresh connection: the settings are cached per connection. */
function fresh(): PDO { return connectToDatabase(); }
function setSetting(PDO $c, string $k, ?string $v): void {
    $c->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    if ($v !== null) $c->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
}

$tag = 'ZZ photos ' . bin2hex(random_bytes(3));
$made = ['users' => [], 'analysts' => [], 'keys' => [], 'providers' => []];
$oldSettings = [];
foreach (['people_photos_show', 'people_photos_self'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $oldSettings[$k] = $v === false ? null : (string)$v;
}
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();

try {
    // ── fixtures ────────────────────────────────────────────────────────────
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, ?, UTC_TIMESTAMP())")->execute([strtolower(str_replace(' ', '.', $tag)) . '@example.test', "$tag person"]);
    $uid = (int)$conn->lastInsertId(); $made['users'][] = $uid;
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol) VALUES (?, 'oidc')")->execute(["$tag Entra"]);
    $pidA = (int)$conn->lastInsertId(); $made['providers'][] = $pidA;
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol) VALUES (?, 'ldap')")->execute(["$tag AD"]);
    $pidB = (int)$conn->lastInsertId(); $made['providers'][] = $pidB;
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, ?, ?, ?, 1, 0)")
         ->execute([str_replace(' ', '', $tag), password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), "$tag analyst", str_replace(' ', '', $tag) . '@example.test']);
    $plain = (int)$conn->lastInsertId(); $made['analysts'][] = $plain;

    // ── 1. the picture ──────────────────────────────────────────────────────
    $sq = personPhotoMake(pic(300, 200));
    $i96 = getimagesizefromstring($sq[96]); $i32 = getimagesizefromstring($sq[32]);
    ok('a 300x200 PNG becomes a 96 and a 32 pixel JPEG square', $i96[0] === 96 && $i96[1] === 96 && $i96[2] === IMAGETYPE_JPEG && $i32[0] === 32 && $i32[1] === 32);
    ok('WebP and JPEG are accepted too', (bool)personPhotoMake(pic(120, 120, 'webp')) && (bool)personPhotoMake(pic(120, 120, 'jpeg')));
    $refused = function (string $bytes, int $min = PERSON_PHOTO_MIN_SIDE): string {
        try { personPhotoMake($bytes, $min); return 'accepted'; } catch (ServiceError $e) { return $e->getMessage(); }
    };
    ok('a GIF is refused', str_contains($refused((function () { $im = imagecreatetruecolor(120, 120); ob_start(); imagegif($im); return (string)ob_get_clean(); })()), 'JPEG, PNG or WebP'));
    ok('text pretending to be a picture is refused', str_contains($refused('<?php echo 1;'), 'JPEG, PNG or WebP'));
    ok('an upload under 96 pixels is refused', str_contains($refused(pic(60, 60)), 'at least 96'));
    ok('a directory picture of 60 pixels is accepted (48 is the floor for imports)', $refused(pic(60, 60), PERSON_PHOTO_MIN_SYNC_SIDE) === 'accepted');

    // ── 2. THE RULE: a photo set by hand wins ──────────────────────────────
    $c = fresh();
    ok('sync onto nobody\'s photo: set', personPhotoSetFromSync($c, 'user', $uid, pic(100, 100), 'entra', $pidA, 'etag-1') === 'set');
    ok('the same fingerprint again: unchanged', personPhotoSetFromSync($c, 'user', $uid, pic(100, 100, 'png', [1, 2, 3]), 'entra', $pidA, 'etag-1') === 'unchanged');
    ok('another directory may not replace it', personPhotoSetFromSync($c, 'user', $uid, pic(100, 100), 'ldap', $pidB, 'x') === 'kept');
    ok('a new fingerprint from the same one: set', personPhotoSetFromSync($c, 'user', $uid, pic(100, 100), 'entra', $pidA, 'etag-2') === 'set');
    ok('the directory has none now: its photo is removed', personPhotoSetFromSync($c, 'user', $uid, null, 'entra', $pidA, null) === 'removed' && personPhotoRow($c, 'user', $uid) === null);
    personPhotoSetByHand($c, 'user', $uid, pic(200, 200), 'manual', $admin);
    ok('a directory never replaces a photo set by hand', personPhotoSetFromSync($c, 'user', $uid, pic(100, 100), 'entra', $pidA, 'etag-3') === 'kept'
        && personPhotoRow($c, 'user', $uid)['source'] === 'manual');
    ok('...nor removes it when it has none', personPhotoSetFromSync($c, 'user', $uid, null, 'entra', $pidA, null) === 'kept' && personPhotoRow($c, 'user', $uid) !== null);
    ok('an unusable directory picture is refused, not stored', personPhotoSetFromSync($c, 'analyst', $plain, 'not a picture', 'ldap', $pidB, 'h') === 'refused' && personPhotoRow($c, 'analyst', $plain) === null);
    personPhotoRemove($c, 'user', $uid);

    // ── 3. Microsoft 365: the photo pass with fake Graph answers ────────────
    $calls = [];
    $graph = function (array $answers) use (&$calls) {
        return function (string $path) use ($answers, &$calls) { $calls[] = $path; foreach ($answers as $re => $a) if (preg_match($re, $path)) return $a; return [404, '']; };
    };
    $oid = 'zz-oid-' . bin2hex(random_bytes(4));
    $prov = ['id' => $pidA];
    $calls = [];
    $r = entraSyncPhotos($c, [], $prov, [$oid => $uid], $graph(['#/photo$#' => [200, json_encode(['@odata.mediaEtag' => 'W/"m1"'])], '#/photos/96x96/\$value$#' => [200, pic(96, 96, 'jpeg')]]));
    ok('Entra: a person with a photo gets it', $r['set'] === 1 && (personPhotoRow($c, 'user', $uid)['source'] ?? '') === 'entra', $r);
    $calls = [];
    $r = entraSyncPhotos($c, [], $prov, [$oid => $uid], $graph(['#/photo$#' => [200, json_encode(['@odata.mediaEtag' => 'W/"m1"'])]]));
    ok('Entra: same media ETag - the picture is not downloaded again', $r['set'] === 0 && count($calls) === 1, $calls);
    $r = entraSyncPhotos($c, [], $prov, [$oid => $uid], $graph([]));
    ok('Entra: Graph says no photo (404) - theirs is removed', $r['removed'] === 1 && personPhotoRow($c, 'user', $uid) === null, $r);
    $calls = [];
    $r = entraSyncPhotos($c, [], $prov, ['a' => $uid, 'b' => $uid, 'c' => $uid], $graph(['#/photo$#' => [403, '']]));
    ok('Entra: a 403 stops the pass at the first person', $r['failed'] === 1 && count($calls) === 1, [$r, $calls]);

    // ── 4. Active Directory: the attribute ─────────────────────────────────
    ok('LDAP: thumbnailPhoto is read', dsyncPhotoBytes(['thumbnailphoto' => ['count' => 1, 0 => 'abc']]) === 'abc');
    ok('LDAP: jpegPhoto when there is no thumbnail', dsyncPhotoBytes(['jpegphoto' => ['count' => 1, 0 => 'xyz']]) === 'xyz');
    ok('LDAP: neither - null', dsyncPhotoBytes(['cn' => ['count' => 1, 0 => 'x']]) === null);
    $mapped = dsyncMapPerson(['samaccountname' => ['count' => 1, 0 => 'zz'], 'thumbnailphoto' => ['count' => 1, 0 => "\xff\xd8\xff"], 'dn' => 'cn=zz'], ['ldap_attr_username' => 'sAMAccountName']);
    ok('LDAP: the picture stays out of the mapped person (it is logged and shown as JSON)', $mapped !== null && json_encode($mapped) !== false && !in_array("\xff\xd8\xff", $mapped, true), $mapped);

    // ── 5. who may see and change ──────────────────────────────────────────
    setSetting($conn, 'people_photos_show', '0'); setSetting($conn, 'people_photos_self', '0');
    $c = fresh();
    ok('photos off: nobody may change one, not even an administrator', !personPhotoCanChange($c, $admin, 'user', $uid));
    ok('photos off: no versions handed to a page', personPhotoVersions($c, 'user', [$uid]) === []);
    setSetting($conn, 'people_photos_show', '1');
    $c = fresh();
    ok('an administrator may change a person\'s photo', personPhotoCanChange($c, $admin, 'user', $uid));
    ok('an analyst without the permission may not change another\'s', !personPhotoCanChange($c, $plain, 'analyst', $admin));
    ok('...nor their own while analysts may not set their own', !personPhotoCanChange($c, $plain, 'analyst', $plain));
    setSetting($conn, 'people_photos_self', '1');
    $c = fresh();
    ok('...but their own once System -> Profile photos allows it', personPhotoCanChange($c, $plain, 'analyst', $plain));
    ok('...and still not someone else\'s', !personPhotoCanChange($c, $plain, 'user', $uid));

    // ── 6. the REST API ────────────────────────────────────────────────────
    $key = function (int $analyst, array $perms) use ($conn, $tag, &$made): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
             ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $analyst, json_encode($perms)]);
        $made['keys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $rest = function (string $k, string $method, string $path, ?string $raw = null, string $type = 'image/png') use ($url): array {
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');   // ?size= goes beside path=, not inside it
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path) . ($query !== '' ? '&' . $query : ''));
        $h = ['Authorization: Bearer ' . $k];
        if ($raw !== null) $h[] = 'Content-Type: ' . $type;
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]
            + ($raw !== null ? [CURLOPT_POSTFIELDS => $raw] : []));
        $body = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($body, true), $body, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    };
    $all = ['profile_photos' => ['read', 'update', 'delete']];
    $kAdmin = $key($admin, $all);
    $kPlain = $key($plain, $all);
    $kNone  = $key($admin, ['users' => ['read']]);

    [$s, $j] = $rest($kAdmin, 'PUT', "/users/$uid/photo", pic(240, 160));
    ok('REST PUT: the raw picture becomes the photo, source api', $s === 200 && ($j['data']['has_photo'] ?? null) === true && ($j['data']['source'] ?? '') === 'api', [$s, $j]);
    [$s, $j] = $rest($kAdmin, 'GET', "/users/$uid/photo");
    ok('REST GET: the details and both content paths', $s === 200 && isset($j['data']['content']['32']), [$s, $j]);
    [$s, , $bytes, $ctype] = $rest($kAdmin, 'GET', "/users/$uid/photo/content?size=32");
    $gi = @getimagesizefromstring($bytes);
    ok('REST GET content: a 32 pixel JPEG', $s === 200 && str_starts_with($ctype, 'image/jpeg') && $gi && $gi[0] === 32, [$s, $ctype]);
    [$s, $j] = $rest($kPlain, 'PUT', "/users/$uid/photo", pic(200, 200));
    ok('REST PUT: a key whose analyst lacks the Tickets permission is refused (403)', $s === 403, [$s, $j]);
    [$s] = $rest($kNone, 'GET', "/users/$uid/photo");
    ok('REST: a key without profile_photos is refused (403)', $s === 403);
    [$s, $j] = $rest($kAdmin, 'PUT', "/users/$uid/photo", pic(50, 50));
    ok('REST PUT: a 50 pixel picture is refused (422)', $s === 422, [$s, $j]);
    [$s, $j] = $rest($kPlain, 'PUT', "/analysts/$plain/photo", pic(150, 150));
    ok('REST PUT: an analyst may set their OWN when analysts may set their own', $s === 200 && ($j['data']['source'] ?? '') === 'api', [$s, $j]);
    [$s, $j] = $rest($kAdmin, 'DELETE', "/users/$uid/photo");
    ok('REST DELETE: initials again', $s === 200 && ($j['data']['has_photo'] ?? null) === false, [$s, $j]);
    [$s] = $rest($kAdmin, 'GET', '/users/99999999/photo');
    ok('REST: an unknown person is 404', $s === 404);

    // ── 7. the photo goes with its person ──────────────────────────────────
    $c = fresh();
    personPhotoSetByHand($c, 'user', $uid, pic(120, 120), 'manual', $admin);
    userDeletePerson($c, $uid);
    $made['users'] = [];
    ok('deleting a person deletes their photo', personPhotoRow($c, 'user', $uid) === null);
    ok('the analyst has a photo before leaving', personPhotoRow($c, 'analyst', $plain) !== null);
    analystRemovePersonal($c, $plain);   // what Anonymise and Delete both run
    ok('anonymising or deleting an analyst deletes their photo', personPhotoRow($c, 'analyst', $plain) === null);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids)) ?: '0';
    foreach (["DELETE FROM person_photos WHERE (owner_type = 'user' AND owner_id IN (" . $in($made['users']) . ")) OR (owner_type = 'analyst' AND owner_id IN (" . $in($made['analysts']) . "))",
              "DELETE FROM users WHERE id IN (" . $in($made['users']) . ")",
              "DELETE FROM api_keys WHERE id IN (" . $in($made['keys']) . ")",
              "DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")",
              "DELETE FROM auth_providers WHERE id IN (" . $in($made['providers']) . ")"] as $sql) {
        try { $conn->exec($sql); } catch (Throwable $e) { echo "  (cleanup: {$e->getMessage()})\n"; }
    }
    foreach ($oldSettings as $k => $v) setSetting($conn, $k, $v);
    $left = (int)$conn->query("SELECT COUNT(*) FROM users WHERE display_name LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM analysts WHERE full_name LIKE " . $conn->quote("$tag%"))->fetchColumn();
    ok('nothing left behind', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
