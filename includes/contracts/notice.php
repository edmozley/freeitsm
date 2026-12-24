<?php
/**
 * Contracts: the term, the notice period and the last day to give notice (GH #570, Part A).
 * Design and decisions: wiki Contracts-Renewals-And-Costs-Design.
 *
 * IN PLAIN TERMS
 * --------------
 * - A contract's **term** is *Fixed term* (it ends), *Renews automatically* every N months
 *   unless notice is given, or *Open-ended* (it runs until someone gives notice).
 * - Its **notice period** is a number of days, weeks or months, optionally *ending at the
 *   end of* a month, a quarter or a year ("three months to the end of a quarter").
 * - From those, FreeITSM works out the **last day to give notice** and stores it in
 *   `contracts.notice_date` - the column Watchtower, the REST API, MCP, people pages,
 *   previews and task defaults have always read, so they all follow without a change.
 * - **Override**: a date typed by hand is kept exactly as typed. Every contract that had a
 *   notice date before this change is an override (the column defaults to 1), so nothing
 *   moves on upgrade.
 *
 * 🔑 The arithmetic lives ONLY in contractNoticeCalc(). The edit form's live preview asks
 * api/contracts/notice_preview.php, which calls it - there is no JavaScript copy to drift.
 *
 * TRAP: months are counted back from the END of a month: 31 Dec - 6 months is 30 Jun, not
 * 1 Jul (which is what DateTime::modify('-6 months') gives, by overflowing 31 Jun).
 * contractNoticeShiftMonths() keeps a month-end a month-end, and clamps other days.
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError

const CONTRACT_TERMS        = ['fixed', 'auto', 'open'];
const CONTRACT_NOTICE_UNITS = ['days', 'weeks', 'months'];
const CONTRACT_NOTICE_END   = ['month', 'quarter', 'year'];

/** True once Database Verification has added the columns. */
function contractNoticeReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $conn->query("SELECT term_type, renewal_months, notice_amount, notice_unit, notice_end_of, notice_date_override FROM contracts LIMIT 0");
            $ready = true;
        } catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/**
 * A date moved by whole months, keeping a month-end a month-end (31 Dec - 6 = 30 Jun) and
 * clamping any other day to the target month's length (31 Mar + 1 = 30 Apr).
 *
 * @param int $months  negative to go back
 */
function contractNoticeShiftMonths(DateTimeImmutable $d, int $months): DateTimeImmutable
{
    $wasEnd = (int)$d->format('j') === (int)$d->format('t');
    $first = $d->modify('first day of this month')->modify(($months >= 0 ? '+' : '') . $months . ' months');
    $len = (int)$first->format('t');
    $day = $wasEnd ? $len : min((int)$d->format('j'), $len);
    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day);
}

/** The last day of the month, quarter or year that $d falls in. */
function contractNoticePeriodEnd(DateTimeImmutable $d, string $endOf): DateTimeImmutable
{
    $y = (int)$d->format('Y'); $m = (int)$d->format('n');
    if ($endOf === 'year')    $m = 12;
    if ($endOf === 'quarter') $m = (int)(ceil($m / 3) * 3);
    $e = $d->setDate($y, $m, 1);
    return $e->setDate($y, $m, (int)$e->format('t'));
}

/** A date moved by a notice period: N days, weeks or months (forward when $sign is 1). */
function contractNoticeShift(DateTimeImmutable $d, int $amount, string $unit, int $sign): DateTimeImmutable
{
    if ($unit === 'months') return contractNoticeShiftMonths($d, $sign * $amount);
    $days = $unit === 'weeks' ? 7 * $amount : $amount;
    return $d->modify(($sign > 0 ? '+' : '-') . $days . ' days');
}

