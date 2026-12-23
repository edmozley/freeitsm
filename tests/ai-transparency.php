<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * AI transparency, stage 2 (Enterprise readiness roadmap item 5).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/ai-transparency.php
 *
 *   - Web chat: a widget that answers with AI tells the visitor so by default (config.php
 *     ai_label), and says nothing when switched off or when the widget has no AI.
 *   - The SCREEN, in headless Chrome: the real widget.js picks up a real chat (started
 *     through start.php, with an AI answer and a person's reply added) - the opening line
 *     and an "AI" tag on the AI's answer only, never on the person's; neither when off.
 *   - The portal's "How AI is used" page: off by default (the page sends you away, the
 *     nav has no tab), on shows the AI facts and NEVER the Trust Center's security facts.
 *   - The Trust Center says whether the AI widgets are labelled, and whether the page is on.
 * ZZAIT widgets, chats and the setting are put back at the end.
 *
 * @wiki AI-Transparency
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/webchat/webchat.php';
require_once __DIR__ . '/../includes/portal_ai_page.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nAI transparency (roadmap item 5, stage 2)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install.\n");
}
if (!tenancyColumnExists($conn, 'webchat_widgets', 'ai_label')) { echo "  SKIP  run Database Verification first\n"; exit(0); }
$chrome = null;
foreach (['C:\Program Files\Google\Chrome\Application\chrome.exe', 'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe'] as $c) if (is_file($c)) { $chrome = $c; break; }

$tag = 'ZZAIT-' . bin2hex(random_bytes(3));
$get = function (string $path) use ($url): array {
    $ch = curl_init("$url/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$post = function (string $path, array $body) use ($url): array {
    $ch = curl_init("$url/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$setting = function (string $k) use ($conn) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); return $v === false ? null : $v;
};
$put = function (string $k, ?string $v) use ($conn): void {
    if ($v === null) { $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]); return; }
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};

