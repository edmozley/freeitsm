<?php
/**
 * Canned responses — the reply text an analyst inserts instead of retyping it.
 *
 * WHY THIS IS SHARED
 * ------------------
 * Three callers need the same two answers ("which templates may this analyst see?"
 * and "what does this one say for this ticket?"): the settings tab, the reply box
 * picker, and the render endpoint behind it. Two copies of the visibility rule is
 * the dangerous duplication — nothing breaks when they drift, one of them just
 * quietly shows an analyst somebody else's private templates.
 *
 * MERGE CODES ARE DELIBERATELY THE SAME ONES AS THE AUTOMATED EMAILS
 * -----------------------------------------------------------------
 * [requester_first_name], [ticket_reference] and friends already exist for
 * ticket_email_templates, resolved by buildTicketMergeData() in template_email.php.
 * This reuses that builder rather than defining a second vocabulary — an admin who
 * has written one kind of template can write the other without relearning anything,
 * and a merge code added there works here for free.
 *
 * ...BUT THE ESCAPING IS NOT THE SAME, AND THAT IS THE WHOLE POINT
 * ---------------------------------------------------------------
 * resolveMergeCodes() in template_email.php substitutes raw; since 5.1.0 its caller,
 * sendTemplateEmail(), escapes the values first for an HTML body too. Here it matters most: a canned response is merged and then dropped into the analyst's
 * TinyMCE editor and re-rendered in the inbox, and `requester_name` ultimately comes
 * from the From header of an email a stranger sent us. A requester called
 * `<img src=x onerror=...>` would otherwise be running script in the analyst's
 * browser at the moment they try to answer them. So every VALUE is escaped before it
 * is merged into the template's HTML — the template body is trusted (an analyst
 * authored it), the values substituted into it never are.
 */

require_once __DIR__ . '/template_email.php';
require_once __DIR__ . '/tenancy.php';

/**
 * The merge codes offered in the UI, in the order they are listed.
 *
 * A subset of buildTicketMergeData()'s keys: the ones that make sense mid-conversation
 * in something a human is about to send. [closed_date] is omitted on purpose — you are
 * not usually typing a canned response into a ticket that is already closed.
 */
function replyTemplateMergeCodes(): array {
    return [
        'requester_first_name' => 'Requester first name',
        'requester_name'       => 'Requester full name',
        'requester_email'      => 'Requester email',
        'ticket_reference'     => 'Ticket reference',
        // Resolves to an absolute link to the requester's own view of the ticket.
        // Worth having mid-conversation ("you can track this here"), and it costs
        // nothing to offer because buildTicketMergeData() already produces it.
        'ticket_url'           => 'Link to the ticket (portal)',
        'ticket_subject'       => 'Ticket subject',
        'ticket_status'        => 'Ticket status',
        'ticket_priority'      => 'Ticket priority',
        'analyst_name'         => 'Your name',
        'department_name'      => 'Department',
        'created_date'         => 'Date raised',
    ];
}

/**
 * Resolve a template body against a ticket, escaping every substituted value.
 *
 * Returns the body unchanged when the ticket can't be read — a template full of
 * literal [requester_first_name] is obviously wrong to the analyst about to send it,
 * whereas silently blanking the codes looks like a finished sentence and gets sent.
 *
 * @param string $body  the template text with [merge_code] placeholders (trusted HTML; the values put in are escaped)
 */
function renderReplyTemplate(PDO $conn, string $body, int $ticketId): string {
    $merge = buildTicketMergeData($conn, $ticketId);
    if (!$merge) {
        return $body;
    }

    foreach ($merge as $code => $value) {
        // See the header: the template is trusted, the value is not.
        $safe = htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        $body = str_replace("[$code]", $safe, $body);
    }
    return $body;
}