/**
 * Works out a contract's next possible termination date and the last day to give notice.
 *
 * - Fixed term / renews automatically: the termination date is the end date - moved on to
 *   the end of its month / quarter / year when the notice must end at one - and the last
 *   day is that minus the notice period. For a contract that renews automatically whose
 *   last day has already gone, the next chance is a whole term later (and `next_term` says so).
 * - Open-ended: the earliest end of a month / quarter / year that notice given today can
 *   still reach. Without an "ends at the end of", notice can be given any day: the
 *   termination is today plus the notice and there is no last day.
 *
 * Returns null when there is not enough to work it out (no notice period; a fixed or
 * renewing term with no end date).
 *
 * @param array $c  term_type, renewal_months, notice_amount, notice_unit, notice_end_of,
 *                  contract_end, and notice_period_days (used as days when there is no amount)
 * @param string|null $today  Y-m-d; the installation's today by default
 * @return array{termination:string, deadline:?string, amount:int, unit:string, end_of:?string,
 *               term:string, next_term:bool}|null
 */
function contractNoticeCalc(array $c, ?string $today = null): ?array
{
    $amount = isset($c['notice_amount']) && $c['notice_amount'] !== '' && $c['notice_amount'] !== null ? (int)$c['notice_amount'] : null;
    $unit = in_array($c['notice_unit'] ?? '', CONTRACT_NOTICE_UNITS, true) ? $c['notice_unit'] : 'days';
    if ($amount === null && isset($c['notice_period_days']) && $c['notice_period_days'] !== '' && $c['notice_period_days'] !== null) {
        $amount = (int)$c['notice_period_days']; $unit = 'days';
    }
    if ($amount === null || $amount < 0) return null;
    $endOf = in_array($c['notice_end_of'] ?? '', CONTRACT_NOTICE_END, true) ? $c['notice_end_of'] : null;
    $term = in_array($c['term_type'] ?? '', CONTRACT_TERMS, true) ? $c['term_type'] : 'fixed';
    $now = new DateTimeImmutable($today ?? date('Y-m-d'));
    $out = fn(DateTimeImmutable $t, ?DateTimeImmutable $d, bool $next = false) => [
        'termination' => $t->format('Y-m-d'), 'deadline' => $d ? $d->format('Y-m-d') : null,
        'amount' => $amount, 'unit' => $unit, 'end_of' => $endOf, 'term' => $term, 'next_term' => $next,
    ];

    if ($term === 'open') {
        if ($endOf === null) return $out(contractNoticeShift($now, $amount, $unit, 1), null);
        $t = contractNoticePeriodEnd($now, $endOf);
        for ($i = 0; $i < 400; $i++) {
            $d = contractNoticeShift($t, $amount, $unit, -1);
            if ($d >= $now) return $out($t, $d);
            $t = contractNoticePeriodEnd($t->modify('+1 day'), $endOf);
        }
        return null;
    }

    if (empty($c['contract_end'])) return null;
    $t = new DateTimeImmutable(substr((string)$c['contract_end'], 0, 10));
    if ($endOf !== null) $t = contractNoticePeriodEnd($t, $endOf);
    $d = contractNoticeShift($t, $amount, $unit, -1);
    $renew = (int)($c['renewal_months'] ?? 0);
    if ($term === 'auto' && $renew > 0 && $d < $now) {
        // Too late for this term: the next chance is at the end of a later one.
        for ($i = 0; $i < 400 && $d < $now; $i++) {
            $t = contractNoticeShiftMonths($t, $renew);
            if ($endOf !== null) $t = contractNoticePeriodEnd($t, $endOf);
            $d = contractNoticeShift($t, $amount, $unit, -1);
        }
        return $out($t, $d, true);
    }
    return $out($t, $d);
}

/**
 * The term and notice fields from a request - only the keys sent - validated. Throws
 * ServiceError on a value not in its list, so nothing is half-saved.
 *
 * @return array column => value
 */
