<?php
/**
 * Who may request a form from the self-service catalogue (GH #145).
 *
 *   GET  ?form_id=N        — the groups that exist, and which are selected
 *   POST {form_id, group_ids, dir_group_ids?} — replace the selection (both empty = everyone)
 *
 * GH #547: directory groups - imported from Microsoft Entra ID or Active
 * Directory - are the second kind (directory_groups). Their members are portal
 * users, so they answer the same question. dir_group_ids left out of a POST
 * leaves them as they were.
 *
 * 🔑 The groups are PEOPLE groups (Tickets → Users → Groups). They are the only
 * one of the three group concepts in this product that holds portal users as
 * well as analysts, which is exactly why they are the right principal here — a
 * team holds analysts, and analysts do not use the catalogue.
 *
 * ⚠️ This is an ANALYST endpoint. It decides what CUSTOMERS may see, but the
 * deciding is administration, so it is gated on the Forms module like every
 * other form setting. The enforcement lives in the portal's own queries.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');

try {
    $conn = connectToDatabase();

    if (!FormsService::audiencesAvailable($conn)) {
        echo json_encode([
            'success'   => false,
            'code'      => 'not_ready',
            'error'     => 'Restricting a form needs Database Verification to be run first.',
        ]);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        // Who may request a form is part of designing it (#180).
        require_once '../../includes/rbac.php';
        requireModuleWriteJson('forms');
        requireActionJson(Cap::FORMS_DESIGN);
        $body   = json_decode(file_get_contents('php://input'), true);
        $formId = (int)($body['form_id'] ?? 0);
        $ids    = $body['group_ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $dirIds = array_key_exists('dir_group_ids', (array)$body) ? $body['dir_group_ids'] : null;
        if ($dirIds !== null && !is_array($dirIds)) $dirIds = [];
        if ($formId <= 0) { echo json_encode(['success' => false, 'error' => 'Missing form ID']); exit; }

        FormsService::setFormAudiences($conn, $formId, $ids, $dirIds);
        $restricted = (bool)FormsService::formAudiences($conn, $formId) || (bool)FormsService::formDirectoryAudiences($conn, $formId);
        echo json_encode(['success' => true, 'restricted' => $restricted]);
        exit;
    }

    // 0 = a form not saved yet: every group, nothing selected (discussion #330's People
    // question picker lists the groups before the first Save).
    $formId = (int)($_GET['form_id'] ?? 0);
    if ($formId < 0) { echo json_encode(['success' => false, 'error' => 'Missing form ID']); exit; }

    /* Every group that could be chosen, with how many CUSTOMERS are in it —
       a group of analysts only would restrict the form to nobody, and the
       number is the cheapest way to make that visible before it is saved. */
    $groups = $conn->query(
        "SELECT g.id, g.name, g.description,
                (SELECT COUNT(*) FROM knowledge_user_group_members m
                  WHERE m.group_id = g.id AND m.member_type = 'user'
                    AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())) AS customer_count
           FROM knowledge_user_groups g
          WHERE g.is_active = 1
          ORDER BY g.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($groups as &$g) {
        $g['id'] = (int)$g['id'];
        $g['customer_count'] = (int)$g['customer_count'];
    }
    unset($g);

    /* GH #547: the groups the Entra ID / Active Directory imports brought in.
       Active ones only - a group that left the import keeps its last members but
       no longer matches (fails closed), so it is not offered. A chosen group
       that has since gone inactive is still listed, marked, so it can be
       unticked rather than silently kept. */
    $dirGroups = [];
    $dirSelected = FormsService::formDirectoryAudiences($conn, $formId);
    if (FormsService::directoryGroupsAvailable($conn)) {
        $keep = $dirSelected ? ' OR dg.id IN (' . implode(',', array_map('intval', $dirSelected)) . ')' : '';
        $dirGroups = $conn->query(
            "SELECT dg.id, dg.display_name AS name, dg.is_active, ap.display_name AS provider_name,
                    (SELECT COUNT(*) FROM directory_group_members m WHERE m.group_id = dg.id) AS member_count
               FROM directory_groups dg
               JOIN auth_providers ap ON ap.id = dg.provider_id
              WHERE dg.is_active = 1$keep
              ORDER BY dg.display_name"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dirGroups as &$g) {
            $g['id'] = (int)$g['id'];
            $g['is_active'] = (int)$g['is_active'] === 1;
            $g['member_count'] = (int)$g['member_count'];
        }
        unset($g);
    }

    echo json_encode([
        'success'          => true,
        'groups'           => $groups,
        'selected'         => FormsService::formAudiences($conn, $formId),
        'directory_groups' => $dirGroups,
        'selected_dir'     => $dirSelected,
    ]);

} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not load that setting.']);
}
