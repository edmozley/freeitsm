<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Every analyst page's HTML opens and closes the same number of <div>s (GH #453, #454).
 *
 * WHY
 *   5.12.0 shipped one stray </div> after the Signed-in devices dialog in the shared
 *   header (includes/waffle-menu.php). Browsers close the page's own layout box
 *   early on it, so whatever came after the header was laid out wrongly: Tickets ->
 *   Settings drew nothing at all, and System -> Analysts started half a screen
 *   down. The header is on every analyst page, so one tag broke them all - and no
 *   test looked at markup, only at endpoints.
 *
 * WHAT THIS PINS DOWN
 *   - every module's main page, every <module>/settings/ page, every System card
 *     and every debug tool, fetched as an administrator, has as many </div> as <div>
 *   - and never closes one it has not opened (depth below 0 = a stray </div>)
 *   Scripts, styles, comments and textareas are left out: their contents are text.
 *   The control: the same count on a page with one </div> added must fail.
 *
 * Writes nothing but a session file, which it removes. It still signs in as an
 * administrator, so run it against the test install only:
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/page-div-balance.php [filter]   (from the prtest folder)
 *
 * @wiki Code-Traps
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to this install's database (this one is $db).\n";
    exit(0);
}
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n";
    exit(0);
}
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '' || !is_dir($sessDir)) {
    echo "SKIPPED: set FREEITSM_SESS_DIR to the folder PHP keeps sessions in.\n";
    exit(0);
}
$only = $argv[1] ?? '';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "\n         $detail" : '') . "\n"; } }

/** Opening and closing <div> counts of served HTML; 'min' < 0 means a stray </div>. */
function divBalance(string $html): array {
    $s = preg_replace('~<!--.*?-->~s', '', $html);
    $s = preg_replace('~<(script|style|textarea)\b[^>]*>.*?</\1>~is', '', $s);
    preg_match_all('~<(/?)div\b~i', $s, $m, PREG_OFFSET_CAPTURE);
    $depth = 0; $min = 0; $ctx = '';
    foreach ($m[1] as $i => $slash) {
        $depth += $slash[0] === '/' ? -1 : 1;
        if ($depth < $min) {
            $min = $depth;
            if ($ctx === '') $ctx = trim(preg_replace('~\s+~', ' ', substr($s, max(0, $m[0][$i][1] - 160), 190)));
        }
    }
    return ['net' => $depth, 'min' => $min, 'ctx' => $ctx];
}

echo "\nPage <div> balance (GH #453, #454)\n" . str_repeat('=', 78) . "\n";

// The control: the counter must catch exactly the 5.12.0 mistake.
$ctl = divBalance('<div class="a"><div class="b"></div></div></div><div>x</div>');
check('control: one stray </div> is caught', $ctl['min'] === -1 && $ctl['net'] === -1);
$ctl = divBalance('<div><script>const s = "</div>";</script><!-- </div> --><textarea></div></textarea></div>');
check('control: </div> inside script, comment or textarea is not counted', $ctl['min'] === 0 && $ctl['net'] === 0);

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin) { echo "SKIPPED: no active administrator to sign in as.\n"; exit(0); }
$sid = 'zzdb' . bin2hex(random_bytes(10));
$sessFile = "$sessDir/sess_$sid";
file_put_contents($sessFile, 'analyst_id|i:' . $admin . ';is_admin|i:1;');

$pages = array_merge(glob('*/index.php'), glob('*/settings/index.php'), glob('system/*/index.php'), glob('system/debug-tools/*/index.php'));
$pages = array_values(array_unique(array_filter($pages, fn($p) => strpos($p, 'system/includes/') !== 0 && strpos($p, 'tests/') !== 0)));
sort($pages);

try {
    $checked = 0;
    foreach ($pages as $page) {
        if ($only !== '' && strpos($page, $only) === false) continue;
        $ch = curl_init($base . '/' . $page);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $sid, 'User-Agent: FreeITSM-test/1.0 (page-div-balance)']]);
        $html = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status !== 200 || stripos($html, '<html') === false) continue;   // a redirect (the portal, a moved page) is not a page
        $checked++;
        $r = divBalance($html);
        check(sprintf('%-52s', $page), $r['net'] === 0 && $r['min'] === 0,
            sprintf('net %+d, lowest depth %d%s', $r['net'], $r['min'], $r['ctx'] !== '' ? " - first stray </div> after: ...{$r['ctx']}" : ''));
    }
    check("pages fetched ($checked)", $checked > ($only === '' ? 50 : 0));
} finally {
    @unlink($sessFile);
}

echo str_repeat('-', 78) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
