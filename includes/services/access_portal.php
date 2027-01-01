<?php
/**
 * Access services on the self-service portal (GH #505 stage 3): My access and
 * Services I own.
 *
 *   My access        a person's own access - what they have, since when and why - and
 *                    Ask to remove, which follows the service's choice: straight away,
 *                    the owner approves, or a catalogue item's approval steps. "Keep at
 *                    least N" sends a removal that would go below it to the owner.
 *   Services I own   the owner (or deputy, or a member of the owning people group): the
 *                    members, requests waiting for them, Add a person and Remove. The
 *                    owner's own change happens at once, or - for a service set to need
 *                    a second approval - waits for the owner's line manager.
 *
 * Pending decisions live in access_requests; when approved they become the grant or
 * removal through AccessServicesService::grant() / remove(), so the directory changes,
 * the records and the failures are exactly stage 1 and 2's.
 *
 * 🔑 Every rule is decided here, from the session's person. A portal user can only reach
 * their own access, the services they own, and the requests waiting for them - never by
 * an id they were not given.
 *
 * @wiki Access-Services-Developer-Guide
 */
require_once __DIR__ . '/access_services.php';

final class AccessPortal
{
    public static function ready(PDO $conn): bool
    {
        static $r = [];
        $k = spl_object_id($conn);
        if (!isset($r[$k])) {
            try { $conn->query('SELECT 1 FROM access_requests LIMIT 0'); $r[$k] = AccessServicesService::ready($conn); } catch (Throwable $e) { $r[$k] = false; }
        }
        return $r[$k];
    }

