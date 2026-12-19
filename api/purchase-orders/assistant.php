<?php
/**
 * API: the purchase order assistant (7.0.0 stage 4, discussion #559) - the screens' endpoint.
 *
 * POST action=fill { text, currency?, company_id? }
 *      Fill from a document: the text the person's BROWSER read from a supplier's PDF (pdf.js)
 *      or pasted - never a PDF; FreeITSM does not parse PDFs on the server. Answers with a
 *      proposal the form shows for the person to tick (PurchaseOrderAssistant::interpret()).
 *
 * Everything is checked in includes/services/purchase_order_assistant.php - this file only translates.
 *
 * @wiki Purchase-Orders-Stage-4-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/purchase_order_assistant.php';

$in = $_POST;
if (empty($in) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
$action = (string)($_GET['action'] ?? $in['action'] ?? '');
header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('purchase-orders');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ctx = ActorContext::fromSession($conn);
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };

try {
    switch ($action) {
        case 'fill':
            csrfRequireWriteMethod();
            $tid = (int)($in['company_id'] ?? 0) ?: getActiveTenantId($conn, (int)$_SESSION['analyst_id']);
            $ok(['proposal' => PurchaseOrderAssistant::fillFromText($conn, $ctx, (string)($in['text'] ?? ''), $tid ?: null, (string)($in['currency'] ?? ''))]);
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('purchase order assistant: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
