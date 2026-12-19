<?php
/**
 * Approvals for any record (7.0.0, PO stage 2) - the engine.
 *
 * Decided by Ed on 19 Dec 2026 (wiki Purchase-Orders-Design, "Stage 2 - how approvals
 * are built"): the RULES are shared with catalogue requests (includes/approval_rules.php);
 * WHERE an approval stands lives in its own generic tables, keyed by what is approved:
 *
 *   approval_chains     a module's named chains of steps, picked in order by applies_when
 *   approvals           one run of approval for one record: the chain snapshotted, the
 *                       current step's policy copied in, the round, the status
 *   approval_signoffs   every decision, with who / when / IP / typed name / note / step
 *   approval_events     what happened (started, skipped, fallback, passed, returned...)
 *
 * Only purchase orders use it in 7.0.0. A module plugs in with a SUBJECT - a class with
 * four static methods (see approvalSubject()):
 *
 *   approvalContext(PDO, int $id): ?array   title, number, url, requester_user_id,
 *                                           cost_centre_id, sender_analyst_ids, tenant_id
 *   approvalFields(PDO, int $id): array     [answers, labels] for "Only when" (field => value)
 *   approvalCanSee(PDO, int $analystId, int $id): bool
 *   approvalChanged(PDO, int $id, array $approval, string $event): void
 *                                           keep the record in step (a PO's status)
 *
 * The rules, the same as catalogue requests (approval_rules.php):
 *   - steps run one at a time, in order; "Only when" is decided when the approval STARTS
 *     and a condition that cannot be read means the step RUNS;
 *   - a step that finds nobody goes to its fallback, else the install's default
 *     (Forms -> Settings -> Approvals), else it is Stuck for an administrator - never skipped;
 *   - nobody decides their own: the record's Requested by person and whoever sent it,
 *     unless a named-person step says otherwise;
 *   - every step skipped = approved at once, recorded as "No approval step applied".
 *
 * What a PO adds (decisions 5 and 8): every decision is a SIGN-OFF with a typed name;
 * an approver can RETURN the record for corrections (a reason is required), which ends
 * the round; resubmitting carries on from that step, or starts again from step 1 when
 * the subject's setting says so.
 *
 * TRAP: every write runs holding the approval's row lock (approvalLock()). Two final
 * votes landing together would otherwise both see "one short" and pass the step twice.
 *
 * @wiki Purchase-Orders-Approvals-Developer-Guide
 */

require_once __DIR__ . '/approval_rules.php';

const APPROVAL_STEPS_MAX = 10;
const APPROVAL_SUBJECTS = [
    // subject_type => [the class, its file]. A new module adds one line here.
    'purchase_order' => ['PurchaseOrdersService', __DIR__ . '/services/purchase_orders.php'],
];

/** Are the approval tables there? Before Database Verification they are not. */
function approvalsReady(PDO $conn): bool {
    static $known = null;
    if ($known !== null) return $known;
    try {
        $known = (int)$conn->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
                AND table_name IN ('approval_chains', 'approvals', 'approval_signoffs', 'approval_events')"
        )->fetchColumn() === 4;
    } catch (Throwable $e) {
        $known = false;
    }
    return $known;
}

/** The subject's class name, its file loaded. */
function approvalSubject(string $type): string {
    if (!isset(APPROVAL_SUBJECTS[$type])) throw new InvalidArgumentException('Unknown approval subject');
    [$class, $file] = APPROVAL_SUBJECTS[$type];
    if (!class_exists($class)) require_once $file;
    return $class;
}

// ── Chains ─────────────────────────────────────────────────────────────────

/**
 * Tidy a chain's steps. The catalogue's step shape - name, who (person | team | manager |
 * cc_owner), its people, "Only when", a fallback - plus an optional status_id: the
 * record's status while it waits at that step ("Awaiting supervisor approval").
 *
 * @param bool $strict  throw on a problem (saving) or keep going (reading a snapshot)
 */
function approvalNormaliseSteps(PDO $conn, $raw, bool $strict = true): array {
    if (is_string($raw)) $raw = $raw === '' ? [] : json_decode($raw, true);
    if ($raw === null) return [];
    $fail = function (string $msg) use ($strict) {
        if (!$strict) return;
        if (class_exists('ServiceError')) throw new ServiceError('validation', 'invalid_field', $msg);
        throw new InvalidArgumentException($msg);
    };
    if (!is_array($raw) || array_values($raw) !== $raw) { $fail('The approval steps must be a list.'); return []; }
    if (!$raw) $fail('Add at least one step.');
    if (count($raw) > APPROVAL_STEPS_MAX) $fail('A chain can have at most ' . APPROVAL_STEPS_MAX . ' steps.');
    $out = [];
    foreach (array_slice($raw, 0, APPROVAL_STEPS_MAX) as $i => $s) {
        $n = 'Step ' . ($i + 1);
        if (!is_array($s)) { $fail("$n is not a step."); continue; }
        $who = (string)($s['who'] ?? '');
        if (in_array($who, ['manager', 'cc_owner'], true)) {
            $policy = ['who' => $who, 'approver_id' => null, 'team_id' => null, 'approvals_required' => null,
                       'rejections_required' => null, 'exclude_requester' => 1];
        } else {
            // TRAP: the catalogue's named-person step lets the requester decide unless its box
            // is ticked (an unticked box = 0). Here the default is the other way round - nobody
            // approves what they registered or asked for unless the chain says they may
            // (decided 19 Dec 2026). A step saved without the key gets 1, never 0.
            if (($s['who'] ?? '') === 'person' && !array_key_exists('exclude_requester', $s)) $s['exclude_requester'] = 1;
            $policy = approvalNormalisePersonOrTeam($conn, $s, $n, $fail);
            if ($policy === null) continue;
        }
        $step = ['name' => mb_substr(trim((string)($s['name'] ?? '')), 0, 100)] + $policy;
        $step['when'] = approvalNormaliseWhen($s['when'] ?? null, $n, $fail);
        $fb = $s['fallback'] ?? null;
        $step['fallback'] = (is_array($fb) && !empty($fb['who']))
            ? approvalNormalisePersonOrTeam($conn, $fb, "$n's fallback", $fail) : null;
        if ($step['fallback'] !== null) unset($step['fallback']['exclude_requester']);
        $step['status_id'] = !empty($s['status_id']) ? (int)$s['status_id'] : null;
        // A snapshot keeps what was decided when the approval started.
        foreach (['skipped', 'skip_detail', 'cost_centre_id'] as $k) if (array_key_exists($k, $s)) $step[$k] = $s[$k];
        $out[] = $step;
    }
    return $out;
}

