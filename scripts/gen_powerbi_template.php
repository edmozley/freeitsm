<?php
/**
 * Writes the FreeITSM Power BI template as a Power BI project (database/powerbi/FreeITSM/),
 * from the reporting views (includes/reporting_views.php) - so a column added to a view
 * reaches the template the next time this runs, and the template cannot ask for a column
 * a view does not have.
 *
 *   php scripts/gen_powerbi_template.php            write the project
 *   php scripts/gen_powerbi_template.php --check    exit 1 if the committed project differs
 *
 * The project is text (TMDL for the model, JSON for the report pages), so every change to
 * the template shows in git. Power BI Desktop opens FreeITSM.pbip; "Save as -> Power BI
 * template (*.pbit)" makes the file people download (database/powerbi/FreeITSM.pbit, served
 * to signed-in Reporting users by api/reporting/powerbi_template.php). Wiki:
 * Power-BI-Template, developer guide Power-BI-Template-Developer-Guide.
 *
 * It lives under database/ because that folder is refused by Apache, nginx and IIS alike:
 * only PHP hands the template out.
 *
 * TRAP: the template reads ONLY the reporting_* views, and filters demo rows in Power Query
 * unless the IncludeDemoData parameter is on - never a raw table.
 * TRAP: the measures table cannot be called "Measures" - Power BI refuses the model
 *   ("Unsupported Table name"). It is Metrics.
 * TRAP: names here (tables, columns, measures) are what saved reports refer to. Renaming a
 * measure breaks every report someone built on the template - add, never rename.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../includes/reporting_views.php';

$root  = dirname(__DIR__) . '/database/powerbi/FreeITSM';
$check = in_array('--check', $argv, true);
// --out DIR writes somewhere else, and --set Name=value changes a parameter's default there -
// how a test install is tried (e.g. --set Server=127.0.0.1 --set IncludeDemoData=true)
// without touching the committed project's neutral defaults.
$overrides = [];
foreach ($argv as $i => $a) {
    if ($a === '--out' && isset($argv[$i + 1])) $root = rtrim(str_replace('\\', '/', $argv[$i + 1]), '/');
    if ($a === '--set' && isset($argv[$i + 1]) && strpos($argv[$i + 1], '=') !== false) {
        [$k, $val] = explode('=', $argv[$i + 1], 2);
        $overrides[$k] = $val;
    }
}
$files = [];   // relative path => contents

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** A stable GUID from a name: the same project every run, so git shows only real changes. */
function pbGuid(string $name): string
{
    $h = md5('freeitsm-powerbi:' . $name);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}
