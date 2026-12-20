<?php
/* Files only - builds small workbooks in a temporary folder and deletes them. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #557: which sheet of a workbook an import reads - spreadsheetChooseSheet().
 *
 * It used to be the first sheet, always - so a workbook whose first tab was an old copy,
 * or a hidden sheet, imported rows the person had never seen. Now: the tab showing when
 * the file was saved (activeTab), never a hidden one, else the first visible sheet. Each
 * case is a real .xlsx read through spreadsheetRead(), plus what the import screens are
 * told (spreadsheetSheetSummary) and the wiring in both import endpoints and the import log.
 *
 * Control: on the code before #557 the "active tab" and "hidden first sheet" cases read
 * the first sheet, so they fail.
 *
 * Run:  php tests/spreadsheet-sheet-choice.php
 */
chdir(__DIR__ . '/..');
require_once 'includes/spreadsheet.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

/** A workbook: [[name, state|'' , first cell text], ...], with activeTab when given. */
function book(array $sheets, ?int $active): string {
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $wb = '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $ns . '>'
        . ($active !== null ? '<bookViews><workbookView activeTab="' . $active . '"/></bookViews>' : '') . '<sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $files = [];
    foreach ($sheets as $i => [$name, $state, $text]) {
        $n = $i + 1;
        $wb .= '<sheet name="' . htmlspecialchars($name) . '" sheetId="' . $n . '"' . ($state ? ' state="' . $state . '"' : '') . ' r:id="rId' . $n . '"/>';
        $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $files["xl/worksheets/sheet$n.xml"] = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><t>Code</t></is></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>' . htmlspecialchars($text) . '</t></is></c></row></sheetData></worksheet>';
    }
    $wb .= '</sheets></workbook>';
    $rels .= '</Relationships>';
    $dir = sys_get_temp_dir() . '/zz557_' . bin2hex(random_bytes(4)) . '.xlsx';
    file_put_contents($dir, spreadsheetZipStore(['xl/workbook.xml' => $wb, 'xl/_rels/workbook.xml.rels' => $rels] + $files));
    return $dir;
}
/** What was read from a workbook: [the data cell, the summary]. */
function readBook(string $path): array {
    $info = null;
    $rows = spreadsheetRead($path, 'zz.xlsx', $info);
    @unlink($path);
    return [$rows[1][0] ?? null, spreadsheetSheetSummary($info)];
}

echo "\nWhich sheet an import reads (#557)\n" . str_repeat('=', 78) . "\n";

[$v, $s] = readBook(book([['Data', '', 'ONLY']], null));
check('one sheet: that one', $v === 'ONLY' && $s['why'] === 'only' && $s['sheets'] === 1, json_encode([$v, $s]));

[$v, $s] = readBook(book([['Old copy', '', 'OLD'], ['Edited', '', 'NEW'], ['Notes', '', 'NOTES']], 1));
check('several sheets: the tab showing when it was saved, not the first', $v === 'NEW' && $s['name'] === 'Edited' && $s['why'] === 'active' && $s['sheets'] === 3, json_encode([$v, $s]));

[$v, $s] = readBook(book([['Hidden', 'hidden', 'HIDDEN'], ['Export', '', 'VISIBLE']], null));
check('a hidden first sheet is never read: the first visible one', $v === 'VISIBLE' && $s['why'] === 'first_visible', json_encode([$v, $s]));
check('...and the screen is told one sheet was hidden', ($s['hidden'] ?? 0) === 1);

[$v, $s] = readBook(book([['A', '', 'A'], ['B', 'veryHidden', 'B'], ['C', '', 'C']], 1));
check('an active tab that is (very) hidden: the first visible one instead', $v === 'A' && $s['why'] === 'first_visible', json_encode([$v, $s]));

[$v, $s] = readBook(book([['First', '', 'FIRST'], ['Second', '', 'SECOND']], 0));
check('active tab is the first: the first', $v === 'FIRST' && $s['name'] === 'First');

$csv = sys_get_temp_dir() . '/zz557_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($csv, "Code\nCSV\n");
$info = ['set by the caller'];
$rows = spreadsheetRead($csv, 'zz.csv', $info);
@unlink($csv);
check('a CSV has no sheets: nothing to say', $rows[1][0] === 'CSV' && spreadsheetSheetSummary($info) === null);

echo "\nThe wiring:\n";
foreach (['api/system/cost_centres.php', 'api/system/accounts.php'] as $f) {
    $src = (string)file_get_contents($f);
    check("$f reads with \$sheetInfo and returns the sheet", strpos($src, "spreadsheetRead(\$f['tmp_name'], (string)\$f['name'], \$sheetInfo)") !== false && strpos($src, "'sheet' => spreadsheetSheetSummary(\$sheetInfo)") !== false);
}
check('the import log names the sheet by the same rule', strpos((string)file_get_contents('includes/import_log.php'), 'spreadsheetChooseSheet($wb)') !== false);
foreach (['system/cost-centres/index.php', 'system/accounts/index.php'] as $f) {
    check("$f shows which sheet was read", strpos((string)file_get_contents($f), "sheet_read_active") !== false);
}

echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