/**
 * Every template this analyst may insert, shared first then their own.
 *
 * The visibility rule, in one place:
 *   - SHARED (analyst_id IS NULL) — resolved through getTenantConfigRows() like any
 *     other per-company config list, so a company sees the global defaults it has not
 *     hidden plus the ones it added. Degrades to "all rows" on a single-company
 *     install, which is exactly today's behaviour.
 *   - PRIVATE (analyst_id = me) — never filtered by tenant: it is one person's own
 *     text, it follows them to whichever company they are looking at.
 *
 * An administrator gets no special sight of other people's private templates. There is
 * deliberately no branch here that could give them any.
 *
 * @param bool $activeOnly  true for active templates only (inserting); false for every one (managing them)
 * @return array rows with an extra 'scope' => 'shared'|'mine'
 */
function replyTemplatesVisibleTo(PDO $conn, int $analystId, bool $activeOnly = true): array {
    $activeWhere = $activeOnly ? 'is_active = 1 AND analyst_id IS NULL' : 'analyst_id IS NULL';

    $shared = getTenantConfigRows(
        $conn,
        'ticket_reply_templates',
        'reply_template',
        getActiveTenantId($conn, $analystId),
        'id, name, body, display_order, is_active',
        $activeWhere,
        'display_order, name'
    );
    // GH #565: the departments each shared one is shown on ([] = every ticket).
    $deptMap = replyTemplateDepartmentMap($conn, array_column($shared, 'id'));
    foreach ($shared as &$row) {
        $row['scope'] = 'shared';
        $row['department_ids'] = $deptMap[(int)$row['id']] ?? [];
    }
    unset($row);

    $sql = "SELECT id, name, body, display_order, is_active
            FROM ticket_reply_templates
            WHERE analyst_id = ?" . ($activeOnly ? " AND is_active = 1" : "") . "
            ORDER BY display_order, name";
    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute([$analystId]);
        $mine = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception) {
        $mine = [];
    }
    foreach ($mine as &$row) { $row['scope'] = 'mine'; }
    unset($row);

    return array_merge($shared, $mine);
}

/**
 * May this analyst write to this template?
 *
 * Returns one of: 'shared' (needs the capability), 'mine' (owns it), or null (must be
 * refused). Kept as a lookup rather than a boolean so the caller can tell "you may not
 * touch this" apart from "you need the settings permission for this one", and so the
 * privilege-escalation case has a single home: a template you own is yours to edit,
 * but turning it INTO a shared one is a settings action and re-checks the capability
 * at the call site.
 *
 * @param int $templateId  the ticket_reply_templates id
 */
function replyTemplateWriteScope(PDO $conn, int $analystId, int $templateId): ?string {
    try {
        $stmt = $conn->prepare("SELECT analyst_id FROM ticket_reply_templates WHERE id = ?");
        $stmt->execute([$templateId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception) {
        return null;
    }
    if (!$row) return null;

    if ($row['analyst_id'] === null)              return 'shared';
    if ((int)$row['analyst_id'] === $analystId)   return 'mine';
    return null;   // somebody else's private template — invisible AND untouchable
}

/* ===================================================================================
 * GH #565 - which departments a SHARED template is shown on
 * ===================================================================================
 *
 * ticket_reply_template_departments holds one row per template and department. No
 * rows means "every ticket" - which is what every template had before this, so an
 * upgrade changes nothing. The reply window puts the templates for every ticket and
 * for the ticket's own department first, and folds the rest under "Other
 * departments" (decided by @bigtrodat, 15 Dec 2026 - folded, never hidden).
 *
 * TRAP: this is about ORDER in the picker, not access. A template limited to HR is
 * still insertable on any ticket (render_reply_template.php does not look at it) -
 * hiding it there would only break "Other departments".
 *
 * TRAP: the foreign keys in freeitsm.sql exist on a fresh install only; Database
 * Verification does not add them. So delete_reply_template.php removes the links
 * itself, and every read joins `departments` so a deleted department's leftover
 * row never counts.
 */

/**
 * Has Database Verification created the department links table yet? Until it has,
 * every template is for every ticket, exactly as before.
 */
function replyTemplateDeptLinksReady(PDO $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT 1 FROM ticket_reply_template_departments LIMIT 0');
        $ready = true;
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

/**
 * The departments each template is shown on.
 *
 * @param int[] $templateIds  template ids to look up
 * @return array<int,int[]>  template id => department ids (sorted); a template with none is left out
 */
function replyTemplateDepartmentMap(PDO $conn, array $templateIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $templateIds), fn($i) => $i > 0)));
    if (!$ids || !replyTemplateDeptLinksReady($conn)) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT l.template_id, l.department_id
           FROM ticket_reply_template_departments l
           JOIN departments d ON d.id = l.department_id
          WHERE l.template_id IN ($in)
          ORDER BY l.template_id, l.department_id"
    );
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['template_id']][] = (int)$r['department_id'];
    }
    return $map;
}