/** A module's chains, in the order they are tried. */
function approvalChains(PDO $conn, string $type, bool $activeOnly = false): array {
    if (!approvalsReady($conn)) return [];
    $st = $conn->prepare('SELECT * FROM approval_chains WHERE subject_type = ?' . ($activeOnly ? ' AND is_active = 1' : '')
        . ' ORDER BY display_order, id');
    $st->execute([$type]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['is_active'] = (bool)$r['is_active'];
        $r['steps'] = approvalNormaliseSteps($conn, $r['steps'], false);
        $r['applies_when'] = $r['applies_when'] ? json_decode($r['applies_when'], true) : null;
    }
    return $rows;
}

/**
 * Save a chain. Editing it never touches an approval already running (decision 6).
 *
 * @param array $in  name, steps, applies_when, is_active
 */
function approvalSaveChain(PDO $conn, string $type, array $in, ?int $id = null): int {
    approvalSubject($type);
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('Give the chain a name.');
    $steps = approvalNormaliseSteps($conn, $in['steps'] ?? [], true);
    $when = approvalNormaliseWhen($in['applies_when'] ?? null, 'Use this chain when',
        function (string $m) { throw new InvalidArgumentException($m); });
    $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
    $json = json_encode($steps, JSON_UNESCAPED_UNICODE);
    $whenJson = $when ? json_encode($when, JSON_UNESCAPED_UNICODE) : null;
    if ($id) {
        $st = $conn->prepare('UPDATE approval_chains SET name = ?, steps = ?, applies_when = ?, is_active = ? WHERE id = ? AND subject_type = ?');
        $st->execute([mb_substr($name, 0, 100), $json, $whenJson, $active, $id, $type]);
        return $id;
    }
    $order = (int)$conn->query('SELECT COALESCE(MAX(display_order), 0) + 10 FROM approval_chains WHERE subject_type = ' . $conn->quote($type))->fetchColumn();
    $conn->prepare('INSERT INTO approval_chains (subject_type, name, steps, applies_when, display_order, is_active) VALUES (?, ?, ?, ?, ?, ?)')
         ->execute([$type, mb_substr($name, 0, 100), $json, $whenJson, $order, $active]);
    return (int)$conn->lastInsertId();
}

/** Delete a chain. Running approvals keep their snapshot, so this is always safe. */
function approvalDeleteChain(PDO $conn, string $type, int $id): void {
    $conn->prepare('DELETE FROM approval_chains WHERE id = ? AND subject_type = ?')->execute([$id, $type]);
}

