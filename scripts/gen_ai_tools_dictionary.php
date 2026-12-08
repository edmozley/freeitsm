<?php
/* 🔴 COMMAND LINE ONLY - see scripts/.htaccess. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The AI tools dictionary: every tool an AI can call in FreeITSM, by module.
 *
 *   php scripts/gen_ai_tools_dictionary.php [path/to/freeitsm.wiki]
 *
 * Writes AI-Tools-Dictionary.md into the wiki folder (default: ../freeitsm.wiki
 * beside the app, else C:/Users/<you>/freeitsm.wiki). Read straight from the code -
 * mcpTools(), warbotTools() / mcpWarbotToolMap(), projectChatTools(),
 * cmdbAssistTools() and getModuleRegistry() - so it cannot drift from what the
 * AI is actually offered. Rerun it at each release, like the release notes page.
 *
 * Reads no database rows and calls no AI: tool DEFINITIONS only.
 */

chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/version.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/warbot/tools.php';
require_once 'includes/projects/assistant_chat.php';
require_once 'includes/cmdb/assistant.php';

$wiki = rtrim($argv[1] ?? '', '/\\');
if ($wiki === '') {
    foreach ([dirname(__DIR__, 2) . '/freeitsm.wiki', (getenv('USERPROFILE') ?: '') . '/freeitsm.wiki'] as $try) {
        if (is_dir($try)) { $wiki = $try; break; }
    }
}
if ($wiki === '' || !is_dir($wiki)) { fwrite(STDERR, "Wiki folder not found - pass it as the first argument.\n"); exit(1); }

// ---- the toolboxes ----------------------------------------------------------
$shared   = mcpTools();                       // MCP and Talk: name => definition
$roomMap  = mcpWarbotToolMap();               // the shared tools Warbot may also use
$warbot   = warbotTools();                    // Warbot's own list
$projects = projectChatTools();               // [ [name, description, schema], ... ]
$cmdb     = cmdbAssistTools();
$modules  = getModuleRegistry();

/** One line of a tool's description - the model's own text, first sentence kept whole. */
$what = function (string $d): string {
    $d = trim(preg_replace('/\s+/', ' ', $d));
    $d = str_replace(["\u{2014}", "\u{2013}"], '-', $d);   // house style: plain hyphens
    return str_replace('|', '\\|', $d);
};
/** Module key to a readable name. */
$modName = fn(string $k) => ['cmdb' => 'CMDB', 'lms' => 'LMS', 'other' => 'Other (several modules)'][$k] ?? ucwords(str_replace('-', ' ', $k));
/** A Warbot tool's module: its own key, else the shared map, else search_chat is the War Room's. */
$warbotModule = fn(string $name, array $t) => $t['module'] ?? ($roomMap[$name][0] ?? ($shared[$name]['module'] ?? ($name === 'search_chat' ? 'war-room' : '-')));

// ---- per module counts --------------------------------------------------------
$byModule = [];
foreach (array_keys($modules) as $m) $byModule[$m] = ['shared' => [], 'room' => [], 'assistant' => []];
// A tool that spans modules (global_search: 'module' => null) goes under 'other'.
$byModule['other'] = ['shared' => [], 'room' => [], 'assistant' => []];
// A tool with no single module may name the modules it answers about ('covers') - checklist_progress
// (checklists on tickets and tasks), find_diagram (both mappers) - so they are not counted as gaps.
foreach ($shared as $name => $t) foreach ($t['covers'] ?? [$t['module'] ?? 'other'] as $m) { $byModule[$m] ??= ['shared' => [], 'room' => [], 'assistant' => []]; if (!in_array($name, $byModule[$m]['shared'], true)) $byModule[$m]['shared'][] = $name; }
foreach ($warbot as $name => $t) $byModule[$warbotModule($name, $t)]['room'][] = $name;
foreach ($projects as $t) $byModule['projects']['assistant'][] = $t['name'];
foreach ($cmdb as $t)     $byModule['cmdb']['assistant'][] = $t['name'];

$isPropose = fn(string $n) => str_starts_with($n, 'propose_') || in_array($n, ['remember', 'forget'], true);

