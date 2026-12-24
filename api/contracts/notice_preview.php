<?php
/**
 * API: works out a contract's last day to give notice from the terms on the edit form,
 * before it is saved (GH #570) - the form's live preview.
 *
 * The arithmetic is contractNoticeCalc() (includes/contracts/notice.php), the same function
 * the save uses, so the preview and the stored date can never disagree. Reads nothing and
 * writes nothing: it only works out dates from what it is given.
 *
 * @input  term_type, renewal_months, notice_amount, notice_unit, notice_end_of, contract_end (Y-m-d)
 * @output {success, calc} - calc is null when there is not enough to work it out
 * @wiki Contracts-Notice-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/contracts/notice.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('contracts');

try {
    $in = [];
    foreach (['term_type', 'renewal_months', 'notice_amount', 'notice_unit', 'notice_end_of', 'contract_end'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') $in[$k] = (string)$_GET[$k];
    }
    contractNoticeValidate($in);   // an unknown term or unit is a 422-style error, not a guess
    if (isset($in['contract_end']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['contract_end'])) unset($in['contract_end']);
    echo json_encode(['success' => true, 'calc' => contractNoticeCalc($in)]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('notice_preview: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not work out the notice date.']);
}
