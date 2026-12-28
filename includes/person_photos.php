<?php
/**
 * Profile photos (discussion #545) - one photo per person (a `users` row) and per analyst.
 *
 *   personPhotosReady($conn)                       the table exists
 *   personPhotosShown($conn)                       System -> Profile photos: Show profile photos (off)
 *   personPhotoSelfAllowed($conn)                  ... Analysts can set their own photo (off)
 *   personPhotoMake($bytes)                        the uploaded picture, re-drawn to 96 and 32 px squares
 *   personPhotoSetByHand(...)                      Upload on a page, the analyst's own, or the REST API
 *   personPhotoSetFromSync(...)                    a directory import (Entra, LDAP)
 *   personPhotoRemove(...) / personPhotoGet(...)   remove one / read one to serve it
 *   personPhotoCanChange(...) / personPhotoCanSee(...)
 *
 * THE RULE for more than one source (decided 26 Dec 2026, wiki Profile-Photos-Design):
 *  - a person has ONE photo, and the row remembers where it came from;
 *  - a photo set BY HAND (manual, self, api) wins - no sync replaces it until it is removed;
 *  - a DIRECTORY (entra, ldap) replaces only a photo it set itself (same source and the same
 *    provider), or fills an empty one; a photo the directory no longer has is removed only if
 *    that directory set it. So two directories holding the same person never fight.
 *
 * TRAP: a photo is never stored or served as it was uploaded. It is decoded by GD and drawn
 * again as a JPEG - nothing that can carry a script (SVG, HTML) survives, and EXIF (GPS,
 * camera) is dropped with it.
 *
 * TRAP: serving checks the reader may see that person, exactly as the person's page does
 * (analystCanAccessUser()); a photo id in an address grants nothing.
 */

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/rbac.php';

const PERSON_PHOTO_TYPES = ['user', 'analyst'];
const PERSON_PHOTO_HAND_SOURCES = ['manual', 'self', 'api'];
const PERSON_PHOTO_SYNC_SOURCES = ['entra', 'ldap'];
const PERSON_PHOTO_MAX_BYTES = 5 * 1048576;   // what may be uploaded (it is stored far smaller)
const PERSON_PHOTO_MIN_SIDE = 96;             // smaller cannot fill the 96 px square without blurring
const PERSON_PHOTO_MIN_SYNC_SIDE = 48;        // what a directory may bring (see personPhotoMake)
const PERSON_PHOTO_MAX_SIDE = 8000;           // a 64-megapixel picture is plenty; larger is refused before decoding

/** Has Database Verification created person_photos? */
function personPhotosReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $conn->query("SELECT 1 FROM person_photos LIMIT 0"); $ready[$k] = true; }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/** A System -> Profile photos tick (system_settings, '1' = on; absent = off). */
function personPhotoSetting(PDO $conn, string $key): bool
{
    static $cache = [];
    $k = spl_object_id($conn) . $key;
    if (!array_key_exists($k, $cache)) {
        try {
            $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
            $st->execute([$key]);
            $cache[$k] = (string)$st->fetchColumn() === '1';
        } catch (Throwable $e) {
            $cache[$k] = false;
        }
    }
    return $cache[$k];
}

/** Show profile photos - off by default: initials everywhere, as before. */
function personPhotosShown(PDO $conn): bool
{
    return personPhotosReady($conn) && personPhotoSetting($conn, 'people_photos_show');
}

/** Analysts can set their own photo (Preferences) - off by default. */
function personPhotoSelfAllowed(PDO $conn): bool
{
    return personPhotosShown($conn) && personPhotoSetting($conn, 'people_photos_self');
}

/** Can this server re-draw pictures? GD with JPEG (Docker ships it, #424). */
function personPhotoGd(): bool
{
    return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
}

