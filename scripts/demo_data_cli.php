<?php
/**
 * Import demo data from the command line - every module, the bonus packs and the
 * virtualisation demo - for an unattended install (a hosted demo, a Docker image, a test
 * server) that has no browser to click System -> Demo Data with.
 *
 *   php scripts/demo_data_cli.php                     what is imported now (changes nothing)
 *   php scripts/demo_data_cli.php --all               preview what --all --apply would import
 *   php scripts/demo_data_cli.php --all --apply       import everything that is not there yet
 *   php scripts/demo_data_cli.php --module=core,tickets --apply   import (or replace) these
 *   add --json for a machine-readable summary on stdout, --quiet for the exit code only
 *
 * Exit codes: 0 success (or nothing to do), 1 an import failed, 2 bad arguments,
 * 3 cannot reach the database or the schema is not verified yet.
 *
 * Typical deploy script:
 *   php scripts/db_verify_cli.php --apply --quiet && php scripts/demo_data_cli.php --all --apply
 *
 * PREVIEW IS THE DEFAULT, as with db_verify_cli.php: importing takes an explicit --apply,
 * so a typo or a line copied from a wiki page cannot change an installation.
 *
 * --all is IDEMPOTENT: modules whose demo data is already there are skipped, so running it
 * on every deploy is safe. It does not replace what is there because it cannot: re-importing
 * Core while Tickets' demo data points at it is refused (foreign keys stay on - see
 * includes/demo_import.php). To refresh one module, name it with --module.
 *
 * It uses exactly the importer the Import buttons use (includes/demo_import.php), so every
 * row it makes is stamped is_demo = 1 and a later import removes those rows and nothing
 * else. Demo data adds four analysts whose password is demo1234 - right for a demo site,
 * wrong for a live one.
 *
 * SECURITY
 * --------
 * CLI ONLY, refused outright over HTTP (the guard below is the first statement, and
 * tests/web-exposure-guard.php fails the build without it). scripts/.htaccess, web.config
 * and the nginx sample also deny the whole folder. Running it already needs a shell account
 * on the server, and anyone with that can reach the database directly, so it grants nothing
 * new. No token, no web endpoint: there is nothing on the internet to attack.
 *
 * @wiki Unattended-Install
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is command-line only.\n");
}

// Anything PHP wants to say goes to stderr, so --json output stays machine-readable.
ini_set('display_errors', 'stderr');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/demo_import.php';
require_once __DIR__ . '/../includes/demo_virtualisation.php';

const VIRT = 'virtualisation';

$args = array_slice($argv, 1);
$opt = ['apply' => false, 'all' => false, 'json' => false, 'quiet' => false, 'modules' => []];
foreach ($args as $a) {
    if ($a === '--apply') { $opt['apply'] = true; }
    elseif ($a === '--all') { $opt['all'] = true; }
    elseif ($a === '--json') { $opt['json'] = true; }
    elseif ($a === '--quiet') { $opt['quiet'] = true; }
    elseif ($a === '--list' || $a === '--preview') { /* the default; accepted so the safe spelling never errors */ }
    elseif (strpos($a, '--module=') === 0) {
        $opt['modules'] = array_values(array_filter(array_map('trim', explode(',', substr($a, 9)))));
    }
    elseif ($a === '--help' || $a === '-h') {
        fwrite(STDOUT, "Usage: php scripts/demo_data_cli.php [--all | --module=a,b] [--apply] [--json] [--quiet]\n"
            . "Known modules: " . implode(', ', array_merge(demoImportOrder(), [VIRT])) . "\n");
        exit(0);
    }
    else {
        fwrite(STDERR, "Unknown option: $a (try --help)\n");
        exit(2);
    }
}
if ($opt['all'] && $opt['modules']) {
    fwrite(STDERR, "Use --all or --module, not both.\n");
    exit(2);
}
$known = array_merge(demoImportOrder(), [VIRT]);
foreach ($opt['modules'] as $m) {
    if (!in_array($m, $known, true)) {
        fwrite(STDERR, "Unknown module: $m\nKnown modules: " . implode(', ', $known) . "\n");
        exit(2);
    }
}

