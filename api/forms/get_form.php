<?php
/**
 * API: Get a single form with its fields
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');

$formId = (int)($_GET['id'] ?? 0);
if ($formId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Missing form ID']);
    exit;
}

try {
    $conn = connectToDatabase();

    $stmt = $conn->prepare(
        "SELECT f.id, f.title, f.description, f.is_active,
                f.created_by,  ca.full_name AS created_by_name,
                DATE_FORMAT(f.created_date,  '%Y-%m-%d %H:%i:%s') AS created_date,
                f.modified_by, ma.full_name AS modified_by_name,
                DATE_FORMAT(f.modified_date, '%Y-%m-%d %H:%i:%s') AS modified_date,
                f.parent_form_id, f.version_number,
                f.requires_approval, f.approver_id, f.submission_actions,
                (SELECT COUNT(*) FROM forms ch WHERE ch.parent_form_id = f.id) AS child_count
         FROM forms f
         LEFT JOIN analysts ca ON f.created_by  = ca.id
         LEFT JOIN analysts ma ON f.modified_by = ma.id
         WHERE f.id = ?"
    );
    $stmt->execute([$formId]);
    $form = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($form) {
        // is_leaf = true → editable (current version). Older snapshots
        // get is_leaf=false and the editor renders them read-only.
        $form['parent_form_id'] = $form['parent_form_id'] !== null ? (int)$form['parent_form_id'] : null;
        $form['version_number'] = (int)$form['version_number'];
        $form['is_leaf'] = ((int)$form['child_count']) === 0;
        unset($form['child_count']);

        // The approval gate, so the "what happens next" tab can say which of its
        // sections can actually fire on this form.
        $form['requires_approval'] = (int)($form['requires_approval'] ?? 0);
        $form['approver_id'] = $form['approver_id'] !== null ? (int)$form['approver_id'] : null;
        // Whether a portal request of this form waits for approval at all - a named
        // person, a team (GH #220) or steps / a chain (GH #160). One rule, the engine's.
        require_once __DIR__ . '/../../includes/catalogue_approvals.php';
        $full = $conn->prepare('SELECT * FROM forms WHERE id = ?');
        $full->execute([$formId]);
        $form['is_gated'] = catalogueFormIsGated($conn, $full->fetch(PDO::FETCH_ASSOC) ?: []);

        // #95 action lists. Decoded here so the editor never has to parse JSON
        // out of a string field. NULL stays null — the editor distinguishes
        // "never configured" from "deliberately empty" exactly as the service
        // does, and rendering an unconfigured section as an explicit empty list
        // would silently convert one into the other on the next save.
        $raw = $form['submission_actions'] ?? null;
        $decoded = ($raw === null || trim((string)$raw) === '') ? null : json_decode((string)$raw, true);
        // Webhook url + secret are stored encrypted; the designer shows them to the
        // person editing the form, as the workflow editor does (api/workflow/get.php).
        if (is_array($decoded)) {
            require_once __DIR__ . '/../../includes/webhook_delivery.php';
            foreach ($decoded as $k => $list) if (is_array($list)) $decoded[$k] = webhookDecryptActions($list);
        }
        $form['submission_actions'] = is_array($decoded) ? $decoded : null;

        // The item's catalogue card (GH #348), for the editor's Catalogue tab - null
        // until Database Verification has added its columns.
        require_once __DIR__ . '/../../includes/catalogue_card.php';
        $form['catalogue'] = null;
        if (catalogueCardAvailable($conn)) {
            $cs = $conn->prepare('SELECT is_portal_visible, catalogue_summary, catalogue_price, catalogue_currency,
                                         catalogue_price_period, catalogue_image_path FROM forms WHERE id = ?');
            $cs->execute([$formId]);
            $c = $cs->fetch(PDO::FETCH_ASSOC) ?: [];
            $form['catalogue'] = [
                'is_portal_visible' => (int)($c['is_portal_visible'] ?? 0),
                'summary'    => $c['catalogue_summary'] ?? null,
                'price'      => $c['catalogue_price'] ?? null,
                'currency'   => $c['catalogue_currency'] ?? null,
                'period'     => $c['catalogue_price_period'] ?? null,
                'image_path' => $c['catalogue_image_path'] ?? null,
            ];
            // GH #505: the access service the item gives (null for none, or before Verification).
            require_once __DIR__ . '/../../includes/services/access_services.php';
            $form['catalogue']['access_service_id'] = AccessServicesService::forForm($conn, $formId);
            $form['catalogue']['access_ready'] = AccessServicesService::formsReady($conn);
            // GH #572: who gets it ('' = the requester).
            $form['catalogue']['access_recipient_ready'] = AccessServicesService::recipientReady($conn);
            $form['catalogue']['access_recipient_question'] = AccessServicesService::recipientQuestionForForm($conn, $formId) ?? '';
            // #628: its section of the portal catalogue, its place there, and the sections to pick from.
            require_once __DIR__ . '/../../includes/services/catalogue_categories.php';
            $form['catalogue']['categories_ready'] = CatalogueCategoriesService::ready($conn);
            if ($form['catalogue']['categories_ready']) {
                $cq = $conn->prepare('SELECT catalogue_category_id, catalogue_sort_order FROM forms WHERE id = ?');
                $cq->execute([$formId]);
                $cr = $cq->fetch(PDO::FETCH_ASSOC) ?: [];
                $form['catalogue']['category_id'] = isset($cr['catalogue_category_id']) ? (int)$cr['catalogue_category_id'] : null;
                $form['catalogue']['sort_order'] = (int)($cr['catalogue_sort_order'] ?? 0);
                $form['catalogue']['categories'] = array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'is_active' => $c['is_active']],
                    CatalogueCategoriesService::all($conn));
            }
            // GH #348 slice 3: where an approved request's ticket goes.
            if (catalogueRoutingAvailable($conn)) {
                $rs = $conn->prepare('SELECT catalogue_ticket_team_id, catalogue_ticket_analyst_id, catalogue_ticket_type_id FROM forms WHERE id = ?');
                $rs->execute([$formId]);
                $rr = $rs->fetch(PDO::FETCH_ASSOC) ?: [];
                $form['catalogue']['ticket_team_id']    = isset($rr['catalogue_ticket_team_id']) ? (int)$rr['catalogue_ticket_team_id'] : null;
                $form['catalogue']['ticket_analyst_id'] = isset($rr['catalogue_ticket_analyst_id']) ? (int)$rr['catalogue_ticket_analyst_id'] : null;
                $form['catalogue']['ticket_type_id']    = isset($rr['catalogue_ticket_type_id']) ? (int)$rr['catalogue_ticket_type_id'] : null;
            }
        }
    }

    if (!$form) {
        echo json_encode(['success' => false, 'error' => 'Form not found']);
        exit;
    }

    // is_deleted = 0: a retired field is kept only so old submissions stay readable
    // (see forms/submissions.php). It must not come back into the builder or the
    // fill page, or removing a question would look like it hadn't worked.
    $stmt = $conn->prepare("SELECT id, field_type, label, options, is_required, sort_order, config
                            FROM form_fields WHERE form_id = ? AND is_deleted = 0 ORDER BY sort_order, id");
    $stmt->execute([$formId]);
    $form['fields'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* WHERE the questions go, as opposed to what they are. Resolved server-side
       rather than sent raw, so the three renderers all receive the same already
       reconciled answer — a field added since the layout was saved is placed
       here, once, instead of three pages each having to remember to.
       ⚠️ Read through layoutAvailable(): before Database Verification the column
       does not exist, and every form must still open. */
    require_once __DIR__ . '/../../includes/services/forms.php';
    $storedLayout = null;
    if (FormsService::layoutAvailable($conn)) {
        $ls = $conn->prepare("SELECT layout FROM forms WHERE id = ?");
        $ls->execute([$formId]);
        $storedLayout = $ls->fetchColumn();
        if ($storedLayout === false) $storedLayout = null;
    }
    $form['layout'] = FormsService::layoutFor($storedLayout, $form['fields']);

    // GH #160 Part D: a bundle's items at their prices now, for the live total.
    FormCalc::annotate($conn, $form['fields'], FormCalc::chosenPrice($conn, $formId, null));   // GH #647: the form's own price
    echo json_encode(['success' => true, 'form' => $form]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