// ---- the page -------------------------------------------------------------------
$o = [];
$o[] = '# AI tools dictionary';
$o[] = '';
$o[] = '*Generated from the code by `scripts/gen_ai_tools_dictionary.php` on ' . gmdate('j F Y') . ' (FreeITSM ' . FREEITSM_VERSION . '). Do not edit by hand - rerun the script.*';
$o[] = '';
$o[] = 'Every question an AI can ask FreeITSM, module by module. A **tool** is one ready-made question FreeITSM knows how to answer safely - it checks who is asking and returns only what that person could see on screen. How the pieces fit together, and the rule for adding tools, is on [How AI fits together](How-AI-Fits-Together).';
$o[] = '';
$o[] = '| Toolbox | Who uses it | Tools |';
$o[] = '|---|---|---|';
$o[] = '| **Shared tools** (`mcpTools()`, `includes/mcp/tools.php`) | **MCP** (an outside AI, by API key) and **Talk** (voice, signed in) | ' . count($shared) . ' read-only |';
$o[] = '| **Room-safe tools** (`warbotTools()`, `includes/warbot/tools.php`) | **Warbot** in the War Room - answers everyone in a channel can read | ' . count($warbot) . ' read-only, ' . count(array_intersect_key($warbot, $shared)) . ' of them also shared |';
$o[] = '| **Projects assistant** (`projectChatTools()`, `includes/projects/assistant_chat.php`) | the Projects assistant only | ' . count(array_filter($projects, fn($t) => !$isPropose($t['name']))) . ' read, ' . count(array_filter($projects, fn($t) => $isPropose($t['name']))) . ' propose (a person applies them) |';
$o[] = '| **CMDB assistant** (`cmdbAssistTools()`, `includes/cmdb/assistant.php`) | the CMDB assistant only | ' . count(array_filter($cmdb, fn($t) => !$isPropose($t['name']))) . ' read, ' . count(array_filter($cmdb, fn($t) => $isPropose($t['name']))) . ' memory |';
$o[] = '';
$o[] = 'No tool changes a record. The assistants\' *propose* tools only suggest a change, which a person reviews and applies on the screen.';
$o[] = '';

// Coverage table: modules with nothing first.
$o[] = '## Coverage by module';
$o[] = '';
$o[] = 'Sorted so the gaps come first. **Shared** = MCP and Talk; **Room** = Warbot also; **Assistant** = only inside that module\'s own assistant.';
$o[] = '';
$o[] = '| Module | Shared tools | Room-safe | Assistant-only | |';
$o[] = '|---|---|---|---|---|';
$rows = $byModule;
unset($rows['other']);   // not a module: its tools are listed under Shared tools
uksort($rows, function ($a, $b) use ($rows) {
    $ca = count($rows[$a]['shared']); $cb = count($rows[$b]['shared']);
    return $ca === $cb ? strcmp($a, $b) : $ca <=> $cb;
});
$none = 0;
foreach ($rows as $m => $r) {
    $n = count($r['shared']);
    if ($n === 0) $none++;
    $flag = $n === 0 ? ($r['assistant'] ? 'only its own assistant' : ($r['room'] ? 'Warbot only' : '**none**')) : '';
    $o[] = '| ' . $modName($m) . ' | ' . ($n ?: '0') . ' | ' . (count($r['room']) ?: '-') . ' | ' . (count($r['assistant']) ?: '-') . ' | ' . $flag . ' |';
}
$o[] = '';
$o[] = '**' . $none . ' of ' . count($rows) . ' modules have no shared tool at all**, so MCP and Talk cannot answer anything about them.';
$o[] = '';
$o[] = 'Two gaps are deliberate: **War Room** stays out of MCP and Talk because its search covers private messages (see `mcpWarbotToolMap()`); **Wiki** is the old System Wiki module, due to be retired - the Engineering wiki that replaces it is searched by `search_wiki` (administrators only).';
$o[] = '';

