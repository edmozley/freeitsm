<?php
/**
 * API Endpoint: Get software licences list
 * Returns all licences with application names and publisher info
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/software.php';   // termReady()

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('software');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];

    // GH #577: the contract each licence is under - its label only when this analyst can
    // see that contract (a hidden one reads as "a contract you cannot see": id, no label).
    $contractCols = '';
    $contractArgs = [];
    if (SoftwareService::contractLinkReady($conn)) {
        require_once '../../includes/contract_party.php';
        [$kVis, $contractArgs] = contractVisibilitySql($conn, $analystId, 'k');
        $contractCols = ", l.contract_id,
                (SELECT CONCAT(k.contract_number, ' - ', k.title) FROM contracts k WHERE k.id = l.contract_id$kVis) AS contract_label";
    }

    $sql = "SELECT
                l.id,
                l.app_id,
                a.display_name AS app_name,
                a.publisher AS app_publisher,
                l.licence_type,
                " . (SoftwareService::termReady($conn) ? "l.licence_term" : "NULL AS licence_term") . ",
                l.licence_key,
                l.quantity,
                DATE_FORMAT(l.renewal_date, '%Y-%m-%d') AS renewal_date,
                l.notice_period_days,
                l.portal_url,
                l.cost,
                l.currency,
                DATE_FORMAT(l.purchase_date, '%Y-%m-%d') AS purchase_date,
                l.vendor_contact,
                l.notes,
                l.status,
                l.created_by,
                an.full_name AS created_by_name,
                DATE_FORMAT(l.created_at, '%Y-%m-%d %H:%i:%s') AS created_at,
                DATE_FORMAT(l.updated_at, '%Y-%m-%d %H:%i:%s') AS updated_at
                $contractCols
            FROM software_licences l
            INNER JOIN software_inventory_apps a ON l.app_id = a.id
            LEFT JOIN analysts an ON l.created_by = an.id";

    // Watchtower's Software card links here (discussion #388): ?expiring=N is an
    // Active licence renewing between today and today + N days, ?notice=N one whose
    // notice period STARTS in that window (renewal_date minus notice_period_days -
    // the notice date is not stored). The SAME conditions as the card in
    // includes/watchtower_queries.php, so the list shows what the card counted.
    require_once '../../includes/timezone.php';
    $today = naive_today_sql();
    $where = [];
    $days = (int)($_GET['expiring'] ?? 0);
    if ($days >= 1 && $days <= 366) {
        $where[] = "l.status = 'Active' AND l.renewal_date IS NOT NULL
                    AND l.renewal_date BETWEEN {$today} AND DATE_ADD({$today}, INTERVAL $days DAY)";
    }
    $days = (int)($_GET['notice'] ?? 0);
    if ($days >= 1 && $days <= 366) {
        $where[] = "l.status = 'Active' AND l.renewal_date IS NOT NULL
                    AND l.notice_period_days IS NOT NULL AND l.notice_period_days > 0
                    AND DATE_SUB(l.renewal_date, INTERVAL l.notice_period_days DAY)
                        BETWEEN {$today} AND DATE_ADD({$today}, INTERVAL $days DAY)";
    }
    // GH #577: the licences under one contract (the contract page's Licences section).
    $byContract = (int)($_GET['contract_id'] ?? 0);
    if ($byContract > 0 && $contractCols !== '') $where[] = 'l.contract_id = ' . $byContract;
    if ($where) $sql .= " WHERE " . implode(' AND ', $where);
    $sql .= " ORDER BY a.display_name ASC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($contractArgs);   // the contract label's visibility filter (GH #577)
    $licences = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // GH #437: seats in use, for "22 of 25 used". null before Database Verification.
    require_once '../../includes/services/software_seats.php';
    $seatsReady = SoftwareSeats::ready($conn);
    $used = $seatsReady ? SoftwareSeats::used($conn, array_column($licences, 'id')) : [];
    foreach ($licences as &$l) { $l['seats_used'] = $seatsReady ? ($used[(int)$l['id']] ?? 0) : null; }
    unset($l);

    // GH #577: ?with=contracts - the contracts this analyst can see, for the licence form's
    // picker. Only for someone who can open Contracts; null otherwise (the field is hidden).
    $contracts = null;
    if ($contractCols !== '' && ($_GET['with'] ?? '') === 'contracts' && analystCanAccessModule($conn, $analystId, 'contracts')) {
        [$kVis2, $kArgs2] = contractVisibilitySql($conn, $analystId, 'k');
        $cs = $conn->prepare("SELECT k.id, CONCAT(k.contract_number, ' - ', k.title) AS label FROM contracts k WHERE 1 = 1$kVis2 ORDER BY k.contract_number, k.title");
        $cs->execute($kArgs2);
        $contracts = array_map(fn($r) => ['id' => (int)$r['id'], 'label' => (string)$r['label']], $cs->fetchAll(PDO::FETCH_ASSOC));
    }

    echo json_encode([
        'success' => true,
        'licences' => $licences,
        'contracts' => $contracts,
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
