<?php
/**
 * API: rebuild the search index, one slice at a time (discussion #53).
 *
 * ⚠️ WHY IT IS CHUNKED
 * The rebuild is the one operation here that scales with the size of the
 * installation. On a small one it takes under a second; on years of tickets it
 * would run past max_execution_time and die halfway, leaving a partly-rebuilt
 * index and no way to tell how far it got. So the client calls this repeatedly:
 * each call indexes a slice and reports where it stopped, and the caller passes
 * that back.
 *
 * That also gives an honest progress bar for free, rather than a spinner that
 * cannot say whether anything is happening.
 *
 * STAGES (searchRebuildSlice() in includes/search/backfill.php): tickets, then
 * tasks, changes, problems, contracts and projects (Global Search), then a
 * final call for knowledge articles, the prune and the index version. Request
 * {stage, since_id}; the response says the next stage and since_id.
 *
 * A request with only since_ticket_id is an older copy of the System screen
 * still open in a browser: it gets the old protocol - ticket slices, and on the
 * last one everything else - so it can never loop.
 *
 * Rebuilding is always SAFE: every write is an upsert keyed on
 * (source_type, source_id), so a slice that runs twice updates in place.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/search/backfill.php';
require_once '../../includes/admin_api_guard.php';   // administrators only

header('Content-Type: application/json');

try {
    $in   = json_decode(file_get_contents('php://input'), true) ?: [];
    $conn = connectToDatabase();

    if (isset($in['stage'])) {
        echo json_encode(['success' => true] + searchRebuildSlice($conn, (string)$in['stage'], max(0, (int)($in['since_id'] ?? 0))));
        exit;
    }

    // The old protocol: tickets by since_ticket_id, the rest on the last slice.
    $res = searchRebuildSlice($conn, 'tickets', max(0, (int)($in['since_ticket_id'] ?? 0)));
    if ($res['stage'] !== 'tickets') {
        $rest = searchBackfillRun($conn, ['since_ticket_id' => PHP_INT_MAX, 'articles' => false, 'records' => true]);
        $res['indexed']['records'] = array_sum($rest['records']);
        $final = searchRebuildSlice($conn, 'final', 0);
        $res['indexed']['articles'] = $final['indexed']['articles'];
        $res['done'] = true;
    }
    echo json_encode(['success' => true] + $res);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
