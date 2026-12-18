<?php
/**
 * Builds database/demo-data/wiki.json - the System Wiki's demo data - from FreeITSM's own code.
 *
 *   php scripts/build_wiki_demo.php
 *
 * The System Wiki is filled by a scan of the code (system-wiki/scanner/Scan-Codebase.ps1), which
 * is a Windows PowerShell script - it cannot run on Linux, in Docker or on a hosted install, so
 * those would show an empty Wiki. The demo pack is therefore a SNAPSHOT of a real scan of a slice
 * of the code (the files listed below), recorded the way the scanner records it: relative paths
 * with '/', file type PHP or JS, functions and classes, the functions a file calls, the tables it
 * reads and writes (SELECT, JOIN, INSERT, UPDATE, DELETE, CREATE) and what it includes. Everything
 * in it is true of the code it was built from; run this again when that code changes.
 *
 * Command line only - it reads the code tree and writes one JSON file.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$files = [
    'includes/numbering_engine.php', 'includes/demo_import.php', 'includes/demo_data.php',
    'includes/services/purchase_orders.php', 'includes/services/problems.php',
    'includes/files/managed.php', 'includes/files/acl.php', 'includes/warroom.php',
    'api/purchase-orders/po.php', 'api/purchase-orders/settings.php',
    'purchase-orders/index.php', 'purchase-orders/view.php', 'purchase-orders/edit.php', 'purchase-orders/help.php',
    'purchase-orders/settings/index.php', 'purchase-orders/settings/manifest.php', 'purchase-orders/includes/header.php',
    'assets/js/purchase-orders.js', 'assets/js/purchase-orders-settings.js',
    'scripts/demo_data_cli.php', 'scripts/db_verify_cli.php', 'scripts/build_wiki_demo.php',
];
foreach (glob($root . '/api/problems/*.php') as $f) $files[] = 'api/problems/' . basename($f);
foreach (glob($root . '/api/wiki/*.php') as $f) $files[] = 'api/wiki/' . basename($f);
$files = array_values(array_filter(array_unique($files), fn($f) => is_file("$root/$f")));

/** The first docblock or comment at the top of a file, as plain text (the scanner's description). */
function wdDocblock(string $src): ?string {
    if (!preg_match('#/\*\*?(.*?)\*/#s', $src, $m)) return null;
    $t = trim(preg_replace('/^\s*\*\s?/m', '', $m[1]));
    $t = trim(preg_split('/\n\s*\n/', $t)[0]);   // the first paragraph
    return $t === '' ? null : mb_substr($t, 0, 2000);
}

$out = ['_note' => 'System Wiki demo: a snapshot of a real scan of part of FreeITSM\'s own code, built by scripts/build_wiki_demo.php. The scanner is PowerShell (Windows only), so this is how a Linux, Docker or hosted install gets a Wiki to look at.',
    'tier1' => ['wiki_scan_runs' => []], 'tier2' => ['wiki_files' => []],
    'tier3' => ['wiki_functions' => [], 'wiki_classes' => [], 'wiki_function_calls' => [], 'wiki_db_references' => [], 'wiki_dependencies' => []]];
