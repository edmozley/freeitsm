<?php
/**
 * Access reviews (Access-Module-Design, stage 2) - the rules, once.
 *
 * Every so often each access service's owner confirms who still needs it. A REVIEW (a
 * "campaign") covers one or more services by a due date; each service in it is an ITEM with
 * one reviewer; each person who had the access when it started is a DECISION row, pending
 * until the reviewer chooses Keep or Remove.
 *
 * The record is the point. A decision row is written once - pending -> keep | remove - and
 * never changed after (every UPDATE here is "... WHERE decision = 'pending'"), with who
 * decided, when, why, and the flags the reviewer saw. It keeps the person's name, so it
 * outlives them.
 *
 * Two honesty rules (D5 on the design):
 *   - an item says how far its list can be trusted: 'directory' when a group is compared with
 *     Entra after each import, 'record' when FreeITSM's record is all there is;
 *   - Remove is a real removal - AccessServicesService::remove(), the same path as the owner's
 *     own Remove - and an item is not done until every removal it asked for has happened.
 *
 * Settings (Access -> Settings -> Reviews) are system_settings rows access_review_*; see
 * AccessReviewsService::DEFAULTS. Nothing starts by itself until 'access_reviews_enabled'.
 *
 * @wiki Access-Module-Design
 */
require_once __DIR__ . '/access_services.php';
require_once __DIR__ . '/access_portal.php';
require_once __DIR__ . '/../rbac.php';

class AccessReviewsService
{
    /**
     * Every setting, and the value an install has until someone saves another.
     * TRAP: 'access_reviews_enabled' is off - an upgraded install must not email every owner
     * the morning after; reviews can still be started by hand while it is off.
     */
    public const DEFAULTS = [
        'access_reviews_enabled'        => '0',        // start reviews for due services by themselves
        'access_review_schedule_mode'   => 'service',  // service (each its own) | all (one for every service)
        'access_review_all_months'      => '3',        // when 'all'
        'access_review_days'            => '14',       // days to complete a review
        'access_review_remind_before'   => '3',        // days before the due date (0 = no reminder)
        'access_review_chase_every'     => '7',        // days between chases once overdue (0 = never)
        'access_review_manager'         => '0',        // tell the reviewer's manager when overdue
        'access_review_manager_days'    => '7',
        'access_review_keep_all'        => '0',        // allow a "Keep everyone" button (answer 3)
        'access_review_removal'         => 'direct',   // direct (the review is the approval) | giveup (answer 6)
        'access_review_fallback'        => '{}',       // JSON {tenant_id: user_id} - the named fallback per company
        'access_review_reason_keep'     => '0',        // a reason is needed to keep, too
        'access_review_analysts_decide' => '0',        // Access managers may decide in the module (answer 7)
        'access_review_rules'           => '["owner","deputy","owner_group","fallback","managers"]',
        // Stage 3: sensitivity. A high-sensitivity service is privileged access.
        'access_new_sensitivity'        => 'medium',   // a new service starts at this (answer 8)
        'access_high_reason_keep'       => '1',        // high: a reason is always needed to keep someone
        'access_high_no_keep_all'       => '1',        // high: never offer Keep everyone
        // Stage 4: access for a limited time.
        'access_expiry_remind_days'     => '7',        // remind this many days before access ends (0 = no reminder)
        'access_expiry_tell_person'     => '1',        // the reminder goes to the person as well as the owner
    ];

    public const SENSITIVITIES = ['low', 'medium', 'high'];

    /** The rules a reviewer can come from, in the order they are tried by default (answer 5). */
    public const RULES = ['owner', 'deputy', 'owner_group', 'fallback', 'managers'];

    /** A service's sensitivity: low | medium | high. 'medium' before Database Verification adds the column. */
    public static function sensitivityOf(PDO $conn, int $serviceId): string
    {
        try {
            $s = $conn->prepare('SELECT sensitivity FROM access_services WHERE id = ?');
            $s->execute([$serviceId]);
            $v = (string)$s->fetchColumn();
            return in_array($v, self::SENSITIVITIES, true) ? $v : 'medium';
        } catch (Throwable $e) { return 'medium'; }
    }

    /** Is a reason needed to keep someone on this service? Always for high, when the setting says so. */
    public static function reasonKeepNeeded(array $settings, string $sensitivity): bool
    {
        return $settings['access_review_reason_keep'] === '1' || ($sensitivity === 'high' && $settings['access_high_reason_keep'] === '1');
    }

    /** May Keep everyone be used on this service? Never on high, when the setting says so. */
    public static function keepAllAllowed(array $settings, string $sensitivity): bool
    {
        return $settings['access_review_keep_all'] === '1' && !($sensitivity === 'high' && $settings['access_high_no_keep_all'] === '1');
    }

    public static function ready(PDO $conn): bool
    {
        static $r = [];
        $k = spl_object_id($conn);
        if (!isset($r[$k])) {
            try {
                $conn->query('SELECT review_months FROM access_services LIMIT 0');
                $conn->query('SELECT 1 FROM access_review_decisions LIMIT 0');
                $r[$k] = AccessServicesService::ready($conn);
            } catch (Throwable $e) { $r[$k] = false; }
        }
        return $r[$k];
    }

    // ── Settings ──────────────────────────────────────────────────────────

    /** @return array<string,string> every setting, saved value or default */
    public static function settings(PDO $conn): array
    {
        $out = self::DEFAULTS;
        try {
            $in = implode(',', array_fill(0, count($out), '?'));
            $s = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
            $s->execute(array_keys($out));
            foreach ($s->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) $out[$k] = (string)$v;
        } catch (Throwable $e) { /* defaults */ }
        return $out;
    }

    /** The reviewer rules in force: the saved order, only known rules, never empty. */
    public static function rules(array $settings): array
    {
        $r = json_decode($settings['access_review_rules'] ?? '', true);
        $r = is_array($r) ? array_values(array_intersect($r, self::RULES)) : [];
        return $r ?: self::RULES;
    }

