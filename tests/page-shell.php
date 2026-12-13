<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The page shell (assets/css/page-shell.css), in headless Chrome: every page that uses it can be
 * scrolled to its very bottom.
 *
 * Finds every page with <body class="page-shell"> itself - moving a page onto the shell adds it
 * here with nothing else to do. For each, at a wide window (1600 x 900) and a narrow one
 * (900 x 600, where the header wraps taller - the case calc(100vh - 48px) got wrong, #323), and a
 * phone (390 x 740, where mobile.css has its own say):
 *   - 3000px of made-up content and a 20px marker are added to the end of .page-shell-main;
 *   - only boxes a person could scroll are scrolled to the bottom;
 *   - PASS when the marker is on screen and the main box ends inside the window;
 *   - CONTROL (above phone width): the same page with the shell's class taken off must NOT reach
 *     the marker - proving it is the shell that makes the page scroll, not luck.
 * Nothing is written to the database.
 *
 * Run:  FREEITSM_BASE_URL=<throwaway install URL> php tests/page-shell.php
 *
 * @wiki Page-Shell
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nThe page shell: every page on it scrolls to the bottom\n" . str_repeat('=', 70) . "\n";
$base = getenv('FREEITSM_BASE_URL');
if (!$base) { echo "  SKIP  set FREEITSM_BASE_URL to the throwaway install's URL\n"; exit(0); }
$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
foreach (['/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'] as $alt) if (!is_file($chrome) && is_file($alt)) $chrome = $alt;
if (!is_file($chrome)) { echo "  SKIP  no Chrome\n"; exit(0); }

// Every page on the shell, found from the code.
$root = dirname(__DIR__);
$pages = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = str_replace(chr(92), '/', substr($f->getPathname(), strlen($root) + 1));
    if ($f->getExtension() !== 'php' || preg_match('#^(tests|vendor|lang|api|includes)/#', $rel)) continue;
    if (preg_match('/<body[^>]*class="[^"]*\bpage-shell\b/', (string)file_get_contents($f->getPathname()))) $pages[] = $rel;
}
sort($pages);
ok('pages on the shell were found (positive control)', count($pages) > 0, 'none');

$conn = connectToDatabase();
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sessDir = rtrim((string)ini_get('session.save_path'), '/' . chr(92)) ?: sys_get_temp_dir();
$sid = 'zzpsh' . bin2hex(random_bytes(6));
$frame = $root . '/zz_psh_' . bin2hex(random_bytes(3)) . '.php';

// In the page: add tall content + a marker, scroll what a person could scroll, say where the marker is.
$probe = <<<'JS'
(async (f, shell) => {
  const w = f.contentWindow, d = f.contentDocument;
  if (!shell) d.body.classList.remove('page-shell');
  const main = d.querySelector('body > .page-shell-main');
  if (!main) return {err: 'no body > .page-shell-main'};
  const tall = d.createElement('div'); tall.style.cssText = 'height:3000px;min-height:3000px;flex:0 0 3000px';
  const mark = d.createElement('div'); mark.style.cssText = 'height:20px;min-height:20px;flex:0 0 20px';
  main.appendChild(tall); main.appendChild(mark);
  await new Promise(r => setTimeout(r, 50));
  let el = mark.parentElement;
  while (el && el !== d.body && el !== d.documentElement) {
    const oy = w.getComputedStyle(el).overflowY;
    if (oy === 'auto' || oy === 'scroll') el.scrollTop = el.scrollHeight;
    el = el.parentElement;
  }
  if (w.getComputedStyle(d.body).overflowY !== 'hidden' && w.getComputedStyle(d.documentElement).overflowY !== 'hidden') w.scrollTo(0, 1e6);
  await new Promise(r => setTimeout(r, 50));
  const m = mark.getBoundingClientRect(), b = main.getBoundingClientRect();
  return {reached: m.top >= 0 && m.bottom <= w.innerHeight + 1, markBottom: Math.round(m.bottom), mainBottom: Math.round(b.bottom), h: w.innerHeight};
})
JS;
$probe = str_replace("\n", ' ', $probe);

try {
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;csrf_token|s:64:"' . bin2hex(random_bytes(32)) . '";');
    foreach ($pages as $page) {
        foreach ([[1600, 900], [900, 600], [390, 740]] as [$fw, $fh]) {
            $runs = [];
            foreach ([true, false] as $shell) {
                file_put_contents($frame, "<?php setcookie('PHPSESSID', '$sid', 0, '/'); ?><!doctype html><html><body style=\"margin:0\"><pre id=\"out\">waiting</pre>"
                    . "<iframe id=\"f\" src=\"$page\" style=\"width:{$fw}px;height:{$fh}px;border:0\"></iframe><script>const f=document.getElementById('f');"
                    . "f.addEventListener('load',()=>{const s=f.contentDocument.createElement('style');s.textContent='*{transition:none!important;animation:none!important}';f.contentDocument.head.appendChild(s);"
                    . "setTimeout(async()=>{let o;try{o=await ($probe)(f," . ($shell ? 'true' : 'false') . ")}catch(e){o={err:String(e)}};document.getElementById('out').textContent=JSON.stringify(o);},2500);});</script></body></html>");
                $out = (string)shell_exec('"' . $chrome . '" --headless=new --disable-gpu --window-size=1700,1100 --user-data-dir="' . sys_get_temp_dir() . '/zz_psh_chrome_' . getmypid() . '" --virtual-time-budget=10000 --dump-dom "' . rtrim($base, '/') . '/' . basename($frame) . '" 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
                $runs[$shell ? 'on' : 'off'] = preg_match('#<pre id="out">(.*?)</pre>#s', $out, $m) ? (json_decode(html_entity_decode($m[1]), true) ?: ['err' => 'unreadable']) : ['err' => 'no output'];
            }
            $on = $runs['on']; $off = $runs['off'];
            ok("$page at {$fw}x{$fh}: the bottom can be reached", empty($on['err']) && !empty($on['reached']), json_encode($on));
            ok("$page at {$fw}x{$fh}: the scrolling box ends inside the window", empty($on['err']) && ($on['mainBottom'] ?? 1e9) <= ($on['h'] ?? 0) + 1, json_encode($on));
            // The control only above phone width: at 768px and below mobile.css (LAYER 2) and a page's
            // own phone rules may already make it scroll - that is not the shell's doing.
            if ($fw > 768) ok("$page at {$fw}x{$fh}: CONTROL - without the shell the bottom cannot be reached", empty($off['err']) && empty($off['reached']), json_encode($off));
        }
    }
} finally {
    @unlink($frame);
    @unlink("$sessDir/sess_$sid");
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
