<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Knowledge picture descriptions (#605 follow-up): the optional model that describes the
 * pictures in public articles, so the web chat can choose a picture by what it shows.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=<session dir>
 *   php tests/knowledge-picture-descriptions.php
 *
 *   - OFF without a model: nothing described, and the chat still offers every picture by its
 *     alt text (the fallback Ed asked for);
 *   - the picture really reaches the model (the stand-in reads it back: size and format), in
 *     the OpenAI shape, and in Anthropic's shape from aiUserContent();
 *   - only pictures in PUBLIC live articles - an internal article's picture is never sent;
 *   - one description per picture (the same picture in two articles once), never redone; a
 *     changed picture is a new one;
 *   - a description is cleaned: text in a picture cannot forge a chat picture marker;
 *   - the chat's label becomes "<alt> - <description>" (just the description for a pasted one);
 *   - a model that cannot see: the reason kept, three tries, then left alone; Describe retries;
 *   - the settings endpoint (status, Describe) and the background job, through their real doors.
 *
 * Uses the stand-in model server (tests/ai-compatible/mock.php). Writes ZZ605D articles,
 * one stored picture, description rows; removes them all and puts the AI settings back.
 *
 * @wiki Web-Chat-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ai_settings.php';
require_once __DIR__ . '/../includes/services/knowledge.php';
require_once __DIR__ . '/../includes/services/knowledge_images.php';
require_once __DIR__ . '/../includes/knowledge/picture_descriptions.php';
require_once __DIR__ . '/../includes/webchat/images.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install.\n");
}
echo "\nKnowledge picture descriptions (#605 follow-up)\n" . str_repeat('=', 72) . "\n";
if (!kbPictureDescriptionsReady($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui');

// Real pictures, drawn with GD, embedded as the editor embeds them.
$draw = function (int $w, int $h, array $rgb, string $fn): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    imagefilledrectangle($im, 5, 5, $w - 6, 20, imagecolorallocate($im, 30, 90, 200));
    ob_start(); $fn($im); $b = ob_get_clean(); imagedestroy($im);
    return $b;
};
$png  = $draw(160, 90, [240, 240, 240], 'imagepng');
$jpeg = $draw(200, 100, [250, 230, 200], 'imagejpeg');
$png2 = $draw(161, 90, [240, 240, 240], 'imagepng');   // "the same screen, retaken"
$img  = fn(string $bytes, string $type, string $alt = '') => '<p><img src="data:' . $type . ';base64,' . base64_encode($bytes) . '"' . ($alt !== '' ? ' alt="' . $alt . '"' : '') . '></p>';
$key  = fn(string $bytes) => 'e:' . sha1(base64_encode($bytes));

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zzpd' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/knowledge/picture_descriptions.php");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 120];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

$ns = KB_DESCRIBE_NS;
$nsOrig = [];
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
foreach (aiSettingsKeys($ns) as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $nsOrig[$k] = $v === false ? null : $v; }
$before = array_flip($conn->query('SELECT picture_key FROM knowledge_picture_descriptions')->fetchAll(PDO::FETCH_COLUMN));
$port = 19900 + random_int(0, 99);
$mock = null; $articles = []; $files = [];
$useModel = function (string $model) use ($conn, $ns, $port) {
    aiSettingsSave($conn, $ns, ['provider' => 'openai_compatible', 'model' => $model, 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
};
$row = function (string $k) use ($conn): array {
    $s = $conn->prepare('SELECT * FROM knowledge_picture_descriptions WHERE picture_key = ?'); $s->execute([$k]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};

try {
    foreach ($nsOrig as $k => $v) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    $mk = function (string $title, string $aud) use ($conn, $ctx, &$articles) {
        $r = KnowledgeService::saveArticle($conn, $ctx, ['title' => $title, 'body_html' => '<p>x</p>', 'audience' => $aud]);
        return $articles[] = is_array($r) ? (int)$r['id'] : (int)$r;
    };
    $pub1 = $mk('ZZ605D Signing in', 'public');
    $pub2 = $mk('ZZ605D Same screen again', 'public');
    $int  = $mk('ZZ605D Internal only', 'internal');
    // A stored picture (the REST API's kind) in the first article.
    $stored = bin2hex(random_bytes(16)) . '.png';
    if (!is_dir(KnowledgeImageService::directory())) mkdir(KnowledgeImageService::directory(), 0775, true);
    $files[] = KnowledgeImageService::directory() . '/' . $stored;
    file_put_contents(end($files), $png2);
    $conn->prepare('INSERT INTO knowledge_images (article_id, stored_name, original_name, mime_type, size_bytes, sha256, created_by_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
         ->execute([$pub1, $stored, 'zz-panel.png', 'image/png', strlen($png2), hash('sha256', $png2), $admin]);
    $storedId = (int)$conn->lastInsertId();
    $body1 = '<p>Sign in like this.</p>' . $img($png, 'image/png', 'The sign-in box') . $img($jpeg, 'image/jpeg')
           . '<p><img src="' . BASE_URL . 'api/knowledge/image.php?id=' . $storedId . '" alt="Panel"></p>';
    $set = $conn->prepare('UPDATE knowledge_articles SET body = ? WHERE id = ?');
    $set->execute([$body1, $pub1]);
    $set->execute(['<p>Again.</p>' . $img($png, 'image/png', 'Sign-in box again'), $pub2]);
    $intPic = $draw(150, 80, [10, 10, 10], 'imagepng');
    $set->execute(['<p>Secret.</p>' . $img($intPic, 'image/png', 'Internal screen'), $int]);
    $mine = [$key($png), $key($jpeg), 's:' . $storedId];

    echo "\nWith no model set up\n";
    ok('the feature is off', kbPictureDescriberConfig($conn) === null);
    $r = kbDescribePictures($conn, 50);
    ok('...and describes nothing', !$r['configured'] && $r['described'] === 0, json_encode($r));
    $rows = [['id' => $pub1, 'title' => 'ZZ605D Signing in', 'body' => $body1]];
    $pics = webchatArticlePictures($conn, $rows);
    ok('the chat still offers every picture, by its alt text (pictures work without the model)',
        count($pics[$pub1] ?? []) === 3 && in_array('The sign-in box', $pics[$pub1], true) && in_array('a picture in ZZ605D Signing in', $pics[$pub1], true), json_encode($pics));

    echo "\nThe picture reaches the model\n";
    $u = aiUserContent(['user' => 'hi', 'image' => ['mime' => 'image/png', 'base64' => 'AAAA']], true);
    ok("Anthropic's shape: an image block (base64) then the text", is_array($u) && $u[0]['type'] === 'image' && $u[0]['source']['type'] === 'base64' && $u[0]['source']['media_type'] === 'image/png' && $u[1]['text'] === 'hi', json_encode($u));
    $u = aiUserContent(['user' => 'hi', 'image' => ['mime' => 'image/png', 'base64' => 'AAAA']], false);
    ok("the OpenAI shape: the text then an image_url part holding a data: address", is_array($u) && $u[1]['type'] === 'image_url' && $u[1]['image_url']['url'] === 'data:image/png;base64,AAAA', json_encode($u));
    ok('...and with no picture every other call is unchanged (a plain string)', aiUserContent(['user' => 'hi'], false) === 'hi');

    $mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
        [1 => ['file', sys_get_temp_dir() . "/kpd-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/kpd-$port.err", 'w']], $pipes, dirname(__DIR__));
    usleep(700000);
    $useModel('vision-describe');
    ok('with a model set up, the feature is on', kbPictureDescriberConfig($conn) !== null);
    $r = kbDescribePictures($conn, 200);
    $d = $row($key($png));
    ok('a PNG reached the model intact (it read back 160x90 image/png)', str_contains((string)($d['description'] ?? ''), '160x90 image/png'), json_encode($d));
    ok('...a JPEG too (200x100 image/jpeg)', str_contains((string)($row($key($jpeg))['description'] ?? ''), '200x100 image/jpeg'));
    ok('...and a stored picture, read from its file (161x90)', str_contains((string)($row('s:' . $storedId)['description'] ?? ''), '161x90 image/png'));
    ok('an INTERNAL article\'s picture is never sent', $row($key($intPic)) === []);
    ok('the description is cleaned: no brackets, so it cannot forge a chat picture', !preg_match('/[\[\]()]/', (string)$d['description']), (string)$d['description']);
    ok('the model is recorded with it', ($d['model'] ?? '') === 'vision-describe');
    $n = (int)$conn->query("SELECT COUNT(*) FROM knowledge_picture_descriptions WHERE picture_key = " . $conn->quote($key($png)))->fetchColumn();
    ok('the same picture in two articles is described once', $n === 1 && (int)$d['attempts'] === 1);

    echo "\nThe chat uses them\n";
    $pics = webchatArticlePictures($conn, $rows);
    $byRef = $pics[$pub1] ?? [];
    $pngLabel = $byRef['e' . $pub1 . '-' . sha1(base64_encode($png))] ?? '';
    $jpgLabel = $byRef['e' . $pub1 . '-' . sha1(base64_encode($jpeg))] ?? '';
    ok('a picture with a caption: "<caption> - <what the model saw>"', str_starts_with($pngLabel, 'The sign-in box - A 160x90'), $pngLabel);
    ok('a pasted picture (no caption): just what the model saw', str_starts_with($jpgLabel, 'A 200x100'), $jpgLabel);
    $offered = webchatNumberPictures($pics);
    $ctxText = webchatContextWithPictures($rows, $pics, $offered);
    ok('the AI\'s context has exactly the three real markers - the forged one in the description is not a marker',
        preg_match_all('/\[picture \d+:/', $ctxText) === 3 && !str_contains($ctxText, '[picture 9'), $ctxText);

    echo "\nOnce each\n";
    $r = kbDescribePictures($conn, 200);
    ok('a second run describes nothing of these again', (int)$row($key($png))['attempts'] === 1 && (int)$row($key($jpeg))['attempts'] === 1);
    $set->execute([str_replace(base64_encode($jpeg), base64_encode($draw(201, 100, [250, 230, 200], 'imagejpeg')), $body1), $pub1]);
    $s = kbPictureDescriptionStatus($conn);
    ok('a changed picture is a new picture, waiting to be described', $s['waiting'] >= 1, json_encode($s));
    $set->execute([$body1, $pub1]);

    echo "\nA model that cannot see\n";
    $useModel('vision-fail');
    $set->execute(['<p>Again.</p>' . $img($png, 'image/png', 'Sign-in box again') . $img($png2 = $draw(170, 90, [200, 255, 200], 'imagepng'), 'image/png', 'New'), $pub2]);
    $mine[] = $key($png2);
    kbDescribePictures($conn, 200);
    $f = $row($key($png2));
    ok('the failure is kept with the provider\'s reason', array_key_exists('description', $f) && $f['description'] === null && str_contains((string)$f['error'], 'image input'), json_encode($f));
    kbDescribePictures($conn, 200); kbDescribePictures($conn, 200); kbDescribePictures($conn, 200);
    ok('...tried three times, then left alone', (int)$row($key($png2))['attempts'] === 3);
    $s = kbPictureDescriptionStatus($conn);
    ok('the settings status counts it as could not be described, with the reason', $s['failed'] >= 1 && str_contains((string)$s['last_error'], 'image input'), json_encode($s));

    echo "\nThe settings endpoint and the background job\n";
    $useModel('vision-describe');
    $g = $http();
    ok('GET gives the status', ($g['success'] ?? false) && ($g['status']['configured'] ?? false) === true, json_encode($g));
    $p = $http(['action' => 'describe', 'retry' => true]);
    ok('Describe (with retry) tries the given-up picture again, and describes it', ($p['success'] ?? false) && str_contains((string)($row($key($png2))['description'] ?? ''), '170x90'), json_encode($p));
    $conn->prepare('DELETE FROM knowledge_picture_descriptions WHERE picture_key = ?')->execute([$key($jpeg)]);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/cron/knowledge_picture_descriptions.php') . ' 2>&1', $out, $code);
    ok('the background job describes what is waiting', $code === 0 && str_contains((string)($row($key($jpeg))['description'] ?? ''), '200x100'), implode(' / ', $out));
    $jr = $conn->query("SELECT outcome FROM job_runs WHERE job_key = 'knowledge_picture_descriptions' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('...and records its run for Background jobs', $jr === 'ok', (string)$jr);
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (aiSettingsKeys($ns) as $k) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    foreach ($nsOrig as $k => $v) {
        if ($v !== null) $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
    }
    if ($mock) proc_terminate($mock);
    @unlink("$sessDir/sess_$sid");
    // Only the rows this test made: anything described before it ran stays.
    foreach ($conn->query('SELECT picture_key FROM knowledge_picture_descriptions')->fetchAll(PDO::FETCH_COLUMN) as $k) {
        if (!isset($before[$k])) $conn->prepare('DELETE FROM knowledge_picture_descriptions WHERE picture_key = ?')->execute([$k]);
    }
    foreach ($files as $f) if (is_file($f)) unlink($f);
    foreach ($articles as $id) {
        foreach (['DELETE FROM knowledge_images WHERE article_id = ?', "DELETE FROM knowledge_acl WHERE object_type = 'article' AND object_id = ?",
                  'DELETE FROM knowledge_article_tags WHERE article_id = ?', 'DELETE FROM knowledge_article_versions WHERE article_id = ?',
                  "DELETE FROM knowledge_audit WHERE object_type = 'article' AND object_id = ?", 'DELETE FROM knowledge_articles WHERE id = ?'] as $sql) {
            try { $conn->prepare($sql)->execute([$id]); } catch (Throwable $e) {}
        }
    }
    try { $conn->exec("DELETE FROM ai_activity_log WHERE model IN ('vision-describe', 'vision-fail')"); } catch (Throwable $e) {}
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ605D%'")->fetchColumn() === 0
        && count(array_diff_key(array_flip($conn->query('SELECT picture_key FROM knowledge_picture_descriptions')->fetchAll(PDO::FETCH_COLUMN)), $before)) === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