    /**
     * Save settings from the Settings tab. Only known keys, each checked; every change is
     * logged in system_logs (who, old and new) - the design's "settings changes are recorded".
     */
    public static function saveSettings(PDO $conn, array $in, int $analystId): void
    {
        $old = self::settings($conn);
        $clean = [];
        $flag = fn($v) => !empty($v) && $v !== '0' ? '1' : '0';
        $int = fn($v, $min, $max) => (string)max($min, min($max, (int)$v));
        foreach ($in as $k => $v) {
            switch ($k) {
                case 'access_reviews_enabled': case 'access_review_manager': case 'access_review_keep_all':
                case 'access_review_reason_keep': case 'access_review_analysts_decide':
                case 'access_high_reason_keep': case 'access_high_no_keep_all': case 'access_expiry_tell_person':
                    $clean[$k] = $flag($v); break;
                case 'access_new_sensitivity': $clean[$k] = in_array($v, self::SENSITIVITIES, true) ? $v : 'medium'; break;
                case 'access_review_schedule_mode': $clean[$k] = $v === 'all' ? 'all' : 'service'; break;
                case 'access_review_removal':       $clean[$k] = $v === 'giveup' ? 'giveup' : 'direct'; break;
                case 'access_review_all_months':    $clean[$k] = $int($v, 1, 36); break;
                case 'access_review_days':          $clean[$k] = $int($v, 1, 365); break;
                case 'access_review_remind_before': $clean[$k] = $int($v, 0, 60); break;
                case 'access_review_chase_every':   $clean[$k] = $int($v, 0, 60); break;
                case 'access_review_manager_days':  $clean[$k] = $int($v, 1, 365); break;
                case 'access_expiry_remind_days':   $clean[$k] = $int($v, 0, 90); break;
                case 'access_review_fallback':
                    $map = [];
                    foreach ((array)(is_string($v) ? json_decode($v, true) : $v) as $tid => $uid) {
                        if ((int)$tid > 0 && (int)$uid > 0) $map[(int)$tid] = (int)$uid;
                    }
                    $clean[$k] = json_encode((object)$map); break;
                case 'access_review_rules':
                    $r = array_values(array_unique(array_intersect((array)(is_string($v) ? json_decode($v, true) : $v), self::RULES)));
                    $clean[$k] = json_encode($r ?: self::RULES); break;
            }
        }
        $up = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $changed = [];
        foreach ($clean as $k => $v) {
            $up->execute([$k, $v]);
            if (($old[$k] ?? null) !== $v) $changed[$k] = ['from' => $old[$k] ?? null, 'to' => $v];
        }
        if ($changed) {
            try {
                $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('access_review_settings', ?, ?, UTC_TIMESTAMP())")
                     ->execute([$analystId, json_encode($changed)]);
            } catch (Throwable $e) { error_log('access review settings log: ' . $e->getMessage()); }
            // ...and the Access audit trail, shown under Access -> Settings -> History. The
            // fallback reviewers are stored as ids; the trail names them, so it still reads
            // after an account is gone.
            $rows = [];
            foreach ($changed as $k => $c) {
                $rows[] = $k === 'access_review_fallback'
                    ? [$k, self::fallbackNames($conn, $c['from']), self::fallbackNames($conn, $c['to'])]
                    : [$k, $c['from'], $c['to']];
            }
            AccessServicesService::audit($conn, null, null, $analystId, 'ui', $rows);
        }
    }

    /** "Company: Person, ..." for a fallback JSON value. */
    private static function fallbackNames(PDO $conn, ?string $json): ?string
    {
        $m = json_decode((string)$json, true);
        if (!is_array($m) || !$m) return null;
        $out = [];
        foreach ($m as $tenant => $uid) {
            $s = $conn->prepare('SELECT COALESCE(NULLIF(u.display_name, \'\'), u.email), t.name FROM users u LEFT JOIN tenants t ON t.id = ? WHERE u.id = ?');
            $s->execute([(int)$tenant, (int)$uid]);
            [$who, $co] = $s->fetch(PDO::FETCH_NUM) ?: ['#' . (int)$uid, null];
            $out[] = ($co ? $co . ': ' : '') . $who;
        }
        return implode(', ', $out);
    }

    // ── Who reviews ───────────────────────────────────────────────────────

    /**
     * The reviewer for one service: the first rule, in the saved order, that gives somebody
     * who can act. Returns [kind, user_id, group_id, rule].
     *   owner / deputy: an active portal user; owner_group: an active people group;
     *   fallback: the named person for the service's company; managers: the Access managers
     *   (analysts) - always last, so an item is never left with nobody.
     */
    public static function reviewerFor(PDO $conn, array $svc, array $settings): array
    {
        $active = function (?int $uid) use ($conn): bool {
            if (!$uid) return false;
            $s = $conn->prepare('SELECT 1 FROM users WHERE id = ? AND is_active = 1');
            $s->execute([$uid]);
            return (bool)$s->fetchColumn();
        };
        $fallback = json_decode($settings['access_review_fallback'] ?? '{}', true) ?: [];
        foreach (self::rules($settings) as $rule) {
            switch ($rule) {
                case 'owner':
                    if ($active((int)$svc['owner_user_id'] ?: null)) return ['user', (int)$svc['owner_user_id'], null, 'owner'];
                    break;
                case 'deputy':
                    if ($active((int)$svc['deputy_user_id'] ?: null)) return ['user', (int)$svc['deputy_user_id'], null, 'deputy'];
                    break;
                case 'owner_group':
                    if (!empty($svc['owner_group_id'])) {
                        try {
                            $g = $conn->prepare('SELECT 1 FROM knowledge_user_groups WHERE id = ? AND is_active = 1');
                            $g->execute([(int)$svc['owner_group_id']]);
                            if ($g->fetchColumn()) return ['group', null, (int)$svc['owner_group_id'], 'owner_group'];
                        } catch (Throwable $e) { /* no people groups */ }
                    }
                    break;
                case 'fallback':
                    $uid = (int)($fallback[(int)$svc['tenant_id']] ?? 0);
                    if ($active($uid ?: null)) return ['user', $uid, null, 'fallback'];
                    break;
                case 'managers':
                    return ['managers', null, null, 'managers'];
            }
        }
        return ['managers', null, null, 'managers'];
    }

