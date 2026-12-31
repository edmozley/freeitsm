<?php
/**
 * Service interruptions on a ticket (GH #653, from @Dr4inder's design).
 *
 * WHAT: when the impact on a service started, when service was restored and when the
 * technical work was done - one interval per interruption, a genuine recurrence being
 * another interval. Kept apart from the ticket's age (opened -> closed) and its effort
 * (time entries), which answer different questions.
 *
 * Each MILESTONE keeps its own value (UTC), the zone it was entered in, its note, and who
 * recorded it and when - the start and the restoration are often entered by different
 * people hours apart, so one "last updated" stamp would lose that. Every entry, the first
 * one included, writes a history row; correcting a recorded value needs a reason.
 *
 * Rules: unknown stays NULL (nothing is guessed from the ticket's dates); a start before
 * the ticket was opened is fine; restored and technical work done are never before the
 * start; nothing in the future. Recording a time never changes the ticket's status, never
 * closes it, never notifies anyone and never posts to Service Status.
 *
 * Switched on per ticket type (ticket_types.records_service_interruption, off by default).
 * A ticket that already holds intervals still shows them if its type is switched off later -
 * recorded facts are never hidden.
 *
 * TRAP: the total is the SUM of the intervals with overlapping minutes counted once - never
 * first start to last restore, which would count the normal service in between as an outage
 * (@Dr4inder: 08:42-09:18 and 10:00-10:09 is 45 minutes across 2 interruptions). An interval
 * still open or with an unknown time makes the total INCOMPLETE, and that is always said.
 *
 * @wiki Service-Restoration-Times-Developer-Guide
 */
require_once __DIR__ . '/../service_context.php';   // ServiceError (TRAP: a file that throws it loads it)
require_once __DIR__ . '/tickets.php';

final class TicketServiceInterruption
{
    public const MILESTONES = ['impact_started', 'restored', 'technical_done'];

