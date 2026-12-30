<?php
/**
 * AccessServicesService - access services (GH #505, wiki Access-Services-Design).
 *
 * An access service is something people can have access to - "the finance share",
 * "SAP read only" - with an owner, a deputy and the group(s) whose members have it.
 * Approving a catalogue request for an item that grants a service adds the requester
 * to its groups, and FreeITSM keeps the record of who has what and why.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE PIECES
 *
 *   access_services        the service: owner (person or people group), deputy,
 *                          company, and the removal / owner-change choices
 *   access_service_groups  its group(s), each with HOW membership is changed:
 *                          entra (Microsoft Graph) | manual (a task for a team);
 *                          ldap and workflow arrive in stage 2
 *   access_grants          who has it: one row per person per spell of access
 *   access_changes         every change made or tried - the work queue AND the log
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE RULES (design page, "In plain words")
 *
 *   1. Nothing changes on upgrade, and nothing is written to a directory until an
 *      administrator turns writes on for that connection (access_entra.php).
 *   2. Nobody is added or removed without a reason on record: an approved request,
 *      or a named person's own action (an analyst here; the owner from stage 3).
 *   3. 🔴 A change that fails is NEVER silent: it is a row in access_changes with the
 *      directory's own words, the grant shows Failed with Try again, the people who
 *      manage access services get a bell, and it counts on Watchtower's Workflows card.
 *   4. The directory stays the truth about membership. After each import the records
 *      are compared with the group: someone added in Entra directly shows as "found in
 *      the directory"; someone taken out there is marked "removed in the directory".
 *      FreeITSM never removes anybody because a comparison said so.
 *   5. Choosing, not typing: groups are picked from what the import brought in.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * 🔑 A CHANGE RUNS AFTER THE DECISION IS COMMITTED, never inside it: a slow or failing
 * directory must not undo an approval. A failed add leaves the request approved - the
 * decision was right, the directory said no.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';

class AccessServicesService
{
    const NAME_MAX = 150;
    const DESC_MAX = 1000;
    const GROUPS_MAX = 10;
    /** The ways a group's membership can be changed. Stage 2 adds ldap and workflow. */
    // GH #505 stage 2: 'ldap' (Active Directory, includes/access_ldap.php) and 'workflow'
    // (the trigger "Access change approved" - any other system - reported back over REST).
    const METHODS = ['entra', 'ldap', 'workflow', 'manual'];
    const REMOVAL_MODES = ['none', 'owner', 'form'];
    const OWNER_CHANGE_MODES = ['immediate', 'manager'];
    /** States in which a person counts as having the service (or about to). */
    const LIVE_STATES = ['adding', 'active', 'removing', 'failed'];

    // ─────────────────────────────────────────────────────────────────────────
    //  Availability
    // ─────────────────────────────────────────────────────────────────────────

    /** Has Database Verification created the tables yet? Before it, nothing here exists. */
    public static function ready(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try {
                $conn->query('SELECT 1 FROM access_services LIMIT 0');
                $conn->query('SELECT 1 FROM access_changes LIMIT 0');
                $ok[$k] = true;
            } catch (Throwable $e) {
                $ok[$k] = false;
            }
        }
        return $ok[$k];
    }

    /** ...and the forms / form_submissions columns that tie a catalogue item to a service. */
    public static function formsReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try {
                $ok[$k] = self::ready($conn) && (int)$conn->query(
                    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                        AND column_name = 'access_service_id' AND table_name IN ('forms', 'form_submissions')"
                )->fetchColumn() === 2;
            } catch (Throwable $e) {
                $ok[$k] = false;
            }
        }
        return $ok[$k];
    }

    /**
     * GH #572: forms.access_recipient_question and form_submissions.access_recipient_user_id
     * - access requested FOR someone else. Before Database Verification neither is read or
     * written, and every request gives the access to the person who asked, as before.
     */
    public static function recipientReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try {
                $ok[$k] = self::formsReady($conn) && (int)$conn->query(
                    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                        AND ((table_name = 'forms' AND column_name = 'access_recipient_question')
                          OR (table_name = 'form_submissions' AND column_name = 'access_recipient_user_id'))"
                )->fetchColumn() === 2;
            } catch (Throwable $e) {
                $ok[$k] = false;
            }
        }
        return $ok[$k];
    }

    /**
     * GH #574: access_service_approvers and access_services.changes_need_request. Before
     * Database Verification neither exists: no "access approvers" step can be chosen and
     * direct adds work as before.
     */
    public static function approversReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try {
                $conn->query('SELECT 1 FROM access_service_approvers LIMIT 0');
                $conn->query('SELECT changes_need_request FROM access_services LIMIT 0');
                $ok[$k] = true;
            } catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /**
     * GH #574: a service's access approvers, for the editor and the page.
     *
     * @return array{users: list<array{id:int, name:string, left:bool}>, groups: list<array{id:int, name:string}>}
     */
    public static function approversOf(PDO $conn, int $serviceId): array
    {
        $out = ['users' => [], 'groups' => []];
        if (!self::approversReady($conn) || $serviceId <= 0) return $out;
        $st = $conn->prepare("SELECT a.member_type, a.member_id, COALESCE(NULLIF(u.display_name, ''), u.email) AS uname, u.is_active, g.name AS gname
                                FROM access_service_approvers a
                           LEFT JOIN users u ON a.member_type = 'user' AND u.id = a.member_id
                           LEFT JOIN knowledge_user_groups g ON a.member_type = 'group' AND g.id = a.member_id
                               WHERE a.service_id = ? ORDER BY a.member_type DESC, a.id");
        $st->execute([$serviceId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['member_type'] === 'user' && $r['uname'] !== null) $out['users'][] = ['id' => (int)$r['member_id'], 'name' => (string)$r['uname'], 'left' => !(int)$r['is_active']];
            if ($r['member_type'] === 'group' && $r['gname'] !== null) $out['groups'][] = ['id' => (int)$r['member_id'], 'name' => (string)$r['gname']];
        }
        return $out;
    }

    /**
     * GH #574: who may approve for this service RIGHT NOW - its approver people and the
     * current members of its approver groups, active only, never anyone in $exclude (the
     * requester, the person the access is for). Asked at every decision, like a team's
     * members: somebody who joins the board can decide, somebody who leaves cannot.
     *
     * @param int[] $exclude
     * @return int[] users.id
     */
    public static function approverPeople(PDO $conn, int $serviceId, array $exclude = []): array
    {
        if (!self::approversReady($conn) || $serviceId <= 0) return [];
        $st = $conn->prepare("SELECT u.id FROM access_service_approvers a JOIN users u ON u.id = a.member_id AND u.is_active = 1
                               WHERE a.service_id = ? AND a.member_type = 'user'
                              UNION
                              SELECT u.id FROM access_service_approvers a
                                JOIN knowledge_user_groups g ON g.id = a.member_id AND g.is_active = 1
                                JOIN knowledge_user_group_members m ON m.group_id = g.id AND m.member_type = 'user'
                                     AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())
                                JOIN users u ON u.id = m.member_id AND u.is_active = 1
                               WHERE a.service_id = ? AND a.member_type = 'group'");
        $st->execute([$serviceId, $serviceId]);
        $ex = array_flip(array_filter(array_map('intval', $exclude)));
        return array_values(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), fn($id) => !isset($ex[$id])));
    }

    /**
     * GH #574: an emergency add went past "Changes need an approved request" - on the service's
     * audit trail (field 'emergency_add': who, and why) and on the owner's portal bell at once
     * (the owner person, or every member of the owner group, and the deputy). Best-effort after
     * the grant; a failure to tell is logged, never undoes the add.
     */
    public static function emergencyAdded(PDO $conn, ActorContext $actor, int $serviceId, int $userId, string $reason): void
    {
        try {
            $svc = self::loadRow($conn, $serviceId);
            $u = $conn->prepare("SELECT COALESCE(NULLIF(display_name, ''), email) FROM users WHERE id = ?");
            $u->execute([$userId]);
            $person = (string)$u->fetchColumn();
            self::audit($conn, $serviceId, $svc['name'] ?? null, $actor->actorId ?: null, $actor->source ?? 'ui',
                [['emergency_add', null, mb_substr($person . ' - ' . $reason, 0, 500)]]);
            $tell = [];
            if (!empty($svc['owner_user_id'])) $tell[] = (int)$svc['owner_user_id'];
            if (!empty($svc['owner_group_id'])) {
                $m = $conn->prepare("SELECT m.member_id FROM knowledge_user_group_members m JOIN users x ON x.id = m.member_id AND x.is_active = 1
                                      WHERE m.group_id = ? AND m.member_type = 'user' AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())");
                $m->execute([(int)$svc['owner_group_id']]);
                $tell = array_merge($tell, array_map('intval', $m->fetchAll(PDO::FETCH_COLUMN)));
            }
            if (!empty($svc['deputy_user_id'])) $tell[] = (int)$svc['deputy_user_id'];
            require_once __DIR__ . '/notifications.php';
            require_once __DIR__ . '/../i18n.php';
            foreach (array_unique($tell) as $uid) {
                NotificationsService::notify($conn, [
                    'portal_user_id' => $uid, 'event_type' => 'access.emergency_add', 'entity_type' => 'access_service_owned',
                    'entity_id' => $serviceId, 'entity_ref' => $person, 'title' => (string)($svc['name'] ?? ''),   // the ref names who was added
                    'body' => I18n::tFor(NotificationsService::portalLanguage($conn, $uid), 'access.emergency.body', ['person' => $person, 'by' => $actor->actorName ?: '-', 'reason' => $reason]),
                    'actor_name' => $actor->actorName ?: null,
                ]);
            }
        } catch (Throwable $e) {
            error_log('[access] emergency add on service ' . $serviceId . ': ' . $e->getMessage());
        }
    }

    /** GH #574: do direct adds to this service need an approved request? */
    public static function needsRequest(PDO $conn, int $serviceId): bool
    {
        if (!self::approversReady($conn) || $serviceId <= 0) return false;
        $st = $conn->prepare('SELECT changes_need_request FROM access_services WHERE id = ?');
        $st->execute([$serviceId]);
        return (bool)(int)$st->fetchColumn();
    }

    /**
     * GH #574: replace a service's access approvers from a save payload: [{type: user|group, id}].
     * People must be active and in the service's company; groups must exist and be active.
     */
    private static function storeApprovers(PDO $conn, int $serviceId, int $tenantId, $raw): void
    {
        if (!is_array($raw)) throw new ServiceError('validation', 'invalid_field', 'approvers must be a list.');
        $rows = [];
        foreach (array_slice($raw, 0, 50) as $a) {
            $type = is_array($a) ? (string)($a['type'] ?? '') : '';
            $id = is_array($a) ? (int)($a['id'] ?? 0) : 0;
            if ($id <= 0 || !in_array($type, ['user', 'group'], true)) continue;
            if ($type === 'user') {
                $u = $conn->prepare('SELECT tenant_id, is_active, COALESCE(NULLIF(display_name, \'\'), email) AS n FROM users WHERE id = ?');
                $u->execute([$id]);
                $p = $u->fetch(PDO::FETCH_ASSOC);
                if (!$p) throw new ServiceError('validation', 'invalid_field', 'An access approver was not found.');
                if (!(int)$p['is_active']) throw new ServiceError('validation', 'invalid_field', $p['n'] . ' has been deactivated, so cannot be an access approver.');
                if (self::personCompany($conn, $p['tenant_id'] !== null ? (int)$p['tenant_id'] : null) !== $tenantId) {
                    throw new ServiceError('validation', 'invalid_field', $p['n'] . ' belongs to another company, so cannot be an access approver of this service.');
                }
            } else {
                $g = $conn->prepare('SELECT 1 FROM knowledge_user_groups WHERE id = ? AND is_active = 1');
                $g->execute([$id]);
                if (!$g->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That people group was not found.');
            }
            $rows["$type:$id"] = [$type, $id];
        }
        $conn->prepare('DELETE FROM access_service_approvers WHERE service_id = ?')->execute([$serviceId]);
        $ins = $conn->prepare('INSERT INTO access_service_approvers (service_id, member_type, member_id) VALUES (?, ?, ?)');
        foreach ($rows as [$type, $id]) $ins->execute([$serviceId, $type, $id]);
    }

    /** access_services.grant_without_approval - read and written only once Verification added it. */
    /** Does access_services have review_months yet (access reviews, Access-Module-Design stage 2)? */
    public static function reviewColReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT review_months FROM access_services LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /** Has Database Verification added access_services.sensitivity (stage 3)? */
    public static function sensColReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT sensitivity FROM access_services LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /** Has Database Verification added the time-limited access columns (stage 4)? */
    public static function expiryReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT default_days FROM access_services LIMIT 0'); $conn->query('SELECT expiry_reminded_datetime FROM access_grants LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /** The choices for "Access lasts", in days; null (until removed) is the default. */
    public const DEFAULT_DAYS = [30, 90, 180, 365];

    /**
     * A date a person typed or picked, as 'Y-m-d', or null for "until removed". Refused when it
     * is not a real date or is already past: access that ends in the past is no access at all.
     */
    public static function cleanEndDate($v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
        if (!$d || $d->format('Y-m-d') !== $v) throw new ServiceError('validation', 'invalid_field', 'Choose a real date for when the access ends.');
        if ($v <= gmdate('Y-m-d')) throw new ServiceError('validation', 'invalid_field', 'The access must end after today.');
        return $v;
    }

    /**
     * Change when one person's access ends (null = until removed). Recorded in the service's
     * audit trail as "Name: date". $by: ['analyst' => id] or ['user' => id] (the owner, on the portal).
     */
    public static function setEnd(PDO $conn, int $grantId, ?string $until, array $by): void
    {
        if (!self::expiryReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first.');
        $until = self::cleanEndDate($until);
        $s = $conn->prepare("SELECT g.*, s.name AS service_name, COALESCE(NULLIF(u.display_name, ''), u.email) AS person
                               FROM access_grants g JOIN access_services s ON s.id = g.service_id JOIN users u ON u.id = g.user_id WHERE g.id = ?");
        $s->execute([$grantId]);
        $g = $s->fetch(PDO::FETCH_ASSOC);
        if (!$g || !in_array($g['state'], ['active', 'adding'], true)) throw new ServiceError('not_found', 'not_found', 'That access was not found.');
        $old = $g['expires_at'] ? substr((string)$g['expires_at'], 0, 10) : null;
        if ($old === $until) return;
        $conn->prepare('UPDATE access_grants SET expires_at = ?, expiry_reminded_datetime = NULL WHERE id = ?')->execute([$until ? "$until 00:00:00" : null, $grantId]);
        self::audit($conn, (int)$g['service_id'], $g['service_name'], $by['analyst'] ?? null, 'ui',
            [['access_ends', $g['person'] . ': ' . ($old ?? '-'), $g['person'] . ': ' . ($until ?? '-')]]);
    }

    /** Has Database Verification added access_services.policy_course_id (stage 4)? */
    public static function policyColReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT policy_course_id FROM access_services LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /** An active LMS policy course's title, or null. */
    private static function policyTitle(PDO $conn, ?int $courseId): ?string
    {
        if (!$courseId) return null;
        try {
            $s = $conn->prepare("SELECT title FROM lms_courses WHERE id = ? AND content_type = 'policy' AND is_active = 1");
            $s->execute([$courseId]);
            $t = $s->fetchColumn();
            return $t === false ? null : (string)$t;
        } catch (Throwable $e) { return null; }
    }

    /** The active LMS policies a service can require: [[id, title]]. Empty without the LMS. */
    public static function policyChoices(PDO $conn): array
    {
        try {
            return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title']],
                $conn->query("SELECT id, title FROM lms_courses WHERE content_type = 'policy' AND is_active = 1 ORDER BY title")->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) { return []; }
    }

    /**
     * Has this portal user accepted the service's policy (a version that still counts)? True
     * when the service needs none, or its policy is no longer an active policy - a retired
     * policy must not hold access up for ever.
     */
    public static function policyAccepted(PDO $conn, array $svc, int $userId): bool
    {
        if (!self::policyColReady($conn) || empty($svc['policy_course_id'])) return true;
        try {
            require_once __DIR__ . '/../lms/policies.php';
            require_once __DIR__ . '/../lms_access.php';
            $course = lmsPolicyCourse($conn, (int)$svc['policy_course_id']);
            if (!$course) return true;
            $learner = LmsLearner::user($userId);
            if (!$learner) return false;
            $a = lmsPolicyLatestAcceptance($conn, $course, $learner);
            return $a !== null && !empty($a['counts']);
        } catch (Throwable $e) {
            error_log('access policy check: ' . $e->getMessage());
            return true;   // never hold access up because the LMS is broken - the error is logged
        }
    }

    /**
     * The person has accepted a policy (called by lmsPolicyAccept()): every access that was
     * waiting for it is now given, the normal way.
     */
    public static function afterPolicyAccepted(PDO $conn, int $userId, int $courseId): int
    {
        if (!self::policyColReady($conn)) return 0;
        $s = $conn->prepare("SELECT g.id, g.service_id, g.granted_by_analyst_id, g.granted_by_user_id, g.submission_id
                               FROM access_grants g JOIN access_services s ON s.id = g.service_id
                              WHERE g.user_id = ? AND g.state = 'policy' AND s.policy_course_id = ?");
        $s->execute([$userId, $courseId]);
        $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $svc = self::loadRow($conn, (int)$g['service_id']);
            $groups = self::groupsFor($conn, [(int)$g['service_id']])[(int)$g['service_id']] ?? [];
            $u = $conn->prepare('SELECT id, display_name, email FROM users WHERE id = ?');
            $u->execute([$userId]);
            $person = $u->fetch(PDO::FETCH_ASSOC);
            if (!$svc || !$groups || !$person) continue;
            $why = ['by_analyst_id' => $g['granted_by_analyst_id'], 'by_user_id' => $g['granted_by_user_id'], 'submission_id' => $g['submission_id']];
            $conn->beginTransaction();
            try {
                $conn->prepare("UPDATE access_grants SET state = 'adding' WHERE id = ? AND state = 'policy'")->execute([(int)$g['id']]);
                $changeIds = self::queueChanges($conn, (int)$g['id'], $svc, $groups, $person, 'add', $why);
                $conn->commit();
            } catch (Throwable $e) {
                if ($conn->inTransaction()) $conn->rollBack();
                error_log('access after policy: ' . $e->getMessage());
                continue;
            }
            foreach ($changeIds as $cid) self::runChange($conn, $cid);
            self::settleGrant($conn, (int)$g['id']);
            $n++;
        }
        return $n;
    }

    /** Has Database Verification added access_services.knowledge_article_id (stage 4)? */
    public static function kbColReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT knowledge_article_id FROM access_services LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /** A Knowledge article's title, or null when there is none (or it has been deleted). */
    private static function articleTitle(PDO $conn, ?int $id): ?string
    {
        if (!$id) return null;
        try {
            $s = $conn->prepare('SELECT title FROM knowledge_articles WHERE id = ?');
            $s->execute([$id]);
            $t = $s->fetchColumn();
            return $t === false ? null : (string)$t;
        } catch (Throwable $e) { return null; }
    }

    /** Is the audit table there (Database Verification run since it was added)? */
    public static function auditReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT 1 FROM access_audit LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /**
     * A service's own settings as a person reads them - names, not ids - so the audit trail
     * still says "Claire Davies" after Claire's account is gone. Enum fields keep their code;
     * the History tab shows the editor's own label for it.
     */
    private static function auditSnapshot(PDO $conn, int $id): array
    {
        $r = self::loadRow($conn, $id);
        if (!$r) return [];
        $form = null;
        if (!empty($r['removal_form_id'])) {
            $f = $conn->prepare('SELECT title FROM forms WHERE id = ?');
            $f->execute([(int)$r['removal_form_id']]);
            $form = $f->fetchColumn() ?: ('#' . (int)$r['removal_form_id']);
        }
        $groups = [];
        foreach (self::groupsFor($conn, [$id])[$id] ?? [] as $g) {
            $groups[] = ($g['group_name'] ?? $g['label'] ?? '?') . ' (' . $g['method'] . ')';
        }
        $person = fn($name, $email) => $name ?: ($email ?: null);
        return [
            'name'                   => $r['name'],
            'description'            => $r['description'],
            'owner'                  => $person($r['owner_name'], $r['owner_email']) ?? $r['owner_group_name'],
            'deputy'                 => $person($r['deputy_name'], $r['deputy_email']),
            'groups'                 => $groups ? implode(', ', $groups) : null,
            'removal_mode'           => $r['removal_mode'],
            'removal_form'           => $form,
            'min_members'            => $r['min_members'] !== null ? (string)(int)$r['min_members'] : null,
            'owner_change_mode'      => $r['owner_change_mode'],
            'is_active'              => (string)(int)$r['is_active'],
            'grant_without_approval' => array_key_exists('grant_without_approval', $r) ? (string)(int)$r['grant_without_approval'] : null,
            'review_months'          => array_key_exists('review_months', $r) ? (string)(int)$r['review_months'] : null,
            'sensitivity'            => $r['sensitivity'] ?? null,
            'knowledge_article'      => isset($r['knowledge_article_id']) ? self::articleTitle($conn, (int)$r['knowledge_article_id']) : null,
            'default_days'           => isset($r['default_days']) ? (string)(int)$r['default_days'] : null,
            'policy'                 => isset($r['policy_course_id']) ? self::policyTitle($conn, (int)$r['policy_course_id']) : null,
        ];
    }

    /**
     * Write audit rows. $rows: [field, old, new]. service_id NULL = Access -> Settings.
     * TRAP: never inside a caller's rolled-back transaction - save() writes after commit, so
     * a save that failed leaves no "changed" row behind.
     */
    public static function audit(PDO $conn, ?int $serviceId, ?string $serviceName, ?int $analystId, string $source, array $rows): void
    {
        if (!$rows || !self::auditReady($conn)) return;
        $st = $conn->prepare('INSERT INTO access_audit (service_id, service_name, analyst_id, field_name, old_value, new_value, source) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $cut = fn($v) => $v === null ? null : mb_substr((string)$v, 0, 500);
        foreach ($rows as [$field, $old, $new]) {
            $st->execute([$serviceId, $serviceName !== null ? mb_substr($serviceName, 0, 150) : null, $analystId ?: null, $field, $cut($old), $cut($new), $source === 'api' ? 'api' : 'ui']);
        }
    }

    /** The audit rows for one service (newest first), or for Access -> Settings when $serviceId is null. */
    public static function auditTrail(PDO $conn, ?int $serviceId, int $limit = 500): array
    {
        if (!self::auditReady($conn)) return [];
        $st = $conn->prepare('SELECT a.id, a.field_name, a.old_value, a.new_value, a.source, a.created_datetime, an.full_name AS analyst
                                FROM access_audit a LEFT JOIN analysts an ON an.id = a.analyst_id
                               WHERE ' . ($serviceId === null ? 'a.service_id IS NULL' : 'a.service_id = ?') . '
                            ORDER BY a.created_datetime DESC, a.id DESC LIMIT ' . max(1, min(2000, $limit)));
        $st->execute($serviceId === null ? [] : [$serviceId]);
        return array_map(fn($r) => ['field' => $r['field_name'], 'old' => $r['old_value'], 'new' => $r['new_value'],
            'by' => $r['analyst'], 'source' => $r['source'], 'when' => $r['created_datetime']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function grantColReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT grant_without_approval FROM access_services LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    /**
     * May a catalogue item that asks for NO approval give this service at once? The
     * service's own choice (a free subscription: yes; the finance share: no). Off by default.
     */
    public static function givesWithoutApproval(PDO $conn, int $serviceId): bool
    {
        if (!self::ready($conn) || !self::grantColReady($conn) || $serviceId <= 0) return false;
        $st = $conn->prepare('SELECT grant_without_approval FROM access_services WHERE id = ? AND is_active = 1');
        $st->execute([$serviceId]);
        return (bool)(int)$st->fetchColumn();
    }

    /** directory_groups.on_prem_synced / role_assignable (GH #505) - read only when there. */
    public static function groupFlagsReady(PDO $conn): bool
    {
        static $ok = [];
        $k = spl_object_id($conn);
        if (!isset($ok[$k])) {
            try { $conn->query('SELECT on_prem_synced, role_assignable FROM directory_groups LIMIT 0'); $ok[$k] = true; }
            catch (Throwable $e) { $ok[$k] = false; }
        }
        return $ok[$k];
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Companies (the cost-centre rules: a service is always ONE company's)
    // ─────────────────────────────────────────────────────────────────────────

    /** The companies this caller may manage services for: [[id, name, is_default], ...]. */
    public static function companiesFor(PDO $conn, ActorContext $actor): array
    {
        $out = [];
        foreach (getAllTenants($conn) as $t) {
            if (self::canReach($actor, (int)$t['id'])) {
                $out[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'is_default' => (bool)(int)($t['is_default'] ?? 0)];
            }
        }
        if (!$out) $out[] = ['id' => (int)getDefaultTenantId($conn), 'name' => 'Default', 'is_default' => true];
        return $out;
    }

    private static function canReach(ActorContext $actor, int $tenantId): bool
    {
        return $actor->companyScope === null || in_array($tenantId, array_map('intval', $actor->companyScope), true);
    }

    private static function assertCompany(PDO $conn, ActorContext $actor, int $tenantId): void
    {
        $known = tenancyTablesReady($conn) ? getTenantById($conn, $tenantId) !== null : $tenantId === (int)getDefaultTenantId($conn);
        if (!$known) throw new ServiceError('validation', 'invalid_field', "Unknown company id: {$tenantId}");
        if (!self::canReach($actor, $tenantId)) throw new ServiceError('forbidden', 'forbidden', 'You cannot manage access services for that company.');
    }

    /** A person's company - NULL counts as the Default company's, as everywhere else. */
    private static function personCompany(PDO $conn, ?int $tenantId): int
    {
        return $tenantId === null ? (int)getDefaultTenantId($conn) : $tenantId;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Reads
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Every service the caller can reach (or one company's), with owner, deputy,
     * groups and counts - for the Access services list.
     *
     * @param ?int $tenantId  one company, or null for every company the caller reaches
     */
    public static function listServices(PDO $conn, ActorContext $actor, ?int $tenantId = null): array
    {
        if (!self::ready($conn)) return [];
        $where = [];
        $args = [];
        if ($tenantId !== null) {
            self::assertCompany($conn, $actor, $tenantId);
            $where[] = 's.tenant_id = ?';
            $args[] = $tenantId;
        } elseif ($actor->companyScope !== null) {
            $ids = array_map('intval', $actor->companyScope) ?: [0];
            $where[] = 's.tenant_id IN (' . implode(',', $ids) . ')';
        }
        $st = $conn->prepare(
            "SELECT s.*, t.name AS company_name,
                    ou.display_name AS owner_name, ou.email AS owner_email, ou.is_active AS owner_active,
                    og.name AS owner_group_name, og.is_active AS owner_group_active,
                    du.display_name AS deputy_name, du.email AS deputy_email, du.is_active AS deputy_active,
                    (SELECT COUNT(*) FROM access_grants g WHERE g.service_id = s.id AND g.state IN ('adding','active','removing','failed')) AS member_count,
                    (SELECT COUNT(*) FROM access_changes c WHERE c.service_id = s.id AND c.state = 'failed') AS failed_count,
                    (SELECT COUNT(*) FROM access_changes c WHERE c.service_id = s.id AND c.state IN ('pending','waiting')) AS waiting_count,
                    (SELECT COUNT(*) FROM access_grants g WHERE g.service_id = s.id AND g.state = 'active' AND g.source = 'directory') AS found_count
               FROM access_services s
          LEFT JOIN tenants t ON t.id = s.tenant_id
          LEFT JOIN users ou ON ou.id = s.owner_user_id
          LEFT JOIN knowledge_user_groups og ON og.id = s.owner_group_id
          LEFT JOIN users du ON du.id = s.deputy_user_id"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . "
           ORDER BY s.is_active DESC, s.name"
        );
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $groups = self::groupsFor($conn, array_map(fn($r) => (int)$r['id'], $rows));
        $forms = self::formsFor($conn, array_map(fn($r) => (int)$r['id'], $rows));
        return array_map(fn($r) => self::shape($conn, $r, $groups[(int)$r['id']] ?? [], $forms[(int)$r['id']] ?? []), $rows);
    }

    /**
     * One service, or not_found (also when it is in a company the caller cannot reach).
     */
    public static function load(PDO $conn, ActorContext $actor, int $id): array
    {
        $raw = self::loadRow($conn, $id);
        if (!$raw || !self::canReach($actor, (int)$raw['tenant_id'])) {
            throw new ServiceError('not_found', 'not_found', 'Access service not found.');
        }
        return self::shape($conn, $raw, self::groupsFor($conn, [$id])[$id] ?? [], self::formsFor($conn, [$id])[$id] ?? []);
    }

    /** The bare row with names, no company check - for the engine. */
    private static function loadRow(PDO $conn, int $id): ?array
    {
        if (!self::ready($conn) || $id <= 0) return null;
        $st = $conn->prepare(
            "SELECT s.*, t.name AS company_name,
                    ou.display_name AS owner_name, ou.email AS owner_email, ou.is_active AS owner_active,
                    og.name AS owner_group_name, og.is_active AS owner_group_active,
                    du.display_name AS deputy_name, du.email AS deputy_email, du.is_active AS deputy_active,
                    (SELECT COUNT(*) FROM access_grants g WHERE g.service_id = s.id AND g.state IN ('adding','active','removing','failed')) AS member_count,
                    (SELECT COUNT(*) FROM access_changes c WHERE c.service_id = s.id AND c.state = 'failed') AS failed_count,
                    (SELECT COUNT(*) FROM access_changes c WHERE c.service_id = s.id AND c.state IN ('pending','waiting')) AS waiting_count,
                    (SELECT COUNT(*) FROM access_grants g WHERE g.service_id = s.id AND g.state = 'active' AND g.source = 'directory') AS found_count
               FROM access_services s
          LEFT JOIN tenants t ON t.id = s.tenant_id
          LEFT JOIN users ou ON ou.id = s.owner_user_id
          LEFT JOIN knowledge_user_groups og ON og.id = s.owner_group_id
          LEFT JOIN users du ON du.id = s.deputy_user_id
              WHERE s.id = ?"
        );
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The groups of these services, with each one's directory group and connection.
     *
     * @param int[] $serviceIds
     * @return array<int, list<array>> service id => groups
     */
    private static function groupsFor(PDO $conn, array $serviceIds): array
    {
        if (!$serviceIds) return [];
        $flags = self::groupFlagsReady($conn) ? 'dg.on_prem_synced, dg.role_assignable' : 'NULL AS on_prem_synced, NULL AS role_assignable';
        $writes = self::writesSql($conn);
        $st = $conn->prepare(
            "SELECT asg.*, dg.display_name AS group_name, dg.external_id, dg.provider_id, dg.is_active AS group_active,
                    dg.member_count AS group_member_count, dg.group_kind, $flags,
                    ap.display_name AS provider_name, ap.protocol AS provider_protocol, $writes,
                    tm.name AS team_name, tm.is_active AS team_active
               FROM access_service_groups asg
          LEFT JOIN directory_groups dg ON dg.id = asg.directory_group_id
          LEFT JOIN auth_providers ap ON ap.id = dg.provider_id
          LEFT JOIN teams tm ON tm.id = asg.manual_team_id
              WHERE asg.service_id IN (" . implode(',', array_map('intval', $serviceIds)) . ")
           ORDER BY asg.sort_order, asg.id"
        );
        $st->execute();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $out[(int)$g['service_id']][] = [
                'id'                 => (int)$g['id'],
                'method'             => (string)$g['method'],
                'directory_group_id' => $g['directory_group_id'] !== null ? (int)$g['directory_group_id'] : null,
                'group_name'         => $g['group_name'],
                'group_active'       => $g['group_active'] === null ? null : (bool)(int)$g['group_active'],
                'group_member_count' => $g['group_member_count'] !== null ? (int)$g['group_member_count'] : null,
                'group_kind'         => $g['group_kind'],
                'on_prem_synced'     => $g['on_prem_synced'] === null ? null : (bool)(int)$g['on_prem_synced'],
                'role_assignable'    => $g['role_assignable'] === null ? null : (bool)(int)$g['role_assignable'],
                'provider_id'        => $g['provider_id'] !== null ? (int)$g['provider_id'] : null,
                'provider_name'      => $g['provider_name'],
                'writes_on'          => (bool)(int)($g['graph_write_enabled'] ?? 0),
                'label'              => $g['label'],
                'manual_team_id'     => $g['manual_team_id'] !== null ? (int)$g['manual_team_id'] : null,
                'team_name'          => $g['team_name'],
                'team_active'        => $g['team_active'] === null ? null : (bool)(int)$g['team_active'],
                'display'            => self::groupDisplay($g),
            ];
        }
        return $out;
    }

    /** What a group is called on screen and in a task: its directory name, else its label. */
    private static function groupDisplay(array $g): string
    {
        $n = trim((string)($g['group_name'] ?? ''));
        if ($n !== '') return $n;
        $l = trim((string)($g['label'] ?? ''));
        return $l !== '' ? $l : '#' . (int)($g['id'] ?? 0);
    }

    /** The current catalogue items that grant each service: service id => [{id, title}]. */
    private static function formsFor(PDO $conn, array $serviceIds): array
    {
        if (!$serviceIds || !self::formsReady($conn)) return [];
        $st = $conn->query(
            "SELECT f.access_service_id, f.id, f.title FROM forms f
              WHERE f.access_service_id IN (" . implode(',', array_map('intval', $serviceIds)) . ")
                AND NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id)
           ORDER BY f.title"
        );
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $out[(int)$f['access_service_id']][] = ['id' => (int)$f['id'], 'title' => $f['title']];
        }
        return $out;
    }

    private static function shape(PDO $conn, array $r, array $groups, array $forms): array
    {
        $person = fn($id, $name, $email, $active) => $id ? ['id' => (int)$id, 'name' => $name ?: $email, 'email' => $email, 'left' => !(int)$active] : null;
        $owner = $person($r['owner_user_id'], $r['owner_name'] ?? null, $r['owner_email'] ?? null, $r['owner_active'] ?? 0);
        $ownerGroup = $r['owner_group_id'] ? ['id' => (int)$r['owner_group_id'], 'name' => $r['owner_group_name'], 'left' => !(int)($r['owner_group_active'] ?? 0)] : null;
        $deputy = $person($r['deputy_user_id'], $r['deputy_name'] ?? null, $r['deputy_email'] ?? null, $r['deputy_active'] ?? 0);
        // "Needs an owner": nobody who could decide - no owner, or one who has left -
        // and no deputy to stand in. Shown on the list, never left to fail silently.
        $ownerOk = ($owner && !$owner['left']) || ($ownerGroup && !$ownerGroup['left']);
        $deputyOk = $deputy && !$deputy['left'];
        return [
            'id'                => (int)$r['id'],
            'tenant_id'         => (int)$r['tenant_id'],
            'company_name'      => $r['company_name'] ?? null,
            'name'              => $r['name'],
            'description'       => $r['description'],
            'owner'             => $owner,
            'owner_group'       => $ownerGroup,
            'deputy'            => $deputy,
            'needs_owner'       => !$ownerOk && !$deputyOk,
            'removal_mode'      => $r['removal_mode'],
            'removal_form_id'   => $r['removal_form_id'] !== null ? (int)$r['removal_form_id'] : null,
            'min_members'       => $r['min_members'] !== null ? (int)$r['min_members'] : null,
            'owner_change_mode' => $r['owner_change_mode'],
            'grant_without_approval' => (bool)(int)($r['grant_without_approval'] ?? 0),
            // GH #574: null before Database Verification (the editor hides both).
            'approvers'         => self::approversReady($conn) ? self::approversOf($conn, (int)$r['id']) : null,
            'changes_need_request' => array_key_exists('changes_need_request', $r) ? (bool)(int)$r['changes_need_request'] : null,
            'review_months'     => isset($r['review_months']) ? (int)$r['review_months'] : null,
            'sensitivity'       => $r['sensitivity'] ?? null,   // low | medium | high (privileged) - null before Database Verification
            'default_days'      => array_key_exists('default_days', $r) ? ($r['default_days'] !== null ? (int)$r['default_days'] : 0) : null,   // stage 4; null = not verified yet
            'policy_course_id'  => array_key_exists('policy_course_id', $r) ? (int)($r['policy_course_id'] ?? 0) : null,     // stage 4; null = not verified yet
            // Stage 4: the Knowledge article on how to use it (My access links to it). Absent before Database Verification.
            'knowledge_article' => array_key_exists('knowledge_article_id', $r)
                ? ($r['knowledge_article_id'] ? ['id' => (int)$r['knowledge_article_id'], 'title' => self::articleTitle($conn, (int)$r['knowledge_article_id'])] : null)
                : false,
            'is_active'         => (bool)(int)$r['is_active'],
            'groups'            => $groups,
            'forms'             => $forms,
            'member_count'      => (int)($r['member_count'] ?? 0),
            'failed_count'      => (int)($r['failed_count'] ?? 0),
            'waiting_count'     => (int)($r['waiting_count'] ?? 0),
            'found_count'       => (int)($r['found_count'] ?? 0),
        ];
    }

    /**
     * The groups an access service can use: what the directory imports brought in,
     * with what Microsoft would refuse and whether writes are on for their connection.
     */
    public static function groupChoices(PDO $conn): array
    {
        try {
            $flags = self::groupFlagsReady($conn) ? 'dg.on_prem_synced, dg.role_assignable' : 'NULL AS on_prem_synced, NULL AS role_assignable';
            $writes = self::writesSql($conn);
            $rows = $conn->query(
                "SELECT dg.id, dg.display_name, dg.description, dg.group_kind, dg.member_count, dg.is_active, $flags,
                        ap.id AS provider_id, ap.display_name AS provider_name, ap.protocol, $writes
                   FROM directory_groups dg JOIN auth_providers ap ON ap.id = dg.provider_id
                  WHERE dg.is_active = 1
               ORDER BY dg.display_name"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        return array_map(fn($g) => [
            'id'             => (int)$g['id'],
            'name'           => $g['display_name'],
            'description'    => $g['description'],
            'kind'           => $g['group_kind'],
            'member_count'   => (int)$g['member_count'],
            'on_prem_synced' => $g['on_prem_synced'] === null ? null : (bool)(int)$g['on_prem_synced'],
            'role_assignable' => $g['role_assignable'] === null ? null : (bool)(int)$g['role_assignable'],
            'provider_id'    => (int)$g['provider_id'],
            'provider_name'  => $g['provider_name'],
            'source'         => self::providerSource($g),
            'writes_on'      => (bool)(int)$g['graph_write_enabled'],
        ], $rows);
    }

    /**
     * Whether a group's connection may change membership, as one column `graph_write_enabled`:
     * Entra's write app, or (stage 2) an LDAP connection's "Change group membership".
     */
    private static function writesSql(PDO $conn): string
    {
        $entra = accessEntraWriteColumnsReadyLight($conn) ? 'ap.graph_write_enabled' : '0';
        require_once __DIR__ . '/../access_ldap.php';
        $ldap = accessLdapColumnsReady($conn) ? 'ap.ldap_write_enabled' : '0';
        return "(CASE WHEN ap.protocol = 'ldap' THEN $ldap ELSE $entra END) AS graph_write_enabled";
    }

    /**
     * Where a directory group came from: 'entra' for an OpenID Connect provider (the
     * only OIDC provider that imports groups is Entra's - entra_sync.php), else the
     * provider's protocol ('ldap' from stage 2).
     */
    private static function providerSource(array $p): string
    {
        return ($p['protocol'] ?? '') === 'oidc' ? 'entra' : (string)($p['protocol'] ?? '');
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Writes - the service itself
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create (no id) or update a service, with its groups. Returns the id.
     *
     * $in: name, description, tenant_id (new only), owner_user_id | owner_group_id,
     *      deputy_user_id, is_active, removal_mode, removal_form_id, min_members,
     *      owner_change_mode, groups: [{id?, method, directory_group_id, label, manual_team_id}]
     */
    public static function save(PDO $conn, ActorContext $actor, array $in): int
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first (System -> Database Verification).');
        $id = (int)($in['id'] ?? 0);
        $current = $id > 0 ? self::loadRow($conn, $id) : null;
        if ($id > 0 && (!$current || !self::canReach($actor, (int)$current['tenant_id']))) {
            throw new ServiceError('not_found', 'not_found', 'Access service not found.');
        }
        $tenantId = $current ? (int)$current['tenant_id'] : (int)($in['tenant_id'] ?? 0);
        if ($tenantId <= 0) $tenantId = (int)getDefaultTenantId($conn);
        self::assertCompany($conn, $actor, $tenantId);

        $name = trim((string)($in['name'] ?? ($current['name'] ?? '')));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the service a name.');
        if (mb_strlen($name) > self::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'The name can be up to ' . self::NAME_MAX . ' characters.');
        $dup = $conn->prepare('SELECT id FROM access_services WHERE tenant_id = ? AND LOWER(name) = LOWER(?) AND id <> ?');
        $dup->execute([$tenantId, $name, $id]);
        if ($dup->fetchColumn()) throw new ServiceError('conflict', 'duplicate', 'This company already has an access service with that name.');

        $desc = array_key_exists('description', $in) ? trim((string)$in['description']) : (string)($current['description'] ?? '');
        if (mb_strlen($desc) > self::DESC_MAX) throw new ServiceError('validation', 'invalid_field', 'The description can be up to ' . self::DESC_MAX . ' characters.');

        // Owner and deputy: the cost-centre rules - active, and in this company.
        $ownerUser = array_key_exists('owner_user_id', $in) ? self::personOrNull($conn, $tenantId, $in['owner_user_id'], 'owner') : ($current['owner_user_id'] ?? null);
        $ownerGroup = array_key_exists('owner_group_id', $in) ? self::groupOrNull($conn, $in['owner_group_id']) : ($current['owner_group_id'] ?? null);
        if (array_key_exists('owner_user_id', $in) && $ownerUser !== null && !array_key_exists('owner_group_id', $in)) $ownerGroup = null;
        if (array_key_exists('owner_group_id', $in) && $ownerGroup !== null && !array_key_exists('owner_user_id', $in)) $ownerUser = null;
        if ($ownerUser !== null && $ownerGroup !== null) throw new ServiceError('validation', 'invalid_field', 'An owner is a person or a people group, not both.');
        $deputy = array_key_exists('deputy_user_id', $in) ? self::personOrNull($conn, $tenantId, $in['deputy_user_id'], 'deputy') : ($current['deputy_user_id'] ?? null);
        if ($ownerUser !== null && $deputy !== null && (int)$ownerUser === (int)$deputy) {
            throw new ServiceError('validation', 'invalid_field', 'The deputy must be someone other than the owner.');
        }

        $removal = (string)($in['removal_mode'] ?? ($current['removal_mode'] ?? 'owner'));
        if (!in_array($removal, self::REMOVAL_MODES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose who approves a removal.');
        $removalForm = array_key_exists('removal_form_id', $in) ? ((int)$in['removal_form_id'] ?: null) : ($current['removal_form_id'] ?? null);
        if ($removal !== 'form') $removalForm = null;
        if ($removal === 'form') {
            $f = $conn->prepare('SELECT 1 FROM forms f WHERE f.id = ? AND NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id)');
            $f->execute([(int)$removalForm]);
            if (!$removalForm || !$f->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose the catalogue item whose approval steps decide a removal.');
        }
        $min = array_key_exists('min_members', $in) ? $in['min_members'] : ($current['min_members'] ?? null);
        $min = ($min === null || $min === '' || (int)$min <= 0) ? null : (int)$min;
        if ($min !== null && $min > 10000) throw new ServiceError('validation', 'invalid_field', 'Keep at least can be up to 10000.');
        $ownerChange = (string)($in['owner_change_mode'] ?? ($current['owner_change_mode'] ?? 'immediate'));
        if (!in_array($ownerChange, self::OWNER_CHANGE_MODES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose how the owner\'s changes take effect.');
        $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : (int)($current['is_active'] ?? 1);
        $noApproval = array_key_exists('grant_without_approval', $in) ? (int)!empty($in['grant_without_approval']) : (int)($current['grant_without_approval'] ?? 0);

        $groups = array_key_exists('groups', $in) ? self::cleanGroups($conn, $tenantId, $in['groups']) : null;
        if ($groups !== null && !$groups) throw new ServiceError('validation', 'missing_field', 'Add the group that gives this access.');
        $before = $current ? self::auditSnapshot($conn, $id) : [];

        $conn->beginTransaction();
        try {
            $vals = [$name, $desc !== '' ? $desc : null, $ownerUser, $ownerGroup, $deputy, $removal, $removalForm, $min, $ownerChange, $active];
            if ($current) {
                $conn->prepare('UPDATE access_services SET name = ?, description = ?, owner_user_id = ?, owner_group_id = ?, deputy_user_id = ?,
                                       removal_mode = ?, removal_form_id = ?, min_members = ?, owner_change_mode = ?, is_active = ? WHERE id = ?')
                     ->execute(array_merge($vals, [$id]));
            } else {
                $conn->prepare('INSERT INTO access_services (name, description, owner_user_id, owner_group_id, deputy_user_id,
                                       removal_mode, removal_form_id, min_members, owner_change_mode, is_active, tenant_id, created_by)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                     ->execute(array_merge($vals, [$tenantId, $actor->actorId ?: null]));
                $id = (int)$conn->lastInsertId();
            }
            if ($groups !== null) self::storeGroups($conn, $id, $groups);
            // How often it is reviewed: 0 (never), 1, 3, 6 or 12 months; a new service starts at 3.
            if (self::reviewColReady($conn) && (array_key_exists('review_months', $in) || !$current)) {
                $rm = (int)($in['review_months'] ?? 3);
                if (!in_array($rm, [0, 1, 3, 6, 12], true)) throw new ServiceError('validation', 'invalid_field', 'Choose how often it is reviewed.');
                $conn->prepare('UPDATE access_services SET review_months = ? WHERE id = ?')->execute([$rm, $id]);
            }
            if (self::grantColReady($conn)) {
                $conn->prepare('UPDATE access_services SET grant_without_approval = ? WHERE id = ?')->execute([$noApproval, $id]);
            }
            // GH #574: its access approvers, and whether direct adds need an approved request.
            if (self::approversReady($conn)) {
                if (array_key_exists('approvers', $in)) {
                    $tid = (int)$conn->query('SELECT tenant_id FROM access_services WHERE id = ' . (int)$id)->fetchColumn();
                    self::storeApprovers($conn, $id, $tid, $in['approvers']);
                }
                if (array_key_exists('changes_need_request', $in)) {
                    $conn->prepare('UPDATE access_services SET changes_need_request = ? WHERE id = ?')->execute([(int)!empty($in['changes_need_request']), $id]);
                }
            }
            // How long access lasts unless the giver picks an end date (stage 4). 0 / '' = until removed.
            if (self::expiryReady($conn) && array_key_exists('default_days', $in)) {
                $dd = (int)$in['default_days'] ?: null;
                if ($dd !== null && !in_array($dd, self::DEFAULT_DAYS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose how long the access lasts.');
                $conn->prepare('UPDATE access_services SET default_days = ? WHERE id = ?')->execute([$dd, $id]);
            }
            // A policy to accept before the access is given (stage 4): an active LMS policy, or none.
            if (self::policyColReady($conn) && array_key_exists('policy_course_id', $in)) {
                $pid = (int)$in['policy_course_id'] ?: null;
                if ($pid !== null && self::policyTitle($conn, $pid) === null) throw new ServiceError('validation', 'invalid_field', 'That policy was not found, or is no longer active.');
                $conn->prepare('UPDATE access_services SET policy_course_id = ? WHERE id = ?')->execute([$pid, $id]);
            }
            // A Knowledge article on how to use it (stage 4). Any article that exists; who may
            // READ it is decided where it is shown (My access asks portalCanReadArticle()).
            if (self::kbColReady($conn) && array_key_exists('knowledge_article_id', $in)) {
                $aid = (int)$in['knowledge_article_id'] ?: null;
                if ($aid !== null && self::articleTitle($conn, $aid) === null) throw new ServiceError('validation', 'invalid_field', 'That Knowledge article was not found.');
                $conn->prepare('UPDATE access_services SET knowledge_article_id = ? WHERE id = ?')->execute([$aid, $id]);
            }
            // Sensitivity (Access-Module-Design stage 3): high = privileged access. A new service
            // starts at Access -> Settings' "Starting sensitivity" (default medium).
            if (self::sensColReady($conn) && (array_key_exists('sensitivity', $in) || !$current)) {
                $sens = (string)($in['sensitivity'] ?? '');
                if ($sens === '' && !$current) {
                    $d = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'access_new_sensitivity'")->fetchColumn();
                    $sens = in_array($d, ['low', 'medium', 'high'], true) ? $d : 'medium';
                }
                if (!in_array($sens, ['low', 'medium', 'high'], true)) throw new ServiceError('validation', 'invalid_field', 'Choose how sensitive the access is.');
                $conn->prepare('UPDATE access_services SET sensitivity = ? WHERE id = ?')->execute([$sens, $id]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        // The audit trail (after the commit): a new service is one 'created' row; an edit, a row
        // per field that changed.
        $after = self::auditSnapshot($conn, $id);
        $rows = [];
        if (!$current) {
            $rows[] = ['created', null, $after['name'] ?? $name];
        } else {
            foreach ($after as $f => $v) {
                if (array_key_exists($f, $before) && (string)$before[$f] !== (string)$v) $rows[] = [$f, $before[$f], $v];
            }
        }
        self::audit($conn, $id, $after['name'] ?? $name, $actor->actorId ?: null, $actor->source, $rows);
        return $id;
    }

    /**
     * Check a list of groups as sent. Each: method, and directory_group_id (entra -
     * required; manual - optional, to follow its membership), label (manual without a
     * directory group), manual_team_id (manual - required).
     */
    private static function cleanGroups(PDO $conn, int $tenantId, $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) throw new ServiceError('validation', 'invalid_field', 'groups must be a list.');
        if (count($raw) > self::GROUPS_MAX) throw new ServiceError('validation', 'invalid_field', 'A service can have at most ' . self::GROUPS_MAX . ' groups.');
        $out = [];
        $seen = [];
        foreach ($raw as $i => $g) {
            $n = $i + 1;
            if (!is_array($g)) throw new ServiceError('validation', 'invalid_field', "Group $n is not a group.");
            $method = (string)($g['method'] ?? '');
            if (!in_array($method, self::METHODS, true)) throw new ServiceError('validation', 'invalid_field', "Group $n: choose how its membership is changed.");
            $dgId = (int)($g['directory_group_id'] ?? 0) ?: null;
            $dg = null;
            if ($dgId !== null) {
                $st = $conn->prepare('SELECT dg.id, dg.display_name, dg.is_active, ap.id AS provider_id, ap.protocol FROM directory_groups dg JOIN auth_providers ap ON ap.id = dg.provider_id WHERE dg.id = ?');
                $st->execute([$dgId]);
                $dg = $st->fetch(PDO::FETCH_ASSOC);
                if (!$dg) throw new ServiceError('validation', 'invalid_field', "Group $n: that directory group was not found.");
                if (isset($seen[$dgId])) throw new ServiceError('validation', 'invalid_field', 'The group ' . $dg['display_name'] . ' is on this service twice.');
                $seen[$dgId] = true;
            }
            $label = mb_substr(trim((string)($g['label'] ?? '')), 0, 255);
            $team = (int)($g['manual_team_id'] ?? 0) ?: null;
            if ($method === 'entra') {
                if ($dg === null) throw new ServiceError('validation', 'invalid_field', "Group $n: choose the Entra group.");
                if (self::providerSource($dg) !== 'entra') throw new ServiceError('validation', 'invalid_field', 'The group ' . $dg['display_name'] . ' does not come from Entra ID.');
                $team = null;
                $label = '';
            } elseif ($method === 'ldap') {   // GH #505 stage 2
                if ($dg === null) throw new ServiceError('validation', 'invalid_field', "Group $n: choose the Active Directory group.");
                if (self::providerSource($dg) !== 'ldap') throw new ServiceError('validation', 'invalid_field', 'The group ' . $dg['display_name'] . ' does not come from Active Directory.');
                $team = null;
                $label = '';
            } elseif ($method === 'workflow') {   // GH #505 stage 2: any other system
                $team = null;
                if ($dg === null && $label === '') throw new ServiceError('validation', 'invalid_field', "Group $n: choose the directory group, or name the group in the other system.");
                if ($dg !== null) $label = '';
            } else {   // manual
                if ($team === null) throw new ServiceError('validation', 'invalid_field', "Group $n: choose the team that makes the change by hand.");
                $t = $conn->prepare('SELECT 1 FROM teams WHERE id = ? AND is_active = 1');
                $t->execute([$team]);
                if (!$t->fetchColumn()) throw new ServiceError('validation', 'invalid_field', "Group $n: that team does not exist or is not active.");
                if ($dg === null && $label === '') throw new ServiceError('validation', 'invalid_field', "Group $n: choose the directory group, or say what people are added to.");
                if ($dg !== null) $label = '';
            }
            $out[] = ['id' => (int)($g['id'] ?? 0), 'method' => $method, 'directory_group_id' => $dgId,
                      'label' => $label !== '' ? $label : null, 'manual_team_id' => $team];
        }
        return $out;
    }

    /**
     * Store the groups: update the ones that stay (by id), add the new, and delete the
     * ones taken off - but a group with changes still waiting cannot be taken off.
     */
    private static function storeGroups(PDO $conn, int $serviceId, array $groups): void
    {
        $st = $conn->prepare('SELECT id FROM access_service_groups WHERE service_id = ?');
        $st->execute([$serviceId]);
        $existing = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $kept = [];
        foreach ($groups as $i => $g) {
            if ($g['id'] > 0 && in_array($g['id'], $existing, true)) {
                $conn->prepare('UPDATE access_service_groups SET method = ?, directory_group_id = ?, label = ?, manual_team_id = ?, sort_order = ? WHERE id = ?')
                     ->execute([$g['method'], $g['directory_group_id'], $g['label'], $g['manual_team_id'], $i, $g['id']]);
                $kept[] = $g['id'];
            } else {
                $conn->prepare('INSERT INTO access_service_groups (service_id, method, directory_group_id, label, manual_team_id, sort_order) VALUES (?, ?, ?, ?, ?, ?)')
                     ->execute([$serviceId, $g['method'], $g['directory_group_id'], $g['label'], $g['manual_team_id'], $i]);
            }
        }
        $gone = array_diff($existing, $kept);
        if ($gone) {
            $in = implode(',', array_map('intval', $gone));
            $busy = (int)$conn->query("SELECT COUNT(*) FROM access_changes WHERE service_group_id IN ($in) AND state IN ('pending','waiting')")->fetchColumn();
            if ($busy) throw new ServiceError('conflict', 'busy', 'A group you took off still has changes waiting. Finish or cancel them first.');
            $conn->exec("DELETE FROM access_service_groups WHERE id IN ($in)");
        }
    }

    /** A person by id: active and in the service's company - or null when blank. */
    private static function personOrNull(PDO $conn, int $tenantId, $v, string $role): ?int
    {
        if ($v === null || $v === '' || (int)$v <= 0) return null;
        $st = $conn->prepare('SELECT id, tenant_id, is_active, email FROM users WHERE id = ?');
        $st->execute([(int)$v]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) throw new ServiceError('validation', 'invalid_field', "That person (the $role) was not found.");
        if (!(int)$u['is_active']) throw new ServiceError('validation', 'invalid_field', "{$u['email']} has been deactivated, so cannot be the $role.");
        if (self::personCompany($conn, $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null) !== $tenantId) {
            throw new ServiceError('validation', 'invalid_field', "{$u['email']} belongs to another company, so cannot be the $role of this service.");
        }
        return (int)$u['id'];
    }

    private static function groupOrNull(PDO $conn, $v): ?int
    {
        if ($v === null || $v === '' || (int)$v <= 0) return null;
        $st = $conn->prepare('SELECT 1 FROM knowledge_user_groups WHERE id = ? AND is_active = 1');
        $st->execute([(int)$v]);
        if (!$st->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That people group does not exist or is not active.');
        return (int)$v;
    }

    /**
     * Delete a service - only one that never gave anybody anything and that no
     * catalogue item grants. Otherwise retire it (Active off): its history stays.
     */
    public static function delete(PDO $conn, ActorContext $actor, int $id): void
    {
        $s = self::load($conn, $actor, $id);
        $n = (int)$conn->query('SELECT COUNT(*) FROM access_grants WHERE service_id = ' . (int)$id)->fetchColumn();
        if ($n > 0) throw new ServiceError('conflict', 'in_use', 'This service has a history of who had it, so it cannot be deleted. Switch Active off to retire it.');
        if ($s['forms']) throw new ServiceError('conflict', 'in_use', 'A catalogue item gives this service. Choose another on that item first.');
        $conn->prepare('DELETE FROM access_service_groups WHERE service_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM access_services WHERE id = ?')->execute([$id]);
        self::audit($conn, $id, $s['name'] ?? null, $actor->actorId ?: null, $actor->source, [['deleted', $s['name'] ?? null, null]]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Members, history and the change log (the service's page)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Who has the service now, who had it, and every change - for the members window.
     */
    public static function members(PDO $conn, ActorContext $actor, int $id): array
    {
        $svc = self::load($conn, $actor, $id);
        $st = $conn->prepare(
            "SELECT g.*, u.display_name, u.email, u.is_active AS person_active,
                    ga.full_name AS granted_by_analyst, gu.display_name AS granted_by_person,
                    ra.full_name AS removed_by_analyst, ru.display_name AS removed_by_person,
                    fs.form_id AS request_form_id,
                    COALESCE(NULLIF(au.display_name, ''), au.email, aa.full_name) AS approved_by
               FROM access_grants g
               JOIN users u ON u.id = g.user_id
          LEFT JOIN form_submissions fs ON fs.id = g.submission_id
          LEFT JOIN users au ON au.id = fs.approval_decided_by_user_id
          LEFT JOIN analysts aa ON aa.id = fs.approval_decided_by_id
          LEFT JOIN analysts ga ON ga.id = g.granted_by_analyst_id
          LEFT JOIN users gu ON gu.id = g.granted_by_user_id
          LEFT JOIN analysts ra ON ra.id = g.removed_by_analyst_id
          LEFT JOIN users ru ON ru.id = g.removed_by_user_id
              WHERE g.service_id = ?
           ORDER BY (g.state = 'removed'), COALESCE(NULLIF(u.display_name, ''), u.email), g.id DESC"
        );
        $st->execute([$id]);
        $grants = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $grants[] = [
                'id'            => (int)$g['id'],
                'user_id'       => (int)$g['user_id'],
                'name'          => $g['display_name'] ?: $g['email'],
                'email'         => $g['email'],
                'person_left'   => !(int)$g['person_active'],
                'state'         => $g['state'],
                'source'        => $g['source'],
                'submission_id' => $g['submission_id'] !== null ? (int)$g['submission_id'] : null,
                'request_form_id' => $g['request_form_id'] !== null ? (int)$g['request_form_id'] : null,
                'approved_by'   => $g['approved_by'],   // who decided the request (its last step)
                'granted'       => $g['granted_datetime'],
                'granted_by'    => $g['granted_by_analyst'] ?: $g['granted_by_person'],
                'removed'       => $g['removed_datetime'],
                'removed_by'    => $g['removed_by_analyst'] ?: $g['removed_by_person'],
                'removal_source' => $g['removal_source'],
                'removed_reason' => $g['removed_reason'],
                'created'       => $g['created_datetime'],
                'ends'          => !empty($g['expires_at']) ? substr((string)$g['expires_at'], 0, 10) : null,   // stage 4
            ];
        }
        $st = $conn->prepare(
            "SELECT c.*, a.full_name AS by_analyst, u.display_name AS by_person, fs.form_id AS request_form_id,
                    COALESCE(NULLIF(au.display_name, ''), au.email, aa.full_name) AS approved_by
               FROM access_changes c
          LEFT JOIN analysts a ON a.id = c.triggered_by_analyst_id
          LEFT JOIN users u ON u.id = c.triggered_by_user_id
          LEFT JOIN form_submissions fs ON fs.id = c.submission_id
          LEFT JOIN users au ON au.id = fs.approval_decided_by_user_id
          LEFT JOIN analysts aa ON aa.id = fs.approval_decided_by_id
              WHERE c.service_id = ?
           ORDER BY c.id DESC LIMIT 300"
        );
        $st->execute([$id]);
        $changes = array_map(fn($c) => [
            'id'          => (int)$c['id'],
            'grant_id'    => (int)$c['grant_id'],
            'user_id'     => (int)$c['user_id'],
            'person'      => $c['person_name'],
            'group'       => $c['group_name'],
            'action'      => $c['action'],
            'method'      => $c['method'],
            'state'       => $c['state'],
            'task_id'     => $c['task_id'] !== null ? (int)$c['task_id'] : null,
            'attempts'    => (int)$c['attempts'],
            'http_status' => $c['http_status'] !== null ? (int)$c['http_status'] : null,
            'response'    => $c['server_response'],
            'message'     => $c['message'],
            'by'          => $c['by_analyst'] ?: $c['by_person'],
            'submission_id' => $c['submission_id'] !== null ? (int)$c['submission_id'] : null,
            'request_form_id' => $c['request_form_id'] !== null ? (int)$c['request_form_id'] : null,
            'approved_by' => $c['approved_by'],
            'created'     => $c['created_datetime'],
            'completed'   => $c['completed_datetime'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['service' => $svc, 'grants' => $grants, 'changes' => $changes];
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Granting and removing
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Give a person the service: a grant, and one change per group, run now.
     *
     * @param array $why  source ('request' | 'analyst' | 'owner'), submission_id, by_analyst_id, by_user_id
     * @return array the grant id and whether every change went through
     */
    public static function grant(PDO $conn, int $serviceId, int $userId, array $why): array
    {
        $svc = self::loadRow($conn, $serviceId);
        if (!$svc) throw new ServiceError('not_found', 'not_found', 'Access service not found.');
        if (!(int)$svc['is_active']) throw new ServiceError('validation', 'invalid_field', 'This access service has been retired.');
        $u = $conn->prepare('SELECT id, tenant_id, is_active, display_name, email FROM users WHERE id = ?');
        $u->execute([$userId]);
        $person = $u->fetch(PDO::FETCH_ASSOC);
        if (!$person) throw new ServiceError('validation', 'invalid_field', 'That person was not found.');
        if (!(int)$person['is_active']) throw new ServiceError('validation', 'invalid_field', ($person['display_name'] ?: $person['email']) . ' has been deactivated.');
        if (self::personCompany($conn, $person['tenant_id'] !== null ? (int)$person['tenant_id'] : null) !== (int)$svc['tenant_id']) {
            throw new ServiceError('validation', 'invalid_field', ($person['display_name'] ?: $person['email']) . ' belongs to another company than this service.');
        }
        $groups = self::groupsFor($conn, [$serviceId])[$serviceId] ?? [];
        if (!$groups) throw new ServiceError('validation', 'invalid_field', 'This access service has no group to add people to.');

        // Already has it (or it is on its way, or waiting for its policy): nothing new, and no second row.
        $cur = self::liveGrant($conn, $serviceId, $userId);
        if ($cur && in_array($cur['state'], ['active', 'adding', 'policy'], true)) {
            return ['grant_id' => (int)$cur['id'], 'ok' => true, 'already' => true];
        }
        $source = in_array($why['source'] ?? '', ['request', 'analyst', 'owner'], true) ? $why['source'] : 'analyst';
        // Stage 4: when it ends - the giver's date, else the service's "Access lasts", else never.
        $ends = null;
        if (self::expiryReady($conn)) {
            $ends = self::cleanEndDate($why['until'] ?? '');
            if ($ends === null && !empty($svc['default_days'])) $ends = gmdate('Y-m-d', strtotime('+' . (int)$svc['default_days'] . ' days'));
        }
        $waitPolicy = !self::policyAccepted($conn, $svc, $userId);
        $conn->beginTransaction();
        try {
            if ($cur) {
                // A failed or half-removed spell is picked up again rather than doubled.
                $conn->prepare("UPDATE access_grants SET state = 'adding', source = ?, submission_id = ?, granted_by_analyst_id = ?, granted_by_user_id = ?,
                                       removed_datetime = NULL, removed_by_analyst_id = NULL, removed_by_user_id = NULL, removal_source = NULL, removed_reason = NULL
                                 WHERE id = ?")
                     ->execute([$source, $why['submission_id'] ?? null, $why['by_analyst_id'] ?? null, $why['by_user_id'] ?? null, (int)$cur['id']]);
                $grantId = (int)$cur['id'];
                $conn->prepare("UPDATE access_changes SET state = 'cancelled', message = CONCAT(COALESCE(message, ''), ' Replaced by a new grant.'), completed_datetime = UTC_TIMESTAMP()
                                 WHERE grant_id = ? AND state IN ('pending','waiting','failed')")->execute([$grantId]);
            } else {
                $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, submission_id, granted_by_analyst_id, granted_by_user_id)
                                VALUES (?, ?, 'adding', ?, ?, ?, ?)")
                     ->execute([$serviceId, $userId, $source, $why['submission_id'] ?? null, $why['by_analyst_id'] ?? null, $why['by_user_id'] ?? null]);
                $grantId = (int)$conn->lastInsertId();
            }
            if (self::expiryReady($conn)) {
                $conn->prepare('UPDATE access_grants SET expires_at = ?, expiry_reminded_datetime = NULL WHERE id = ?')->execute([$ends ? "$ends 00:00:00" : null, $grantId]);
            }
            // Stage 4: a policy to accept first. The access waits (state 'policy', no change to
            // any group), the policy is assigned to the person in the LMS - so it reaches them
            // with its reminders - and afterPolicyAccepted() gives the access once they accept.
            if ($waitPolicy) {
                $conn->prepare("UPDATE access_grants SET state = 'policy' WHERE id = ?")->execute([$grantId]);
                $conn->prepare("INSERT IGNORE INTO lms_course_assignments (course_id, target_type, group_id, deadline, assigned_by_id)
                                VALUES (?, 'user', ?, ?, ?)")
                     ->execute([(int)$svc['policy_course_id'], $userId, gmdate('Y-m-d 23:59:59', strtotime('+14 days')), $why['by_analyst_id'] ?? null]);
                $conn->commit();
                return ['grant_id' => $grantId, 'ok' => true, 'state' => 'policy'];
            }
            $changeIds = self::queueChanges($conn, $grantId, $svc, $groups, $person, 'add', $why);
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        foreach ($changeIds as $cid) self::runChange($conn, $cid);
        $state = self::settleGrant($conn, $grantId);
        return ['grant_id' => $grantId, 'ok' => $state !== 'failed', 'state' => $state];
    }

    /**
     * Take a person's access away: one change per group, run now. The grant row stays
     * as history.
     *
     * @param array $why  source ('analyst' | 'owner' | 'request'), reason, by_analyst_id, by_user_id, submission_id
     */
    public static function remove(PDO $conn, int $grantId, array $why): array
    {
        $st = $conn->prepare('SELECT * FROM access_grants WHERE id = ?');
        $st->execute([$grantId]);
        $grant = $st->fetch(PDO::FETCH_ASSOC);
        if (!$grant) throw new ServiceError('not_found', 'not_found', 'That access was not found.');
        if ($grant['state'] === 'removed') return ['grant_id' => $grantId, 'ok' => true, 'already' => true];
        // Still waiting for its policy: never added to any group, so there is nothing to undo.
        if ($grant['state'] === 'policy') {
            $conn->prepare("UPDATE access_grants SET state = 'removed', removed_datetime = UTC_TIMESTAMP(), removal_source = ?, removed_reason = ?,
                                   removed_by_analyst_id = ?, removed_by_user_id = ? WHERE id = ?")
                 ->execute([in_array($why['source'] ?? '', ['analyst', 'owner', 'request', 'review', 'expired'], true) ? $why['source'] : 'analyst',
                            mb_substr(trim((string)($why['reason'] ?? '')), 0, 500) ?: null, $why['by_analyst_id'] ?? null, $why['by_user_id'] ?? null, $grantId]);
            return ['grant_id' => $grantId, 'ok' => true, 'state' => 'removed'];
        }
        $reason = mb_substr(trim((string)($why['reason'] ?? '')), 0, 500);
        if ($reason === '') throw new ServiceError('validation', 'missing_field', 'Say why the access is being removed.');
        $svc = self::loadRow($conn, (int)$grant['service_id']);
        $groups = self::groupsFor($conn, [(int)$grant['service_id']])[(int)$grant['service_id']] ?? [];
        $u = $conn->prepare('SELECT id, display_name, email FROM users WHERE id = ?');
        $u->execute([(int)$grant['user_id']]);
        $person = $u->fetch(PDO::FETCH_ASSOC) ?: ['id' => (int)$grant['user_id'], 'display_name' => '#' . (int)$grant['user_id'], 'email' => ''];
        // 'review': an access review decided it (includes/services/access_reviews.php, Access-Module-Design).
        // 'expired': access for a limited time reached its end date (stage 4, AccessReviewsService::runExpiry()).
        $source = in_array($why['source'] ?? '', ['analyst', 'owner', 'request', 'review', 'expired'], true) ? $why['source'] : 'analyst';

        $conn->beginTransaction();
        try {
            $conn->prepare("UPDATE access_changes SET state = 'cancelled', message = CONCAT(COALESCE(message, ''), ' Replaced by a removal.'), completed_datetime = UTC_TIMESTAMP()
                             WHERE grant_id = ? AND state IN ('pending','waiting','failed')")->execute([$grantId]);
            $conn->prepare("UPDATE access_grants SET state = 'removing', removal_source = ?, removed_reason = ?, removed_by_analyst_id = ?, removed_by_user_id = ? WHERE id = ?")
                 ->execute([$source, $reason, $why['by_analyst_id'] ?? null, $why['by_user_id'] ?? null, $grantId]);
            // Somebody found in the directory, or never actually added, is still taken out
            // of every group: the decision is "they should not have it".
            $changeIds = $groups ? self::queueChanges($conn, $grantId, $svc, $groups, $person, 'remove', $why) : [];
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        foreach ($changeIds as $cid) self::runChange($conn, $cid);
        $state = self::settleGrant($conn, $grantId);
        return ['grant_id' => $grantId, 'ok' => $state !== 'failed', 'state' => $state];
    }

    /**
     * One person's access, now and before - the Access section on their People page (stage 4).
     * $scope: the reader's companies (readerCompanyScope), null = every company. Current first.
     */
    public static function forPerson(PDO $conn, int $userId, ?array $scope): array
    {
        if (!self::ready($conn)) return [];
        $sens = self::sensColReady($conn) ? 's.sensitivity' : "'medium'";
        $s = $conn->prepare("SELECT g.id, g.state, g.source, g.granted_datetime, g.created_datetime, g.removed_datetime, g.removed_reason,
                                    s.id AS service_id, s.name, s.tenant_id, $sens AS sensitivity
                               FROM access_grants g JOIN access_services s ON s.id = g.service_id
                              WHERE g.user_id = ?
                           ORDER BY (g.state = 'removed'), s.name, g.id DESC");
        $s->execute([$userId]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($scope !== null && !in_array((int)$r['tenant_id'], array_map('intval', $scope), true)) continue;
            $out[] = ['service_id' => (int)$r['service_id'], 'name' => $r['name'], 'sensitivity' => $r['sensitivity'], 'state' => $r['state'],
                      'source' => $r['source'], 'since' => $r['granted_datetime'] ?: $r['created_datetime'],
                      'removed' => $r['removed_datetime'], 'reason' => $r['removed_reason']];
        }
        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Leavers still holding access (Access-Module-Design stage 3)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * People whose account is no longer active but who still have access - the finding
     * auditors raise most. One entry per person, with each service they still hold, in the
     * companies the caller can reach.
     */
    public static function leaversHolding(PDO $conn, ActorContext $actor): array
    {
        if (!self::ready($conn)) return [];
        $sens = self::sensColReady($conn) ? 's.sensitivity' : "'medium'";
        $rows = $conn->query(
            "SELECT g.id AS grant_id, g.user_id, g.granted_datetime, g.source, s.id AS service_id, s.name AS service_name, s.tenant_id, $sens AS sensitivity,
                    COALESCE(NULLIF(u.display_name, ''), u.email) AS person, u.email
               FROM access_grants g
               JOIN users u ON u.id = g.user_id AND u.is_active = 0
               JOIN access_services s ON s.id = g.service_id
              WHERE g.state = 'active'
           ORDER BY person, s.name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            if (!self::canReach($actor, (int)$r['tenant_id'])) continue;
            $uid = (int)$r['user_id'];
            $out[$uid] ??= ['user_id' => $uid, 'name' => $r['person'], 'email' => $r['email'], 'services' => []];
            $out[$uid]['services'][] = ['grant_id' => (int)$r['grant_id'], 'service_id' => (int)$r['service_id'], 'name' => $r['service_name'],
                                        'sensitivity' => $r['sensitivity'], 'since' => $r['granted_datetime'], 'source' => $r['source']];
        }
        return array_values($out);
    }

    /**
     * Take everything a leaver still has away, each through the service's normal removal
     * (directory, workflow or a task). Only for someone whose account is no longer active,
     * and only in services the caller can reach. Returns how many removals were started.
     * TRAP: Keep at least is not applied - it protects a shared folder from being emptied by
     * people giving it up, and a leaver keeping access to "keep the folder company" is the
     * finding itself. The service's Changes tab shows each removal like any other.
     */
    public static function removeAllFor(PDO $conn, ActorContext $actor, int $userId, string $reason): array
    {
        $u = $conn->prepare('SELECT is_active FROM users WHERE id = ?');
        $u->execute([$userId]);
        $active = $u->fetchColumn();
        if ($active === false) throw new ServiceError('not_found', 'not_found', 'That person was not found.');
        if ((int)$active === 1) throw new ServiceError('conflict', 'still_active', 'This person\'s account is still active - remove their access service by service.');
        $reason = trim($reason) !== '' ? $reason : 'Has left';
        $out = ['started' => 0, 'failed' => 0];
        foreach (self::leaversHolding($conn, $actor) as $p) {
            if ($p['user_id'] !== $userId) continue;
            foreach ($p['services'] as $g) {
                $r = self::remove($conn, $g['grant_id'], ['source' => 'analyst', 'reason' => $reason, 'by_analyst_id' => $actor->actorId ?: null]);
                $r['ok'] ? $out['started']++ : $out['failed']++;
            }
        }
        return $out;
    }

    /** The person's current (not removed) grant of a service, if any. */
    private static function liveGrant(PDO $conn, int $serviceId, int $userId): ?array
    {
        $st = $conn->prepare("SELECT * FROM access_grants WHERE service_id = ? AND user_id = ? AND state <> 'removed' ORDER BY id DESC LIMIT 1");
        $st->execute([$serviceId, $userId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One pending change per group. Returns their ids. */
    private static function queueChanges(PDO $conn, int $grantId, array $svc, array $groups, array $person, string $action, array $why): array
    {
        $ids = [];
        $ins = $conn->prepare("INSERT INTO access_changes (grant_id, service_id, service_group_id, user_id, action, method, state, group_name, person_name,
                                                           triggered_by_analyst_id, triggered_by_user_id, submission_id)
                               VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)");
        foreach ($groups as $g) {
            $ins->execute([$grantId, (int)$svc['id'], $g['id'], (int)$person['id'], $action, $g['method'], mb_substr($g['display'], 0, 255),
                           mb_substr((string)($person['display_name'] ?: $person['email']), 0, 255),
                           $why['by_analyst_id'] ?? null, $why['by_user_id'] ?? null, $why['submission_id'] ?? null]);
            $ids[] = (int)$conn->lastInsertId();
        }
        return $ids;
    }

    /**
     * Carry out one change, by its group's method, and record what happened.
     * Never throws: whatever goes wrong becomes a failed change.
     */
    public static function runChange(PDO $conn, int $changeId): string
    {
        $st = $conn->prepare("SELECT c.*, s.name AS service_name, s.tenant_id FROM access_changes c JOIN access_services s ON s.id = c.service_id WHERE c.id = ?");
        $st->execute([$changeId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c || !in_array($c['state'], ['pending', 'failed'], true)) return (string)($c['state'] ?? '');
        $group = null;
        if ($c['service_group_id'] !== null) {
            $g = self::groupsFor($conn, [(int)$c['service_id']])[(int)$c['service_id']] ?? [];
            foreach ($g as $x) if ($x['id'] === (int)$c['service_group_id']) $group = $x;
        }
        $conn->prepare('UPDATE access_changes SET attempts = attempts + 1 WHERE id = ?')->execute([$changeId]);
        try {
            if ($group === null) {
                return self::finishChange($conn, $c, 'failed', 'The group was taken off the service, so there is nothing to change.');
            }
            if ($c['method'] === 'entra') {
                if ($group['directory_group_id'] === null) return self::finishChange($conn, $c, 'failed', 'No Entra group is chosen for this service.');
                $dg = self::directoryGroupRow($conn, (int)$group['directory_group_id']);
                if (!$dg) return self::finishChange($conn, $c, 'failed', 'That Entra group is no longer in FreeITSM.');
                require_once __DIR__ . '/../access_entra.php';
                $r = accessEntraChange($conn, $dg, (int)$c['user_id'], (string)$c['action']);
                if ($r['ok']) self::mirrorMembership($conn, (int)$group['directory_group_id'], (int)$c['user_id'], (string)$c['action']);
                return self::finishChange($conn, $c, $r['ok'] ? 'done' : 'failed', $r['message'], $r['status'], $r['response']);
            }
            if ($c['method'] === 'ldap') {   // GH #505 stage 2: Active Directory
                if ($group['directory_group_id'] === null) return self::finishChange($conn, $c, 'failed', 'No Active Directory group is chosen for this service.');
                $dg = self::directoryGroupRow($conn, (int)$group['directory_group_id']);
                if (!$dg) return self::finishChange($conn, $c, 'failed', 'That Active Directory group is no longer in FreeITSM.');
                $r = accessLdapChange($conn, $dg, (int)$c['user_id'], (string)$c['action']);
                if ($r['ok']) self::mirrorMembership($conn, (int)$group['directory_group_id'], (int)$c['user_id'], (string)$c['action']);
                return self::finishChange($conn, $c, $r['ok'] ? 'done' : 'failed', $r['message'], $r['status'], $r['response']);
            }
            if ($c['method'] === 'workflow') {   // GH #505 stage 2: any other system
                return self::startWorkflow($conn, $c, $group);
            }
            if ($c['method'] === 'manual') {
                return self::startTask($conn, $c, $group);
            }
            return self::finishChange($conn, $c, 'failed', 'This way of changing a group is not available yet.');
        } catch (Throwable $e) {
            error_log('[access] change ' . $changeId . ': ' . get_class($e) . ': ' . $e->getMessage());
            $msg = ($e instanceof RuntimeException && !($e instanceof PDOException)) || $e instanceof ServiceError
                ? $e->getMessage() : 'Something went wrong on the server. The details are in the PHP error log.';
            return self::finishChange($conn, $c, 'failed', $msg);
        }
    }

    private static function directoryGroupRow(PDO $conn, int $id): ?array
    {
        $flags = self::groupFlagsReady($conn) ? ', on_prem_synced, role_assignable' : '';
        require_once __DIR__ . '/../access_ldap.php';
        if (accessLdapColumnsReady($conn)) $flags .= ', ldap_dn';
        $st = $conn->prepare("SELECT id, provider_id, external_id, display_name, is_active$flags FROM directory_groups WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Keep FreeITSM's copy of the group in step at once, so the screens do not wait for
     * the next import. The import corrects it either way.
     */
    private static function mirrorMembership(PDO $conn, int $directoryGroupId, int $userId, string $action): void
    {
        try {
            if ($action === 'add') {
                $conn->prepare('INSERT IGNORE INTO directory_group_members (group_id, user_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())')->execute([$directoryGroupId, $userId]);
            } else {
                $conn->prepare('DELETE FROM directory_group_members WHERE group_id = ? AND user_id = ?')->execute([$directoryGroupId, $userId]);
            }
            $conn->prepare('UPDATE directory_groups SET member_count = (SELECT COUNT(*) FROM directory_group_members WHERE group_id = ?) WHERE id = ?')->execute([$directoryGroupId, $directoryGroupId]);
        } catch (Throwable $e) {
            error_log('[access] mirror membership: ' . $e->getMessage());
        }
    }

    /**
     * "By hand": a task for the group's team - "Add Ana Silva to SG-Finance-Share".
     * Ticking it done (or Mark done on the service) finishes the change.
     */
    private static function startTask(PDO $conn, array $c, array $group): string
    {
        require_once __DIR__ . '/tasks.php';
        $person = (string)$c['person_name'];
        $email = (string)$conn->query('SELECT email FROM users WHERE id = ' . (int)$c['user_id'])->fetchColumn();
        $title = $c['action'] === 'add'
            ? "Add $person to {$group['display']}"
            : "Remove $person from {$group['display']}";
        $lines = [
            ($c['action'] === 'add' ? 'Give ' : 'Take away ') . "access to \"{$c['service_name']}\": "
                . ($c['action'] === 'add' ? 'add' : 'remove') . " $person" . ($email !== '' ? " ($email)" : '')
                . ($c['action'] === 'add' ? ' to ' : ' from ') . $group['display'] . ($group['provider_name'] ? " ({$group['provider_name']})" : '') . '.',
            '',
            'Mark this task done once it is done - FreeITSM then records the change on the access service.',
        ];
        if (!empty($c['submission_id'])) $lines[] = 'Request #' . (int)$c['submission_id'] . '.';
        $teamOk = !empty($group['manual_team_id']) && ($group['team_active'] ?? false);
        $in = ['title' => mb_substr($title, 0, 255), 'description' => implode("\n", $lines), 'tenant_id' => (int)$c['tenant_id']];
        if ($teamOk) $in['assigned_team_id'] = (int)$group['manual_team_id'];
        $actor = new ActorContext(0, null, 'system', 'en', 'FreeITSM Access services');
        $res = TasksService::saveTask($conn, $actor, $in);
        $taskId = (int)$res['id'];
        $conn->prepare("UPDATE access_changes SET state = 'waiting', task_id = ?, message = ? WHERE id = ?")
             ->execute([$taskId, $teamOk ? 'Waiting on ' . $group['team_name'] . '.' : 'Its team is no longer active, so nobody is assigned the task.', (int)$c['id']]);
        return 'waiting';
    }

    /**
     * "Workflow" (GH #505 stage 2): fire the trigger "Access change approved" with everything
     * the other system needs, and wait. A workflow sends it on (send_webhook, with its
     * retries); the far end reports back with POST /access-changes/{id}/result. No workflow
     * listening is a failure said at once, never a change waiting for ever.
     */
    private static function startWorkflow(PDO $conn, array $c, array $group): string
    {
        $u = $conn->prepare('SELECT id, email, username, display_name, preferred_name, employee_id FROM users WHERE id = ?');
        $u->execute([(int)$c['user_id']]);
        $person = $u->fetch(PDO::FETCH_ASSOC) ?: ['id' => (int)$c['user_id']];
        $refs = [];
        try {
            $r = $conn->prepare('SELECT provider_id, source_ref FROM user_sso_identities WHERE user_id = ? AND source_ref IS NOT NULL');
            $r->execute([(int)$c['user_id']]);
            foreach ($r->fetchAll(PDO::FETCH_ASSOC) as $x) $refs[(string)$x['provider_id']] = $x['source_ref'];
        } catch (Throwable $e) { /* none */ }
        $payload = [
            'access_change' => [
                'id'         => (int)$c['id'],
                'action'     => (string)$c['action'],
                'service'    => ['id' => (int)$c['service_id'], 'name' => (string)$c['service_name']],
                'group'      => ['name' => (string)$group['display'], 'directory_group_id' => $group['directory_group_id'],
                                 'external_id' => $group['directory_group_id'] !== null ? (string)(self::directoryGroupRow($conn, (int)$group['directory_group_id'])['external_id'] ?? '') : null],
                'request_id' => $c['submission_id'] !== null ? (int)$c['submission_id'] : null,
                'report_to'  => '/api/v1/access-changes/' . (int)$c['id'] . '/result',
            ],
            'person' => [
                'id' => (int)$person['id'], 'email' => $person['email'] ?? null, 'username' => $person['username'] ?? null,
                'name' => (string)(($person['preferred_name'] ?? '') ?: ($person['display_name'] ?? '')), 'employee_id' => $person['employee_id'] ?? null,
                'directory_ids' => (object)$refs,
            ],
            // The record a company-scoped workflow is matched by (workflowEventRecordTables()).
            'access_service' => ['id' => (int)$c['service_id'], 'name' => (string)$c['service_name']],
            'tenant_id' => (int)$c['tenant_id'],
        ];
        require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
        // Checked first, so a change nobody will carry out is said at once and no event fires.
        if (!self::workflowListening($conn)) {
            return self::finishChange($conn, $c, 'failed', 'No active workflow starts on "Access change approved", so nothing will tell the other system. Make one under Workflows, then press Try again.');
        }
        // Waiting BEFORE the event: a workflow may report back at once (REST), and its
        // report must find the change waiting.
        $conn->prepare("UPDATE access_changes SET state = 'waiting', message = ? WHERE id = ?")
             ->execute(['Waiting for the other system to report back.', (int)$c['id']]);
        try {
            WorkflowEngine::dispatch('access.change_approved', $payload);
        } catch (Throwable $e) {
            error_log('[access] workflow dispatch ' . (int)$c['id'] . ': ' . $e->getMessage());
            return self::finishChange($conn, $c, 'failed', 'The workflow could not be started: ' . $e->getMessage());
        }
        return 'waiting';
    }

    /** Is there an active workflow on the trigger "Access change approved"? */
    private static function workflowListening(PDO $conn): bool
    {
        try {
            return (bool)$conn->query("SELECT 1 FROM workflows WHERE is_active = 1 AND trigger_event = 'access.change_approved' LIMIT 1")->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The other system reports how a Workflow change went (POST /access-changes/{id}/result).
     * Only a change that is waiting (or failed, to correct it) takes a report.
     *
     * @param string $result  'done' | 'failed'
     */
    public static function reportResult(PDO $conn, ActorContext $actor, int $changeId, string $result, string $message = ''): array
    {
        $c = self::changeFor($conn, $actor, $changeId);
        if ($c['method'] !== 'workflow') throw new ServiceError('conflict', 'not_workflow', 'Only a change made through a workflow takes a report.');
        if (!in_array($c['state'], ['waiting', 'failed'], true)) throw new ServiceError('conflict', 'finished', 'This change is not waiting for a report.');
        if (!in_array($result, ['done', 'failed'], true)) throw new ServiceError('validation', 'invalid_field', "result must be 'done' or 'failed'.");
        $message = mb_substr(trim($message), 0, 900);
        $st = $conn->prepare("SELECT c.*, s.name AS service_name, s.tenant_id FROM access_changes c JOIN access_services s ON s.id = c.service_id WHERE c.id = ?");
        $st->execute([$changeId]);
        $full = $st->fetch(PDO::FETCH_ASSOC);
        if ($result === 'done') {
            self::finishChange($conn, $full, 'done', 'Reported done by the other system' . ($message !== '' ? ": $message" : '.'));
            self::afterManualDone($conn, $c);
        } else {
            self::finishChange($conn, $full, 'failed', 'The other system reported a failure' . ($message !== '' ? ": $message" : '.'));
        }
        $grant = self::settleGrant($conn, (int)$c['grant_id']);
        return ['id' => $changeId, 'state' => $result, 'grant_state' => $grant];
    }

    /** Record how a change ended; on failure, tell the people who look after access. */
    private static function finishChange(PDO $conn, array $c, string $state, string $message, ?int $status = null, ?string $response = null): string
    {
        $conn->prepare('UPDATE access_changes SET state = ?, message = ?, http_status = ?, server_response = ?, completed_datetime = ' . ($state === 'done' || $state === 'cancelled' ? 'UTC_TIMESTAMP()' : 'NULL') . ' WHERE id = ?')
             ->execute([$state, mb_substr($message, 0, 1000), $status, $response, (int)$c['id']]);
        if ($state === 'failed') self::tellFailure($conn, $c, $message);
        return $state;
    }

    /**
     * Work out the grant's state from its latest changes: every change done means the
     * add or removal is complete; any failed means Failed; otherwise still on its way.
     */
    public static function settleGrant(PDO $conn, int $grantId): string
    {
        $st = $conn->prepare('SELECT * FROM access_grants WHERE id = ?');
        $st->execute([$grantId]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return '';
        // TRAP: waiting for its policy has no changes yet - without this it would read as 'adding'.
        if ($g['state'] === 'policy') return 'policy';
        // The changes of the latest action: everything after the last cancel point.
        $st = $conn->prepare("SELECT action, state FROM access_changes WHERE grant_id = ? AND state <> 'cancelled' ORDER BY id DESC");
        $st->execute([$grantId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $action = $rows[0]['action'] ?? ($g['state'] === 'removing' ? 'remove' : 'add');
        $latest = array_values(array_filter($rows, fn($r) => $r['action'] === $action));
        $states = array_column($latest, 'state');
        if ($states && !array_diff($states, ['done'])) {
            $new = $action === 'add' ? 'active' : 'removed';
        } elseif (in_array('failed', $states, true)) {
            $new = 'failed';
        } else {
            $new = $action === 'add' ? 'adding' : 'removing';
        }
        if ($new !== $g['state']) {
            $set = 'state = ?';
            // Access starts when the add completes - a re-grant starts a new spell.
            if ($new === 'active' && $action === 'add') $set .= ', granted_datetime = UTC_TIMESTAMP()';
            if ($new === 'removed') $set .= ', removed_datetime = UTC_TIMESTAMP()';
            $conn->prepare("UPDATE access_grants SET $set WHERE id = ?")->execute([$new, $grantId]);
            if ($new === 'active' && $action === 'add') self::tellRecipient($conn, $g);
        }
        return $new;
    }

    /**
     * GH #572: somebody asked for this access FOR this person - tell them now it is theirs
     * (only now, not when it was asked for: #572 decision 2, ITIL's "the user is told the
     * outcome"). Their portal bell; best-effort, after the change itself.
     *
     * @param array $g  the access_grants row
     */
    private static function tellRecipient(PDO $conn, array $g): void
    {
        try {
            if (empty($g['submission_id']) || !self::recipientReady($conn)) return;
            $st = $conn->prepare('SELECT s.submitted_by_user_id, s.access_recipient_user_id, COALESCE(NULLIF(u.display_name, \'\'), u.email) AS requester,
                                         v.name AS service_name
                                    FROM form_submissions s
                               LEFT JOIN users u ON u.id = s.submitted_by_user_id
                               LEFT JOIN access_services v ON v.id = ?
                                   WHERE s.id = ?');
            $st->execute([(int)$g['service_id'], (int)$g['submission_id']]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r || (int)$r['access_recipient_user_id'] !== (int)$g['user_id'] || (int)$r['submitted_by_user_id'] === (int)$g['user_id']) return;
            require_once __DIR__ . '/notifications.php';
            require_once __DIR__ . '/../i18n.php';   // a background job settles grants too
            NotificationsService::notify($conn, [
                'portal_user_id' => (int)$g['user_id'], 'event_type' => 'access.given', 'entity_type' => 'access_grant',
                'entity_id' => (int)$g['id'], 'entity_ref' => '#' . (int)$g['submission_id'],
                'title' => (string)$r['service_name'],
                'body' => I18n::tFor(NotificationsService::portalLanguage($conn, (int)$g['user_id']), 'access.given.body', ['requester' => (string)$r['requester'], 'request' => (int)$g['submission_id']]),
                'actor_user_id' => (int)$r['submitted_by_user_id'], 'actor_name' => (string)$r['requester'],
            ]);
        } catch (Throwable $e) {
            error_log('[access] telling the recipient of grant ' . (int)($g['id'] ?? 0) . ': ' . $e->getMessage());
        }
    }

    /**
     * Try a failed change again (an analyst's Try again).
     */
    public static function retry(PDO $conn, ActorContext $actor, int $changeId): string
    {
        $c = self::changeFor($conn, $actor, $changeId);
        if ($c['state'] !== 'failed') throw new ServiceError('conflict', 'not_failed', 'Only a failed change can be tried again.');
        $state = self::runChange($conn, $changeId);
        self::settleGrant($conn, (int)$c['grant_id']);
        return $state;
    }

    /**
     * Mark a "by hand" change done, or a failed one done because somebody fixed it in
     * the directory themselves. Recorded with who said so.
     */
    public static function markDone(PDO $conn, ActorContext $actor, int $changeId, string $note = ''): void
    {
        $c = self::changeFor($conn, $actor, $changeId);
        if (!in_array($c['state'], ['waiting', 'failed', 'pending'], true)) throw new ServiceError('conflict', 'finished', 'This change has already finished.');
        $by = trim($actor->actorName) !== '' ? $actor->actorName : 'an analyst';
        $msg = 'Marked done by ' . $by . (trim($note) !== '' ? ': ' . mb_substr(trim($note), 0, 300) : '.');
        $conn->prepare("UPDATE access_changes SET state = 'done', message = ?, completed_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$msg, $changeId]);
        self::afterManualDone($conn, $c);
        self::settleGrant($conn, (int)$c['grant_id']);
    }

    /** Cancel a change that is waiting or failed - the access then stays as it was. */
    public static function cancelChange(PDO $conn, ActorContext $actor, int $changeId): void
    {
        $c = self::changeFor($conn, $actor, $changeId);
        if (!in_array($c['state'], ['waiting', 'failed', 'pending'], true)) throw new ServiceError('conflict', 'finished', 'This change has already finished.');
        $by = trim($actor->actorName) !== '' ? $actor->actorName : 'an analyst';
        $conn->prepare("UPDATE access_changes SET state = 'cancelled', message = CONCAT(COALESCE(message, ''), ?), completed_datetime = UTC_TIMESTAMP() WHERE id = ?")
             ->execute([' Cancelled by ' . $by . '.', $changeId]);
        // With nothing left of that action, the grant goes back to where it was: an add
        // that never happened ends the spell; a removal that never happened keeps it.
        $left = $conn->prepare("SELECT COUNT(*) FROM access_changes WHERE grant_id = ? AND action = ? AND state <> 'cancelled'");
        $left->execute([(int)$c['grant_id'], $c['action']]);
        if (!(int)$left->fetchColumn()) {
            if ($c['action'] === 'add') {
                $conn->prepare("UPDATE access_grants SET state = 'removed', removed_datetime = UTC_TIMESTAMP(), removal_source = 'analyst', removed_reason = ?, removed_by_analyst_id = ? WHERE id = ?")
                     ->execute(['The add was cancelled before it happened.', $actor->actorId ?: null, (int)$c['grant_id']]);
            } else {
                $conn->prepare("UPDATE access_grants SET state = 'active', removal_source = NULL, removed_reason = NULL, removed_by_analyst_id = NULL, removed_by_user_id = NULL WHERE id = ?")
                     ->execute([(int)$c['grant_id']]);
            }
        } else {
            self::settleGrant($conn, (int)$c['grant_id']);
        }
    }

    /** A change by id, in a service the caller can reach. */
    private static function changeFor(PDO $conn, ActorContext $actor, int $changeId): array
    {
        $st = $conn->prepare('SELECT c.*, s.tenant_id FROM access_changes c JOIN access_services s ON s.id = c.service_id WHERE c.id = ?');
        $st->execute([$changeId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c || !self::canReach($actor, (int)$c['tenant_id'])) throw new ServiceError('not_found', 'not_found', 'That change was not found.');
        return $c;
    }

    /** A by-hand change done: mirror it on FreeITSM's copy of the group, if it follows one. */
    private static function afterManualDone(PDO $conn, array $c): void
    {
        if ($c['service_group_id'] === null) return;
        $st = $conn->prepare('SELECT directory_group_id FROM access_service_groups WHERE id = ?');
        $st->execute([(int)$c['service_group_id']]);
        $dg = (int)$st->fetchColumn();
        if ($dg > 0) self::mirrorMembership($conn, $dg, (int)$c['user_id'], (string)$c['action']);
    }

    /**
     * A task changed status (TasksService::announceStatusMove). Done finishes the
     * by-hand change it carries; cancelled fails it, so it is never left waiting.
     */
    public static function taskStatusChanged(PDO $conn, int $taskId, bool $completing, bool $cancelled): void
    {
        if (!self::ready($conn) || $taskId <= 0 || (!$completing && !$cancelled)) return;
        $st = $conn->prepare("SELECT * FROM access_changes WHERE task_id = ? AND state = 'waiting'");
        $st->execute([$taskId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if ($cancelled) {
                $conn->prepare("UPDATE access_changes SET state = 'failed', message = ? WHERE id = ?")
                     ->execute(['The task was cancelled, so the change was not made.', (int)$c['id']]);
                $s = $conn->query('SELECT name FROM access_services WHERE id = ' . (int)$c['service_id'])->fetchColumn();
                self::tellFailure($conn, $c + ['service_name' => $s], 'Task ' . $taskId . ' was cancelled.');
            } else {
                $conn->prepare("UPDATE access_changes SET state = 'done', message = ?, completed_datetime = UTC_TIMESTAMP() WHERE id = ?")
                     ->execute(['The task was completed.', (int)$c['id']]);
                self::afterManualDone($conn, $c);
            }
            self::settleGrant($conn, (int)$c['grant_id']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Catalogue requests
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * A catalogue request was approved: if its item granted a service (snapshotted on
     * the request), give it to the person it is for - the one chosen in the item's People
     * question (GH #572, snapshotted as access_recipient_user_id), else the requester.
     * After the commit; never throws - a failure is a failed change, surfaced like any
     * other. A recipient who has left by now is refused by grant() and the service's
     * people are told (#572 decision 1).
     *
     * @param array $sub  the form_submissions row (id, submitted_by_user_id, access_service_id, access_recipient_user_id)
     */
    public static function afterApproval(PDO $conn, array $sub): void
    {
        try {
            if (!self::formsReady($conn)) return;
            $serviceId = (int)($sub['access_service_id'] ?? 0);
            if ($serviceId <= 0) {
                $st = $conn->prepare('SELECT access_service_id FROM form_submissions WHERE id = ?');
                $st->execute([(int)$sub['id']]);
                $serviceId = (int)$st->fetchColumn();
            }
            // TRAP: read the recipient from the row when the caller did not pass it - a
            // decision hands over the locked form_submissions row, the no-approval path a
            // hand-built array. Falling back to the requester here would give the access
            // to the wrong person, silently.
            $recipient = 0;
            if (self::recipientReady($conn)) {
                if (array_key_exists('access_recipient_user_id', $sub)) {
                    $recipient = (int)$sub['access_recipient_user_id'];
                } else {
                    $st = $conn->prepare('SELECT access_recipient_user_id FROM form_submissions WHERE id = ?');
                    $st->execute([(int)$sub['id']]);
                    $recipient = (int)$st->fetchColumn();
                }
            }
            $userId = $recipient > 0 ? $recipient : (int)($sub['submitted_by_user_id'] ?? 0);
            if ($serviceId <= 0 || $userId <= 0) return;
            self::grant($conn, $serviceId, $userId, ['source' => 'request', 'submission_id' => (int)$sub['id']]);
        } catch (Throwable $e) {
            // The grant could not even be queued (a retired service, a person who has
            // left...). Not silent: logged, and the service's people are told.
            error_log('[access] after approval of request ' . (int)($sub['id'] ?? 0) . ': ' . $e->getMessage());
            self::tellFailure($conn, ['service_id' => (int)($sub['access_service_id'] ?? 0), 'person_name' => '', 'action' => 'add',
                                      'group_name' => '', 'submission_id' => (int)($sub['id'] ?? 0)], $e->getMessage());
        }
    }

    /** The service a catalogue item grants (forms.access_service_id), or null. */
    public static function forForm(PDO $conn, int $formId): ?int
    {
        if (!self::formsReady($conn) || $formId <= 0) return null;
        $st = $conn->prepare('SELECT access_service_id FROM forms WHERE id = ?');
        $st->execute([$formId]);
        $v = (int)$st->fetchColumn();
        return $v > 0 ? $v : null;
    }

    /** GH #572: the label of the People question whose answer gets the access, or null (the requester). */
    public static function recipientQuestionForForm(PDO $conn, int $formId): ?string
    {
        if (!self::recipientReady($conn) || $formId <= 0) return null;
        $st = $conn->prepare('SELECT access_recipient_question FROM forms WHERE id = ?');
        $st->execute([$formId]);
        $v = trim((string)$st->fetchColumn());
        return $v !== '' ? $v : null;
    }

    /**
     * GH #572: who a new request's access is for. The answer to the item's People question
     * (matched by label, the first of that label, as step conditions do), or null for the
     * requester - also when the question was left empty (#572 decision 3) or names the
     * requester themselves. Checked NOW, at submission, so a request for somebody who has
     * left or who belongs to another company is refused with a clear message instead of
     * failing after every approval (#572 point 4).
     *
     * @param array $fieldsById       form_fields rows keyed by id (label, field_type, config)
     * @param array $valuesByFieldId  field id => the stored answer (a lookup: {"id":..,"label":..})
     * @throws ServiceError  the person cannot be given this service
     */
    public static function recipientForRequest(PDO $conn, int $formId, int $serviceId, int $requesterId, array $fieldsById, array $valuesByFieldId): ?int
    {
        $label = self::recipientQuestionForForm($conn, $formId);
        if ($label === null || $serviceId <= 0) return null;
        $want = mb_strtolower($label);
        $id = 0;
        foreach ($fieldsById as $fid => $f) {
            if (($f['field_type'] ?? '') !== 'lookup' || mb_strtolower(trim((string)($f['label'] ?? ''))) !== $want) continue;
            $cfg = is_string($f['config'] ?? null) ? json_decode($f['config'], true) : ($f['config'] ?? null);
            if (!is_array($cfg) || ($cfg['lookup_source'] ?? '') !== 'user') continue;
            $d = json_decode((string)($valuesByFieldId[$fid] ?? ''), true);
            $id = is_array($d) ? (int)($d['id'] ?? 0) : 0;
            break;
        }
        if ($id <= 0 || $id === $requesterId) return null;
        $svc = self::loadRow($conn, $serviceId);
        $u = $conn->prepare('SELECT id, tenant_id, is_active, display_name, email FROM users WHERE id = ?');
        $u->execute([$id]);
        $person = $u->fetch(PDO::FETCH_ASSOC);
        $name = $person ? ($person['display_name'] ?: $person['email']) : '';
        if (!$person) throw new ServiceError('validation', 'invalid_field', 'The person chosen in "' . $label . '" was not found.');
        if (!(int)$person['is_active']) throw new ServiceError('validation', 'invalid_field', $name . ' has been deactivated, so cannot be given ' . ($svc['name'] ?? 'this access') . '.');
        if ($svc && self::personCompany($conn, $person['tenant_id'] !== null ? (int)$person['tenant_id'] : null) !== (int)$svc['tenant_id']) {
            throw new ServiceError('validation', 'invalid_field', $name . ' belongs to another company than ' . $svc['name'] . ', so cannot be given it.');
        }
        return $id;
    }

    /** Store an item's service from a save payload (only when the key was sent). */
    public static function saveForForm(PDO $conn, int $formId, array $in): void
    {
        // GH #572: who gets it - '' = the requester. A label, so no lookup to check: a
        // question that is not (or no longer) on the form leaves the access with the requester.
        if (array_key_exists('access_recipient_question', $in) && self::recipientReady($conn)) {
            $q = mb_substr(trim((string)$in['access_recipient_question']), 0, 255);
            $conn->prepare('UPDATE forms SET access_recipient_question = ? WHERE id = ?')->execute([$q !== '' ? $q : null, $formId]);
        }
        if (!array_key_exists('access_service_id', $in) || !self::formsReady($conn)) return;
        $v = (int)$in['access_service_id'];
        if ($v > 0) {
            $st = $conn->prepare('SELECT is_active FROM access_services WHERE id = ?');
            $st->execute([$v]);
            $a = $st->fetchColumn();
            if ($a === false) throw new ServiceError('validation', 'invalid_field', 'That access service does not exist.');
        }
        $conn->prepare('UPDATE forms SET access_service_id = ? WHERE id = ?')->execute([$v > 0 ? $v : null, $formId]);
    }

    /** Carry the service to a new version (FormsService::createVersion) - or Save would drop it. */
    public static function copyForForm(PDO $conn, array $src, int $newId): void
    {
        if (!self::formsReady($conn) || !array_key_exists('access_service_id', $src)) return;
        $conn->prepare('UPDATE forms SET access_service_id = ? WHERE id = ?')
             ->execute([$src['access_service_id'] !== null ? (int)$src['access_service_id'] : null, $newId]);
        if (self::recipientReady($conn) && array_key_exists('access_recipient_question', $src)) {   // GH #572
            $conn->prepare('UPDATE forms SET access_recipient_question = ? WHERE id = ?')->execute([$src['access_recipient_question'], $newId]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Owner approval ("The access service's owner" step)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * The owner, owner group and deputy of a service, for the approval engine.
     *
     * @return ?array{id:int, name:string, owner_user_id:?int, owner_group_id:?int, deputy_user_id:?int}
     */
    public static function ownersOf(PDO $conn, int $serviceId): ?array
    {
        if (!self::ready($conn) || $serviceId <= 0) return null;
        $st = $conn->prepare('SELECT id, name, owner_user_id, owner_group_id, deputy_user_id FROM access_services WHERE id = ?');
        $st->execute([$serviceId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  After an import: compare the records with the groups
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Compare every service that follows a group from this provider with the group's
     * members as the import just saw them (rule 4).
     *
     *   - in every group the service follows, no record -> "found in the directory"
     *     (a grant with source 'directory'). Never removed by FreeITSM on its own.
     *   - a record that has access, but they are no longer in a group the service
     *     follows -> "removed in the directory".
     *
     * Changes still on their way are left alone - the import may simply predate them.
     *
     * @return array{found:int, gone:int}
     */
    public static function reconcileProvider(PDO $conn, int $providerId): array
    {
        $out = ['found' => 0, 'gone' => 0];
        if (!self::ready($conn)) return $out;
        $st = $conn->prepare(
            "SELECT DISTINCT asg.service_id FROM access_service_groups asg
               JOIN directory_groups dg ON dg.id = asg.directory_group_id
              WHERE dg.provider_id = ?"
        );
        $st->execute([$providerId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $r = self::reconcileService($conn, (int)$sid);
            $out['found'] += $r['found'];
            $out['gone'] += $r['gone'];
        }
        return $out;
    }

    /** One service against its groups. */
    public static function reconcileService(PDO $conn, int $serviceId): array
    {
        $out = ['found' => 0, 'gone' => 0];
        $svc = self::loadRow($conn, $serviceId);
        if (!$svc) return $out;
        $groups = array_values(array_filter(self::groupsFor($conn, [$serviceId])[$serviceId] ?? [], fn($g) => $g['directory_group_id'] !== null && $g['group_active']));
        if (!$groups) return $out;
        // Who is in EVERY group the service follows.
        $inAll = null;
        foreach ($groups as $g) {
            $st = $conn->prepare('SELECT user_id FROM directory_group_members WHERE group_id = ?');
            $st->execute([$g['directory_group_id']]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $inAll = $inAll === null ? $ids : array_values(array_intersect($inAll, $ids));
        }
        $inAll = array_flip($inAll ?? []);
        $st = $conn->prepare("SELECT * FROM access_grants WHERE service_id = ? AND state <> 'removed'");
        $st->execute([$serviceId]);
        $grants = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) $grants[(int)$g['user_id']] = $g;

        foreach ($grants as $uid => $g) {
            if ($g['state'] !== 'active' || isset($inAll[$uid])) continue;
            $conn->prepare("UPDATE access_grants SET state = 'removed', removed_datetime = UTC_TIMESTAMP(), removal_source = 'directory',
                                   removed_reason = 'No longer in the group in the directory.' WHERE id = ?")->execute([(int)$g['id']]);
            $out['gone']++;
        }
        if (!(int)$svc['is_active']) return $out;   // a retired service records no newcomers
        $company = (int)$svc['tenant_id'];
        foreach (array_keys($inAll) as $uid) {
            if (isset($grants[$uid])) continue;
            $p = $conn->prepare('SELECT tenant_id, is_active FROM users WHERE id = ?');
            $p->execute([$uid]);
            $u = $p->fetch(PDO::FETCH_ASSOC);
            if (!$u || !(int)$u['is_active']) continue;
            if (self::personCompany($conn, $u['tenant_id'] !== null ? (int)$u['tenant_id'] : null) !== $company) continue;
            $conn->prepare("INSERT INTO access_grants (service_id, user_id, state, source, granted_datetime) VALUES (?, ?, 'active', 'directory', UTC_TIMESTAMP())")
                 ->execute([$serviceId, $uid]);
            $out['found']++;
        }
        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Telling people
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * A change failed: the bell, for every analyst who manages access services
     * (Forms -> Settings -> Access services), and the analyst who asked for it.
     * Watchtower counts failed changes on its own (watchtower_queries.php).
     */
    private static function tellFailure(PDO $conn, array $c, string $message): void
    {
        try {
            require_once __DIR__ . '/notifications.php';
            require_once __DIR__ . '/../rbac.php';
            $serviceId = (int)($c['service_id'] ?? 0);
            if ($serviceId <= 0) return;
            $name = (string)($c['service_name'] ?? '');
            if ($name === '') $name = (string)$conn->query('SELECT name FROM access_services WHERE id = ' . $serviceId)->fetchColumn();
            $who = [];
            foreach ($conn->query('SELECT id FROM analysts WHERE COALESCE(is_active, 1) = 1')->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                if (analystHasCapability($conn, (int)$aid, Cap::ACCESS_SERVICES)) $who[] = (int)$aid;
            }
            if (!empty($c['triggered_by_analyst_id'])) $who[] = (int)$c['triggered_by_analyst_id'];
            $what = ($c['action'] ?? 'add') === 'remove' ? 'remove' : 'add';
            $languages = NotificationsService::languages($conn, $who);
            if (($c['person_name'] ?? '') === '') $what = 'failed';
            foreach (array_unique($who) as $aid) {
                $locale = $languages[$aid] ?? 'en';
                $title = I18n::tFor($locale, 'common.bell.' . $what, [
                    'name' => $c['person_name'] ?? '', 'service' => $name,
                ]);
                NotificationsService::notify($conn, [
                    'analyst_id'  => $aid,
                    'event_type'  => 'access.change_failed',
                    'entity_type' => 'access_service',
                    'entity_id'   => $serviceId,
                    'title'       => $title,
                    'body'        => mb_substr($message, 0, 480),
                    'actor_name'  => I18n::tFor($locale, 'common.bell.access'),
                ]);
            }
        } catch (Throwable $e) {
            error_log('[access] tell failure: ' . $e->getMessage());
        }
    }

    /**
     * The Access card on Watchtower (Access-Module-Design stage 3): what needs someone to act.
     * $scopeSql / $scopeArgs: the company filter on alias s (activeTenantReadFilter), '' for none.
     *   red:   reviews overdue, removals a review decided that have not happened, changes that
     *          failed and are still failed, leavers still holding access
     *   amber: services with nobody to own them, privileged access given in the last 7 days
     * Each figure is its own try: a table Database Verification has not added yet gives 0.
     */
    public static function watchtower(PDO $conn, string $scopeSql = '', array $scopeArgs = []): array
    {
        $out = ['services' => 0, 'reviews_overdue' => 0, 'removals_open' => 0, 'changes_failed' => 0, 'leavers' => 0,
                'no_owner' => 0, 'privileged_new' => 0, 'privileged_holders' => 0, 'show' => false];
        if (!self::ready($conn)) return $out;
        $n = function (string $sql) use ($conn, $scopeArgs): int {
            try { $q = $conn->prepare($sql); $q->execute($scopeArgs); return (int)$q->fetchColumn(); } catch (Throwable $e) { return 0; }
        };
        $out['services'] = $n("SELECT COUNT(*) FROM access_services s WHERE s.is_active = 1$scopeSql");
        $out['show'] = $out['services'] > 0;
        $out['reviews_overdue'] = $n("SELECT COUNT(*) FROM access_review_items i JOIN access_review_campaigns c ON c.id = i.campaign_id JOIN access_services s ON s.id = i.service_id
                                      WHERE i.state = 'open' AND c.due_date < UTC_DATE()$scopeSql");
        $out['removals_open'] = $n("SELECT COUNT(*) FROM access_review_decisions d JOIN access_services s ON s.id = d.service_id
                                     WHERE d.decision = 'remove' AND COALESCE(d.removal_state, 'pending') <> 'done'$scopeSql");
        $out['changes_failed'] = $n("SELECT COUNT(*) FROM access_changes c JOIN access_services s ON s.id = c.service_id WHERE c.state = 'failed'$scopeSql");
        $out['leavers'] = $n("SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN users u ON u.id = g.user_id AND u.is_active = 0
                               JOIN access_services s ON s.id = g.service_id WHERE g.state = 'active'$scopeSql");
        $out['no_owner'] = $n("SELECT COUNT(*) FROM access_services s
                           LEFT JOIN users ou ON ou.id = s.owner_user_id LEFT JOIN knowledge_user_groups og ON og.id = s.owner_group_id
                               WHERE s.is_active = 1 AND COALESCE(ou.is_active, 0) = 0 AND COALESCE(og.is_active, 0) = 0$scopeSql");
        if (self::sensColReady($conn)) {
            $out['privileged_new'] = $n("SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN access_services s ON s.id = g.service_id
                                          WHERE s.sensitivity = 'high' AND g.state IN ('active', 'adding') AND g.granted_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY$scopeSql");
            $out['privileged_holders'] = $n("SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN access_services s ON s.id = g.service_id
                                              WHERE s.sensitivity = 'high' AND g.state = 'active'$scopeSql");
        }
        return $out;
    }

    /** Failed changes in the last 24 hours, for Watchtower: [count, last service name, last message]. */
    public static function failedRecently(PDO $conn): array
    {
        if (!self::ready($conn)) return [0, '', ''];
        try {
            $r = $conn->query(
                "SELECT COUNT(*) AS n,
                        SUBSTRING_INDEX(GROUP_CONCAT(s.name ORDER BY c.id DESC SEPARATOR '||'), '||', 1) AS last_name,
                        SUBSTRING_INDEX(GROUP_CONCAT(c.message ORDER BY c.id DESC SEPARATOR '||'), '||', 1) AS last_error
                   FROM access_changes c JOIN access_services s ON s.id = c.service_id
                  WHERE c.state = 'failed' AND c.created_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR"
            )->fetch(PDO::FETCH_ASSOC);
            return [(int)$r['n'], (string)($r['last_name'] ?? ''), (string)($r['last_error'] ?? '')];
        } catch (Throwable $e) {
            return [0, '', ''];
        }
    }
}

/**
 * Has Database Verification added the Entra write columns? A light copy of
 * accessEntraWriteColumnsReady() so reading a service never loads the Graph code.
 */
function accessEntraWriteColumnsReadyLight(PDO $conn): bool
{
    static $ok = [];
    $k = spl_object_id($conn);
    if (!isset($ok[$k])) {
        try { $conn->query('SELECT graph_write_enabled FROM auth_providers LIMIT 0'); $ok[$k] = true; }
        catch (Throwable $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}