/**
 * An uploaded picture as the two stored squares, cut from its middle.
 *
 * @param int $minSide  the smallest side accepted - 96 for an upload; a directory import passes
 *                      PERSON_PHOTO_MIN_SYNC_SIDE, because Active Directory thumbnails are often
 *                      smaller and a slightly soft photo beats none for a picture nobody chose.
 * @return array{96: string, 32: string}  JPEG bytes
 * @throws ServiceError validation - not a JPEG, PNG or WebP, too large, too small, unreadable
 */
function personPhotoMake(string $bytes, int $minSide = PERSON_PHOTO_MIN_SIDE): array
{
    require_once __DIR__ . '/service_context.php';
    if (!personPhotoGd()) throw new ServiceError('conflict', 'no_gd', 'This server cannot store photos: the PHP GD extension is not installed.');
    if ($bytes === '') throw new ServiceError('validation', 'missing_field', 'No photo was sent.');
    if (strlen($bytes) > PERSON_PHOTO_MAX_BYTES) throw new ServiceError('validation', 'invalid_file', 'A photo can be at most 5 MB.');
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        throw new ServiceError('validation', 'invalid_file', 'A photo must be a JPEG, PNG or WebP picture.');
    }
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if (min($w, $h) < $minSide) throw new ServiceError('validation', 'invalid_file', 'A photo must be at least ' . $minSide . ' pixels on each side.');
    if (max($w, $h) > PERSON_PHOTO_MAX_SIDE) throw new ServiceError('validation', 'invalid_file', 'A photo can be at most ' . PERSON_PHOTO_MAX_SIDE . ' pixels on a side.');
    $img = @imagecreatefromstring($bytes);
    if (!$img) throw new ServiceError('validation', 'invalid_file', 'That photo could not be read.');
    // Phones store a photo sideways and say so in EXIF: turn it upright.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
        $rot = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($rot) { $r = imagerotate($img, $rot, 0); if ($r) { $img = $r; [$w, $h] = [imagesx($img), imagesy($img)]; } }
    }
    $side = min($w, $h);
    $sx = (int)(($w - $side) / 2);
    $sy = (int)(($h - $side) / 2);
    $out = [];
    foreach ([96, 32] as $size) {
        $sq = imagecreatetruecolor($size, $size);
        imagefill($sq, 0, 0, imagecolorallocate($sq, 255, 255, 255));   // JPEG has no transparency
        imagecopyresampled($sq, $img, 0, 0, $sx, $sy, $size, $size, $side, $side);
        ob_start();
        $ok = imagejpeg($sq, null, $size === 96 ? 85 : 80);
        $data = (string)ob_get_clean();
        if (!$ok || $data === '') throw new ServiceError('validation', 'invalid_file', 'That photo could not be stored.');
        $out[$size] = $data;
    }
    return $out;
}