/** A stable 20-hex id (Power BI's page and visual names). */
function pbId(string $name): string { return substr(sha1('freeitsm-powerbi:' . $name), 0, 20); }
/** A TMDL object name: quoted when it holds anything but letters, digits and _. */
function tq(string $n): string { return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $n) ? $n : "'" . str_replace("'", "''", $n) . "'"; }
function pbJson($v): string { return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"; }

/**
 * The Power BI type of a reporting-view column, from its name - the same rule Power BI's
 * own type detection gave for every column (checked on 25 Dec 2026 against a project
 * Power BI Desktop saved). tests/powerbi-template.php checks every column resolves.
 */
function pbColumnType(string $col): string
{
    if (preg_match('/_utc$/', $col) || in_array($col, ['purchase_date', 'warranty_expiry', 'lease_expiry'], true)) return 'dateTime';
    if ($col === 'purchase_cost') return 'double';
    if (preg_match('/(^|_)id$|_count$|^is_|^status_is_|^status_pauses_sla$|^minutes_|^first_time_fix$|^risk_score$|^cab_required$|^pir_was_successful$|^assigned_people$/', $col)) return 'int64';
    return 'string';
}

// ---------------------------------------------------------------------------
// The model: parameters, the four views, Date, Company, Measures
// ---------------------------------------------------------------------------

$params = [
    ['Server', '"localhost"', 'Text', 'The database server FreeITSM uses (its name or address).'],
    ['Port', '"3306"', 'Text', 'The database port, usually 3306.'],
    ['Database', '"freeitsm"', 'Text', 'The name of FreeITSM\'s database.'],
    ['OdbcDriver', '"MySQL ODBC 26.7 Unicode Driver"', 'Text', 'The MySQL ODBC driver name, exactly as Windows\' ODBC Data Sources (64-bit) app shows it.'],
    ['IncludeDemoData', 'false', 'Logical', 'true to include System -> Demo data records (for trying the template on a demo install).'],
];
$expr = '';
foreach ($params as [$name, $value, $type, $about]) {
    if (isset($overrides[$name])) $value = $type === 'Logical' ? ($overrides[$name] === 'true' ? 'true' : 'false') : '"' . str_replace('"', '""', $overrides[$name]) . '"';
    $expr .= "/// $about\nexpression $name = $value meta [IsParameterQuery=true, Type=\"$type\", IsParameterQueryRequired=true]\n"
           . "\tlineageTag: " . pbGuid("param:$name") . "\n\n\tannotation PBI_ResultType = $type\n\n";
}
$files['FreeITSM.SemanticModel/definition/expressions.tmdl'] = $expr;

// The date-only columns each view gets in Power Query, to join to the Date table.
$dateCols = [
    'reporting_tickets'  => ['created_date' => 'created_utc', 'closed_date' => 'closed_utc'],
    'reporting_changes'  => ['created_date' => 'created_utc', 'work_start_date' => 'work_start_utc'],
    'reporting_problems' => ['created_date' => 'created_utc'],
    'reporting_assets'   => [],
];
// Calculated columns (DAX), per view.
$calcCols = [
    'reporting_tickets' => [
        'Age band' => ['string', "VAR d = NOW() - reporting_tickets[created_utc]\n\t\t\t\tRETURN SWITCH(TRUE(), d < 1, \"1. Under a day\", d <= 7, \"2. 1 to 7 days\", d <= 30, \"3. 8 to 30 days\", \"4. Over 30 days\")"],
        'Hours to close' => ['double', "DIVIDE(reporting_tickets[minutes_to_close], 60)"],
    ],
    'reporting_assets' => [
        'Purchase year' => ['int64', "IF(ISBLANK(reporting_assets[purchase_date]), BLANK(), YEAR(reporting_assets[purchase_date]))"],
        'Warranty state' => ['string', "SWITCH(TRUE(), ISBLANK(reporting_assets[warranty_expiry]), \"No warranty date\", reporting_assets[warranty_expiry] < TODAY(), \"Out of warranty\", reporting_assets[warranty_expiry] <= TODAY() + 90, \"Ends within 90 days\", \"In warranty\")"],
    ],
];

$tablesRef = [];
foreach (reportingViews() as $view => $v) {
    $t = "/// " . $v['about'] . "\ntable $view\n\tlineageTag: " . pbGuid("table:$view") . "\n\n";
    foreach ($v['columns'] as $col => $about) {
        $type = pbColumnType($col);
        $t .= "\t/// " . str_replace("\n", ' ', $about) . "\n\tcolumn $col\n\t\tdataType: $type\n";
        if ($type === 'dateTime') $t .= "\t\tformatString: " . (preg_match('/_utc$/', $col) ? 'dd mmm yyyy hh:nn' : 'dd mmm yyyy') . "\n";
        if ($type === 'int64') $t .= "\t\tformatString: 0\n";
        if ($col === 'purchase_cost') $t .= "\t\tformatString: #,0.00\n";
        $t .= "\t\tlineageTag: " . pbGuid("col:$view.$col") . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: $col\n";
        // Ids and flags are never added up by accident.
        if (preg_match('/(^|_)id$|^is_|^status_/', $col) || $type === 'string') $t .= "\n\t\tannotation SummarizationSetBy = User\n";
        $t .= "\n";
    }
    foreach ($dateCols[$view] as $col => $from) {
        $t .= "\t/// The date of $from (UTC), to join to the Date table.\n\tcolumn $col\n\t\tdataType: dateTime\n\t\tformatString: dd mmm yyyy\n"
            . "\t\tlineageTag: " . pbGuid("col:$view.$col") . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: $col\n\n";
    }
    foreach ($calcCols[$view] ?? [] as $col => [$type, $dax]) {
        $t .= "\tcolumn " . tq($col) . " = ```\n\t\t\t\t$dax\n\t\t\t\t```\n\t\tdataType: $type\n"
            . ($type === 'double' ? "\t\tformatString: #,0.0\n" : '') . ($type === 'int64' ? "\t\tformatString: 0\n" : '')
            . "\t\tlineageTag: " . pbGuid("col:$view.$col") . "\n\t\tsummarizeBy: none\n\n";
    }
    // The query: the view, through the ODBC driver named in the parameters; demo rows out
    // unless IncludeDemoData; then the date-only columns.
    // TRAP: one plain SELECT through Odbc.Query, not Odbc.DataSource's navigation table. Browsing
    // the database asks the MySQL ODBC driver (26.7) for schema details on several connections at
    // once, and it crashed the query engine doing so (0xC0000005 in myodbc26w.dll, 25 Dec 2026).
    $m = "let\n"
       . "    Rows = Odbc.Query(\"Driver={\" & OdbcDriver & \"};Server=\" & Server & \";Port=\" & Port & \";Database=\" & Database,\n"
       . "        \"SELECT * FROM `$view`\" & (if IncludeDemoData then \"\" else \" WHERE is_demo = 0\"))";
    // Buffer the rows once: the steps below then run in Power BI, never as SQL sent back to the
    // driver. The demo filter is already in the SELECT, so only the rows wanted cross the wire.
    $m .= ",\n    Local = Table.Buffer(Rows)";
    $last = 'Local';
    // Show incomplete records, never hide them: an empty dimension reads "(not set)", so a
    // chart's bar says what is missing instead of "(Blank)".
    $free = ['subject', 'title', 'ticket_number', 'change_ref', 'problem_number', 'hostname', 'asset_tag', 'serial_number', 'requester_email', 'manufacturer', 'model', 'operating_system', 'cost_centre_code'];
    $dims = array_values(array_filter(array_keys($v['columns']), function ($c) use ($free) { return pbColumnType($c) === 'string' && !in_array($c, $free, true); }));
    if ($dims) {
        $m .= ",\n    NotSet = Table.ReplaceValue($last, null, \"(not set)\", Replacer.ReplaceValue, {\"" . implode('", "', $dims) . "\"})";
        $last = 'NotSet';
    }
    if (isset($v['columns']['subject'])) {
        $m .= ",\n    Confidential = Table.ReplaceValue($last, null, \"(confidential)\", Replacer.ReplaceValue, {\"subject\"})";
        $last = 'Confidential';
    }
    foreach ($dateCols[$view] as $col => $from) {
        $step = 'With_' . $col;
        $m .= ",\n    $step = Table.AddColumn($last, \"$col\", each if [$from] = null then null else DateTime.From(DateTime.Date([$from])), type datetime)";
        $last = $step;
    }
    $m .= "\nin\n    $last";
    $t .= "\tpartition $view = m\n\t\tmode: import\n\t\tsource =\n" . preg_replace('/^/m', "\t\t\t\t", $m) . "\n\n\tannotation PBI_ResultType = Table\n";
    $files["FreeITSM.SemanticModel/definition/tables/$view.tmdl"] = $t;
    $tablesRef[] = $view;
}

// Date: one calendar for every date filter, from the first ticket's year to the end of next year.
$files['FreeITSM.SemanticModel/definition/tables/Date.tmdl'] = "/// One row per day: filter any page by date with this table.\ntable Date\n"
    . "\tdataCategory: Time\n\tlineageTag: " . pbGuid('table:Date') . "\n\n"
    . "\tcolumn Date\n\t\tdataType: dateTime\n\t\tisKey\n\t\tformatString: dd mmm yyyy\n\t\tlineageTag: " . pbGuid('col:Date.Date') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Date]\n\n"
    . "\tcolumn Year\n\t\tdataType: int64\n\t\tformatString: 0\n\t\tlineageTag: " . pbGuid('col:Date.Year') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Year]\n\n"
    . "\tcolumn Month\n\t\tdataType: string\n\t\tlineageTag: " . pbGuid('col:Date.Month') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Month]\n\n"
    . "\tcolumn 'Month name'\n\t\tdataType: string\n\t\tlineageTag: " . pbGuid('col:Date.MonthName') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Month name]\n\t\tsortByColumn: Month\n\n"
    . "\tcolumn Quarter\n\t\tdataType: string\n\t\tlineageTag: " . pbGuid('col:Date.Quarter') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Quarter]\n\n"
    . "\tcolumn 'Week starting'\n\t\tdataType: dateTime\n\t\tformatString: dd mmm yyyy\n\t\tlineageTag: " . pbGuid('col:Date.Week') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Week starting]\n\n"
    . "\tpartition Date = calculated\n\t\tmode: import\n\t\tsource = ```\n"
    . "\t\t\t\tVAR firstDay = COALESCE(MIN(reporting_tickets[created_date]), TODAY() - 365)\n"
    . "\t\t\t\tRETURN ADDCOLUMNS(\n"
    . "\t\t\t\t    CALENDAR(DATE(YEAR(firstDay), 1, 1), DATE(YEAR(TODAY()) + 1, 12, 31)),\n"
    . "\t\t\t\t    \"Year\", YEAR([Date]),\n"
    . "\t\t\t\t    \"Month\", FORMAT([Date], \"yyyy-mm\"),\n"
    . "\t\t\t\t    \"Month name\", FORMAT([Date], \"mmm yyyy\"),\n"
    . "\t\t\t\t    \"Quarter\", YEAR([Date]) & \" Q\" & QUARTER([Date]),\n"
    . "\t\t\t\t    \"Week starting\", [Date] - WEEKDAY([Date], 2) + 1\n"
    . "\t\t\t\t)\n\t\t\t\t```\n\n\tannotation PBI_Id = " . pbId('Date') . "\n";

