<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Knowledge article embeddings with any provider (GH #449, @Dr4inder) -
 * includes/knowledge/kb_embeddings.php and Knowledge -> Settings -> Embeddings.
 *
 * WHAT THIS PINS DOWN, against the stand-in model server tests/ai-compatible/mock.php
 * (fake-embed and fake-embed-b make vectors that mean nothing to each other, like two
 * real models; fake-broken answers HTTP 500):
 *   - an upgrade changes nothing: the existing key row reads as OpenAI text-embedding-3-small
 *   - "your own server" is saved through the real endpoint, and its models are listed
 *   - Generate (the real endpoint) embeds through it and records the model; nothing goes to OpenAI
 *   - Ask AI's retrieval finds the right article through those vectors
 *   - changing the model: old vectors stop counting, the article list offers them again,
 *     retrieval does not compare across models, the gap ticket cache is emptied
 *   - a broken setup is FATAL (the page stops the run) and says why; no setup at all
 *     disables Generate with the reason
 *   - a saved key is never lent to a different provider's server
 *   - before Database Verification adds embedding_model: nothing breaks, and the run that
 *     adds it stamps the existing vectors as the legacy model, once
 *
 * Writes to the database: the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/knowledge-embeddings.php     (from the prtest folder)
 *
 * @wiki Knowledge-Embeddings-Developer-Guide
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/encryption.php';
require_once 'includes/knowledge/kb_embeddings.php';
require_once 'includes/knowledge/kb_ai.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

echo "\nThe shared rules\n";
check('a compatible server needs only an address and a model', aiEmbeddingMissing(['provider' => 'openai_compatible', 'model' => 'm', 'compatible_base_url' => 'http://x/v1']) === null);
check('OpenAI with no key says "key"', aiEmbeddingMissing(['provider' => 'openai', 'model' => 'text-embedding-3-small', 'api_key' => '']) === 'key');
check('OpenRouter cannot embed', aiEmbeddingMissing(['provider' => 'openrouter', 'model' => 'x', 'api_key' => 'k']) === 'provider');
check('fatal: never reached, 401, 404, 429, 500', aiEmbeddingFatal(['error' => 'x', 'http' => 0]) && aiEmbeddingFatal(['error' => 'x', 'http' => 401])
    && aiEmbeddingFatal(['error' => 'x', 'http' => 404]) && aiEmbeddingFatal(['error' => 'x', 'http' => 429]) && aiEmbeddingFatal(['error' => 'x', 'http' => 500]));
check('not fatal: a 400 (the text\'s fault), or no error', !aiEmbeddingFatal(['error' => 'x', 'http' => 400]) && !aiEmbeddingFatal(['error' => null, 'http' => 200]));

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "\n  (skipped the rest: set FREEITSM_TEST_DATABASE to the database this may write to; this one is $db)\n\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)getenv('FREEITSM_SESS_DIR'), '/');
if ($base === '' || $sessDir === '') { echo "\n  (skipped the rest: set FREEITSM_TEST_URL and FREEITSM_SESS_DIR)\n\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0); }
if (!kbEmbedModelColumn($conn)) { check('Database Verification has added knowledge_articles.embedding_model', false); exit(1); }

$tag = 'zzke' . bin2hex(random_bytes(3));
$port = 18700 + random_int(0, 999);
$logFile = 'tests/ai-compatible/last-request.json';
@unlink($logFile);
$keys = array_values(aiSettingsKeys(KB_EMBED_NS));
$saved = [];
foreach ($keys as $k) { $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $st->execute([$k]); $saved[$k] = $st->fetchColumn(); }
$conn->exec("DROP TABLE IF EXISTS zz_kb_gap_backup");
$conn->exec("CREATE TABLE zz_kb_gap_backup AS SELECT * FROM knowledge_gap_tickets");
$articles = []; $sessions = []; $analysts = [];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'], [1 => ['file', sys_get_temp_dir() . "/kb-embed-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/kb-embed-$port.err", 'w']], $pipes, getcwd());
$embedCalls = fn() => count(array_filter(json_decode((string)@file_get_contents($logFile), true) ?: [], fn($r) => str_ends_with((string)$r['uri'], '/embeddings')));
$setRaw = function (string $k, ?string $v) use ($conn) {
    if ($v === null) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
/** One request to the test install, as a signed-in analyst; [status, decoded JSON or raw]. */
$req = function (string $method, string $path, ?array $json, array $sess) use ($base): array {
    $ch = curl_init("$base/$path");
    $h = ['Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST), 'Cookie: PHPSESSID=' . $sess[0], 'X-CSRF-Token: ' . $sess[1]];
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $j = json_decode($body, true);
    return [$status, is_array($j) ? $j : $body];
};

try {
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    check('the stand-in server started', (bool)@fsockopen('127.0.0.1', $port));

    // An administrator, signed in (forged session file).
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, '', 'ZZ Embed Admin', ?, 1, 1, 1, 1)")
         ->execute([$tag, "$tag@example.invalid"]);
    $analysts[] = $admin = (int)$conn->lastInsertId();
    $sid = $tag . bin2hex(random_bytes(8)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    $as = [$sid, $tok];

    echo "\nAn upgrade changes nothing\n";
    foreach ($keys as $k) $setRaw($k, null);
    $setRaw('knowledge_openai_api_key', encryptValue('sk-test-legacy-1234'));
    $cfg = kbEmbedConfig($conn);
    check('only the old key row: OpenAI text-embedding-3-small, with that key', $cfg['provider'] === 'openai' && $cfg['model'] === 'text-embedding-3-small' && $cfg['api_key'] === 'sk-test-legacy-1234');
    check('...which is the legacy identity, so existing vectors keep counting', kbEmbedModelId($cfg) === KB_EMBED_LEGACY_ID);

    echo "\nYour own server\n";
    [$s, $j] = $req('POST', 'api/knowledge/embedding_settings.php', ['action' => 'models', 'provider' => 'openai_compatible', 'compatible_base_url' => "http://127.0.0.1:$port/v1", 'api_key' => ''], $as);
    check('its models are listed', $s === 200 && ($j['models'] ?? null) === ['fake-embed', 'fake-embed-b'], json_encode($j));
    $log = json_decode((string)@file_get_contents($logFile), true) ?: [];
    check('TRAP: the saved OpenAI key is NOT sent to the new server', $log && end($log)['authorization'] === null, json_encode(end($log)));
    [$s, $j] = $req('POST', 'api/knowledge/embedding_settings.php', ['action' => 'save', 'provider' => 'openai_compatible', 'model' => 'fake-embed', 'compatible_base_url' => "http://127.0.0.1:$port/v1", 'api_key' => ''], $as);
    check('saved through the real endpoint', $s === 200 && !empty($j['usable']) && ($j['model_id'] ?? '') === 'compatible:fake-embed' && !empty($j['model_changed']), json_encode($j));
    check('...and the OpenAI key did not follow it (no key on the new provider)', kbEmbedConfig($conn)['api_key'] === '');
    [, $j] = $req('POST', 'api/knowledge/embedding_settings.php', ['action' => 'test'], $as);
    check('Test embeds a sentence with it', !empty($j['success']) && ($j['dimensions'] ?? 0) === 64 && ($j['model'] ?? '') === 'compatible:fake-embed', json_encode($j));

    // Three articles, published, shared with every company.
    foreach ([['ZZ Wireless connection problems', '<p>When the wireless network will not connect, forget the network and join it again with your password.</p>'],
              ['ZZ Printer jams', '<p>Open the printer tray, remove the jammed paper and close the tray.</p>'],
              ['ZZ Expenses claims', '<p>Submit expenses claims with receipts before the end of the month.</p>']] as [$t, $b]) {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, created_datetime, modified_datetime) VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute(["$t $tag", $b, $admin]);
        $articles[] = (int)$conn->lastInsertId();
    }
    [, $j] = $req('GET', 'api/knowledge/get_articles_for_embedding.php', null, $as);
    $listed = array_map('intval', array_column($j['articles'] ?? [], 'id'));
    check('the new articles are offered for embedding', !array_diff($articles, $listed), json_encode($listed));

    $before = $embedCalls();
    $ok = true; $dims = [];
    foreach ($articles as $id) {
        [, $j] = $req('POST', 'api/knowledge/generate_embedding.php', ['article_id' => $id], $as);
        $ok = $ok && !empty($j['success']) && ($j['model'] ?? '') === 'compatible:fake-embed';
        $dims[] = $j['dimensions'] ?? null;
    }
    check('Generate (the real endpoint) embeds each article with your server', $ok && $dims === [64, 64, 64], json_encode($dims));
    check('...every request went to your server - none to OpenAI', $embedCalls() - $before === count($articles), (string)($embedCalls() - $before));
    $st = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE id IN (" . implode(',', $articles) . ") AND embedding_model = 'compatible:fake-embed'");
    $st->execute();
    check('each vector records the model that made it', (int)$st->fetchColumn() === 3);
    [, $j] = $req('GET', 'api/knowledge/get_articles_for_embedding.php', null, $as);
    check('...and is no longer offered', !array_intersect($articles, array_map('intval', array_column($j['articles'] ?? [], 'id'))));

    $viewer = KnowledgeViewer::forAnalyst($conn, $admin);
    $r = kbRetrieveArticles($conn, 'the wireless network will not connect', 3, null, $viewer);
    check('Ask AI\'s retrieval finds the right article by its vectors', $r['method'] === 'vector' && (int)($r['articles'][0]['id'] ?? 0) === $articles[0], json_encode([$r['method'], array_column($r['articles'], 'title')]));

    echo "\nChanging the model\n";
    $hasGap = true;
    try { $conn->prepare("INSERT INTO knowledge_gap_tickets (ticket_id, embedding, embedded_datetime) VALUES (?, '[1,2,3]', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE embedding = '[1,2,3]'")->execute([2000000000]); }
    catch (Throwable $e) { $hasGap = false; }
    [, $j] = $req('POST', 'api/knowledge/embedding_settings.php', ['action' => 'save', 'provider' => 'openai_compatible', 'model' => 'fake-embed-b', 'compatible_base_url' => "http://127.0.0.1:$port/v1", 'api_key' => ''], $as);
    check('saving another model says it changed', !empty($j['model_changed']) && ($j['model_id'] ?? '') === 'compatible:fake-embed-b', json_encode($j));
    [, $j] = $req('GET', 'api/knowledge/get_embedding_stats.php', null, $as);
    check('the old vectors are counted as another model\'s, not as current', ($j['stats']['other_model'] ?? 0) >= 3 && ($j['model'] ?? '') === 'compatible:fake-embed-b', json_encode($j));
    [, $j] = $req('GET', 'api/knowledge/get_articles_for_embedding.php', null, $as);
    check('...so Generate offers them again', !array_diff($articles, array_map('intval', array_column($j['articles'] ?? [], 'id'))));
    $r = kbRetrieveArticles($conn, 'the wireless network will not connect', 3, null, $viewer);
    check('retrieval never compares the new model\'s question with the old vectors (falls back to all)', $r['method'] === 'all', $r['method']);
    if ($hasGap) {
        $g = $conn->query("SELECT embedding FROM knowledge_gap_tickets WHERE ticket_id = 2000000000")->fetchColumn();
        check('the gap analysis\'s ticket cache was emptied with it', $g === null, var_export($g, true));
    }
    foreach ($articles as $id) $req('POST', 'api/knowledge/generate_embedding.php', ['article_id' => $id], $as);
    $r = kbRetrieveArticles($conn, 'printer tray paper jammed', 3, null, $viewer);
    check('re-embedded with the new model, retrieval works again', $r['method'] === 'vector' && (int)($r['articles'][0]['id'] ?? 0) === $articles[1], json_encode([$r['method'], array_column($r['articles'], 'title')]));

    echo "\nWhen it cannot work\n";
    aiSettingsSave($conn, KB_EMBED_NS, ['provider' => 'openai_compatible', 'model' => 'fake-broken', 'api_key' => '', 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    [, $j] = $req('POST', 'api/knowledge/generate_embedding.php', ['article_id' => $articles[0]], $as);
    check('a server error is FATAL, with its reason (the page stops the run)', empty($j['success']) && !empty($j['fatal']) && str_contains((string)($j['error'] ?? ''), 'the mock was told to fail'), json_encode($j));
    aiSettingsSave($conn, KB_EMBED_NS, ['provider' => 'openai_compatible', 'model' => 'fake-embed', 'api_key' => '', 'compatible_base_url' => 'http://127.0.0.1:1/v1']);
    [, $j] = $req('POST', 'api/knowledge/generate_embedding.php', ['article_id' => $articles[0]], $as);
    check('nothing listening is FATAL, with the connection error', empty($j['success']) && !empty($j['fatal']) && str_contains((string)($j['error'] ?? ''), 'Connection error'), json_encode($j));
    aiSettingsSave($conn, KB_EMBED_NS, ['provider' => 'openai', 'model' => 'text-embedding-3-small', 'api_key' => '', 'clear_api_key' => true]);
    [, $j] = $req('GET', 'api/knowledge/get_embedding_stats.php', null, $as);
    check('no key: Generate is disabled, and the reason says where to set it', isset($j['usable']) && $j['usable'] === false && str_contains((string)($j['reason'] ?? ''), 'Embeddings'), json_encode($j));
    [, $j] = $req('POST', 'api/knowledge/generate_embedding.php', ['article_id' => $articles[0]], $as);
    check('...and a request anyway is refused as FATAL, sending nothing', empty($j['success']) && !empty($j['fatal']), json_encode($j));

    echo "\nBefore and during Database Verification\n";
    // Legacy setup, legacy vectors on our articles, then the column taken away.
    $setRaw('knowledge_openai_provider', 'openai'); $setRaw('knowledge_openai_model', 'text-embedding-3-small');
    $setRaw('knowledge_openai_api_key', encryptValue('sk-test-legacy-1234'));
    $conn->exec("UPDATE knowledge_articles SET embedding = '[0.1,0.2]', embedding_model = NULL WHERE id IN (" . implode(',', $articles) . ")");
    $conn->exec("ALTER TABLE knowledge_articles DROP COLUMN embedding_model");
    [$s, $j] = $req('GET', 'api/knowledge/get_embedding_stats.php', null, $as);
    check('without the column the stats still answer, counting the legacy vectors', $s === 200 && !empty($j['success']) && ($j['stats']['with_embeddings'] ?? 0) >= 3, json_encode($j));
    [$s, $j] = $req('GET', 'api/knowledge/get_articles_for_embedding.php', null, $as);
    check('...and so does the article list', $s === 200 && !empty($j['success']));
    $k = CSRF_SESSION_KEY;
    [$s, $j] = $req('POST', 'api/system/db_verify.php', [], $as);
    $stamped = is_array($j) ? array_values(array_filter($j['results'] ?? [], fn($r) => $r['table'] === 'knowledge_articles' && $r['status'] === 'migrated')) : [];
    check('Database Verification adds the column back', kbEmbedModelColumn(connectToDatabase()) || (bool)$conn->query("SHOW COLUMNS FROM knowledge_articles LIKE 'embedding_model'")->fetch());
    $st = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE id IN (" . implode(',', $articles) . ") AND embedding_model = ?");
    $st->execute([KB_EMBED_LEGACY_ID]);
    check('...and stamps the vectors already there as the legacy model', (int)$st->fetchColumn() === 3 && $stamped, json_encode($stamped));
    [, $j] = $req('POST', 'api/system/db_verify.php', [], $as);
    $again = is_array($j) ? array_filter($j['results'] ?? [], fn($r) => $r['table'] === 'knowledge_articles' && $r['status'] === 'migrated') : ['?'];
    check('...only once: the next run stamps nothing', !$again);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    if (!$conn->query("SHOW COLUMNS FROM knowledge_articles LIKE 'embedding_model'")->fetch()) {
        $conn->exec("ALTER TABLE knowledge_articles ADD COLUMN embedding_model VARCHAR(191) NULL AFTER embedding_updated");
    }
    foreach ($articles as $id) {
        try { $conn->prepare("DELETE FROM knowledge_article_versions WHERE article_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare("DELETE FROM knowledge_articles WHERE id = ?")->execute([$id]);
    }
    $conn->exec("DELETE FROM knowledge_gap_tickets");
    $conn->exec("INSERT INTO knowledge_gap_tickets SELECT * FROM zz_kb_gap_backup");
    $conn->exec("DROP TABLE zz_kb_gap_backup");
    foreach ($analysts as $id) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    foreach ($sessions as $f) @unlink($f);
    foreach ($saved as $k => $val) {
        if ($val === false) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $val]);
    }
    foreach (['out', 'err'] as $x) @unlink(sys_get_temp_dir() . "/kb-embed-$port." . $x);
    @unlink($logFile);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
