<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A contract's description keeps its line breaks on the contract page (GH #611).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/contract-description-lines.php
 *
 * The SCREEN, in headless Chrome: a ZZ611 contract whose description has six lines and a
 * blank one is opened on contracts/view.php as an administrator (a forged session, removed
 * after), inside a one-off page that reads the rendered description - how many lines it
 * shows and its white-space. Before the fix it showed one run-on line. The contract and
 * the page are removed at the end.
 *
 * @wiki Issue-611-Contract-Description-Line-Breaks
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nContract description line breaks (GH #611)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install.\n");
}
$chrome = null;
foreach (['C:\Program Files\Google\Chrome\Application\chrome.exe', 'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe'] as $c) if (is_file($c)) { $chrome = $c; break; }
if ($chrome === null) { echo "  SKIP  Chrome not found\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');

$lines = ['Details from the old system:', '- Contract type: Lease', '- Notice period: 3 months', '', 'Contract lines (1):', '- Rent | Qty: 1', 'Migrated (ZZ-001).'];
$desc = implode("\n", $lines);
$id = 0; $sid = ''; $frame = ''; $page = '';
try {
    $cols = ['contract_number' => 'ZZ611-' . bin2hex(random_bytes(2)), 'title' => 'ZZ611 line breaks', 'description' => $desc];
    if (tenancyColumnExists($conn, 'contracts', 'tenant_id')) $cols['tenant_id'] = getDefaultTenantId($conn);
    $conn->prepare('INSERT INTO contracts (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
    $id = (int)$conn->lastInsertId();

    $admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
    $sid = 'zz611' . bin2hex(random_bytes(8));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');

    // The page sets the session cookie, then loads the contract in a same-origin frame and
    // reports what it drew: the description's visible lines and its white-space.
    $tag = bin2hex(random_bytes(3));
    $page = "zz611_$tag.php";
    $js = <<<'JS'
var tries = 0;
(function wait() {
    var f = document.getElementById('f');
    var d = f.contentDocument;
    var label = d && Array.prototype.find.call(d.querySelectorAll('.detail-group label'), function (l) { return /Description/i.test(l.textContent); });
    if (!label && ++tries < 60) { setTimeout(wait, 250); return; }
    var out = { found: !!label };
    if (label) {
        var v = label.parentElement.querySelector('.value');
        out.lines = v.innerText.split('\n').length;
        out.ws = f.contentWindow.getComputedStyle(v).whiteSpace;
    }
    document.getElementById('out').textContent = JSON.stringify(out);
})();
JS;
    file_put_contents(__DIR__ . '/../' . $page, "<?php setcookie('PHPSESSID', '$sid', 0, '/'); ?><!DOCTYPE html><html><body><pre id=\"out\">running</pre>"
        . "<iframe id=\"f\" style=\"width:1200px;height:900px\" src=\"contracts/view.php?id=$id\" onload=\"setTimeout(function(){var s=document.createElement('script');s.textContent=document.getElementById('js').textContent;document.body.appendChild(s);},300)\"></iframe>"
        . "<script type=\"text/plain\" id=\"js\">\n$js\n</script></body></html>");
    $tmp = sys_get_temp_dir() . '/zz611_' . $tag;
    @mkdir($tmp);
    $cmd = '"' . $chrome . '" --headless --disable-gpu --no-sandbox --no-first-run --user-data-dir="' . $tmp . '/profile" --dump-dom --virtual-time-budget=20000 "' . $url . '/' . $page . '" 2>&1';
    $dom = (string)shell_exec($cmd);
    @exec('rmdir /s /q "' . str_replace('/', '\\', $tmp) . '" 2>nul');
    $out = preg_match('#<pre id="out">(.*?)</pre>#s', $dom, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true) : null;

    ok('the contract page drew the description', !empty($out['found']), substr(strip_tags($dom), 0, 200));
    ok('every line of the description is on its own line (' . count($lines) . ')', ($out['lines'] ?? 0) === count($lines), json_encode($out));
    ok('the description keeps white-space (pre-wrap)', ($out['ws'] ?? '') === 'pre-wrap', json_encode($out));
    $src = (string)file_get_contents(__DIR__ . '/../contracts/view.php');
    ok('the text is still escaped (no HTML from a description)', strpos($src, '<div class="value multiline">${escapeHtml(c.description)}</div>') !== false);
} finally {
    if ($id) $conn->exec("DELETE FROM contracts WHERE id = $id");
    if ($sid) @unlink("$sessDir/sess_$sid");
    if ($page) @unlink(__DIR__ . '/../' . $page);
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM contracts WHERE contract_number LIKE 'ZZ611%' AND title = 'ZZ611 line breaks'")->fetchColumn() === 0 && !is_file(__DIR__ . '/../' . $page));
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
