<?php
/**
 * API: the purchase order assistant (7.0.0 stage 4, discussion #559) - the screens' endpoint.
 *
 * POST action=fill { text, currency?, company_id? }
 *      Fill from a document: the text the person's BROWSER read from a supplier's PDF (pdf.js)
 *      or pasted - never a PDF; FreeITSM does not parse PDFs on the server. Answers with a
 *      proposal the form shows for the person to tick (PurchaseOrderAssistant::interpret()).
 *
 * Ask AI on a PO (slice 4c):
 * GET  ?po_id=N            the conversation (this person's, or the PO's shared one), the sense
 *                          checks, whether AI is set up and whether they may change the PO
 * POST {action, po_id, ...}
 *      open                opening the panel: a greeting with the sense checks, a catch-up, or nothing
 *      send   {text}       a message; the answer may carry proposals
 *      apply  {message_id, items:[i,...]}   apply the ticked proposals, as the caller
 *      dismiss {message_id, items:[i,...]}
 *      clear               start again
 *      draft_email {to?}   a draft of the Send dialog's message to the supplier (slice 4d)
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
I18n::initFromSession();   // the sense checks and the assistant answer in the analyst's language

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
$poId = (int)($_GET['po_id'] ?? $in['po_id'] ?? 0);
/** A provider problem in words the panel can show: not set up, or the provider's own error. */
$aiFail = function (RuntimeException $e) use ($ok) {
    if ($e instanceof PDOException) throw $e;
    if ($e->getMessage() === 'not_configured') $ok(['ai_error' => 'not_configured']);
    error_log('purchase order assistant: ' . $e->getMessage());
    $ok(['ai_error' => 'unreachable', 'detail' => mb_substr($e->getMessage(), 0, 300)]);
};

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $po = PurchaseOrdersService::get($conn, $ctx, $poId);   // throws when the person cannot see it
        $ready = PurchaseOrderAssistant::chatReady($conn);
        $thread = $ready ? PurchaseOrderAssistant::thread($conn, $poId, $ctx->actorId, false) : null;
        $ok([
            'ready'      => $ready,
            'ai_ready'   => PurchaseOrderAssistant::ready($conn),
            'can_set_up' => analystHasCapability($conn, $ctx->actorId, Cap::PURCHASE_ORDERS_AI),
            'can_change' => PurchaseOrderAssistant::canChange($conn, $ctx),
            'shared'     => PurchaseOrderAssistant::shared($conn),
            'checks'     => PurchaseOrderAssistant::checks($conn, $ctx, $po),
            'messages'   => $thread ? PurchaseOrderAssistant::messages($conn, (int)$thread['id']) : [],
            'remembers'  => $thread && !empty($thread['summary']),
        ]);
    }
    csrfRequireWriteMethod();
    switch ($action) {
        case 'open':
            try { $ok(PurchaseOrderAssistant::open($conn, $ctx, $poId)); } catch (RuntimeException $e) { $aiFail($e); }
            break;
        case 'send':
            try { $ok(PurchaseOrderAssistant::turn($conn, $ctx, $poId, 'chat', (string)($in['text'] ?? ''))); } catch (RuntimeException $e) { $aiFail($e); }
            break;
        case 'apply':
        case 'dismiss':
            $props = PurchaseOrderAssistant::apply($conn, $ctx, $poId, (int)($in['message_id'] ?? 0), (array)($in['items'] ?? []), $action === 'dismiss');
            $ok(['proposals' => $props, 'checks' => PurchaseOrderAssistant::checks($conn, $ctx, PurchaseOrdersService::get($conn, $ctx, $poId))]);
        case 'clear':
            PurchaseOrderAssistant::clear($conn, $ctx, $poId);
            $ok();
        case 'draft_email':
            try { $ok(['text' => PurchaseOrderAssistant::draftEmail($conn, $ctx, $poId, (string)($in['to'] ?? ''))]); } catch (RuntimeException $e) { $aiFail($e); }
            break;
        case 'fill':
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