/** The stored row for a person or analyst (without the pictures), or null. */
function personPhotoRow(PDO $conn, string $type, int $id): ?array
{
    if (!personPhotosReady($conn) || !in_array($type, PERSON_PHOTO_TYPES, true) || $id <= 0) return null;
    $st = $conn->prepare("SELECT id, source, source_provider_id, source_etag, updated_datetime FROM person_photos WHERE owner_type = ? AND owner_id = ?");
    $st->execute([$type, $id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Store the squares, replacing any earlier photo of that person. */
function personPhotoStore(PDO $conn, string $type, int $id, array $sq, string $source, ?int $providerId, ?string $etag, ?int $byAnalystId): void
{
    $st = $conn->prepare(
        "INSERT INTO person_photos (owner_type, owner_id, photo_96, photo_32, mime_type, source, source_provider_id, source_etag, updated_by_analyst_id, updated_datetime)
         VALUES (?, ?, ?, ?, 'image/jpeg', ?, ?, ?, ?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE photo_96 = VALUES(photo_96), photo_32 = VALUES(photo_32), mime_type = VALUES(mime_type), source = VALUES(source),
             source_provider_id = VALUES(source_provider_id), source_etag = VALUES(source_etag),
             updated_by_analyst_id = VALUES(updated_by_analyst_id), updated_datetime = VALUES(updated_datetime)"
    );
    $st->bindValue(1, $type);
    $st->bindValue(2, $id, PDO::PARAM_INT);
    $st->bindValue(3, $sq[96], PDO::PARAM_LOB);
    $st->bindValue(4, $sq[32], PDO::PARAM_LOB);
    $st->bindValue(5, $source);
    $st->bindValue(6, $providerId, $providerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->bindValue(7, $etag);
    $st->bindValue(8, $byAnalystId, $byAnalystId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->execute();
}

/**
 * A photo set by hand - Upload on the person's or analyst's page ('manual'), the analyst's own
 * in Preferences ('self') or the REST API ('api'). It wins over every directory until removed.
 * The caller checks personPhotoCanChange() first.
 */
function personPhotoSetByHand(PDO $conn, string $type, int $id, string $bytes, string $source, ?int $byAnalystId): void
{
    require_once __DIR__ . '/service_context.php';
    if (!personPhotosReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification (System -> Database) before adding photos.');
    if (!in_array($source, PERSON_PHOTO_HAND_SOURCES, true)) throw new InvalidArgumentException("Not a hand source: $source");
    personPhotoStore($conn, $type, $id, personPhotoMake($bytes), $source, null, null, $byAnalystId);
}

/**
 * What a directory import brings for one person: its photo bytes, or null when the directory
 * has none. Applies THE RULE above.
 *
 * @param string $source  'entra' | 'ldap'
 * @param ?string $etag  the directory's own fingerprint (Graph's media ETag; a hash for LDAP) - unchanged = nothing to do
 * @return string  'set' | 'unchanged' | 'removed' | 'kept' (another source owns it) | 'none' | 'refused' (the picture was not usable)
 */
function personPhotoSetFromSync(PDO $conn, string $type, int $id, ?string $bytes, string $source, int $providerId, ?string $etag): string
{
    if (!personPhotosReady($conn) || !in_array($source, PERSON_PHOTO_SYNC_SOURCES, true)) return 'none';
    $row = personPhotoRow($conn, $type, $id);
    $ours = $row && $row['source'] === $source && (int)$row['source_provider_id'] === $providerId;
    if ($row && !$ours) return 'kept';                     // set by hand, or by another directory
    if ($bytes === null || $bytes === '') {
        if ($ours) { personPhotoRemove($conn, $type, $id); return 'removed'; }
        return 'none';
    }
    if ($ours && $etag !== null && $etag !== '' && hash_equals((string)$row['source_etag'], $etag)) return 'unchanged';
    try {
        $sq = personPhotoMake($bytes, PERSON_PHOTO_MIN_SYNC_SIDE);
    } catch (Throwable $e) {
        error_log("[personPhotoSetFromSync] $source photo for $type $id: " . $e->getMessage());
        return 'refused';
    }
    personPhotoStore($conn, $type, $id, $sq, $source, $providerId, $etag, null);
    return 'set';
}

/** Remove a person's photo (initials again). */
function personPhotoRemove(PDO $conn, string $type, int $id): bool
{
    if (!personPhotosReady($conn)) return false;
    $st = $conn->prepare("DELETE FROM person_photos WHERE owner_type = ? AND owner_id = ?");
    $st->execute([$type, $id]);
    return $st->rowCount() > 0;
}

/**
 * The stand-in photos for analysts who have none of their own: analyst id => users.id of the
 * person (People) with the same email address who HAS a photo (28 Dec 2026). The analyst and
 * that person are the same human on the two sides of FreeITSM, so a photo a directory import
 * (Entra, LDAP) or an upload put on the person shows on the analyst too.
 *
 * Only a gap is filled: an analyst's own photo (set by hand) always wins, and removing it brings
 * the stand-in back. Several people with that address: the lowest id with a photo.
 *
 * TRAP: personPhotoGet() and personPhotoVersions() both ask this for 'analyst' - the one decides
 * what is served, the other whether a page prints the photo at all. Change one, change both, or
 * a page prints an address that answers 404 (a broken image instead of initials).
 *
 * @param int[] $analystIds
 * @return array<int,int>
 */
function personPhotoAnalystStandIns(PDO $conn, array $analystIds): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $analystIds)), fn($i) => $i > 0));
    if (!$ids || !personPhotosReady($conn)) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = $conn->prepare(
            "SELECT a.id AS aid, MIN(u.id) AS uid
               FROM analysts a
               JOIN users u ON a.email IS NOT NULL AND TRIM(a.email) <> '' AND LOWER(TRIM(u.email)) = LOWER(TRIM(a.email))
               JOIN person_photos pu ON pu.owner_type = 'user' AND pu.owner_id = u.id
               LEFT JOIN person_photos pa ON pa.owner_type = 'analyst' AND pa.owner_id = a.id
              WHERE a.id IN ($in) AND pa.id IS NULL
              GROUP BY a.id"
        );
        $st->execute($ids);
    } catch (Throwable $e) {
        error_log('[personPhotoAnalystStandIns] ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['aid']] = (int)$r['uid'];
    return $out;
}

/** One square to serve: ['data', 'mime', 'updated'] or null. An analyst with none borrows their person's (above). */
function personPhotoGet(PDO $conn, string $type, int $id, int $size): ?array
{
    if (!personPhotosReady($conn) || !in_array($type, PERSON_PHOTO_TYPES, true)) return null;
    $col = $size <= 32 ? 'photo_32' : 'photo_96';
    $st = $conn->prepare("SELECT $col AS data, mime_type, updated_datetime FROM person_photos WHERE owner_type = ? AND owner_id = ?");
    $st->execute([$type, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r && $type === 'analyst' && ($uid = personPhotoAnalystStandIns($conn, [$id])[$id] ?? 0) > 0) {
        $st->execute(['user', $uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    }
    return $r ? ['data' => (string)$r['data'], 'mime' => (string)$r['mime_type'], 'updated' => (string)$r['updated_datetime']] : null;
}

/**
 * Who has a photo, of a list - id => updated datetime (the version in a photo's address,
 * so a changed photo is fetched again). Empty when photos are not shown.
 *
 * @param int[] $ids
 * @return array<int,string>
 */
function personPhotoVersions(PDO $conn, string $type, array $ids): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), fn($i) => $i > 0));
    if (!$ids || !personPhotosShown($conn)) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT owner_id, updated_datetime FROM person_photos WHERE owner_type = ? AND owner_id IN ($in)");
    $st->execute(array_merge([$type], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['owner_id']] = strtotime((string)$r['updated_datetime']) ?: 1;
    if ($type === 'analyst' && ($missing = array_values(array_diff($ids, array_keys($out))))) {
        // Analysts with no photo of their own borrow their person's (personPhotoAnalystStandIns).
        // The person's version goes in the analyst's address, so a new import fetches afresh.
        $stand = personPhotoAnalystStandIns($conn, $missing);
        if ($stand) {
            $userVersions = personPhotoVersions($conn, 'user', array_values($stand));
            foreach ($stand as $aid => $uid) if (isset($userVersions[$uid])) $out[$aid] = $userVersions[$uid];
        }
    }
    return $out;
}

/** The address a page puts in an <img> - relative to the app root. */
function personPhotoUrl(string $type, int $id, int $size, $version): string
{
    return 'api/people/photo.php?type=' . $type . '&id=' . $id . '&size=' . ($size <= 32 ? 32 : 96) . '&v=' . rawurlencode((string)$version);
}

/**
 * May this analyst SEE that person's photo? The same rule as their page: a person the
 * analyst can reach (analystCanAccessUser), or any analyst (analysts see one another today).
 */
function personPhotoCanSee(PDO $conn, int $analystId, string $type, int $id): bool
{
    if ($analystId <= 0 || $id <= 0) return false;
    if ($type === 'analyst') return true;
    if ($type === 'user') return analystCanAccessUser($conn, $analystId, $id);
    return false;
}

/**
 * May this analyst change (upload or remove) that photo?
 *  - their OWN analyst photo: when Analysts can set their own photo is on;
 *  - anyone else's: the Tickets permission "Change people's and analysts' profile photos"
 *    (administrators always), and for a person, only one they can reach.
 */
function personPhotoCanChange(PDO $conn, int $analystId, string $type, int $id): bool
{
    if ($analystId <= 0 || $id <= 0 || !personPhotosShown($conn)) return false;
    if ($type === 'analyst' && $id === $analystId && personPhotoSelfAllowed($conn)) return true;
    if (!analystHasCapability($conn, $analystId, Cap::TICKETS_PEOPLE_PHOTOS)) return false;
    return $type === 'analyst' ? true : ($type === 'user' && analystCanAccessUser($conn, $analystId, $id));
}

/** The team's choice, Tickets -> Settings -> General: on unless saved as '0'. */
function personPhotoConversationTeamOn(PDO $conn): bool
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_conversation_photos'");
        $st->execute();
        return (string)$st->fetchColumn() !== '0';
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Photos in the ticket conversation (28 Dec 2026): a small photo beside each note's author and
 * each message's sender. Three switches, all of which must agree:
 *  - System -> Profile photos shows photos at all (off by default);
 *  - Tickets -> Settings -> General, for the whole team ('ticket_conversation_photos', on unless '0');
 *  - Preferences -> Display, each analyst's own opt-out ('tickets_conversation_photos' = 'off').
 */
function personPhotoConversationOn(PDO $conn, int $analystId): bool
{
    if ($analystId <= 0 || !personPhotosShown($conn) || !personPhotoConversationTeamOn($conn)) return false;
    try {
        $st = $conn->prepare("SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = 'tickets_conversation_photos'");
        $st->execute([$analystId]);
        return (string)$st->fetchColumn() !== 'off';
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * The photo addresses (BASE_URL-prefixed, 32 px) a page may print for a list - id => url,
 * only for those who HAVE a photo (an analyst's own or their person's) AND whom this viewer
 * may see. Anyone missing gets initials in the browser; nothing printed here answers 404.
 *
 * @param int[] $ids
 * @return array<int,string>
 */
function personPhotoUrlsFor(PDO $conn, int $viewerId, string $type, array $ids): array
{
    $out = [];
    foreach (personPhotoVersions($conn, $type, $ids) as $id => $v) {
        if (personPhotoCanSee($conn, $viewerId, $type, $id)) $out[$id] = BASE_URL . personPhotoUrl($type, $id, 32, $v);
    }
    return $out;
}

/**
 * The people (users.id) behind a list of email addresses, for a sender in the conversation -
 * lower-cased address => users.id, preferring someone with a photo, then the lowest id.
 *
 * @param string[] $emails
 * @return array<string,int>
 */
function personPhotoUsersByEmail(PDO $conn, array $emails): array
{
    $emails = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim((string)$e)), $emails), fn($e) => $e !== '')));
    if (!$emails || !personPhotosReady($conn)) return [];
    $in = implode(',', array_fill(0, count($emails), '?'));
    $st = $conn->prepare(
        "SELECT LOWER(TRIM(u.email)) AS e, u.id, (p.id IS NOT NULL) AS has_photo
           FROM users u LEFT JOIN person_photos p ON p.owner_type = 'user' AND p.owner_id = u.id
          WHERE LOWER(TRIM(u.email)) IN ($in)
          ORDER BY has_photo DESC, u.id"
    );
    $st->execute($emails);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($out[$r['e']])) $out[$r['e']] = (int)$r['id'];
    return $out;
}

