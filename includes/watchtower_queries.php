<?php
/**
 * Shared Watchtower Dashboard Queries
 * Returns unified attention summary data from all modules
 */

require_once __DIR__ . '/tenancy.php';   // knowledgeTenantFilter() for the Knowledge card
require_once __DIR__ . '/knowledge/visibility.php';   // the Knowledge card reads through the choke point
require_once __DIR__ . '/watchtower_settings.php';
require_once __DIR__ . '/ticket_department_scope.php';   // which cards show, which statuses count
require_once __DIR__ . '/timezone.php';   // naive_now(), for the change-window comparisons (GH #126)

/**
 * $analystId is optional and only used to scope the Knowledge card to the
 * company the analyst has switched to. Omitted (or 0) = unscoped, which is the
 * behaviour every other card on this dashboard still has.
 *
 * @param mixed $analystId  the analyst viewing, for the Knowledge card's company and the scope; 0 = unscoped
 * @param mixed $scope  WT_SCOPE_MINE, WT_SCOPE_TEAM or WT_SCOPE_ALL; anything else, or no analyst, means all
 */
function getWatchtowerData($conn, $analystId = 0, $scope = WT_SCOPE_ALL) {
    $today = date('Y-m-d');
    // The same date as a SQL literal, for the bare-date comparisons below —
    // contract ends, warranty expiries, due dates, review dates and the calendar.
    // CURDATE() is the UTC date now that the connection is pinned (GH #126), and
    // "due today" must not change its answer for the hour either side of UTC
    // midnight. Morning Checks above already binds $today for exactly this reason.
    $todaySql = naive_today_sql();
    // Planned maintenance due now becomes an incident before the cards count them.
    try { require_once __DIR__ . '/service_status_planned.php'; statusPlannedDue($conn); } catch (Throwable) { /* never break the dashboard */ }

    // Whose work this dashboard is answering about (#58). 'all' reproduces the
    // behaviour every card had before, so nothing changes for anyone who never
    // touches the toggle.
    if (!wtScopeIsValid((string)$scope) || $analystId <= 0) $scope = WT_SCOPE_ALL;

    // -- Morning Checks --

    // Routed through the GROUP, not by a column on the check - see
    // wtMorningCheckScope(). Both queries expose c and g so the one clause fits.
    [$mcScopeSql, $mcScopeArgs] = wtMorningCheckScope($conn, $analystId, $scope);

    // GH #383: only the checks DUE today count - a weekly check is not outstanding on the
    // six days it is not due. The schedule is decided in PHP (includes/morning_check_schedule.php,
    // the one place that knows), so the due checks' ids go into the two queries below.
    require_once __DIR__ . '/morning_check_schedule.php';
    $mcTotalStmt = $conn->prepare(
        "SELECT c.CheckID, c.ScheduleType, c.ScheduleDays, c.ScheduleMonthWhen, c.ScheduleMonthDay
           FROM morningChecks_Checks c
      LEFT JOIN morningChecks_Groups g ON g.GroupID = c.GroupID
          WHERE c.IsActive = 1{$mcScopeSql}"
    );
    $mcTotalStmt->execute($mcScopeArgs);
    $mcDueIds = [];
    foreach ($mcTotalStmt->fetchAll(PDO::FETCH_ASSOC) as $mcRow) {
        if (MorningCheckSchedule::isDue($mcRow, $today)) $mcDueIds[] = (int)$mcRow['CheckID'];
    }
    $mcTotal = count($mcDueIds);
    // Ints only, so they can be written into the SQL; none due = nothing matches.
    $mcDueSql = $mcDueIds ? ' AND c.CheckID IN (' . implode(',', $mcDueIds) . ')' : ' AND 1 = 0';

    $mcDoneStmt = $conn->prepare(
        "SELECT COUNT(DISTINCT r.CheckID)
         FROM morningChecks_Results r
         JOIN morningChecks_Checks c ON r.CheckID = c.CheckID
    LEFT JOIN morningChecks_Groups g ON g.GroupID = c.GroupID
         WHERE c.IsActive = 1 AND DATE(r.CheckDate) = ?{$mcScopeSql}{$mcDueSql}"
    );
    $mcDoneStmt->execute(array_merge([$today], $mcScopeArgs));
    $mcDone = (int)$mcDoneStmt->fetchColumn();

    // One row per status that actually exists, with the label and colour the
    // admin configured. This used to group the denormalised label snapshot and
    // the card then looked up 'OK', 'Warning' and 'Fail' — none of which are
    // status names FreeITSM has ever shipped (the seeds are Green/Amber/Red), so
    // all three counts read zero for ever and "all checks passing" was shown on
    // mornings when every check was red. Statuses are user-editable anyway, so
    // no hardcoded name could have been right for long.
    // Joins the check and its group so the same scope clause applies - without
    // it the breakdown would keep counting everybody's results while the
    // headline above counted only mine, and the two would visibly disagree.
    $mcStatusStmt = $conn->prepare(
        "SELECT COALESCE(s.Label, r.Status) AS label,
                MAX(s.Colour)               AS colour,
                MIN(COALESCE(s.SortOrder, 9999)) AS sort_order,
                COUNT(*)                    AS cnt
         FROM morningChecks_Results r
         JOIN morningChecks_Checks c ON c.CheckID = r.CheckID
    LEFT JOIN morningChecks_Groups g ON g.GroupID = c.GroupID
         LEFT JOIN morningChecks_Statuses s ON s.StatusID = r.StatusID
         WHERE DATE(r.CheckDate) = ?{$mcScopeSql}{$mcDueSql}
         GROUP BY COALESCE(s.Label, r.Status)
         ORDER BY sort_order, label"
    );
    $mcStatusStmt->execute(array_merge([$today], $mcScopeArgs));
    $mcStatuses = [];
    foreach ($mcStatusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (($row['label'] ?? '') === '') continue;
        $mcStatuses[] = [
            'label'      => $row['label'],
            'colour'     => $row['colour'] ?: null,
            'sort_order' => (int)$row['sort_order'],
            'count'      => (int)$row['cnt'],
        ];
    }

    // The most favourable status the admin has defined — the first one in their
    // own order. Nothing records which statuses are "good", so the card claims
    // all-clear only when every check sits in that first status, and says
    // "completed" rather than "passing" for anything else. Without this, a
    // morning where every check is red would still show a green light.
    $mcBestOrder = $conn->query("SELECT MIN(SortOrder) FROM morningChecks_Statuses WHERE IsActive = 1")->fetchColumn();
    $mcBestOrder = ($mcBestOrder === null || $mcBestOrder === false) ? null : (int)$mcBestOrder;

    // Which statuses mean trouble. If the admin has said, use that; otherwise
    // fall back to "anything that is not the most favourable status". Nothing in
    // the database records which of your morning-check statuses is a pass, which
    // is the one judgement the correctness pass could not make on its own.
    //
    // Marked on EVERY status and totalled into one number here, deliberately.
    // The dashboard, the browser-extension badge and its popup all need this
    // answer, and when each worked it out for itself they diverged — all three
    // were counting a status called 'Fail' that has never existed.
    $mcAttention = wtItemMembers($conn, 'mc.attention');
    $attLabels = [];
    if ($mcAttention) {
        $lbl = $conn->query("SELECT Label FROM morningChecks_Statuses WHERE StatusID IN " . wtIdListSql($mcAttention));
        $attLabels = array_flip($lbl->fetchAll(PDO::FETCH_COLUMN));
    }
    $mcAttentionCount = 0;
    foreach ($mcStatuses as &$s) {
        $s['is_attention'] = $mcAttention !== null
            ? isset($attLabels[$s['label']])
            : ($mcBestOrder !== null && $s['sort_order'] !== $mcBestOrder);
        if ($s['is_attention']) $mcAttentionCount += $s['count'];
    }
    unset($s);

    $morningChecks = [
        'total_checks'    => $mcTotal,
        'completed_today' => $mcDone,
        // A LIST now, not a map keyed by English label.
        'statuses'        => $mcStatuses,
        'best_sort_order' => $mcBestOrder,
        // true = the admin has named which statuses mean trouble, so the card
        // uses that instead of falling back to "the first status is the good one".
        'attention_set'   => $mcAttention !== null,
        // How many of today's checks are in a status that needs looking at. THE
        // single definition — every consumer reads this rather than re-deriving.
        'attention_count' => $mcAttentionCount,
        'not_started'     => $mcDone === 0 && $mcTotal > 0
    ];

    // -- Tickets --

    // Every open status, in the order the admin arranged them, with its own name
    // and colour. The query was always general — it was the card that picked out
    // 'Open', 'In Progress' and 'On Hold' by name and summed those three into the
    // "open tickets" headline, so a ticket in any other open status (Awaiting
    // Response, say — a status FreeITSM ships) was missing from the total.
    // A selection made in Watchtower → Settings narrows which statuses get their
    // own metric. No selection = all of them, which is the correct default and
    // the behaviour with the screen untouched. The TOTAL below deliberately
    // follows the same selection, so the headline always equals the numbers
    // printed beside it — a total that silently counted more than it showed is
    // the bug this replaced.
    $tkPicked = wtItemMembers($conn, 'tickets.by_status');
    $tkPickSql = $tkPicked === null ? '' : ' AND ts.id IN ' . wtIdListSql($tkPicked);

    // 🔴 THE SCOPE GOES IN THE JOIN, NOT THE WHERE.
    //
    // This is a LEFT JOIN so that a status with no tickets still appears with a
    // count of zero. Put "assigned to me" in the WHERE and every row where the
    // join found nothing is discarded — the LEFT JOIN silently becomes an INNER
    // one, and a status you happen to have no tickets in VANISHES from the list
    // rather than showing 0. The card would then look shorter on "Mine" for a
    // reason nobody could see.
    [$tkScopeSql, $tkScopeArgs] = wtScopeClause($conn, $analystId, $scope, 't.assigned_analyst_id');
    [$__c, $__a] = wtCompanyClause($conn, (int)$analystId, 't');   // and the company (wtCompanyClause)
    [$__d, $__da] = ticketDepartmentScopeSql($conn, (int)$analystId, 't'); $__c .= $__d; $__a = array_merge($__a, $__da);   // and the departments
    $tkScopeSql .= $__c; $tkScopeArgs = array_merge($tkScopeArgs, $__a);
    $tkStatusStmt = $conn->prepare(
        "SELECT ts.id, ts.name AS status, ts.colour, COUNT(t.id) AS cnt
         FROM ticket_statuses ts
         LEFT JOIN tickets t ON t.status_id = ts.id{$tkScopeSql}
         WHERE ts.is_closed = 0 AND ts.is_active = 1{$tkPickSql}
         GROUP BY ts.id, ts.name, ts.colour, ts.display_order
         ORDER BY ts.display_order, ts.name"
    );
    $tkStatusStmt->execute($tkScopeArgs);
    $tkStatuses = [];
    $tkTotalOpen = 0;
    foreach ($tkStatusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tkStatuses[] = [
            'id'     => (int)$row['id'],   // the link opens the list on this status (#388) - by id, never by name
            'name'   => $row['status'],
            'colour' => $row['colour'] ?: null,
            'count'  => (int)$row['cnt'],
        ];
        $tkTotalOpen += (int)$row['cnt'];
    }

    // "Needs attention" = ranked ABOVE the default priority, rather than a
    // hardcoded Urgent/High/Critical. On stock data that is the same three, so
    // the number is unchanged — but it now survives renaming and translation,
    // and a priority somebody adds above Normal (an "Emergency") is counted
    // instead of being silently left out of the very tile meant to catch it.
    // An explicit choice in Watchtower → Settings wins; otherwise the rule above.
    $hpPicked = wtItemMembers($conn, 'tickets.high_priority');
    $hpWhere = $hpPicked === null
        ? "tp.display_order > COALESCE(
               (SELECT display_order FROM ticket_priorities WHERE is_default = 1 LIMIT 1),
               (SELECT MIN(display_order) FROM ticket_priorities))"
        : 'tp.id IN ' . wtIdListSql($hpPicked);
    $tkUrgentStmt = $conn->prepare(
        "SELECT COUNT(*)
         FROM tickets t
         JOIN ticket_priorities tp ON tp.id = t.priority_id
         JOIN ticket_statuses   ts ON ts.id = t.status_id
         WHERE ts.is_closed = 0 AND {$hpWhere}{$tkScopeSql}"
    );
    $tkUrgentStmt->execute($tkScopeArgs);
    $tkUrgent = (int)$tkUrgentStmt->fetchColumn();

    // The names behind that one number, so the card can say which priorities it
    // means instead of the label claiming "urgent/high" for ever regardless of
    // what was actually chosen.
    $hpNames = $conn->query(
        "SELECT name FROM ticket_priorities WHERE is_active = 1 AND " .
        ($hpPicked === null
            ? "display_order > COALESCE(
                   (SELECT display_order FROM ticket_priorities WHERE is_default = 1 LIMIT 1),
                   (SELECT MIN(display_order) FROM ticket_priorities))"
            : 'id IN ' . wtIdListSql($hpPicked)) .
        " ORDER BY display_order, name"
    )->fetchAll(PDO::FETCH_COLUMN);

    // ⚠️ DELIBERATELY NEVER SCOPED. An unassigned ticket is by definition not
    // anybody's, so narrowing this to "mine" would report 0 for ever — and 0
    // here reads as "the queue is clear", which is the opposite of what an
    // unclaimed pile means. It stays a team-wide figure whatever the toggle
    // says, and the card labels it as such.
    [$__c, $__a] = wtCompanyClause($conn, (int)$analystId, 't');
    [$__d, $__da] = ticketDepartmentScopeSql($conn, (int)$analystId, 't'); $__c .= $__d; $__a = array_merge($__a, $__da);   // and the departments
    $__q = $conn->prepare(
        "SELECT COUNT(*)
         FROM tickets t
         JOIN ticket_statuses ts ON ts.id = t.status_id
         WHERE t.assigned_analyst_id IS NULL AND ts.is_closed = 0" . $__c
    );
    $__q->execute($__a);
    $tkUnassigned = (int)$__q->fetchColumn();

    // Paused too long: tickets currently in a status flagged pauses_sla
    // (e.g. On Hold, Awaiting Response) where the last status change was
    // longer ago than the configured threshold. Surfaces tickets being
    // parked in a paused status to escape the SLA clock. Falls back to
    // tickets.created_datetime if no status-change audit row exists
    // (ticket has never moved off its default status).
    $pausedThresholdStmt = $conn->prepare(
        "SELECT setting_value FROM system_settings WHERE setting_key = 'watchtower_paused_too_long_hours' LIMIT 1"
    );
    $pausedThresholdStmt->execute();
    $pausedThresholdHours = (int)($pausedThresholdStmt->fetchColumn() ?: 24);
    if ($pausedThresholdHours < 1) $pausedThresholdHours = 24;

    $tkPausedStmt = $conn->prepare(
        "SELECT COUNT(*)
           FROM tickets t
           JOIN ticket_statuses ts ON ts.id = t.status_id
          WHERE ts.is_closed = 0
            AND ts.pauses_sla = 1
            AND COALESCE(
                (SELECT MAX(a.created_datetime)
                   FROM ticket_audit a
                  WHERE a.ticket_id = t.id AND a.field_name = 'status'),
                t.created_datetime
            ) < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR){$tkScopeSql}"
    );
    // ⚠️ Threshold FIRST, then the scope arguments — positional placeholders,
    // and the scope clause is appended after the interval.
    // Not counted while SLA is switched off for the install (GH #217): "paused" only
    // means anything against an SLA clock. Zero raises no attention item.
    $tkPausedTooLong = 0;
    if (moduleIsEnabled($conn, 'sla')) {
        $tkPausedStmt->execute(array_merge([$pausedThresholdHours], $tkScopeArgs));
        $tkPausedTooLong = (int)$tkPausedStmt->fetchColumn();
    }

    $tickets = [
        // A LIST of every open status, plus the true total. Replaces the three
        // English names the card used to add up.
        'by_status'               => $tkStatuses,
        'total_open'              => $tkTotalOpen,
        'urgent_high'             => $tkUrgent,
        'high_priority_names'     => $hpNames,
        'unassigned'              => $tkUnassigned,
        'paused_too_long'         => $tkPausedTooLong,
        'paused_threshold_hours'  => $pausedThresholdHours,
    ];

    // -- Changes --
    // changes.status (legacy VARCHAR) was migrated to status_id → change_statuses.
    // Join the lookup and compare by name to preserve the original semantics.

    [$chScopeSql, $chScopeArgs] = wtScopeClause($conn, $analystId, $scope, 'c.assigned_to_id');
    [$__c, $__a] = wtCompanyClause($conn, (int)$analystId, 'c');   // and the company (wtCompanyClause)
    $chScopeSql .= $__c; $chScopeArgs = array_merge($chScopeArgs, $__a);

    // ⚠️ naive_now(), NOT UTC_TIMESTAMP(). A change window is a NAIVE WALL CLOCK
    // (see includes/timezone.php) — comparing it against a UTC instant would judge
    // every window the server's offset early. This used bare NOW(), which happened
    // to be a wall clock only because the connection had not been pinned; it is
    // now stated rather than assumed (GH #126).
    $chNow = naive_now();
    $chUpcomingStmt = $conn->prepare(
        "SELECT COUNT(*)
         FROM changes c
         JOIN change_statuses cs ON cs.id = c.status_id
         WHERE c.work_start_datetime BETWEEN ? AND DATE_ADD(?, INTERVAL 7 DAY)
           AND cs.is_closed = 0 AND cs.is_default = 0{$chScopeSql}"
    );
    $chUpcomingStmt->execute(array_merge([$chNow, $chNow], $chScopeArgs));
    $chUpcoming = (int)$chUpcomingStmt->fetchColumn();
    // Was NOT IN ('Closed','Cancelled') — and FreeITSM has never shipped a change
    // status called 'Closed'. Of the four finished statuses (Rejected, Completed,
    // Failed, Cancelled) that list caught exactly one, so completed and failed
    // changes were counted as upcoming work. is_closed is the fact it wanted.

    // Awaiting approval = the status is in the AWAITING stage (Settings → Statuses),
    // not yet approved. The stage is what the approval rules themselves read
    // (includes/changes/approvals.php), so this count and the Approvals page can
    // never disagree, and renaming Pending Approval changes neither.
    //
    // It used to be "no approval date, not closed, not the default status". That
    // counted a Draft-stage status such as Submitted, and every change moved to
    // Scheduled by hand, because a manual approval never recorded its date (F1 on
    // the #180 design). Drafts stay out either way: nobody has asked for a decision.
    $chUnapprovedStmt = $conn->prepare(
        "SELECT COUNT(*)
         FROM changes c
         JOIN change_statuses cs ON cs.id = c.status_id
         WHERE c.approval_datetime IS NULL AND cs.stage = 'awaiting'{$chScopeSql}"
    );
    $chUnapprovedStmt->execute($chScopeArgs);
    $chUnapproved = (int)$chUnapprovedStmt->fetchColumn();

    // Work that is under way right now: the work window already says so exactly,
    // so the status name added nothing except a way to break. Same draft rule —
    // a change nobody has submitted is not being worked on, whatever dates
    // somebody pencilled into it.
    $chInProgressStmt = $conn->prepare(
        "SELECT COUNT(*)
         FROM changes c
         JOIN change_statuses cs ON cs.id = c.status_id
         WHERE cs.is_closed = 0 AND cs.is_default = 0
           AND c.work_start_datetime <= ?
           AND (c.work_end_datetime >= ? OR c.work_end_datetime IS NULL){$chScopeSql}"
    );
    // A wall clock, as above — this is the card an hour actually moves.
    $chInProgressStmt->execute(array_merge([$chNow, $chNow], $chScopeArgs));
    $chInProgress = (int)$chInProgressStmt->fetchColumn();

    // Changes broken down by status, the same as tickets and tasks. The three
    // figures above are DERIVED (a date window, an approval) rather than status
    // counts, so on their own the card could never answer "how many changes are
    // sitting at Submitted?" — the one question the other two cards do answer.
    // Drafts are included here: this is a count of what exists, not of what is
    // waiting on somebody.
    $chPicked = wtItemMembers($conn, 'changes.by_status');
    $chPickSql = $chPicked === null ? '' : ' AND cs.id IN ' . wtIdListSql($chPicked);
    // Scope in the ON, not the WHERE — see the ticket card for why.
    $chStatusStmt = $conn->prepare(
        "SELECT cs.id, cs.name, cs.colour, COUNT(c.id) AS cnt
         FROM change_statuses cs
         LEFT JOIN changes c ON c.status_id = cs.id{$chScopeSql}
         WHERE cs.is_closed = 0 AND cs.is_active = 1{$chPickSql}
         GROUP BY cs.id, cs.name, cs.colour, cs.display_order
         ORDER BY cs.display_order, cs.name"
    );
    $chStatusStmt->execute($chScopeArgs);
    $chStatuses = [];
    $chTotalOpen = 0;
    foreach ($chStatusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $chStatuses[] = [
            'id'     => (int)$row['id'],   // #388: links by id
            'name'   => $row['name'],
            'colour' => $row['colour'] ?: null,
            'count'  => (int)$row['cnt'],
        ];
        $chTotalOpen += (int)$row['cnt'];
    }

    // The gap between the two numbers above is the interesting one: a change
    // whose scheduled window has finished but which nobody moved on. It counted
    // towards the status breakdown and was excluded from "in its window now", so
    // it fell between the two and was the one thing on this card nobody could
    // see — on an attention dashboard, the overrunning change is the whole point.
    // Needs an end date: an open-ended window has not been overrun, it is just
    // open-ended.
    $chOverrunningStmt = $conn->prepare(
        "SELECT COUNT(*)
         FROM changes c
         JOIN change_statuses cs ON cs.id = c.status_id
         WHERE cs.is_closed = 0 AND cs.is_default = 0
           AND c.work_end_datetime IS NOT NULL
           AND c.work_end_datetime < ?{$chScopeSql}"
    );
    // A wall clock, as above.
    $chOverrunningStmt->execute(array_merge([$chNow], $chScopeArgs));
    $chOverrunning = (int)$chOverrunningStmt->fetchColumn();

    // Emergency changes that went ahead and still await their retrospective decision
    // (#180): an approve-afterwards change must not quietly stay unapproved.
    $chEmergencyOpen = 0;
    try {
        require_once __DIR__ . '/changes/approvals.php';
        $chEmergencyOpen = changeApprovalEmergencyOpenCount($conn, $chScopeSql, $chScopeArgs);
    } catch (Throwable) { /* never break the dashboard (approval tables not created yet) */ }

    $changes = [
        'upcoming_7d'       => $chUpcoming,
        'unapproved'        => $chUnapproved,
        'emergency_unapproved' => $chEmergencyOpen,
        'in_progress_today' => $chInProgress,
        'overrunning'       => $chOverrunning,
        'by_status'         => $chStatuses,
        'total_open'        => $chTotalOpen
    ];

    // -- Calendar --

    // TRAP: an all-day event with no end date is ONE day, as the Calendar page draws it -
    // not "still going". Read as open-ended, a one-off all-day event (a licence renewal on
    // 11 March) was counted as today on every day after it, on Watchtower and the extension.
    // A contract's events (its name is in the title) follow the Calendar's own rule - the contract's
    // company, and Contracts -> Settings' "only people with Contracts" - as on the Calendar page.
    // TRAP: this card read calendar_events with no rule at all. No analyst: no contract events.
    require_once __DIR__ . '/services/calendar.php';
    [$calK, $calKArgs] = (int)$analystId > 0
        ? CalendarService::contractClause($conn, ['analyst_id' => (int)$analystId], 'e')
        : [' AND e.contract_id IS NULL', []];
    $calTodayStmt = $conn->prepare(
        "SELECT e.id, e.title, e.start_datetime, e.end_datetime, e.all_day
         FROM calendar_events e
         WHERE (DATE(e.start_datetime) = {$todaySql}
            OR (e.all_day = 1 AND DATE(e.start_datetime) <= {$todaySql} AND DATE(COALESCE(e.end_datetime, e.start_datetime)) >= {$todaySql}))$calK
         ORDER BY e.all_day DESC, e.start_datetime
         LIMIT 10"
    );
    $calTodayStmt->execute($calKArgs);
    $calTodayEvents = $calTodayStmt->fetchAll(PDO::FETCH_ASSOC);

    $calWeekStmt = $conn->prepare(
        "SELECT COUNT(*) FROM calendar_events e
         WHERE e.start_datetime BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 7 DAY)$calK"
    );
    $calWeekStmt->execute($calKArgs);
    $calWeek = (int)$calWeekStmt->fetchColumn();

    $calendar = [
        'today_count'  => count($calTodayEvents),
        'today_events' => $calTodayEvents,
        'week_count'   => $calWeek
    ];

    // -- Service Status --

    // The impact level's own colour and its counts_as_downtime flag come back with
    // it. The card used to decide red-versus-amber, and pick a badge style, by
    // comparing the level's NAME against 'Major Outage', 'Partial Outage' and
    // 'Maintenance' — the same levels #70 made renameable, so a renamed or
    // translated total outage was drawn amber, in the mildest style, on the one
    // card meant to shout about it.
    // Which impact levels put a service on this card. Default: anything that is
    // not the "healthy" level. A choice in Watchtower → Settings narrows it, so
    // planned maintenance can be kept off an attention board without pretending
    // it is not happening.
    $ssPicked = wtItemMembers($conn, 'service.levels');
    $ssPickSql = $ssPicked === null ? 'il.is_default = 0' : 'il.id IN ' . wtIdListSql($ssPicked);

    $ssDegradedStmt = $conn->query(
        "SELECT ss.id, ss.name, worst.current_status, worst.severity_order,
                worst.colour, worst.counts_as_downtime, worst.level_id
         FROM status_services ss
         JOIN (
            SELECT sis.service_id, il.id AS level_id, il.name AS current_status,
                   il.severity_order, il.colour, il.counts_as_downtime
            FROM status_incident_services sis
            JOIN status_incidents si ON sis.incident_id = si.id
            JOIN service_impact_levels il ON il.id = sis.impact_level_id
            LEFT JOIN service_incident_statuses sst ON sst.id = si.status_id
            WHERE (sst.is_resolved = 0 OR sst.id IS NULL)
              AND {$ssPickSql}
         ) worst ON worst.service_id = ss.id
         WHERE ss.is_active = 1
         ORDER BY worst.severity_order ASC, ss.display_order, ss.name"
    );
    $ssDegraded = $ssDegradedStmt->fetchAll(PDO::FETCH_ASSOC);

    // Which levels are serious enough to turn the light red. Decided HERE rather
    // than in the browser, and deliberately not read straight off the level's
    // counts_as_downtime flag: that flag decides whether time at this level
    // counts against your uptime percentage, which is a reporting fact. Reusing
    // it for a dashboard colour would mean an admin who wanted a degraded
    // service drawn amber had to distort their uptime figures to get it.
    $ssSerious = wtItemMembers($conn, 'service.serious');
    foreach ($ssDegraded as &$svc) {
        $svc['is_serious'] = $ssSerious === null
            ? ((int)$svc['counts_as_downtime'] === 1)
            : in_array((int)$svc['level_id'], $ssSerious, true);
    }
    unset($svc);

    $ssActiveIncidents = (int)$conn->query(
        "SELECT COUNT(*) FROM status_incidents si
         LEFT JOIN service_incident_statuses sst ON sst.id = si.status_id
         WHERE (sst.is_resolved = 0 OR sst.id IS NULL)"
    )->fetchColumn();

    $serviceStatus = [
        'degraded_services' => $ssDegraded,
        'active_incidents'  => $ssActiveIncidents,
        'all_operational'   => empty($ssDegraded) && $ssActiveIncidents === 0
    ];

    // -- Contracts --
    // Customer contracts outside the viewer's companies are not counted (#153).
    require_once __DIR__ . '/contract_party.php';
    // contractListSql, not contractVisibilitySql (discussion #388): the card counts what the
    // contracts LIST shows - following the company switcher, as the Domains and Projects cards
    // already do - so a count's link opens a list with the same number in it.
    [$ctVis, $ctArgs] = contractListSql($conn, (int)$analystId, 'k');
    $ctCount = function (string $where) use ($conn, $ctVis, $ctArgs): int {
        $s = $conn->prepare("SELECT COUNT(*) FROM contracts k WHERE $where$ctVis");
        $s->execute($ctArgs);
        return (int)$s->fetchColumn();
    };

    $ctExp30 = $ctCount("k.is_active = 1 AND k.contract_end BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)");

    $ctExp90 = $ctCount("k.is_active = 1 AND k.contract_end BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 90 DAY)");

    $ctNotice = $ctCount("k.is_active = 1 AND k.notice_date IS NOT NULL
           AND k.notice_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)");

    // GH #570: of those, the ones nobody has decided about yet (no decision, no notice sent) -
    // unless Contracts -> Settings switched it off. The same conditions as the list's
    // ?notice=30&undecided=1, so the link opens exactly the contracts counted.
    $ctUndecided = 0;
    require_once __DIR__ . '/contracts/notice.php';
    if (contractNoticeDecisionReady($conn) && contractNoticeWatchtowerOn($conn)) {
        $ctUndecided = $ctCount("k.is_active = 1 AND k.notice_date IS NOT NULL
               AND k.notice_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)
               AND k.notice_decision IS NULL AND k.notice_sent_date IS NULL");
    }

    $contracts = [
        'expiring_30d'       => $ctExp30,
        'expiring_90d'       => $ctExp90,
        'notice_periods_30d' => $ctNotice,
        'notice_undecided_30d' => $ctUndecided,
    ];

    // -- Software (#1550) --
    //
    // ⚠️ THE GAP THIS CLOSES. `software_licences` has carried `renewal_date` and
    // `notice_period_days` since it shipped, and both already drive a "due soon"
    // colour — but only for somebody who happens to open the Licences page that
    // week. A contract expiring the same day shouts from this dashboard; a
    // £12k software renewal said nothing at all. Ed spotted it.
    //
    // Counted the same way Contracts is (30 and 90 days), plus notice periods
    // falling due, so the two cards can be read against each other without
    // translating between different windows.
    //
    // Defensive throughout: the software tables may be absent on a part-migrated
    // install, and a card that fatals takes the whole dashboard with it.
    $swExp30 = $swExp90 = $swNotice = $swTotal = 0;
    $swShow  = false;

    // Honour the surface setting, exactly as the Assets card honours
    // asset_warranty_surface below: an install that chose "calendar only" does
    // not want this card as well, and one that chose "nowhere" wants neither.
    //
    // ⚠️ There is deliberately NO `software_renewal_days` equivalent of
    // `asset_warranty_days`. This card reports 30 days, 90 days and notice
    // periods — the same three windows as Contracts, so the two can be read
    // against each other — and a "warn me N days ahead" number that changed none
    // of them would be a setting that visibly does nothing. Assets can afford one
    // because its card has a single window for it to mean.
    $swSurface = 'dashboard';
    try {
        $swSet = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'software_renewal_surface'")->fetchColumn();
        if ($swSet !== false && $swSet !== null && $swSet !== '') $swSurface = (string)$swSet;
    } catch (Exception) { /* default */ }

    if (in_array($swSurface, ['dashboard', 'both'], true)) try {
        $swTotal = (int)$conn->query(
            "SELECT COUNT(*) FROM software_licences WHERE status = 'Active'"
        )->fetchColumn();

        $swExp30 = (int)$conn->query(
            "SELECT COUNT(*) FROM software_licences
             WHERE status = 'Active' AND renewal_date IS NOT NULL
               AND renewal_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)"
        )->fetchColumn();

        $swExp90 = (int)$conn->query(
            "SELECT COUNT(*) FROM software_licences
             WHERE status = 'Active' AND renewal_date IS NOT NULL
               AND renewal_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 90 DAY)"
        )->fetchColumn();

        // The notice date is not stored — unlike contracts, which carry their own
        // `notice_date` column. It is renewal_date minus notice_period_days, so
        // the window is expressed the other way round: a licence whose notice
        // period STARTS within the next 30 days. A licence with no notice period
        // has no deadline to miss and is deliberately excluded rather than
        // defaulted to 30 — a made-up deadline is worse than none.
        $swNotice = (int)$conn->query(
            "SELECT COUNT(*) FROM software_licences
             WHERE status = 'Active' AND renewal_date IS NOT NULL
               AND notice_period_days IS NOT NULL AND notice_period_days > 0
               AND DATE_SUB(renewal_date, INTERVAL notice_period_days DAY)
                   BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)"
        )->fetchColumn();

        $swShow = true;
    } catch (Exception) {
        $swShow = false;   // tables not there yet — draw nothing rather than zeroes
    }

    $software = [
        'total_licences'     => $swTotal,
        'expiring_30d'       => $swExp30,
        'expiring_90d'       => $swExp90,
        'notice_periods_30d' => $swNotice,
        'show'               => $swShow
    ];

    // -- Domains (#154) --
    //
    // The first card here that is scoped by company AND by module access, both of
    // which the other cards leave to the page (see the note on Knowledge below):
    // domains are a client's property on an MSP install, and "3 of our clients'
    // domains lapse this week" is not something another client's analyst should
    // be told. $analystId 0 (the browser-extension API with no analyst) is
    // unscoped, as Knowledge treats it.
    //
    // Honours domain_expiry_surface exactly as Software honours its own setting.
    // 3.0.0: certificates have their own surface setting (domain_cert_surface),
    // so the card shows if EITHER kind asks for the dashboard, and each figure
    // only under its own setting. Certificates use the operator's own warning
    // window (domain_ssl_warn_days) rather than a fixed 21 days, and skip a
    // domain being deliberately let go, as renewals always did. "Services at
    // risk" counts the Service Status services linked to a domain in trouble.
    $dm = ['total' => 0, 'expired' => 0, 'expiring_30d' => 0, 'expiring_90d' => 0, 'ssl_expiring' => 0, 'unlocked' => 0, 'weak' => 0,
           'services_at_risk' => 0, 'show' => false, 'show_expiry' => false, 'show_cert' => false];
    try {
        require_once __DIR__ . '/domains/settings.php';
        $dmS = domainSettings($conn);
        $dmShowExpiry = in_array($dmS['domain_expiry_surface'], ['dashboard', 'both'], true);
        $dmShowCert   = in_array($dmS['domain_cert_surface'], ['dashboard', 'both'], true);
        $dmAllowed = $analystId <= 0 || analystCanAccessModule($conn, $analystId, 'domains');
        if ($dmAllowed && ($dmShowExpiry || $dmShowCert)) {
            // GH #373: follows All companies, as the Domains register and the ticket cards do.
            [$dmT, $dmA] = $analystId > 0 ? activeTenantReadFilter($conn, $analystId, 'd') : ['', []];
            // A status with alerts off ("Letting lapse") and "Do not renew" are
            // somebody's deliberate decision, not something to shout about.
            $live = "(s.id IS NULL OR s.alerts_enabled = 1) AND d.renewal_mode <> 'do_not_renew'";
            // GH #203: an internal domain has no registration and no grade - a date
            // or grade left from when it was public is not counted.
            $pub = '1=1';
            try { require_once __DIR__ . '/domains/settings.php'; if (domainScopeReady($conn)) $pub = "d.scope <> 'internal'"; } catch (Throwable) {}
            $liveReg = "$live AND $pub";   // registration only: a certificate recorded by hand on an internal domain still counts
            $sslDays = max(1, (int)$dmS['domain_ssl_warn_days']);
            // A certificate recorded by hand counts too (Domains: recorded certificates).
            require_once __DIR__ . '/domains/subdomains.php';
            $dmManual = domainManualCertsReady($conn)
                ? " OR EXISTS (SELECT 1 FROM domain_manual_certificates mc WHERE mc.domain_id = d.id AND mc.expiry_date <= DATE_ADD({$todaySql}, INTERVAL {$sslDays} DAY))"
                : '';
            $st = $conn->prepare(
                "SELECT COUNT(*) AS total,
                        SUM($liveReg AND d.expiry_date < {$todaySql}) AS expired,
                        SUM($liveReg AND d.expiry_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 30 DAY)) AS exp30,
                        SUM($liveReg AND d.expiry_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 90 DAY)) AS exp90,
                        SUM($live AND ((d.ssl_expiry_date IS NOT NULL AND d.ssl_expiry_date <= DATE_ADD({$todaySql}, INTERVAL {$sslDays} DAY)){$dmManual})) AS ssl_expiring,
                        SUM($pub AND d.transfer_lock = 0) AS unlocked,
                        SUM($pub AND d.security_grade IN ('D', 'F')) AS weak
                   FROM domains d LEFT JOIN domain_statuses s ON s.id = d.status_id
                  WHERE 1=1{$dmT}"
            );
            $st->execute($dmA);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $dm = [
                'total' => (int)($r['total'] ?? 0),
                'expired' => $dmShowExpiry ? (int)($r['expired'] ?? 0) : 0,
                'expiring_30d' => $dmShowExpiry ? (int)($r['exp30'] ?? 0) : 0,
                'expiring_90d' => $dmShowExpiry ? (int)($r['exp90'] ?? 0) : 0,
                'ssl_expiring' => $dmShowCert ? (int)($r['ssl_expiring'] ?? 0) : 0,
                'unlocked' => (int)($r['unlocked'] ?? 0),
                'weak' => (int)($r['weak'] ?? 0), 'services_at_risk' => 0,
                'show' => ((int)($r['total'] ?? 0)) > 0, 'show_expiry' => $dmShowExpiry, 'show_cert' => $dmShowCert,
            ];
            // Services at risk: linked to a domain whose trouble Service Status is
            // set to report (the same test as includes/domains/status_link.php).
            if ($dmS['domain_status_mode'] !== 'off') {
                $why = [];
                if ($dmS['domain_status_on_expired'] === '1') $why[] = "d.expiry_date < {$todaySql}";
                if ($dmS['domain_status_on_cert'] === '1') {
                    $cd = (int)$dmS['domain_status_cert_days'];
                    $why[] = $cd > 0 ? "d.ssl_expiry_date <= DATE_ADD({$todaySql}, INTERVAL {$cd} DAY)" : "d.ssl_expiry_date < {$todaySql}";
                }
                if ($why) {
                    try {
                        $sr = $conn->prepare(
                            "SELECT COUNT(DISTINCT ds.service_id)
                               FROM domain_status_services ds
                               JOIN domains d ON d.id = ds.domain_id
                               JOIN status_services ss ON ss.id = ds.service_id AND ss.is_active = 1
                          LEFT JOIN domain_statuses s ON s.id = d.status_id
                              WHERE $live AND (" . implode(' OR ', $why) . "){$dmT}");
                        $sr->execute($dmA);
                        $dm['services_at_risk'] = (int)$sr->fetchColumn();
                    } catch (Throwable) { /* links not created yet: nothing at risk to report */ }
                }
            }
        }
    } catch (Exception) {
        $dm['show'] = false;   // tables not there yet — draw nothing rather than zeroes
    }
    // `allowed` lets the page hide the card from somebody who cannot open Domains
    // rather than tell them "no domains", which would be a false all-clear.
    $dm['allowed'] = $dmAllowed ?? true;
    $domainsWt = $dm;

    // -- Access (Access-Module-Design stage 3) --
    //
    // What needs somebody to act: reviews overdue, removals a review decided that have not
    // happened, changes still failed, leavers still holding access, services nobody owns,
    // privileged access given this week. Scoped like Domains - by company and by the
    // module - and also by the permission, because the card links to who has what. Counts
    // only: never a name (the design's rule that no summary lists who has which access).
    $acAllowed = true;
    $accessWt = ['show' => false];
    try {
        require_once __DIR__ . '/services/access_services.php';
        require_once __DIR__ . '/rbac.php';
        $acAllowed = $analystId <= 0 || (analystCanAccessModule($conn, $analystId, 'access') && analystHasCapability($conn, (int)$analystId, Cap::ACCESS_SERVICES));
        if ($acAllowed) {
            [$acT, $acA] = $analystId > 0 ? activeTenantReadFilter($conn, (int)$analystId, 's') : ['', []];
            $accessWt = AccessServicesService::watchtower($conn, $acT, $acA);
        }
    } catch (Throwable) {
        $accessWt = ['show' => false];   // never break the dashboard
    }
    $accessWt['allowed'] = $acAllowed;

    // -- Knowledge --

    // Company scope. Every card follows the company switcher now - the ticket,
    // change, task and asset counts through wtCompanyClause() (they were
    // install-wide until October 2026). Knowledge goes further: an article carries
    // an owning company and an access list, so it uses the full visibility rule.
    // The whole visibility rule, not just the company half, so the dashboard
    // inherits the access list when it lands without anyone returning here.
    //
    // ⚠️ Computed unconditionally. The published/not-archived test used to be
    // written into the two queries below, so an early return from this block
    // left it applied regardless; now that it comes from the clause, skipping
    // the clause would silently put unpublished drafts and recycled articles on
    // the dashboard. No analyst (a cron or a widget context) therefore still
    // gets the lifecycle — it just gets no company narrowing, which is exactly
    // what this code did before.
    $kbViewer = $analystId > 0
        ? KnowledgeViewer::forAnalyst($conn, $analystId)
        : KnowledgeViewer::forSystem('Watchtower with no analyst context: company scoping is not possible, and this preserves the pre-existing behaviour of counting across companies rather than inventing one.');
    [$kbTenantSql, $kbTenantParams] = knowledgeVisibilitySql($conn, $kbViewer, 'ka', ['lifecycle' => 'live']);

    $kbRecentStmt = $conn->prepare(
        "SELECT ka.id, ka.title, ka.created_datetime
         FROM knowledge_articles ka
         WHERE ka.created_datetime >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)"
         . $kbTenantSql . "
         ORDER BY ka.created_datetime DESC
         LIMIT 5"
    );
    $kbRecentStmt->execute($kbTenantParams);
    $kbRecent = $kbRecentStmt->fetchAll(PDO::FETCH_ASSOC);

    $kbOverdueStmt = $conn->prepare(
        "SELECT COUNT(*) FROM knowledge_articles ka
         WHERE ka.next_review_date IS NOT NULL AND ka.next_review_date < {$todaySql}"
         . $kbTenantSql
    );
    $kbOverdueStmt->execute($kbTenantParams);
    $kbOverdue = (int)$kbOverdueStmt->fetchColumn();

    // Policies people are overdue accepting (Policies-Design stage 2) - on this card because a
    // policy IS a Knowledge article; only for somebody who manages the LMS, who can act on it.
    // The same figures as each policy's own page (lmsPolicyReport()). Null = not shown.
    $kbPolicyOverdue = null;
    try {
        if ($analystId > 0 && moduleIsEnabled($conn, 'lms') && tenancyColumnExists($conn, 'lms_courses', 'policy_version')) {
            require_once __DIR__ . '/lms/policies.php';
            if (lmsCanManage($conn, (int)$analystId)) {
                $kbPolicyOverdue = 0;
                foreach ($conn->query("SELECT id FROM lms_courses WHERE content_type = 'policy' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                    foreach (lmsPolicyReport($conn, (int)$pid) as $r) if ($r['state'] === 'overdue') $kbPolicyOverdue++;
                }
            }
        }
    } catch (Throwable $e) {
        $kbPolicyOverdue = null;   // never the reason the dashboard fails
    }

    $knowledge = [
        'recent_articles' => $kbRecent,
        'overdue_reviews' => $kbOverdue,
        'policy_overdue'  => $kbPolicyOverdue,
    ];

    // -- Assets --

    [$asCo, $asCoArgs] = wtCompanyClause($conn, (int)$analystId, '');   // the company, on every asset count
    // Retired assets have left the estate: in no asset count. Appended to the
    // company clause so every count below gets it without being touched.
    require_once __DIR__ . '/asset_retirement.php';
    $asCo .= assetNotRetiredSql($conn, '');
    $__q = $conn->prepare("SELECT COUNT(*) FROM assets WHERE 1 = 1" . $asCo);
    $__q->execute($asCoArgs);
    $asTotal = (int)$__q->fetchColumn();

    $__q = $conn->prepare(
        "SELECT COUNT(*) FROM assets
         WHERE last_seen IS NOT NULL AND last_seen < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)" . $asCo
    );
    $__q->execute($asCoArgs);
    $asNotSeen = (int)$__q->fetchColumn();

    // Warranty and lease expiries - only surfaced here when their *_surface
    // setting includes the dashboard. Counts assets already expired or expiring
    // within the window (30 / 60 days by default). The rule and the window live
    // in includes/asset_expiry_due.php so the asset table opened from these
    // counts (?due=warranty / ?due=lease, discussion #388) lists the same assets.
    //
    // 🔴 lease_expiry is newer than the rest of the procurement block and does
    // NOT exist until Database Verification has run. The try/catch is what
    // keeps the whole dashboard - every other card on it - from going blank on
    // an install that has pulled the update and not yet run it.
    require_once __DIR__ . '/asset_expiry_due.php';
    ['show' => $wtShowWarranty, 'days' => $wtDays] = assetExpiryWindow($conn, 'warranty');
    $asWarranty = 0;
    if ($wtShowWarranty) {
        try {
            [$wSql, $wArgs] = assetExpiryDueSql($conn, 'warranty', '', $wtDays);
            $w = $conn->prepare("SELECT COUNT(*) FROM assets WHERE 1 = 1{$wSql}" . $asCo);
            $w->execute(array_merge($wArgs, $asCoArgs));
            $asWarranty = (int)$w->fetchColumn();
        } catch (Exception) { $wtShowWarranty = false; }
    }

    ['show' => $wtShowLease, 'days' => $ltDays] = assetExpiryWindow($conn, 'lease');
    $asLease = 0;
    if ($wtShowLease) {
        try {
            [$lSql, $lArgs] = assetExpiryDueSql($conn, 'lease', 'a', $ltDays);
            [$aCo, $aCoArgs] = wtCompanyClause($conn, (int)$analystId, 'a');
            $aCo .= assetNotRetiredSql($conn, 'a');   // retired assets are not given back on a lease reminder
            $l = $conn->prepare("SELECT COUNT(*) FROM assets a WHERE 1 = 1{$lSql}" . $aCo);
            $l->execute(array_merge($lArgs, $aCoArgs));
            $asLease = (int)$l->fetchColumn();
        } catch (Exception) { $wtShowLease = false; }
    }

    // Consumables (5.8.0): items low or out in the active company - the number its link opens
    // (asset-management/consumables/?status=low lists exactly these). Shown once there is an item.
    $asConsLow = 0; $wtShowCons = false;
    try {
        require_once __DIR__ . '/services/consumables.php';
        if (ConsumablesService::ready($conn) && (int)$analystId > 0) {
            $ctx = new ActorContext((int)$analystId, null, 'ui');
            $wtShowCons = (bool)ConsumablesService::listItems($conn, $ctx, []);
            if ($wtShowCons) $asConsLow = ConsumablesService::lowCount($conn, $ctx);
        }
    } catch (Throwable) { $wtShowCons = false; }

    $assets = [
        'consumables_low'  => $asConsLow,
        'consumables_show' => $wtShowCons,
        'total'         => $asTotal,
        'not_seen_7d'   => $asNotSeen,
        'warranty_soon' => $asWarranty,
        'warranty_days' => $wtDays,
        'warranty_show' => $wtShowWarranty,
        'lease_soon'    => $asLease,
        'lease_days'    => $ltDays,
        'lease_show'    => $wtShowLease
    ];

    // -- Tasks --

    [$tsScopeSql, $tsScopeArgs] = wtScopeClause($conn, $analystId, $scope, 't.assigned_analyst_id');
    [$__c, $__a] = wtCompanyClause($conn, (int)$analystId, 't');   // and the company (wtCompanyClause)
    $tsScopeSql .= $__c; $tsScopeArgs = array_merge($tsScopeArgs, $__a);

    $taskOverdueStmt = $conn->prepare(
        "SELECT COUNT(*) FROM tasks t
         LEFT JOIN task_statuses ts ON ts.id = t.status_id
         WHERE t.due_date < {$todaySql}
           AND (ts.is_closed = 0 OR ts.id IS NULL)
           AND t.parent_task_id IS NULL{$tsScopeSql}"
    );
    $taskOverdueStmt->execute($tsScopeArgs);
    $taskOverdue = (int)$taskOverdueStmt->fetchColumn();

    $taskDueTodayStmt = $conn->prepare(
        "SELECT COUNT(*) FROM tasks t
         LEFT JOIN task_statuses ts ON ts.id = t.status_id
         WHERE t.due_date = {$todaySql}
           AND (ts.is_closed = 0 OR ts.id IS NULL)
           AND t.parent_task_id IS NULL{$tsScopeSql}"
    );
    $taskDueTodayStmt->execute($tsScopeArgs);
    $taskDueToday = (int)$taskDueTodayStmt->fetchColumn();

    // Every open task status with its own name and colour, instead of counting
    // the two called 'To Do' and 'In Progress' — which left tasks in any other
    // open status (Blocked, on stock data) off the dashboard altogether.
    $tkTaskPicked = wtItemMembers($conn, 'tasks.by_status');
    $tkTaskPickSql = $tkTaskPicked === null ? '' : ' AND ts.id IN ' . wtIdListSql($tkTaskPicked);
    // Scope in the ON, not the WHERE - see the ticket card above for why a
    // status you own nothing in must still appear with a zero.
    $taskStatusStmt = $conn->prepare(
        "SELECT ts.id, ts.name, ts.colour, COUNT(t.id) AS cnt
         FROM task_statuses ts
         LEFT JOIN tasks t ON t.status_id = ts.id AND t.parent_task_id IS NULL{$tsScopeSql}
         WHERE ts.is_closed = 0 AND ts.is_active = 1{$tkTaskPickSql}
         GROUP BY ts.id, ts.name, ts.colour, ts.display_order
         ORDER BY ts.display_order, ts.name"
    );
    $taskStatusStmt->execute($tsScopeArgs);
    $taskStatuses = [];
    $taskTotalOpen = 0;
    foreach ($taskStatusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $taskStatuses[] = [
            'id'     => (int)$row['id'],   // #388: links by id
            'name'   => $row['name'],
            'colour' => $row['colour'] ?: null,
            'count'  => (int)$row['cnt'],
        ];
        $taskTotalOpen += (int)$row['cnt'];
    }

    $tasksWt = [
        'overdue'     => $taskOverdue,
        'due_today'   => $taskDueToday,
        'by_status'   => $taskStatuses,
        'total_open'  => $taskTotalOpen
    ];

    // -- Projects (3.2.0) --
    //
    // Live projects (proposed or active) by the health the portfolio shows -
    // worked out by the SAME projectDecorate() the Projects screens use, so the
    // card can never call a project green that its own page calls red - plus the
    // stages ending in the next 7 days. Names the off-track ones, as the
    // Workflows card names its failing rules: "2 off track" says less than which.
    //
    // 🔑 SCOPED, unlike contracts or domains: a project HAS an owner whose
    // workload it is, the project manager. Mine = the projects I manage, Team =
    // those my teams' analysts manage. Company-scoped and module-gated like
    // Domains; $analystId 0 (the browser extension with no analyst) sees all.
    $pj = ['live' => 0, 'green' => 0, 'amber' => 0, 'red' => 0, 'breaches' => 0, 'stages_week' => 0, 'milestones_week' => 0, 'projects_week' => 0, 'milestones_missed' => 0, 'off_track' => [], 'show' => false];
    $pjAllowed = $analystId <= 0 || analystCanAccessModule($conn, $analystId, 'projects');
    if ($pjAllowed) {
        try {
            require_once __DIR__ . '/projects/read.php';
            // GH #373: follows All companies, as the Projects list and the ticket cards do.
            [$pjT, $pjTA] = $analystId > 0 ? activeTenantReadFilter($conn, $analystId, 'p') : ['', []];
            [$pjS, $pjSA] = wtScopeClause($conn, $analystId, $scope, 'p.owner_analyst_id');
            require_once __DIR__ . '/projects/visibility.php';   // members-only (3.3.0)
            [$pjV, $pjVA] = projectVisibleSql($conn, $analystId, 'p');
            $pjS .= $pjV; $pjSA = array_merge($pjSA, $pjVA);
            $st = $conn->prepare(
                "SELECT p.id, p.tenant_id, p.name, p.methodology, p.status, p.health, p.owner_analyst_id, p.target_end_date, p.tailoring,
                        " . projectExceptionColumns($conn) . "
                   FROM projects p
                  WHERE p.status IN ('proposed', 'active'){$pjT}{$pjS}");
            $st->execute(array_merge($pjTA, $pjSA));
            $pjRows = $st->fetchAll(PDO::FETCH_ASSOC);
            $pjStats = projectTaskStats($conn, array_column($pjRows, 'id'));
            $pjCfg = projectHealthConfig($conn);
            foreach ($pjRows as $p) {
                $p = projectDecorate($p, $pjStats[(int)$p['id']] ?? [], $pjCfg);
                $pj['live']++;
                if (isset($pj[$p['shown_health']])) $pj[$p['shown_health']]++;
                if ($p['exceptions']) $pj['breaches']++;
                $pj['milestones_missed'] += $p['milestones_missed'];
                if ($p['shown_health'] === 'red') $pj['off_track'][] = ['id' => (int)$p['id'], 'name' => $p['name'], 'code' => $p['code']];
            }
            $pj['off_track'] = array_slice($pj['off_track'], 0, 3);
            if ($pjRows) {
                $ids = wtIdListSql(array_column($pjRows, 'id'));
                $pj['stages_week'] = (int)$conn->query(
                    "SELECT COUNT(*) FROM project_stages
                      WHERE project_id IN $ids AND status <> 'closed'
                        AND end_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 7 DAY)"
                )->fetchColumn();
                // Milestones (3.3.0) - its own try: the table may predate Verification.
                try {
                    $pj['milestones_week'] = (int)$conn->query(
                        "SELECT COUNT(*) FROM project_milestones
                          WHERE project_id IN $ids AND done_date IS NULL
                            AND due_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 7 DAY)"
                    )->fetchColumn();
                } catch (Throwable) { /* no milestones yet */ }
                // The card's "this week" number counts PROJECTS with a stage ending or a milestone
                // due in the next 7 days (discussion #388) - what its link opens. It used to add
                // stages and milestones up, so one project with two dates counted twice.
                // TRAP: api/projects/list.php (dates_week) asks the same question - change both together.
                $pjWeekIds = $conn->query(
                    "SELECT DISTINCT project_id FROM project_stages
                      WHERE project_id IN $ids AND status <> 'closed'
                        AND end_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 7 DAY)"
                )->fetchAll(PDO::FETCH_COLUMN);
                try {
                    $pjWeekIds = array_merge($pjWeekIds, $conn->query(
                        "SELECT DISTINCT project_id FROM project_milestones
                          WHERE project_id IN $ids AND done_date IS NULL
                            AND due_date BETWEEN {$todaySql} AND DATE_ADD({$todaySql}, INTERVAL 7 DAY)"
                    )->fetchAll(PDO::FETCH_COLUMN));
                } catch (Throwable) { /* no milestones yet */ }
                $pj['projects_week'] = count(array_unique(array_map('intval', $pjWeekIds)));
            }
            $pj['show'] = true;
        } catch (Throwable) {
            $pj['show'] = false;   // tables not there yet - draw nothing rather than zeroes
        }
    }
    $pj['allowed'] = $pjAllowed;
    $projectsWt = $pj;

    // -- Workflows --
    // A failing workflow is silent by design: the engine swallows its own errors
    // so a broken rule can never break the ticket save that triggered it. Which
    // is correct — and means nothing tells you it's broken. This card is that
    // "something".
    //
    // Real runs only (is_dry_run = 0): a dry run is a person testing, and its
    // failures are expected, not an incident.
    $wf = [
        'failed_24h'      => 0,
        'aborted_24h'     => 0,
        'dead_webhooks'   => 0,
        'attention_24h'   => 0,    // runs where an action left a note (skipped part of its job)
        'attention_last'  => '',
        'worst'           => [],   // the workflows failing most, so the card names names
        'all_clear'       => true,
        'available'       => false,
    ];
    try {
        // GH #209: only the runs for companies this analyst can see - a failed
        // run's error and its workflow's name are another company's business.
        require_once __DIR__ . '/workflow_tenancy.php';
        [$weSql, $weArgs] = workflowExecutionFilter($conn, (int)$analystId, 'e.tenant_id');
        $q = $conn->prepare(
            "SELECT COUNT(*) FROM workflow_executions e
              WHERE e.status = 'failed' AND e.is_dry_run = 0
                AND e.started_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR$weSql"
        );
        $q->execute($weArgs);
        $wfFailed = $q->fetchColumn();
        $q = $conn->prepare(
            "SELECT COUNT(*) FROM workflow_executions e
              WHERE e.status = 'aborted' AND e.is_dry_run = 0
                AND e.started_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR$weSql"
        );
        $q->execute($weArgs);
        $wfAborted = $q->fetchColumn();

        // Which workflows, and what they're actually saying — an error message is
        // far more useful on the dashboard than a bare count.
        $q = $conn->prepare(
            "SELECT COALESCE(w.name, e.workflow_name, '(deleted workflow)') AS name,
                    COUNT(*) AS failures,
                    SUBSTRING_INDEX(GROUP_CONCAT(e.error_message ORDER BY e.id DESC SEPARATOR '||'), '||', 1) AS last_error
               FROM workflow_executions e
               LEFT JOIN workflows w ON w.id = e.workflow_id
              WHERE e.status IN ('failed','aborted') AND e.is_dry_run = 0
                AND e.started_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR$weSql
              GROUP BY name
              ORDER BY failures DESC
              LIMIT 3"
        );
        $q->execute($weArgs);
        $wfWorst = $q->fetchAll(PDO::FETCH_ASSOC);

        // Dead-lettered webhooks belong here too: the workflow itself "succeeded"
        // (it queued the send), so nothing else would ever surface the fact that
        // the message never arrived.
        $wfDead = 0;
        try {
            // Through the run that queued it, for the same company rule.
            $q = $conn->prepare(
                "SELECT COUNT(*) FROM webhook_deliveries d
"
                . ($weSql !== '' ? "                  LEFT JOIN workflow_executions e ON e.id = d.execution_id
" : '')
                . "                  WHERE d.status = 'dead'
                    AND d.updated_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR$weSql"
            );
            $q->execute($weArgs);
            $wfDead = (int)$q->fetchColumn();
        } catch (Exception) { /* table may not exist yet */ }

        // Runs that finished but left a note - an action skipped part of its job for a
        // reason somebody should fix (a tasks-only checklist on a ticket). Not broken, so
        // amber; matched on the step_log key WorkflowEngine::executeActionList writes.
        $q = $conn->prepare(
            "SELECT COUNT(*) AS n, SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(w.name, e.workflow_name, '') ORDER BY e.id DESC SEPARATOR '||'), '||', 1) AS last_name
               FROM workflow_executions e
               LEFT JOIN workflows w ON w.id = e.workflow_id
              WHERE e.status IN ('success','skipped') AND e.is_dry_run = 0
                AND e.step_log LIKE '%\"attention\":%'
                AND e.started_datetime >= UTC_TIMESTAMP() - INTERVAL 24 HOUR$weSql"
        );
        $q->execute($weArgs);
        $wfNote = $q->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'last_name' => ''];

        // GH #505: an access service's group change that failed - same as a dead webhook:
        // nothing else would tell anybody the person never got (or lost) their access.
        require_once __DIR__ . '/services/access_services.php';
        [$accFailed, $accLast] = AccessServicesService::failedRecently($conn);

        $wf = [
            'access_failed' => $accFailed,
            'access_last'   => $accLast,
            'failed_24h'    => (int)$wfFailed,
            'aborted_24h'   => (int)$wfAborted,
            'dead_webhooks' => $wfDead,
            'attention_24h' => (int)$wfNote['n'],
            'attention_last' => (string)($wfNote['last_name'] ?? ''),
            'worst'         => array_map(fn($r) => [
                'name'       => $r['name'],
                'failures'   => (int)$r['failures'],
                'last_error' => $r['last_error'],
            ], $wfWorst),
            'all_clear'     => ((int)$wfFailed + (int)$wfAborted + $wfDead + (int)$wfNote['n'] + $accFailed) === 0,
            'available'     => true,
        ];
    } catch (Exception) {
        // workflow_executions missing (pre-Database-Verify) — show nothing rather
        // than breaking the whole dashboard for every other module.
        $wf['available'] = false;
    }

    // Purchase orders (7.0.0 PO stage 2): waiting on me, overdue, stuck approvals, this
    // month's spend - PurchaseOrdersService::watchtowerSummary(), the same rules as the module.
    $poWt = ['allowed' => false];
    try {
        if (moduleIsEnabled($conn, 'purchase-orders') && ($analystId <= 0 || analystCanAccessModule($conn, $analystId, 'purchase-orders'))) {
            require_once __DIR__ . '/services/purchase_orders.php';
            if (PurchaseOrdersService::ready($conn) && $analystId > 0) $poWt = PurchaseOrdersService::watchtowerSummary($conn, (int)$analystId);
        }
    } catch (Throwable $e) {
        error_log('watchtower purchase orders: ' . $e->getMessage());   // never break the dashboard
        $poWt = ['allowed' => false];
    }

    // Logistics (#554): exceptions, overdue, delivered-not-received - LogisticsService::watchtowerSummary().
    $lgWt = ['allowed' => false];
    try {
        if (moduleIsEnabled($conn, 'logistics') && $analystId > 0 && analystCanAccessModule($conn, $analystId, 'logistics')) {
            require_once __DIR__ . '/services/logistics.php';
            if (LogisticsService::ready($conn)) $lgWt = LogisticsService::watchtowerSummary($conn, (int)$analystId);
        }
    } catch (Throwable $e) {
        error_log('watchtower logistics: ' . $e->getMessage());   // never break the dashboard
        $lgWt = ['allowed' => false];
    }

    // News (wiki News-Design): confirmations overdue and outstanding, live / scheduled / drafts -
    // NewsService::watchtowerSummary(), over the stories the analyst may see.
    $nwWt = ['allowed' => false];
    try {
        if (moduleIsEnabled($conn, 'news') && $analystId > 0 && analystCanAccessModule($conn, $analystId, 'news')) {
            require_once __DIR__ . '/services/news.php';
            if (NewsService::ready($conn)) $nwWt = NewsService::watchtowerSummary($conn, (int)$analystId);
        }
    } catch (Throwable $e) {
        error_log('watchtower news: ' . $e->getMessage());   // never break the dashboard
        $nwWt = ['allowed' => false];
    }

    // Major incidents: live ones, live ones missing a required role, ended in 30 days -
    // MajorIncidentsService::watchtowerSummary(), over the tickets the analyst may see.
    $miWt = ['allowed' => false];
    try {
        if (moduleIsEnabled($conn, 'major-incidents') && $analystId > 0 && analystCanAccessModule($conn, $analystId, 'major-incidents')) {
            require_once __DIR__ . '/services/major_incidents.php';
            if (MajorIncidentsService::ready($conn)) $miWt = MajorIncidentsService::watchtowerSummary($conn, (int)$analystId);
        }
    } catch (Throwable $e) {
        error_log('watchtower major incidents: ' . $e->getMessage());   // never break the dashboard
        $miWt = ['allowed' => false];
    }

    return [
        'morning_checks' => $morningChecks,
        'tickets'        => $tickets,
        'changes'        => $changes,
        'calendar'       => $calendar,
        'service_status' => $serviceStatus,
        'contracts'      => $contracts,
        'software'       => $software,
        'domains'        => $domainsWt,
        'purchase_orders' => $poWt,   // 7.0.0 PO stage 2
        'logistics'      => $lgWt,    // #554
        'news'           => $nwWt,    // News
        'major_incidents' => $miWt,
        'access'         => $accessWt,
        'knowledge'      => $knowledge,
        'assets'         => $assets,
        'tasks'          => $tasksWt,
        'projects'       => $projectsWt,
        'workflows'      => $wf,
        // Which cards this installation wants on screen. Every card is visible
        // unless somebody has said otherwise, so an install that never opens
        // Watchtower → Settings sees exactly what it saw before.
        // Domains is hidden outright from anybody who cannot open the module.
        // GH #217: and a card whose module is switched off for the install is
        // hidden from everybody (its 'module' in wtCardRegistry()).
        'cards'          => array_merge(wtVisibleCards($conn), ($dmAllowed ?? true) ? [] : ['domains' => false], $poWt['allowed'] ? [] : ['purchase_orders' => false], $lgWt['allowed'] ? [] : ['logistics' => false], $nwWt['allowed'] ? [] : ['news' => false], $miWt['allowed'] ? [] : ['major_incidents' => false], $acAllowed ? [] : ['access' => false], $pjAllowed ? [] : ['projects' => false],
                               array_map(fn() => false, array_filter(wtCardRegistry(), fn($c) => !moduleIsEnabled($conn, $c['module']))))
    ];
}
