<?php
/**
 * API: Purchase orders (7.0.0, discussion #559) - the screens' endpoint.
 *
 * Thin: every action checks module access (and Register / Delete where it changes
 * something), then calls PurchaseOrdersService, which checks everything else.
 *
 * GET  action=list (filters)        | dashboard | get&id | history&id | download&id&item
 *      action=lookups (statuses, settings, numbering lists, companies)
 *      action=suppliers&q | people&tenant_id&q | contracts&q | linked&type&entity_id
 *      action=requesters&q (people who can be a PO's Requested by - 7.0.0 stage 2)
 *      action=supplier_contacts&supplier_id (#603: a supplier's contacts, for the Other organisations dialog)
 * POST action=save (id?) | delete&id | link&id&type&ref | unlink&id&link_id | upload (multipart: id, file, original)
 *      action=add_supplier&name
 *      Approvals (7.0.0 stage 2): decide_approval&id&decision&typed_name&comment (anyone the
 *      step waits on - the service checks) | override_approval (an administrator) |
 *      send_approval&id&chain_id? | resubmit_approval&id&note | withdraw_approval&id&reason (Register)
 *      #603 part 1 (Register): main_contact&id&contact_id | party_save&id&party_id?&role_id&(supplier_id&contact_id | name&contact_*)
 *      | party_remove&id&party_id | party_to_supplier&id&party_id | own_to_supplier&id
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/purchase_orders.php';

// The body: a form post (uploads) or JSON. Read first - the action can be in either.
$in = $_POST;
if (empty($in) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
$action = (string)($_GET['action'] ?? $in['action'] ?? '');
if ($action !== 'download') header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('purchase-orders');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$analystId = (int)$_SESSION['analyst_id'];
$ctx = ActorContext::fromSession($conn);
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };

try {
    switch ($action) {
        case 'list':
            $ok(['items' => PurchaseOrdersService::list($conn, $ctx, $_GET)]);
        case 'party_summary':   // one organisation at a glance - the summary above the list when its name is clicked
            $ok(['summary' => PurchaseOrdersService::partySummary($conn, $ctx, array_filter(['supplier_id' => (int)($_GET['supplier_id'] ?? 0), 'customer_tenant_id' => (int)($_GET['customer_tenant_id'] ?? 0), 'party_name' => trim((string)($_GET['party_name'] ?? ''))]))]);
        case 'overview':        // 7.0.0: the Dashboard page - every PO at a glance (GH #614: or one cost centre's)
            $ok(['summary' => PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)($_GET['cost_centre_id'] ?? '')])]);
        case 'dashboard':
            $ok(PurchaseOrdersService::dashboard($conn, $ctx, ['cost_centre_id' => (string)($_GET['cost_centre_id'] ?? '')]));
        case 'by_cost_centre':  // GH #614: the Dashboard's By cost centre table
            $ok(PurchaseOrdersService::byCostCentre($conn, $ctx));
        case 'get':
            $ok(['po' => PurchaseOrdersService::get($conn, $ctx, (int)($_GET['id'] ?? 0)),
                 'can_register' => analystHasCapability($conn, $analystId, Cap::PURCHASE_ORDERS_REGISTER),
                 'can_delete' => analystHasCapability($conn, $analystId, Cap::PURCHASE_ORDERS_DELETE),
                 'complete_status' => PurchaseOrdersService::completeStatus($conn, (int)($_GET['id'] ?? 0)),   // GH #614: Complete, and where it goes
                 'approval' => PurchaseOrdersService::approval($conn, $ctx, (int)($_GET['id'] ?? 0)),
                 'send' => PurchaseOrdersService::supplierSendInfo($conn, (int)($_GET['id'] ?? 0)),   // 7.0.0 stage 3
                 'lines_make' => PurchaseOrdersService::linesReady($conn) && analystCanAccessModule($conn, $analystId, 'assets'),
                 'received_qty' => PurchaseOrdersService::linesReady($conn) && PurchaseOrdersService::settings($conn)['received_qty'],
                 // #603 part 1: the Contacts and Other organisations cards
                 'parties_ready' => PurchaseOrderParties::ready($conn), 'other_orgs' => PurchaseOrdersService::settings($conn)['other_orgs'],
                 'can_contracts' => analystCanAccessModule($conn, $analystId, 'contracts'),   // links to a supplier's page only for those who can open it
                 'org_roles' => PurchaseOrderParties::roles($conn, true),
                 // 7.0.0 stage 4: Ask AI on the PO - shown once an AI is set up for purchase orders
                 'ask_ai' => (function () use ($conn) { require_once '../../includes/services/purchase_order_assistant.php'; return PurchaseOrderAssistant::ready($conn) && PurchaseOrderAssistant::chatReady($conn); })()]);
        case 'history':
            $ok(['history' => PurchaseOrdersService::history($conn, $ctx, (int)($_GET['id'] ?? 0))]);
        case 'link_search':   // the Linked records card's search: records this person could link the PO to
            $ok(['items' => PurchaseOrdersService::linkSearch($conn, $ctx, (int)($_GET['id'] ?? 0), (string)($_GET['type'] ?? ''), (string)($_GET['q'] ?? ''))]);
        case 'linked':
            $ok(['items' => PurchaseOrdersService::linkedTo($conn, $analystId, (string)($_GET['type'] ?? ''), (int)($_GET['entity_id'] ?? 0))]);

        case 'lookups':
            $tenants = [];
            foreach (getAccessibleTenantIds($conn, $analystId) as $tid) {
                $st = $conn->prepare("SELECT id, name FROM tenants WHERE id = ?");
                $st->execute([$tid]);
                if ($t = $st->fetch(PDO::FETCH_ASSOC)) $tenants[] = ['id' => (int)$t['id'], 'name' => $t['name']];
            }
            $ok([
                'statuses' => PurchaseOrdersService::statuses($conn, true),
                'settings' => PurchaseOrdersService::settings($conn),
                'numbering_lists' => NumberingEngine::lists($conn, PurchaseOrdersService::numberingProfile(), true),
                'numbering_format_lists' => NumberingEngine::formatLists(NumberingEngine::config($conn, PurchaseOrdersService::numberingProfile())['parts']),
                'companies' => $tenants,
                'currencies' => Money::favourites(),
                'can_register' => analystHasCapability($conn, $analystId, Cap::PURCHASE_ORDERS_REGISTER),
                'categories' => PurchaseOrdersService::categories($conn, true),   // 7.0.0 stage 2
                'tax_rates' => PurchaseOrderTax::rates($conn, true),               // 7.0.0 stage 3 - empty = no tax shown; each says its companies
                'company_id' => getActiveTenantId($conn, $analystId),               // a new PO's company - the rates offered follow it
                'budgets_ready' => PurchaseOrderBudgets::ready($conn),             // 7.0.0 stage 3 - the form asks budgets.php?action=options
                'actual_ready' => PurchaseOrdersService::deliveryCostReady($conn), // 7.0.0 stage 3 - Actual cost on issued POs
                'assistant' => (function () use ($conn, $ctx) { require_once '../../includes/services/purchase_order_assistant.php'; return PurchaseOrderAssistant::availability($conn, $ctx); })(),   // 7.0.0 stage 4
                'stage2' => PurchaseOrdersService::stage2Ready($conn),
            ]);
        // 7.0.0 stage 3: a line into assets or stock - what the dialogs offer.
        case 'asset_choices':
            $p = PurchaseOrdersService::get($conn, $ctx, (int)($_GET['id'] ?? 0));
            $ok(PurchaseOrdersService::assetChoices($conn, $p['tenant_id']));
        case 'consumable_items':
            require_once '../../includes/services/consumables.php';
            $ok(['items' => ConsumablesService::listItems($conn, $ctx, ['q' => (string)($_GET['q'] ?? '')])]);
        case 'requesters':
            // 7.0.0 stage 2: who asked for it - a person this analyst can see, in any of their companies.
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)($_GET['q'] ?? ''))) . '%';
            // sub: the email (and, with several companies, the company) - two people can share a name.
            $multi = isMultiTenant($conn);
            $st = $conn->prepare("SELECT u.id, COALESCE(NULLIF(u.preferred_name, ''), u.display_name, u.email) AS name, u.email, t.name AS company FROM users u
                                    LEFT JOIN tenants t ON t.id = u.tenant_id
                                   WHERE u.is_active = 1 AND (u.display_name LIKE ? OR u.email LIKE ? OR u.preferred_name LIKE ?) ORDER BY name LIMIT 60");
            $st->execute([$q, $q, $q]);
            $items = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!analystCanAccessUser($conn, $analystId, (int)$r['id'])) continue;
                $items[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'sub' => implode(' - ', array_filter([(string)$r['email'], $multi ? (string)$r['company'] : '']))];
                if (count($items) >= 30) break;
            }
            $ok(['items' => $items]);
        case 'supplier_contacts':   // #603: a directory supplier's contacts - the Other organisations dialog picks one
            $ok(['items' => PurchaseOrderParties::contacts($conn, (int)($_GET['supplier_id'] ?? 0) ?: null)]);
        case 'supplier_match':   // a one-off organisation's name that is already a supplier - the form offers to use it
            $m = PurchaseOrdersService::matchSupplier($conn, (string)($_GET['q'] ?? ''));
            $ok(['match' => $m ? ['id' => $m['id'], 'name' => $m['name']] : null]);
        case 'suppliers':
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)($_GET['q'] ?? ''))) . '%';
            // #601: the supplier's customer number for us shows under its name, so the right
            // account is picked; it can be searched for too.
            require_once __DIR__ . '/../../includes/tenancy.php';
            require_once __DIR__ . '/../../includes/i18n.php';   // t() for the line under the name
            $custNo = tenancyColumnExists($conn, 'suppliers', 'customer_number');
            $st = $conn->prepare("SELECT id, COALESCE(NULLIF(trading_name, ''), legal_name) AS name" . ($custNo ? ', customer_number' : ', NULL AS customer_number') . " FROM suppliers
                                   WHERE is_active = 1 AND (legal_name LIKE ? OR trading_name LIKE ?" . ($custNo ? ' OR customer_number LIKE ?' : '') . ") ORDER BY name LIMIT 30");
            $st->execute($custNo ? [$q, $q, $q] : [$q, $q]);
            $ok(['items' => array_map(function ($r) {
                $n = trim((string)$r['customer_number']);
                return ['id' => (int)$r['id'], 'name' => $r['name'], 'sub' => $n !== '' ? t('purchase-orders.field.supplier_customer_number_sub', ['n' => $n]) : ''];
            }, $st->fetchAll(PDO::FETCH_ASSOC))]);
        case 'people':
            $tid = (int)($_GET['tenant_id'] ?? 0);
            if (!$tid || !analystCanAccessTenant($conn, $analystId, $tid)) $ok(['items' => []]);
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)($_GET['q'] ?? ''))) . '%';
            $st = $conn->prepare("SELECT id, COALESCE(NULLIF(preferred_name, ''), display_name, email) AS name, email FROM users
                                   WHERE tenant_id = ? AND (display_name LIKE ? OR email LIKE ? OR preferred_name LIKE ?) ORDER BY name LIMIT 30");
            $st->execute([$tid, $q, $q, $q]);
            $ok(['items' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'sub' => (string)$r['email']]; }, $st->fetchAll(PDO::FETCH_ASSOC))]);
        case 'contracts':
            require_once '../../includes/contract_party.php';
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)($_GET['q'] ?? ''))) . '%';
            $st = $conn->prepare("SELECT id, title FROM contracts WHERE title LIKE ? ORDER BY title LIMIT 60");
            $st->execute([$q]);
            $items = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (contractCanView($conn, $analystId, (int)$r['id'])) $items[] = ['id' => (int)$r['id'], 'name' => $r['title']];
                if (count($items) >= 30) break;
            }
            $ok(['items' => $items]);

        case 'download':
            $id = (int)($_GET['id'] ?? 0);
            $v = PurchaseOrdersService::documentVersion($conn, $ctx, $id, (int)($_GET['item'] ?? 0));
            require_once '../../includes/files/acl.php';
            require_once '../../includes/files/audit.php';
            require_once '../../includes/files/storage.php';
            $size = (int)$v['size_bytes'];
            while (ob_get_level()) ob_end_clean();
            // Discussion #603: ?inline=1 is the document opened in the shared viewer (FilesViewer,
            // a floating window) instead of downloaded. Same permission check (documentVersion),
            // audited as a view. Only the Files allowlist goes out as its own type - everything
            // else stays an attachment the viewer fetches and draws itself (Word, Excel, text).
            // TRAP: keep the sandbox CSP and nosniff - this URL can be opened directly.
            $inline = !empty($_GET['inline']);
            $begin = function () use ($conn, $analystId, $v, $size, $inline) {
                filesAudit($conn, $analystId, $inline ? 'view' : 'download', ['folder_id' => null, 'item_id' => (int)$v['item_id'], 'version_id' => (int)$v['id'], 'item_name' => $v['name']],
                           ['version' => (int)$v['version_no'], 'size' => $size, 'via' => 'purchase-orders']);
                $safe = str_replace(['"', "\r", "\n"], '', $v['name']) ?: 'file';
                if ($inline) {
                    require_once '../../includes/files/view_types.php';
                    $type = FILES_VIEW_INLINE_TYPES[strtolower((string)pathinfo($v['name'], PATHINFO_EXTENSION))] ?? null;
                    header('Content-Type: ' . ($type ?: 'application/octet-stream'));
                    header('Content-Disposition: ' . ($type ? 'inline' : 'attachment'));
                    header("Content-Security-Policy: sandbox; default-src 'none'; media-src 'self'; img-src 'self'");
                    header('Cache-Control: private, no-store');
                } else {
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . $safe . '"');
                }
                header('X-Content-Type-Options: nosniff');
                header('Content-Length: ' . $size);
            };
            $status = $size === 0 ? ($begin() ?? 0) : filesServeBytes($conn, $v, 0, $size - 1, $begin);
            if ($status === 404 || $status === 410 || $status === 503) { http_response_code($status === 503 ? 503 : 410); echo 'The stored copy of this file could not be read.'; }
            exit;
    }

    // Everything below changes data.
    csrfRequireWriteMethod();
    $id = (int)($in['id'] ?? 0);

    if ($action === 'delete') {
        requireCapabilityJson(Cap::PURCHASE_ORDERS_DELETE, $conn);
        PurchaseOrdersService::delete($conn, $ctx, $id);
        $ok();
    }
    // 7.0.0 stage 2: an approver decides with only the module - the step says who, and the
    // service checks it. The address is the connection's own (REMOTE_ADDR), never a header.
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if ($action === 'decide_approval') {
        $r = PurchaseOrdersService::decideApproval($conn, $ctx, $id, (string)($in['decision'] ?? ''), (string)($in['typed_name'] ?? ''), (string)($in['comment'] ?? ''), $ip);
        $ok(['result' => $r['result']]);
    }
    if ($action === 'override_approval') {
        $r = PurchaseOrdersService::overrideApproval($conn, $ctx, $id, (string)($in['decision'] ?? ''), (string)($in['typed_name'] ?? ''), (string)($in['reason'] ?? ''), $ip);
        $ok(['result' => $r['result']]);
    }
    requireCapabilityJson(Cap::PURCHASE_ORDERS_REGISTER, $conn);
    switch ($action) {
        case 'complete':   // GH #614: one click to Completed
            PurchaseOrdersService::complete($conn, $ctx, $id);
            $ok(['po' => PurchaseOrdersService::get($conn, $ctx, $id)]);
        case 'send_approval':
            $a = PurchaseOrdersService::sendForApproval($conn, $ctx, $id, (int)($in['chain_id'] ?? 0) ?: null);
            $ok(['status' => $a['status']]);
        case 'resubmit_approval':
            PurchaseOrdersService::resubmitApproval($conn, $ctx, $id, (string)($in['note'] ?? ''));
            $ok();
        case 'reopen_approval':   // slice 6: an approved PO, unlocked to change and send again
            PurchaseOrdersService::reopenApproval($conn, $ctx, $id, (string)($in['reason'] ?? ''));
            $ok();
        case 'save_approval_pdf':  // slice 6: the PDF copy the browser made from the signed record's own data
            $bytes = base64_decode(preg_replace('/\s+/', '', (string)($in['pdf_base64'] ?? '')), true);
            $ok(['item_id' => PurchaseOrdersService::saveApprovalPdf($conn, $ctx, $id, $bytes === false ? '' : $bytes)]);
        case 'send_to_supplier':   // 7.0.0 stage 3: the issued PO's PDF, made by the browser from the PO's own data
            $bytes = base64_decode(preg_replace('/\s+/', '', (string)($in['pdf_base64'] ?? '')), true);
            $ok(PurchaseOrdersService::sendToSupplier($conn, $ctx, $id, $bytes === false ? '' : $bytes, (string)($in['to'] ?? ''), (string)($in['message'] ?? '')));
        case 'assets_from_line':   // 7.0.0 stage 3
            $ok(['assets' => PurchaseOrdersService::assetsFromLine($conn, $ctx, $id, (int)($in['line_id'] ?? 0), (array)($in['units'] ?? []),
                                                                    (int)($in['asset_type_id'] ?? 0) ?: null, (int)($in['asset_status_id'] ?? 0) ?: null)]);
        case 'stock_from_line':
            $ok(PurchaseOrdersService::stockFromLine($conn, $ctx, $id, (int)($in['line_id'] ?? 0), (int)($in['item_id'] ?? 0), $in['quantity'] ?? 0));
        case 'receive_lines':
            $ok(PurchaseOrdersService::receiveLines($conn, $ctx, $id, (array)($in['received'] ?? []), !empty($in['mark_delivered'])));
        case 'remind_approval':
            $ok(['told' => PurchaseOrdersService::remindApproval($conn, $ctx, $id)]);
        case 'withdraw_approval':
            PurchaseOrdersService::withdrawApproval($conn, $ctx, $id, (string)($in['reason'] ?? ''));
            $ok();
        case 'save':
            $newId = PurchaseOrdersService::save($conn, $ctx, $in, $id ?: null);
            $ok(['id' => $newId, 'po' => PurchaseOrdersService::get($conn, $ctx, $newId)]);
        case 'link':
            // entity_id: the record picked from the search (link_search) - used as it is.
            $ok(['links' => PurchaseOrdersService::addLink($conn, $ctx, $id, (string)($in['type'] ?? ''), (string)($in['ref'] ?? ''), (int)($in['entity_id'] ?? 0) ?: null)]);
        case 'unlink':
            $ok(['links' => PurchaseOrdersService::removeLink($conn, $ctx, $id, (int)($in['link_id'] ?? 0))]);
        case 'upload':
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                throw new ServiceError('validation', 'upload_failed', 'Choose a file to upload.');
            }
            $ok(['documents' => PurchaseOrdersService::addDocument($conn, $ctx, $id, $f['tmp_name'], (string)$f['name'], !empty($in['original']))]);
        // #603 part 1: the supplier's contact for this PO, and the other organisations on it.
        case 'main_contact':
            PurchaseOrderParties::setMainContact($conn, $ctx, $id, (int)($in['contact_id'] ?? 0) ?: null);
            $ok(['po' => PurchaseOrdersService::get($conn, $ctx, $id)]);
        case 'party_save':
            $ok(['parties' => PurchaseOrderParties::save($conn, $ctx, $id, $in, (int)($in['party_id'] ?? 0) ?: null)]);
        case 'party_remove':
            $ok(['parties' => PurchaseOrderParties::remove($conn, $ctx, $id, (int)($in['party_id'] ?? 0))]);
        case 'party_to_supplier':   // Add to suppliers: a one-off organisation into the directory
            $ok(PurchaseOrderParties::toSupplier($conn, $ctx, $id, (int)($in['party_id'] ?? 0)));
        case 'own_to_supplier':     // ...and the PO's own one-off organisation
            $ok(PurchaseOrderParties::ownToSupplier($conn, $ctx, $id));
        case 'add_supplier':
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) throw new ServiceError('validation', 'invalid_field', 'Type the supplier\'s name.');
            $st = $conn->prepare("SELECT id FROM suppliers WHERE legal_name = ? OR trading_name = ? LIMIT 1");
            $st->execute([$name, $name]);
            $existing = $st->fetchColumn();
            if ($existing !== false) $ok(['id' => (int)$existing, 'name' => $name, 'existing' => true]);
            $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES (?, 1)")->execute([$name]);
            $ok(['id' => (int)$conn->lastInsertId(), 'name' => $name, 'existing' => false]);
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('purchase orders api: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
