<?php
/* Files only - reads assets/js/files-desktop.js. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #587: "Failed to set the 'innerHTML' property ... moved in a 'blur' event handler"
 * on New folder in Files (the folder was still created).
 *
 * New folder starts a refresh of every Explorer (changed()) and then opens the rename box;
 * the refresh drew over the box, removing it while it had focus, and its blur handler
 * saved and redrew the same list from inside that removal. The rules that stop it:
 *   1. render() draws nothing while a rename box is open (and reloads when it closes);
 *   2. onChanged() holds a refresh while a rename box is open;
 *   3. the box's blur finishes on the next tick, never inside the blur.
 * Checked in the browser on the test install too: the box now stays open and Enter renames.
 * Control: the copy before #587 fails all three.
 *
 * Run:  php tests/files-rename-redraw.php [file]   (default assets/js/files-desktop.js)
 */
$file = $argv[1] ?? __DIR__ . '/../assets/js/files-desktop.js';
$js = (string)@file_get_contents($file);

$pass = 0; $fail = 0;
function check(string $what, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what\n"; }
}
echo "\nFiles: no redraw under an open rename box (#587)\n" . str_repeat('=', 78) . "\n";

$fnBody = function (string $head) use ($js): string {
    $i = strpos($js, $head);
    return $i === false ? '' : substr($js, $i, 700);
};
$render = $fnBody('Explorer.prototype.render = function () {');
check('render() draws nothing while a rename box is open', $render !== '' && preg_match('/^[^}]*if \(this\.renaming\) \{ this\.refreshAfterRename = true; return; \}/s', $render) === 1);
$changed = $fnBody('Explorer.prototype.onChanged = function (ids) {');
check('onChanged() holds a refresh while a rename box is open', strpos($changed, 'if (this.renaming) { this.refreshAfterRename = true; return; }') !== false);
$rename = $fnBody('Explorer.prototype.rename = function (e) {') . (string)substr($js, (int)strpos($js, 'Explorer.prototype.rename = function (e) {'), 3200);
check('the rename box marks the Explorer as renaming, and clears it when it closes', strpos($rename, 'self.renaming = true;') !== false && strpos($rename, 'self.renaming = false;') !== false);
check('a refresh held while renaming is done when the box closes', strpos($rename, 'if (refresh) self.reload(); else self.render();') !== false);
check('the blur finishes on the next tick, not inside the blur', strpos($rename, "input.addEventListener('blur', function () { setTimeout(function () { finish(true); }, 0); });") !== false
      && strpos($rename, "input.addEventListener('blur', function () { finish(true); });") === false);

echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