// Company: every company in any view, so one slicer filters every page.
$union = implode(",\n\t\t\t\t        ", array_map(function ($v) {
    return "SELECTCOLUMNS($v, \"company_id\", $v" . "[company_id], \"Company\", $v" . "[company_name])";
}, array_keys(reportingViews())));
$files['FreeITSM.SemanticModel/definition/tables/Company.tmdl'] = "/// Every company in the reporting views (records with no company are the Default company's).\ntable Company\n"
    . "\tlineageTag: " . pbGuid('table:Company') . "\n\n"
    . "\tcolumn company_id\n\t\tdataType: int64\n\t\tisHidden\n\t\tformatString: 0\n\t\tlineageTag: " . pbGuid('col:Company.id') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [company_id]\n\n"
    . "\tcolumn Company\n\t\tdataType: string\n\t\tlineageTag: " . pbGuid('col:Company.name') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Company]\n\n"
    . "\tpartition Company = calculated\n\t\tmode: import\n\t\tsource = ```\n\t\t\t\tDISTINCT(UNION(\n\t\t\t\t        $union\n\t\t\t\t))\n\t\t\t\t```\n";

// Measures - the numbers, with the rules already in them.
$T = 'reporting_tickets'; $C = 'reporting_changes'; $P = 'reporting_problems'; $A = 'reporting_assets';
$closedRel = "USERELATIONSHIP('Date'[Date], $T" . "[closed_date])";
$measures = [
    // [folder, name, DAX, format, description]
    ['Tickets', 'Tickets', "CALCULATE(COUNTROWS($T), ISBLANK($T" . "[merged_into_ticket_id]))", '#,0', 'Tickets opened in the period (by opened date); a merged ticket counts once, in the ticket it was merged into.'],
    ['Tickets', 'Open tickets', "CALCULATE(COUNTROWS($T), $T" . "[status_is_closed] = 0, ISBLANK($T" . "[merged_into_ticket_id]), REMOVEFILTERS('Date'))", '#,0', 'Tickets open now, whatever the date filter. Open = the status does not count as closed - a status called Resolved may still be open.'],
    ['Tickets', 'Closed tickets', "CALCULATE(COUNTROWS($T), $closedRel, NOT ISBLANK($T" . "[closed_utc]), ISBLANK($T" . "[merged_into_ticket_id]))", '#,0', 'Tickets closed in the period (by closed date).'],
    ['Tickets', 'Avg hours to close', "CALCULATE(AVERAGE($T" . "[Hours to close]), $closedRel, ISBLANK($T" . "[merged_into_ticket_id]))", '#,0.0', 'Average clock hours from opened to closed, for tickets closed in the period. Not business hours, and SLA pauses are not taken off.'],
    ['Tickets', 'Median hours to close', "CALCULATE(MEDIAN($T" . "[Hours to close]), $closedRel, ISBLANK($T" . "[merged_into_ticket_id]))", '#,0.0', 'The middle value of clock hours to close - less pulled about by a few very long tickets than the average.'],
    ['Tickets', 'First-time fix %', "DIVIDE(CALCULATE(COUNTROWS($T), $closedRel, $T" . "[first_time_fix] = 1, ISBLANK($T" . "[merged_into_ticket_id])), CALCULATE(COUNTROWS($T), $closedRel, NOT ISBLANK($T" . "[first_time_fix]), ISBLANK($T" . "[merged_into_ticket_id])))", '0%', 'Of the tickets closed in the period where the question was answered, the share fixed first time. Merged-away tickets are left out of both sides.'],
    ['Tickets', 'Open over 30 days', "CALCULATE(COUNTROWS($T), $T" . "[status_is_closed] = 0, ISBLANK($T" . "[merged_into_ticket_id]), $T" . "[created_utc] < NOW() - 30, REMOVEFILTERS('Date'))", '#,0', 'Open tickets opened more than 30 days ago.'],
    ['Tickets', 'Avg age of open (days)', "AVERAGEX(CALCULATETABLE($T, $T" . "[status_is_closed] = 0, ISBLANK($T" . "[merged_into_ticket_id]), REMOVEFILTERS('Date')), NOW() - $T" . "[created_utc])", '#,0.0', 'How long the tickets open now have been open, on average.'],
    ['Tickets', 'Age (days)', "IF(CALCULATE(COUNTROWS($T), $T" . "[status_is_closed] = 0, ISBLANK($T" . "[merged_into_ticket_id])) > 0, INT(NOW() - CALCULATE(MAX($T" . "[created_utc]), ISBLANK($T" . "[merged_into_ticket_id]))))", '0', 'For one open ticket: days since it was opened (blank for a closed one). Merged-away tickets are left out of the count and date.'],
    ['Assets', 'Warranty days left', "VAR d = MAX($A" . "[warranty_expiry]) RETURN IF(CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0, $A" . "[warranty_expiry] >= TODAY(), $A" . "[warranty_expiry] <= TODAY() + 90) > 0, INT(d - TODAY()))", '0', 'For one asset in use whose warranty ends in the next 90 days: the days left (blank otherwise).'],
    ['Changes', 'Changes', "COUNTROWS($C)", '#,0', 'Changes raised in the period.'],
    ['Changes', 'Open changes', "CALCULATE(COUNTROWS($C), $C" . "[status_is_closed] = 0, REMOVEFILTERS('Date'))", '#,0', 'Changes not yet closed, whatever the date filter.'],
    ['Changes', 'Change success %', "DIVIDE(CALCULATE(COUNTROWS($C), $C" . "[pir_was_successful] = 1), CALCULATE(COUNTROWS($C), NOT ISBLANK($C" . "[pir_was_successful])))", '0%', 'Of the changes with a post-implementation review, the share that were successful.'],
    ['Changes', 'Changes next 14 days', "CALCULATE(COUNTROWS($C), $C" . "[work_start_utc] >= NOW(), $C" . "[work_start_utc] < NOW() + 14, $C" . "[status_is_closed] = 0, REMOVEFILTERS('Date'))", '#,0', 'Open changes whose work starts in the next 14 days.'],
    ['Changes', 'Needing CAB', "CALCULATE(COUNTROWS($C), $C" . "[cab_required] = 1, $C" . "[status_is_closed] = 0, REMOVEFILTERS('Date'))", '#,0', 'Open changes that need the change advisory board.'],
    ['Problems', 'Problems', "COUNTROWS($P)", '#,0', 'Problems raised in the period.'],
    ['Problems', 'Open problems', "CALCULATE(COUNTROWS($P), $P" . "[status_is_closed] = 0, REMOVEFILTERS('Date'))", '#,0', 'Problems not yet closed.'],
    ['Problems', 'Known errors', "CALCULATE(COUNTROWS($P), $P" . "[status_is_closed] = 0, $P" . "[is_known_error] = 1, REMOVEFILTERS('Date'))", '#,0', 'Open problems recorded as known errors.'],
    ['Problems', 'Tickets on open problems', "CALCULATE(SUM($P" . "[linked_ticket_count]), $P" . "[status_is_closed] = 0, REMOVEFILTERS('Date'))", '#,0', 'Tickets linked to the problems still open.'],
    ['Assets', 'Assets in use', "CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0)", '#,0', 'Assets whose status is not a retired one.'],
    ['Assets', 'Warranty ending in 90 days', "CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0, $A" . "[warranty_expiry] >= TODAY(), $A" . "[warranty_expiry] <= TODAY() + 90)", '#,0', 'Assets in use whose warranty ends in the next 90 days.'],
    ['Assets', 'Out of warranty', "CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0, $A" . "[warranty_expiry] < TODAY(), NOT ISBLANK($A" . "[warranty_expiry]))", '#,0', 'Assets in use whose warranty has ended.'],
    ['Assets', 'Not seen for 30 days', "CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0, $A" . "[last_seen_utc] < NOW() - 30, NOT ISBLANK($A" . "[last_seen_utc]))", '#,0', 'Assets in use that inventory has not seen for 30 days (only assets it has seen at least once).'],
    ['Assets', 'Unassigned', "CALCULATE(COUNTROWS($A), $A" . "[status_is_retired] = 0, $A" . "[assigned_people] = 0)", '#,0', 'Assets in use assigned to nobody.'],
    ['Assets', 'Asset spend', "SUM($A" . "[purchase_cost])", '#,0', 'What the assets cost, as recorded on each, in your own currency.'],
];
$mt = "/// The report's numbers. Each has its rule in its description.\ntable Metrics\n\tlineageTag: " . pbGuid('table:Metrics') . "\n\n";
foreach ($measures as [$folder, $name, $dax, $fmt, $about]) {
    $mt .= "\t/// $about\n\tmeasure " . tq($name) . " = $dax\n\t\tformatString: $fmt\n\t\tdisplayFolder: $folder\n\t\tlineageTag: " . pbGuid("measure:$name") . "\n\n";
    // TRAP: a card shows "(Blank)" for nothing, and "+ 0" in the measure itself makes charts and
    // tables keep every empty category and row. So the measure stays blank, and each card shows a
    // hidden text twin: "0" for an empty count, "-" for an empty percentage or average.
    $empty = $fmt === '#,0' ? '0' : '-';
    $mt .= "\t/// What the card shows for " . $name . ".\n\tmeasure " . tq("$name (card)") . " = IF(ISBLANK([" . str_replace(']', ']]', $name) . "]), \"$empty\", FORMAT([" . str_replace(']', ']]', $name) . "], \"" . str_replace('"', '""', $fmt) . "\"))\n"
         . "\t\tisHidden\n\t\tdisplayFolder: Cards\n\t\tlineageTag: " . pbGuid("measure:$name (card)") . "\n\n";
}
$mt .= "\tcolumn Metric\n\t\tdataType: string\n\t\tisHidden\n\t\tlineageTag: " . pbGuid('col:Metrics.x') . "\n\t\tsummarizeBy: none\n\t\tsourceColumn: [Metric]\n\n"
     . "\tpartition Metrics = calculated\n\t\tmode: import\n\t\tsource = ROW(\"Metric\", BLANK())\n";