function contractNoticeValidate(array $in): array
{
    $f = [];
    $enum = function (string $key, array $allowed) use ($in, &$f) {
        if (!array_key_exists($key, $in)) return;
        $v = (string)($in[$key] ?? '');
        if ($v === '') { $f[$key] = null; return; }
        if (!in_array($v, $allowed, true)) {
            throw new ServiceError('validation', 'invalid_field', "'$key' must be one of: " . implode(', ', $allowed) . '.');
        }
        $f[$key] = $v;
    };
    $enum('term_type', CONTRACT_TERMS);
    $enum('notice_unit', CONTRACT_NOTICE_UNITS);
    $enum('notice_end_of', CONTRACT_NOTICE_END);
    foreach (['renewal_months' => 600, 'notice_amount' => 3650] as $key => $max) {
        if (!array_key_exists($key, $in)) continue;
        $v = $in[$key];
        if ($v === null || $v === '') { $f[$key] = null; continue; }
        if (!is_numeric($v) || (int)$v < 0 || (int)$v > $max) {
            throw new ServiceError('validation', 'invalid_field', "'$key' must be a whole number from 0 to $max.");
        }
        $f[$key] = (int)$v;
    }
    if (array_key_exists('notice_date_override', $in)) $f['notice_date_override'] = !empty($in['notice_date_override']) ? 1 : 0;
    // A notice date sent on its own (an older caller, the REST API) is a date set by hand.
    elseif (array_key_exists('notice_date', $in)) $f['notice_date_override'] = 1;
    return $f;
}

/** Validates before anything is written (ContractsService::saveContract). */
function contractNoticeCheck(array $in): void
{
    contractNoticeValidate($in);
}

/**
 * After the contract row is saved: writes the term and notice fields that were sent, then,
 * unless the notice date is set by hand, stores the worked-out last day in notice_date (and
 * notice_period_days as days, for older readers; NULL for a period in months).
 *
 * @param array $in  term_type, renewal_months, notice_amount, notice_unit, notice_end_of,
 *                   notice_date_override (0/1), notice_date
 */
function contractNoticeWrite(PDO $conn, int $contractId, array $in): void
{
    if (!contractNoticeReady($conn)) return;
    $f = contractNoticeValidate($in);
    if ($f) {
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
        $conn->prepare("UPDATE contracts SET $sets WHERE id = ?")->execute([...array_values($f), $contractId]);
    }
    contractNoticeRefresh($conn, $contractId);
}

/**
 * Re-works out one contract's stored notice date from its saved terms. Does nothing to a
 * date set by hand. Returns the stored date (or null).
 */
