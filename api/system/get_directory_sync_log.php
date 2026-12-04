<?php
/**
 * API: the directory sync log.
 *
 * GET ?provider_id=N            recent runs for a provider
 * GET ?run_id=N                 what one run did, person by person
 *     [&actions=create,update]  only these actions (or the older &action=create)
 *     [&q=text]                 name or username contains
 *     [&offset=N&limit=N]       a page of it (limit 1-1000, default 1000)
 *
 * The filtering and paging happen HERE, not in the browser. TRAP: the screen
 * once loaded the first 1,000 rows and filtered those, so on a 3,000-person
 * preview the rows sorted after the first 1,000 (updates, skips) could never be
 * seen even though their chips showed the right counts (issue #529). `total` is
 * how many rows match the filter, so the screen can say "Showing 500 of 2,966".
 *
 * "47 updated" is a number. This is the answer to "updated how, and who?" —
 * the only version anybody can act on, and the reason the entries table exists
 * alongside the counts.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    $conn = connectToDatabase();
    if (!analystIsAdmin($conn, (int)$_SESSION['analyst_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Administrator access required']);
        exit;
    }

    $runId = (int)($_GET['run_id'] ?? 0);

    if ($runId > 0) {
        $where = 'run_id = ?';
        $args  = [$runId];

        $known = ['error','conflict','deactivate','adopt','create','update','group_join','group_leave','skip','unchanged'];
        $raw   = (string)($_GET['actions'] ?? ($_GET['action'] ?? ''));
        // 'unchanged' is by far the biggest group on a healthy run and the least
        // interesting, so the UI leaves it out by default rather than making
        // somebody scroll past 400 rows that say nothing happened.
        if ($raw !== '' && $raw !== 'all') {
            $want = array_values(array_intersect($known, array_map('trim', explode(',', $raw))));
            if (!$want) {
                // Every filter switched off: nothing matches, which is an answer.
                $want = ['-none-'];
            }
            $where .= ' AND action IN (' . implode(',', array_fill(0, count($want), '?')) . ')';
            array_push($args, ...$want);
        }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where .= ' AND (display_name LIKE ? OR directory_username LIKE ?)';
            $args[] = $like;
            $args[] = $like;
        }
        $limit  = max(1, min(1000, (int)($_GET['limit'] ?? 1000)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));

        $stmt = $conn->prepare(
            "SELECT id, action, user_id, directory_username, display_name, detail, created_datetime
               FROM directory_sync_entries
              WHERE $where
              ORDER BY FIELD(action,'error','conflict','deactivate','adopt','create','update','group_join','group_leave','skip','unchanged'), id
              LIMIT $limit OFFSET $offset"
        );
        $stmt->execute($args);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $tot = $conn->prepare("SELECT COUNT(*) FROM directory_sync_entries WHERE $where");
        $tot->execute($args);

        $counts = $conn->prepare("SELECT action, COUNT(*) c FROM directory_sync_entries WHERE run_id = ? GROUP BY action");
        $counts->execute([$runId]);

        echo json_encode([
            'success'  => true,
            'entries'  => $entries,
            'total'    => (int)$tot->fetchColumn(),
            'offset'   => $offset,
            'by_action'=> $counts->fetchAll(PDO::FETCH_KEY_PAIR),
        ]);
        exit;
    }

    $pid  = (int)($_GET['provider_id'] ?? 0);
    $stmt = $conn->prepare(
        "SELECT r.*, a.full_name AS triggered_by
           FROM directory_sync_runs r
      LEFT JOIN analysts a ON a.id = r.triggered_by_analyst_id
          WHERE r.provider_id = ?
          ORDER BY r.id DESC
          LIMIT 25"
    );
    $stmt->execute([$pid]);
    echo json_encode(['success' => true, 'runs' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