/** Move a chain up or down the order it is tried in. */
function approvalMoveChain(PDO $conn, string $type, int $id, int $dir): void {
    $ids = array_column(approvalChains($conn, $type), 'id');
    $i = array_search($id, $ids, true);
    $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
    if ($i === false || $j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $st = $conn->prepare('UPDATE approval_chains SET display_order = ? WHERE id = ?');
    foreach ($ids as $k => $cid) $st->execute([($k + 1) * 10, $cid]);
}

/**
 * The chain a record follows: the first active chain whose "Use this chain when" fits.
 * A condition that cannot be read FITS - the same direction as a step: better the
 * stricter chain than a record slipping past it. Null when no chain fits.
 */
function approvalPickChain(PDO $conn, string $type, array $answers, array $labels): ?array {
    foreach (approvalChains($conn, $type, true) as $c) {
        if (!$c['steps']) continue;
        [$fits] = approvalConditionApplies($c['applies_when'], $answers, $labels);
        if ($fits) return $c;
    }
    return null;
}

// ── Reading an approval ──────────────────────────────────────────────────────

/** The record's latest approval (any status), or null. */
function approvalLatest(PDO $conn, string $type, int $id): ?array {
    if (!approvalsReady($conn)) return null;
    $st = $conn->prepare('SELECT * FROM approvals WHERE subject_type = ? AND subject_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$type, $id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Is the record in approval now (waiting on a step, or returned for corrections)? */
function approvalIsOpen(?array $a): bool {
    return $a !== null && in_array($a['status'], ['pending', 'returned'], true);
}

/** The approval's row, locked for this transaction. */
function approvalLock(PDO $conn, int $approvalId): array {
    $st = $conn->prepare('SELECT * FROM approvals WHERE id = ? FOR UPDATE');
    $st->execute([$approvalId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new InvalidArgumentException('Approval not found');
    return $a;
}

function approvalSteps(array $a): array {
    $s = json_decode((string)$a['steps'], true);
    return is_array($s) ? $s : [];
}

/** "Step 2 of 3: Finance" - for the record. */
function approvalStepLabel(array $step, int $no, int $total): string {
    $name = trim((string)($step['name'] ?? ''));
    return 'Step ' . $no . ' of ' . $total . ($name !== '' ? ': ' . $name : '');
}

/** The current step as a policy: person | team | people, from the copied columns. */
function approvalPolicy(array $a): array {
    $teamId = (int)($a['team_id'] ?? 0);
    $people = !empty($a['approver_kind']);
    return [
        'mode'                => $people ? 'people' : ($teamId > 0 ? 'team' : 'person'),
        'team_id'             => $teamId ?: null,
        'approver_id'         => !empty($a['approver_id']) ? (int)$a['approver_id'] : null,
        'approvals_required'  => $teamId > 0 ? max(1, (int)$a['approvals_required']) : 1,
        'rejections_required' => $teamId > 0 ? max(1, (int)$a['rejections_required']) : 1,
        'exclude_requester'   => $teamId > 0 || !empty($a['exclude_requester']),
        'round'               => max(1, (int)$a['round']),
    ];
}

/**
 * Is this analyst somebody who may not decide: the person who sent it (or registered
 * it), or the same person as its Requested by (shared email)?
 */
function approvalAnalystIsRequester(PDO $conn, int $analystId, array $a, ?array $ctx = null): bool {
    if ($analystId <= 0) return false;
    if ((int)($a['sent_by_analyst_id'] ?? 0) === $analystId) return true;
    if ($ctx && in_array($analystId, array_map('intval', $ctx['sender_analyst_ids'] ?? []), true)) return true;
    return approvalAnalystIsUser($conn, $analystId, (int)($a['requester_user_id'] ?? 0));
}

/**
 * Who may decide a people step (manager | cc_owner) RIGHT NOW - never stored, so a new
 * manager or owner can, a leaver cannot.
 *
 * @return array{kind:string, decide:int[], reason:?string, owners?:int[], deputy?:?int, deputy_decides?:bool, cost_centre?:?array, manager?:?int}
 */
function approvalStepPeople(PDO $conn, array $a): array {
    $kind = (string)($a['approver_kind'] ?? '');
    $requester = (int)($a['requester_user_id'] ?? 0);
    $out = ['kind' => $kind, 'decide' => [], 'reason' => null];
    if ($kind === 'manager') {
        $m = 0;
        if ($requester > 0) {
            $st = $conn->prepare('SELECT u.manager_id FROM users u JOIN users m ON m.id = u.manager_id AND m.is_active = 1 WHERE u.id = ?');
            $st->execute([$requester]);
            $m = (int)$st->fetchColumn();
        }
        $out['manager'] = $m ?: null;
        if ($m > 0 && $m !== $requester) $out['decide'] = [$m];
        else $out['reason'] = $requester > 0 ? 'no_manager' : 'no_requester';
        return $out;
    }
    if ($kind === 'cc_owner') {
        $ccId = (int)($a['cost_centre_id'] ?? 0);
        $cc = null;
        if ($ccId > 0) {
            $st = $conn->prepare('SELECT id, code, name, owner_user_id, owner_group_id, deputy_user_id FROM cost_centres WHERE id = ?');
            $st->execute([$ccId]);
            $cc = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$cc) { $out['reason'] = 'no_cost_centre'; return $out; }
        $out['cost_centre'] = ['id' => (int)$cc['id'], 'code' => $cc['code'], 'name' => $cc['name']];
        $since = (string)($a['step_datetime'] ?? '') ?: (string)$a['started_datetime'];
        return array_merge($out, approvalOwnerPeople($conn, [$requester], $cc, $since));
    }
    $out['reason'] = 'unknown_kind';
    return $out;
}

/** The team members who may vote now, less anyone who may not decide. */
function approvalEligibleMembers(PDO $conn, array $a, ?array $ctx = null): array {
    return array_values(array_filter(approvalTeamMembers($conn, (int)($a['team_id'] ?? 0)),
        fn($id) => !approvalAnalystIsRequester($conn, $id, $a, $ctx)));
}

/**
 * Where the current step stands: its votes this round, who could still decide, and
 * whether it is STUCK - nobody can reach a decision any more. A stuck approval is never
 * waved through; an administrator overrides it.
 */
function approvalProgress(PDO $conn, array $a): array {
    $p = approvalPolicy($a);
    $out = ['mode' => $p['mode'], 'approvals_required' => $p['approvals_required'],
            'rejections_required' => $p['rejections_required'], 'approvals' => 0, 'rejections' => 0,
            'votes' => [], 'waiting_on' => [], 'waiting_on_users' => [], 'stuck' => false, 'stuck_reason' => null];
    if ($a['status'] !== 'pending') return $out;
    $ctx = approvalSubject($a['subject_type'])::approvalContext($conn, (int)$a['subject_id']);
    if ($p['mode'] === 'people') {
        $who = approvalStepPeople($conn, $a);
        $out['people'] = $who;
        $out['waiting_on_users'] = $who['decide'];
        if (!$who['decide']) { $out['stuck'] = true; $out['stuck_reason'] = $who['reason'] ?? 'no_owner'; }
        return $out;
    }
    if ($p['mode'] === 'person') {
        if ($p['approver_id'] === null) { $out['stuck'] = true; $out['stuck_reason'] = 'no_approver'; }
        elseif ($p['exclude_requester'] && approvalAnalystIsRequester($conn, $p['approver_id'], $a, $ctx)) {
            $out['stuck'] = true; $out['stuck_reason'] = 'approver_is_requester';
        } else {
            $act = $conn->prepare('SELECT 1 FROM analysts WHERE id = ? AND COALESCE(is_active, 1) = 1');
            $act->execute([$p['approver_id']]);
            if (!$act->fetchColumn()) { $out['stuck'] = true; $out['stuck_reason'] = 'approver_inactive'; }
            else $out['waiting_on'] = [$p['approver_id']];
        }
        return $out;
    }
    $st = $conn->prepare(
        "SELECT s.analyst_id, s.decision, s.comment, s.typed_name, s.decided_datetime, a.full_name
           FROM approval_signoffs s LEFT JOIN analysts a ON a.id = s.analyst_id
          WHERE s.approval_id = ? AND s.round = ? AND s.is_override = 0 ORDER BY s.decided_datetime, s.id"
    );
    $st->execute([(int)$a['id'], $p['round']]);
    $out['votes'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $voted = [];
    foreach ($out['votes'] as $v) {
        $voted[(int)$v['analyst_id']] = true;
        if ($v['decision'] === 'approved') $out['approvals']++; else $out['rejections']++;
    }
    $out['waiting_on'] = array_values(array_filter(approvalEligibleMembers($conn, $a, $ctx), fn($id) => !isset($voted[$id])));
    $why = approvalTeamStuck($out['approvals'], $out['rejections'], count($out['waiting_on']),
                             $p['approvals_required'], $p['rejections_required'], (bool)$out['votes']);
    if ($why !== null) { $out['stuck'] = true; $out['stuck_reason'] = $why; }
    return $out;
}

/** May this analyst (or person, with $userId) decide the current step now? */
function approvalMayDecide(PDO $conn, array $a, int $analystId, int $userId = 0): bool {
    if ($a['status'] !== 'pending') return false;
    $pr = approvalProgress($conn, $a);
    if ($userId > 0) return in_array($userId, $pr['waiting_on_users'], true);
    return in_array($analystId, $pr['waiting_on'], true);
}

// ── Reaching a step ────────────────────────────────────────────────────────────

/** The columns that hold one step's policy (or its fallback). */
function approvalStepColumns(array $p, ?int $costCentreId): array {
    $who = $p['who'] ?? '';
    if (in_array($who, ['manager', 'cc_owner'], true)) {
        return ['approver_id' => null, 'team_id' => null, 'approvals_required' => null, 'rejections_required' => null,
                'exclude_requester' => 1, 'approver_kind' => $who, 'cost_centre_id' => $who === 'cc_owner' ? $costCentreId : null];
    }
    $team = $who === 'team';
    return ['approver_kind' => null, 'cost_centre_id' => null,
            'approver_id' => $team ? null : ($p['approver_id'] ?? null),
            'team_id' => $team ? ($p['team_id'] ?? null) : null,
            'approvals_required' => $team ? max(1, (int)($p['approvals_required'] ?? 1)) : null,
            'rejections_required' => $team ? max(1, (int)($p['rejections_required'] ?? 1)) : null,
            'exclude_requester' => $team ? 1 : (int)!empty($p['exclude_requester'])];
}

/**
 * Reach a step: its own policy, or - when that finds nobody - the step's fallback, or
 * the install's default (Forms -> Settings -> Approvals). With neither, the step's own
 * policy stands and the approval is Stuck. Never skipped.
 *
 * @return array{cols:array, fallback:?string}
 */
function approvalReachStep(PDO $conn, array $a, array $step): array {
    $cc = isset($step['cost_centre_id']) ? (int)$step['cost_centre_id'] : null;
    $try = function (array $cols) use ($conn, $a): bool {
        $row = array_merge($a, $cols, ['status' => 'pending', 'step_datetime' => gmdate('Y-m-d H:i:s')]);
        return !approvalProgress($conn, $row)['stuck'];
    };
    $cols = approvalStepColumns($step, $cc);
    if ($try($cols)) return ['cols' => $cols, 'fallback' => null];
    require_once __DIR__ . '/catalogue_approval_steps.php';   // the install's default fallback lives with Forms
    foreach (['step' => $step['fallback'] ?? null, 'default' => catalogueDefaultFallback($conn)] as $kind => $fb) {
        if (!$fb) continue;
        $fbCols = approvalStepColumns($fb, null);
        if ($try($fbCols)) return ['cols' => $fbCols, 'fallback' => $kind];
    }
    return ['cols' => $cols, 'fallback' => null];
}

function approvalEvent(PDO $conn, int $approvalId, string $action, ?string $detail, ?string $reason = null, int $analystId = 0, int $userId = 0): void {
    $conn->prepare('INSERT INTO approval_events (approval_id, analyst_id, user_id, action, detail, reason, created_datetime)
                    VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute([$approvalId, $analystId ?: null, $userId ?: null, $action,
                    $detail !== null ? mb_substr($detail, 0, 1000) : null, $reason !== null && $reason !== '' ? $reason : null]);
}

/** Copy a step's policy into the approval, as the current step. */
function approvalSetStep(PDO $conn, array $a, int $stepNo, array $cols, bool $newRound): array {
    $round = (int)$a['round'] + ($newRound ? 1 : 0);
    $now = gmdate('Y-m-d H:i:s');
    $conn->prepare('UPDATE approvals SET status = \'pending\', step_no = ?, round = ?, approver_id = ?, team_id = ?, approvals_required = ?,
                           rejections_required = ?, exclude_requester = ?, approver_kind = ?, cost_centre_id = ?,
                           step_datetime = ?, reminded_datetime = NULL WHERE id = ?')
         ->execute([$stepNo, $round, $cols['approver_id'], $cols['team_id'], $cols['approvals_required'], $cols['rejections_required'],
                    $cols['exclude_requester'], $cols['approver_kind'], $cols['cost_centre_id'], $now, (int)$a['id']]);
    return array_merge($a, $cols, ['status' => 'pending', 'step_no' => $stepNo, 'round' => $round, 'step_datetime' => $now, 'reminded_datetime' => null]);
}

/** The first step at or after index $from (0-based) that applies, or null. */
function approvalNextStep(array $steps, int $from): ?int {
    for ($i = $from; $i < count($steps); $i++) if (empty($steps[$i]['skipped'])) return $i;
    return null;
}

/** Move to step index $i (0-based), recording the fallback if one was used. */
function approvalGoToStep(PDO $conn, array $a, int $i, bool $newRound): array {
    $steps = approvalSteps($a);
    $reach = approvalReachStep($conn, $a, $steps[$i]);
    $a = approvalSetStep($conn, $a, $i + 1, $reach['cols'], $newRound);
    if ($reach['fallback'] !== null) {
        approvalEvent($conn, (int)$a['id'], 'step_fallback', approvalStepLabel($steps[$i], $i + 1, count($steps)),
            $reach['fallback'] === 'default' ? 'Nobody could decide it; sent to the default approver' : 'Nobody could decide it; sent to its fallback approver');
    }
    return $a;
}

/** Finish the approval and record it. */
function approvalFinish(PDO $conn, array $a, string $status): array {
    $conn->prepare('UPDATE approvals SET status = ?, finished_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([$status, (int)$a['id']]);
    return array_merge($a, ['status' => $status, 'finished_datetime' => gmdate('Y-m-d H:i:s')]);
}

// ── Doing things ───────────────────────────────────────────────────────────────

/**
 * Send a record for approval: pick its chain (or use the one given), snapshot it, decide
 * which steps apply, and reach the first. Every step skipped = approved at once.
 *
 * @param int $analystId  who sent it (never decides, unless a named-person step allows)
 * @param ?int $chainId  a chain chosen by hand, or null to pick by "Use this chain when"
 * @return array the approval row as it now is
 */
function approvalStart(PDO $conn, string $type, int $subjectId, int $analystId, ?int $chainId = null): array {
    $subject = approvalSubject($type);
    if (!approvalsReady($conn)) throw new RuntimeException('Run Database Verification to switch approvals on.');
    $ctx = $subject::approvalContext($conn, $subjectId);
    if (!$ctx) throw new InvalidArgumentException('Not found');
    [$answers, $labels] = $subject::approvalFields($conn, $subjectId);

    if ($chainId) {
        $chain = null;
        foreach (approvalChains($conn, $type, true) as $c) if ($c['id'] === $chainId) $chain = $c;
        if (!$chain) throw new InvalidArgumentException('That approval chain is not available.');
    } else {
        $chain = approvalPickChain($conn, $type, $answers, $labels);
        if (!$chain) throw new InvalidArgumentException('No approval chain fits this record. Add one in Settings -> Approvals.');
    }

    $conn->beginTransaction();
    try {
        $open = $conn->prepare("SELECT id FROM approvals WHERE subject_type = ? AND subject_id = ? AND status IN ('pending', 'returned') FOR UPDATE");
        $open->execute([$type, $subjectId]);
        if ($open->fetchColumn()) throw new InvalidArgumentException('It is already in approval.');

        $steps = [];
        foreach ($chain['steps'] as $s) {
            [$applies, $why] = approvalConditionApplies($s['when'] ?? null, $answers, $labels);
            if (($s['who'] ?? '') === 'cc_owner') $s['cost_centre_id'] = $ctx['cost_centre_id'] ?: null;
            $s['skipped'] = !$applies;
            $s['skip_detail'] = $applies ? null : $why;
            $steps[] = $s;
        }
        $conn->prepare('INSERT INTO approvals (subject_type, subject_id, chain_id, chain_name, steps, status, round, requester_user_id,
                                               sent_by_analyst_id, before_state, started_datetime)
                        VALUES (?, ?, ?, ?, ?, \'pending\', 1, ?, ?, ?, UTC_TIMESTAMP())')
             ->execute([$type, $subjectId, $chain['id'], $chain['name'], json_encode($steps, JSON_UNESCAPED_UNICODE),
                        $ctx['requester_user_id'] ?: null, $analystId ?: null, $ctx['state'] ?? null]);
        $a = approvalLock($conn, (int)$conn->lastInsertId());
        approvalEvent($conn, (int)$a['id'], 'started', 'Chain: ' . $chain['name'], null, $analystId);
        foreach ($steps as $i => $s) {
            if (!empty($s['skipped'])) approvalEvent($conn, (int)$a['id'], 'step_skipped', approvalStepLabel($s, $i + 1, count($steps)) . ': ' . $s['skip_detail']);
        }
        $first = approvalNextStep($steps, 0);
        if ($first === null) {
            approvalEvent($conn, (int)$a['id'], 'approved', null, 'No approval step applied');
            $a = approvalFinish($conn, $a, 'approved');
            $event = 'approved';
        } else {
            $a = approvalGoToStep($conn, $a, $first, false);
            $event = 'started';
        }
        $subject::approvalChanged($conn, $subjectId, $a, $event);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return $a;
}

/**
 * Decide the current step: approve, reject, or return for corrections - a sign-off with
 * the name typed, the note and the IP address (decision 5).
 *
 * A named person or a people step decides outright; a team member's sign-off is a VOTE,
 * and the step is decided when enough have approved or rejected. Returning needs only
 * one person and ends the round. Rejecting or returning needs a reason.
 *
 * @param array $actor  ['analyst_id' => n] or ['user_id' => n] (a person in the portal)
 * @param string $decision  approved | rejected | returned
 * @return array{result:string, approval:array} result: approved | rejected | returned | passed | recorded
 */
function approvalDecide(PDO $conn, int $approvalId, array $actor, string $decision, string $typedName, string $comment, string $ip): array {
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['approved', 'rejected', 'returned'], true)) throw new InvalidArgumentException('Choose approve, reject or return.');
    $typedName = trim($typedName);
    $comment = trim($comment);
    if ($typedName === '') throw new InvalidArgumentException('Type your name to sign it off.');
    if ($decision !== 'approved' && $comment === '') {
        throw new InvalidArgumentException($decision === 'returned' ? 'Say what needs correcting.' : 'Give a reason for rejecting it.');
    }
    $analystId = (int)($actor['analyst_id'] ?? 0);
    $userId = (int)($actor['user_id'] ?? 0);

    $conn->beginTransaction();
    try {
        $a = approvalLock($conn, $approvalId);
        if ($a['status'] !== 'pending') throw new InvalidArgumentException('It is not waiting for a decision.');
        if (!approvalMayDecide($conn, $a, $analystId, $userId)) {
            throw new InvalidArgumentException(approvalAnalystIsRequester($conn, $analystId, $a)
                ? 'You cannot approve something you sent or asked for.' : 'It is not waiting on you.');
        }
        $p = approvalPolicy($a);
        $steps = approvalSteps($a);
        $stepNo = (int)$a['step_no'];
        try {
            $conn->prepare('INSERT INTO approval_signoffs (approval_id, round, step_no, step_name, analyst_id, user_id, decision, typed_name,
                                                           comment, ip_address, is_override, decided_datetime)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, UTC_TIMESTAMP())')
                 ->execute([$approvalId, $p['round'], $stepNo, mb_substr((string)($steps[$stepNo - 1]['name'] ?? ''), 0, 100),
                            $analystId ?: null, $userId ?: null, $decision, mb_substr($typedName, 0, 150),
                            $comment !== '' ? $comment : null, mb_substr($ip, 0, 45) ?: null]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') throw new InvalidArgumentException('You have already signed this step.');
            throw $e;
        }

        $final = $decision;
        if ($p['mode'] === 'team' && $decision !== 'returned') {
            $pr = approvalProgress($conn, $a);
            $final = $pr['approvals'] >= $p['approvals_required'] ? 'approved'
                   : ($pr['rejections'] >= $p['rejections_required'] ? 'rejected' : null);
        }
        if ($final === null) {
            $conn->commit();
            return ['result' => 'recorded', 'approval' => $a];
        }
        [$result, $a] = approvalApplyDecision($conn, $a, $final, $comment, $analystId, $userId);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return ['result' => $result, 'approval' => $a];
}

/** A step was decided (inside the lock): pass it, finish, or return. */
function approvalApplyDecision(PDO $conn, array $a, string $final, string $comment, int $analystId, int $userId): array {
    $steps = approvalSteps($a);
    $no = (int)$a['step_no'];
    $label = approvalStepLabel($steps[$no - 1] ?? [], $no, count($steps));
    $subject = approvalSubject($a['subject_type']);
    if ($final === 'returned') {
        $conn->prepare("UPDATE approvals SET status = 'returned' WHERE id = ?")->execute([(int)$a['id']]);
        $a['status'] = 'returned';
        approvalEvent($conn, (int)$a['id'], 'returned', $label, $comment, $analystId, $userId);
        $subject::approvalChanged($conn, (int)$a['subject_id'], $a, 'returned');
        return ['returned', $a];
    }
    if ($final === 'rejected') {
        $a = approvalFinish($conn, $a, 'rejected');
        approvalEvent($conn, (int)$a['id'], 'rejected', $label, $comment, $analystId, $userId);
        $subject::approvalChanged($conn, (int)$a['subject_id'], $a, 'rejected');
        return ['rejected', $a];
    }
    $next = approvalNextStep($steps, $no);
    if ($next === null) {
        $a = approvalFinish($conn, $a, 'approved');
        approvalEvent($conn, (int)$a['id'], 'approved', $label, $comment, $analystId, $userId);
        $subject::approvalChanged($conn, (int)$a['subject_id'], $a, 'approved');
        return ['approved', $a];
    }
    $a = approvalGoToStep($conn, $a, $next, true);
    approvalEvent($conn, (int)$a['id'], 'step_passed', $label . ' -> ' . approvalStepLabel($steps[$next], $next + 1, count($steps)), $comment, $analystId, $userId);
    $subject::approvalChanged($conn, (int)$a['subject_id'], $a, 'step_passed');
    return ['passed', $a];
}

/**
 * Send a returned record back into approval, once corrected: a new round, from the step
 * that returned it - or from the first step when $restart (the module's setting).
 */
function approvalResubmit(PDO $conn, int $approvalId, int $analystId, bool $restart, string $note = ''): array {
    $conn->beginTransaction();
    try {
        $a = approvalLock($conn, $approvalId);
        if ($a['status'] !== 'returned') throw new InvalidArgumentException('It has not been returned for corrections.');
        $steps = approvalSteps($a);
        $from = $restart ? approvalNextStep($steps, 0) : (int)$a['step_no'] - 1;
        if ($from === null) $from = (int)$a['step_no'] - 1;
        $a = approvalGoToStep($conn, $a, $from, true);
        approvalEvent($conn, (int)$a['id'], 'resubmitted', approvalStepLabel($steps[$from], $from + 1, count($steps)), $note, $analystId);
        approvalSubject($a['subject_type'])::approvalChanged($conn, (int)$a['subject_id'], $a, 'resubmitted');
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return $a;
}

/** Take a record out of approval (it goes back to the status it had). A reason is required. */
function approvalWithdraw(PDO $conn, int $approvalId, int $analystId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('Say why it is being withdrawn.');
    $conn->beginTransaction();
    try {
        $a = approvalLock($conn, $approvalId);
        if (!approvalIsOpen($a)) throw new InvalidArgumentException('It is not in approval.');
        $a = approvalFinish($conn, $a, 'withdrawn');
        approvalEvent($conn, (int)$a['id'], 'withdrawn', null, $reason, $analystId);
        approvalSubject($a['subject_type'])::approvalChanged($conn, (int)$a['subject_id'], $a, 'withdrawn');
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return $a;
}

/**
 * Reopen an APPROVED record so what it was approved on can change (slice 6, a module
 * setting decides whether that is locked at all). The approval ends as 'reopened', its
 * signed record stays as the record of what WAS approved, and the record goes back to
 * the status it had before it was sent - to change it, then send it for approval again.
 * A reason is required.
 */
function approvalReopen(PDO $conn, int $approvalId, int $analystId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('Say why it is being reopened.');
    $conn->beginTransaction();
    try {
        $a = approvalLock($conn, $approvalId);
        if ($a['status'] !== 'approved') throw new InvalidArgumentException('Only an approved one can be reopened.');
        $conn->prepare("UPDATE approvals SET status = 'reopened' WHERE id = ?")->execute([(int)$a['id']]);
        $a['status'] = 'reopened';
        approvalEvent($conn, (int)$a['id'], 'reopened', null, $reason, $analystId);
        approvalSubject($a['subject_type'])::approvalChanged($conn, (int)$a['subject_id'], $a, 'reopened');   // back to its old status
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return $a;
}

/**
 * An administrator decides the current step without the votes - for a step that is
 * stuck, or urgent. A reason and a typed name are required; it is recorded as an
 * override sign-off, never as a vote, and then does exactly what the decision would.
 */
function approvalOverride(PDO $conn, int $approvalId, int $adminId, string $decision, string $typedName, string $reason, string $ip): array {
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['approved', 'rejected'], true)) throw new InvalidArgumentException('Choose approve or reject.');
    if (trim($reason) === '') throw new InvalidArgumentException('Give a reason for overriding.');
    if (trim($typedName) === '') throw new InvalidArgumentException('Type your name to sign it off.');
    $conn->beginTransaction();
    try {
        $a = approvalLock($conn, $approvalId);
        if ($a['status'] !== 'pending') throw new InvalidArgumentException('It is not waiting for a decision.');
        $steps = approvalSteps($a);
        $no = (int)$a['step_no'];
        // TRAP: an override row would collide with the admin's own vote in this round on the
        // unique key - so the override is recorded against no analyst (analyst_id NULL), and
        // who did it is in approval_events.
        $conn->prepare('INSERT INTO approval_signoffs (approval_id, round, step_no, step_name, analyst_id, user_id, decision, typed_name,
                                                       comment, ip_address, is_override, decided_datetime)
                        VALUES (?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, 1, UTC_TIMESTAMP())')
             ->execute([$approvalId, (int)$a['round'], $no, mb_substr((string)($steps[$no - 1]['name'] ?? ''), 0, 100), $decision,
                        mb_substr(trim($typedName), 0, 150), trim($reason), mb_substr($ip, 0, 45) ?: null]);
        approvalEvent($conn, (int)$a['id'], 'override', approvalStepLabel($steps[$no - 1] ?? [], $no, count($steps)) . ': ' . $decision, trim($reason), $adminId);
        [$result, $a] = approvalApplyDecision($conn, $a, $decision, trim($reason), $adminId, 0);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    return ['result' => $result, 'approval' => $a];
}

/** Every sign-off on an approval, oldest first. */
function approvalSignoffs(PDO $conn, int $approvalId): array {
    $st = $conn->prepare(
        "SELECT s.*, a.full_name AS analyst_name,
                COALESCE(NULLIF(u.display_name, ''), NULLIF(u.username, ''), u.email) AS user_name
           FROM approval_signoffs s
           LEFT JOIN analysts a ON a.id = s.analyst_id
           LEFT JOIN users u ON u.id = s.user_id
          WHERE s.approval_id = ? ORDER BY s.decided_datetime, s.id"
    );
    $st->execute([$approvalId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** What happened to an approval, oldest first. */
function approvalEvents(PDO $conn, int $approvalId): array {
    $st = $conn->prepare(
        "SELECT e.*, a.full_name AS analyst_name,
                COALESCE(NULLIF(u.display_name, ''), NULLIF(u.username, ''), u.email) AS user_name
           FROM approval_events e
           LEFT JOIN analysts a ON a.id = e.analyst_id
           LEFT JOIN users u ON u.id = e.user_id
          WHERE e.approval_id = ? ORDER BY e.created_datetime, e.id"
    );
    $st->execute([$approvalId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Everything about a record's approval for its page: the approval, each step's state,
 * who it is waiting on (with names), the sign-offs and the history.
 */
function approvalView(PDO $conn, string $type, int $subjectId): ?array {
    $a = approvalLatest($conn, $type, $subjectId);
    if (!$a) return null;
    $steps = approvalSteps($a);
    $no = (int)$a['step_no'];
    $out = [];
    foreach ($steps as $i => $s) {
        $state = !empty($s['skipped']) ? 'skipped'
            : ($a['status'] === 'approved' || $i + 1 < $no ? 'passed'
            : ($i + 1 === $no ? ($a['status'] === 'pending' ? 'current' : $a['status']) : 'waiting'));
        $out[] = ['no' => $i + 1, 'name' => (string)($s['name'] ?? ''), 'who' => (string)($s['who'] ?? ''),
                  'state' => $state, 'skip_detail' => $s['skip_detail'] ?? null];
    }
    $pr = approvalProgress($conn, $a);
    $names = [];
    if ($pr['waiting_on']) {
        $in = implode(',', array_map('intval', $pr['waiting_on']));
        $names = $conn->query("SELECT full_name FROM analysts WHERE id IN ($in) ORDER BY full_name")->fetchAll(PDO::FETCH_COLUMN);
    }
    if ($pr['waiting_on_users']) {
        $in = implode(',', array_map('intval', $pr['waiting_on_users']));
        $names = array_merge($names, $conn->query("SELECT COALESCE(NULLIF(display_name, ''), NULLIF(username, ''), email) FROM users WHERE id IN ($in) ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    }
    return [
        'id' => (int)$a['id'], 'status' => $a['status'], 'chain' => $a['chain_name'], 'round' => (int)$a['round'],
        'step_no' => $no, 'steps' => $out, 'mode' => $pr['mode'],
        'approvals' => $pr['approvals'], 'rejections' => $pr['rejections'],
        'approvals_required' => $pr['approvals_required'], 'rejections_required' => $pr['rejections_required'],
        'waiting_on' => $pr['waiting_on'], 'waiting_on_users' => $pr['waiting_on_users'], 'waiting_on_names' => $names,
        'stuck' => $pr['stuck'], 'stuck_reason' => $pr['stuck_reason'],
        'started' => $a['started_datetime'], 'finished' => $a['finished_datetime'], 'step_since' => $a['step_datetime'],
        'signoffs' => approvalSignoffs($conn, (int)$a['id']), 'events' => approvalEvents($conn, (int)$a['id']),
    ];
}

/**
 * Everything waiting on this analyst now - one list each module feeds (decision 4).
 * Named-person steps by index; team steps checked member by member (asked now, never
 * stored). Each row: subject_type, subject_id, approval_id, step label, since.
 *
 * @param int $userId  a person in the portal instead (manager and owner steps)
 */
function approvalWaitingFor(PDO $conn, int $analystId, int $userId = 0): array {
    if (!approvalsReady($conn)) return [];
    if ($userId > 0) {
        $rows = $conn->query("SELECT * FROM approvals WHERE status = 'pending' AND approver_kind IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $st = $conn->prepare(
            "SELECT * FROM approvals WHERE status = 'pending' AND approver_kind IS NULL
                AND (approver_id = ? OR team_id IN (SELECT team_id FROM analyst_teams WHERE analyst_id = ?))"
        );
        $st->execute([$analystId, $analystId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $out = [];
    foreach ($rows as $a) {
        if (!approvalMayDecide($conn, $a, $analystId, $userId)) continue;
        $subject = approvalSubject($a['subject_type']);
        $ctx = $subject::approvalContext($conn, (int)$a['subject_id']);
        if (!$ctx) continue;
        $steps = approvalSteps($a);
        $no = (int)$a['step_no'];
        $out[] = ['subject_type' => $a['subject_type'], 'subject_id' => (int)$a['subject_id'], 'approval_id' => (int)$a['id'],
                  'title' => $ctx['title'], 'number' => $ctx['number'] ?? null, 'url' => $ctx['url'] ?? null,
                  'step' => approvalStepLabel($steps[$no - 1] ?? [], $no, count($steps)), 'since' => $a['step_datetime']];
    }
    usort($out, fn($x, $y) => strcmp((string)$x['since'], (string)$y['since']));
    return $out;
}

/** Remove every approval of a record (the record is being deleted for good). */
function approvalDeleteFor(PDO $conn, string $type, int $subjectId): void {
    if (!approvalsReady($conn)) return;
    $conn->prepare('DELETE FROM approvals WHERE subject_type = ? AND subject_id = ?')->execute([$type, $subjectId]);
}