    /** Is this service's list checked against the directory, or is FreeITSM's record all there is? */
    public static function trustFor(PDO $conn, int $serviceId): string
    {
        $s = $conn->prepare("SELECT COUNT(*) AS n, SUM(method IN ('entra', 'ldap') AND directory_group_id IS NOT NULL) AS dir FROM access_service_groups WHERE service_id = ?");
        $s->execute([$serviceId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return ((int)$r['n'] > 0 && (int)$r['n'] === (int)$r['dir']) ? 'directory' : 'record';
    }

    // ── Starting a review ─────────────────────────────────────────────────

    /** Services due a review by their schedule (active, not 0 months, no open item, last one long enough ago). */
    public static function dueServiceIds(PDO $conn, array $settings): array
    {
        $all = $settings['access_review_schedule_mode'] === 'all';
        $months = (int)$settings['access_review_all_months'];
        $rows = $conn->query("SELECT s.id, s.review_months,
                                     (SELECT MAX(c.started_datetime) FROM access_review_items i JOIN access_review_campaigns c ON c.id = i.campaign_id WHERE i.service_id = s.id) AS last_started,
                                     (SELECT COUNT(*) FROM access_review_items i WHERE i.service_id = s.id AND i.state = 'open') AS open_items
                                FROM access_services s WHERE s.is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
        $due = [];
        foreach ($rows as $r) {
            $m = $all ? $months : (int)$r['review_months'];
            if ($m <= 0 || (int)$r['open_items'] > 0) continue;
            if ($r['last_started'] === null || strtotime($r['last_started'] . ' UTC') <= strtotime("-$m months")) $due[] = (int)$r['id'];
        }
        return $due;
    }

    /**
     * Start a review of these services, due in $days days. Each service gets an item and its
     * reviewer; each person who has the access now gets a pending decision row with the flags
     * the reviewer will see. Services with nobody to review are still included (an empty list
     * is a finding too) and finish at once. Returns the new campaign's id.
     */
    public static function start(PDO $conn, array $serviceIds, int $days, ?int $analystId, bool $auto, string $name = ''): int
    {
        if (!self::ready($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first.');
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
        if (!$serviceIds) throw new ServiceError('validation', 'missing_field', 'Choose at least one service to review.');
        $settings = self::settings($conn);
        $days = max(1, min(365, $days));
        $due = gmdate('Y-m-d', strtotime("+$days days"));
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 150) : ($auto ? 'Reviews due ' : 'Review started ') . gmdate('j M Y');

        $conn->beginTransaction();
        try {
            $conn->prepare("INSERT INTO access_review_campaigns (name, due_date, state, is_auto, started_by_analyst_id, started_datetime) VALUES (?, ?, 'open', ?, ?, UTC_TIMESTAMP())")
                 ->execute([$name, $due, $auto ? 1 : 0, $analystId]);
            $cid = (int)$conn->lastInsertId();
            $svcSt = $conn->prepare('SELECT * FROM access_services WHERE id = ? AND is_active = 1');
            $item = $conn->prepare("INSERT INTO access_review_items (campaign_id, service_id, reviewer_kind, reviewer_user_id, reviewer_group_id, reviewer_rule, trust, state)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, 'open')");
            $grants = $conn->prepare("SELECT g.id, g.user_id, g.source, g.granted_datetime, u.display_name, u.is_active
                                        FROM access_grants g JOIN users u ON u.id = g.user_id
                                       WHERE g.service_id = ? AND g.state = 'active'");
            $dec = $conn->prepare("INSERT INTO access_review_decisions (item_id, campaign_id, service_id, grant_id, user_id, person_name, flags, source_at_review, decision)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
            foreach ($serviceIds as $sid) {
                $svcSt->execute([$sid]);
                $svc = $svcSt->fetch(PDO::FETCH_ASSOC);
                if (!$svc) continue;
                [$kind, $uid, $gid, $rule] = self::reviewerFor($conn, $svc, $settings);
                $item->execute([$cid, $sid, $kind, $uid, $gid, $rule, self::trustFor($conn, $sid)]);
                $iid = (int)$conn->lastInsertId();
                $grants->execute([$sid]);
                foreach ($grants->fetchAll(PDO::FETCH_ASSOC) as $g) {
                    $flags = self::flagsFor($conn, $g, $uid);
                    $dec->execute([$iid, $cid, $sid, (int)$g['id'], (int)$g['user_id'], $g['display_name'], implode(',', $flags) ?: null, $g['source']]);
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        // An item with nobody to review is finished as it starts.
        foreach ($conn->query("SELECT id FROM access_review_items WHERE campaign_id = $cid")->fetchAll(PDO::FETCH_COLUMN) as $iid) self::settleItem($conn, (int)$iid);
        return $cid;
    }

    /**
     * What the reviewer is told about a person, worked out when the review starts:
     *   left - no longer active; moved - department or manager changed since the access was
     *   given (users' history); never - no earlier review decided on this access; directory -
     *   found in the directory, FreeITSM did not add them; self - it is the reviewer's own access.
     */
    private static function flagsFor(PDO $conn, array $g, ?int $reviewerUserId): array
    {
        $f = [];
        if ((int)$g['is_active'] !== 1) $f[] = 'left';
        if (!empty($g['granted_datetime'])) {
            try {
                $m = $conn->prepare("SELECT 1 FROM user_audit WHERE user_id = ? AND field_name IN ('department', 'manager_id') AND created_datetime > ? LIMIT 1");
                $m->execute([(int)$g['user_id'], $g['granted_datetime']]);
                if ($m->fetchColumn()) $f[] = 'moved';
            } catch (Throwable $e) { /* no history */ }
        }
        $p = $conn->prepare("SELECT 1 FROM access_review_decisions WHERE grant_id = ? AND decision <> 'pending' LIMIT 1");
        $p->execute([(int)$g['id']]);
        if (!$p->fetchColumn()) $f[] = 'never';
        if ($g['source'] === 'directory') $f[] = 'directory';
        if ($reviewerUserId && (int)$g['user_id'] === $reviewerUserId) $f[] = 'self';
        return $f;
    }

    // ── Who may decide ────────────────────────────────────────────────────

    /** Can this portal user decide on this item? Its reviewer, or anyone who answers for the service. */
    public static function userMayDecide(PDO $conn, array $item, int $userId): bool
    {
        if ($item['state'] !== 'open') return false;
        if ($item['reviewer_kind'] === 'user' && (int)$item['reviewer_user_id'] === $userId) return true;
        return AccessPortal::owns($conn, $userId, (int)$item['service_id']);
    }

    /** Can this analyst decide? An Access manager, when the setting allows - or always for a reviewer's own access. */
    public static function analystMayDecide(PDO $conn, array $settings, int $analystId, bool $selfRow): bool
    {
        if (!analystHasCapability($conn, $analystId, Cap::ACCESS_SERVICES)) return false;
        return $selfRow || $settings['access_review_analysts_decide'] === '1';
    }

    // ── Deciding ──────────────────────────────────────────────────────────

    /**
     * Keep or remove one person. $by = ['user' => id] or ['analyst' => id].
     * TRAP: written once - the UPDATE is guarded by decision = 'pending', so a second click,
     * a race or a replay can never change a decision on the record.
     */
    public static function decide(PDO $conn, int $decisionId, string $decision, string $reason, array $by, bool $viaKeepAll = false): array
    {
        $settings = self::settings($conn);
        $d = self::decisionRow($conn, $decisionId);
        if (!$d) throw new ServiceError('not_found', 'not_found', 'That review entry was not found.');
        $item = self::itemRow($conn, (int)$d['item_id']);
        $self = in_array('self', explode(',', (string)$d['flags']), true);
        if (isset($by['user'])) {
            if (!self::userMayDecide($conn, $item, (int)$by['user'])) throw new ServiceError('forbidden', 'forbidden', 'You cannot decide this review.');
            if ($self || (int)$d['user_id'] === (int)$by['user']) throw new ServiceError('forbidden', 'own_access', 'Somebody else decides on your own access.');
        } elseif (isset($by['analyst'])) {
            if ($item['state'] !== 'open' || !self::analystMayDecide($conn, $settings, (int)$by['analyst'], $self)) throw new ServiceError('forbidden', 'forbidden', 'You cannot decide this review.');
        } else {
            throw new ServiceError('forbidden', 'forbidden', 'Nobody to decide.');
        }
        if (!in_array($decision, ['keep', 'remove'], true)) throw new ServiceError('validation', 'invalid_field', 'Keep or Remove.');
        $reason = mb_substr(trim($reason), 0, 500);
        if ($decision === 'remove' && $reason === '') throw new ServiceError('validation', 'missing_field', 'Say why the access is being removed.');
        if ($decision === 'keep' && $reason === '' && !$viaKeepAll && self::reasonKeepNeeded($settings, self::sensitivityOf($conn, (int)$d['service_id']))) {
            throw new ServiceError('validation', 'missing_field', 'Say why they still need the access.');
        }
        // Keep at least N: a removal that would break it is held for the owner (carryOutRemoval);
        // with no owner to hold it for, it is refused before anything is written.
        if ($decision === 'remove') {
            $svc = self::serviceRow($conn, (int)$d['service_id']);
            if ($svc && empty($svc['owner_user_id']) && AccessPortal::belowMinimum($conn, $svc)) {
                throw new ServiceError('conflict', 'min_members', 'This would leave fewer than ' . (int)$svc['min_members'] . ' members, the least this service keeps. Add someone first.');
            }
        }

        $st = $conn->prepare("UPDATE access_review_decisions
                                 SET decision = ?, reason = ?, via_keep_all = ?, decided_by_user_id = ?, decided_by_analyst_id = ?, decided_datetime = UTC_TIMESTAMP(),
                                     removal_state = ?
                               WHERE id = ? AND decision = 'pending'");
        $st->execute([$decision, $reason !== '' ? $reason : null, $viaKeepAll ? 1 : 0, $by['user'] ?? null, $by['analyst'] ?? null,
                      $decision === 'remove' ? 'pending' : null, $decisionId]);
        if ($st->rowCount() === 0) throw new ServiceError('conflict', 'already', 'This has already been decided.');

        if ($decision === 'remove') self::carryOutRemoval($conn, $d, $item, $reason, $by, $settings);
        self::settleItem($conn, (int)$d['item_id']);
        return ['ok' => true];
    }

    /**
     * Keep everyone not yet decided (answer 3 - only when the setting allows it; the screen asks
     * for confirmation). Each person still gets their own decision row, marked via_keep_all,
     * so the record never shows one bulk entry. The reviewer's own access is skipped.
     */
    public static function keepAll(PDO $conn, int $itemId, array $by): int
    {
        $settings = self::settings($conn);
        $item = self::itemRow($conn, $itemId);
        if (!$item) throw new ServiceError('not_found', 'not_found', 'That review was not found.');
        if (!self::keepAllAllowed($settings, self::sensitivityOf($conn, (int)$item['service_id']))) {
            throw new ServiceError('forbidden', 'forbidden', 'Keep everyone is not available for this service (Access -> Settings).');
        }
        $rows = $conn->prepare("SELECT id, user_id, flags FROM access_review_decisions WHERE item_id = ? AND decision = 'pending'");
        $rows->execute([$itemId]);
        $n = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array('self', explode(',', (string)$r['flags']), true)) continue;
            if (isset($by['user']) && (int)$r['user_id'] === (int)$by['user']) continue;
            self::decide($conn, (int)$r['id'], 'keep', '', $by, true);
            $n++;
        }
        return $n;
    }

    /**
     * Remove means removed (honesty rule 2). 'direct': AccessServicesService::remove(), source
     * 'review'. 'giveup' and a reviewer who is not the service's owner: a request waiting for
     * the owner, as the portal's own giving-up does. The decision row follows the outcome.
     * TRAP: Keep at least N is checked here too - AccessServicesService::remove() does not
     * check it (only the portal does), so a direct removal that would break it is held for
     * the owner instead, exactly as a give-up that would break it is.
     */
    private static function carryOutRemoval(PDO $conn, array $d, array $item, string $reason, array $by, array $settings): void
    {
        $svc = self::serviceRow($conn, (int)$d['service_id']);
        $byOwner = in_array($item['reviewer_rule'], ['owner', 'deputy', 'owner_group'], true) && isset($by['user']);
        $hold = ($settings['access_review_removal'] === 'giveup' && !$byOwner) || AccessPortal::belowMinimum($conn, $svc);
        if ($hold && !empty($svc['owner_user_id'])) {
            AccessPortal::requestFromReview($conn, $svc, (int)$d['grant_id'], (int)$d['user_id'], (int)($by['user'] ?? $svc['owner_user_id']), 'Access review: ' . $reason);
            $conn->prepare("UPDATE access_review_decisions SET removal_state = 'request' WHERE id = ?")->execute([(int)$d['id']]);
            return;
        }
        try {
            $r = AccessServicesService::remove($conn, (int)$d['grant_id'], ['source' => 'review', 'reason' => 'Access review: ' . $reason,
                'by_user_id' => $by['user'] ?? null, 'by_analyst_id' => $by['analyst'] ?? null]);
            $state = ($r['state'] ?? '') === 'removed' || !empty($r['already']) ? 'done' : (($r['ok'] ?? false) ? 'pending' : 'failed');
        } catch (Throwable $e) {
            error_log('access review removal: ' . $e->getMessage());
            $state = 'failed';
        }
        $conn->prepare("UPDATE access_review_decisions SET removal_state = ? WHERE id = ?")->execute([$state, (int)$d['id']]);
    }

    /**
     * Bring removal states up to date with the grants (a by-hand task done later, a request the
     * owner approved), then finish the item when nothing is pending and every removal is done.
     * TRAP: a failed or unfinished removal keeps the item open - a review must never say
     * "removed" while the person still has the access.
     */
    public static function settleItem(PDO $conn, int $itemId): void
    {
        $conn->prepare("UPDATE access_review_decisions d JOIN access_grants g ON g.id = d.grant_id
                           SET d.removal_state = CASE WHEN g.state = 'removed' THEN 'done' WHEN g.state = 'failed' THEN 'failed' ELSE d.removal_state END
                         WHERE d.item_id = ? AND d.decision = 'remove' AND d.removal_state IN ('pending', 'failed', 'request')")->execute([$itemId]);
        $left = $conn->prepare("SELECT COUNT(*) FROM access_review_decisions WHERE item_id = ? AND (decision = 'pending' OR (decision = 'remove' AND removal_state <> 'done'))");
        $left->execute([$itemId]);
        if ((int)$left->fetchColumn() === 0) {
            $conn->prepare("UPDATE access_review_items SET state = 'done', completed_datetime = UTC_TIMESTAMP() WHERE id = ? AND state = 'open'")->execute([$itemId]);
        }
        // A review is closed when all its items are done.
        $c = $conn->prepare("SELECT campaign_id FROM access_review_items WHERE id = ?");
        $c->execute([$itemId]);
        $cid = (int)$c->fetchColumn();
        if ($cid) {
            $conn->prepare("UPDATE access_review_campaigns SET state = 'closed', closed_datetime = UTC_TIMESTAMP()
                             WHERE id = ? AND state = 'open' AND NOT EXISTS (SELECT 1 FROM access_review_items WHERE campaign_id = ? AND state = 'open')")->execute([$cid, $cid]);
        }
    }

    /** Hand an item to another portal user (an Access manager does this). */
    public static function reassign(PDO $conn, int $itemId, int $userId, int $analystId): void
    {
        $item = self::itemRow($conn, $itemId);
        if (!$item || $item['state'] !== 'open') throw new ServiceError('not_found', 'not_found', 'That review was not found, or it is finished.');
        $u = $conn->prepare('SELECT 1 FROM users WHERE id = ? AND is_active = 1');
        $u->execute([$userId]);
        if (!$u->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose an active person.');
        $conn->prepare("UPDATE access_review_items SET reviewer_kind = 'user', reviewer_user_id = ?, reviewer_group_id = NULL, reviewer_rule = 'reassigned',
                               reassigned_by_analyst_id = ?, notified_datetime = NULL WHERE id = ?")->execute([$userId, $analystId, $itemId]);
        // The new reviewer's own access is theirs to leave to someone else.
        $conn->prepare("UPDATE access_review_decisions SET flags = TRIM(BOTH ',' FROM CONCAT(COALESCE(flags, ''), ',self'))
                         WHERE item_id = ? AND user_id = ? AND decision = 'pending' AND COALESCE(flags, '') NOT LIKE '%self%'")->execute([$itemId, $userId]);
    }

    // ── Reading ───────────────────────────────────────────────────────────

    public static function itemRow(PDO $conn, int $itemId): ?array
    {
        $s = $conn->prepare('SELECT i.*, c.due_date, c.name AS campaign_name, c.state AS campaign_state FROM access_review_items i JOIN access_review_campaigns c ON c.id = i.campaign_id WHERE i.id = ?');
        $s->execute([$itemId]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function serviceRow(PDO $conn, int $id): ?array
    {
        $s = $conn->prepare('SELECT * FROM access_services WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function decisionRow(PDO $conn, int $id): ?array
    {
        $s = $conn->prepare('SELECT * FROM access_review_decisions WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One item for a reviewer's screen: the service, the review, and every person with their flags and decision. */
    public static function loadItem(PDO $conn, int $itemId): ?array
    {
        $item = self::itemRow($conn, $itemId);
        if (!$item) return null;
        $s = $conn->prepare('SELECT s.id, s.name, s.description, s.min_members FROM access_services s WHERE s.id = ?');
        $s->execute([(int)$item['service_id']]);
        $svc = $s->fetch(PDO::FETCH_ASSOC) ?: ['id' => (int)$item['service_id'], 'name' => '?'];
        $d = $conn->prepare("SELECT d.*, g.granted_datetime, u.email,
                                    COALESCE(ub.display_name, ab.full_name) AS decided_by_name
                               FROM access_review_decisions d
                          LEFT JOIN access_grants g ON g.id = d.grant_id
                          LEFT JOIN users u ON u.id = d.user_id
                          LEFT JOIN users ub ON ub.id = d.decided_by_user_id
                          LEFT JOIN analysts ab ON ab.id = d.decided_by_analyst_id
                              WHERE d.item_id = ?
                           ORDER BY (d.decision = 'pending') DESC, (d.flags IS NOT NULL) DESC, d.person_name");
        $d->execute([$itemId]);
        $rows = array_map(function ($r) {
            return [
                'id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'name' => $r['person_name'], 'email' => $r['email'], 'since' => $r['granted_datetime'],
                'source' => $r['source_at_review'], 'flags' => $r['flags'] ? explode(',', $r['flags']) : [],
                'decision' => $r['decision'], 'reason' => $r['reason'], 'via_keep_all' => (bool)$r['via_keep_all'],
                'decided_by' => $r['decided_by_name'], 'decided' => $r['decided_datetime'], 'removal_state' => $r['removal_state'],
            ];
        }, $d->fetchAll(PDO::FETCH_ASSOC));
        return ['item' => [
            'id' => (int)$item['id'], 'state' => $item['state'], 'due' => $item['due_date'], 'campaign' => $item['campaign_name'],
            'campaign_id' => (int)$item['campaign_id'],
            'trust' => $item['trust'], 'rule' => $item['reviewer_rule'], 'overdue' => $item['state'] === 'open' && $item['due_date'] < gmdate('Y-m-d'),
            'sensitivity' => self::sensitivityOf($conn, (int)$item['service_id']),
        ], 'service' => $svc, 'people' => $rows];
    }

    /** The items waiting for this portal user (Services I own -> Reviews). */
    public static function myItems(PDO $conn, int $userId): array
    {
        if (!self::ready($conn)) return [];
        $owned = AccessPortal::ownedServiceIds($conn, $userId);
        $sql = "SELECT i.id, i.state, i.service_id, s.name AS service_name, c.due_date, c.name AS campaign_name,
                       (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id) AS total,
                       (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id AND d.decision = 'pending') AS pending
                  FROM access_review_items i
                  JOIN access_review_campaigns c ON c.id = i.campaign_id
                  JOIN access_services s ON s.id = i.service_id
                 WHERE i.state = 'open' AND ((i.reviewer_kind = 'user' AND i.reviewer_user_id = ?)"
             . ($owned ? ' OR i.service_id IN (' . implode(',', array_map('intval', $owned)) . ')' : '') . ")
              ORDER BY c.due_date, s.name";
        $s = $conn->prepare($sql);
        $s->execute([$userId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Every review, newest first, with progress (Access -> Reviews). */
    public static function campaigns(PDO $conn): array
    {
        return $conn->query("SELECT c.*, a.full_name AS started_by,
                                    (SELECT COUNT(*) FROM access_review_items i WHERE i.campaign_id = c.id) AS items,
                                    (SELECT COUNT(*) FROM access_review_items i WHERE i.campaign_id = c.id AND i.state = 'done') AS items_done,
                                    (SELECT COUNT(*) FROM access_review_decisions d WHERE d.campaign_id = c.id AND d.decision = 'remove') AS removed
                               FROM access_review_campaigns c LEFT JOIN analysts a ON a.id = c.started_by_analyst_id
                           ORDER BY c.started_datetime DESC, c.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** One review's items, for Access -> Reviews -> a review. */
    public static function campaignItems(PDO $conn, int $campaignId): array
    {
        $s = $conn->prepare("SELECT i.*, s.name AS service_name, s.tenant_id, c.due_date,
                                    COALESCE(ru.display_name, rg.name) AS reviewer_name, ru.email AS reviewer_email,
                                    (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id) AS total,
                                    (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id AND d.decision = 'pending') AS pending,
                                    (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id AND d.decision = 'remove') AS removing,
                                    (SELECT COUNT(*) FROM access_review_decisions d WHERE d.item_id = i.id AND d.decision = 'remove' AND d.removal_state <> 'done') AS removals_open
                               FROM access_review_items i
                               JOIN access_review_campaigns c ON c.id = i.campaign_id
                               JOIN access_services s ON s.id = i.service_id
                          LEFT JOIN users ru ON ru.id = i.reviewer_user_id
                          LEFT JOIN knowledge_user_groups rg ON rg.id = i.reviewer_group_id
                              WHERE i.campaign_id = ?
                           ORDER BY (i.state = 'open') DESC, s.name");
        $s->execute([$campaignId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Every decision in a review, as CSV rows for auditors - formula-safe. */
    public static function campaignCsv(PDO $conn, int $campaignId): array
    {
        $s = $conn->prepare("SELECT s.name AS service, d.person_name, u.email, d.flags, d.source_at_review, d.decision, d.reason, d.via_keep_all,
                                    COALESCE(ub.display_name, ab.full_name) AS decided_by, d.decided_datetime, d.removal_state, i.trust
                               FROM access_review_decisions d
                               JOIN access_review_items i ON i.id = d.item_id
                               JOIN access_services s ON s.id = d.service_id
                          LEFT JOIN users u ON u.id = d.user_id
                          LEFT JOIN users ub ON ub.id = d.decided_by_user_id
                          LEFT JOIN analysts ab ON ab.id = d.decided_by_analyst_id
                              WHERE d.campaign_id = ? ORDER BY s.name, d.person_name");
        $s->execute([$campaignId]);
        $safe = fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false ? "'" . $v : $v;   // CSV injection
        $out = [['Service', 'Person', 'Email', 'Flags', 'Access from', 'Decision', 'Reason', 'Kept with Keep everyone', 'Decided by', 'Decided (UTC)', 'Removal', 'List checked against']];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = array_map($safe, [$r['service'], $r['person_name'], $r['email'], $r['flags'], $r['source_at_review'], $r['decision'], $r['reason'],
                                       $r['via_keep_all'] ? 'yes' : '', $r['decided_by'], $r['decided_datetime'], $r['removal_state'],
                                       $r['trust'] === 'directory' ? 'the directory' : "FreeITSM's record only"]);
        }
        return $out;
    }

    // ── The scheduled run (cron/access_reviews.php, daily) ───────────────

    /**
     * Start reviews for services that are due (only when Access -> Settings says so), finish
     * items whose removals have since happened, and send the emails: a review waiting, a
     * reminder before the due date, chasing once overdue, and the reviewer's manager.
     * Each email is claimed before it is sent (the item's *_datetime column) and given back if
     * the send fails, so a failure is retried next run rather than lost - and every send is in
     * the email log under "Access review".
     *
     * @return array{started:int, sent:int, failed:int, no_email:int}
     */
    public static function runScheduled(PDO $conn, bool $dryRun = false): array
    {
        $out = ['started' => 0, 'sent' => 0, 'failed' => 0, 'no_email' => 0];
        if (!self::ready($conn)) return $out;
        $set = self::settings($conn);

        if ($set['access_reviews_enabled'] === '1') {
            $due = self::dueServiceIds($conn, $set);
            if ($due && !$dryRun) { self::start($conn, $due, (int)$set['access_review_days'], null, true); $out['started'] = count($due); }
            elseif ($due) $out['started'] = count($due);
        }
        // TRAP: a dry run writes nothing - Access -> Settings shows it from a GET.
        if (!$dryRun) {
            foreach ($conn->query("SELECT id FROM access_review_items WHERE state = 'open'")->fetchAll(PDO::FETCH_COLUMN) as $iid) self::settleItem($conn, (int)$iid);
        }

        $today = gmdate('Y-m-d');
        $items = $conn->query("SELECT i.*, c.due_date, s.name AS service_name, s.tenant_id
                                 FROM access_review_items i
                                 JOIN access_review_campaigns c ON c.id = i.campaign_id
                                 JOIN access_services s ON s.id = i.service_id
                                WHERE i.state = 'open'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as $it) {
            $daysLeft = (int)floor((strtotime($it['due_date'] . ' UTC') - strtotime($today . ' UTC')) / 86400);
            $kind = null; $col = null;
            if ($it['notified_datetime'] === null) { $kind = 'new'; $col = 'notified_datetime'; }
            elseif ($daysLeft >= 0 && (int)$set['access_review_remind_before'] > 0 && $daysLeft <= (int)$set['access_review_remind_before'] && $it['reminded_datetime'] === null) { $kind = 'remind'; $col = 'reminded_datetime'; }
            elseif ($daysLeft < 0 && (int)$set['access_review_chase_every'] > 0
                    && ($it['chased_datetime'] === null || strtotime($it['chased_datetime'] . ' UTC') <= strtotime('-' . (int)$set['access_review_chase_every'] . ' days'))) { $kind = 'chase'; $col = 'chased_datetime'; }
            if ($kind) self::mailReviewers($conn, $it, $kind, $col, $daysLeft, $dryRun, $out);

            // The reviewer's manager, once, when it is that many days overdue (a person reviewer only).
            if ($set['access_review_manager'] === '1' && $it['reviewer_kind'] === 'user' && $it['manager_notified_datetime'] === null
                && -$daysLeft >= (int)$set['access_review_manager_days']) {
                $m = $conn->prepare('SELECT r.display_name AS reviewer, m.email, m.display_name FROM users r JOIN users m ON m.id = r.manager_id AND m.is_active = 1 WHERE r.id = ?');
                $m->execute([(int)$it['reviewer_user_id']]);
                if ($mgr = $m->fetch(PDO::FETCH_ASSOC)) {
                    self::sendClaimed($conn, (int)$it['id'], 'manager_notified_datetime', [(string)$mgr['email']],
                        self::message('manager', $it, -$daysLeft, (string)$mgr['display_name'], (string)$mgr['reviewer']), $dryRun, $out);
                }
            }
        }
        self::runExpiry($conn, $set, $dryRun, $out);
        return $out;
    }

    /**
     * Access for a limited time (Access-Module-Design stage 4), in the same daily run:
     *   - a reminder to the service's owner (and the person, when the setting says so) the set
     *     number of days before the access ends - claimed on the grant before sending and given
     *     back if every send fails, like the review emails;
     *   - on the day, the access is removed through the normal path (source 'expired').
     * TRAP: Keep at least is not applied - an end date was chosen when the access was given,
     * and quietly keeping it would make the end date a lie. A removal that fails is a failed
     * change on the service, shown like any other. A dry run counts and writes nothing.
     */
    public static function runExpiry(PDO $conn, array $set, bool $dryRun, array &$out): void
    {
        $out['ended'] = 0; $out['ending_reminded'] = 0;
        if (!AccessServicesService::expiryReady($conn)) return;
        $today = gmdate('Y-m-d');
        // 1. Reminders.
        $days = (int)$set['access_expiry_remind_days'];
        if ($days > 0) {
            $rows = $conn->prepare("SELECT g.id, g.expires_at, g.user_id, s.name AS service_name, s.owner_user_id,
                                           COALESCE(NULLIF(u.display_name, ''), u.email) AS person, u.email AS person_email,
                                           o.email AS owner_email, COALESCE(NULLIF(o.display_name, ''), o.email) AS owner_name
                                      FROM access_grants g JOIN access_services s ON s.id = g.service_id JOIN users u ON u.id = g.user_id
                                 LEFT JOIN users o ON o.id = s.owner_user_id AND o.is_active = 1
                                     WHERE g.state = 'active' AND g.expires_at IS NOT NULL AND g.expiry_reminded_datetime IS NULL
                                       AND g.expires_at > ? AND g.expires_at <= ?");
            $rows->execute(["$today 00:00:00", gmdate('Y-m-d', strtotime("+$days days")) . ' 00:00:00']);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $to = [];
                if (!empty($g['owner_email'])) $to[(string)$g['owner_email']] = (string)$g['owner_name'];
                if ($set['access_expiry_tell_person'] === '1' && !empty($g['person_email'])) $to[(string)$g['person_email']] = (string)$g['person'];
                if (!$to) { $out['no_email']++; continue; }
                if ($dryRun) { $out['sent'] += count($to); $out['ending_reminded']++; continue; }
                $claim = $conn->prepare('UPDATE access_grants SET expiry_reminded_datetime = UTC_TIMESTAMP() WHERE id = ? AND expiry_reminded_datetime IS NULL');
                $claim->execute([(int)$g['id']]);
                if ($claim->rowCount() === 0) continue;   // another run got there first
                require_once __DIR__ . '/../self_service_email.php';
                $any = false;
                foreach ($to as $email => $name) {
                    $msg = self::expiryMessage($g, $name, $email === (string)$g['person_email']);
                    $ok = false;
                    try { $ok = ssSendSystemEmail($conn, $email, $msg['subject'], $msg['body'], 'access_expiry'); } catch (Throwable $e) { $ok = false; }
                    $ok ? $out['sent']++ : $out['failed']++;
                    $any = $any || $ok;
                }
                if ($any) $out['ending_reminded']++;
                else $conn->prepare('UPDATE access_grants SET expiry_reminded_datetime = NULL WHERE id = ?')->execute([(int)$g['id']]);
            }
        }
        // 2. Access whose end date has come.
        $due = $conn->prepare("SELECT id, expires_at FROM access_grants WHERE state IN ('active', 'adding') AND expires_at IS NOT NULL AND expires_at <= ?");
        $due->execute(["$today 00:00:00"]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $out['ended']++;
            if ($dryRun) continue;
            try {
                $r = AccessServicesService::remove($conn, (int)$g['id'], ['source' => 'expired',
                    'reason' => 'Access ended on ' . date('j F Y', strtotime(substr((string)$g['expires_at'], 0, 10) . ' UTC')) . ' (its end date).']);
                if (!($r['ok'] ?? false)) $out['failed']++;
            } catch (Throwable $e) {
                error_log('access expiry: ' . $e->getMessage());
                $out['failed']++;
            }
        }
    }

    /** The "access ends soon" email: to the owner, or to the person themselves. */
    private static function expiryMessage(array $g, string $name, bool $toPerson): array
    {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $svc = (string)$g['service_name'];
        $ends = date('j F Y', strtotime(substr((string)$g['expires_at'], 0, 10) . ' UTC'));
        $lead = $toPerson
            ? 'Your access to <strong>' . $h($svc) . '</strong> ends on ' . $h($ends) . '. If you still need it after that, ask its owner to extend it.'
            : 'Access to <strong>' . $h($svc) . '</strong> for ' . $h($g['person']) . ' ends on ' . $h($ends) . '. To keep it longer, extend it under Services I own; otherwise nothing needs doing - it is removed on the day.';
        $link = self::publicBase() . ($toPerson ? '/self-service/my-access.php' : '/self-service/services-i-own.php');
        $body = '<div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #333; line-height: 1.6;">'
              . '<p>' . ($name !== '' ? 'Hello ' . $h($name) . ',' : 'Hello,') . '</p><p>' . $lead . '</p>'
              . '<p><a href="' . $h($link) . '" style="display:inline-block;padding:10px 18px;background:#155e75;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold;">'
              . ($toPerson ? 'My access' : 'Services I own') . '</a></p></div>';
        return ['subject' => "Access ending on $ends: $svc", 'body' => $body];
    }

    /** Email an item's reviewers: the person, everyone in the owning people group, or the Access managers. */
    private static function mailReviewers(PDO $conn, array $it, string $kind, string $col, int $daysLeft, bool $dryRun, array &$out): void
    {
        $to = [];
        if ($it['reviewer_kind'] === 'user') {
            $s = $conn->prepare('SELECT email, display_name FROM users WHERE id = ? AND is_active = 1');
            $s->execute([(int)$it['reviewer_user_id']]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $to[(string)$r['email']] = (string)$r['display_name'];
        } elseif ($it['reviewer_kind'] === 'group') {
            try {
                $s = $conn->prepare("SELECT u.email, u.display_name FROM knowledge_user_group_members m JOIN users u ON u.id = m.member_id AND u.is_active = 1
                                      WHERE m.group_id = ? AND m.member_type = 'user' AND (m.expires_at IS NULL OR m.expires_at > UTC_TIMESTAMP())");
                $s->execute([(int)$it['reviewer_group_id']]);
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $to[(string)$r['email']] = (string)$r['display_name'];
            } catch (Throwable $e) { /* no people groups */ }
        } else {
            foreach ($conn->query('SELECT id, email, full_name FROM analysts WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC) as $a) {
                if (analystHasCapability($conn, (int)$a['id'], Cap::ACCESS_SERVICES)) $to[(string)$a['email']] = (string)$a['full_name'];
            }
        }
        $to = array_filter($to, fn($n, $e) => filter_var($e, FILTER_VALIDATE_EMAIL), ARRAY_FILTER_USE_BOTH);
        if (!$to) { $out['no_email']++; return; }
        $name = count($to) === 1 ? reset($to) : '';
        self::sendClaimed($conn, (int)$it['id'], $col, array_keys($to), self::message($kind, $it, $daysLeft, $name), $dryRun, $out);
    }

    /**
     * Claim the item's column, send, and give the claim back if every send failed.
     * TRAP: the claim's WHERE matches the column as it was read, so two runs at once send once.
     */
    private static function sendClaimed(PDO $conn, int $itemId, string $col, array $emails, array $msg, bool $dryRun, array &$out): void
    {
        if ($dryRun) { $out['sent'] += count($emails); return; }
        $prev = $conn->prepare("SELECT $col FROM access_review_items WHERE id = ?");
        $prev->execute([$itemId]);
        $was = $prev->fetchColumn();
        $claim = $conn->prepare("UPDATE access_review_items SET $col = UTC_TIMESTAMP() WHERE id = ? AND " . ($was === null ? "$col IS NULL" : "$col = ?"));
        $claim->execute($was === null ? [$itemId] : [$itemId, $was]);
        if ($claim->rowCount() === 0) return;   // another run got there first
        require_once __DIR__ . '/../self_service_email.php';
        $any = false;
        foreach ($emails as $e) {
            $ok = false;
            try { $ok = ssSendSystemEmail($conn, $e, $msg['subject'], $msg['body'], 'access_review'); } catch (Throwable $ex) { $ok = false; }
            $ok ? $out['sent']++ : $out['failed']++;
            $any = $any || $ok;
        }
        if (!$any) $conn->prepare("UPDATE access_review_items SET $col = ? WHERE id = ?")->execute([$was === false ? null : $was, $itemId]);
    }

    /** The email: a plain message and a button to the portal's reviews (or the module, for Access managers). */
    private static function message(string $kind, array $it, int $days, string $name = '', string $reviewer = ''): array
    {
        $svc = (string)$it['service_name'];
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $due = date('j F Y', strtotime($it['due_date'] . ' UTC'));
        switch ($kind) {
            case 'remind': $subject = "Access review due soon: $svc"; $lead = 'Please confirm who still needs <strong>' . $h($svc) . '</strong> by ' . $h($due) . '.'; break;
            case 'chase':  $subject = "Access review overdue: $svc";  $lead = 'The access review of <strong>' . $h($svc) . '</strong> was due on ' . $h($due) . ' and is still waiting.'; break;
            case 'manager':
                $subject = "Access review overdue: $svc";
                $lead = $h($reviewer) . ' has an access review of <strong>' . $h($svc) . '</strong> that is ' . $days . ' ' . ($days === 1 ? 'day' : 'days') . ' overdue (it was due on ' . $h($due) . '). You are told because you are their manager.';
                break;
            default:       $subject = "Access review: $svc";          $lead = 'Please confirm who still needs <strong>' . $h($svc) . '</strong>: for each person, keep their access or remove it. Due by ' . $h($due) . '.';
        }
        $link = self::publicBase() . ($it['reviewer_kind'] === 'managers' ? '/access/reviews.php' : '/self-service/services-i-own.php#reviews');
        $body = '<div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #333; line-height: 1.6;">'
              . '<p>' . ($name !== '' ? 'Hello ' . $h($name) . ',' : 'Hello,') . '</p><p>' . $lead . '</p>'
              . ($kind === 'manager' ? '' : '<p><a href="' . $h($link) . '" style="display:inline-block;padding:10px 18px;background:#155e75;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold;">Open the review</a></p>'
              . '<p style="color:#666;font-size:12px;">If the button does not work, copy this into your browser:<br>' . $h($link) . '</p>')
              . '</div>';
        return ['subject' => $subject, 'body' => $body];
    }

    /** The public address of the install, as the training reminders build it (a cron has no request to work it out from). */
    private static function publicBase(): string
    {
        $base = '';
        try {
            $st = connectToDatabase()->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'public_base_url'");
            $st->execute();
            $base = trim((string)$st->fetchColumn());
        } catch (Throwable $e) { $base = ''; }
        if ($base === '' && defined('BASE_URL')) $base = (string)BASE_URL;
        return rtrim($base, '/');
    }
}