$files['FreeITSM.SemanticModel/definition/tables/Metrics.tmdl'] = $mt;

// Relationships: Date to each view's created date (tickets' closed date inactive, used by the
// closed measures), Company to every view.
$rels = [
    ['reporting_tickets.created_date', 'Date.Date', true],
    ['reporting_tickets.closed_date', 'Date.Date', false],
    ['reporting_changes.created_date', 'Date.Date', true],
    ['reporting_problems.created_date', 'Date.Date', true],
];
foreach (array_keys(reportingViews()) as $view) $rels[] = ["$view.company_id", 'Company.company_id', true];
$rt = '';
foreach ($rels as [$from, $to, $active]) {
    $rt .= "relationship " . pbGuid("rel:$from") . "\n" . ($active ? '' : "\tisActive: false\n")
         . "\tfromColumn: " . implode('.', array_map('tq', explode('.', $from))) . "\n\ttoColumn: " . implode('.', array_map('tq', explode('.', $to))) . "\n\n";
}
$files['FreeITSM.SemanticModel/definition/relationships.tmdl'] = $rt;

$files['FreeITSM.SemanticModel/definition/model.tmdl'] = "model Model\n\tculture: en-GB\n\tdefaultPowerBIDataSourceVersion: powerBI_V3\n\tsourceQueryCulture: en-GB\n"
    . "\tdataAccessOptions\n\t\tlegacyRedirects\n\t\treturnErrorValuesAsNull\n\n"
    . "annotation __PBI_TimeIntelligenceEnabled = 0\n\n"
    . "annotation PBI_QueryOrder = " . json_encode(array_merge(array_column($params, 0), array_keys(reportingViews()))) . "\n\n"
    . implode('', array_map(function ($t) { return "ref table " . tq($t) . "\n"; }, array_merge(array_keys(reportingViews()), ['Date', 'Company', 'Metrics'])))
    . "\nref cultureInfo en-GB\n";
