<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Contract terms and RFP Builder sections are rich text one analyst writes and others open:
 * script in them must never reach a reader.
 *
 *   1. Saved through the REAL endpoints (api/contracts/save_contract_terms.php,
 *      api/rfp-builder/update_section.php), the stored text has no handlers, no script and
 *      no javascript: links - and keeps its headings, lists, tables, links and emphasis.
 *   2. Every place that shows them cleans them again on the way to the page (an older row,
 *      or one written another way, is still safe): the contract's term panels and the RFP's
 *      framing cards, sections and version history go through safeHtmlFragment().
 *
 * The control: before the fix the endpoints stored the markup as sent, and the term panel
 * and version history put it on the page raw.
 *
 * Run against the test install only:
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/contract-rfp-rich-text.php      (from the prtest folder)
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($base === '' || $sessDir === '') { echo "SKIPPED: set FREEITSM_TEST_URL and FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

$bad  = '<p>Term</p><img src=x onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)">x</a><div onmouseover="alert(4)">hover</div>';
$good = '<h2>Payment</h2><p>Net <strong>30</strong> days, <em>in arrears</em>.</p><ul><li>one</li></ul><table><tbody><tr><td>cell</td></tr></tbody></table><p><a href="https://example.com/terms">terms</a></p><blockquote>quote</blockquote>';
$safe = fn(string $h) => stripos($h, 'onerror') === false && stripos($h, 'onmouseover') === false && stripos($h, '<script') === false && stripos($h, 'javascript:') === false;
$kept = function (string $h): array {
    $lost = [];
    foreach (['<h2>', '<strong>', '<em>', '<ul>', '<table', '<td>', 'href="https://example.com/terms"', '<blockquote>'] as $t) if (strpos($h, $t) === false) $lost[] = $t;
    return $lost;
};
$tag = 'zzrt' . bin2hex(random_bytes(3));
$made = ['admin' => 0, 'contract' => 0, 'tab' => 0, 'rfp' => 0, 'section' => 0, 'cat' => 0];
$sid = $tag;
try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', 'ZZ rich text', ?, 1, 1, 1, 1)")->execute([$tag, "$tag@example.invalid"]);
    $made['admin'] = (int)$conn->lastInsertId();
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $made['admin'] . ';' . CSRF_SESSION_KEY . '|s:1:"x";');
    $post = function (string $path, array $body) use ($base, $sid): array {
        $ch = curl_init("$base/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ["Cookie: PHPSESSID=$sid", 'Content-Type: application/json', 'X-CSRF-Token: x', 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)]]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };

    echo "\n1a. A contract term, through the real endpoint\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO contracts (contract_number, title) VALUES (?, ?)")->execute(["$tag-1", "$tag contract"]);
    $made['contract'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO contract_term_tabs (name, is_active) VALUES (?, 1)")->execute(["$tag tab"]);
    $made['tab'] = (int)$conn->lastInsertId();
    $r = $post('api/contracts/save_contract_terms.php', ['contract_id' => $made['contract'], 'terms' => [['term_tab_id' => $made['tab'], 'content' => $bad . $good]]]);
    $stored = (string)$conn->query("SELECT content FROM contract_term_values WHERE contract_id = {$made['contract']} AND term_tab_id = {$made['tab']}")->fetchColumn();
    check('saved', !empty($r['success']), json_encode($r));
    check('the stored term has no handler, script or javascript: link (without the rule: stored as sent)', $safe($stored), $stored);
    check('...and keeps its formatting', !$kept($stored), implode(' ', $kept($stored)));

    echo "\n1b. An RFP section, through the real endpoint\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO rfps (name) VALUES (?)")->execute(["$tag rfp"]);
    $made['rfp'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO rfp_categories (rfp_id, name) VALUES (?, ?)")->execute([$made['rfp'], "$tag cat"]);
    $cat = $made['cat'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO rfp_output_sections (rfp_id, category_id, section_title, section_content) VALUES (?, ?, 'ZZ section', '<p>first</p>')")->execute([$made['rfp'], $cat]);
    $made['section'] = (int)$conn->lastInsertId();
    $r = $post('api/rfp-builder/update_section.php', ['id' => $made['section'], 'section_content' => $bad . $good]);
    $stored = (string)$conn->query("SELECT section_content FROM rfp_output_sections WHERE id = {$made['section']}")->fetchColumn();
    check('saved', !empty($r['success']), json_encode($r));
    check('the stored section has no handler, script or javascript: link (without the rule: stored as sent)', $safe($stored), $stored);
    check('...and keeps its formatting', !$kept($stored), implode(' ', $kept($stored)));
    check('the framing endpoint cleans the same way', str_contains((string)file_get_contents('api/rfp-builder/update_framing.php'), 'sanitiseUserHtml('));

    echo "\n2. Every page that shows them cleans them again\n" . str_repeat('=', 60) . "\n";
    $view = (string)file_get_contents('contracts/view.php');
    check('the contract page loads the cleaner', (bool)preg_match('#assets/js/safe-html\.js#', $view));
    check('...and its term panels go through it (without the rule: ${valueMap[tab.id]} raw)', str_contains($view, 'safeHtmlFragment(valueMap[tab.id])') && !preg_match('/\$\{valueMap\[tab\.id\]\s*(\|\||\})/', $view));
    $doc = (string)file_get_contents('contracts/rfp-builder/document.php');
    check('the RFP framing cards and sections go through it', str_contains($doc, 'safeHtmlFragment(f.section_content)') && str_contains($doc, "safeHtmlFragment(c.section_content || '')"));
    check('...and so does the version history, both rows (without the rule: raw)', str_contains($doc, 'safeHtmlFragment(cur.section_content)') && str_contains($doc, 'safeHtmlFragment(h.section_content)')
        && !preg_match('/\$\{\s*\w+\.section_content\s*(\|\||\})/', $doc));   // a raw ${x.section_content} or ${x.section_content || ...} anywhere
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($made['section']) { $conn->exec("DELETE FROM rfp_section_history WHERE section_id = {$made['section']}"); $conn->exec("DELETE FROM rfp_output_sections WHERE id = {$made['section']}"); }
    if ($made['cat']) $conn->exec("DELETE FROM rfp_categories WHERE id = {$made['cat']}");
    if ($made['rfp']) $conn->exec("DELETE FROM rfps WHERE id = {$made['rfp']}");
    if ($made['contract']) { $conn->exec("DELETE FROM contract_term_values WHERE contract_id = {$made['contract']}"); $conn->exec("DELETE FROM contracts WHERE id = {$made['contract']}"); }
    if ($made['tab']) $conn->exec("DELETE FROM contract_term_tabs WHERE id = {$made['tab']}");
    if ($made['admin']) { $conn->exec("DELETE FROM analyst_sessions WHERE analyst_id = {$made['admin']}"); $conn->exec("DELETE FROM analysts WHERE id = {$made['admin']}"); }
    @unlink("$sessDir/sess_$sid");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
