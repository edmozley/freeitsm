<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Power BI template (database/powerbi/; scripts/gen_powerbi_template.php; wiki
 * Power-BI-Template-Developer-Guide).
 *
 *   php tests/powerbi-template.php                                   files only (CI)
 *   FREEITSM_TEST_URL=http://localhost/<test install> FREEITSM_SESS_DIR=<sessions> php tests/powerbi-template.php
 *                                                                    also the download over HTTP
 *
 * Files only: the committed project is exactly what the generator writes; every reporting-view
 * column is in the model with a type, and nothing else is; every measure and column a visual
 * uses exists; every query is one plain Odbc.Query SELECT of a reporting view with the demo
 * filter (never a raw table, never the navigation table - TRAP in the generator); each card has
 * its text twin; the .pbit holds every table and measure, blank parameters and nothing from a
 * test install. Over HTTP: the download is refused without a session, served to a signed-in
 * analyst byte for byte, and the file is never served directly.
 */

require_once __DIR__ . '/../includes/reporting_views.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$root = dirname(__DIR__);
$proj = "$root/database/powerbi/FreeITSM";
$model = "$proj/FreeITSM.SemanticModel/definition";

echo "The project\n";
$out = []; $code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/scripts/gen_powerbi_template.php") . ' --check 2>&1', $out, $code);
ok('the committed project is what the generator writes', $code === 0, implode(' | ', $out));

/** The columns a TMDL table declares, in order (calculated ones included). */
function tmdlColumns(string $file): array
{
    preg_match_all("/^\\tcolumn ('(?:[^']|'')+'|[A-Za-z_][A-Za-z0-9_]*)/m", (string)@file_get_contents($file), $m);
    return array_map(function ($n) { return trim($n, "'"); }, $m[1]);
}
/** The measures a TMDL table declares. */
function tmdlMeasures(string $file): array
{
    preg_match_all("/^\\tmeasure ('(?:[^']|'')+'|[A-Za-z_][A-Za-z0-9_]*)/m", (string)@file_get_contents($file), $m);
    return array_map(function ($n) { return str_replace("''", "'", trim($n, "'")); }, $m[1]);
}
/** One generated measure's single-line DAX expression, or null when it is absent. */
function tmdlMeasureExpression(string $source, string $name): ?string
{
    $quoted = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) ? $name : "'" . str_replace("'", "''", $name) . "'";
    $prefix = "\tmeasure $quoted = ";
    $start = strpos($source, $prefix);
    if ($start === false) return null;
    $start += strlen($prefix);
    $end = strpos($source, "\n", $start);
    return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
}

$tableCols = [];
foreach (reportingViews() as $view => $v) {
    $file = "$model/tables/$view.tmdl";
    $cols = tmdlColumns($file);
    $tableCols[$view] = $cols;
    $missing = array_diff(array_keys($v['columns']), $cols);
    ok("$view: every view column is in the model", !$missing, implode(',', $missing));
    $src = (string)file_get_contents($file);
    preg_match_all('/^\t\tdataType: (\w+)/m', $src, $types);
    ok("$view: every column has a type", count($types[1]) === count($cols), count($types[1]) . ' types for ' . count($cols) . ' columns');
    ok("$view: read with one plain SELECT of the view (Odbc.Query, not the navigation table)",
        strpos($src, 'Odbc.Query(') !== false && strpos($src, "SELECT * FROM `$view`") !== false && strpos($src, 'Odbc.DataSource') === false);
    ok("$view: demo rows are left out unless IncludeDemoData", strpos($src, 'if IncludeDemoData then "" else " WHERE is_demo = 0"') !== false);
}
$tableCols['Date'] = tmdlColumns("$model/tables/Date.tmdl");
$tableCols['Company'] = tmdlColumns("$model/tables/Company.tmdl");
$measures = tmdlMeasures("$model/tables/Metrics.tmdl");
ok('the measures table is not called "Measures" (Power BI refuses the model)', !is_file("$model/tables/Measures.tmdl") && is_file("$model/tables/Metrics.tmdl"));
ok('there are measures', count($measures) >= 20, count($measures) . ' measures');
foreach ($measures as $m) {
    if (substr($m, -7) === ' (card)') continue;
    // Every measure has its card twin.
    if (!in_array("$m (card)", $measures, true)) { ok("measure '$m' has a card twin", false); }
}
ok('every measure has a card twin', count(array_filter($measures, function ($m) { return substr($m, -7) === ' (card)'; })) * 2 === count($measures));