function contractNoticeRefresh(PDO $conn, int $contractId, ?string $today = null): ?string
{
    if (!contractNoticeReady($conn)) return null;
    $st = $conn->prepare("SELECT id, contract_end, notice_period_days, notice_date, term_type, renewal_months,
                                 notice_amount, notice_unit, notice_end_of, notice_date_override
                            FROM contracts WHERE id = ?");
    $st->execute([$contractId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return null;
    if ((int)$c['notice_date_override'] === 1) return $c['notice_date'];
    $calc = contractNoticeCalc($c, $today);
    $deadline = $calc['deadline'] ?? null;
    $days = null;
    if ($c['notice_amount'] !== null) {
        $days = $c['notice_unit'] === 'weeks' ? 7 * (int)$c['notice_amount'] : ($c['notice_unit'] === 'months' ? null : (int)$c['notice_amount']);
    } elseif ($c['notice_period_days'] !== null) {
        $days = (int)$c['notice_period_days'];
    }
    if ($deadline !== $c['notice_date'] || $days !== ($c['notice_period_days'] === null ? null : (int)$c['notice_period_days'])) {
        $conn->prepare("UPDATE contracts SET notice_date = ?, notice_period_days = ? WHERE id = ?")->execute([$deadline, $days, $contractId]);
    }
    return $deadline;
}

/**
 * What the contract page and the edit form show: the saved terms and, worked out from them,
 * the termination date and the last day with its working.
 *
 * @param array $c  the contract row (get_contract.php's SELECT)
 * @return array|null  null before Database Verification
 */
function contractNoticeDetail(PDO $conn, array $c): ?array
{
    if (!contractNoticeReady($conn)) return null;
    return [
        'term_type'      => $c['term_type'] ?? null,
        'renewal_months' => isset($c['renewal_months']) ? (int)$c['renewal_months'] : null,
        'notice_amount'  => isset($c['notice_amount']) ? (int)$c['notice_amount'] : null,
        'notice_unit'    => $c['notice_unit'] ?? null,
        'notice_end_of'  => $c['notice_end_of'] ?? null,
        'override'       => (int)($c['notice_date_override'] ?? 1) === 1,
        'calc'           => contractNoticeCalc($c),
    ];
}

// ======================================================================
//  Stage 2 (GH #570 A4-A5): the decision, notice sent, the trigger, Watchtower
// ======================================================================

/** What a contract's renewal decision can be. Not decided = NULL. */
const CONTRACT_DECISIONS = ['renew', 'renegotiate', 'terminate'];
/** The time-based trigger and the condition field its lead times are read from. */
const CONTRACT_NOTICE_EVENT = 'contract.notice_due';
const CONTRACT_NOTICE_FIELD = 'notice.days_before';
/** Lead times that always fire, like contract.expiring's windows; workflows can name others. */
const CONTRACT_NOTICE_DEFAULT_DAYS = [90, 30, 7, 1];

/** True once Database Verification has added the decision columns. */
function contractNoticeDecisionReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $conn->query("SELECT notice_decision, notice_decided_by, notice_decided_datetime, notice_sent_date, notice_sent_by FROM contracts LIMIT 0");
            $ready = true;
        } catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/**
 * Records the renewal decision and/or that notice was sent - only the keys given. Who and
 * when are stored with each. FreeITSM never sends a notice itself: "notice sent" is what a
 * person confirms they did.
 *
 * @param array $in  decision ('' / null = not decided, or one of CONTRACT_DECISIONS),
 *                   notice_sent_date (Y-m-d, '' / null = not sent)
 * @return array  the decision fields as stored
 */
function contractNoticeDecide(PDO $conn, int $contractId, int $analystId, array $in): array
{
    if (!contractNoticeDecisionReady($conn)) throw new ServiceError('unavailable', 'not_ready', 'Run System > Database Verification first.');
    $sets = []; $args = [];
    if (array_key_exists('decision', $in)) {
        $d = (string)($in['decision'] ?? '');
        if ($d !== '' && !in_array($d, CONTRACT_DECISIONS, true)) {
            throw new ServiceError('validation', 'invalid_field', "'decision' must be one of: " . implode(', ', CONTRACT_DECISIONS) . '.');
        }
        $sets[] = 'notice_decision = ?';          $args[] = $d === '' ? null : $d;
        $sets[] = 'notice_decided_by = ?';        $args[] = $d === '' ? null : ($analystId ?: null);
        $sets[] = 'notice_decided_datetime = ' . ($d === '' ? 'NULL' : 'UTC_TIMESTAMP()');
    }
    if (array_key_exists('notice_sent_date', $in)) {
        $s = trim((string)($in['notice_sent_date'] ?? ''));
        if ($s !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || !checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)))) {
            throw new ServiceError('validation', 'invalid_field', "'notice_sent_date' must be a date (YYYY-MM-DD).");
        }
        $sets[] = 'notice_sent_date = ?'; $args[] = $s === '' ? null : $s;
        $sets[] = 'notice_sent_by = ?';   $args[] = $s === '' ? null : ($analystId ?: null);
    }
    if (!$sets) throw new ServiceError('validation', 'missing_field', 'Nothing to record.');
    $args[] = $contractId;
    $conn->prepare("UPDATE contracts SET " . implode(', ', $sets) . " WHERE id = ?")->execute($args);
    return contractNoticeDecisionOf($conn, $contractId) ?? [];
}