    /** The services this person answers for: owner, deputy, or a member of the owning people group. */
    public static function ownedServiceIds(PDO $conn, int $userId): array
    {
        if (!self::ready($conn)) return [];
        $ids = [];
        $s = $conn->prepare('SELECT id FROM access_services WHERE is_active = 1 AND (owner_user_id = ? OR deputy_user_id = ?)');
        $s->execute([$userId, $userId]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
        try {
            $s = $conn->prepare("SELECT a.id FROM access_services a
                                   JOIN knowledge_user_group_members m ON m.group_id = a.owner_group_id AND m.member_type = 'user' AND m.member_id = ?
                                    AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())
                                   JOIN knowledge_user_groups g ON g.id = m.group_id AND g.is_active = 1
                                  WHERE a.is_active = 1 AND a.owner_group_id IS NOT NULL");
            $s->execute([$userId]);
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
        } catch (Throwable $e) { /* no people groups */ }
        return array_keys($ids);
    }

    public static function owns(PDO $conn, int $userId, int $serviceId): bool
    {
        return in_array($serviceId, self::ownedServiceIds($conn, $userId), true);
    }

    /** Has this person anything for the My access page: access, or a decision waiting for them? */
    public static function hasMyAccess(PDO $conn, int $userId): bool
    {
        if (!self::ready($conn)) return false;
        $s = $conn->prepare("SELECT 1 FROM access_grants WHERE user_id = ? AND state <> 'removed' LIMIT 1");
        $s->execute([$userId]);
        if ($s->fetchColumn()) return true;
        $s = $conn->prepare("SELECT 1 FROM access_requests WHERE state = 'pending' AND waits_for = 'manager' AND approver_user_id = ? LIMIT 1");
        $s->execute([$userId]);
        if ($s->fetchColumn()) return true;
        return (bool)self::requestsFor($conn, $userId, 'approvers');   // GH #574: something waits for them as an access approver
    }

    // ─── My access ───────────────────────────────────────────────────────────

    /** The person's own access, with what Ask to remove would do, and decisions waiting for them. */
    public static function myAccess(PDO $conn, int $userId): array
    {
        $kb = AccessServicesService::kbColReady($conn) ? 's.knowledge_article_id' : 'NULL';
        $ends = AccessServicesService::expiryReady($conn) ? 'g.expires_at' : 'NULL';
        $pol = AccessServicesService::policyColReady($conn) ? 's.policy_course_id' : 'NULL';
        // GH #572: asked for by somebody else - "Requested for you by {name}, request #N".
        $for = AccessServicesService::recipientReady($conn);
        $s = $conn->prepare("SELECT g.id, g.state, g.source, g.granted_datetime, g.created_datetime, $ends AS ends, $pol AS policy_course_id, s.id AS service_id, s.name, s.description,
                                    s.removal_mode, s.removal_form_id, $kb AS knowledge_article_id, g.submission_id,
                                    " . ($for ? "CASE WHEN fs.access_recipient_user_id = g.user_id AND fs.submitted_by_user_id <> g.user_id
                                                     THEN COALESCE(NULLIF(ru.display_name, ''), ru.email) END" : 'NULL') . " AS requested_by,
                                    (SELECT r.id FROM access_requests r WHERE r.grant_id = g.id AND r.state = 'pending' LIMIT 1) AS pending_request
                               FROM access_grants g JOIN access_services s ON s.id = g.service_id
                               " . ($for ? "LEFT JOIN form_submissions fs ON fs.id = g.submission_id LEFT JOIN users ru ON ru.id = fs.submitted_by_user_id" : '') . "
                              WHERE g.user_id = ? AND g.state <> 'removed'
                           ORDER BY s.name");
        $s->execute([$userId]);
        $rows = array_map(fn($r) => [
            'grant_id' => (int)$r['id'], 'service_id' => (int)$r['service_id'], 'name' => $r['name'], 'description' => $r['description'],
            'state' => $r['state'], 'source' => $r['source'], 'since' => $r['granted_datetime'] ?: $r['created_datetime'],
            'requested_by' => $r['requested_by'] !== null ? (string)$r['requested_by'] : null,   // GH #572
            'request_id' => $r['requested_by'] !== null && $r['submission_id'] !== null ? (int)$r['submission_id'] : null,
            'removal' => $r['removal_mode'], 'removal_form_id' => $r['removal_form_id'] !== null ? (int)$r['removal_form_id'] : null,
            'pending' => $r['pending_request'] !== null,
            // Stage 4: the service's how-to article - only when THIS person may read it on the portal.
            'article_id' => self::readableArticle($conn, $userId, $r['knowledge_article_id']),
            'ends' => $r['ends'] ? substr((string)$r['ends'], 0, 10) : null,   // stage 4: access for a limited time
            // Stage 4: waiting for a policy - the course to open on the portal to accept it.
            'policy_course_id' => $r['state'] === 'policy' && $r['policy_course_id'] ? (int)$r['policy_course_id'] : null,
        ], $s->fetchAll(PDO::FETCH_ASSOC));
        // GH #574: what waits for them as an access approver, beside the line manager's second approvals.
        return ['access' => $rows, 'approvals' => array_merge(self::requestsFor($conn, $userId, 'manager'), self::requestsFor($conn, $userId, 'approvers'))];
    }

    /**
     * Ask to give up access. Returns ['done' => true] when it happened at once,
     * ['pending' => true] when it waits for the owner, or ['form_id' => N] when the
     * service wants a catalogue item filled in instead.
     */
    public static function askRemove(PDO $conn, int $userId, int $grantId, string $reason): array
    {
        $g = self::grantRow($conn, $grantId);
        if (!$g || (int)$g['user_id'] !== $userId || $g['state'] === 'removed') throw new ServiceError('not_found', 'not_found', 'That access was not found.');
        $svc = self::serviceRow($conn, (int)$g['service_id']);
        $reason = mb_substr(trim($reason), 0, 500) ?: 'Given up by the person on the portal.';
        if ($svc['removal_mode'] === 'form') {
            if (!$svc['removal_form_id']) throw new ServiceError('conflict', 'no_form', 'This service has no catalogue item for giving it up yet - ask the service desk.');
            return ['form_id' => (int)$svc['removal_form_id']];
        }
        if (self::pendingFor($conn, $grantId)) return ['pending' => true];
        if ($svc['removal_mode'] === 'none' && !self::belowMinimum($conn, $svc)) {
            AccessServicesService::remove($conn, $grantId, ['source' => 'request', 'reason' => $reason, 'by_user_id' => $userId]);
            return ['done' => true];
        }
        self::newRequest($conn, $svc, $grantId, $userId, 'remove', $userId, $reason, 'owner', null);
        return ['pending' => true];
    }

    /** The article id when this portal user may read it, else null (Knowledge's own portal rule). */
    private static function readableArticle(PDO $conn, int $userId, $articleId): ?int
    {
        if (!$articleId) return null;
        try {
            require_once __DIR__ . '/../knowledge/portal_reader.php';
            return portalCanReadArticle($conn, $userId, (int)$articleId) ? (int)$articleId : null;
        } catch (Throwable $e) { return null; }
    }

    /** Would one more removal leave fewer than the service's Keep at least? Access reviews ask too. */
    public static function belowMinimum(PDO $conn, array $svc): bool
    {
        $min = (int)($svc['min_members'] ?? 0);
        if ($min <= 0) return false;
        $s = $conn->prepare("SELECT COUNT(*) FROM access_grants WHERE service_id = ? AND state IN ('active', 'adding')");
        $s->execute([(int)$svc['id']]);
        return ((int)$s->fetchColumn() - 1) < $min;
    }

    // ─── Services I own ──────────────────────────────────────────────────────

    /** The services this person owns, each with its members and the requests waiting for the owner. */
    public static function ownedServices(PDO $conn, int $userId): array
    {
        $out = [];
        foreach (self::ownedServiceIds($conn, $userId) as $id) {
            $svc = self::serviceRow($conn, $id);
            $ends = AccessServicesService::expiryReady($conn) ? 'g.expires_at' : 'NULL';
            $s = $conn->prepare("SELECT g.id, g.user_id, g.state, g.source, g.granted_datetime, g.created_datetime, $ends AS ends,
                                        COALESCE(NULLIF(u.preferred_name, ''), NULLIF(u.display_name, ''), u.email) AS name, u.email,
                                        (SELECT 1 FROM access_requests r WHERE r.grant_id = g.id AND r.state = 'pending' LIMIT 1) AS pending
                                   FROM access_grants g JOIN users u ON u.id = g.user_id
                                  WHERE g.service_id = ? AND g.state <> 'removed' ORDER BY name");
            $s->execute([$id]);
            $members = array_map(fn($m) => ['grant_id' => (int)$m['id'], 'user_id' => (int)$m['user_id'], 'name' => $m['name'], 'email' => $m['email'],
                'state' => $m['state'], 'source' => $m['source'], 'since' => $m['granted_datetime'] ?: $m['created_datetime'], 'pending' => (bool)$m['pending'],
                'ends' => $m['ends'] ? substr((string)$m['ends'], 0, 10) : null],
                $s->fetchAll(PDO::FETCH_ASSOC));
            $out[] = ['id' => $id, 'name' => $svc['name'], 'description' => $svc['description'], 'tenant_id' => (int)$svc['tenant_id'],
                      'min_members' => $svc['min_members'] !== null ? (int)$svc['min_members'] : null,
                      'second_approval' => $svc['owner_change_mode'] === 'manager',
                      'can_set_end' => AccessServicesService::expiryReady($conn) && $svc['owner_change_mode'] !== 'manager',
                      'members' => $members, 'requests' => self::requestsFor($conn, $userId, 'owner', $id)];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** People an owner may add: active people of the service's company, by name or email. */
    public static function peopleToAdd(PDO $conn, int $userId, int $serviceId, string $q): array
    {
        if (!self::owns($conn, $userId, $serviceId)) throw new ServiceError('not_found', 'not_found', 'That service was not found.');
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $svc = self::serviceRow($conn, $serviceId);
        $isDefault = (int)$svc['tenant_id'] === (int)getDefaultTenantId($conn);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $s = $conn->prepare("SELECT id, COALESCE(NULLIF(preferred_name, ''), NULLIF(display_name, ''), email) AS name, email FROM users
                              WHERE is_active = 1 AND (tenant_id = ?" . ($isDefault ? ' OR tenant_id IS NULL' : '') . ")
                                AND (display_name LIKE ? OR preferred_name LIKE ? OR email LIKE ?) ORDER BY name LIMIT 20");
        $s->execute([(int)$svc['tenant_id'], $like, $like, $like]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email']], $s->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The owner adds or removes someone. Straight away, or - for a service that needs a
     * second approval - a request for the owner's line manager.
     *
     * @param string $action  'add' (with $personId) | 'remove' (with $grantId)
     */
    public static function ownerChange(PDO $conn, int $userId, int $serviceId, string $action, int $personId, int $grantId, string $reason): array
    {
        if (!self::owns($conn, $userId, $serviceId)) throw new ServiceError('not_found', 'not_found', 'That service was not found.');
        $svc = self::serviceRow($conn, $serviceId);
        $reason = mb_substr(trim($reason), 0, 500);
        if ($action === 'remove') {
            $g = self::grantRow($conn, $grantId);
            if (!$g || (int)$g['service_id'] !== $serviceId || $g['state'] === 'removed') throw new ServiceError('not_found', 'not_found', 'That member was not found.');
            if ($reason === '') throw new ServiceError('validation', 'missing_field', 'Say why the access is being removed.');
            if (self::belowMinimum($conn, $svc)) throw new ServiceError('conflict', 'min_members', 'This would leave fewer than ' . (int)$svc['min_members'] . ' members, the least this service keeps. Add someone first.');
            $personId = (int)$g['user_id'];
        } elseif ($action === 'add') {
            if ($personId <= 0) throw new ServiceError('validation', 'missing_field', 'Choose the person to add.');
            // TRAP: the same people peopleToAdd() offers - active, of the service's company. The
            // id comes from the browser, so without this an owner could add anybody at all.
            if (!self::addable($conn, $svc, $personId)) throw new ServiceError('not_found', 'not_found', 'That person was not found.');
            $grantId = 0;
        } else {
            throw new ServiceError('validation', 'invalid_field', 'Unknown change.');
        }
        // GH #574: "Changes need an approved request" - the owner's ADD waits for the service's
        // access approvers (never the owner, never the person). Removals are not held up.
        if ($action === 'add' && AccessServicesService::needsRequest($conn, $serviceId)) {
            if (!AccessServicesService::approverPeople($conn, $serviceId, [$userId, $personId])) {
                throw new ServiceError('conflict', 'no_approver', 'This service needs an approved request, and it has no access approver who could decide this one. Ask the service desk.');
            }
            self::newRequest($conn, $svc, null, $personId, 'add', $userId, $reason, 'approvers', null);
            return ['pending' => true];
        }
        if ($svc['owner_change_mode'] === 'manager') {
            $m = $conn->prepare('SELECT manager_id FROM users WHERE id = ?');
            $m->execute([$userId]);
            $mgr = (int)$m->fetchColumn();
            $ok = $mgr > 0 && $mgr !== $userId && (bool)$conn->query('SELECT 1 FROM users WHERE is_active = 1 AND id = ' . $mgr)->fetchColumn();
            if (!$ok) throw new ServiceError('conflict', 'no_manager', 'This service needs a second approval from your line manager, and FreeITSM has no active manager on record for you. Ask the service desk.');
            self::newRequest($conn, $svc, $grantId ?: null, $personId, $action, $userId, $reason, 'manager', $mgr);
            return ['pending' => true];
        }
        // TRAP: an owner never gives THEMSELVES access with nobody else deciding. With a second
        // approval above, somebody else decides; here nobody would, so they ask the service desk.
        if ($action === 'add' && $personId === $userId) {
            throw new ServiceError('forbidden', 'self_add', 'You look after this service, so you cannot give yourself access to it. Ask the service desk.');
        }
        self::apply($conn, $svc, $action, $personId, $grantId, $userId, $reason);
        return ['done' => true];
    }

    /** May this person be added to the service? Active, and of the service's company (as peopleToAdd). */
    private static function addable(PDO $conn, array $svc, int $personId): bool
    {
        $isDefault = (int)$svc['tenant_id'] === (int)getDefaultTenantId($conn);
        $s = $conn->prepare("SELECT 1 FROM users WHERE id = ? AND is_active = 1 AND (tenant_id = ?" . ($isDefault ? ' OR tenant_id IS NULL' : '') . ")");
        $s->execute([$personId, (int)$svc['tenant_id']]);
        return (bool)$s->fetchColumn();
    }

    /**
     * The owner changes when a member's access ends, or extends it (stage 4). Not on a service
     * whose owner changes need the line manager's second approval: extending is giving access
     * for longer, and that service says the owner does not give access alone.
     */
    public static function setEnd(PDO $conn, int $userId, int $grantId, string $until): void
    {
        $g = self::grantRow($conn, $grantId);
        if (!$g || !self::owns($conn, $userId, (int)$g['service_id'])) throw new ServiceError('not_found', 'not_found', 'That member was not found.');
        $svc = self::serviceRow($conn, (int)$g['service_id']);
        if ($svc['owner_change_mode'] === 'manager') throw new ServiceError('forbidden', 'second_approval', 'This service needs a second approval for changes, so ask the service desk to change when the access ends.');
        AccessServicesService::setEnd($conn, $grantId, $until, ['user' => $userId]);
    }

    /** Decide a request waiting for this person (the owner's, or the line manager's second approval). */
    public static function decide(PDO $conn, int $userId, int $requestId, bool $approve, string $note): array
    {
        $s = $conn->prepare('SELECT * FROM access_requests WHERE id = ?');
        $s->execute([$requestId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        $mine = $r && $r['state'] === 'pending' && (
            ($r['waits_for'] === 'owner' && self::owns($conn, $userId, (int)$r['service_id'])) ||
            ($r['waits_for'] === 'manager' && (int)$r['approver_user_id'] === $userId) ||
            ($r['waits_for'] === 'approvers' && self::mayApprove($conn, $userId, $r)));   // GH #574
        if (!$mine) throw new ServiceError('not_found', 'not_found', 'That request is not waiting for you.');
        if ((int)$r['requested_by_user_id'] === $userId && (int)$r['user_id'] !== $userId) {
            throw new ServiceError('validation', 'invalid_field', 'Somebody else decides a change you asked for.');
        }
        $note = mb_substr(trim($note), 0, 500);
        $conn->prepare("UPDATE access_requests SET state = ?, decided_by_user_id = ?, decided_datetime = UTC_TIMESTAMP(), decision_note = ? WHERE id = ? AND state = 'pending'")
             ->execute([$approve ? 'approved' : 'rejected', $userId, $note !== '' ? $note : null, $requestId]);
        if ($approve) {
            $svc = self::serviceRow($conn, (int)$r['service_id']);
            $reason = trim((string)$r['reason']) ?: 'Approved on the portal.';
            self::apply($conn, $svc, (string)$r['action'], (int)$r['user_id'], (int)($r['grant_id'] ?? 0), (int)$r['requested_by_user_id'], $reason, $userId);
        }
        return ['state' => $approve ? 'approved' : 'rejected'];
    }

    // ─── Internals ───────────────────────────────────────────────────────────

    /** Carry out an approved change through stage 1's grant() / remove(). */
    private static function apply(PDO $conn, array $svc, string $action, int $personId, int $grantId, int $byUserId, string $reason, ?int $approverId = null): void
    {
        if ($action === 'add') {
            AccessServicesService::grant($conn, (int)$svc['id'], $personId, ['source' => 'owner', 'by_user_id' => $approverId ?? $byUserId]);
            return;
        }
        if (!$grantId) {
            $g = $conn->prepare("SELECT id FROM access_grants WHERE service_id = ? AND user_id = ? AND state <> 'removed' ORDER BY id DESC LIMIT 1");
            $g->execute([(int)$svc['id'], $personId]);
            $grantId = (int)$g->fetchColumn();
        }
        if ($grantId) AccessServicesService::remove($conn, $grantId, ['source' => $personId === $byUserId ? 'request' : 'owner', 'reason' => $reason, 'by_user_id' => $approverId ?? $byUserId]);
    }

    /**
     * A removal decided in an access review, when Access -> Settings says it goes through the
     * service's own approval and the reviewer is not its owner (Access-Module-Design answer 6):
     * a request waiting for the owner, exactly as the portal's own giving-up makes one.
     */
    public static function requestFromReview(PDO $conn, array $svc, int $grantId, int $personId, int $byUserId, string $reason): void
    {
        self::newRequest($conn, $svc, $grantId, $personId, 'remove', $byUserId, mb_substr($reason, 0, 500), 'owner', (int)$svc['owner_user_id']);
    }

    private static function newRequest(PDO $conn, array $svc, ?int $grantId, int $personId, string $action, int $byUserId, string $reason, string $waitsFor, ?int $approverId): void
    {
        $conn->prepare("INSERT INTO access_requests (service_id, grant_id, user_id, action, requested_by_user_id, reason, waits_for, approver_user_id, state, created_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', UTC_TIMESTAMP())")
             ->execute([(int)$svc['id'], $grantId, $personId, $action, $byUserId, $reason !== '' ? $reason : null, $waitsFor, $approverId]);
    }

    /** Requests waiting for this person: as an owner (of one service, or all theirs), or as a line manager. */
    private static function requestsFor(PDO $conn, int $userId, string $waitsFor, ?int $serviceId = null): array
    {
        if ($waitsFor === 'owner') {
            $ids = $serviceId !== null ? [$serviceId] : self::ownedServiceIds($conn, $userId);
            if (!$ids) return [];
            $where = "r.waits_for = 'owner' AND r.service_id IN (" . implode(',', array_map('intval', $ids)) . ')';
            $args = [];
        } elseif ($waitsFor === 'approvers') {
            // GH #574: the services this person is an access approver of; a request they made,
            // or that is for them, is never theirs to decide (filtered below by mayApprove()).
            if (!AccessServicesService::approversReady($conn)) return [];
            $where = "r.waits_for = 'approvers'";
            $args = [];
        } else {
            $where = "r.waits_for = 'manager' AND r.approver_user_id = ?";
            $args = [$userId];
        }
        $s = $conn->prepare("SELECT r.id, r.action, r.reason, r.created_datetime, r.requested_by_user_id, r.user_id, r.service_id, s.name AS service,
                                    COALESCE(NULLIF(p.preferred_name, ''), NULLIF(p.display_name, ''), p.email) AS person,
                                    COALESCE(NULLIF(b.preferred_name, ''), NULLIF(b.display_name, ''), b.email) AS asked_by
                               FROM access_requests r JOIN access_services s ON s.id = r.service_id
                               JOIN users p ON p.id = r.user_id JOIN users b ON b.id = r.requested_by_user_id
                              WHERE r.state = 'pending' AND $where ORDER BY r.id");
        $s->execute($args);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        if ($waitsFor === 'approvers') $rows = array_values(array_filter($rows, fn($r) => self::mayApprove($conn, $userId, $r)));
        return array_map(fn($r) => ['id' => (int)$r['id'], 'action' => $r['action'], 'service' => $r['service'], 'person' => $r['person'],
            'asked_by' => $r['asked_by'], 'own' => (int)$r['requested_by_user_id'] === (int)$r['user_id'], 'reason' => $r['reason'],
            'created' => $r['created_datetime'], 'mine' => (int)$r['requested_by_user_id'] === $userId], $rows);
    }

    /**
     * GH #574: may this person decide this 'approvers' request now? An access approver of
     * its service, never the one who asked nor the person it is for - worked out at each
     * decision, like a catalogue step's people.
     *
     * @param array $r  the access_requests row (service_id, requested_by_user_id, user_id)
     */
    private static function mayApprove(PDO $conn, int $userId, array $r): bool
    {
        $sid = (int)($r['service_id'] ?? 0);
        if ($sid <= 0) {
            $q = $conn->prepare('SELECT service_id FROM access_requests WHERE id = ?');
            $q->execute([(int)$r['id']]);
            $sid = (int)$q->fetchColumn();
        }
        return in_array($userId, AccessServicesService::approverPeople($conn, $sid, [(int)$r['requested_by_user_id'], (int)$r['user_id']]), true);
    }

    private static function pendingFor(PDO $conn, int $grantId): bool
    {
        $s = $conn->prepare("SELECT 1 FROM access_requests WHERE grant_id = ? AND state = 'pending' LIMIT 1");
        $s->execute([$grantId]);
        return (bool)$s->fetchColumn();
    }

    private static function grantRow(PDO $conn, int $id): ?array
    {
        $s = $conn->prepare('SELECT * FROM access_grants WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function serviceRow(PDO $conn, int $id): array
    {
        $s = $conn->prepare('SELECT * FROM access_services WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'That service was not found.');
        return $r;
    }
}