    /** Has Database Verification created the tables? */
    public static function ready(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try { $ready[$k] = (bool)$conn->query("SHOW TABLES LIKE 'ticket_service_interval_history'")->fetchColumn()
                              && (bool)$conn->query("SHOW TABLES LIKE 'ticket_service_intervals'")->fetchColumn(); }
            catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /** Has Database Verification added the per-type switch? */
    public static function typeFlagReady(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try { $ready[$k] = (bool)$conn->query("SHOW COLUMNS FROM ticket_types LIKE 'records_service_interruption'")->fetchColumn(); }
            catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /** Does this ticket's type record service interruptions? */
    public static function typeRecords(PDO $conn, ?int $typeId): bool
    {
        if (!$typeId || !self::typeFlagReady($conn)) return false;
        $s = $conn->prepare("SELECT records_service_interruption FROM ticket_types WHERE id = ?");
        $s->execute([$typeId]);
        return (int)$s->fetchColumn() === 1;
    }

    /** The intervals of a ticket, oldest first, with who recorded each milestone. No access check. */
    public static function intervals(PDO $conn, int $ticketId): array
    {
        if (!self::ready($conn)) return [];
        $s = $conn->prepare(
            "SELECT i.*, a1.full_name AS impact_started_by_name, a2.full_name AS restored_by_name, a3.full_name AS technical_done_by_name
             FROM ticket_service_intervals i
             LEFT JOIN analysts a1 ON a1.id = i.impact_started_by
             LEFT JOIN analysts a2 ON a2.id = i.restored_by
             LEFT JOIN analysts a3 ON a3.id = i.technical_done_by
             WHERE i.ticket_id = ? ORDER BY i.seq, i.id"
        );
        $s->execute([$ticketId]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = ['id' => (int)$r['id'], 'seq' => (int)$r['seq'], 'milestones' => []];
            foreach (self::MILESTONES as $m) {
                $row['milestones'][$m] = [
                    'utc'      => $r[$m . '_utc'],
                    'tz'       => $r[$m . '_tz'],
                    'note'     => $r[$m . '_note'],
                    'by_name'  => $r[$m . '_by_name'],
                    'recorded' => $r[$m . '_recorded'],
                ];
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The durations: the total impact (overlaps once), the number of interruptions, whether
     * the total is incomplete, and per interval its impact and its time to technical completion.
     */
    public static function summarise(array $intervals): array
    {
        $ranges = [];
        $incomplete = false;
        $per = [];
        foreach ($intervals as $iv) {
            $s = $iv['milestones']['impact_started']['utc'] ?? null;
            $r = $iv['milestones']['restored']['utc'] ?? null;
            $t = $iv['milestones']['technical_done']['utc'] ?? null;
            $st = $s ? strtotime($s . ' UTC') : null;
            $rt = $r ? strtotime($r . ' UTC') : null;
            $tt = $t ? strtotime($t . ' UTC') : null;
            if ($st !== null && $rt !== null) $ranges[] = [$st, $rt]; else $incomplete = true;
            $per[] = [
                'id'                => (int)$iv['id'],
                'seq'               => (int)$iv['seq'],
                'impact_minutes'    => ($st !== null && $rt !== null) ? intdiv($rt - $st, 60) : null,
                'technical_minutes' => ($st !== null && $tt !== null) ? intdiv($tt - $st, 60) : null,
                'open'              => $rt === null,
            ];
        }
        // Overlapping minutes are counted once: merge the sorted ranges, then add them up.
        usort($ranges, fn($a, $b) => $a[0] <=> $b[0]);
        $seconds = 0; $cur = null;
        foreach ($ranges as $rg) {
            if ($cur === null) { $cur = $rg; continue; }
            if ($rg[0] <= $cur[1]) { $cur[1] = max($cur[1], $rg[1]); continue; }
            $seconds += $cur[1] - $cur[0];
            $cur = $rg;
        }
        if ($cur !== null) $seconds += $cur[1] - $cur[0];
        return [
            'impact_minutes' => $ranges ? intdiv($seconds, 60) : null,
            'count'          => count($intervals),
            'incomplete'     => $incomplete,
            'intervals'      => $per,
        ];
    }

    /** Everything the Time and SLA section shows, after the access check. */
    public static function forTicket(PDO $conn, ActorContext $ctx, int $ticketId): array
    {
        $ticket = TicketsService::loadTicket($conn, $ctx, $ticketId);   // 404 when out of reach
        return self::build($conn, $ticket);
    }

    private static function build(PDO $conn, array $ticket): array
    {
        $ticketId = (int)$ticket['id'];
        $intervals = self::intervals($conn, $ticketId);
        $history = [];
        if (self::ready($conn) && $intervals) {
            $h = $conn->prepare(
                "SELECT h.interval_id, h.milestone, h.old_utc, h.new_utc, h.old_note, h.new_note, h.tz, h.reason, h.changed_datetime, a.full_name AS by_name
                 FROM ticket_service_interval_history h LEFT JOIN analysts a ON a.id = h.changed_by
                 WHERE h.ticket_id = ? ORDER BY h.changed_datetime, h.id"
            );
            $h->execute([$ticketId]);
            foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $r) { $r['interval_id'] = (int)$r['interval_id']; $history[] = $r; }
        }
        return [
            'ready'     => self::ready($conn),
            'enabled'   => self::typeRecords($conn, isset($ticket['ticket_type_id']) ? (int)$ticket['ticket_type_id'] : null),
            'ticket'    => ['created' => $ticket['created_datetime'] ?? null, 'closed' => $ticket['closed_datetime'] ?? null],
            'intervals' => $intervals,
            'history'   => $history,
            'summary'   => self::summarise($intervals),
        ];
    }

    /**
     * Record or correct one milestone. $intervalId null = a new interruption.
     *
     * @param ?string $value  ISO 8601 (UTC), or null/'' to clear (a correction - reason needed)
     */
    public static function record(PDO $conn, ActorContext $ctx, int $ticketId, ?int $intervalId, string $milestone,
                                  ?string $value, ?string $tz, ?string $note, ?string $reason): array
    {
        if (!self::ready($conn)) {
            throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first: the service interruption tables are missing.');
        }
        if (!in_array($milestone, self::MILESTONES, true)) {
            throw new ServiceError('validation', 'invalid_milestone', 'Unknown milestone.');
        }
        $ticket = TicketsService::loadTicket($conn, $ctx, $ticketId);   // 404
        $intervals = self::intervals($conn, $ticketId);
        if (!$intervals && !self::typeRecords($conn, isset($ticket['ticket_type_id']) ? (int)$ticket['ticket_type_id'] : null)) {
            throw new ServiceError('validation', 'not_enabled', 'This ticket type does not record service interruptions.');
        }

        $newUtc = null;
        if ($value !== null && trim($value) !== '') {
            try { $newUtc = (new DateTimeImmutable(trim($value), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:00'); }
            catch (Exception $e) { throw new ServiceError('validation', 'invalid_time', 'That is not a valid date and time.'); }
            if (strtotime($newUtc . ' UTC') > time() + 300) {
                throw new ServiceError('validation', 'in_future', 'A time cannot be in the future.');
            }
        }
        $note = trim((string)$note);
        $note = $note === '' ? null : mb_substr($note, 0, 500);
        $reason = trim((string)$reason);
        $tz = $tz !== null && $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';

        $current = null;
        if ($intervalId) {
            foreach ($intervals as $iv) if ($iv['id'] === $intervalId) $current = $iv;
            if (!$current) throw new ServiceError('not_found', 'not_found', 'That interruption is not on this ticket.');
        } elseif ($newUtc === null) {
            throw new ServiceError('validation', 'missing_time', 'Enter the time, or leave it unset until it is known.');
        }

        $old = $current['milestones'][$milestone] ?? ['utc' => null, 'note' => null];
        $oldUtc = $old['utc'] ? substr($old['utc'], 0, 16) . ':00' : null;
        if ($oldUtc === $newUtc && ($old['note'] ?? null) === $note) {
            return self::build($conn, $ticket);   // nothing changed
        }
        // TRAP: a recorded value is a fact others may already have reported - changing or
        // clearing it needs a reason, kept in the history. A note alone can change freely.
        if ($oldUtc !== null && $oldUtc !== $newUtc && $reason === '') {
            throw new ServiceError('validation', 'reason_required', 'Say why the recorded time is being corrected.');
        }

        // The rules on the interval as it will be after this save.
        $after = [];
        foreach (self::MILESTONES as $m) {
            $after[$m] = $m === $milestone ? $newUtc : ($current['milestones'][$m]['utc'] ?? null);
        }
        $start = $after['impact_started'] ? strtotime($after['impact_started'] . ' UTC') : null;
        if ($start !== null && $after['restored'] && strtotime($after['restored'] . ' UTC') < $start) {
            throw new ServiceError('validation', 'restored_before_start', 'Service cannot be restored before the impact started.');
        }
        if ($start !== null && $after['technical_done'] && strtotime($after['technical_done'] . ' UTC') < $start) {
            throw new ServiceError('validation', 'technical_before_start', 'Technical work cannot be done before the impact started.');
        }

        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            if (!$intervalId) {
                $seq = (int)$conn->query("SELECT COALESCE(MAX(seq), 0) + 1 FROM ticket_service_intervals WHERE ticket_id = " . (int)$ticketId)->fetchColumn();
                $conn->prepare("INSERT INTO ticket_service_intervals (ticket_id, seq, created_by, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
                     ->execute([$ticketId, $seq, $ctx->actorId ?: null]);
                $intervalId = (int)$conn->lastInsertId();
            } else {
                $seq = (int)$current['seq'];
            }
            // Column names come from the MILESTONES whitelist above, never from input.
            $conn->prepare(
                "UPDATE ticket_service_intervals SET {$milestone}_utc = ?, {$milestone}_tz = ?, {$milestone}_note = ?,
                        {$milestone}_by = ?, {$milestone}_recorded = UTC_TIMESTAMP() WHERE id = ?"
            )->execute([$newUtc, $newUtc ? $tz : null, $note, $ctx->actorId ?: null, $intervalId]);
            $conn->prepare(
                "INSERT INTO ticket_service_interval_history (interval_id, ticket_id, milestone, old_utc, new_utc, old_note, new_note, tz, reason, changed_by, changed_datetime)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
            )->execute([$intervalId, $ticketId, $milestone, $oldUtc, $newUtc, $old['note'] ?? null, $note, $tz,
                        $reason !== '' ? mb_substr($reason, 0, 500) : null, $ctx->actorId ?: null]);
            TicketsService::auditWriteBy($conn, $ticketId, $ctx, 'Service interruption', $oldUtc, $newUtc,
                ['milestone' => $milestone, 'interval' => $seq, 'reason' => $reason !== '' ? $reason : null]);
            if ($own) $conn->commit();
        } catch (Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        return self::build($conn, $ticket);
    }

    /**
     * The first confirmed restoration of a ticket (UTC), for the opt-in SLA policy
     * "Stop the resolution clock at Service restored". Null when none is recorded.
     */
    public static function firstRestoredUtc(PDO $conn, int $ticketId): ?string
    {
        if (!self::ready($conn)) return null;
        $s = $conn->prepare("SELECT MIN(restored_utc) FROM ticket_service_intervals WHERE ticket_id = ? AND restored_utc IS NOT NULL");
        $s->execute([$ticketId]);
        $v = $s->fetchColumn();
        return $v ? (string)$v : null;
    }
}