// The shared tools.
$o[] = '## Shared tools (MCP and Talk)';
$o[] = '';
$o[] = 'Each is offered only to a caller with access to its module. **Per company** = scoped to the companies the caller can reach; **install-wide** = the same for everyone (a rota, the services list). **Key tick** = the API key needs that tick as well. **Sensitive** = it starts off for Talk and Warbot until allowed on [System -> AI tools](AI-Tools-Settings).';
$o[] = '';
$grouped = [];
foreach ($shared as $name => $t) $grouped[$t['module'] ?? 'other'][$name] = $t;
ksort($grouped);
foreach ($grouped as $m => $tools) {
    $o[] = '### ' . $modName($m);
    $o[] = '';
    $o[] = '| Tool | What it answers | Scope | Extra permission | Warbot |';
    $o[] = '|---|---|---|---|---|';
    foreach ($tools as $name => $t) {
        $extra = array_filter([$t['capability'] ?? null, !empty($t['feature']) ? 'feature: ' . $t['feature'] : null,
                               !empty($t['key_tick']) ? 'key tick: mcp.' . $t['key_tick'] : null, !empty($t['sensitive']) ? 'sensitive' : null]);
        $o[] = '| `' . $name . '` | ' . $what((string)($t['description'] ?? '')) . ' | ' . (!empty($t['company_safe']) ? 'install-wide' : 'per company')
             . ' | ' . ($extra ? implode(', ', array_map(fn($x) => '`' . $x . '`', $extra)) : '-') . ' | ' . (isset($warbot[$name]) ? 'yes' : '-') . ' |';
    }
    $o[] = '';
}

// Warbot-only tools.
$warbotOnly = array_diff(array_keys($warbot), array_keys($shared));
if ($warbotOnly) {
    $o[] = '## Warbot only';
    $o[] = '';
    $o[] = '| Tool | What it answers |';
    $o[] = '|---|---|';
    foreach ($warbotOnly as $name) $o[] = '| `' . $name . '` | ' . $what((string)($warbot[$name]['description'] ?? '')) . ' |';
    $o[] = '';
}

// The assistants' own toolboxes.
foreach ([['Projects assistant', $projects, 'projects'], ['CMDB assistant', $cmdb, 'cmdb']] as [$title, $list, $mod]) {
    $o[] = '## ' . $title . ' (its own toolbox)';
    $o[] = '';
    $o[] = '| Tool | Kind | What it does |';
    $o[] = '|---|---|---|';
    foreach ($list as $t) {
        $kind = str_starts_with($t['name'], 'propose_') ? 'propose' : (in_array($t['name'], ['remember', 'forget'], true) ? 'memory' : 'read');
        $o[] = '| `' . $t['name'] . '` | ' . $kind . ' | ' . $what((string)$t['description']) . ' |';
    }
    $o[] = '';
    $sharedHere = $byModule[$mod]['shared'];
    $o[] = $mod === 'projects' && $sharedHere
        ? '**Overlap:** the shared set also has ' . count($sharedHere) . ' Projects tools (' . implode(', ', array_map(fn($n) => '`' . $n . '`', $sharedHere)) . '). Since Wave 1 the assistant\'s `list_tasks`, `list_stages`, `list_raid` and `list_milestones` read through the same functions, keeping the ids its proposals need - see *Two untidy spots* on [How AI fits together](How-AI-Fits-Together).'
        : ($mod === 'cmdb' && $sharedHere
        ? '**Overlap:** the shared set also has ' . count($sharedHere) . ' CMDB tools (' . implode(', ', array_map(fn($n) => '`' . $n . '`', $sharedHere)) . '). Since Wave 2 the assistant read tools `list_classes`, `get_class`, `list_relationship_types`, `list_asset_types` and `list_objects` read through `CmdbService` (`classesFor()`, `classDetailFor()`, `relationshipTypes()`, `assetTypeNames()`, `objectNamesFor()`), the same service `ci_summary` reads - see *Two untidy spots* on [How AI fits together](How-AI-Fits-Together).'
        : ($sharedHere
        ? '**Overlap:** the shared set also has ' . count($sharedHere) . ' ' . $modName($mod) . ' tools (' . implode(', ', array_map(fn($n) => '`' . $n . '`', $sharedHere)) . '). The assistant\'s read tools and these answer much the same questions in two places - see *Two untidy spots* on [How AI fits together](How-AI-Fits-Together).'
        : '**Overlap:** none - nothing in the shared set covers ' . $modName($mod) . ' beyond what is listed above, so MCP and Talk cannot use what this assistant knows.'));
    $o[] = '';
}

$o[] = '## See also';
$o[] = '';
$o[] = '- [How AI fits together](How-AI-Fits-Together) - the rule: tools first, screens and voice are doors';
$o[] = '- [Talk](Talk) - the voice door';
$o[] = '';

file_put_contents($wiki . '/AI-Tools-Dictionary.md', implode("\n", $o));
echo "AI-Tools-Dictionary.md written: " . count($shared) . " shared, " . count($warbot) . " Warbot, " . count($projects) . " Projects, " . count($cmdb) . " CMDB tools; $none of " . count($rows) . " modules have no shared tool\n";
