<?php
/**
 * Writes the wiki's reporting pages from the code, so they cannot drift from it:
 *
 *   Reporting-Data-Dictionary.md  every reporting view and column (includes/reporting_views.php)
 *   Reporting-Queries.md          the worked queries (includes/reporting_queries.php)
 *
 *   php scripts/gen_reporting_docs.php <wiki folder>               dictionary + queries
 *   php scripts/gen_reporting_docs.php <wiki folder> --samples     + a sample result under
 *                                                                  each query, from THIS install
 *
 * --samples runs each query against the database in config.php. Use a TEST install with
 * demo data only (never a real one - the results are published on the wiki): demo rows
 * are let in for the samples (the "is_demo = 0" filters are taken out), and the page says
 * the results come from a demo install. CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$wiki = rtrim((string)($argv[1] ?? ''), '/\\');
if ($wiki === '' || !is_dir($wiki)) { fwrite(STDERR, "Usage: php scripts/gen_reporting_docs.php <wiki folder> [--samples]\n"); exit(2); }
$samples = in_array('--samples', $argv, true);

require_once __DIR__ . '/../includes/reporting_views.php';
require_once __DIR__ . '/../includes/reporting_queries.php';

$md = function (string $s): string { return str_replace(['|', "\n"], ['\\|', ' '], $s); };
$write = function (string $file, string $text) use ($wiki) {
    file_put_contents("$wiki/$file", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $text)));
    echo "wrote $file\n";
};

// ---------------------------------------------------------------- the data dictionary
$d = "# 📖 Reporting data dictionary\n\n"
   . "Every **reporting view** and every column in it. These are the tables to report from in Excel, Power BI or any SQL tool - "
   . "start at **[Reporting on your data](Reporting-On-Your-Data)** for how to connect, and see **[Reporting queries](Reporting-Queries)** for worked examples.\n\n"
   . "> [!NOTE]\n> This page is written from the code (`includes/reporting_views.php`) by `scripts/gen_reporting_docs.php` - "
   . "edit the code, not this page. A column here is a promise: it is only ever added to, never renamed or removed, so reports built on it keep working after an upgrade.\n\n"
   . "**Rules that hold in every view**\n\n"
   . "- 🕒 **Every time is UTC** - the column names end in `_utc`. Convert to your own time zone before grouping by day or month.\n"
   . "- 🏢 **`company_id` is never empty** - records with no company belong to the Default company.\n"
   . "- ✅ **Closed means `status_is_closed = 1`**, never a status name: a status called *Resolved* may not be a closed one.\n"
   . "- 🧪 **`is_demo = 1`** marks demo data from System -> Demo data - leave it out of real reports.\n"
   . "- 🔒 **No message bodies, notes or descriptions**, and a confidential ticket's subject is empty.\n\n"
   . "**Views:** " . implode(' · ', array_map(function ($n) { return "[`$n`](#$n)"; }, array_keys(reportingViews()))) . "\n\n";
foreach (reportingViews() as $name => $v) {
    $d .= "---\n\n## $name\n\n{$v['about']} **One row = " . lcfirst(rtrim($v['row'], '.')) . ".**\n\n| Column | Meaning |\n|---|---|\n";
    foreach ($v['columns'] as $col => $about) $d .= "| `$col` | " . $md($about) . " |\n";
    $d .= "\n";
}
$d .= "---\n\nRelated: [Reporting on your data](Reporting-On-Your-Data) · [Reporting queries](Reporting-Queries) · [Developer guide](Reporting-Views-Developer-Guide)\n";
$write('Reporting-Data-Dictionary.md', $d);

// ---------------------------------------------------------------- the worked queries
$conn = null;
if ($samples) {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../includes/functions.php';
    $conn = connectToDatabase();
}
$q = "# 🧮 Reporting queries\n\n"
   . "Worked SQL for the questions people ask most, over the **[reporting views](Reporting-Data-Dictionary)**. Paste one into Excel's or Power BI's query box, "
   . "or any SQL tool connected as described in **[Reporting on your data](Reporting-On-Your-Data)**.\n\n"
   . "> [!NOTE]\n> Written from the code (`includes/reporting_queries.php`) by `scripts/gen_reporting_docs.php`, and every query is run against the views by "
   . "`tests/reporting-views.php`, so none of them can quietly stop working. "
   . ($samples ? "The sample results come from a **test install with made-up demo data** (the `is_demo = 0` filters were taken out to produce them), so the numbers are illustrations only." : '')
   . "\n\n";
foreach (reportingQueries() as $module => $list) {
    $q .= "**$module:** " . implode(' · ', array_map(function ($x) { return '[' . $x['title'] . '](#' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($x['title']))) . ')'; }, $list)) . "\n\n";
}
foreach (reportingQueries() as $module => $list) {
    $q .= "---\n\n# $module\n\n";
    foreach ($list as $x) {
        $q .= "## {$x['title']}\n\n*{$x['question']}*\n\n```sql\n{$x['sql']}\n```\n\n";
        if ($x['note'] !== '') $q .= "💡 {$x['note']}\n\n";
        if ($conn) {
            $sql = preg_replace(['/\s+AND is_demo = 0\b/', '/\bWHERE is_demo = 0\s*\n/'], ['', ''], $x['sql']);
            try {
                $rows = $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                fwrite(STDERR, "query failed: {$x['title']}: {$e->getMessage()}\n"); exit(1);
            }
            if (!$rows) {
                $q .= "<sub>Sample result: no rows on the demo install.</sub>\n\n";
            } else {
                $cols = array_keys($rows[0]);
                $q .= "<sub>Sample result (demo data):</sub>\n\n| " . implode(' | ', $cols) . " |\n|" . str_repeat('---|', count($cols)) . "\n";
                foreach (array_slice($rows, 0, 6) as $r) $q .= '| ' . implode(' | ', array_map(function ($c) use ($md) { return $c === null ? '*null*' : $md((string)$c); }, $r)) . " |\n";
                if (count($rows) > 6) $q .= '| ' . implode(' | ', array_fill(0, count($cols), '...')) . " |\n";
                $q .= "\n";
            }
        }
    }
}
$q .= "---\n\nRelated: [Reporting on your data](Reporting-On-Your-Data) · [Data dictionary](Reporting-Data-Dictionary) · [Developer guide](Reporting-Views-Developer-Guide)\n";
$write('Reporting-Queries.md', $q);