$files['FreeITSM.SemanticModel/definition/database.tmdl'] = "database\n\tcompatibilityLevel: 1606\n";
$files['FreeITSM.SemanticModel/definition/cultures/en-GB.tmdl'] = "cultureInfo en-GB\n";
$files['FreeITSM.SemanticModel/definition.pbism'] = pbJson(['version' => '4.2', 'settings' => (object)[]]);
$files['FreeITSM.SemanticModel/.platform'] = pbJson([
    '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/gitIntegration/platformProperties/2.0.0/schema.json',
    'metadata' => ['type' => 'SemanticModel', 'displayName' => 'FreeITSM'],
    'config' => ['version' => '2.0', 'logicalId' => pbGuid('semanticmodel')],
]);

// ---------------------------------------------------------------------------
// The report: pages of visuals
// ---------------------------------------------------------------------------

function fCol(string $t, string $c): array { return ['Column' => ['Expression' => ['SourceRef' => ['Entity' => $t]], 'Property' => $c]]; }
function fMeasure(string $m): array { return ['Measure' => ['Expression' => ['SourceRef' => ['Entity' => 'Metrics']], 'Property' => $m]]; }
function proj(array $f, string $ref, string $native, bool $active = false): array
{
    $p = ['field' => $f, 'queryRef' => $ref, 'nativeQueryRef' => $native];
    if ($active) $p['active'] = true;
    return $p;
}
function pCol(string $t, string $c): array { return proj(fCol($t, $c), "$t.$c", $c, true); }
function pMeasure(string $m): array { return proj(fMeasure($m), "Metrics.$m", $m); }
function lit(string $v): array { return ['expr' => ['Literal' => ['Value' => $v]]]; }
function titled(string $title): array
{
    return ['title' => [['properties' => ['show' => lit('true'), 'text' => lit("'" . str_replace("'", "''", $title) . "'")]]],
            'subTitle' => [['properties' => ['show' => lit('false')]]]];
}

