<?php
/**
 * Turns workflow events into notifications (discussion #55).
 *
 * Hooked into WorkflowEngine::dispatch(), which is the single funnel every
 * event in the product already passes through. That is the whole reason this
 * feature is small: the events exist, 48 call sites already fire them, and this
 * file only has to answer two questions per event —
 *
 *   1. who should be told?
 *   2. what does it say?
 *
 * ⚠️ ADDING A NEW NOTIFICATION TYPE SHOULD NOT MEAN EDITING CALL SITES. If an
 * event already dispatches, add it to NotificationsService::types() and give it
 * a case below. If it does not dispatch yet, add the dispatch — workflows get
 * the new trigger for free, which is the right trade either way.
 */

require_once __DIR__ . '/services/notifications.php';
require_once __DIR__ . '/services/ticket_watchers.php';   // GH #277: watchers join the ticket events' audience
require_once __DIR__ . '/notification_actor.php';         // GH #365: who or what really made the change

/**
 * Who caused this? Resolved centrally rather than threaded through 48 dispatch
 * payloads - by NotificationActor (includes/notification_actor.php) since 5.8.0.
 *
 * TRAP (GH #365): it used to be the SESSION, full stop. A workflow assigning a team
 * inside somebody's request was then announced as "Handed to your team by" that
 * person, and they were left out of their own team's notification. Whatever acts
 * now says so (the workflow engine, the mailbox import), and the session is only
 * the fallback. Returns [person id or 0, name] - the id only when a PERSON acted,
 * because it drives "never notify me about my own action".
 *
 * This is what makes "never notify me about my own action" possible at all. A
 * web request is caused by whoever is signed in; a cron run is caused by nobody,
 * which is correct — a system-generated SLA breach SHOULD reach the assignee
 * even though the assignee owns the ticket.
 *
 * Safe after session_start(['read_and_close' => true]): the array stays in
 * memory for the rest of the request even though the file lock is gone.
 */
function notificationsCurrentActor(): array
{
    $a = NotificationActor::current();
    return [NotificationActor::isPerson($a) ? (int)$a['id'] : 0, $a['name'] ?? null];
}

/**
 * Entry point from WorkflowEngine::dispatch().
 *
 * Never throws: a notification must not be able to break the thing that caused
 * it. Never re-enters: writing a notification dispatches nothing.
 *
 * @param string $event  the workflow event name, e.g. 'task.assigned'; anything not in NotificationsService::types() is ignored
 * @param array $payload  the event's dispatch payload, as passed to WorkflowEngine::dispatch()
 */
function notificationsHandleEvent(string $event, array $payload): void
{
    try {
        // Cheapest possible exit: most events are not notification types.
        $types = NotificationsService::types();
        if (!isset($types[$event])) {
            return;
        }
        // Rule 2 — bulk. Checked here as well as in notify() so a bulk run does
        // not pay for a recipient lookup per record.
        if (NotificationsService::inBulk()) {
            return;
        }

        [$actorId, $actorName] = notificationsCurrentActor();
        $actor = NotificationActor::current();   // the full detail, stored on the row (5.8.0)

        $conn       = connectToDatabase();
        $recipients = notificationsAudienceFor($conn, $event, $payload);
        if (!$recipients) {
            return;                       // unassigned, or we cannot tell who
        }

        $entityType = $types[$event]['entity'];
        $entity     = notificationsEntityFor($event, $payload, $entityType);
        if ($entity === null) {
            return;
        }

        // The assignment email (2.10.0) - its own personal switch, separate from
        // the bell's, because somebody can want the email and not the bell or
        // the other way round.
        if ($event === 'task.assigned') {
            notificationsTaskAssignedEmail($conn, $payload, $actorId, $actorName);
        }

        // GH #277: "Assigned to you" is news for the new assignee alone. A watcher
        // told about the same reassignment gets its own type, worded "reassigned",
        // with its own switch in their preferences.
        $newAssignee = $event === 'ticket.assigned' ? notificationsRecipientFor($event, $payload) : 0;

        // Only generated titles need a language. Resolve the ticket reference just
        // once even when many people watch it. English is already built above.
        $languages = in_array($entityType, ['project', 'domain'], true)
            ? NotificationsService::languages($conn, $recipients) : [];
        $byLanguage = ['en' => $entity];
        foreach ($recipients as $recipientId) {
            $type = ($event === 'ticket.assigned' && $recipientId !== $newAssignee) ? 'ticket.reassigned' : $event;
            // Rule 1 — your own action, applied PER PERSON. This is what makes a
            // multi-recipient event behave: comment on a task and the other four
            // people on it are told while you are not, rather than the whole
            // event being dropped because the actor happened to be in the list.
            // notify() enforces it authoritatively; this is the cheap pre-check.
            if ($actorId > 0 && $actorId === $recipientId) {
                continue;
            }
            // Each person's OWN toggles decide. Somebody who has turned status
            // changes off still gets the comments they left on.
            if (!NotificationsService::typeEnabled($conn, $recipientId, $type)) {
                continue;
            }
            $locale = $languages[$recipientId] ?? 'en';
            $byLanguage[$locale] ??= notificationsEntityFor($event, $payload, $entityType, $locale);
            $entity = $byLanguage[$locale];
            NotificationsService::notify($conn, [
                'analyst_id'  => $recipientId,
                'event_type'  => $type,
                'entity_type' => $entityType,
                'entity_id'   => $entity['id'],
                'entity_ref'  => $entity['ref'],
                'title'       => $entity['title'],
                'body'        => notificationsBodyFor($event, $actorName, $payload, $conn),
                'actor_id'    => $actorId,
                'actor_name'  => $actorName,
                'actor'       => $actor,
                'reason'      => notificationsReasonFor($conn, $event, $payload, $recipientId),   // "why you" (5.8.0)
            ]);
        }
    } catch (Throwable $e) {
        error_log('[notificationsHandleEvent] ' . $e->getMessage());
    }
}

