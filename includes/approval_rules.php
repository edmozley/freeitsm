<?php
/**
 * The approval RULES, shared by every module that has approvals (7.0.0).
 *
 * Catalogue requests had the only approval engine (includes/catalogue_approvals.php,
 * catalogue_approval_steps.php, catalogue_approval_people.php). Purchase orders need
 * the same rules, so the rules themselves live here and both call them:
 *
 *   - "Only when": a step's condition, checked against a plain list of field => value,
 *     so a form gives its answers and a PO gives its total, category, cost centre...;
 *   - a named person, or a team with N approvals and M rejections;
 *   - who may vote in a team, asked at every vote (a leaver cannot, a joiner can);
 *   - when votes can no longer reach a decision (Stuck);
 *   - a cost centre's (or an access service's) owner and deputy, deputy as an equal or
 *     only as cover;
 *   - an analyst is the same person as a portal account when they share an email.
 *
 * WHERE an approval stands (the current step, votes, history) is NOT here: catalogue
 * requests keep it on form_submissions, other modules in the generic approval_* tables
 * (includes/approvals.php).
 *
 * 🔑 Decided by Ed on 19 Dec 2026 (wiki Purchase-Orders-Design, "Stage 2 - how approvals
 * are built"): "share the rules, own record". TRAP: a rule added to one module's
 * approvals and not here makes the two drift apart - the risk that decision was taken
 * to avoid. Add the rule here, and call it from both.
 *
 * Every function behaves exactly as the catalogue code it came from did; the catalogue
 * functions now call these (tests/catalogue-approval-*.php prove the catalogue side
 * unchanged).
 *
 * @wiki Purchase-Orders-Approvals-Developer-Guide
 */

require_once __DIR__ . '/form_logic.php';

/** The operators a condition may use - formLogicTestRule()'s. */
const APPROVAL_CONDITION_OPS = ['equals', 'not_equals', 'contains', 'is_empty', 'is_not_empty',
                                'greater_than', 'less_than', 'is_after', 'is_before'];

/**
 * Tidy a step's "Only when": all or any of up to ten rules, each a field (by label),
 * an operator and a value - and, for an amount, the currency it is in (7.0.0). No
 * rules = always.
 *
 * @param mixed $when  the condition as sent or stored
 * @param string $what  "Step 2", for the message
 * @param callable $fail  reports a problem (throws when saving)
 */