/** Prints a line unless --quiet or --json (which keep stdout clean for a machine). */
function say(array $opt, string $line): void {
    if (!$opt['quiet'] && !$opt['json']) { fwrite(STDOUT, $line . "\n"); }
}

try {
    $conn = connectToDatabase();
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // The schema must be verified first: demo rows need the is_demo columns.
    $conn->query("SELECT is_demo FROM analysts LIMIT 1");
} catch (Throwable $e) {
    fwrite(STDERR, "The database is not ready: " . $e->getMessage() . "\n"
        . "Run php scripts/db_verify_cli.php --apply first.\n");
    exit(3);
}

/** How much demo data a module has now (rows; for virtualisation, VMs + CIs + assets). */
function demoPresent(PDO $conn, string $module): int {
    if ($module === VIRT) {
        try {
            $c = demoVirtStatus($conn);
            return (int)array_sum(array_map('intval', $c));
        } catch (Throwable $e) {
            return 0;
        }
    }
    return demoRowCount($conn, $module);
}

// What is there now.
$status = [];
foreach ($known as $m) { $status[$m] = demoPresent($conn, $m); }

// What to do. --all skips what is already there; --module replaces it, as the button does.
$plan = [];
if ($opt['all']) {
    foreach ($known as $m) { if ($status[$m] === 0) { $plan[] = $m; } }
} elseif ($opt['modules']) {
    foreach ($known as $m) { if (in_array($m, $opt['modules'], true)) { $plan[] = $m; } }  // always in a safe order
}

if (!$opt['all'] && !$opt['modules']) {
    say($opt, "Demo data on this installation:");
    foreach ($known as $m) {
        say($opt, sprintf("  %-18s %s", $m, $status[$m] ? $status[$m] . ' rows' : '-'));
    }
    say($opt, "\nImport everything that is missing: php scripts/demo_data_cli.php --all --apply");
    if ($opt['json']) { echo json_encode(['success' => true, 'present' => $status], JSON_PRETTY_PRINT), "\n"; }
    exit(0);
}

if (!$opt['apply']) {
    say($opt, $plan ? "Would import, in this order:" : "Nothing to import - all of it is already there.");
    foreach ($plan as $m) {
        say($opt, "  " . $m . ($status[$m] ? ' (replaces ' . $status[$m] . ' demo rows)' : ''));
    }
    if ($opt['all']) {
        $skipped = array_values(array_diff($known, $plan));
        if ($skipped) { say($opt, "Already there, left as it is: " . implode(', ', $skipped)); }
    }
    say($opt, "\nPreview only - nothing was changed. Re-run with --apply to import.");
    if ($opt['json']) { echo json_encode(['success' => true, 'preview' => true, 'plan' => $plan, 'present' => $status], JSON_PRETTY_PRINT), "\n"; }
    exit(0);
}

// Import. The first failure stops the run: later modules may depend on it.
$results = [];
$failed = null;
foreach ($plan as $m) {
    try {
        if ($m === VIRT) {
            // Built through the real ingest services, which want an actor; a script is the system.
            $counts = demoVirtImport($conn, ActorContext::system('Demo data (command line)'));
            $total = (int)array_sum(array_map('intval', $counts));
        } else {
            $total = demoImportModule($conn, $m)['total'];
        }
        $results[$m] = $total;
        say($opt, sprintf("  %-18s imported %d rows", $m, $total));
    } catch (Throwable $e) {
        $failed = ['module' => $m, 'error' => $e->getMessage()];
        fwrite(STDERR, "  $m FAILED: " . $e->getMessage() . "\n");
        break;
    }
}

if ($opt['json']) {
    echo json_encode(['success' => $failed === null, 'imported' => $results, 'failed' => $failed], JSON_PRETTY_PRINT), "\n";
} elseif (!$failed) {
    say($opt, $plan ? "\nDone. Demo analysts sign in with the password demo1234 - fine for a demo site, never for a live one."
                    : "Nothing to import - all of it is already there.");
}
exit($failed ? 1 : 0);