/**
 * "Use my Microsoft 365 photo" in Preferences (28 Dec 2026): offered when this browser session
 * signed in through a Microsoft Entra provider. Returns that provider's row (as stored) and the
 * analyst's Entra object id from the ID token, or null when it cannot be offered.
 *
 * The ID token was checked (signature, issuer, audience) at sign-in and kept in the session for
 * single sign-out; here it is only read for its `oid`. Nothing in it is trusted beyond that, and
 * the photo is fetched by FreeITSM's own app registration, not by the browser.
 */
function personPhotoEntraSelf(PDO $conn): ?array
{
    $pid = (int)($_SESSION['sso_provider_id'] ?? 0);
    $tok = (string)($_SESSION['sso_id_token'] ?? '');
    if ($pid <= 0 || substr_count($tok, '.') !== 2) return null;
    $part = explode('.', $tok)[1];
    $claims = json_decode((string)base64_decode(strtr($part, '-_', '+/') . str_repeat('=', (4 - strlen($part) % 4) % 4)), true);
    $oid = strtolower(trim((string)($claims['oid'] ?? '')));
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $oid)) return null;
    try {
        $st = $conn->prepare("SELECT * FROM auth_providers WHERE id = ? AND protocol = 'oidc' AND enabled = 1");
        $st->execute([$pid]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    require_once __DIR__ . '/entra_sync.php';
    if (!$p || !entraIsEntraIssuer((string)$p['issuer_url'])) return null;
    return ['provider' => $p, 'oid' => $oid];
}

/**
 * Fetch this analyst's Microsoft 365 photo and make it their own photo - as if they had
 * uploaded it (source 'self'), so no import replaces it. The caller checks
 * personPhotoCanChange() for the analyst's own photo first.
 *
 * Uses the provider's directory credentials (entraConfig - the sign-in app or its separate
 * directory app), which need the Microsoft Graph application permission User.Read.All.
 * Every way it can fail is a ServiceError with a sentence the analyst can pass on.
 *
 * @param ?callable $get  fn(string $path): [status, bytes] - entraGetBytes() unless a test hands in fake answers
 */
function personPhotoFromEntra(PDO $conn, int $analystId, ?callable $get = null): void
{
    require_once __DIR__ . '/service_context.php';
    $me = personPhotoEntraSelf($conn);
    if (!$me) throw new ServiceError('conflict', 'not_entra', 'Sign in with Microsoft to use your Microsoft 365 photo.');
    if ($get === null) {
        try {
            $cfg = entraConfig($me['provider']);
        } catch (Throwable $e) {
            throw new ServiceError('conflict', 'not_configured', 'FreeITSM cannot read Microsoft 365 photos yet: ' . $e->getMessage());
        }
        $get = fn(string $path) => entraGetBytes($cfg, $path);
    }
    $base = '/users/' . rawurlencode($me['oid']);
    [$code, $bytes] = $get($base . '/photos/240x240/$value');
    if ($code === 404) [$code, $bytes] = $get($base . '/photo/$value');
    if ($code === 404) throw new ServiceError('not_found', 'no_photo', 'Your Microsoft 365 account has no photo.');
    if ($code === 401 || $code === 403) {
        throw new ServiceError('forbidden', 'no_permission', 'FreeITSM\'s app registration may not read profile photos. An administrator adds the Microsoft Graph application permission User.Read.All and grants admin consent.');
    }
    if ($code !== 200 || $bytes === '') throw new ServiceError('conflict', 'graph_error', 'Microsoft 365 did not send the photo (HTTP ' . (int)$code . '). Try again in a minute.');
    personPhotoSetByHand($conn, 'analyst', $analystId, $bytes, 'self', $analystId);
}

/**
 * What goes INSIDE an avatar circle: the photo when there is one and photos are shown,
 * otherwise the initials, escaped - so a page swaps its initials for this one call and
 * looks exactly as before while photos are off. The <img> fills the circle (person-photo.css).
 *
 * TRAP: never print a person's photo URL without this (or personPhotoVersions) checking
 * that photos are shown - the endpoint would answer 404 and the page would show a broken
 * image where the initials used to be.
 */
function personPhotoAvatarInner(PDO $conn, string $type, int $id, string $initials, int $size = 96): string
{
    $v = $id > 0 ? (personPhotoVersions($conn, $type, [$id])[$id] ?? null) : null;
    if ($v === null) return htmlspecialchars($initials, ENT_QUOTES, 'UTF-8');
    return '<img class="pp-img" src="' . htmlspecialchars(BASE_URL . personPhotoUrl($type, $id, $size, $v), ENT_QUOTES, 'UTF-8') . '" alt="">';
}

/**
 * The Upload and Remove buttons that sit on an avatar, for an analyst allowed to change
 * that photo - '' otherwise, so a page can always print it. assets/js/person-photo.js
 * does the work and reloads the page; $hasPhoto decides whether Remove shows.
 */
function personPhotoControlsHtml(PDO $conn, int $analystId, string $type, int $id): string
{
    if (!personPhotosReady($conn) || !personPhotoGd() || !personPhotoCanChange($conn, $analystId, $type, $id)) return '';
    $has = personPhotoRow($conn, $type, $id) !== null;
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $data = ' data-pp-type="' . $h($type) . '" data-pp-id="' . (int)$id . '" data-pp-url="' . $h(BASE_URL . 'api/people/photo.php') . '"';
    $cam = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>';
    $x = '<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"></path></svg>';
    $out = '<button type="button" class="pp-btn pp-upload" data-pp-upload' . $data . ' title="' . $h(t('common.person_photo.upload_title')) . '" aria-label="' . $h(t('common.person_photo.upload_title')) . '">' . $cam . '</button>';
    if ($has) {
        $out .= '<button type="button" class="pp-btn pp-remove" data-pp-remove' . $data . ' title="' . $h(t('common.person_photo.remove_title')) . '" aria-label="' . $h(t('common.person_photo.remove_title')) . '">' . $x . '</button>';
    }
    return $out;
}

/**
 * The "Import profile photos" tick for a directory connection's page (system/sso/entra.php,
 * system/sso/provider.php for LDAP). It saves the moment it changes, through its own endpoint
 * (api/system/save_provider_photos.php), so neither page's big Save has to know about it.
 * '' before Database Verification has added auth_providers.import_photos.
 *
 * @param array $p  the auth_providers row
 * @param string $kind  'entra' | 'ldap' - which wording to use
 */
function personPhotoProviderTickHtml(array $p, string $kind): string
{
    if (!array_key_exists('import_photos', $p)) return '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $url = BASE_URL . 'api/system/save_provider_photos.php';
    // The same shape as the fields beside it: a heading, the hint, then the tick.
    return '<div class="fld">'
        . '<label for="fImportPhotos">' . $h(t('system.sso.photos_heading')) . '</label>'
        . '<div class="hint">' . $h(t('system.sso.photos_import_hint_' . ($kind === 'entra' ? 'entra' : 'ldap'))) . '</div>'
        . '<label class="chk"><input type="checkbox" id="fImportPhotos" data-provider="' . (int)$p['id'] . '" data-url="' . $h($url) . '"'
        . ((int)$p['import_photos'] === 1 ? ' checked' : '') . '> ' . $h(t('system.sso.photos_import')) . '</label>'
        . '</div>'
        . '<script>(function () {'
        . 'var c = document.getElementById("fImportPhotos"); if (!c) return;'
        . 'c.addEventListener("change", function () {'
        . 'fetch(c.dataset.url, {method: "POST", headers: {"Content-Type": "application/json"}, credentials: "same-origin",'
        . ' body: JSON.stringify({provider_id: Number(c.dataset.provider), import_photos: c.checked ? 1 : 0})})'
        . '.then(function (r) { return r.json(); }).then(function (d) {'
        . 'if (!d.success) { c.checked = !c.checked; window.showToast(d.error || "Save failed", "error"); return; }'
        . 'window.showToast(' . json_encode(t('common.saved'), JSON_HEX_TAG | JSON_HEX_QUOT) . ', "success");'
        . '}).catch(function () { c.checked = !c.checked; window.showToast("Save failed", "error"); });'
        . '});'
        . '})();</script>';
}