/** A contract's decision and notice-sent fields, with names - or null before Verification. */
function contractNoticeDecisionOf(PDO $conn, int $contractId): ?array
{
    if (!contractNoticeDecisionReady($conn)) return null;
    $st = $conn->prepare("SELECT c.notice_decision, c.notice_decided_datetime, c.notice_sent_date,
                                 db.full_name AS decided_by_name, sb.full_name AS sent_by_name
                            FROM contracts c
                       LEFT JOIN analysts db ON db.id = c.notice_decided_by
                       LEFT JOIN analysts sb ON sb.id = c.notice_sent_by
                           WHERE c.id = ?");
    $st->execute([$contractId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    return [
        'decision'          => $r['notice_decision'],
        'decided_by_name'   => $r['decided_by_name'],
        'decided_datetime'  => $r['notice_decided_datetime'],
        'notice_sent_date'  => $r['notice_sent_date'],
        'sent_by_name'      => $r['sent_by_name'],
    ];
}

/** Contracts -> Settings: show undecided notice deadlines on Watchtower (on unless switched off). */
function contractNoticeWatchtowerOn(PDO $conn): bool
{
    try {
        $v = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_notice_watchtower'")->fetchColumn();
        return $v === false || $v === null || $v === '' || $v === '1';
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * The lead times that fire: the defaults (90, 30, 7, 1 days) plus every Notice · Days before
 * value on an active contract.notice_due workflow (equals / one of the days named; "more
 * than N" -> N + 1). Read from the workflows themselves - nothing is configured twice.
 */
function contractNoticeLeadTimes(PDO $conn): array
{
    $days = CONTRACT_NOTICE_DEFAULT_DAYS;
    $st = $conn->prepare("SELECT conditions, actions FROM workflows WHERE trigger_event = ? AND is_active = 1");
    $st->execute([CONTRACT_NOTICE_EVENT]);
    $walk = function ($node) use (&$walk, &$days) {
        if (!is_array($node)) return;
        if (($node['field'] ?? null) === CONTRACT_NOTICE_FIELD) {
            $op = (string)($node['op'] ?? 'equals');
            $vals = $node['value'] ?? null;
            $vals = is_array($vals) ? $vals : preg_split('/\s*,\s*/', (string)$vals, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($vals as $v) {
                if (!is_numeric($v)) continue;
                if ($op === 'equals' || $op === 'in') $days[] = (int)$v;
                elseif ($op === 'gt') $days[] = (int)$v + 1;
            }
        }
        foreach ($node as $child) if (is_array($child)) $walk($child);
    };
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $wf) {
        foreach (['conditions', 'actions'] as $col) $walk(json_decode((string)($wf[$col] ?? ''), true));
    }
    $days = array_values(array_unique(array_filter($days, fn($d) => $d >= 0 && $d <= 3650)));
    sort($days);
    return $days;
}

// ======================================================================
//  Stage 3 (GH #570 A6): roll-forward, and keeping worked-out dates current
// ======================================================================

/** True once Database Verification has added contract_notice_cycles. */
function contractNoticeCyclesReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT 1 FROM contract_notice_cycles LIMIT 0"); $ready = true; }
        catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/**
 * The daily pass (the workflow_scheduled job, part contract_terms):
 *
 * 1. ROLL FORWARD every active contract that renews automatically and whose end date has
 *    passed - unless it was decided *Terminate* AND notice was sent (then it simply ends).
 *    The term that ended is kept in contract_notice_cycles (its end date, notice date,
 *    decision and notice sent, with who and when); the end date moves on by the renewal
 *    period (several, if the job was off for longer than a term); the decision and notice
 *    sent go back to empty for the next cycle; a notice date set by hand moves on by the
 *    same months, a worked-out one is worked out again. The new deadline is a new
 *    fingerprint, so contract.notice_due's lead times fire again for the next cycle.
 * 2. REFRESH every worked-out notice date (an open-ended contract's moves on as days pass;
 *    a renewing one past its deadline jumps to the next term's).
 *
 * The request's example: ends 31 Dec 2027, renews for 12 months, six months' notice. On
 * 1 Jan 2028 it becomes 31 Dec 2028 with notice by 30 Jun 2028; terminated and sent, it ends.
 *
 * TRAP: the roll is one UPDATE guarded by the old end date (WHERE contract_end = ?), so two
 * overlapping runs cannot roll the same contract twice - the second matches no row.
 *
 * @param string|null $today  Y-m-d; the installation's today by default (tests pass one)
 * @return array{rolled:int, refreshed:int}
 */
function contractNoticeDailyPass(PDO $conn, ?string $today = null): array
{
    $out = ['rolled' => 0, 'refreshed' => 0];
    if (!contractNoticeReady($conn)) return $out;
    $today = $today ?? date('Y-m-d');
    $decided = contractNoticeDecisionReady($conn);
    $cycles = contractNoticeCyclesReady($conn);

    $stop = $decided ? " AND NOT (COALESCE(notice_decision, '') = 'terminate' AND notice_sent_date IS NOT NULL)" : '';
    $due = $conn->prepare("SELECT * FROM contracts
                            WHERE is_active = 1 AND term_type = 'auto' AND renewal_months > 0
                              AND contract_end IS NOT NULL AND contract_end < ?$stop");
    $due->execute([$today]);
    foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $renew = (int)$c['renewal_months'];
        $end = new DateTimeImmutable($c['contract_end']);
        $steps = 0;
        $newEnd = $end;
        while ($newEnd->format('Y-m-d') < $today && $steps < 400) { $newEnd = contractNoticeShiftMonths($newEnd, $renew); $steps++; }
        $newNotice = $c['notice_date'];
        if ((int)$c['notice_date_override'] === 1 && $c['notice_date']) {
            $newNotice = contractNoticeShiftMonths(new DateTimeImmutable($c['notice_date']), $renew * $steps)->format('Y-m-d');
        }
        $conn->beginTransaction();
        try {
            $sets = 'contract_end = ?, notice_date = ?';
            $args = [$newEnd->format('Y-m-d'), $newNotice];
            if ($decided) $sets .= ', notice_decision = NULL, notice_decided_by = NULL, notice_decided_datetime = NULL, notice_sent_date = NULL, notice_sent_by = NULL';
            $u = $conn->prepare("UPDATE contracts SET $sets WHERE id = ? AND contract_end = ?");
            $u->execute([...$args, (int)$c['id'], $c['contract_end']]);
            if ($u->rowCount() !== 1) { $conn->rollBack(); continue; }   // another run rolled it
            if ($cycles) {
                // The ended term's OWN last day. TRAP: not $c['notice_date'] - once that day has
                // gone, the daily refresh already stores the NEXT term's chance there, so the
                // history would show next year's deadline against this year's term. Worked out
                // as from the start of time (no "next term" jump); a by-hand date as typed.
                $endedNotice = (int)$c['notice_date_override'] === 1 ? $c['notice_date']
                    : (contractNoticeCalc($c, '1970-01-01')['deadline'] ?? $c['notice_date']);
                $conn->prepare("INSERT INTO contract_notice_cycles
                                   (contract_id, contract_end, notice_date, decision, decided_by, decided_datetime, notice_sent_date, notice_sent_by, new_contract_end, rolled_datetime)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
                     ->execute([(int)$c['id'], $c['contract_end'], $endedNotice,
                                $c['notice_decision'] ?? null, $c['notice_decided_by'] ?? null, $c['notice_decided_datetime'] ?? null,
                                $c['notice_sent_date'] ?? null, $c['notice_sent_by'] ?? null, $newEnd->format('Y-m-d')]);
            }
            $conn->commit();
            $out['rolled']++;
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    $ids = $conn->query("SELECT id FROM contracts WHERE is_active = 1 AND notice_date_override = 0")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $before = $conn->query("SELECT notice_date FROM contracts WHERE id = " . (int)$id)->fetchColumn();
        $after = contractNoticeRefresh($conn, (int)$id, $today);
        if ($after !== ($before === false ? null : $before)) $out['refreshed']++;
    }
    return $out;
}

/** A contract's earlier terms, newest first, with names - [] before Verification. */
function contractNoticeCyclesOf(PDO $conn, int $contractId): array
{
    if (!contractNoticeCyclesReady($conn)) return [];
    $st = $conn->prepare("SELECT y.contract_end, y.notice_date, y.decision, y.notice_sent_date, y.new_contract_end, y.rolled_datetime,
                                 db.full_name AS decided_by_name
                            FROM contract_notice_cycles y
                       LEFT JOIN analysts db ON db.id = y.decided_by
                           WHERE y.contract_id = ?
                        ORDER BY y.id DESC");
    $st->execute([$contractId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
