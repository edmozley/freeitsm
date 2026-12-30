<?php
/**
 * GH #564 - suggesting a private reply template for everyone.
 *
 * An analyst's own template ("Mine" in the reply window) can be offered to the whole
 * service desk. Whoever holds Manage the shared reply templates (Cap::TICKETS_REPLY_
 * TEMPLATES - the people who already decide what goes in the shared list) gets a bell,
 * and on Tickets -> Settings -> Reply templates can Accept it (editing the wording and
 * the departments first, if they like) or Decline it with a reason. The analyst gets a
 * bell either way. Decided with @bigtrodat, 15 Dec 2026 - wiki Reply-Templates-For-Teams-Design.
 *
 * WHAT IS KEPT, AND WHY
 * ---------------------
 * The suggestion holds a COPY of the name and wording, taken when it was suggested.
 * The analyst may go on editing or even delete their private template; what the
 * decider reads is what was offered. Accepting creates a NEW shared template and
 * leaves the private one alone (answer 4: "kept" - never delete somebody's work).
 *
 * WHO MAY DO WHAT
 * ---------------
 *   suggest          - the template's owner only (replyTemplateWriteScope() === 'mine')
 *   list / accept /  - Cap::TICKETS_REPLY_TEMPLATES, checked by the endpoint
 *   decline
 *
 * TRAP: accepting goes through the same tenant rule as saving a shared template
 * (replyTemplateSharedTenantId()), so on a multi-company install the new template
 * lands in the DECIDER's company context, exactly as if they had typed it in.
 */

require_once __DIR__ . '/reply_templates.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/services/notifications.php';