/** Loads the real widget for $key with the chat $token already in this browser, opens it, and reports what the visitor sees. */
$screen = function (string $key, string $token) use ($chrome, $url): array {
    $page = 'zzait_' . bin2hex(random_bytes(3)) . '.html';
    $tmp = sys_get_temp_dir() . '/zzait_' . bin2hex(random_bytes(3));
    @mkdir($tmp);
    $k = json_encode($key); $t = json_encode($token);
    $js = <<<JS
// Scratch page for tests/ai-transparency.php (prtest only, deleted after).
sessionStorage.setItem('freeitsm_wc_' + $k, $t);
var s = document.createElement('script'); s.src = 'api/webchat/widget.js?' + Date.now(); s.setAttribute('data-freeitsm-widget', $k);
document.body.appendChild(s);
var tries = 0;
(function wait() {
    var host = Array.prototype.find.call(document.body.children, function (n) { return n.shadowRoot; });
    var root = host && host.shadowRoot;
    if (root && root.querySelector('.launcher') && !root.querySelector('.panel.open')) root.querySelector('.launcher').click();
    var msgs = root ? root.querySelectorAll('.msg.agent') : [];
    if (msgs.length >= 2 || ++tries > 60) {
        var out = { notices: [], bubbles: [] };
        if (root) {
            root.querySelectorAll('.notice').forEach(function (n) { out.notices.push(n.textContent); });
            root.querySelectorAll('.msg.agent .bubble').forEach(function (b) { out.bubbles.push({ text: b.textContent, tag: !!b.querySelector('.ai-tag'), rich: b.classList.contains('rich') }); });
        }
        document.getElementById('out').textContent = JSON.stringify(out);
        return;
    }
    setTimeout(wait, 250);
})();
JS;
    file_put_contents(__DIR__ . '/../' . $page, "<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body><pre id=\"out\">running</pre><script>\n$js\n</script></body></html>");
    try {
        $cmd = '"' . $chrome . '" --headless --disable-gpu --no-sandbox --no-first-run --user-data-dir="' . $tmp . '/profile" --dump-dom --virtual-time-budget=20000 "' . $url . '/' . $page . '" 2>&1';
        $dom = (string)shell_exec($cmd);
    } finally {
        @unlink(__DIR__ . '/../' . $page);
        @exec('rmdir /s /q "' . str_replace('/', '\\', $tmp) . '" 2>nul');
    }
    $out = preg_match('#<pre id="out">(.*?)</pre>#s', $dom, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    return json_decode($out, true) ?: ['error' => substr(strip_tags($dom), 0, 200)];
};

$made = []; $tokens = []; $paused = [];
$origPage = $setting('self_service_ai_page');
try {
    // A chat makes a ticket: pause the ticket.created workflows so none acts on it.
    $paused = $conn->query("SELECT id FROM workflows WHERE is_active = 1 AND trigger_event = 'ticket.created'")->fetchAll(PDO::FETCH_COLUMN);
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 0 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    $tenant = getDefaultTenantId($conn);
    $widget = function (string $name, int $ai, ?int $label) use ($conn, $tenant, &$made): array {
        $conn->prepare("INSERT INTO messaging_channels (name, channel_type, provider, tenant_id, is_active) VALUES (?, 'webchat', 'freeitsm', ?, 1)")->execute([$name, $tenant]);
        $ch = (int)$conn->lastInsertId();
        $key = webchatGenerateKey();
        $conn->prepare('INSERT INTO webchat_widgets (channel_id, widget_key, require_email, ai_enabled, ai_mode, ai_offer_agent, ai_offer_email) VALUES (?, ?, 0, ?, \'assist\', 1, 1)')->execute([$ch, $key, $ai]);
        $id = (int)$conn->lastInsertId();
        if ($label !== null) $conn->prepare('UPDATE webchat_widgets SET ai_label = ? WHERE id = ?')->execute([$label, $id]);
        $made[] = [$ch, $id];
        return [$key, $id];
    };

    echo "\nWeb chat: the config\n";
    [$kOn, $idOn]   = $widget("$tag labelled", 1, null);   // the column default
    [$kOff, $idOff] = $widget("$tag unlabelled", 1, 0);
    [$kNoAi]        = $widget("$tag no AI", 0, null);
    ok('a new AI widget tells visitors by default (the column default is on)', (int)$conn->query("SELECT ai_label FROM webchat_widgets WHERE id = $idOn")->fetchColumn() === 1);
    $c = $get('api/webchat/config.php?key=' . urlencode($kOn));
    ok('config.php: ai_label true for an AI widget', ($c['config']['ai_label'] ?? null) === true, json_encode($c));
    $c = $get('api/webchat/config.php?key=' . urlencode($kOff));
    ok('config.php: ai_label false once switched off', array_key_exists('ai_label', $c['config'] ?? []) && $c['config']['ai_label'] === false, json_encode($c));
    $c = $get('api/webchat/config.php?key=' . urlencode($kNoAi));
    ok('config.php: ai_label false for a widget with no AI (nothing to label)', array_key_exists('ai_label', $c['config'] ?? []) && $c['config']['ai_label'] === false, json_encode($c));

    echo "\nWeb chat: what the visitor sees\n";
    if ($chrome === null) {
        echo "  SKIP  Chrome not found\n";
    } else {
        foreach ([[$kOn, true], [$kOff, false]] as [$key, $labelled]) {
            $s = $post('api/webchat/start.php', ['key' => $key, 'name' => "$tag visitor"]);
            $token = $tokens[] = (string)($s['token'] ?? '');
            $cv = $conn->prepare('SELECT id FROM webchat_conversations WHERE token = ?'); $cv->execute([$token]);
            $convId = (int)$cv->fetchColumn();
            webchatAddMessage($conn, $convId, 'ai', 'Try restarting the router.');
            webchatAddMessage($conn, $convId, 'agent', 'Hello, I am a person.');
            $r = $screen($key, $token);
            $notice = implode(' | ', $r['notices'] ?? []);
            $ai = array_values(array_filter($r['bubbles'] ?? [], fn($b) => strpos($b['text'], 'restarting the router') !== false));
            $person = array_values(array_filter($r['bubbles'] ?? [], fn($b) => strpos($b['text'], 'I am a person') !== false));
            $w = $labelled ? 'on' : 'off';
            ok("[$w] the widget drew the AI answer and the person's reply", count($ai) === 1 && count($person) === 1, json_encode($r));
            if ($labelled) {
                ok('[on] the chat opens saying answers come from an AI assistant (and a person can be asked for)', strpos($notice, 'Answers here come from an AI assistant. You can ask for a person at any time.') !== false, $notice);
                ok('[on] the AI answer carries the AI tag', !empty($ai[0]['tag']), json_encode($ai));
            } else {
                ok('[off] no opening line about AI', strpos($notice, 'AI assistant') === false, $notice);
                ok('[off] no AI tag', empty($ai[0]['tag']), json_encode($ai));
            }
            ok("[$w] a person's reply never carries the AI tag", isset($person[0]) && empty($person[0]['tag']), json_encode($person));
        }
    }

    echo "\nThe portal's How AI is used page\n";
    $put('self_service_ai_page', null);
    selfServicePortalSettings($conn, true);
    ok('off by default', portalAiPageAllowed($conn) === false);
    $put('self_service_ai_page', '1');
    selfServicePortalSettings($conn, true);
    ok('on once switched on', portalAiPageAllowed($conn) === true);
    $f = portalAiPageFacts($conn);
    $all = json_encode($f, JSON_UNESCAPED_UNICODE);
    ok('the facts list only the AI features that are switched on', array_reduce($f['features'], fn($c, $x) => $c && !empty($x['on']), true));
    ok('the facts say whether confidential requests are kept from AI', strpos($all, 'confidential') !== false, $all);
    $secWords = ['two-step', 'encrypt', 'ways into', 'administrator', 'HTTPS'];
    ok('the security half of the Trust Center is never on the portal page', !array_filter($secWords, fn($w) => stripos($all, $w) !== false), $all);
    $src = (string)file_get_contents(__DIR__ . '/../self-service/ai.php');
    ok('the page asks portalAiPageAllowed() before anything is drawn', strpos($src, 'portalAiPageAllowed') !== false && strpos($src, 'portalAiPageAllowed') < strpos($src, "includes/header.php"));
    // The page itself, over the web as a portal person (a forged session, removed after) -
    // the first build read the facts before the header loaded t(), and only the screen showed it.
    $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
    $who = (int)$conn->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    $sid = 'zzait' . bin2hex(random_bytes(8));
    file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $who . ';');
    try {
        $ch = curl_init("$url/self-service/ai.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => "PHPSESSID=$sid"]);
        $html = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    } finally {
        @unlink("$sessDir/sess_$sid");
    }
    ok('the page opens for a portal person and shows the facts', $code === 200 && strpos($html, '<ul class="aip-lines">') !== false, "HTTP $code - no facts list");   // the words of "could not read" also ride in the page's translations, so look for the list
    ok('...and shows no security fact', stripos($html, 'two-step') === false && stripos($html, 'ways into') === false);
    $hdr = (string)file_get_contents(__DIR__ . '/../self-service/includes/header.php');
    ok('the nav tab is behind the same check', strpos($hdr, "'cap' => 'ai_page'") !== false && strpos($hdr, 'portalAiPageAllowed') !== false);

    echo "\nThe Trust Center\n";
    require_once __DIR__ . '/../includes/trust_center.php';
    $tc = json_encode(trustCenterAiFacts($conn)['rows'], JSON_UNESCAPED_UNICODE);
    ok('it counts the AI widgets that do not tell visitors (a warning)', preg_match('/(\d+) of (\d+) web chat widgets that answer with AI do not tell/', $tc) === 1 && strpos($tc, '"warn"') !== false, $tc);
    ok('it says the portal page is on', strpos($tc, 'has a \"How AI is used\" page') !== false, $tc);
    $put('self_service_ai_page', null);
    selfServicePortalSettings($conn, true);
    $tc = json_encode(trustCenterAiFacts($conn)['rows'], JSON_UNESCAPED_UNICODE);
    ok('...and when it is off', strpos($tc, 'has no \"How AI is used\" page') !== false, $tc);
} finally {
    $put('self_service_ai_page', $origPage);
    foreach ($tokens as $tok) {
        if ($tok === '') continue;
        $s = $conn->prepare('SELECT id, ticket_id FROM webchat_conversations WHERE token = ?'); $s->execute([$tok]);
        $c = $s->fetch(PDO::FETCH_ASSOC);
        if (!$c) continue;
        if (!empty($c['ticket_id'])) {
            $t = (int)$c['ticket_id'];
            foreach (["DELETE FROM email_attachments WHERE email_id IN (SELECT id FROM emails WHERE ticket_id = $t)", "DELETE FROM emails WHERE ticket_id = $t",
                      "DELETE FROM ticket_notes WHERE ticket_id = $t", "DELETE FROM ticket_audit WHERE ticket_id = $t", "DELETE FROM tickets WHERE id = $t"] as $sql) {
                try { $conn->exec($sql); } catch (Throwable $e) {}
            }
        }
        $conn->exec('DELETE FROM webchat_messages WHERE conversation_id = ' . (int)$c['id']);
        $conn->exec('DELETE FROM webchat_conversations WHERE id = ' . (int)$c['id']);
    }
    foreach ($made as [$ch, $id]) {
        $conn->exec("DELETE FROM webchat_widgets WHERE id = $id");
        $conn->exec("DELETE FROM messaging_channels WHERE id = $ch");
    }
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 1 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM messaging_channels WHERE name LIKE 'ZZAIT%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