function approvalNormaliseWhen($when, string $what, callable $fail): ?array {
    if (!is_array($when) || empty($when['rules']) || !is_array($when['rules'])) return null;
    $rules = [];
    foreach (array_slice($when['rules'], 0, 10) as $r) {
        if (!is_array($r)) continue;
        $q = trim((string)($r['question'] ?? ''));
        $op = (string)($r['op'] ?? '');
        if ($q === '') { $fail("$what: choose the question its condition looks at."); continue; }
        if (!in_array($op, APPROVAL_CONDITION_OPS, true)) { $fail("$what: choose how its condition compares."); continue; }
        $rule = ['question' => mb_substr($q, 0, 255), 'op' => $op, 'value' => mb_substr(trim((string)($r['value'] ?? '')), 0, 255)];
        // An amount names its currency (decision 7): "over 5,000" means nothing without one.
        // Only kept when sent, so a catalogue condition is stored exactly as before.
        $cur = strtoupper(trim((string)($r['currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $cur)) $rule['currency'] = $cur;
        $rules[] = $rule;
    }
    if (!$rules) return null;
    return ['match' => ($when['match'] ?? 'all') === 'any' ? 'any' : 'all', 'rules' => $rules];
}

/**
 * Does a step apply? Decided once, when the approval starts.
 *
 * TRAP: formLogicTestRule() says "is more than 5000" is FALSE for a blank answer, which
 * would skip a threshold step exactly when the amount is missing. So a rule that cannot
 * be read - its field is not there, a number or date comparison has nothing to compare,
 * or an amount is in another currency than the rule's - makes the whole step apply,
 * whatever the other rules say. Never skip a step on something we could not read.
 *
 * @param ?array $when  the step's condition (null = always)
 * @param array $answers  lower-cased trimmed field label => value (a PO's "currency" too)
 * @param array $labels  lower-cased label => the label as written, for the record
 * @return array{0:bool, 1:string} applies, and the reason for the record ("Order total was 3000")
 */
function approvalConditionApplies(?array $when, array $answers, array $labels = []): array {
    if (!$when || empty($when['rules'])) return [true, ''];
    $results = [];
    $seen = [];
    foreach ($when['rules'] as $r) {
        $key = mb_strtolower(trim((string)$r['question']));
        if (!array_key_exists($key, $answers)) {
            return [true, 'the question "' . $r['question'] . '" is not on the form'];
        }
        if (!empty($r['currency'])) {
            $cur = strtoupper(trim((string)($answers['currency'] ?? '')));
            if ($cur !== $r['currency']) {
                return [true, '"' . ($labels[$key] ?? $r['question']) . '" is in ' . ($cur !== '' ? $cur : 'no currency') . ', not ' . $r['currency']];
            }
        }
        $norm = formLogicNormaliseValue($answers[$key]);
        $scalar = $norm['scalar'];
        $op = (string)$r['op'];
        if (in_array($op, ['greater_than', 'less_than'], true) && !is_numeric($scalar)) {
            return [true, '"' . ($labels[$key] ?? $r['question']) . '" has no number to compare'];
        }
        if (in_array($op, ['is_after', 'is_before'], true) && $scalar === '') {
            return [true, '"' . ($labels[$key] ?? $r['question']) . '" has no date to compare'];
        }
        $results[] = formLogicTestRule(['field' => 1, 'op' => $op, 'value' => $r['value']], [1 => $answers[$key]]);
        $seen[$key] = ($labels[$key] ?? $r['question']) . ' was ' . ($scalar === '' ? 'blank' : $scalar);
    }
    $applies = ($when['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : !in_array(false, $results, true);
    return [$applies, implode(', ', array_values($seen))];
}

/**
 * A named-person or team policy, checked to exist. Null (after $fail) for anything else -
 * the caller handles its own kinds (manager, owners) first.
 *
 * @param array $s  the step (or fallback) as sent
 * @param string $what  "Step 2", for the message
 * @param callable $fail  reports a problem (throws when strict)
 */
function approvalNormalisePersonOrTeam(PDO $conn, array $s, string $what, callable $fail): ?array {
    $who = (string)($s['who'] ?? '');
    if ($who === 'team') {
        $teamId = (int)($s['team_id'] ?? 0);
        $ok = false;
        if ($teamId > 0) {
            $t = $conn->prepare('SELECT 1 FROM teams WHERE id = ? AND is_active = 1');
            $t->execute([$teamId]);
            $ok = (bool)$t->fetchColumn();
        }
        if (!$ok) $fail("$what: choose a team.");
        $a = (int)($s['approvals_required'] ?? 1);
        $r = (int)($s['rejections_required'] ?? 1);
        if ($a < 1 || $a > 20 || $r < 1 || $r > 20) $fail("$what: approvals and rejections needed must be between 1 and 20.");
        return ['who' => 'team', 'approver_id' => null, 'team_id' => $teamId > 0 ? $teamId : null,
                'approvals_required' => max(1, min(20, $a)), 'rejections_required' => max(1, min(20, $r)),
                'exclude_requester' => 1];
    }
    if ($who === 'person') {
        $id = (int)($s['approver_id'] ?? 0);
        $ok = false;
        if ($id > 0) {
            $a = $conn->prepare('SELECT 1 FROM analysts WHERE id = ? AND COALESCE(is_active, 1) = 1');
            $a->execute([$id]);
            $ok = (bool)$a->fetchColumn();
        }
        if (!$ok) $fail("$what: choose a person.");
        return ['who' => 'person', 'approver_id' => $id > 0 ? $id : null, 'team_id' => null,
                'approvals_required' => null, 'rejections_required' => null,
                'exclude_requester' => !empty($s['exclude_requester']) ? 1 : 0];
    }
    $fail("$what: choose who decides.");
    return null;
}

/**
 * Is this analyst the same person as this portal account? The two are separate tables,
 * so they are the same person when they share an email address. Compared ignoring case;
 * an empty address on either side never matches.
 */
function approvalAnalystIsUser(PDO $conn, int $analystId, int $userId): bool {
    if ($analystId <= 0 || $userId <= 0) return false;
    $st = $conn->prepare(
        "SELECT LOWER(TRIM(a.email)) AS ae, LOWER(TRIM(u.email)) AS ue
           FROM analysts a, users u WHERE a.id = ? AND u.id = ?"
    );
    $st->execute([$analystId, $userId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r && (string)$r['ae'] !== '' && $r['ae'] === $r['ue'];
}

/**
 * The active members of an active team, now. The caller removes whoever may not vote
 * (the requester) - asked at every vote, so a leaver cannot vote and a joiner can.
 *
 * @return int[] analysts.id
 */
function approvalTeamMembers(PDO $conn, int $teamId): array {
    if ($teamId <= 0) return [];
    $st = $conn->prepare(
        "SELECT a.id
           FROM analyst_teams at
           JOIN teams t    ON t.id = at.team_id AND t.is_active = 1
           JOIN analysts a ON a.id = at.analyst_id AND COALESCE(a.is_active, 1) = 1
          WHERE at.team_id = ?"
    );
    $st->execute([$teamId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Can a team vote still reach a decision? Stuck when neither the approvals nor the
 * rejections needed can be reached by the votes cast plus everyone still able to vote.
 * A stuck approval is never waved through: an administrator moves or overrides it.
 *
 * @return ?string null, or the reason: no_members (nobody at all) | not_enough_members
 */
function approvalTeamStuck(int $approvals, int $rejections, int $left, int $approvalsNeeded, int $rejectionsNeeded, bool $anyVotes): ?string {
    if ($approvals + $left >= $approvalsNeeded || $rejections + $left >= $rejectionsNeeded) return null;
    return $left === 0 && !$anyVotes ? 'no_members' : 'not_enough_members';
}

/**
 * The owner rules - a cost centre's owner, or an access service's: the owner person, or
 * every current member of the owner people group, never anyone excluded (the requester,
 * the person access is for); and the deputy, deciding as an equal or only as cover
 * (Forms -> Settings -> Approvals - one setting for every module's approvals).
 *
 * @param int[] $exclude  users.id who may never decide (the requester...)
 * @param array $row  owner_user_id, owner_group_id, deputy_user_id
 * @param string $sinceUtc  when the step was reached (Y-m-d H:i:s UTC), for "cover after N days"
 * @return array{owners:int[], deputy:?int, deputy_decides:bool, decide:int[], reason:?string}
 */
function approvalOwnerPeople(PDO $conn, array $exclude, array $row, string $sinceUtc): array {
    $exclude = array_values(array_filter(array_map('intval', $exclude)));
    $active = function (?int $id) use ($conn, $exclude): bool {
        if (!$id || in_array($id, $exclude, true)) return false;
        $st = $conn->prepare('SELECT 1 FROM users WHERE id = ? AND is_active = 1');
        $st->execute([$id]);
        return (bool)$st->fetchColumn();
    };

    $owners = [];
    if (!empty($row['owner_user_id'])) {
        if ($active((int)$row['owner_user_id'])) $owners[] = (int)$row['owner_user_id'];
    } elseif (!empty($row['owner_group_id'])) {
        // A people group: any current member who is a person decides for it. Staff
        // members of the group decide with their person record, if they have one.
        $st = $conn->prepare(
            "SELECT m.member_id FROM knowledge_user_group_members m
               JOIN knowledge_user_groups g ON g.id = m.group_id AND g.is_active = 1
               JOIN users u ON u.id = m.member_id AND u.is_active = 1
              WHERE m.group_id = ? AND m.member_type = 'user'
                AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())"
        );
        $st->execute([(int)$row['owner_group_id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!in_array((int)$id, $exclude, true)) $owners[] = (int)$id;
        }
    }
    $owners = array_values(array_unique($owners));
    $deputy = (int)($row['deputy_user_id'] ?? 0);
    $deputy = ($active($deputy) && !in_array($deputy, $owners, true)) ? $deputy : null;

    $deputyDecides = false;
    if ($deputy !== null) {
        $opt = approvalDeputyOptions($conn);
        if ($opt['deputy_mode'] === 'any' || !$owners) {
            $deputyDecides = true;   // equals - or cover, and nobody else can (incl. the owner made the request)
        } else {
            // Cover: every owner who could decide is away...
            $in = implode(',', array_map('intval', $owners));
            $here = (int)$conn->query("SELECT COUNT(*) FROM users WHERE id IN ($in)
                                         AND (approvals_away_until IS NULL OR approvals_away_until < CURDATE())")->fetchColumn();
            if ($here === 0) $deputyDecides = true;
            // ...or the step has waited the chosen number of days.
            if (!$deputyDecides && $opt['deputy_days'] > 0) {
                if ($sinceUtc !== '' && strtotime($sinceUtc . ' UTC') <= time() - $opt['deputy_days'] * 86400) $deputyDecides = true;
            }
        }
    }
    $decide = array_values(array_unique(array_merge($owners, $deputyDecides ? [$deputy] : [])));
    return ['owners' => $owners, 'deputy' => $deputy, 'deputy_decides' => $deputyDecides,
            'decide' => $decide, 'reason' => $decide ? null : 'no_owner'];
}

/**
 * The deputy settings (Forms -> Settings -> Approvals) - read here so every module's
 * owner steps follow the same choice.
 *
 * @return array{deputy_mode:string, deputy_days:int}
 */
function approvalDeputyOptions(PDO $conn): array {
    $get = function (string $key, string $default) use ($conn): string {
        try {
            $st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return ($v === false || $v === null || $v === '') ? $default : (string)$v;
        } catch (Throwable $e) {
            return $default;
        }
    };
    return [
        'deputy_mode' => $get('forms_approval_deputy_mode', 'any') === 'cover' ? 'cover' : 'any',
        'deputy_days' => max(0, min(60, (int)$get('forms_approval_deputy_days', '0'))),
    ];
}