/**
 * EVERYBODY who gets told about this event.
 *
 * ⭐ THE "WATCH/FOLLOW TABLE" THIS FILE PREDICTED NOW EXISTS. The note below used
 * to say the assignee was the only recipient, that "everyone who ever touched it"
 * was rejected because it is impossible to switch off, and that a watch/follow
 * table would be the answer — with this function the only place needing to
 * change. GH #89 built exactly that table for tasks: `task_collaborators` is a
 * DELIBERATE list of people, put there by hand, and removable. So the task events
 * that describe the task itself now reach the owner AND everybody involved.
 *
 * 🔴 THE DISTINCTION THAT KEEPS IT FROM BECOMING A FIREHOSE: an event about ONE
 * PERSON'S place on a task goes to that person alone. Being handed a task, or
 * being put on one, is news for the individual — sending "a task was assigned to
 * me" to four other people would be both noisy and false. Events about the TASK —
 * a comment, a status move, the due date, completion — go to everyone on it.
 *
 * Tickets now have that deliberate list too: WATCHERS (GH #277, ticket_watchers),
 * put there by hand and removable - never "who has touched it", the firehose that
 * was rejected. They join the ticket events below that the install chose
 * (Tickets -> Settings -> General), and a reassignment reaches them as
 * 'ticket.reassigned', never as "assigned to you".
 *
 * @param string $event  the workflow event name, e.g. 'task.comment_added' or 'ticket.team_assigned'
 * @param array $payload  the event's dispatch payload - reads notify_ids, task, team_id, ticket, domain or project from it
 * @return array<int> analyst ids, de-duplicated. Empty when nobody can be named.
 */