/**
 * One visual. $roles maps a role (Category, Y, Values, Series) to projections.
 * $sort: ['measure' => name] (descending) or ['column' => [table, col]] (ascending).
 */
function visual(string $page, string $key, string $type, array $pos, array $roles, string $title = '', array $sort = [], array $objects = []): array
{
    $name = pbId("$page:$key");
    $qs = [];
    foreach ($roles as $role => $projs) $qs[$role] = ['projections' => $projs];
    $vis = ['visualType' => $type];
    if ($qs) $vis['query'] = ['queryState' => $qs];
    if (isset($sort['measure'])) {
        $vis['query']['sortDefinition'] = ['sort' => [['field' => fMeasure($sort['measure']), 'direction' => empty($sort['asc']) ? 'Descending' : 'Ascending']], 'isDefaultSort' => true];
    } elseif (isset($sort['column'])) {
        $vis['query']['sortDefinition'] = ['sort' => [['field' => fCol($sort['column'][0], $sort['column'][1]), 'direction' => 'Ascending']], 'isDefaultSort' => true];
    }
    if ($objects) $vis['objects'] = $objects;
    if ($title !== '') $vis['visualContainerObjects'] = titled($title);
    if ($type !== 'textbox' && $type !== 'slicer') $vis['drillFilterOtherVisuals'] = true;
    return [$name, [
        '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/item/report/definition/visualContainer/2.16.0/schema.json',
        'name' => $name,
        'position' => ['x' => $pos[0], 'y' => $pos[1], 'z' => $pos[4] ?? 0, 'height' => $pos[3], 'width' => $pos[2], 'tabOrder' => $pos[4] ?? 0],
        'visual' => $vis,
    ]];
}
function textbox(string $page, string $key, array $pos, string $text, string $size = '20pt', string $sub = ''): array
{
    $paras = [['textRuns' => [['value' => $text, 'textStyle' => ['fontWeight' => 'bold', 'fontSize' => $size]]]]];
    if ($sub !== '') $paras[] = ['textRuns' => [['value' => $sub, 'textStyle' => ['fontSize' => '10pt']]]];
    return visual($page, $key, 'textbox', $pos, [], '', [], ['general' => [['properties' => ['paragraphs' => $paras]]]]);
}
function card(string $page, string $m, array $pos): array
{
    // A shorter label where the measure's name does not fit a card.
    $short = ['Changes next 14 days' => 'Next 14 days', 'Tickets on open problems' => 'Tickets on problems', 'Warranty ending in 90 days' => 'Warranty ends 90 days'];
    $p = pMeasure("$m (card)");
    $p['displayName'] = $short[$m] ?? $m;   // the card's label: the measure's own name
    return visual($page, "card:$m", 'card', $pos, ['Values' => [$p]]);
}
function chart(string $page, string $type, array $pos, array $cat, string $m, string $title, bool $byValue = true): array
{
    return visual($page, "$type:" . implode('.', $cat) . ":$m", $type, $pos, ['Category' => [pCol($cat[0], $cat[1])], 'Y' => [pMeasure($m)]], $title,
        $byValue ? ['measure' => $m] : ['column' => $cat]);
}
function slicer(string $page, array $col, array $pos, string $title): array
{
    $objects = $col[0] === 'Date' ? [] : ['data' => [['properties' => ['mode' => lit("'Dropdown'")]]]];
    return visual($page, 'slicer:' . implode('.', $col), 'slicer', $pos, ['Values' => [pCol($col[0], $col[1])]], $title, [], $objects);
}
function table(string $page, string $key, array $pos, array $cols, array $measures, string $title, array $sort = []): array
{
    // TRAP: no "active" on a table's columns - it is for a chart's category axis, and on a
    // tableEx it breaks the table ("An error occurred while rendering") and drops the measure,
    // so every row shows (found 25 Dec 2026).
    $p = array_map(function ($c) {
        $pr = proj(fCol($c[0], $c[1]), "$c[0].$c[1]", $c[1]);
        $pr['displayName'] = ucfirst(str_replace('_', ' ', $c[1]));   // "Ticket number", not ticket_number
        return $pr;
    }, $cols);
    foreach ($measures as $m) $p[] = pMeasure($m);
    // No Total row: adding up ticket numbers and ages means nothing.
    return visual($page, "table:$key", 'tableEx', $pos, ['Values' => $p], $title, $sort ?: ['measure' => $measures[0]],
        ['total' => [['properties' => ['totals' => lit('false')]]]]);
}