/**
 * Keep only department ids that exist. Anything else in the request - a typo, a
 * deleted department, a string - is dropped rather than refused: the result is
 * still a valid choice, and "every ticket" is what an empty list means.
 *
 * @param mixed $raw  what the request sent (expected: a list of ids)
 * @return int[]
 */
function replyTemplateCleanDepartmentIds(PDO $conn, $raw): array {
    if (!is_array($raw)) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn($i) => $i > 0)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT id FROM departments WHERE id IN ($in) ORDER BY id");
    $stmt->execute($ids);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Replace the departments a shared template is shown on. An empty list = every ticket.
 * Does nothing before Database Verification has made the table (the template then
 * stays for every ticket, which is the safe reading).
 *
 * @param int[] $departmentIds  already cleaned with replyTemplateCleanDepartmentIds()
 */
function replyTemplateSetDepartments(PDO $conn, int $templateId, array $departmentIds): void {
    if (!replyTemplateDeptLinksReady($conn)) return;
    $conn->prepare('DELETE FROM ticket_reply_template_departments WHERE template_id = ?')->execute([$templateId]);
    $ins = $conn->prepare('INSERT INTO ticket_reply_template_departments (template_id, department_id) VALUES (?, ?)');
    foreach ($departmentIds as $d) $ins->execute([$templateId, (int)$d]);
}

/**
 * The department of the ticket being answered - only when this analyst may open the
 * ticket. Anything else answers null, which puts every department-limited template
 * under "Other departments" (never an error: the picker still works).
 *
 * @param int $ticketId  the ticket in the reply window (0 = none, e.g. a new email)
 */
function replyTemplateTicketDepartment(PDO $conn, int $analystId, int $ticketId): ?int {
    if ($ticketId <= 0) return null;
    try {
        if (!analystCanAccessTicket($conn, $analystId, $ticketId)) return null;
        $stmt = $conn->prepare('SELECT department_id FROM tickets WHERE id = ?');
        $stmt->execute([$ticketId]);
        $d = $stmt->fetchColumn();
        return ($d === false || $d === null) ? null : (int)$d;
    } catch (Throwable) {
        return null;
    }
}

/**
 * The active departments, for the "Shown on" choice and the picker's labels.
 *
 * @return array<int,array{id:int,name:string}>
 */
function replyTemplateDepartmentList(PDO $conn): array {
    try {
        $rows = $conn->query('SELECT id, name, is_active FROM departments ORDER BY display_order, name')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'is_active' => (int)($r['is_active'] ?? 1)], $rows);
}

/**
 * Which company a SHARED template written now belongs to, following the ticket_types
 * rule (design section 7): the MSP/Default context authors global defaults (tenant_id
 * NULL); a client context authors that company's own. One home for the rule, because
 * save_reply_template.php and accepting a suggestion (GH #564) both create shared ones.
 *
 * @param int $analystId  whoever is writing it - their active company decides
 */
function replyTemplateSharedTenantId(PDO $conn, int $analystId): ?int {
    $multi        = isMultiTenant($conn);
    $activeId     = getActiveTenantId($conn, $analystId);
    $isDefaultCtx = (!$multi || $activeId === getDefaultTenantId($conn));
    return $isDefaultCtx ? null : $activeId;
}