function notificationsAudienceFor(PDO $conn, string $event, array $payload): array
{
    // Projects (3.3.0): any project.* event that names its audience in notify_ids -
    // proposals (approvers / proposer), sign-offs, benefit reviews, the overdue
    // digest, nudges, scheduled reports. The dispatcher works out who, because
    // "who" is a Projects setting; without notify_ids the project manager is told.
    if (str_starts_with($event, 'project.') && array_key_exists('notify_ids', $payload)) {
        return array_values(array_unique(array_filter(array_map('intval', (array)($payload['notify_ids'] ?? [])))));
    }

    // Everyone on the task: the owner, plus the people listed as Involved.
    $taskWide = [
        'task.completed', 'task.comment_added',
        'task.status_changed', 'task.due_date_changed',
    ];

    if (in_array($event, $taskWide, true)) {
        $taskId = isset($payload['task']['id']) ? (int)$payload['task']['id'] : 0;
        $ids    = [];
        $owner  = isset($payload['task']['assignee_id']) ? (int)$payload['task']['assignee_id'] : 0;
        if ($owner > 0) {
            $ids[] = $owner;
        }
        if ($taskId > 0) {
            try {
                $stmt = $conn->prepare("SELECT analyst_id FROM task_collaborators WHERE task_id = ?");
                $stmt->execute([$taskId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $ids[] = (int)$id;
                }
            } catch (Exception) {
                // An install that has not run Database Verification since
                // upgrading has no table. The owner still gets told — a missing
                // table must narrow the audience, never empty it.
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    // A ticket landing in a team's queue goes to EVERY MEMBER of that team
    // (#1566). That is the whole point of the feature: the service desk does not
    // know who in Infrastructure handles what, so the team is told and whoever
    // picks it up assigns themselves.
    //
    // 🔑 Rule 1 is applied per person by the caller, so the analyst who did the
    // escalating is not told about their own action even when they are a member
    // of the receiving team.
    //
    // ⚠️ An empty team — or a missing table on an install that has not run
    // Database Verification — returns nobody, and nobody is notified. A missing
    // table must narrow the audience, never widen it.
    if ($event === 'ticket.team_assigned') {
        $teamId = isset($payload['team_id']) ? (int)$payload['team_id'] : 0;
        if ($teamId <= 0) {
            return [];
        }
        try {
            $stmt = $conn->prepare("SELECT analyst_id FROM analyst_teams WHERE team_id = ?");
            $stmt->execute([$teamId]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Exception) {
            return [];
        }
        return array_values(array_unique(array_filter($ids)));
    }

    $one = notificationsRecipientFor($event, $payload);
    $ids = $one > 0 ? [$one] : [];

    // GH #277: the ticket's WATCHERS hear about it too, for the events Tickets ->
    // Settings -> General ticks - each through their own preferences (applied by
    // the caller, as for the assignee), and only while they can still see the
    // ticket. array_unique: an assignee who also watches is told once.
    if (in_array($event, TicketWatchers::EVENTS, true)) {
        $ticketId = (int)($payload['ticket']['id'] ?? $payload['ticket_id'] ?? 0);
        $ids = array_merge($ids, TicketWatchers::audience($conn, $event, $ticketId));
    }
    return array_values(array_unique(array_filter($ids)));
}

/**
 * WHY this person is told - the bell's "Why you" (5.8.0). Follows the same rules as
 * notificationsAudienceFor(), so it can only ever name a reason that put them there.
 * Stored on the row (notifications.reason) because it is known only now: by the time
 * somebody asks, they may have left the team or stopped watching.
 *
 * Returns a stable key the bell translates: new_owner, ticket_owner, team_member,
 * watcher, task_owner, task_involved, project, domain_owner, owner - or null.
 *
 * @param string $event  the workflow event name
 * @param array $payload  the event's dispatch payload
 * @param int $recipientId  the analyst being told
 */
function notificationsReasonFor(PDO $conn, string $event, array $payload, int $recipientId): ?string
{
    if (str_starts_with($event, 'project.') && array_key_exists('notify_ids', $payload)) return 'project';
    if ($event === 'ticket.team_assigned') return 'team_member';
    if (in_array($event, ['task.completed', 'task.comment_added', 'task.status_changed', 'task.due_date_changed'], true)) {
        return (isset($payload['task']['assignee_id']) && (int)$payload['task']['assignee_id'] === $recipientId) ? 'task_owner' : 'task_involved';
    }
    $one = notificationsRecipientFor($event, $payload);
    if ($one > 0 && $one === $recipientId) {
        if ($event === 'ticket.assigned') return 'new_owner';
        if (str_starts_with($event, 'ticket.')) return 'ticket_owner';
        if ($event === 'task.collaborator_added' || $event === 'task.collaborator_removed') return 'task_involved';
        if (str_starts_with($event, 'task.')) return 'task_owner';
        if (str_starts_with($event, 'domain.')) return 'domain_owner';
        return 'owner';
    }
    if (in_array($event, TicketWatchers::EVENTS, true)) return 'watcher';   // the only other way onto a ticket event
    return null;
}

/**
 * The ONE person an event is about, for events that are about one person.
 *
 * Kept separate from the audience above because these two answer different
 * questions: this one is "whose news is this?", and it is also what the
 * ticket events — which have no list of involved people — still use.
 *
 * @param string $event  the workflow event name, e.g. 'ticket.assigned'
 * @param array $payload  the event's dispatch payload - reads analyst_id, ticket, task, domain or project from it
 */
function notificationsRecipientFor(string $event, array $payload): int
{
    // On assignment the recipient is the NEW assignee, which is not yet the
    // value sitting in the ticket payload.
    if ($event === 'ticket.assigned') {
        return isset($payload['analyst_id']) ? (int)$payload['analyst_id'] : 0;
    }
    if (isset($payload['ticket']['assigned_analyst_id'])) {
        return (int)$payload['ticket']['assigned_analyst_id'];
    }

    /**
     * 🔴 COLLABORATORS MUST BE NAMED EXPLICITLY, BEFORE THE assignee_id FALLBACK
     * BELOW (GH #89). `task.collaborator_added` deliberately carries the OWNER in
     * `assignee_id` — that is what keeps stored workflows reading the field they
     * have always read — so without this branch the fallback would quietly send
     * "you were added to a task" to the owner instead of to the person who was
     * actually added. Both are real analysts and the notification would look
     * perfectly normal; only the recipient would be wrong.
     */
    if (($event === 'task.collaborator_added' || $event === 'task.collaborator_removed')
        && isset($payload['task']['collaborator_id'])) {
        return (int)$payload['task']['collaborator_id'];
    }

    if (isset($payload['task']['assignee_id'])) {
        return (int)$payload['task']['assignee_id'];
    }
    // Domains (#154): whoever owns the domain. An ownerless domain has no bell
    // to ring — the alert e-mail list is what covers those.
    if (isset($payload['domain']['owner_analyst_id'])) {
        return (int)$payload['domain']['owner_analyst_id'];
    }
    // Projects (3.2.0): the project manager. A project with none has nobody to tell.
    if (isset($payload['project']['owner_analyst_id'])) {
        return (int)$payload['project']['owner_analyst_id'];
    }
    return 0;
}

/**
 * Keep sentences together so translators can move names, dates and counts.
 * Project names, work item titles and references are always the author's words.
 */
function notificationsProjectDetail(string $event, array $payload, string $locale): string
{
    $tr = fn(string $key, array $args = []) => I18n::tFor($locale, 'projects.bell.' . $key, $args);
    $label = static function (string $prefix, string $value) use ($locale): string {
        $key = 'projects.' . $prefix . $value;
        $text = I18n::tFor($locale, $key);
        return is_string($text) && $text !== $key ? $text : $value;
    };
    $stage = $payload['stage']['name'] ?? '';
    $milestone = $payload['milestone']['name'] ?? '';
    $change = $payload['change_request'] ?? [];
    $days = (int)($payload['days_remaining'] ?? 0);
    $when = $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : 'days');
    switch ($event) {
        case 'project.health_changed':
            return $tr('health', [
                'from' => $label('health.', $payload['from'] ?? '?'),
                'to' => $label('health.', $payload['to'] ?? '?'),
            ]);
        case 'project.tolerance_breached':
            $kind = $payload['kind'] ?? '';
            $allowed = (int)$payload['allowed'];
            if ($kind === 'cost') {
                $key = ($payload['basis'] ?? '') === 'forecast' ? 'forecast' : 'cost';
                return $tr($key, ['over' => (int)$payload['over_pct'], 'allowed' => $allowed]);
            }
            if ($kind === 'risk') return $tr('risk', ['score' => (int)$payload['score'], 'allowed' => $allowed]);
            return $tr($kind === 'stage_time' ? 'late_stage' : 'late', [
                'days' => (int)$payload['late_days'], 'allowed' => $allowed,
            ]);
        case 'project.stage_due':
            return $tr('stage_' . $when, ['days' => $days, 'stage' => $stage]);
        case 'project.stage_closed':
            return $tr('stage_closed', ['stage' => $stage]);
        case 'project.milestone_due':
            return $tr('milestone_' . $when, ['days' => $days, 'milestone' => $milestone]);
        case 'project.milestone_missed':
            return $tr('missed', ['milestone' => $milestone]);
        case 'project.milestone_reached':
            return $tr('reached', ['milestone' => $milestone]);
        case 'project.signoff_requested':
            return $tr('signoff', ['title' => $payload['item']['title'] ?? '', 'stage' => $stage]);
        case 'project.tasks_overdue':
            $n = (int)($payload['count'] ?? 0);
            return $tr($n === 1 ? 'overdue_one' : 'overdue', ['count' => $n]);
        case 'project.report_drafted':
            return $tr('draft', ['title' => $payload['report']['title'] ?? '']);
        case 'project.approval_stalled':
            $kind = $payload['kind'] ?? '';
            if (!in_array($kind, ['proposal', 'change_request', 'signoff', 'report'], true)) $kind = 'decision';
            return $tr('waiting_' . $kind, [
                'days' => (int)($payload['waiting_days'] ?? 0), 'title' => $payload['item']['title'] ?? '',
            ]);
        case 'project.benefit_review_due':
            return $tr('benefit', ['title' => $payload['benefit']['title'] ?? '']);
        case 'project.proposal_submitted':
            return $tr('submitted');
        case 'project.proposal_decided':
            $status = $payload['proposal']['status'] ?? '';
            return $tr('proposal', ['status' => $status === '' ? $tr('decided') : $label('intake.status_', $status)]);
        case 'project.change_raised':
            return $tr('raised', ['ref' => $change['reference'] ?? '', 'title' => $change['title'] ?? '']);
        case 'project.change_decided':
            return $tr('change', [
                'ref' => $change['reference'] ?? '', 'status' => $label('control.status_', $change['status'] ?? ''),
                'title' => $change['title'] ?? '',
            ]);
        case 'project.raid_escalated':
            return $tr('escalated', [
                'type' => $label('raid.', $payload['raid']['type'] ?? ''), 'title' => $payload['raid']['title'] ?? '',
            ]);
        default:
            return '';
    }
}

/**
 * Display data for the row: id, human reference, and what it is about.
 *
 * @param string $event  the workflow event name, used to word domain and project titles
 * @param array $payload  the event's dispatch payload, holding the task, domain, project or ticket array
 * @param string $entityType  the notification type's entity: 'task', 'domain', 'project', or anything else for a ticket
 */
function notificationsEntityFor(string $event, array $payload, string $entityType, string $locale = 'en'): ?array
{
    if ($entityType === 'task') {
        $id = isset($payload['task']['id']) ? (int)$payload['task']['id'] : 0;
        if ($id <= 0) return null;
        return ['id' => $id, 'ref' => null, 'title' => $payload['task']['title'] ?? null];
    }

    if ($entityType === 'domain') {
        $id = isset($payload['domain']['id']) ? (int)$payload['domain']['id'] : 0;
        if ($id <= 0) return null;
        // The title says what happened, because the domain name alone does not.
        $name = (string)($payload['domain']['name'] ?? '');
        $tr = fn(string $key, array $args = []) => I18n::tFor($locale, 'domains.bell.' . $key, $args);
        if ($event === 'domain.changed') {
            $summary = $payload['summary'] ?? $tr('changed');
            if (!empty($payload['changes'])) {
                // Use the structured diff. Old and new DNS records are data, even
                // when one happens to contain the same word as a field name.
                $fields = ['registrar' => 'registrar_name', 'dns_ns' => 'dns_nameservers',
                    'mx' => 'dns_mx', 'spf' => 'dns_spf', 'dmarc' => 'dns_dmarc'];
                $parts = [];
                foreach ($payload['changes'] as $change) {
                    $field = (string)$change['field'];
                    $key = 'domains.hist.f.' . ($fields[$field] ?? $field);
                    $label = I18n::tFor($locale, $key);
                    $parts[] = ($label === $key ? $field : $label) . ': ' . $change['old'] . ' → ' . $change['new'];
                }
                $summary = implode('; ', $parts);
            }
            $title = $name . ': ' . mb_substr((string)$summary, 0, 200);
        } elseif ($event === 'domain.certificate_issued') {
            // A routine renewal by the same issuer is not an alert.
            $kind = (string)($payload['kind'] ?? 'renewal');
            if ($kind !== 'new_name' && $kind !== 'new_issuer') return null;
            $value = $kind === 'new_name' ? ($payload['new_names'] ?? '') : ($payload['issuers'] ?? '');
            $title = $name . ': ' . $tr($kind, ['value' => mb_substr((string)$value, 0, 150)]);
        } elseif ($event === 'domain.finding_review_due') {
            $title = $name . ': ' . $tr('review', ['finding' => $payload['finding_key'] ?? '']);
        } else {
            $d = (int)($payload['days_remaining'] ?? 0);
            $what = $event === 'domain.ssl_expiring' ? 'certificate' : 'registration';
            $when = $d < 0 ? '_expired' : ($d === 0 ? '_today' : '_expires');
            $title = $name . ' - ' . $tr($what . $when, ['days' => abs($d)]);
        }
        return ['id' => $id, 'ref' => mb_substr($name, 0, 64), 'title' => $title];
    }

    if ($entityType === 'project') {
        $id = isset($payload['project']['id']) ? (int)$payload['project']['id'] : 0;
        if ($id <= 0) return null;
        // As with domains, the title says what happened - the name alone does not.
        $name = (string)($payload['project']['name'] ?? '');
        $detail = notificationsProjectDetail($event, $payload, $locale);
        $title = $detail === '' ? $name : $name . ': ' . $detail;
        return ['id' => $id, 'ref' => (string)($payload['project']['code'] ?? ''), 'title' => mb_substr($title, 0, 255)];
    }

    $id = isset($payload['ticket']['id']) ? (int)$payload['ticket']['id'] : 0;
    if ($id <= 0) return null;

    // The ticket number is not in the dispatch payload, and it is what makes the
    // notification recognisable at a glance. One small read, and only once the
    // rules have already decided this notification is going to be written.
    $ref = null;
    try {
        $conn = connectToDatabase();
        $stmt = $conn->prepare("SELECT ticket_number FROM tickets WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $found = $stmt->fetchColumn();
        if ($found !== false && $found !== null && $found !== '') {
            $ref = (string)$found;
        }
    } catch (Exception) {
        // A missing reference is cosmetic; the notification is still useful.
    }

    return ['id' => $id, 'ref' => $ref, 'title' => $payload['ticket']['subject'] ?? null];
}

/**
 * The one-line description.
 *
 * Kept as translatable keys resolved at render time rather than baked English in
 * the database — otherwise a row written today reads in whatever language the
 * writer happened to be using, forever.
 *
 * @param string $event  the workflow event name (not used - the bell picks the wording by event at render time)
 * @param ?string $actorName  the display name of whoever caused the event; null when nobody did (e.g. cron)
 */
function notificationsBodyFor(string $event, ?string $actorName, array $payload = [], ?PDO $conn = null): string
{
    /* WHAT CHANGED, for the two task events where the title alone says nothing:
       "moved it to Done", "changed the due date to 24 Oct". Stored as JSON
       ({"to": ...}) - a VALUE, not a sentence - so the bell still words it in the
       reader's own language. A row without it (older ones) gets the plain wording.
       Everything else keeps storing the actor's name, as it always has. */
    if ($event === 'task.status_changed' && $conn && !empty($payload['task']['status_id'])) {
        try {
            $s = $conn->prepare("SELECT name FROM task_statuses WHERE id = ?");
            $s->execute([(int)$payload['task']['status_id']]);
            $name = $s->fetchColumn();
            if ($name !== false) return json_encode(['to' => (string)$name]);
        } catch (Throwable) { /* fall through to the plain wording */ }
    }
    if ($event === 'task.due_date_changed') {
        return json_encode(['to' => (string)($payload['task']['due_date'] ?? ''), 'kind' => 'date']);
    }
    return $actorName !== null ? $actorName : '';
}

/**
 * "A task has been assigned to you", by email - for an analyst who has turned on
 * Preferences -> Notifications -> "Email me when a task is assigned to me"
 * (user_preferences.task_assigned_email = 'on'; off unless they ask).
 *
 * Rides on task.assigned, which fires on creation with an assignee and on every
 * reassignment, from every path that assigns a task (the board, the API, a
 * workflow, a repeat). The same rules as the bell where they apply: never for
 * your own action, and not during a bulk run (the caller returns before here).
 *
 * Sent through ssSendSystemEmail() - the first mailbox able to send, the same
 * route the portal and the training reminders use - and logged in the send log
 * under 'task'. Written in the RECIPIENT's interface language, not the language
 * of whoever did the assigning. Never throws.
 *
 * @param array $payload  the task.assigned payload - task.id and task.assignee_id are read
 * @param int $actorId  the analyst who did the assigning; 0 for none. No email when they assigned themselves
 * @param ?string $actorName  their display name for the heading; null gives the plain wording
 */
function notificationsTaskAssignedEmail(PDO $conn, array $payload, int $actorId, ?string $actorName): void
{
    try {
        $taskId   = isset($payload['task']['id']) ? (int)$payload['task']['id'] : 0;
        $assignee = isset($payload['task']['assignee_id']) ? (int)$payload['task']['assignee_id'] : 0;
        if ($taskId <= 0 || $assignee <= 0 || $assignee === $actorId) {
            return;
        }

        $prefs = $conn->prepare("SELECT preference_key, preference_value FROM user_preferences
                                  WHERE analyst_id = ? AND preference_key IN ('task_assigned_email', 'interface_language')");
        $prefs->execute([$assignee]);
        $p = $prefs->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        if (($p['task_assigned_email'] ?? '') !== 'on') {
            return;
        }

        $a = $conn->prepare("SELECT email, full_name FROM analysts WHERE id = ? AND is_active = 1");
        $a->execute([$assignee]);
        $analyst = $a->fetch(PDO::FETCH_ASSOC);
        $to = $analyst ? trim((string)$analyst['email']) : '';
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $t = $conn->prepare("SELECT t.title, t.start_date, t.due_date, tp.name AS priority, pt.title AS parent_title
                               FROM tasks t
                               LEFT JOIN task_priorities tp ON tp.id = t.priority_id
                               LEFT JOIN tasks pt ON pt.id = t.parent_task_id
                              WHERE t.id = ?");
        $t->execute([$taskId]);
        $task = $t->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            return;
        }

        require_once __DIR__ . '/i18n.php';
        require_once __DIR__ . '/public_url.php';
        require_once __DIR__ . '/self_service_email.php';
        $loc = (string)($p['interface_language'] ?? 'en');
        $tr  = fn(string $k, array $args = []) => I18n::tFor($loc, 'tasks.email.' . $k, $args);
        $h   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $day = fn($d) => $d ? date('j M Y', strtotime((string)$d)) : '';

        $title   = (string)$task['title'];
        $subject = $tr('assigned_subject', ['title' => $title]);
        $heading = $actorName
            ? $tr('assigned_by', ['actor' => $actorName])
            : $tr('assigned_plain');
        $url = publicAbsoluteUrl($conn, NotificationsService::linkFor('task', $taskId) ?? ('tasks/?task=' . $taskId));

        $rows = '';
        foreach ([
            [$tr('subtask_of'), $task['parent_title'] ?? ''],
            [$tr('priority'),   $task['priority'] ?? ''],
            [$tr('start'),      $day($task['start_date'] ?? null)],
            [$tr('due'),        $day($task['due_date'] ?? null)],
        ] as [$label, $value]) {
            if ((string)$value === '') continue;
            $rows .= '<tr><td style="padding:3px 16px 3px 0;color:#6b7280;">' . $h($label) . '</td>'
                   . '<td style="padding:3px 0;color:#111827;">' . $h($value) . '</td></tr>';
        }

        $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.5;color:#111827;max-width:560px;">'
              . '<p style="margin:0 0 6px;color:#6b7280;">' . $h($heading) . '</p>'
              . '<p style="margin:0 0 14px;font-size:18px;font-weight:600;">' . $h($title) . '</p>'
              . ($rows !== '' ? '<table style="border-collapse:collapse;margin:0 0 18px;font-size:14px;">' . $rows . '</table>' : '')
              . '<p style="margin:0 0 22px;"><a href="' . $h($url) . '" style="display:inline-block;padding:9px 18px;background:#7c3aed;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">'
              . $h($tr('open')) . '</a></p>'
              . '<p style="margin:0;font-size:12px;color:#9ca3af;">' . $h($tr('why')) . '</p>'
              . '</div>';

        ssSendSystemEmail($conn, $to, $subject, $html, 'task');
    } catch (Throwable $e) {
        error_log('[notificationsTaskAssignedEmail] ' . $e->getMessage());
    }
}
