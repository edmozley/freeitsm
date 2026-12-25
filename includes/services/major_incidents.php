<?php
/**
 * Major incidents - the service (wiki Major-Incidents-Design, stage 1).
 *
 * IN PLAIN TERMS
 * --------------
 * A major incident is a MODULE ON TOP OF A TICKET (decided 24 Dec 2026). The incident itself
 * stays a ticket - assignment, SLAs, emails with the people affected, notes, permissions,
 * audit, reporting all keep working on it - and this module holds the procedure around it:
 * who declared it, against which criteria, who holds which role, the meeting link, a single
 * timeline, and its end (resolved, or stood down when it was declared in error).
 *
 *  - Declaring needs Cap::MAJOR_INCIDENTS_DECLARE. It is done from a ticket, or from the
 *    module, when declaring CREATES the ticket (the declarer is its requester) - so a major
 *    incident is always an incident, and "how many incidents" still counts it.
 *  - Running it (roles, summary, meeting link, resolve, stand down) needs the same capability,
 *    or being its major incident manager.
 *  - Seeing it needs module access AND being able to see its ticket: the list and every read
 *    go through ticketScopeFilter() / analystCanAccessTicket(), so a major incident is never
 *    more visible than the ticket it is about.
 *
 * TRAP: one ACTIVE major incident per ticket - checked inside the transaction with FOR UPDATE
 * on the ticket row, so two people pressing Declare at the same moment get one, not two.
 *
 * @wiki Major-Incidents-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../ticket_department_scope.php';
require_once __DIR__ . '/../i18n.php';
require_once __DIR__ . '/tickets.php';

final class MajorIncidentsService
{
    const STATUSES = ['active', 'resolved', 'stood_down'];

    /** True once Database Verification has made the tables. */
    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $conn->query("SELECT 1 FROM major_incidents LIMIT 0");
                $conn->query("SELECT 1 FROM major_incident_events LIMIT 0");
                $conn->query("SELECT 1 FROM major_incident_role_holders LIMIT 0");
                $ready = true;
            } catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /** The reference people say out loud: MI-0007. */
    public static function reference(int $id): string
    {
        return 'MI-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    }

    // ======================================================================
    //  Settings: criteria and roles
    // ======================================================================

    public static function criteria(PDO $conn, bool $activeOnly = false): array
    {
        $rows = $conn->query("SELECT id, name, description, display_order, is_active FROM major_incident_criteria"
            . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'description' => $r['description'],
                                    'is_active' => (bool)(int)$r['is_active']], $rows);
    }

    public static function roles(PDO $conn, bool $activeOnly = false): array
    {
        $rows = $conn->query("SELECT id, name, description, is_manager, is_required, display_order, is_active FROM major_incident_roles"
            . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY is_manager DESC, display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'description' => $r['description'],
                                    'is_manager' => (bool)(int)$r['is_manager'], 'is_required' => (bool)(int)$r['is_required'] || (bool)(int)$r['is_manager'],
                                    'is_active' => (bool)(int)$r['is_active']], $rows);
    }

    /** The manager role's id (the one with is_manager); null only on a broken install. */
    public static function managerRoleId(PDO $conn): ?int
    {
        $v = $conn->query("SELECT id FROM major_incident_roles WHERE is_manager = 1 ORDER BY id LIMIT 1")->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    /**
     * Saves a criterion (id absent = new). Nothing is deleted: major incidents keep the name
     * they were declared with, so an unwanted criterion is switched off.
     *
     * @param array $in  id?, name, description, is_active
     */
    public static function saveCriterion(PDO $conn, ActorContext $ctx, array $in): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the criterion a name.');
        $desc = trim((string)($in['description'] ?? '')) ?: null;
        $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            $u = $conn->prepare("UPDATE major_incident_criteria SET name = ?, description = ?, is_active = ? WHERE id = ?");
            $u->execute([mb_substr($name, 0, 150), $desc ? mb_substr($desc, 0, 500) : null, $active, $id]);
            return $id;
        }
        $next = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM major_incident_criteria")->fetchColumn();
        $conn->prepare("INSERT INTO major_incident_criteria (name, description, display_order, is_active) VALUES (?, ?, ?, ?)")
             ->execute([mb_substr($name, 0, 150), $desc ? mb_substr($desc, 0, 500) : null, $next, $active]);
        return (int)$conn->lastInsertId();
    }

    /**
     * Saves a role (id absent = new). The manager role cannot be switched off or lose its
     * "manager" mark - it is the one role every major incident has.
     *
     * @param array $in  id?, name, description, is_required, is_active
     */
    public static function saveRole(PDO $conn, ActorContext $ctx, array $in): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Give the role a name.');
        $desc = trim((string)($in['description'] ?? '')) ?: null;
        $required = !empty($in['is_required']) ? 1 : 0;
        $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            $isManager = (int)$conn->query("SELECT is_manager FROM major_incident_roles WHERE id = " . $id)->fetchColumn() === 1;
            if ($isManager) { $required = 1; $active = 1; }
            $conn->prepare("UPDATE major_incident_roles SET name = ?, description = ?, is_required = ?, is_active = ? WHERE id = ?")
                 ->execute([mb_substr($name, 0, 100), $desc ? mb_substr($desc, 0, 500) : null, $required, $active, $id]);
            return $id;
        }
        $next = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM major_incident_roles")->fetchColumn();
        $conn->prepare("INSERT INTO major_incident_roles (name, description, is_required, display_order, is_active) VALUES (?, ?, ?, ?, ?)")
             ->execute([mb_substr($name, 0, 100), $desc ? mb_substr($desc, 0, 500) : null, $required, $next, $active]);
        return (int)$conn->lastInsertId();
    }

    /**
     * Moves a criterion or a role one place up or down.
     *
     * @param string $kind  criterion | role
     * @param int $dir  -1 up, 1 down
     */
    public static function move(PDO $conn, string $kind, int $id, int $dir): void
    {
        $table = $kind === 'role' ? 'major_incident_roles' : 'major_incident_criteria';
        $ids = $conn->query("SELECT id FROM $table ORDER BY " . ($kind === 'role' ? 'is_manager DESC, ' : '') . "display_order, id")->fetchAll(PDO::FETCH_COLUMN);
        $ids = array_map('intval', $ids);
        $i = array_search($id, $ids, true);
        $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $u = $conn->prepare("UPDATE $table SET display_order = ? WHERE id = ?");
        foreach ($ids as $n => $rid) $u->execute([($n + 1) * 10, $rid]);
    }

    // ======================================================================
    //  Who may do what
    // ======================================================================

    /** May this analyst declare major incidents? */
    public static function canDeclare(PDO $conn, int $analystId): bool
    {
        return analystHasCapability($conn, $analystId, Cap::MAJOR_INCIDENTS_DECLARE);
    }

    /** May this analyst run this major incident - declare permission, or its manager? */
    public static function canRun(PDO $conn, int $analystId, int $miId): bool
    {
        if (self::canDeclare($conn, $analystId)) return true;
        $st = $conn->prepare("SELECT 1 FROM major_incident_role_holders h JOIN major_incident_roles r ON r.id = h.role_id
                               WHERE h.major_incident_id = ? AND h.analyst_id = ? AND r.is_manager = 1");
        $st->execute([$miId, $analystId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * May this analyst see this major incident? It exists and they may open its ticket. The
     * module is the caller's to check (recent trail, record preview and entity links gate it).
     */
    public static function canSee(PDO $conn, int $analystId, int $id): bool
    {
        if ($id <= 0 || !self::ready($conn)) return false;
        $st = $conn->prepare("SELECT ticket_id FROM major_incidents WHERE id = ?");
        $st->execute([$id]);
        $t = $st->fetchColumn();
        return $t !== false && analystCanAccessTicket($conn, $analystId, (int)$t);
    }

    /**
     * The major incidents that involve a record, newest first - for the pages that show a
     * record's neighbours:
     *   person - the person raised its ticket (the requester);
     *   asset  - its ticket is linked to the asset.
     * Only major incidents whose ticket the analyst may see. Returns ['total' => int, 'rows' => listFor() rows].
     */
    public static function involving(PDO $conn, int $analystId, string $kind, int $id, int $limit = 50): array
    {
        if (!self::ready($conn) || $id <= 0) return ['total' => 0, 'rows' => []];
        if ($kind === 'person') {
            $cond = 't.user_id = ?';
        } elseif ($kind === 'asset') {
            $cond = 'EXISTS (SELECT 1 FROM ticket_assets ta WHERE ta.ticket_id = t.id AND ta.asset_id = ?)';
        } else {
            return ['total' => 0, 'rows' => []];
        }
        [$scope, $args] = ticketScopeFilter($conn, $analystId, 't');
        $args = array_merge([$id], $args);
        // The count reads the same joins and conditions as the rows, so the two always agree.
        $c = $conn->prepare("SELECT COUNT(*) FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
                              WHERE $cond AND t.deleted_datetime IS NULL" . $scope);
        $c->execute($args);
        $total = (int)$c->fetchColumn();
        if ($total === 0) return ['total' => 0, 'rows' => []];
        $st = $conn->prepare("SELECT m.id FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
                               WHERE $cond AND t.deleted_datetime IS NULL" . $scope . "
                            ORDER BY m.declared_datetime DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute($args);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $rows = self::listFor($conn, $analystId, ['ids' => $ids], count($ids));
        usort($rows, fn($a, $b) => strcmp((string)$b['declared_datetime'], (string)$a['declared_datetime']));
        return ['total' => $total, 'rows' => $rows];
    }

    /** The major incident row, if this analyst may see its ticket; not found otherwise. */
    private static function loadForActor(PDO $conn, ActorContext $ctx, int $id): array
    {
        $st = $conn->prepare("SELECT * FROM major_incidents WHERE id = ?");
        $st->execute([$id]);
        $mi = $st->fetch(PDO::FETCH_ASSOC);
        if (!$mi) throw new ServiceError('not_found', 'not_found', 'Major incident not found.');
        if ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, (int)$mi['ticket_id'])) {
            throw new ServiceError('not_found', 'not_found', 'Major incident not found.');
        }
        return $mi;
    }

    private static function assertCanRun(PDO $conn, ActorContext $ctx, array $mi): void
    {
        if ($ctx->actorId > 0 && !self::canRun($conn, $ctx->actorId, (int)$mi['id'])) {
            throw new ServiceError('forbidden', 'forbidden', 'Only its major incident manager, or someone allowed to declare major incidents, can change this.');
        }
        if ($mi['status'] !== 'active') {
            throw new ServiceError('validation', 'not_active', 'This major incident is no longer active.');
        }
    }

    /** One line on the timeline. */
    private static function event(PDO $conn, int $miId, ActorContext $ctx, string $event, ?string $detail = null): void
    {
        $conn->prepare("INSERT INTO major_incident_events (major_incident_id, event, analyst_id, detail, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$miId, $event, $ctx->actorId > 0 ? $ctx->actorId : null, $detail !== null ? mb_substr($detail, 0, 1000) : null]);
    }

    /**
     * The bell (and email, by their Preferences) for analysts on a major incident - never for
     * whoever made the change, and a notice never undoes it.
     *   major_incident.role  - you were given a role on it (the manager when it is declared);
     *   major_incident.ended - one you hold a role on was resolved or stood down.
     *
     * @param int[] $analystIds
     */
    private static function tell(PDO $conn, ActorContext $ctx, int $miId, array $analystIds, string $type, string $body): void
    {
        try {
            require_once __DIR__ . '/notifications.php';
            $st = $conn->prepare("SELECT m.summary, t.subject FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id WHERE m.id = ?");
            $st->execute([$miId]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $ref = self::reference($miId);
            $title = trim($ref . ' ' . (string)(($r['summary'] ?? '') !== '' ? $r['summary'] : ($r['subject'] ?? '')));
            foreach (array_unique(array_map('intval', $analystIds)) as $to) {
                if ($to <= 0 || $to === $ctx->actorId || !NotificationsService::typeEnabled($conn, $to, $type)) continue;
                NotificationsService::notify($conn, ['analyst_id' => $to, 'event_type' => $type, 'entity_type' => 'major_incident',
                    'entity_id' => $miId, 'entity_ref' => $ref, 'title' => mb_substr($title, 0, 250),
                    'body' => $body, 'actor_id' => $ctx->actorId ?: null, 'actor_name' => $ctx->actorName ?: null]);
            }
        } catch (Throwable $e) {
            error_log('major incidents: notice: ' . $e->getMessage());   // a notice never undoes the change
        }
    }

    /** An internal note on the major incident's ticket, so the ticket's own history tells the story too. */
    private static function ticketNote(PDO $conn, ActorContext $ctx, int $ticketId, string $text): void
    {
        try {
            TicketsService::createNote($conn, $ctx, $ticketId, ['text' => $text, 'is_internal' => true]);
        } catch (Throwable $e) {
            error_log('major incidents: ticket note: ' . $e->getMessage());   // never stops the major incident
        }
    }

    // ======================================================================
    //  Declare
    // ======================================================================

    /**
     * Declares a major incident on a ticket - or, with new_ticket, creates the ticket first
     * (the declarer is its requester, the first contact). Returns the major incident's id.
     *
     * @param array $in  ticket_id | new_ticket {subject, description, requester_email (default: the declarer's), tenant_id};
     *                   criteria_ids [], manager_analyst_id,
     *                   summary, bridge_url
     */
    public static function declare(PDO $conn, ActorContext $ctx, array $in): int
    {
        if ($ctx->actorId > 0 && !self::canDeclare($conn, $ctx->actorId)) {
            throw new ServiceError('forbidden', 'forbidden', 'You are not allowed to declare major incidents.');
        }
        $summary = trim((string)($in['summary'] ?? ''));
        $bridge = self::cleanUrl($in['bridge_url'] ?? '');
        $managerId = (int)($in['manager_analyst_id'] ?? 0) ?: ($ctx->actorId > 0 ? $ctx->actorId : 0);
        if ($managerId <= 0) throw new ServiceError('validation', 'missing_field', 'Choose the major incident manager.');
        $mgr = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_active = 1");
        $mgr->execute([$managerId]);
        if (!$mgr->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'The major incident manager must be an active analyst.');
        $criteriaIds = array_values(array_unique(array_filter(array_map('intval', (array)($in['criteria_ids'] ?? [])))));

        // Declared from the module with no ticket yet: the ticket first, as any other incident.
        $ticketId = (int)($in['ticket_id'] ?? 0);
        if ($ticketId <= 0) {
            $nt = (array)($in['new_ticket'] ?? []);
            $subject = trim((string)($nt['subject'] ?? ''));
            if ($subject === '') throw new ServiceError('validation', 'missing_field', 'Give the incident a subject, or choose its ticket.');
            $me = $conn->prepare("SELECT email, full_name FROM analysts WHERE id = ?");
            $me->execute([$ctx->actorId]);
            $who = $me->fetch(PDO::FETCH_ASSOC) ?: ['email' => '', 'full_name' => ''];
            // The company, as the New ticket form decides it (api/tickets/create_ticket.php, GH #218):
            // the active company; in the all-companies view the one chosen (and reachable), or the
            // only reachable one - never a guess between several.
            $tenant = (int)getActiveTenantId($conn, $ctx->actorId > 0 ? $ctx->actorId : null);
            if ($ctx->actorId > 0 && isActiveTenantAll($conn)) {
                $reachable = array_map('intval', getAccessibleTenantIds($conn, $ctx->actorId));
                $wanted = (int)($nt['tenant_id'] ?? 0);
                if ($wanted && in_array($wanted, $reachable, true)) $tenant = $wanted;
                elseif (count($reachable) === 1) $tenant = $reachable[0];
                else throw new ServiceError('validation', 'missing_field', 'Choose which company this incident is for.');
            }
            // Who reported it: the address given, else the declarer's own. TRAP: an analyst account can carry an
            // address that is not a real one (admin@localhost on a fresh install) - ask for one rather than let
            // createTicket() fail with a message about a field the form never showed.
            $reporter = strtolower(trim((string)($nt['requester_email'] ?? '')));
            $reporterName = '';
            if ($reporter === '') { $reporter = strtolower(trim((string)$who['email'])); $reporterName = (string)$who['full_name']; }
            if (!filter_var($reporter, FILTER_VALIDATE_EMAIL)) {
                throw new ServiceError('validation', 'missing_field', 'Enter the email address of whoever reported it.');
            }
            $ticketId = TicketsService::createTicket($conn, $ctx, $tenant, [
                'subject' => mb_substr($subject, 0, 255),
                'description' => trim((string)($nt['description'] ?? '')) ?: $summary,
                'requester_email' => $reporter, 'requester_name' => $reporterName,
            ], $ctx->actorId > 0 ? $ctx->actorId : null, 'Created when a major incident was declared');
        } elseif ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, $ticketId)) {
            throw new ServiceError('not_found', 'not_found', 'Ticket not found.');
        }

        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            // TRAP: lock the ticket row, then look - two Declare presses at once get one major incident.
            $t = $conn->prepare("SELECT id, tenant_id FROM tickets WHERE id = ? FOR UPDATE");
            $t->execute([$ticketId]);
            $ticket = $t->fetch(PDO::FETCH_ASSOC);
            if (!$ticket) throw new ServiceError('not_found', 'not_found', 'Ticket not found.');
            $dup = $conn->prepare("SELECT id FROM major_incidents WHERE ticket_id = ? AND status = 'active'");
            $dup->execute([$ticketId]);
            if ($dup->fetchColumn()) throw new ServiceError('conflict', 'already_major', 'This ticket is already a major incident.');

            $conn->prepare("INSERT INTO major_incidents (tenant_id, ticket_id, status, summary, bridge_url, declared_by, declared_datetime)
                            VALUES (?, ?, 'active', ?, ?, ?, UTC_TIMESTAMP())")
                 ->execute([$ticket['tenant_id'], $ticketId, $summary !== '' ? mb_substr($summary, 0, 1000) : null, $bridge, $ctx->actorId > 0 ? $ctx->actorId : null]);
            $miId = (int)$conn->lastInsertId();

            if ($criteriaIds) {
                $ph = implode(',', array_fill(0, count($criteriaIds), '?'));
                $cr = $conn->prepare("SELECT id, name FROM major_incident_criteria WHERE id IN ($ph)");
                $cr->execute($criteriaIds);
                $ins = $conn->prepare("INSERT INTO major_incident_criteria_met (major_incident_id, criterion_id, name) VALUES (?, ?, ?)");
                foreach ($cr->fetchAll(PDO::FETCH_ASSOC) as $c) $ins->execute([$miId, (int)$c['id'], $c['name']]);
            }
            $roleId = self::managerRoleId($conn);
            if ($roleId) {
                $conn->prepare("INSERT INTO major_incident_role_holders (major_incident_id, role_id, analyst_id, assigned_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
                     ->execute([$miId, $roleId, $managerId]);
            }
            self::event($conn, $miId, $ctx, 'declared', $summary !== '' ? $summary : null);
            if ($roleId) self::event($conn, $miId, $ctx, 'role_set', self::roleName($conn, $roleId) . ': ' . self::analystName($conn, $managerId));
            if ($own) $conn->commit();
        } catch (Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        self::ticketNote($conn, $ctx, $ticketId, t('major-incidents.note.declared', ['ref' => self::reference($miId), 'manager' => self::analystName($conn, $managerId)]));
        if ($roleId) self::tell($conn, $ctx, $miId, [$managerId], 'major_incident.role', self::roleName($conn, $roleId));
        self::dispatch($conn, 'major_incident.declared', $miId);
        return $miId;
    }

    // ======================================================================
    //  Run it
    // ======================================================================

    /** Gives a role to an analyst, or takes it away (analyst null). The manager role cannot be emptied. */
    public static function setRole(PDO $conn, ActorContext $ctx, int $miId, int $roleId, ?int $analystId): void
    {
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        $r = $conn->prepare("SELECT id, name, is_manager FROM major_incident_roles WHERE id = ?");
        $r->execute([$roleId]);
        $role = $r->fetch(PDO::FETCH_ASSOC);
        if (!$role) throw new ServiceError('validation', 'invalid_field', 'That role does not exist.');
        if ($analystId === null || $analystId <= 0) {
            if ((int)$role['is_manager'] === 1) throw new ServiceError('validation', 'invalid_field', 'A major incident always has a manager - give the role to someone else instead.');
            $conn->prepare("DELETE FROM major_incident_role_holders WHERE major_incident_id = ? AND role_id = ?")->execute([$miId, $roleId]);
            self::event($conn, $miId, $ctx, 'role_cleared', $role['name']);
            return;
        }
        $a = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_active = 1");
        $a->execute([$analystId]);
        if (!$a->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose an active analyst.');
        $was = $conn->prepare("SELECT analyst_id FROM major_incident_role_holders WHERE major_incident_id = ? AND role_id = ?");
        $was->execute([$miId, $roleId]);
        $already = (int)$was->fetchColumn() === $analystId;
        $conn->prepare("INSERT INTO major_incident_role_holders (major_incident_id, role_id, analyst_id, assigned_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())
                        ON DUPLICATE KEY UPDATE analyst_id = VALUES(analyst_id), assigned_datetime = VALUES(assigned_datetime)")
             ->execute([$miId, $roleId, $analystId]);
        self::event($conn, $miId, $ctx, 'role_set', $role['name'] . ': ' . self::analystName($conn, $analystId));
        if (!$already) self::tell($conn, $ctx, $miId, [$analystId], 'major_incident.role', (string)$role['name']);
    }

    /**
     * Changes the summary and/or the meeting link - only the keys given.
     *
     * @param array $in  summary, bridge_url
     */
    public static function setDetails(PDO $conn, ActorContext $ctx, int $miId, array $in): void
    {
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        if (array_key_exists('summary', $in)) {
            $s = trim((string)$in['summary']);
            $conn->prepare("UPDATE major_incidents SET summary = ? WHERE id = ?")->execute([$s !== '' ? mb_substr($s, 0, 1000) : null, $miId]);
            if ($s !== (string)$mi['summary']) self::event($conn, $miId, $ctx, 'summary', $s !== '' ? $s : null);
        }
        if (array_key_exists('bridge_url', $in)) {
            $u = self::cleanUrl($in['bridge_url']);
            $conn->prepare("UPDATE major_incidents SET bridge_url = ? WHERE id = ?")->execute([$u, $miId]);
            if ($u !== $mi['bridge_url']) self::event($conn, $miId, $ctx, 'bridge', $u);
        }
    }

    /** Adds a line to the timeline by hand - what happened, in the person's words. */
    public static function addUpdate(PDO $conn, ActorContext $ctx, int $miId, string $text): void
    {
        $mi = self::loadForActor($conn, $ctx, $miId);
        if ($mi['status'] !== 'active') throw new ServiceError('validation', 'not_active', 'This major incident is no longer active.');
        $text = trim($text);
        if ($text === '') throw new ServiceError('validation', 'missing_field', 'Write what happened.');
        self::event($conn, $miId, $ctx, 'update', $text);
    }

    /**
     * Ends it. Resolved: the incident is over (every required role must be held). Stood down: it
     * was declared in error - a reason is required, and it stays in the history.
     *
     * @param string $how  resolved | stood_down
     */
    public static function close(PDO $conn, ActorContext $ctx, int $miId, string $how, string $note = '', ?bool $resolveChildren = null): void
    {
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        $note = trim($note);
        if ($how === 'stood_down') {
            if ($note === '') throw new ServiceError('validation', 'missing_field', 'Say why it is being stood down.');
            $conn->prepare("UPDATE major_incidents SET status = 'stood_down', stood_down_reason = ?, resolved_by = ?, resolved_datetime = UTC_TIMESTAMP() WHERE id = ? AND status = 'active'")
                 ->execute([mb_substr($note, 0, 1000), $ctx->actorId > 0 ? $ctx->actorId : null, $miId]);
            self::event($conn, $miId, $ctx, 'stood_down', $note);
            self::ticketNote($conn, $ctx, (int)$mi['ticket_id'], t('major-incidents.note.stood_down', ['ref' => self::reference($miId), 'reason' => $note]));
            self::tellHolders($conn, $ctx, $miId, t('major-incidents.status.stood_down') . ': ' . $note);
            self::dispatch($conn, 'major_incident.stood_down', $miId);
            return;
        }
        if ($how !== 'resolved') throw new ServiceError('validation', 'invalid_field', 'Unknown way to close a major incident.');
        $missing = $conn->prepare("SELECT r.name FROM major_incident_roles r
                                    WHERE r.is_active = 1 AND (r.is_required = 1 OR r.is_manager = 1)
                                      AND NOT EXISTS (SELECT 1 FROM major_incident_role_holders h WHERE h.major_incident_id = ? AND h.role_id = r.id)");
        $missing->execute([$miId]);
        $names = $missing->fetchAll(PDO::FETCH_COLUMN);
        if ($names) throw new ServiceError('validation', 'roles_missing', 'Give these roles to someone first: ' . implode(', ', $names) . '.');
        $conn->prepare("UPDATE major_incidents SET status = 'resolved', resolved_by = ?, resolved_datetime = UTC_TIMESTAMP() WHERE id = ? AND status = 'active'")
             ->execute([$ctx->actorId > 0 ? $ctx->actorId : null, $miId]);
        self::event($conn, $miId, $ctx, 'resolved', $note !== '' ? $note : null);
        self::ticketNote($conn, $ctx, (int)$mi['ticket_id'], t('major-incidents.note.resolved', ['ref' => self::reference($miId)]) . ($note !== '' ? "\n\n" . $note : ''));
        self::tellHolders($conn, $ctx, $miId, t('major-incidents.status.resolved') . ($note !== '' ? ': ' . $note : ''));
        // Stage 2: the children resolved with it - always, never, or as the person chose (Ask).
        $mode = self::settings($conn)['children_on_resolve'];
        if ($mode === 'always' || ($mode === 'ask' && $resolveChildren === true)) self::resolveChildren($conn, $ctx, $miId, $note);
        self::dispatch($conn, 'major_incident.resolved', $miId);
    }

    /** major_incident.ended for everybody holding a role on it. */
    private static function tellHolders(PDO $conn, ActorContext $ctx, int $miId, string $body): void
    {
        $h = $conn->prepare("SELECT analyst_id FROM major_incident_role_holders WHERE major_incident_id = ?");
        $h->execute([$miId]);
        self::tell($conn, $ctx, $miId, $h->fetchAll(PDO::FETCH_COLUMN), 'major_incident.ended', mb_substr($body, 0, 500));
    }

    // ======================================================================
    //  Read
    // ======================================================================

    /** One major incident, with its ticket, the criteria it met, its roles and its timeline. */
    public static function get(PDO $conn, ActorContext $ctx, int $id): array
    {
        $mi = self::loadForActor($conn, $ctx, $id);
        $t = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, ts.name AS status_name, COALESCE(ts.is_closed, 0) AS is_closed,
                                    tp.name AS priority_name, a.full_name AS assignee_name
                               FROM tickets t
                          LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                          LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
                          LEFT JOIN analysts a ON a.id = t.assigned_analyst_id
                              WHERE t.id = ?");
        $t->execute([(int)$mi['ticket_id']]);
        $ticket = $t->fetch(PDO::FETCH_ASSOC) ?: null;
        $cm = $conn->prepare("SELECT name FROM major_incident_criteria_met WHERE major_incident_id = ? ORDER BY id");
        $cm->execute([$id]);
        $holders = $conn->prepare("SELECT h.role_id, h.analyst_id, a.full_name FROM major_incident_role_holders h
                                     LEFT JOIN analysts a ON a.id = h.analyst_id WHERE h.major_incident_id = ?");
        $holders->execute([$id]);
        $byRole = [];
        foreach ($holders->fetchAll(PDO::FETCH_ASSOC) as $h) $byRole[(int)$h['role_id']] = ['analyst_id' => (int)$h['analyst_id'], 'name' => $h['full_name']];
        $roles = [];
        foreach (self::roles($conn) as $r) {
            if (!$r['is_active'] && !isset($byRole[$r['id']])) continue;
            $roles[] = $r + ['holder' => $byRole[$r['id']] ?? null];
        }
        $ev = $conn->prepare("SELECT e.event, e.detail, e.created_datetime, a.full_name AS analyst_name
                                FROM major_incident_events e LEFT JOIN analysts a ON a.id = e.analyst_id
                               WHERE e.major_incident_id = ? ORDER BY e.created_datetime, e.id");
        $ev->execute([$id]);
        $names = $conn->prepare("SELECT id, full_name FROM analysts WHERE id IN (?, ?)");
        $names->execute([(int)($mi['declared_by'] ?? 0), (int)($mi['resolved_by'] ?? 0)]);
        $nm = [];
        foreach ($names->fetchAll(PDO::FETCH_ASSOC) as $n) $nm[(int)$n['id']] = $n['full_name'];
        $actor = $ctx->actorId;
        return [
            'id'                => (int)$mi['id'],
            'reference'         => self::reference((int)$mi['id']),
            'status'            => $mi['status'],
            'summary'           => $mi['summary'],
            'bridge_url'        => $mi['bridge_url'],
            'declared_datetime' => $mi['declared_datetime'],
            'declared_by_name'  => $nm[(int)($mi['declared_by'] ?? 0)] ?? null,
            'resolved_datetime' => $mi['resolved_datetime'],
            'resolved_by_name'  => $nm[(int)($mi['resolved_by'] ?? 0)] ?? null,
            'stood_down_reason' => $mi['stood_down_reason'],
            'ticket'            => $ticket ? ['id' => (int)$ticket['id'], 'number' => $ticket['ticket_number'], 'subject' => $ticket['subject'],
                                              'status' => $ticket['status_name'], 'is_closed' => (bool)(int)$ticket['is_closed'],
                                              'priority' => $ticket['priority_name'], 'assignee' => $ticket['assignee_name']] : null,
            'criteria'          => $cm->fetchAll(PDO::FETCH_COLUMN),
            'roles'             => $roles,
            'timeline'          => $ev->fetchAll(PDO::FETCH_ASSOC),
            'can_run'           => $mi['status'] === 'active' && ($actor <= 0 || self::canRun($conn, $actor, $id)),
            'can_update'        => $mi['status'] === 'active',
        ];
    }

    /** The active major incident on a ticket (for the ticket's banner), or null. Not found for an unseen ticket. */
    public static function forTicket(PDO $conn, ActorContext $ctx, int $ticketId): ?array
    {
        if ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, $ticketId)) {
            throw new ServiceError('not_found', 'not_found', 'Ticket not found.');
        }
        $st = $conn->prepare("SELECT m.id, m.declared_datetime, m.summary, a.full_name AS manager_name
                                FROM major_incidents m
                           LEFT JOIN major_incident_role_holders h ON h.major_incident_id = m.id
                                     AND h.role_id = (SELECT id FROM major_incident_roles WHERE is_manager = 1 ORDER BY id LIMIT 1)
                           LEFT JOIN analysts a ON a.id = h.analyst_id
                               WHERE m.ticket_id = ? AND m.status = 'active'");
        $st->execute([$ticketId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int)$r['id'], 'reference' => self::reference((int)$r['id']), 'declared_datetime' => $r['declared_datetime'],
                'summary' => $r['summary'], 'manager_name' => $r['manager_name']];
    }

    /**
     * The list: major incidents whose ticket this analyst can see, newest first.
     *
     * @param array $f  status (active | resolved | stood_down | closed | '' all), q (search), since (Y-m-d, declared on or after)
     */
    public static function listFor(PDO $conn, int $analystId, array $f = [], int $limit = 500): array
    {
        [$scope, $args] = ticketScopeFilter($conn, $analystId, 't');
        $where = ' AND t.deleted_datetime IS NULL';
        $st = (string)($f['status'] ?? '');
        if ($st === 'closed') $where .= " AND m.status IN ('resolved', 'stood_down')";
        elseif (in_array($st, self::STATUSES, true)) { $where .= ' AND m.status = ?'; $args[] = $st; }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            // "MI-0007", "mi7" or "7" finds the major incident by its own reference too.
            $refId = preg_match('/^(?:mi-?)?0*(\d{1,9})$/i', $q, $rm) ? (int)$rm[1] : 0;
            $where .= ' AND (t.subject LIKE ? OR t.ticket_number LIKE ? OR m.summary LIKE ?' . ($refId > 0 ? ' OR m.id = ?' : '') . ')';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            array_push($args, $like, $like, $like);
            if ($refId > 0) $args[] = $refId;
        }
        if (!empty($f['since']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['since'])) { $where .= ' AND m.declared_datetime >= ?'; $args[] = $f['since']; }
        if (isset($f['ids'])) {
            $ids = array_values(array_filter(array_map('intval', (array)$f['ids']), fn($i) => $i > 0));
            if (!$ids) return [];
            $where .= ' AND m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($args, ...$ids);
        }
        $sql = "SELECT m.id, m.status, m.summary, m.declared_datetime, m.resolved_datetime, m.ticket_id,
                       t.ticket_number, t.subject, a.full_name AS manager_name
                  FROM major_incidents m
                  JOIN tickets t ON t.id = m.ticket_id
             LEFT JOIN major_incident_role_holders h ON h.major_incident_id = m.id
                       AND h.role_id = (SELECT id FROM major_incident_roles WHERE is_manager = 1 ORDER BY id LIMIT 1)
             LEFT JOIN analysts a ON a.id = h.analyst_id
                 WHERE 1 = 1" . $scope . $where . "
              ORDER BY (m.status = 'active') DESC, m.declared_datetime DESC LIMIT " . max(1, min(2000, $limit));
        $s = $conn->prepare($sql);
        $s->execute($args);
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'reference' => self::reference((int)$r['id']), 'status' => $r['status'], 'summary' => $r['summary'],
            'declared_datetime' => $r['declared_datetime'], 'resolved_datetime' => $r['resolved_datetime'],
            'ticket_id' => (int)$r['ticket_id'], 'ticket_number' => $r['ticket_number'], 'subject' => $r['subject'], 'manager_name' => $r['manager_name'],
        ], $s->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The dashboard's numbers, over what this analyst can see.
     *
     * @return array{active:int, this_month:int, resolved_30d:int, stood_down_30d:int, avg_hours_90d:?float}
     */
    /**
     * The Watchtower card: live major incidents (red), live ones with a required role nobody
     * holds yet (amber), and how many ended in the last 30 days. Over what the analyst can see.
     *
     * @return array{allowed:bool, active:int, roles_missing:int, ended_30d:int}
     */
    public static function watchtowerSummary(PDO $conn, int $analystId): array
    {
        $d = self::dashboard($conn, $analystId);
        [$scope, $args] = ticketScopeFilter($conn, $analystId, 't');
        $s = $conn->prepare("SELECT COUNT(*) FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
                              WHERE m.status = 'active' AND t.deleted_datetime IS NULL" . $scope . "
                                AND EXISTS (SELECT 1 FROM major_incident_roles r
                                             WHERE r.is_active = 1 AND (r.is_required = 1 OR r.is_manager = 1)
                                               AND NOT EXISTS (SELECT 1 FROM major_incident_role_holders h
                                                                WHERE h.major_incident_id = m.id AND h.role_id = r.id))");
        $s->execute($args);
        return ['allowed' => true, 'active' => $d['active'], 'roles_missing' => (int)$s->fetchColumn(),
                'ended_30d' => $d['resolved_30d'] + $d['stood_down_30d']];
    }

    public static function dashboard(PDO $conn, int $analystId): array
    {
        [$scope, $args] = ticketScopeFilter($conn, $analystId, 't');
        $base = "FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id WHERE t.deleted_datetime IS NULL" . $scope;
        $one = function (string $extra, array $more = []) use ($conn, $base, $args) {
            $s = $conn->prepare("SELECT COUNT(*) $base $extra");
            $s->execute(array_merge($args, $more));
            return (int)$s->fetchColumn();
        };
        $avg = $conn->prepare("SELECT AVG(TIMESTAMPDIFF(MINUTE, m.declared_datetime, m.resolved_datetime)) $base
                                 AND m.status = 'resolved' AND m.resolved_datetime >= UTC_TIMESTAMP() - INTERVAL 90 DAY");
        $avg->execute($args);
        $mins = $avg->fetchColumn();
        return [
            'active'         => $one("AND m.status = 'active'"),
            'this_month'     => $one("AND m.declared_datetime >= ?", [gmdate('Y-m-01 00:00:00')]),
            'resolved_30d'   => $one("AND m.status = 'resolved' AND m.resolved_datetime >= UTC_TIMESTAMP() - INTERVAL 30 DAY"),
            'stood_down_30d' => $one("AND m.status = 'stood_down' AND m.resolved_datetime >= UTC_TIMESTAMP() - INTERVAL 30 DAY"),
            'avg_hours_90d'  => $mins === null || $mins === false ? null : round(((float)$mins) / 60, 1),
        ];
    }

    // ======================================================================
    //  Internals
    // ======================================================================

    /** A meeting link: http(s) only, or nothing. Never javascript: or anything else a link could run. */
    private static function cleanUrl($v): ?string
    {
        $u = trim((string)$v);
        if ($u === '') return null;
        if (!preg_match('#^https?://[^\s<>"]+$#i', $u)) throw new ServiceError('validation', 'invalid_field', 'The meeting link must start with https:// or http://.');
        return mb_substr($u, 0, 500);
    }

    private static function analystName(PDO $conn, int $id): string
    {
        $s = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
        $s->execute([$id]);
        return (string)($s->fetchColumn() ?: ('#' . $id));
    }

    private static function roleName(PDO $conn, int $id): string
    {
        $s = $conn->prepare("SELECT name FROM major_incident_roles WHERE id = ?");
        $s->execute([$id]);
        return (string)($s->fetchColumn() ?: ('#' . $id));
    }

    /** Announces it (workflows, the bell): the major incident and its ticket. Never stops the caller. */
    // ======================================================================
    //  Stage 2: the children (wiki Major-Incidents-Design section 3)
    // ======================================================================

    /** What happens to the children on Resolve: ask (the default), always or never. */
    const CHILDREN_MODES = ['ask', 'always', 'never'];

    /**
     * The module's General settings (Major incidents -> Settings -> General), with their defaults.
     *
     * @return array{children_on_resolve:string, children_status_id:?int}
     */
    public static function settings(PDO $conn): array
    {
        $out = ['children_on_resolve' => 'ask', 'children_status_id' => null];
        try {
            $st = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('mi_children_on_resolve', 'mi_children_status_id')");
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
                if ($k === 'mi_children_on_resolve' && in_array($v, self::CHILDREN_MODES, true)) $out['children_on_resolve'] = $v;
                if ($k === 'mi_children_status_id' && ctype_digit((string)$v) && (int)$v > 0) $out['children_status_id'] = (int)$v;
            }
        } catch (PDOException $e) { /* defaults */ }
        return $out;
    }

    /** Saves the General settings - only the keys given, each checked. */
    public static function saveSettings(PDO $conn, ActorContext $ctx, array $in): array
    {
        $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        if (array_key_exists('children_on_resolve', $in)) {
            if (!in_array($in['children_on_resolve'], self::CHILDREN_MODES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose ask, always or never.');
            $put->execute(['mi_children_on_resolve', $in['children_on_resolve']]);
        }
        if (array_key_exists('children_status_id', $in)) {
            $id = (int)$in['children_status_id'];
            if ($id > 0) {
                $c = $conn->prepare("SELECT 1 FROM ticket_statuses WHERE id = ?");
                $c->execute([$id]);
                if (!$c->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That ticket status does not exist.');
            }
            $put->execute(['mi_children_status_id', $id > 0 ? (string)$id : '']);
        }
        return self::settings($conn);
    }

    /**
     * The status the children move to on Resolve: the one chosen in Settings, else the first
     * closed status - the same order Tickets -> Settings shows them in.
     */
    public static function childrenStatus(PDO $conn): ?array
    {
        $id = self::settings($conn)['children_status_id'];
        $st = $id
            ? $conn->prepare("SELECT id, name, is_closed FROM ticket_statuses WHERE id = ?")
            : $conn->prepare("SELECT id, name, is_closed FROM ticket_statuses WHERE is_closed = 1 ORDER BY display_order, id LIMIT 1");
        $st->execute($id ? [$id] : []);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int)$r['id'], 'name' => $r['name'], 'is_closed' => (bool)(int)$r['is_closed']] : null;
    }

    /**
     * The child tickets: the tickets linked as children of the major incident's ticket
     * (ticket_links, relation parent - the Linking Tickets parent / child), only the ones this
     * analyst may open, with who raised each and whether it is still open.
     */
    public static function children(PDO $conn, ActorContext $ctx, int $miId): array
    {
        require_once __DIR__ . '/../ticket_links.php';
        $mi = self::loadForActor($conn, $ctx, $miId);
        $kids = ticketLinksFor($conn, (int)$mi['ticket_id'])['children'];
        if (!$kids) return [];
        $ids = array_map(fn($k) => (int)$k['ticket_id'], $kids);
        $st = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, ts.name AS status, COALESCE(ts.is_closed, 0) AS is_closed,
                                     u.display_name AS requester, u.email AS requester_email, t.created_datetime
                                FROM tickets t
                           LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                           LEFT JOIN users u ON u.id = t.user_id
                               WHERE t.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND t.deleted_datetime IS NULL
                            ORDER BY t.created_datetime");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, (int)$r['id'])) continue;
            $out[] = ['id' => (int)$r['id'], 'number' => $r['ticket_number'], 'subject' => $r['subject'], 'status' => $r['status'],
                      'is_closed' => (bool)(int)$r['is_closed'], 'requester' => $r['requester'], 'requester_email' => $r['requester_email'],
                      'created_datetime' => $r['created_datetime']];
        }
        return $out;
    }

    /**
     * Links tickets as children - through ticketLinkCreate() 'parent_of', so the Linking Tickets
     * rules hold (one parent per ticket, no loops, the same company) and both tickets' activity
     * logs record it. Returns ['added' => [numbers], 'refused' => [[number, reason]]].
     *
     * @param int[] $ticketIds
     */
    public static function addChildren(PDO $conn, ActorContext $ctx, int $miId, array $ticketIds): array
    {
        require_once __DIR__ . '/../ticket_links.php';
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        $added = []; $refused = [];
        foreach (array_unique(array_map('intval', $ticketIds)) as $tid) {
            if ($tid <= 0) continue;
            $num = ticketLinkNum($conn, $tid);
            if ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, $tid)) { $refused[] = [$num ?: '#' . $tid, 'Ticket not found.']; continue; }
            $r = ticketLinkCreate($conn, $ctx->actorId, (int)$mi['ticket_id'], $tid, 'parent_of');
            if (!empty($r['success'])) $added[] = $num; else $refused[] = [$num, (string)($r['error'] ?? 'Could not link it.')];
        }
        if ($added) self::event($conn, $miId, $ctx, 'children_added', implode(', ', $added));
        return ['added' => $added, 'refused' => $refused];
    }

    /** Unlinks one child ticket (its link only - the ticket itself is untouched). */
    public static function removeChild(PDO $conn, ActorContext $ctx, int $miId, int $ticketId): void
    {
        require_once __DIR__ . '/../ticket_links.php';
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        foreach (ticketLinksFor($conn, (int)$mi['ticket_id'])['children'] as $k) {
            if ((int)$k['ticket_id'] !== $ticketId) continue;
            $r = ticketLinkRemove($conn, $ctx->actorId, (int)$k['link_id']);
            if (empty($r['success'])) throw new ServiceError('validation', 'invalid_field', (string)($r['error'] ?? 'Could not unlink it.'));
            self::event($conn, $miId, $ctx, 'child_removed', (string)$k['ticket_number']);
            return;
        }
        throw new ServiceError('not_found', 'not_found', 'That ticket is not a child of this major incident.');
    }

    /**
     * Tickets that look like they are about the same outage - suggested, never linked by
     * themselves (an analyst confirms each): open, in the major incident's company, raised from
     * an hour before it was declared, not already linked, and either sharing a CMDB object with
     * its ticket or sharing at least two words of four letters or more with its subject and summary.
     * Only tickets this analyst may open. Strongest first, at most $limit.
     */
    public static function suggestions(PDO $conn, ActorContext $ctx, int $miId, int $limit = 10): array
    {
        require_once __DIR__ . '/../ticket_links.php';
        $mi = self::loadForActor($conn, $ctx, $miId);
        if ($mi['status'] !== 'active') return [];
        $miTicket = (int)$mi['ticket_id'];
        $t = $conn->prepare("SELECT subject, tenant_id FROM tickets WHERE id = ?");
        $t->execute([$miTicket]);
        $mt = $t->fetch(PDO::FETCH_ASSOC) ?: ['subject' => '', 'tenant_id' => null];
        $linked = array_map(fn($k) => (int)$k['ticket_id'], ticketLinksFor($conn, $miTicket)['children']);
        $linked[] = $miTicket;
        $words = self::significantWords((string)$mt['subject'] . ' ' . (string)$mi['summary']);
        $where = "t.deleted_datetime IS NULL AND COALESCE(ts.is_closed, 0) = 0 AND t.created_datetime >= DATE_SUB(?, INTERVAL 1 HOUR)
                  AND t.id NOT IN (" . implode(',', array_fill(0, count($linked), '?')) . ")
                  AND NOT EXISTS (SELECT 1 FROM ticket_links pl WHERE pl.relation_type = 'parent' AND pl.target_ticket_id = t.id)";
        $args = array_merge([$mi['declared_datetime']], $linked);
        // The same company - and a NULL company IS the Default one (the link picker's own rule).
        $def = (int)getDefaultTenantId($conn);
        $tid = $mt['tenant_id'] === null ? $def : (int)$mt['tenant_id'];
        $where .= $tid === $def ? ' AND (t.tenant_id IS NULL OR t.tenant_id = ?)' : ' AND t.tenant_id = ?';
        $args[] = $tid;
        $st = $conn->prepare("SELECT t.id, t.ticket_number, t.subject, t.created_datetime,
                                     (SELECT COUNT(*) FROM ticket_cmdb_objects a JOIN ticket_cmdb_objects b ON b.cmdb_object_id = a.cmdb_object_id
                                       WHERE a.ticket_id = t.id AND b.ticket_id = ?) AS shared_cis
                                FROM tickets t LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                               WHERE $where ORDER BY t.created_datetime DESC LIMIT 300");
        try {
            $st->execute(array_merge([$miTicket], $args));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];   // the CMDB link table not there yet
        }
        $out = [];
        foreach ($rows as $r) {
            $common = array_values(array_intersect($words, self::significantWords((string)$r['subject'])));
            $cis = (int)$r['shared_cis'];
            if ($cis === 0 && count($common) < 2) continue;
            if ($ctx->actorId > 0 && !analystCanAccessTicket($conn, $ctx->actorId, (int)$r['id'])) continue;
            $out[] = ['id' => (int)$r['id'], 'number' => $r['ticket_number'], 'subject' => $r['subject'], 'created_datetime' => $r['created_datetime'],
                      'why' => $cis > 0 ? 'ci' : 'words', 'words' => array_slice($common, 0, 4), 'score' => $cis * 10 + count($common)];
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp((string)$b['created_datetime'], (string)$a['created_datetime']));
        return array_slice($out, 0, max(1, $limit));
    }

    /** The words of four letters or more, lower case, once each - what suggestions compare. */
    private static function significantWords(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{4,}/u', mb_strtolower($text), $m);
        $stop = ['this', 'that', 'with', 'from', 'have', 'there', 'their', 'what', 'when', 'will', 'your', 'about', 'cannot', 'please', 'since', 'still', 'been', 'into', 'some', 'they', 'them', 'were', 'does', 'only'];
        return array_values(array_diff(array_unique($m[0]), $stop));
    }

    /**
     * One update to everyone affected: an email to each child ticket's requester, ON their own
     * ticket - from that ticket's mailbox, with its [SDREF:...] so a reply threads back to it,
     * and filed on the ticket like any reply. Sent through mailboxSendSimple() (the provider's
     * own route, logged in the email send log - a failure is recorded there, never silent).
     * Returns ['sent' => n, 'skipped' => [[number, why]], 'failed' => [[number, error]]].
     */
    public static function messageChildren(PDO $conn, ActorContext $ctx, int $miId, string $text): array
    {
        require_once __DIR__ . '/../template_email.php';
        require_once __DIR__ . '/../mailbox_send.php';
        $mi = self::loadForActor($conn, $ctx, $miId);
        self::assertCanRun($conn, $ctx, $mi);
        $text = trim($text);
        if ($text === '') throw new ServiceError('validation', 'missing_field', 'Write the update first.');
        $sent = 0; $skipped = []; $failed = [];
        foreach (self::children($conn, $ctx, $miId) as $c) {
            if ($c['is_closed']) { $skipped[] = [$c['number'], 'closed']; continue; }
            if (!filter_var((string)$c['requester_email'], FILTER_VALIDATE_EMAIL)) { $skipped[] = [$c['number'], 'no_email']; continue; }
            $mailbox = templateGetMailboxForTicket($conn, $c['id']);
            if (!$mailbox) { $skipped[] = [$c['number'], 'no_mailbox']; continue; }
            $subject = '[SDREF:' . $c['number'] . '] ' . mb_substr((string)$c['subject'], 0, 200);
            $body = buildTemplateEmailBody($text, (string)$c['number'], false);
            $err = mailboxSendSimple($conn, $mailbox, (string)$c['requester_email'], $subject, $body, 'major_incident_update', $c['id']);
            if ($err === null) {
                templateSaveSentEmail($conn, $c['id'], $mailbox, (string)$c['requester_email'], $subject, $body);
                $sent++;
            } else {
                $failed[] = [$c['number'], $err];
            }
        }
        self::event($conn, $miId, $ctx, 'update_sent', mb_substr($text, 0, 800) . ' (' . $sent . ')');
        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Moves every open child to the children's status (Settings -> General, else the first closed
     * one) with an internal note naming the major incident and what fixed it. A child that cannot
     * move (a checklist rule, say) is left as it is and named on the timeline - never silent.
     */
    private static function resolveChildren(PDO $conn, ActorContext $ctx, int $miId, string $note): void
    {
        $status = self::childrenStatus($conn);
        if (!$status) return;
        $ref = self::reference($miId);
        $done = []; $left = [];
        foreach (self::children($conn, $ctx, $miId) as $c) {
            if ($c['is_closed']) continue;
            try {
                TicketsService::updateTicket($conn, $ctx, $c['id'], ['status_id' => $status['id']], true);
                self::ticketNote($conn, $ctx, $c['id'], t('major-incidents.note.child_resolved', ['ref' => $ref]) . ($note !== '' ? "\n\n" . $note : ''));
                $done[] = $c['number'];
            } catch (Throwable $e) {
                $left[] = $c['number'] . ' (' . $e->getMessage() . ')';
            }
        }
        if ($done) self::event($conn, $miId, $ctx, 'children_resolved', $status['name'] . ': ' . implode(', ', $done));
        if ($left) self::event($conn, $miId, $ctx, 'children_not_resolved', mb_substr(implode('; ', $left), 0, 900));
    }

    private static function dispatch(PDO $conn, string $event, int $miId): void
    {
        try {
            require_once __DIR__ . '/../../workflow/includes/engine.php';
            $m = $conn->prepare("SELECT m.id, m.ticket_id, m.tenant_id, m.status, m.summary, m.bridge_url, m.stood_down_reason,
                                        h.analyst_id AS manager_id, a.full_name AS manager_name, a.email AS manager_email
                                   FROM major_incidents m
                              LEFT JOIN major_incident_role_holders h ON h.major_incident_id = m.id
                                        AND h.role_id = (SELECT id FROM major_incident_roles WHERE is_manager = 1 ORDER BY id LIMIT 1)
                              LEFT JOIN analysts a ON a.id = h.analyst_id
                                  WHERE m.id = ?");
            $m->execute([$miId]);
            $r = $m->fetch(PDO::FETCH_ASSOC);
            if (!$r) return;
            // The ticket's own payload rides along, so every ticket action (add a note, set a
            // priority, notify the assignee) works on a major incident trigger as it does on a ticket one.
            WorkflowEngine::dispatch($event, [
                'major_incident' => [
                    'id' => $miId, 'reference' => self::reference($miId), 'status' => $r['status'], 'summary' => $r['summary'],
                    'bridge_url' => $r['bridge_url'], 'stood_down_reason' => $r['stood_down_reason'],
                    'manager' => ['id' => $r['manager_id'] !== null ? (int)$r['manager_id'] : null, 'name' => $r['manager_name'], 'email' => $r['manager_email']],
                    'url' => 'major-incidents/view.php?id=' . $miId,
                ],
                'ticket' => TicketsService::workflowPayload($conn, (int)$r['ticket_id']),
                'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : getDefaultTenantId($conn),
            ]);
        } catch (Throwable $e) {
            error_log('major incidents: dispatch ' . $event . ': ' . $e->getMessage());
        }
    }
}
