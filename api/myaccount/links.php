<?php
/**
 * API: Preferences -> Links (discussion #599, stage 2) - an analyst's own links, and the shared
 * link groups they look after as a group editor.
 *
 * GET   { personal_on, mine[], groups[{id, name, company, links[]}], icons, colours }
 * POST  {action: mine_save, id?, name, url, colour} | {action: mine_delete, id} | {action: mine_order, ids[]}
 *       {action: edit_save, group_id, id?, name, url, icon, colour, description, audience}
 *       | {action: edit_delete, id} | {action: edit_order, group_id, ids[]}
 *
 * TRAP: the analyst is ALWAYS the session's. Own links are matched on id AND owner; an editor's
 * change goes through appLinkEditorSave/Delete/Order, which check the group is one they look after
 * - never through appLinkSave() directly, which would let them reach any group or set roles.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/app_links.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
$analystId = (int)$_SESSION['analyst_id'];

/** The groups this analyst looks after, each with its links (as System -> Links shows them). */
function myLinksGroups(PDO $conn, int $analystId): array
{
    $multi = isMultiTenant($conn);
    $out = [];
    foreach (appLinkGroupsEditedBy($conn, $analystId) as $g) {
        $links = array_values(array_filter(appLinksForCompany($conn, $g['tenant_id']), function ($l) use ($g) { return $l['group_id'] === $g['id']; }));
        $out[] = ['id' => $g['id'], 'name' => $g['name'],
                  'company' => $multi ? (getTenantById($conn, $g['tenant_id'])['name'] ?? null) : null,
                  'links' => array_map(function ($l) {
                      // Who sees it by role, location or department is the administrators' to set: shown, not editable.
                      return ['id' => $l['id'], 'name' => $l['name'], 'url' => $l['url'], 'icon' => $l['icon'], 'colour' => $l['colour'],
                              'description' => $l['description'], 'audience' => $l['audience'],
                              'limited' => (bool)($l['roles'] || $l['locations'] || $l['departments'])];
                  }, $links)];
    }
    return $out;
}

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $colours = [];
        foreach (array_keys(APP_LINK_COLOURS) as $k) $colours[] = ['key' => $k, 'gradient' => appLinkGradient($k)];
        echo json_encode(['success' => true, 'ready' => appLinksPersonalReady($conn), 'personal_on' => appLinksPersonalOn($conn),
                          'max' => APP_LINK_PERSONAL_MAX, 'mine' => appLinkPersonalList($conn, 'analyst', $analystId),
                          'groups' => myLinksGroups($conn, $analystId), 'icons' => APP_LINK_ICONS, 'colours' => $colours]);
        exit;
    }

    csrfRequireWriteMethod();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'mine_save':
            $id = appLinkPersonalSave($conn, 'analyst', $analystId, $in);
            echo json_encode(['success' => true, 'id' => $id, 'mine' => appLinkPersonalList($conn, 'analyst', $analystId)]);
            break;
        case 'mine_delete':
            appLinkPersonalDelete($conn, 'analyst', $analystId, (int)($in['id'] ?? 0));
            echo json_encode(['success' => true, 'mine' => appLinkPersonalList($conn, 'analyst', $analystId)]);
            break;
        case 'mine_order':
            appLinkPersonalOrder($conn, 'analyst', $analystId, is_array($in['ids'] ?? null) ? $in['ids'] : []);
            echo json_encode(['success' => true, 'mine' => appLinkPersonalList($conn, 'analyst', $analystId)]);
            break;
        case 'edit_save':
            $id = appLinkEditorSave($conn, $analystId, $in);
            echo json_encode(['success' => true, 'id' => $id, 'groups' => myLinksGroups($conn, $analystId)]);
            break;
        case 'edit_delete':
            appLinkEditorDelete($conn, $analystId, (int)($in['id'] ?? 0));
            echo json_encode(['success' => true, 'groups' => myLinksGroups($conn, $analystId)]);
            break;
        case 'edit_order':
            appLinkEditorOrder($conn, $analystId, (int)($in['group_id'] ?? 0), is_array($in['ids'] ?? null) ? $in['ids'] : []);
            echo json_encode(['success' => true, 'groups' => myLinksGroups($conn, $analystId)]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api/myaccount/links: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Your links could not be saved']);
}