/** Has Database Verification made the suggestions table yet? */
function replyTplSuggestReady(PDO $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT 1 FROM ticket_reply_template_suggestions LIMIT 0');
        $ready = true;
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

/**
 * The analysts who decide suggestions: active, with Manage the shared reply templates
 * (administrators hold every capability).
 *
 * @return int[]
 */
function replyTplSuggestDeciders(PDO $conn): array {
    $who = [];
    foreach ($conn->query('SELECT id FROM analysts WHERE COALESCE(is_active, 1) = 1')->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        if (analystHasCapability($conn, (int)$aid, Cap::TICKETS_REPLY_TEMPLATES)) $who[] = (int)$aid;
    }
    return $who;
}

/** An analyst's display name, for the bell's "by" line. */
function replyTplAnalystName(PDO $conn, int $analystId): string {
    $s = $conn->prepare('SELECT full_name FROM analysts WHERE id = ?');
    $s->execute([$analystId]);
    return (string)($s->fetchColumn() ?: '');
}

/**
 * Suggest one of your own templates for everyone.
 *
 * @param int    $templateId     the analyst's private template
 * @param mixed  $departmentIds  the departments it would be shown on ([] = every ticket)
 * @param string $note           why, in their words (optional, 500 characters at most)
 * @return int  the suggestion id
 * @throws RuntimeException  with a code the endpoint turns into a message:
 *         not_ready, not_yours, already_pending
 */
function replyTplSuggest(PDO $conn, int $analystId, int $templateId, $departmentIds, string $note): int {
    if (!replyTplSuggestReady($conn)) throw new RuntimeException('not_ready');
    if (replyTemplateWriteScope($conn, $analystId, $templateId) !== 'mine') throw new RuntimeException('not_yours');

    $p = $conn->prepare("SELECT id FROM ticket_reply_template_suggestions WHERE template_id = ? AND status = 'pending'");
    $p->execute([$templateId]);
    if ($p->fetchColumn()) throw new RuntimeException('already_pending');

    $t = $conn->prepare('SELECT name, body FROM ticket_reply_templates WHERE id = ?');
    $t->execute([$templateId]);
    $tpl = $t->fetch(PDO::FETCH_ASSOC);
    if (!$tpl) throw new RuntimeException('not_yours');

    $depts = replyTemplateCleanDepartmentIds($conn, $departmentIds);
    $note  = mb_substr(trim($note), 0, 500);

    $conn->prepare(
        "INSERT INTO ticket_reply_template_suggestions
             (template_id, analyst_id, name, body, department_ids, note, status, created_datetime)
         VALUES (?, ?, ?, ?, ?, ?, 'pending', UTC_TIMESTAMP())"
    )->execute([$templateId, $analystId, $tpl['name'], $tpl['body'], json_encode($depts), $note !== '' ? $note : null]);
    $id = (int)$conn->lastInsertId();

    // The bell for everyone who decides. Rule 1 in notify() drops the suggester if
    // they happen to hold the permission themselves.
    $by = replyTplAnalystName($conn, $analystId);
    foreach (replyTplSuggestDeciders($conn) as $aid) {
        NotificationsService::notify($conn, [
            'analyst_id'  => $aid,
            'event_type'  => 'reply_template.suggested',
            'entity_type' => 'reply_template_suggestion',
            'entity_id'   => $id,
            'title'       => (string)$tpl['name'],
            'body'        => $note !== '' ? $note : null,
            'actor_id'    => $analystId,
            'actor_name'  => $by,
        ]);
    }
    return $id;
}

/**
 * Suggestions for the settings tab, newest first, with who suggested and who decided.
 *
 * @param string $which  'pending' or 'decided' (the last 50 decisions)
 * @return array[]
 */
function replyTplSuggestionsList(PDO $conn, string $which = 'pending'): array {
    if (!replyTplSuggestReady($conn)) return [];
    $where = $which === 'decided' ? "s.status <> 'pending'" : "s.status = 'pending'";
    $order = $which === 'decided' ? 's.decided_datetime DESC, s.id DESC LIMIT 50' : 's.created_datetime DESC, s.id DESC';
    $rows = $conn->query(
        "SELECT s.id, s.template_id, s.analyst_id, s.name, s.body, s.department_ids, s.note, s.status,
                s.decided_by, s.decided_datetime, s.decline_reason, s.shared_template_id, s.created_datetime,
                a.full_name AS suggested_by_name, d.full_name AS decided_by_name
           FROM ticket_reply_template_suggestions s
      LEFT JOIN analysts a ON a.id = s.analyst_id
      LEFT JOIN analysts d ON d.id = s.decided_by
          WHERE $where
       ORDER BY $order"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $ids = json_decode((string)$r['department_ids'], true);
        $r['department_ids'] = is_array($ids) ? array_values(array_map('intval', $ids)) : [];
        foreach (['id', 'template_id', 'analyst_id', 'decided_by', 'shared_template_id'] as $k) {
            $r[$k] = $r[$k] === null ? null : (int)$r[$k];
        }
    }
    unset($r);
    return $rows;
}

/**
 * The private templates of this analyst that have a suggestion waiting - so the reply
 * window can say "Suggested" instead of offering to suggest it again.
 *
 * @return int[]  template ids
 */
function replyTplPendingForAnalyst(PDO $conn, int $analystId): array {
    if (!replyTplSuggestReady($conn)) return [];
    $s = $conn->prepare("SELECT template_id FROM ticket_reply_template_suggestions WHERE analyst_id = ? AND status = 'pending' AND template_id IS NOT NULL");
    $s->execute([$analystId]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Load one pending suggestion, or throw 'not_found' / 'already_decided'. */
function replyTplPending(PDO $conn, int $id): array {
    if (!replyTplSuggestReady($conn)) throw new RuntimeException('not_ready');
    $s = $conn->prepare('SELECT * FROM ticket_reply_template_suggestions WHERE id = ?');
    $s->execute([$id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('not_found');
    if ($row['status'] !== 'pending') throw new RuntimeException('already_decided');
    return $row;
}

/**
 * Accept: create a shared template from the (possibly edited) wording, shown on the
 * chosen departments. The analyst's private copy is left exactly as it is.
 *
 * The caller has checked Cap::TICKETS_REPLY_TEMPLATES.
 *
 * @param mixed $departmentIds  [] = every ticket
 * @return int  the new shared template's id
 */
function replyTplAccept(PDO $conn, int $deciderId, int $id, string $name, string $body, $departmentIds): int {
    $sug  = replyTplPending($conn, $id);
    $name = trim($name);
    if ($name === '')                  throw new RuntimeException('name_required');
    if (mb_strlen($name) > 100)        throw new RuntimeException('name_too_long');
    if (trim(strip_tags($body)) === '') throw new RuntimeException('body_required');
    $depts = replyTemplateCleanDepartmentIds($conn, $departmentIds);

    $conn->beginTransaction();
    try {
        // Claim it first, so two deciders pressing Accept at once make ONE template.
        $claim = $conn->prepare(
            "UPDATE ticket_reply_template_suggestions
                SET status = 'accepted', decided_by = ?, decided_datetime = UTC_TIMESTAMP()
              WHERE id = ? AND status = 'pending'"
        );
        $claim->execute([$deciderId, $id]);
        if ($claim->rowCount() !== 1) throw new RuntimeException('already_decided');

        $conn->prepare(
            "INSERT INTO ticket_reply_templates (name, body, analyst_id, tenant_id, is_active, display_order)
             VALUES (?, ?, NULL, ?, 1, 0)"
        )->execute([$name, $body, replyTemplateSharedTenantId($conn, $deciderId)]);
        $newId = (int)$conn->lastInsertId();
        replyTemplateSetDepartments($conn, $newId, $depts);

        $conn->prepare('UPDATE ticket_reply_template_suggestions SET shared_template_id = ?, department_ids = ? WHERE id = ?')
             ->execute([$newId, json_encode($depts), $id]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }

    replyTplTellSuggester($conn, $sug, $deciderId, 'accepted', $name);
    return $newId;
}

/**
 * Decline, with a reason the analyst will read. The caller has checked the capability.
 */
function replyTplDecline(PDO $conn, int $deciderId, int $id, string $reason): void {
    $sug    = replyTplPending($conn, $id);
    $reason = mb_substr(trim($reason), 0, 500);
    $s = $conn->prepare(
        "UPDATE ticket_reply_template_suggestions
            SET status = 'declined', decided_by = ?, decided_datetime = UTC_TIMESTAMP(), decline_reason = ?
          WHERE id = ? AND status = 'pending'"
    );
    $s->execute([$deciderId, $reason !== '' ? $reason : null, $id]);
    if ($s->rowCount() !== 1) throw new RuntimeException('already_decided');
    replyTplTellSuggester($conn, $sug, $deciderId, 'declined', (string)$sug['name'], $reason);
}

/** The bell back to whoever suggested it - accepted or declined, with the reason. */
function replyTplTellSuggester(PDO $conn, array $sug, int $deciderId, string $outcome, string $name, string $reason = ''): void {
    $to = (int)($sug['analyst_id'] ?? 0);
    if ($to <= 0) return;   // the suggester has since been deleted
    $locale = NotificationsService::languages($conn, [$to])[$to] ?? 'en';
    $body = $outcome === 'accepted'
        ? I18n::tFor($locale, 'common.bell.accepted')
        : I18n::tFor($locale, 'common.bell.declined') . ($reason !== '' ? ' ' . $reason : '');
    NotificationsService::notify($conn, [
        'analyst_id'  => $to,
        'event_type'  => 'reply_template.decided',
        'entity_type' => 'reply_template',
        'entity_id'   => (int)$sug['id'],
        'title'       => $name,
        'body'        => $body,
        'actor_id'    => $deciderId,
        'actor_name'  => replyTplAnalystName($conn, $deciderId),
    ]);
}