// Every ticket measure counts each request once. First-time fix needs the filter in
// both sides of its division, and Age (days) in both its count and its MAX; the other
// measures need it in their calculation.
$ticketMeasureFilters = [
    'Tickets' => 1,
    'Open tickets' => 1,
    'Closed tickets' => 1,
    'Avg hours to close' => 1,
    'Median hours to close' => 1,
    'First-time fix %' => 2,
    'Open over 30 days' => 1,
    'Avg age of open (days)' => 1,
    'Age (days)' => 2,
];
$metricsSource = (string)file_get_contents("$model/tables/Metrics.tmdl");
foreach ($ticketMeasureFilters as $name => $needed) {
    $dax = tmdlMeasureExpression($metricsSource, $name);
    $filters = $dax === null ? 0 : substr_count($dax, 'ISBLANK(reporting_tickets[merged_into_ticket_id])');
    ok("ticket measure '$name' leaves merged-away rows out of every calculation", $dax !== null && $filters >= $needed, $dax ?? 'missing');
}

echo "The report\n";
$visuals = glob("$proj/FreeITSM.Report/definition/pages/*/visuals/*/visual.json") ?: [];
ok('four pages of visuals', count(glob("$proj/FreeITSM.Report/definition/pages/*/page.json") ?: []) === 4 && count($visuals) > 40, count($visuals) . ' visuals');
$badM = []; $badC = []; $cardsOk = true;
foreach ($visuals as $f) {
    $j = json_decode((string)file_get_contents($f), true);
    $walk = function ($node) use (&$walk, &$badM, &$badC, $measures, $tableCols) {
        if (!is_array($node)) return;
        if (isset($node['Measure']['Property'])) {
            if (!in_array($node['Measure']['Property'], $measures, true)) $badM[] = $node['Measure']['Property'];
        } elseif (isset($node['Column']['Property'], $node['Column']['Expression']['SourceRef']['Entity'])) {
            $t = $node['Column']['Expression']['SourceRef']['Entity'];
            if (!in_array($node['Column']['Property'], $tableCols[$t] ?? [], true)) $badC[] = "$t." . $node['Column']['Property'];
        }
        foreach ($node as $child) $walk($child);
    };
    $walk($j);
    if (($j['visual']['visualType'] ?? '') === 'card') {
        $p = $j['visual']['query']['queryState']['Values']['projections'][0] ?? [];
        if (substr($p['field']['Measure']['Property'] ?? '', -7) !== ' (card)') $cardsOk = false;
    }
    if (($j['visual']['visualType'] ?? '') === 'tableEx') {
        foreach ($j['visual']['query']['queryState']['Values']['projections'] as $p) {
            if (!empty($p['active'])) $cardsOk = false;   // TRAP: "active" breaks a table
        }
    }
}
ok('every measure a visual uses exists', !$badM, implode(',', array_unique($badM)));
ok('every column a visual uses exists in its table', !$badC, implode(',', array_unique($badC)));
ok('cards show the text twins, and no table column is "active"', $cardsOk);

