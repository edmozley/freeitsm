<?php
/**
 * API: one contract, with its supplier or customer, owner, status, payment schedule and
 * cost centre.
 *
 * A customer contract for a company the analyst cannot see is answered as "not found",
 * like one that does not exist (contractVisibilitySql).
 *
 * @input  id  the contract
 * @output {success, contract} - contract carries party_label and multi_company (show the company only when there is a choice)
 * @wiki Customer-Contracts-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/contract_party.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('contracts');

try {
    $id = $_GET['id'] ?? null;
    if (!$id) {
        throw new Exception('ID is required');
    }

    $conn = connectToDatabase();
    [$partyCols, $partyJoins] = contractPartySql($conn, 'c');
    [$ownCols, $ownJoins] = contractOwnerSql($conn, 'c');
    require_once '../../includes/cost_centre_assign.php';
    $ownCols .= costCentreSelectSql($conn, 'contracts', 'c');   // GH #160
    require_once '../../includes/record_locations.php';
    $ownCols .= recordLocationReady($conn, 'contracts') ? ', c.location_id' : ', NULL AS location_id';   // GH #311
    [$visSql, $visParams] = contractVisibilitySql($conn, (int)$_SESSION['analyst_id'], 'c');
    // GH #570: the term and notice period the notice date is worked out from.
    require_once '../../includes/contracts/notice.php';
    if (contractNoticeReady($conn)) $ownCols .= ', c.term_type, c.renewal_months, c.notice_amount, c.notice_unit, c.notice_end_of, c.notice_date_override';

    // #601: the supplier's customer number for us, read from the supplier (never stored on the contract).
    require_once '../../includes/tenancy.php';
    $custNoCol = tenancyColumnExists($conn, 'suppliers', 'customer_number') ? 's.customer_number' : 'NULL';
    $sql = "SELECT c.id, c.contract_number, c.title, c.description, c.supplier_id, c.contract_owner_id,
                   c.contract_status_id, cs.name AS contract_status_name,
                   c.contract_start, c.contract_end, c.notice_period_days, c.notice_date,
                   c.contract_value, c.currency,
                   c.payment_schedule_id, ps.name AS payment_schedule_name,
                   c.cost_centre, c.dms_link,
                   c.terms_status, c.personal_data_transferred, c.dpia_required, c.dpia_completed_date, c.dpia_dms_link,
                   c.is_active, c.created_datetime,
                   s.legal_name AS supplier_name, s.trading_name AS supplier_trading_name,
                   $custNoCol AS supplier_customer_number,
                   a.full_name AS owner_name
                   $partyCols$ownCols
            FROM contracts c
            LEFT JOIN suppliers s ON c.supplier_id = s.id
            LEFT JOIN analysts a ON c.contract_owner_id = a.id
            LEFT JOIN contract_statuses cs ON c.contract_status_id = cs.id
            LEFT JOIN payment_schedules ps ON c.payment_schedule_id = ps.id
            $partyJoins
            $ownJoins
            WHERE c.id = ?$visSql";

    // A customer contract the analyst may not see is "not found", like one that does not exist.
    require_once '../../includes/tenancy.php';
    $multiCompany = isMultiTenant($conn);
    $stmt = $conn->prepare($sql);
    $stmt->execute(array_merge([$id], $visParams));
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$contract) {
        throw new Exception('Contract not found');
    }

    $contract['is_active'] = (bool)$contract['is_active'];
    $contract['party_label'] = contractPartyLabel($contract);
    // GH #311: the site it covers, as its full path.
    $contract['location_id']   = !empty($contract['location_id']) ? (int)$contract['location_id'] : null;
    $ctTen = $conn->prepare("SELECT tenant_id FROM contracts WHERE id = ?");
    $ctTen->execute([(int)$contract['id']]);
    $ctTenant = $ctTen->fetchColumn();
    $contract['location_path'] = recordLocationPath($conn, $contract['location_id'], $ctTenant !== false && $ctTenant !== null ? (int)$ctTenant : null);
    $contract['multi_company'] = $multiCompany;   // the view shows the company only when there is a choice
    // GH #569: DPA / TOMs as they apply (the supplier's unless the contract has its own),
    // the transfers, what is still open, and the contract's own values for the edit form.
    require_once '../../includes/contracts/data_protection.php';
    $contract['data_protection'] = contractDpForContract($conn, $id);
    // GH #570: the saved terms and, worked out from them, the termination date and last day.
    $contract['notice'] = contractNoticeDetail($conn, $contract);
    if ($contract['notice'] !== null) {
        // Stage 2: the decision and notice sent; only someone who can change contracts records them.
        $contract['notice']['decision'] = contractNoticeDecisionOf($conn, (int)$id);
        $contract['notice']['can_record'] = analystCanWriteModule($conn, (int)$_SESSION['analyst_id'], 'contracts');
        // Stage 3: the terms that ended when it rolled forward, newest first.
        $contract['notice']['earlier_terms'] = contractNoticeCyclesOf($conn, (int)$id);
    }
    foreach (['term_type', 'renewal_months', 'notice_amount', 'notice_unit', 'notice_end_of', 'notice_date_override'] as $k) unset($contract[$k]);

    echo json_encode(['success' => true, 'contract' => $contract]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
