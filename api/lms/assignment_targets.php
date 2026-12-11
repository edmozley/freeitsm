<?php
/**
 * LMS API: everything a course can be assigned TO, as one flat list.
 *
 * 🔑 ONE PICKER, NOT A TYPE-THEN-THING PAIR. A manager knows they want "Finance"
 * — they do not want to first declare whether Finance is a learning group or a
 * people group, which is an implementation detail of where the members are
 * stored. Same reasoning as the Knowledge permission picker, which searches four
 * principal tables at once for exactly this reason.
 *
 * Each row carries its `type` back, so the caller returns the pair the
 * assignment table actually stores without having to work it out.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/lms_access.php';
require_once '../../includes/i18n.php';
I18n::initFromSession();
header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireCapabilityJson(Cap::LMS_MANAGE);

try {
    $conn = connectToDatabase();

    /* ---- ?q=… : find ONE named person -------------------------------------
       Individuals are searched rather than listed. A dropdown of every portal
       user is unusable the moment an install has more than a screenful, and a
       real one has thousands — the same reason the group member picker on
       Tickets → Users searches instead of listing. */
    if (isset($_GET['q'])) {
        $q = trim((string)$_GET['q']);
        if (mb_strlen($q) < 2) { echo json_encode(['success' => true, 'results' => []]); exit; }
        $like = '%' . $q . '%';
        $people = [];

        $st = $conn->prepare("SELECT id, full_name AS name, username AS secondary
                                FROM analysts
                               WHERE is_active = 1 AND (full_name LIKE ? OR username LIKE ?)
                            ORDER BY full_name LIMIT 10");
        $st->execute([$like, $like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $people[] = ['type' => 'analyst', 'id' => (int)$r['id'], 'name' => (string)$r['name'],
                         'secondary' => (string)($r['secondary'] ?? ''), 'kind' => 'Analyst'];
        }

        $st = $conn->prepare("SELECT id,
                                     COALESCE(NULLIF(display_name, ''), email, username) AS name,
                                     COALESCE(email, username) AS secondary
                                FROM users
                               WHERE is_active = 1
                                 AND (display_name LIKE ? OR email LIKE ? OR username LIKE ?)
                            ORDER BY name LIMIT 10");
        $st->execute([$like, $like, $like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $people[] = ['type' => 'user', 'id' => (int)$r['id'], 'name' => (string)$r['name'],
                         'secondary' => (string)($r['secondary'] ?? ''), 'kind' => 'Portal user'];
        }

        echo json_encode(['success' => true, 'results' => $people]);
        exit;
    }

    $out = [];

    // Everyone on the portal. First, because "push this to all our staff" is the
    // thing people come to this screen wanting to do, and burying it under a list
    // of groups makes it look unsupported.
    $out[] = [
        'type'         => 'all_users',
        'id'           => 0,
        'name'         => 'Everyone on the portal',
        'kind'         => 'Portal',
        'member_count' => (int)$conn->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn(),
    ];

    $st = $conn->query("SELECT g.id, g.name,
                               (SELECT COUNT(*) FROM lms_learning_group_members m WHERE m.group_id = g.id) AS member_count
                          FROM lms_learning_groups g
                         WHERE g.is_active = 1
                      ORDER BY g.name");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $out[] = ['type' => 'learning_group', 'id' => (int)$g['id'], 'name' => $g['name'],
                  'kind' => 'Learning group', 'member_count' => (int)$g['member_count']];
    }

    if (lmsUserGroupsAvailable($conn)) {
        // ⚠️ The count excludes lapsed memberships, because they are not people
        // the course will reach — showing "12 members" beside a group that will
        // deliver to nine is how a manager concludes the push half-failed.
        $st = $conn->query("SELECT g.id, g.name,
                                   (SELECT COUNT(*) FROM knowledge_user_group_members m
                                     WHERE m.group_id = g.id
                                       AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())) AS member_count
                              FROM knowledge_user_groups g
                             WHERE g.is_active = 1
                          ORDER BY g.name");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $out[] = ['type' => 'user_group', 'id' => (int)$g['id'], 'name' => $g['name'],
                      'kind' => 'People group', 'member_count' => (int)$g['member_count']];
        }
    }

    // RULES (Policies-Design stage 2): whoever has the department, company or location NOW -
    // so new people pick the course up, and somebody who moves drops it. Only values people
    // actually have are offered (never typed), each with how many people it reaches today.
    if (lmsRulesAvailable($conn)) {
        $depts = [];   // normalised => [name as most people spell it => count]
        foreach ([
            "SELECT department, COUNT(*) AS n FROM analysts WHERE is_active = 1 AND department IS NOT NULL AND TRIM(department) <> '' GROUP BY department",
            "SELECT department, COUNT(*) AS n FROM users WHERE is_active = 1 AND department IS NOT NULL AND TRIM(department) <> '' GROUP BY department",
        ] as $sql) {
            foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $name = trim(preg_replace('/\s+/u', ' ', (string)$r['department']));
                $k = lmsNormDept($name);
                $depts[$k][$name] = ($depts[$k][$name] ?? 0) + (int)$r['n'];
            }
        }
        ksort($depts);
        foreach ($depts as $spellings) {
            arsort($spellings);   // the commonest spelling names it; every spelling matches
            $out[] = ['type' => 'department', 'id' => lmsDepartmentKey((string)array_key_first($spellings)), 'value' => (string)array_key_first($spellings),
                      'name' => (string)array_key_first($spellings), 'kind' => t('lms.assign_modal.kind_department'), 'member_count' => array_sum($spellings)];
        }
        if (isMultiTenant($conn)) {
            foreach ($conn->query("SELECT t.id, t.name, (SELECT COUNT(*) FROM users u WHERE u.is_active = 1 AND u.tenant_id = t.id) AS n
                                     FROM tenants t ORDER BY t.name")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = ['type' => 'company', 'id' => (int)$r['id'], 'name' => $r['name'], 'kind' => t('lms.assign_modal.kind_company'), 'member_count' => (int)$r['n']];
            }
        }
        if (recordLocationReady($conn, 'users')) {
            foreach ($conn->query("SELECT l.id, l.name, COUNT(u.id) AS n FROM asset_locations l
                                     JOIN users u ON u.location_id = l.id AND u.is_active = 1
                                 GROUP BY l.id, l.name ORDER BY l.name")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = ['type' => 'location', 'id' => (int)$r['id'], 'name' => $r['name'], 'kind' => t('lms.assign_modal.kind_location'), 'member_count' => (int)$r['n']];
            }
        }
    }
    echo json_encode(['success' => true, 'targets' => $out]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