echo "The template file\n";
$pbit = "$root/database/powerbi/FreeITSM.pbit";
ok('database/powerbi/FreeITSM.pbit exists', is_file($pbit));
if (is_file($pbit) && class_exists('ZipArchive')) {
    $z = new ZipArchive();
    $opened = $z->open($pbit) === true;
    ok('it is a Power BI template (a package with a DataModelSchema)', $opened && $z->locateName('DataModelSchema') !== false);
    if ($opened && $z->locateName('DataModelSchema') !== false) {
        $raw = $z->getFromName('DataModelSchema');
        $txt = preg_replace('/^\xEF\xBB\xBF/', '', strpos($raw, "\0") !== false ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : $raw);
        $schema = json_decode($txt, true);
        $tables = array_column($schema['model']['tables'] ?? [], 'name');
        ok('it holds every reporting view, Date, Company and Metrics', !array_diff(array_merge(array_keys(reportingViews()), ['Date', 'Company', 'Metrics']), $tables), implode(',', $tables));
        $metrics = array_values(array_filter($schema['model']['tables'], function ($t) { return $t['name'] === 'Metrics'; }))[0] ?? [];
        $inPbit = array_column($metrics['measures'] ?? [], 'name');
        ok('its measures are the generated ones (saved from this project)', !array_diff($measures, $inPbit) && !array_diff($inPbit, $measures), 'missing: ' . implode(',', array_diff($measures, $inPbit)));
        $inPbitExpressions = [];
        foreach ($metrics['measures'] ?? [] as $measure) {
            $expression = $measure['expression'] ?? null;
            $inPbitExpressions[$measure['name']] = is_array($expression) ? implode(' ', $expression) : $expression;
        }
        foreach ($ticketMeasureFilters as $name => $needed) {
            $dax = $inPbitExpressions[$name] ?? null;
            $filters = is_string($dax) ? substr_count($dax, 'ISBLANK(reporting_tickets[merged_into_ticket_id])') : 0;
            ok("downloadable ticket measure '$name' leaves merged-away rows out of every calculation", is_string($dax) && $filters >= $needed, is_string($dax) ? $dax : 'missing');
        }
        $params = [];
        foreach ($schema['model']['expressions'] ?? [] as $e) $params[$e['name']] = is_array($e['expression']) ? implode(' ', $e['expression']) : $e['expression'];
        ok('the five parameters are there, with no saved values', array_keys($params) === ['Server', 'Port', 'Database', 'OdbcDriver', 'IncludeDemoData']
            && !array_filter($params, function ($x) { return strpos($x, 'null meta') !== 0; }), json_encode($params));
        $all = '';
        for ($i = 0; $i < $z->numFiles; $i++) {
            $c = (string)$z->getFromIndex($i);
            $all .= $c . (strpos($c, "\0") !== false ? mb_convert_encoding($c, 'UTF-8', 'UTF-16LE') : '');
        }
        $leaks = array_filter(['freeitsm_prtest', 'zz_reports', 'Pwd=', 'PWD='], function ($n) use ($all) { return stripos($all, $n) !== false; });
        ok('nothing from a test install, and no password', !$leaks, implode(',', $leaks));
        $z->close();
    }
} elseif (!class_exists('ZipArchive')) {
    echo "  SKIP  the .pbit's contents (no ZipArchive)\n";
}

$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') {
    echo "\n(no FREEITSM_TEST_URL: the download was not checked over HTTP)\n\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
echo "The download\n";
$get = function (string $url, string $cookie = '') {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30] + ($cookie !== '' ? [CURLOPT_COOKIE => $cookie] : []));
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
};
[$c] = $get("$base/api/reporting/powerbi_template.php");
ok('without a session it is refused (401)', $c === 401, (string)$c);
[$c] = $get("$base/database/powerbi/FreeITSM.pbit");
ok('the file itself is never served (403 or 404)', in_array($c, [403, 404], true), (string)$c);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$conn = connectToDatabase();
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ini_get('session.save_path')), '/\\');
$sid = 'zzpbi' . bin2hex(random_bytes(6));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zztst";is_admin|i:1;');
try {
    [$c, $body, $type] = $get("$base/api/reporting/powerbi_template.php", "PHPSESSID=$sid");
    $local = is_file("$root/database/powerbi/FreeITSM.pbit") ? file_get_contents("$root/database/powerbi/FreeITSM.pbit") : '';
    ok('a signed-in analyst with Reporting gets the template, byte for byte', $c === 200 && $body === $local && $local !== '', "$c, " . strlen($body) . ' bytes');
} finally {
    @unlink("$sessDir/sess_$sid");
}
$nobody = 'zzpbi' . bin2hex(random_bytes(6));
file_put_contents("$sessDir/sess_$nobody", 'analyst_id|i:999999999;analyst_name|s:5:"zztst";is_admin|i:0;');
try {
    [$c, $body] = $get("$base/api/reporting/powerbi_template.php", "PHPSESSID=$nobody");
    ok('(control) an analyst without Reporting is refused', $c !== 200 && strpos($body, 'DataModelSchema') === false, (string)$c);
} finally {
    @unlink("$sessDir/sess_$nobody");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
