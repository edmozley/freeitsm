<?php
/**
 * API: access services (GH #505) - Forms -> Settings -> Access services.
 *
 * GET  ?action=options                 -> { success, ready, services: [{id, name, company_name, is_active}] }
 *      Anyone with Forms: the catalogue item editor's "Give access to" list.
 * GET  ?action=list[&company_id=]      -> { success, ready, services, companies, groups, teams, people_groups, forms, writes }
 * GET  ?action=people&company_id=&q=   -> { success, people: [{id, name, email}] } - the owner / deputy / Add pickers
 * GET  ?action=members&id=             -> { success, service, grants, changes }
 * GET  ?action=history&id=             -> { success, ready, history: [{field, old, new, by, source, when}] } - the audit trail
 * GET  ?action=leavers                 -> { success, leavers: [{user_id, name, email, services: [...]}] } - left, still holding access
 * POST { action: 'remove_all', user_id, reason }        -> { success, started, failed } - everything a leaver still has
 * POST { action: 'set_end', grant_id, until }           -> { success } - when one person's access ends ('' = until removed)
 * POST { action: 'save', id?, name, description, tenant_id, owner_user_id, owner_group_id, deputy_user_id,
 *        is_active, groups: [{id?, method, directory_group_id, label, manual_team_id}] } -> { success, id }
 * POST { action: 'delete', id }
 * POST { action: 'grant', service_id, user_id }          -> { success, grant_id, state }
 * POST { action: 'remove', grant_id, reason }            -> { success, state }
 * POST { action: 'retry' | 'done' | 'cancel', change_id, note? }
 *
 * Everything but `options` needs Forms -> Settings -> Access services
 * (Cap::ACCESS_SERVICES): it shows who has what, and it changes directory groups.
 * An analyst's Add / Remove is the reason on record (rule 2 of the design).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/access_services.php';
require_once '../../includes/access_module.php';   // GH #566: accessRights()

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
// The form designer's "Give access to" list (action=options) is read from Forms; managing
// services is the Access module's (Access-Module-Design) - gated again below.
requireAnyModuleAccessJson(['access', 'forms']);

try {
    $conn = connectToDatabase();
    $actor = ActorContext::fromSession($conn);
    $method = $_SERVER['REQUEST_METHOD'];
    $in = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
    $action = $method === 'POST' ? (string)($in['action'] ?? '') : (string)($_GET['action'] ?? 'list');
    $ready = AccessServicesService::ready($conn);

    if ($method === 'GET' && $action === 'options') {
        $list = $ready ? AccessServicesService::listServices($conn, $actor) : [];
        echo json_encode(['success' => true, 'ready' => $ready && AccessServicesService::formsReady($conn),
            'services' => array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'company_name' => $s['company_name'], 'is_active' => $s['is_active'],
                                               'grant_without_approval' => $s['grant_without_approval']], $list)]);
        exit;
    }

    requireModuleAccessJson('access');
    // GH #566: any of the five grants opens the list; each action below asks for its own,
    // by the service's sensitivity. TRAP: checked on the service AS STORED (and, for a
    // save, on the sensitivity asked for too) - so nobody lowers the bar and then adds.
    $rights = accessRights($conn, (int)$_SESSION['analyst_id']);
    if (!$rights['any']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You do not have permission to manage access services.', 'code' => 'forbidden']);
        exit;
    }
    $sensOf = function (int $serviceId) use ($conn): ?string {
        if ($serviceId <= 0 || !AccessServicesService::sensColReady($conn)) return null;
        $st = $conn->prepare('SELECT sensitivity FROM access_services WHERE id = ?');
        $st->execute([$serviceId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    $needConfigure = function (?string $sens) use ($rights): void {
        if (!accessMayConfigure($rights, $sens)) throw new ServiceError('forbidden', 'forbidden',
            $sens === 'high' ? 'Setting up a high (privileged) access service needs that permission.' : 'You do not have permission to set up access services.');
    };
    $needMembers = function (?string $sens) use ($rights): void {
        if (!accessMayChangeMembers($rights, $sens)) throw new ServiceError('forbidden', 'forbidden',
            $sens === 'high' ? 'Adding or removing people on a high (privileged) access service needs that permission.' : 'You do not have permission to add or remove people on this access service.');
    };
    $serviceOfGrant = function (int $grantId) use ($conn): int {
        $st = $conn->prepare('SELECT service_id FROM access_grants WHERE id = ?');
        $st->execute([$grantId]);
        return (int)$st->fetchColumn();
    };
    $serviceOfChange = function (int $changeId) use ($conn): int {
        $st = $conn->prepare('SELECT service_id FROM access_changes WHERE id = ?');
        $st->execute([$changeId]);
        return (int)$st->fetchColumn();
    };
    if (!$ready) {
        echo json_encode(['success' => true, 'ready' => false, 'services' => []]);
        exit;
    }

    if ($method === 'GET' && $action === 'list') {
        $teams = $conn->query('SELECT id, name FROM teams WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        $peopleGroups = [];
        try { $peopleGroups = $conn->query('SELECT id, name FROM knowledge_user_groups WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
        $forms = $conn->query("SELECT f.id, f.title FROM forms f WHERE f.is_active = 1 AND NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id) ORDER BY f.title")->fetchAll(PDO::FETCH_ASSOC);
        $companyId = (int)($_GET['company_id'] ?? 0);
        echo json_encode([
            'success'       => true,
            'ready'         => true,
            'forms_ready'   => AccessServicesService::formsReady($conn),
            'services'      => AccessServicesService::listServices($conn, $actor, $companyId > 0 ? $companyId : null),
            'companies'     => AccessServicesService::companiesFor($conn, $actor),
            'groups'        => AccessServicesService::groupChoices($conn),
            'teams'         => array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name']], $teams),
            'people_groups' => array_map(fn($g) => ['id' => (int)$g['id'], 'name' => $g['name']], $peopleGroups),
            'approvers_ready' => AccessServicesService::approversReady($conn),   // GH #574
            'policies'      => AccessServicesService::policyChoices($conn),   // stage 4: a policy to accept first
            'forms'         => array_map(fn($f) => ['id' => (int)$f['id'], 'title' => $f['title']], $forms),
            // A new service's sensitivity until someone picks another (Access -> Settings).
            'new_sensitivity' => (function () use ($conn) {
                $v = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'access_new_sensitivity'")->fetchColumn();
                return in_array($v, ['low', 'medium', 'high'], true) ? $v : 'medium';
            })(),
        ]);
        exit;
    }

    // The owner, deputy and Add pickers: active people of the service's company (a
    // person with no company is the Default company's) - the rule save() applies.
    if ($method === 'GET' && $action === 'people') {
        $companyId = (int)($_GET['company_id'] ?? 0) ?: (int)getDefaultTenantId($conn);
        $companies = array_column(AccessServicesService::companiesFor($conn, $actor), 'id');
        if (!in_array($companyId, $companies, true)) throw new ServiceError('forbidden', 'forbidden', 'You cannot see that company.');
        $q = trim((string)($_GET['q'] ?? ''));
        $isDefault = $companyId === (int)getDefaultTenantId($conn);
        $sql = "SELECT id, display_name, email FROM users WHERE is_active = 1 AND email IS NOT NULL AND email <> ''
                   AND (tenant_id = ?" . ($isDefault ? " OR tenant_id IS NULL" : "") . ")";
        $args = [$companyId];
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $sql .= " AND (display_name LIKE ? OR email LIKE ? OR preferred_name LIKE ?)";
            array_push($args, $like, $like, $like);
        }
        $st = $conn->prepare($sql . " ORDER BY COALESCE(NULLIF(display_name, ''), email) LIMIT 20");
        $st->execute($args);
        echo json_encode(['success' => true, 'people' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['display_name'] ?: $r['email'], 'email' => $r['email']], $st->fetchAll(PDO::FETCH_ASSOC))]);
        exit;
    }

    if ($method === 'GET' && $action === 'members') {
        echo json_encode(['success' => true] + AccessServicesService::members($conn, $actor, (int)($_GET['id'] ?? 0)));
        exit;
    }

    // Leavers still holding access (stage 3) - the Leavers page and the Watchtower card's link.
    if ($method === 'GET' && $action === 'leavers') {
        if (!$rights['full']) throw new ServiceError('forbidden', 'forbidden', 'Leavers needs Manage access services and who has them.');
        echo json_encode(['success' => true, 'leavers' => AccessServicesService::leaversHolding($conn, $actor)]);
        exit;
    }

    // The service's audit trail (History tab). load() first: the company check.
    if ($method === 'GET' && $action === 'history') {
        $sid = (int)($_GET['id'] ?? 0);
        AccessServicesService::load($conn, $actor, $sid);
        echo json_encode(['success' => true, 'ready' => AccessServicesService::auditReady($conn), 'history' => AccessServicesService::auditTrail($conn, $sid)]);
        exit;
    }

    if ($method !== 'POST') throw new ServiceError('validation', 'bad_request', 'Unknown action');
    csrfRequireWriteMethod();
    $by = ['by_analyst_id' => (int)$_SESSION['analyst_id']];

    switch ($action) {
        case 'save':
            // GH #566: the service as it is, and as it would be.
            $sid = (int)($in['id'] ?? 0);
            if ($sid > 0) $needConfigure($sensOf($sid));
            if (array_key_exists('sensitivity', $in) || $sid <= 0) {
                $want = (string)($in['sensitivity'] ?? '');
                if ($want === '' && $sid <= 0) $want = (string)$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'access_new_sensitivity'")->fetchColumn();
                $needConfigure(in_array($want, ['low', 'medium', 'high'], true) ? $want : 'medium');
            }
            echo json_encode(['success' => true, 'id' => AccessServicesService::save($conn, $actor, $in)]);
            break;
        case 'set_end':
            // When one person's access ends (stage 4); until '' = until removed. load(): the company check.
            $g = $conn->prepare('SELECT service_id FROM access_grants WHERE id = ?');
            $g->execute([(int)($in['grant_id'] ?? 0)]);
            $gsid = (int)$g->fetchColumn();
            $needMembers($sensOf($gsid));   // GH #566
            AccessServicesService::load($conn, $actor, $gsid);
            AccessServicesService::setEnd($conn, (int)$in['grant_id'], (string)($in['until'] ?? ''), ['analyst' => $actor->actorId ?: null]);
            echo json_encode(['success' => true]);
            break;
        case 'remove_all':
            if (!$rights['full']) throw new ServiceError('forbidden', 'forbidden', 'Removing all of somebody\'s access needs Manage access services and who has them.');   // GH #566
            echo json_encode(['success' => true] + AccessServicesService::removeAllFor($conn, $actor, (int)($in['user_id'] ?? 0), (string)($in['reason'] ?? '')));
            break;
        case 'delete':
            $needConfigure($sensOf((int)($in['id'] ?? 0)));   // GH #566
            AccessServicesService::delete($conn, $actor, (int)($in['id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        case 'grant':
            $needMembers($sensOf((int)($in['service_id'] ?? 0)));   // GH #566
            AccessServicesService::load($conn, $actor, (int)($in['service_id'] ?? 0));   // the company check
            // GH #574: a service whose direct adds need an approved request refuses this, except
            // an EMERGENCY add - full Access administrators only (the Access umbrella), with a
            // reason, written to the audit trail and told to the owner at once.
            if (AccessServicesService::needsRequest($conn, (int)$in['service_id'])) {
                if (empty($in['emergency'])) {
                    throw new ServiceError('conflict', 'needs_request', 'This service needs an approved request: ask for it through the catalogue item that gives it. A full Access administrator can make an emergency add.');
                }
                if (!analystHasCapability($conn, (int)$_SESSION['analyst_id'], Cap::ACCESS_MANAGE)) {
                    throw new ServiceError('forbidden', 'forbidden', 'Only a full Access administrator (Manage everything in Access) can make an emergency add.');
                }
                $why = trim((string)($in['reason'] ?? ''));
                if ($why === '') throw new ServiceError('validation', 'missing_field', 'Say why this cannot wait for an approved request.');
                $r = AccessServicesService::grant($conn, (int)$in['service_id'], (int)($in['user_id'] ?? 0), ['source' => 'analyst', 'until' => (string)($in['until'] ?? '')] + $by);
                AccessServicesService::emergencyAdded($conn, $actor, (int)$in['service_id'], (int)($in['user_id'] ?? 0), $why);
                echo json_encode(['success' => true, 'emergency' => true] + $r);
                break;
            }
            // 'until': an end date (stage 4); empty = the service's "Access lasts", else until removed.
            $r = AccessServicesService::grant($conn, (int)$in['service_id'], (int)($in['user_id'] ?? 0), ['source' => 'analyst', 'until' => (string)($in['until'] ?? '')] + $by);
            echo json_encode(['success' => true] + $r);
            break;
        case 'remove':
            $rsid = $serviceOfGrant((int)($in['grant_id'] ?? 0));
            $needMembers($sensOf($rsid));   // GH #566
            AccessServicesService::load($conn, $actor, $rsid);   // the company check
            $r = AccessServicesService::remove($conn, (int)$in['grant_id'], ['source' => 'analyst', 'reason' => (string)($in['reason'] ?? '')] + $by);
            echo json_encode(['success' => true] + $r);
            break;
        case 'retry':
            $needMembers($sensOf($serviceOfChange((int)($in['change_id'] ?? 0))));   // GH #566
            echo json_encode(['success' => true, 'state' => AccessServicesService::retry($conn, $actor, (int)($in['change_id'] ?? 0))]);
            break;
        case 'done':
            $needMembers($sensOf($serviceOfChange((int)($in['change_id'] ?? 0))));   // GH #566
            AccessServicesService::markDone($conn, $actor, (int)($in['change_id'] ?? 0), (string)($in['note'] ?? ''));
            echo json_encode(['success' => true]);
            break;
        case 'cancel':
            $needMembers($sensOf($serviceOfChange((int)($in['change_id'] ?? 0))));   // GH #566
            AccessServicesService::cancelChange($conn, $actor, (int)($in['change_id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        default:
            throw new ServiceError('validation', 'bad_request', 'Unknown action');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('access_services: ' . get_class($e) . ': ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong on the server. The details are in the PHP error log.']);
}