/** The header, the two slicers and a row of cards: the same top on every page. */
function pageTop(string $page, string $title, string $sub, array $cards, bool $dated = true): array
{
    $v = [textbox($page, 'title', [24, 12, 860, 84], $title, '22pt', $sub)];
    if ($dated) $v[] = slicer($page, ['Date', 'Date'], [900, 10, 400, 92], 'Period (opened)');
    $v[] = slicer($page, ['Company', 'Company'], [1316, 10, 260, 92], 'Company');
    $n = count($cards); $w = (1552 - ($n - 1) * 12) / $n;
    foreach ($cards as $i => $m) $v[] = card($page, $m, [24 + $i * ($w + 12), 114, $w, 112]);
    return $v;
}

$pages = [];
$pages['Overview'] = array_merge(
    pageTop('Overview', 'Service desk overview', 'FreeITSM reporting views - times are UTC', ['Open tickets', 'Tickets', 'Closed tickets', 'Avg hours to close', 'First-time fix %', 'Open problems', 'Change success %', 'Assets in use']),
    [chart('Overview', 'lineChart', [24, 240, 775, 312], ['Date', 'Month'], 'Tickets', 'Tickets opened per month', false),
     chart('Overview', 'clusteredBarChart', [812, 240, 375, 312], [$T, 'status'], 'Open tickets', 'Open tickets by status'),
     chart('Overview', 'clusteredBarChart', [1200, 240, 375, 312], [$T, 'priority'], 'Open tickets', 'Open tickets by priority'),
     chart('Overview', 'clusteredColumnChart', [24, 565, 500, 312], [$T, 'Age band'], 'Open tickets', 'Age of the open backlog', false),
     chart('Overview', 'clusteredBarChart', [538, 565, 512, 312], [$T, 'team'], 'Open tickets', 'Open tickets by team'),
     chart('Overview', 'donutChart', [1062, 565, 512, 312], [$C, 'status'], 'Open changes', 'Open changes by status')]
);
$pages['Tickets'] = array_merge(
    pageTop('Tickets', 'Tickets', 'Opened and closed in the period; open counts are as of now', ['Tickets', 'Closed tickets', 'Avg hours to close', 'Median hours to close', 'First-time fix %', 'Open over 30 days']),
    [chart('Tickets', 'clusteredColumnChart', [24, 240, 775, 300], ['Date', 'Month'], 'Tickets', 'Opened per month', false),
     chart('Tickets', 'clusteredBarChart', [812, 240, 375, 300], [$T, 'category'], 'Tickets', 'By category'),
     chart('Tickets', 'clusteredBarChart', [1200, 240, 375, 300], [$T, 'origin'], 'Tickets', 'How they came in'),
     chart('Tickets', 'clusteredBarChart', [24, 552, 375, 325], [$T, 'owner_name'], 'Open tickets', 'Open tickets by owner'),
     chart('Tickets', 'clusteredBarChart', [412, 552, 375, 325], [$T, 'company_name'], 'Tickets', 'By company'),
     table('Tickets', 'open', [800, 552, 775, 325], [[$T, 'ticket_number'], [$T, 'subject'], [$T, 'status'], [$T, 'priority'], [$T, 'owner_name']], ['Age (days)'], 'Open tickets, oldest first')]
);
$pages['Changes and problems'] = array_merge(
    pageTop('Changes and problems', 'Changes and problems', 'Changes raised in the period; open counts are as of now', ['Changes', 'Open changes', 'Change success %', 'Changes next 14 days', 'Needing CAB', 'Open problems', 'Known errors', 'Tickets on open problems']),
    [chart('Changes and problems', 'clusteredColumnChart', [24, 240, 775, 312], ['Date', 'Month'], 'Changes', 'Changes raised per month', false),
     chart('Changes and problems', 'clusteredBarChart', [812, 240, 375, 312], [$C, 'change_type'], 'Changes', 'By type'),
     chart('Changes and problems', 'donutChart', [1200, 240, 375, 312], [$C, 'risk_level'], 'Changes', 'By risk level'),
     chart('Changes and problems', 'clusteredBarChart', [24, 565, 500, 312], [$P, 'priority'], 'Open problems', 'Open problems by priority'),
     table('Changes and problems', 'problems', [538, 565, 1038, 312], [[$P, 'problem_number'], [$P, 'title'], [$P, 'priority'], [$P, 'status']], ['Tickets on open problems'], 'Open problems and the tickets on them')]
);
$pages['Assets'] = array_merge(
    pageTop('Assets', 'Assets', 'The estate as it is now', ['Assets in use', 'Warranty ending in 90 days', 'Out of warranty', 'Not seen for 30 days', 'Unassigned', 'Asset spend'], false),
    [chart('Assets', 'clusteredBarChart', [24, 240, 500, 312], [$A, 'asset_type'], 'Assets in use', 'In use, by type'),
     chart('Assets', 'donutChart', [538, 240, 500, 312], [$A, 'Warranty state'], 'Assets in use', 'Warranty'),
     chart('Assets', 'clusteredBarChart', [1050, 240, 525, 312], [$A, 'location'], 'Assets in use', 'In use, by location'),
     chart('Assets', 'clusteredColumnChart', [24, 565, 500, 312], [$A, 'Purchase year'], 'Asset spend', 'Spend by purchase year', false),
     table('Assets', 'warranty', [538, 565, 1038, 312], [[$A, 'asset_tag'], [$A, 'hostname'], [$A, 'asset_type'], [$A, 'model'], [$A, 'location'], [$A, 'warranty_expiry']], ['Warranty days left'], 'Warranties ending in the next 90 days', ['measure' => 'Warranty days left', 'asc' => true])]
);