// Real table names, from the schema - so the word after FROM in a comment ("from each") is not a table.
preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)`/', file_get_contents($root . '/database/freeitsm.sql'), $tm);
$knownTables = array_flip($tm[1]);
$defined = [];   // function names defined in the snapshot, so calls point at something the Wiki can open
$parsed = [];
foreach ($files as $i => $rel) {
    $src = file_get_contents("$root/$rel");
    $ref = 'f' . $i;
    $isPhp = str_ends_with($rel, '.php');
    $folder = str_contains($rel, '/') ? substr($rel, 0, strrpos($rel, '/')) : '';
    $out['tier2']['wiki_files'][] = ['_ref' => $ref, 'scan_id' => '@wiki_scan_runs.snapshot', 'file_path' => $rel, 'file_name' => basename($rel),
        'folder_path' => $folder, 'file_type' => $isPhp ? 'PHP' : 'JS', 'file_size_bytes' => strlen($src),
        'line_count' => substr_count($src, "\n") + 1, 'last_modified' => '__RELATIVE_DATE:-1d__', 'description' => wdDocblock($src)];
    $parsed[$rel] = [$ref, $src, $isPhp];
    $lineOf = fn(int $pos) => substr_count($src, "\n", 0, $pos) + 1;

    if ($isPhp) {
        // Functions and classes, from PHP's own tokenizer: names, lines, parameters, visibility.
        $tok = token_get_all($src);
        $class = null; $classDepth = -1; $depth = 0; $mods = [];
        for ($k = 0, $n = count($tok); $k < $n; $k++) {
            $t = $tok[$k];
            if ($t === '{') { $depth++; continue; }
            if ($t === '}') { $depth--; if ($class !== null && $depth === $classDepth) $class = null; continue; }
            if (!is_array($t)) continue;
            if (in_array($t[0], [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC], true)) { $mods[] = strtolower($t[1]); continue; }
            if (in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT], true)) {
                for ($j = $k + 1; $j < $n && (!is_array($tok[$j]) || $tok[$j][0] !== T_STRING); $j++) { if ($tok[$j] === '{' || $tok[$j] === '(') break; }
                if ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_STRING) {
                    $class = $tok[$j][1]; $classDepth = $depth;
                    $tail = '';
                    for ($q = $j + 1; $q < $n && $tok[$q] !== '{'; $q++) $tail .= is_array($tok[$q]) ? $tok[$q][1] : $tok[$q];
                    preg_match('/extends\s+([\w\\\\]+)/', $tail, $ex); preg_match('/implements\s+([\w\\\\,\s]+)/', $tail, $im);
                    $out['tier3']['wiki_classes'][] = ['file_id' => "@wiki_files.$ref", 'class_name' => $class, 'line_number' => $t[2],
                        'extends_class' => $ex[1] ?? null, 'implements_interfaces' => isset($im[1]) ? trim(preg_replace('/\s+/', ' ', $im[1])) : null];
                }
                $mods = []; continue;
            }
            if ($t[0] === T_FUNCTION) {
                for ($j = $k + 1; $j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE; $j++);
                if ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_STRING) {
                    $name = $tok[$j][1]; $params = ''; $p = $j + 1; $pd = 0;
                    for (; $p < $n; $p++) { $x = $tok[$p]; $s = is_array($x) ? $x[1] : $x; if ($s === '(') { $pd++; if ($pd === 1) continue; } if ($s === ')') { $pd--; if ($pd === 0) break; } if ($pd > 0) $params .= $s; }
                    $vis = array_values(array_intersect($mods, ['public', 'private', 'protected']))[0] ?? null;
                    $out['tier3']['wiki_functions'][] = ['file_id' => "@wiki_files.$ref", 'function_name' => $name, 'line_number' => $t[2],
                        'parameters' => trim(preg_replace('/\s+/', ' ', $params)), 'class_name' => $class, 'visibility' => $vis, 'is_static' => in_array('static', $mods, true) ? 1 : 0];
                    $defined[strtolower($name)] = $name;
                }
                $mods = []; continue;
            }
            if (!in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ABSTRACT, T_FINAL, defined('T_READONLY') ? T_READONLY : -1], true)) $mods = [];
        }
        // Includes, as the scanner matches them.
        if (preg_match_all('/(require_once|require|include_once|include)\s*\(?\s*(?:__DIR__\s*\.\s*)?[\'"]([^\'"]+)[\'"]/', $src, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $x => $type) {
                $target = $m[2][$x][0];
                $out['tier3']['wiki_dependencies'][] = ['file_id' => "@wiki_files.$ref", 'dependency_type' => $type[0], 'target_path' => $target, 'line_number' => $lineOf($type[1]), '_resolve' => [$folder, $target]];
            }
        }
    } else {
        if (preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)/', $src, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $x => $nm) {
                $out['tier3']['wiki_functions'][] = ['file_id' => "@wiki_files.$ref", 'function_name' => $nm[0], 'line_number' => $lineOf($nm[1]), 'parameters' => trim($m[2][$x][0])];
                $defined[strtolower($nm[0])] = $nm[0];
            }
        }
        if (preg_match_all('/fetch\s*\(\s*(?:\w+\s*\+\s*)?[\'"]([^\'"]+)[\'"]/', $src, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $x) $out['tier3']['wiki_dependencies'][] = ['file_id' => "@wiki_files.$ref", 'dependency_type' => 'fetch', 'target_path' => $x[0], 'line_number' => $lineOf($x[1])];
        }
    }
    // Tables read and written, by the scanner's patterns.
    $seen = [];
    foreach (['/\bFROM\s+`?(\w+)`?/i' => 'SELECT', '/\bJOIN\s+`?(\w+)`?/i' => 'JOIN', '/\bINSERT\s+INTO\s+`?(\w+)`?/i' => 'INSERT',
              '/\bUPDATE\s+`?(\w+)`?\s+SET\b/i' => 'UPDATE', '/\bDELETE\s+FROM\s+`?(\w+)`?/i' => 'DELETE', '/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i' => 'CREATE'] as $re => $type) {
        if (!preg_match_all($re, $src, $m, PREG_OFFSET_CAPTURE)) continue;
        foreach ($m[1] as $x) {
            $tbl = $x[0];
            if (!isset($knownTables[$tbl])) continue;
            $key = "$type.$tbl";
            if (isset($seen[$key])) continue;   // one row per table and kind, at its first use
            $seen[$key] = true;
            $out['tier3']['wiki_db_references'][] = ['file_id' => "@wiki_files.$ref", 'table_name' => $tbl, 'reference_type' => $type, 'line_number' => $lineOf($x[1])];
        }
    }
}
// Calls: each file's calls to functions defined in the snapshot, once per name, at the first call.
foreach ($parsed as $rel => [$ref, $src, $isPhp]) {
    if (!preg_match_all('/(?<![\w$>:])(\w+)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) continue;
    $seen = [];
    foreach ($m[1] as $x) {
        $k = strtolower($x[0]);
        if (!isset($defined[$k]) || isset($seen[$k])) continue;
        $before = substr($src, max(0, $x[1] - 9), 9);
        if (preg_match('/function\s*$/', $before)) continue;   // its own definition
        $seen[$k] = true;
        $out['tier3']['wiki_function_calls'][] = ['file_id' => "@wiki_files.$ref", 'function_name' => $defined[$k], 'line_number' => substr_count($src, "\n", 0, $x[1]) + 1];
    }
}
// An include that points at another file in the snapshot is linked to it, as the scanner's resolve step does.
$byPath = [];
foreach ($parsed as $rel => [$ref]) $byPath[$rel] = $ref;
foreach ($out['tier3']['wiki_dependencies'] as &$d) {
    if (isset($d['_resolve'])) {
        [$folder, $target] = $d['_resolve'];
        $parts = [];
        foreach (explode('/', ($folder !== '' ? $folder . '/' : '') . ltrim($target, '/')) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') { array_pop($parts); continue; }
            $parts[] = $seg;
        }
        $abs = implode('/', $parts);
        if (isset($byPath[$abs])) $d['resolved_file_id'] = '@wiki_files.' . $byPath[$abs];
        unset($d['_resolve']);
    }
}
unset($d);
$out['tier1']['wiki_scan_runs'][] = ['_ref' => 'snapshot', 'started_at' => '__RELATIVE_DATE:-1d__', 'completed_at' => '__RELATIVE_DATE:-1d__',
    'status' => 'completed', 'files_scanned' => count($files), 'functions_found' => count($out['tier3']['wiki_functions']),
    'classes_found' => count($out['tier3']['wiki_classes']), 'scanned_by' => 'Demo snapshot'];
file_put_contents($root . '/database/demo-data/wiki.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
printf("wiki.json: %d files, %d functions, %d classes, %d calls, %d table references, %d dependencies\n", count($files),
    count($out['tier3']['wiki_functions']), count($out['tier3']['wiki_classes']), count($out['tier3']['wiki_function_calls']),
    count($out['tier3']['wiki_db_references']), count($out['tier3']['wiki_dependencies']));