$order = [];
foreach ($pages as $display => $visuals) {
    $pid = pbId("page:$display");
    $order[] = $pid;
    $files["FreeITSM.Report/definition/pages/$pid/page.json"] = pbJson([
        '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/item/report/definition/page/2.2.0/schema.json',
        'name' => $pid, 'displayName' => $display, 'displayOption' => 'FitToPage', 'height' => 900, 'width' => 1600,
    ]);
    foreach ($visuals as [$vid, $json]) $files["FreeITSM.Report/definition/pages/$pid/visuals/$vid/visual.json"] = pbJson($json);
}
$files['FreeITSM.Report/definition/pages/pages.json'] = pbJson([
    '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/item/report/definition/pagesMetadata/1.1.0/schema.json',
    'pageOrder' => $order, 'activePageName' => $order[0],
]);
$files['FreeITSM.Report/definition/version.json'] = pbJson([
    '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/item/report/definition/versionMetadata/1.0.0/schema.json', 'version' => '2.0.0']);
$files['FreeITSM.Report/definition/report.json'] = pbJson([
    '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/item/report/definition/report/3.5.0/schema.json',
    'themeCollection' => ['baseTheme' => ['name' => 'Fluent2-CY26SU12', 'reportVersionAtImport' => ['visual' => '2.16.0', 'report' => '3.5.0', 'page' => '2.4.0'], 'type' => 'SharedResources']],
    'resourcePackages' => [['name' => 'SharedResources', 'type' => 'SharedResources', 'items' => [['name' => 'Fluent2-CY26SU12', 'path' => 'BaseThemes/Fluent2-CY26SU12.json', 'type' => 'BaseTheme']]]],
    'settings' => ['useStylableVisualContainerHeader' => true, 'exportDataMode' => 'AllowSummarized', 'defaultDrillFilterOtherVisuals' => true,
                   'allowChangeFilterTypes' => true, 'useEnhancedTooltips' => true, 'useDefaultAggregateDisplayName' => true],
]);
$files['FreeITSM.Report/definition.pbir'] = pbJson(['version' => '4.0', 'datasetReference' => ['byPath' => ['path' => '../FreeITSM.SemanticModel']]]);
$files['FreeITSM.Report/.platform'] = pbJson([
    '$schema' => 'https://developer.microsoft.com/json-schemas/fabric/gitIntegration/platformProperties/2.0.0/schema.json',
    'metadata' => ['type' => 'Report', 'displayName' => 'FreeITSM'],
    'config' => ['version' => '2.0', 'logicalId' => pbGuid('report')],
]);
$files['FreeITSM.pbip'] = pbJson(['version' => '1.0', 'artifacts' => [['report' => ['path' => 'FreeITSM.Report']]], 'settings' => ['enableAutoRecovery' => true]]);
$files['.gitignore'] = "**/.pbi/localSettings.json\n**/.pbi/cache.abf\n";
// The base theme Power BI ships (copied once from a project Power BI Desktop saved).
$theme = __DIR__ . '/../database/powerbi/theme/Fluent2-CY26SU12.json';
if (!is_file($theme)) { fwrite(STDERR, "Missing $theme\n"); exit(2); }
$files['FreeITSM.Report/StaticResources/SharedResources/BaseThemes/Fluent2-CY26SU12.json'] = file_get_contents($theme);

// ---------------------------------------------------------------------------
// Write, or check
// ---------------------------------------------------------------------------
$diff = [];
foreach ($files as $rel => $content) {
    $path = "$root/$rel";
    $old = is_file($path) ? file_get_contents($path) : null;
    if ($old === $content) continue;
    $diff[] = $rel;
    if (!$check) {
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);
    }
}
// Files no longer generated (a page or visual removed) are stale.
if (is_dir("$root/FreeITSM.Report/definition/pages")) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/FreeITSM.Report/definition/pages", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1);
        if (!isset($files[$rel])) { $diff[] = "$rel (stale)"; if (!$check) unlink($f->getPathname()); }
    }
}
if ($check) {
    if ($diff) { fwrite(STDERR, "The Power BI project is not what the generator writes:\n  " . implode("\n  ", $diff) . "\nRun: php scripts/gen_powerbi_template.php\n"); exit(1); }
    echo "Power BI project in step (" . count($files) . " files).\n";
    exit(0);
}
echo "wrote " . count($diff) . " of " . count($files) . " files to database/powerbi/FreeITSM\n";
