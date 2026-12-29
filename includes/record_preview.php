<?php
/**
 * At-a-glance previews of a linked record (discussion #91).
 *
 * dschipfel asked for linked records to be clickable; that shipped. He then
 * asked for a preview so you can see what is on the other end of a link without
 * leaving the page, named the relationships that matter most, and asked for the
 * fields listed below. Read-only, by his request: "allowing edits from the
 * preview would add complexity and could increase the risk of accidental
 * changes."
 *
 * 🔴 A PREVIEW IS A READ. Everything here is a way to see a record you are
 * looking at a link to — and a link can be to something you are not allowed to
 * open. So every type checks BOTH the module and the record itself, and an
 * unreachable record returns exactly what a non-existent one returns: null.
 * Telling the two apart would confirm that a record exists, which is the thing
 * the check is there to withhold.
 *
 * ⚠️ ONE function per type, all reached through recordPreview(). Wiring a
 * preview into a new screen must never mean writing a new query.
 *
 * The fields are the ones promised in the discussion, so they are listed here
 * as the contract they are:
 *
 *   Ticket            number, subject, status, priority, who it is with, requester
 *   Task              title, status, assignee, due date, subtask progress
 *   Change            title, status, risk, planned window
 *   Problem           number, title, status, how many tickets are attached
 *   Asset             tag, make and model, serial, who holds it, warranty
 *   Contract          number, supplier, renewal date
 *   Knowledge article title, and the opening lines
 *
 * Added for Global Search's results (design D8), and usable on any page:
 *
 *   Project           name, status, health, owner, dates, company
 *   Document          name, type, size, what it is attached to, who uploaded it and when
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/entity_links.php';

/** The types a preview can be asked for, and the module each needs. */
const RECORD_PREVIEW_MODULES = [
    'ticket'            => 'tickets',
    'task'              => 'tasks',
    'change'            => 'changes',
    'problem'           => 'problems',
    'asset'             => 'assets',
    'contract'          => 'contracts',
    'knowledge_article' => 'knowledge',
    'domain'            => 'domains',
    'purchase_order'    => 'purchase-orders',
    'shipment'          => 'logistics',   // #554
    'news_story'        => 'news',        // wiki News-Design
    'major_incident'    => 'major-incidents',
    'project'           => 'projects',
    'cmdb_object'       => 'cmdb',        // GH #651: a configuration item, for the workspace's side panel
    // A document belongs to no one module: it is seen through the records it is
    // attached to, each judged with its own module (recordPreviewDocument()).
    'document'          => null,
];

/**
 * A preview, or NULL when the type is unknown, the record does not exist, or
 * this analyst may not see it. One answer for all three, deliberately.
 *
 * @param string $type  the record type, a RECORD_PREVIEW_MODULES key such as 'ticket' or 'knowledge_article'
 * @param int $id  the record's id; 0 or less gives null
 */
function recordPreview(PDO $conn, int $analystId, string $type, int $id): ?array
{
    if ($id <= 0 || !array_key_exists($type, RECORD_PREVIEW_MODULES)) {
        return null;
    }
    // The module gate first: somebody with no access to Assets should not learn
    // anything about one, however they arrived at the link. A type with no module
    // of its own (a document) is gated, per parent, by its own function.
    $module = RECORD_PREVIEW_MODULES[$type];
    if ($module !== null && !analystCanAccessModule($conn, $analystId, $module)) {
        return null;
    }

    $fn = 'recordPreview' . str_replace(' ', '', ucwords(str_replace('_', ' ', $type)));
    if (!function_exists($fn)) {
        return null;
    }
    $preview = $fn($conn, $analystId, $id);
    if ($preview === null) {
        return null;
    }

    $preview['type'] = $type;
    $preview['id']   = $id;
    // A type function may set its own url; false = no Open link at all.
    $preview['url']  = array_key_exists('url', $preview)
        ? ($preview['url'] === false ? null : $preview['url'])
        : entityLink($type, $id);
    return $preview;
}

/**
 * Shorthand for one line of a preview.
 *
 * @param string $label  the field's label as shown
 * @param mixed $value  the value to show; null or an empty string leaves the field out
 * @param ?string $colour  a status colour for the dot (CSS colour); anything that is not a plain colour is dropped
 */
function rpField(string $label, $value, ?string $colour = null): ?array
{
    $value = is_string($value) ? trim($value) : $value;
    // An empty field is left out rather than shown blank. A preview is a glance;
    // six labels with nothing beside them is worse than three with something.
    if ($value === null || $value === '' ) {
        return null;
    }

    // 🔒 The colour is the ONE value that does not reach the browser as text —
    // it is written into a style attribute. Escaping stops it breaking OUT of
    // the attribute, but not from adding a second declaration INSIDE it, so
    // `red;background-image:url(https://elsewhere/beacon)` would still fetch
    // from elsewhere every time somebody glanced at a record. These come from
    // status settings rather than from a visitor, and every one on this install
    // is clean — but "the only people who can set it are trusted" is a fact
    // about today, and an import or a future screen can change it. A colour
    // that is not a colour is dropped, and the field renders without a dot.
    if ($colour !== null && !preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20}|rgba?\([0-9,.\s%]{5,40}\))$/', trim($colour))) {
        $colour = null;
    }

    return array_filter([
        'label'  => $label,
        'value'  => (string)$value,
        'colour' => $colour === null ? null : trim($colour),
    ], fn($v) => $v !== null);
}

/**
 * Drop the empties, so callers can just list every field they might have.
 *
 * @param array $fields  the fields from rpField(), nulls included - they are dropped
 */
function rpFields(array $fields): array
{
    return array_values(array_filter($fields));
}

// ── Ticket ──────────────────────────────────────────────────────────────────
// @param int $id  the tickets id
function recordPreviewTicket(PDO $conn, int $analystId, int $id): ?array
{
    // ⚠️ analystCanAccessTicket() is TENANCY only — it answers "is this ticket
    // in a company you can reach", not "may you read tickets". The module gate
    // in recordPreview() is the other half, and both are needed.
    if (!analystCanAccessTicket($conn, $analystId, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT t.ticket_number, t.subject,
                s.name AS status, s.colour AS status_colour,
                p.name AS priority, p.colour AS priority_colour,
                a.full_name AS assignee,
                -- The house form for a person's name; a preferred name wins when
                -- there is one, as it does everywhere else a requester is shown.
                COALESCE(NULLIF(TRIM(u.preferred_name), ''), u.display_name) AS requester
           FROM tickets t
      LEFT JOIN ticket_statuses s    ON s.id = t.status_id
      LEFT JOIN ticket_priorities p  ON p.id = t.priority_id
      LEFT JOIN analysts a           ON a.id = t.assigned_analyst_id
      LEFT JOIN users u              ON u.id = t.user_id
          WHERE t.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    return [
        'heading'  => trim(($r['ticket_number'] ?? '') . ' ' . ($r['subject'] ?? '')),
        'fields'   => rpFields([
            rpField(t('common.preview.status'),    $r['status'],   $r['status_colour']),
            rpField(t('common.preview.priority'),  $r['priority'], $r['priority_colour']),
            // ⚠️ The ANALYST only. A ticket carries no team of its own - there
            // is no assigned_team_id on the table - so there is nothing to fall
            // back to, unlike a task.
            rpField(t('common.preview.with'),      $r['assignee']),
            rpField(t('common.preview.requester'), $r['requester']),
        ]),
    ];
}

// ── Task ────────────────────────────────────────────────────────────────────
// @param int $id  the tasks id
function recordPreviewTask(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 analystCanAccessTask(), NOT activeTenantFilter(). The filter answers
    // "is this in the company I am CURRENTLY LOOKING AT", which is a view
    // setting, not a permission — so it refuses records the analyst is
    // perfectly entitled to open, and the refusal is indistinguishable from a
    // real one. Every module gates its own reads with these helpers; a preview
    // that were stricter would show a link and then deny what is behind it.
    if (!analystCanAccessTask($conn, $analystId, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT tk.title, tk.due_date,
                s.name AS status, s.colour AS status_colour,
                a.full_name AS assignee, tm.name AS team,
                (SELECT COUNT(*) FROM tasks c WHERE c.parent_task_id = tk.id) AS subtasks,
                (SELECT COUNT(*) FROM tasks c
                   JOIN task_statuses cs ON cs.id = c.status_id
                  WHERE c.parent_task_id = tk.id AND cs.is_closed = 1) AS subtasks_done
           FROM tasks tk
      LEFT JOIN task_statuses s ON s.id = tk.status_id
      LEFT JOIN analysts a      ON a.id = tk.assigned_analyst_id
      LEFT JOIN teams tm        ON tm.id = tk.assigned_team_id
          WHERE tk.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    $progress = (int)$r['subtasks'] > 0
        ? t('common.preview.subtask_progress', ['done' => (int)$r['subtasks_done'], 'total' => (int)$r['subtasks']])
        : null;

    return [
        'heading' => $r['title'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'),   $r['status'], $r['status_colour']),
            rpField(t('common.preview.assignee'), $r['assignee'] ?: $r['team']),
            rpField(t('common.preview.due'),      $r['due_date']),
            rpField(t('common.preview.subtasks'), $progress),
        ]),
    ];
}

// ── Change ──────────────────────────────────────────────────────────────────
// @param int $id  the changes id
function recordPreviewChange(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 The module's own gate, not the active-company filter. See the note on
    // recordPreviewTask() for why the difference matters.
    if (!analystCanAccessChange($conn, $analystId, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT c.title, c.risk_level, c.work_start_datetime, c.work_end_datetime,
                s.name AS status, s.colour AS status_colour
           FROM changes c
      LEFT JOIN change_statuses s ON s.id = c.status_id
          WHERE c.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // The planned window is two columns and reads as one fact.
    $window = null;
    if (!empty($r['work_start_datetime'])) {
        $window = substr((string)$r['work_start_datetime'], 0, 16);
        if (!empty($r['work_end_datetime'])) {
            $window .= ' → ' . substr((string)$r['work_end_datetime'], 0, 16);
        }
    }

    return [
        'heading' => $r['title'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'), $r['status'], $r['status_colour']),
            rpField(t('common.preview.risk'),   $r['risk_level']),
            rpField(t('common.preview.window'), $window),
        ]),
    ];
}

// ── Problem ─────────────────────────────────────────────────────────────────
// @param int $id  the problems id
function recordPreviewProblem(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 The module's own gate, not the active-company filter. See the note on
    // recordPreviewTask(). This is the one the live run caught: a ticket showed
    // a problem pill and the preview behind it refused, because the problem sat
    // in a company other than the one the analyst happened to be filtered to.
    if (!analystCanAccessProblem($conn, $analystId, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT p.problem_number, p.title,
                s.name AS status, s.colour AS status_colour,
                -- ⚠️ A JOIN TABLE, not a column on tickets. One problem can hold
                -- many tickets and the link is recorded in problem_tickets.
                (SELECT COUNT(*) FROM problem_tickets pt WHERE pt.problem_id = p.id) AS tickets
           FROM problems p
      LEFT JOIN problem_statuses s ON s.id = p.status_id
          WHERE p.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    return [
        'heading' => trim(($r['problem_number'] ?? '') . ' ' . ($r['title'] ?? '')),
        'fields'  => rpFields([
            rpField(t('common.preview.status'),  $r['status'], $r['status_colour']),
            // Shown even when zero: "no tickets attached" is a fact about a
            // problem worth knowing, unlike an empty due date.
            rpField(t('common.preview.tickets'), (string)(int)$r['tickets']),
        ]),
    ];
}

// ── Asset ───────────────────────────────────────────────────────────────────
// @param int $id  the assets id
function recordPreviewAsset(PDO $conn, int $analystId, int $id): ?array
{
    if (!analystCanAccessAsset($conn, $analystId, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT a.hostname, a.manufacturer, a.model, a.service_tag, a.warranty_expiry,
                ty.name AS type_name,
                -- ⚠️ An asset can be held by MORE THAN ONE person - a shared
                -- laptop, a meeting-room screen - so the count comes back with
                -- the name. Naming the most recent holder alone would say one
                -- person has something two people do.
                -- 🔴 Both kinds of holder, or the preview lies QUIETLY: the
                -- count below is COUNT(*) and includes analyst rows, so an
                -- analyst-held asset used to show a holder count of one with no name
                -- beside it. A blank where a name should be reads as a bug in
                -- the preview rather than as information.
                (SELECT COALESCE(NULLIF(TRIM(u.preferred_name), ''), u.display_name, ha.full_name)
                   FROM users_assets ua
                   LEFT JOIN users u     ON u.id  = ua.user_id
                   LEFT JOIN analysts ha ON ha.id = ua.analyst_id
                  WHERE ua.asset_id = a.id
                    AND (u.id IS NOT NULL OR ha.id IS NOT NULL)
                  ORDER BY ua.assigned_datetime DESC LIMIT 1) AS holder,
                (SELECT COUNT(*) FROM users_assets ua WHERE ua.asset_id = a.id) AS holders
           FROM assets a
      LEFT JOIN asset_types ty ON ty.id = a.asset_type_id
          WHERE a.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // The asset tag column only exists once Database Verification has run, so it
    // is fetched separately rather than naming it in the query above.
    $tag = null;
    require_once __DIR__ . '/asset_labels.php';
    if (assetLabelsSchemaReady($conn)) {
        $q = $conn->prepare("SELECT asset_tag FROM assets WHERE id = ?");
        $q->execute([$id]);
        $tag = $q->fetchColumn() ?: null;
    }

    $makeModel = trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? ''));

    return [
        'heading' => $r['hostname'] ?: ($tag ?: ($makeModel ?: ('#' . $id))),
        'fields'  => rpFields([
            rpField(t('common.preview.tag'),      $tag),
            rpField(t('common.preview.type'),     $r['type_name']),
            rpField(t('common.preview.model'),    $makeModel),
            rpField(t('common.preview.serial'),   $r['service_tag']),
            rpField(t('common.preview.held_by'),  (int)$r['holders'] > 1
                ? t('common.preview.held_by_many', ['name' => $r['holder'], 'n' => (int)$r['holders'] - 1])
                : $r['holder']),
            rpField(t('common.preview.warranty'), $r['warranty_expiry']),
        ]),
    ];
}

// ── Contract ────────────────────────────────────────────────────────────────
// @param int $id  the contracts id
function recordPreviewContract(PDO $conn, int $analystId, int $id): ?array
{
    // Contracts carry no tenant_id, but a CUSTOMER contract belongs to its customer's
    // company (#153): one this analyst may not see previews as nothing at all.
    require_once __DIR__ . '/contract_party.php';
    [$partyCols, $partyJoins] = contractPartySql($conn, 'c');
    [$vis, $visParams] = contractVisibilitySql($conn, $analystId, 'c');
    $stmt = $conn->prepare(
        "SELECT c.contract_number, c.title, c.contract_end, c.notice_date,
                s.legal_name AS supplier_name, s.trading_name AS supplier_trading_name,
                st.name AS status
                $partyCols
           FROM contracts c
      LEFT JOIN suppliers s          ON s.id = c.supplier_id
      LEFT JOIN contract_statuses st ON st.id = c.contract_status_id
                $partyJoins
          WHERE c.id = ?$vis"
    );
    $stmt->execute(array_merge([$id], $visParams));
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    return [
        'heading' => trim(($r['contract_number'] ?? '') . ' ' . ($r['title'] ?? '')),
        'fields'  => rpFields([
            rpField(t('common.preview.status'),   $r['status']),
            ($r['party_type'] ?? 'supplier') === 'customer'
                ? rpField(t('common.preview.customer'), contractPartyLabel($r))
                : rpField(t('common.preview.supplier'), contractPartyLabel($r)),
            rpField(t('common.preview.renewal'),  $r['contract_end']),
            // Not in the promised list, and included anyway: on a contract the
            // notice date is the one that costs money to miss.
            rpField(t('common.preview.notice'),   $r['notice_date']),
        ]),
    ];
}

// ── Domain (#154) ───────────────────────────────────────────────────────────
// @param int $id  the domains id
function recordPreviewDomain(PDO $conn, int $analystId, int $id): ?array
{
    // The domain's own record gate — never activeTenantFilter(), which is a list
    // filter and would answer "is it in my ACTIVE company" rather than "may I see it".
    if (!analystCanAccessDomain($conn, $analystId, $id)) return null;
    $stmt = $conn->prepare(
        "SELECT d.domain_name, d.display_name, d.expiry_date, d.security_grade, d.ssl_expiry_date,
                d.registrar_name, s.name AS status, a.full_name AS owner,
                COALESCE(NULLIF(sup.trading_name, ''), sup.legal_name) AS registrar
           FROM domains d
      LEFT JOIN domain_statuses s ON s.id = d.status_id
      LEFT JOIN analysts a        ON a.id = d.owner_analyst_id
      LEFT JOIN suppliers sup     ON sup.id = d.registrar_supplier_id
          WHERE d.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    return [
        'heading' => $r['display_name'] ?: $r['domain_name'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'),      $r['status']),
            rpField(t('common.preview.expires'),     $r['expiry_date']),
            rpField(t('common.preview.grade'),       $r['security_grade']),
            rpField(t('common.preview.registrar'),   $r['registrar'] ?: $r['registrar_name']),
            rpField(t('common.preview.owner'),       $r['owner']),
            rpField(t('common.preview.certificate'), $r['ssl_expiry_date']),
        ]),
    ];
}

// ── Purchase order (7.0.0, discussion #559) ─────────────────────────────────
// @param int $id  the purchase_orders id
function recordPreviewPurchaseOrder(PDO $conn, int $analystId, int $id): ?array
{
    // The service's own gate (module + company) through summary(): null for a PO that
    // does not exist and for one this analyst may not see alike.
    require_once __DIR__ . '/services/purchase_orders.php';
    require_once __DIR__ . '/money.php';
    $po = PurchaseOrdersService::summary($conn, $analystId, $id);
    if ($po === null) return null;
    return [
        'heading' => $po['number'] . ' - ' . $po['title'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'),   $po['status'], $po['status_colour']),
            rpField(t('common.preview.po_party'), $po['party']),
            rpField(t('common.preview.their_ref'), $po['their_reference']),
            rpField(t('common.preview.po_date'),  $po['po_date']),
            rpField(t('common.preview.total'),    $po['total'] !== null ? Money::format($po['total'], $po['currency']) : null),
        ]),
    ];
}

// ── Major incident ──────────────────────────────────────────────────────────
// @param int $id  the major_incidents id
function recordPreviewMajorIncident(PDO $conn, int $analystId, int $id): ?array
{
    // The service's own gate: one whose ticket this analyst cannot open is null, the same
    // answer as one that does not exist.
    require_once __DIR__ . '/services/major_incidents.php';
    if (!MajorIncidentsService::canSee($conn, $analystId, $id)) return null;
    try {
        $m = MajorIncidentsService::get($conn, new ActorContext($analystId, null, 'preview'), $id);
    } catch (ServiceError $e) {
        return null;
    }
    $manager = null;
    foreach ($m['roles'] as $r) if (!empty($r['is_manager']) && $r['holder']) $manager = $r['holder']['name'];
    return [
        'heading' => $m['reference'] . ($m['summary'] ? ' - ' . $m['summary'] : ''),
        'fields'  => rpFields([
            rpField(t('common.preview.status'),      t('major-incidents.status.' . $m['status'])),
            rpField(t('common.preview.mi_ticket'),   $m['ticket'] ? $m['ticket']['number'] . ' - ' . $m['ticket']['subject'] : null),
            rpField(t('common.preview.mi_manager'),  $manager),
            rpField(t('common.preview.mi_declared'), $m['declared_datetime'] ? substr((string)$m['declared_datetime'], 0, 16) : null),
            rpField(t('common.preview.mi_resolved'), $m['resolved_datetime'] ? substr((string)$m['resolved_datetime'], 0, 16) : null),
        ]),
    ];
}

// ── Shipment (Logistics, #554) ──────────────────────────────────────────────
// @param int $id  the logistics_shipments id
function recordPreviewShipment(PDO $conn, int $analystId, int $id): ?array
{
    // The service's own gate: a shipment in a company this analyst cannot open is null,
    // the same answer as one that does not exist.
    require_once __DIR__ . '/services/logistics.php';
    if (!LogisticsService::canSee($conn, $analystId, $id)) return null;
    try {
        $s = LogisticsService::getShipment($conn, new ActorContext($analystId, null, 'preview'), $id);
    } catch (ServiceError $e) {
        return null;
    }
    $end = fn($e) => ($e && !empty($e['type'])) ? (trim((string)strtok((string)($e['label'] ?? ''), "\n")) ?: $e['type']) : '-';
    return [
        'heading' => $s['reference'] . ($s['title'] ? ' - ' . $s['title'] : ''),
        'fields'  => rpFields([
            rpField(t('common.preview.status'),        $s['state_name'], $s['state_colour']),
            rpField(t('common.preview.ship_route'),    $end($s['from']) . ' -> ' . $end($s['to'])),
            rpField(t('common.preview.ship_courier'),  trim(implode(' - ', array_filter([$s['supplier_name'], $s['service_name']])))),
            rpField(t('common.preview.ship_tracking'), $s['tracking_ref']),
            rpField(t('common.preview.ship_expected'), $s['expected_date']),
            rpField(t('common.preview.ship_assets'),   (string)count($s['assets'])),
        ]),
    ];
}

// ── News story (wiki News-Design) ───────────────────────────────────────────
// @param int $id  the news_stories id
function recordPreviewNewsStory(PDO $conn, int $analystId, int $id): ?array
{
    // The service's own gate: a story aimed only at companies this analyst cannot see is null,
    // the same answer as one that does not exist.
    require_once __DIR__ . '/services/news.php';
    if (!NewsService::ready($conn) || !NewsService::canSee($conn, $analystId, $id)) return null;
    try {
        $s = NewsService::get($conn, $analystId, $id);
    } catch (ServiceError $e) {
        return null;
    }
    if ($s['is_everyone']) $for = t('news.list.everyone');
    else $for = implode(', ', array_filter([
        $s['company_count'] ? t('news.list.companies_n', ['n' => $s['company_count']]) : '',
        $s['group_count'] ? t('news.list.groups_n', ['n' => $s['group_count']]) : '']));
    return [
        'heading' => $s['title'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'),      t('news.state.' . $s['state'])),
            rpField(t('common.preview.news_topic'),  $s['topic']['name'] ?? null, $s['topic']['colour'] ?? null),
            rpField(t('common.preview.news_for'),    $for),
            rpField(t('common.preview.news_live'),   $s['published_utc'] ? substr($s['publish_at_utc'] ?: $s['published_utc'], 0, 10) : null),
            rpField(t('common.preview.news_reads'),  (string)$s['reads'] . ($s['confirm_required'] ? ' / ' . t('common.preview.news_confirmed', ['n' => $s['confirmed']]) : '')),
        ]),
        'lead'    => $s['summary'] !== null && $s['summary'] !== '' ? mb_substr($s['summary'], 0, 240) : null,
    ];
}

// ── Knowledge article ───────────────────────────────────────────────────────
// @param int $id  the knowledge_articles id
function recordPreviewKnowledgeArticle(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 Knowledge has its own visibility rules — folders, audiences, lifecycle —
    // and they are not a tenancy filter. Reuse them rather than approximating:
    // an approximation here would be a way to read a restricted article.
    require_once __DIR__ . '/knowledge/visibility.php';
    $viewer = KnowledgeViewer::forAnalyst($conn, $analystId);
    [$vis, $args] = knowledgeVisibilitySql($conn, $viewer, 'a');

    $stmt = $conn->prepare("SELECT a.title, a.body FROM knowledge_articles a WHERE a.id = ?" . $vis);
    $stmt->execute(array_merge([$id], $args));
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // The opening lines, as plain text. Tags are stripped rather than rendered:
    // a preview is a glance, and an article's own markup would fight the panel's.
    // The shared helper (PR #255): entities decoded, words kept apart across
    // tags, cut on a whole word. record-preview.js escapes it.
    require_once __DIR__ . '/knowledge/article_preview.php';
    $lead = knowledgeArticlePreview((string)$r['body'], 240);

    return [
        'heading' => $r['title'],
        'lead'    => $lead,
        'fields'  => [],
    ];
}

// ── Project (Global Search, D8) ─────────────────────────────────────────────
// @param int $id  the projects id
function recordPreviewProject(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 analystCanAccessProject(): members-only first, then the company - the
    // same gate as opening the project, as the task preview uses analystCanAccessTask().
    if (!analystCanAccessProject($conn, $analystId, $id)) {
        return null;
    }
    require_once __DIR__ . '/projects/read.php';

    $stmt = $conn->prepare(
        "SELECT p.id, p.name, p.status, p.health, p.methodology, p.tailoring, p.start_date, p.target_end_date,
                p.actual_end_date, a.full_name AS owner_name, tn.name AS company_name,
                " . projectExceptionColumns($conn) . "
           FROM projects p
      LEFT JOIN analysts a ON a.id = p.owner_analyst_id
      LEFT JOIN tenants tn ON tn.id = p.tenant_id
          WHERE p.id = ?"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // The health every other screen shows: worked out by projectDecorate() from
    // the plan, unless someone set it by hand. A finished project has none.
    $p = projectDecorate($r, projectTaskStats($conn, [$id])[$id] ?? [], projectHealthConfig($conn));
    $health = $p['shown_health'];
    $healthColour = ['green' => '#2e7d32', 'amber' => '#f9a825', 'red' => '#c62828'][$health] ?? null;
    $end = $p['actual_end_date'] ?: $p['target_end_date'];

    return [
        'heading' => $p['code'] . ' ' . $p['name'],
        'fields'  => rpFields([
            rpField(t('common.preview.status'), t('projects.status.' . $p['status'])),
            rpField(t('common.preview.health'), $health !== null ? t('projects.health.' . $health) : null, $healthColour),
            rpField(t('common.preview.owner'),  $p['owner_name']),
            rpField(t('common.preview.starts'), $p['start_date']),
            rpField($p['actual_end_date'] ? t('common.preview.ended') : t('common.preview.target_end'), $end),
            rpField(t('common.preview.company'), isMultiTenant($conn) ? $p['company_name'] : null),
        ]),
    ];
}

// ── Document (Global Search, D8) ────────────────────────────────────────────
// @param int $id  the documents id
function recordPreviewDocument(PDO $conn, int $analystId, int $id): ?array
{
    // 🔴 The download endpoint's own rule, documentCanView(): visible when at
    // least one record it is attached to passes documentCanViewParent() for this
    // analyst now - module, the record's own gate, in every company they can
    // reach. A preview never shows a document the download would refuse.
    require_once __DIR__ . '/documents.php';
    require_once __DIR__ . '/uploads.php';
    // THIS analyst's grants now - not analystAllowedModulesNow(), which reads the
    // session and would judge a preview for someone else by the signed-in person.
    $allowed = modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, $analystId));
    if (!documentCanView($conn, $analystId, $allowed, $id)) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT d.title, d.kind, d.original_name, d.mime_type, d.size_bytes, d.created_datetime,
                a.full_name AS uploaded_by
           FROM documents d
      LEFT JOIN analysts a ON a.id = d.uploaded_by_id
          WHERE d.id = ? AND d.deleted_datetime IS NULL"
    );
    $stmt->execute([$id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // Only the parents this analyst may see, by name - a hidden one is left out
    // silently, as documentVisibleParents() explains.
    $parents = array_map(
        fn($l) => trim($l['label'] . ($l['name'] !== null && $l['name'] !== '' ? ': ' . $l['name'] : '')),
        documentVisibleParents($conn, $analystId, $allowed, $id)
    );
    $type = match ((string)$r['kind']) {
        DOCUMENT_KIND_LINK => t('common.documents.kind_link'),
        'files'            => t('common.documents.kind_files'),
        default            => $r['mime_type'] ?: null,
    };
    require_once __DIR__ . '/timezone.php';
    $when = fmt_date($r['created_datetime']);   // stored in UTC; the reader's zone and date format
    $uploaded = $r['uploaded_by']
        ? t('common.preview.uploaded_value', ['name' => $r['uploaded_by'], 'date' => $when])
        : $when;

    return [
        'heading' => $r['title'] !== '' ? $r['title'] : (string)$r['original_name'],
        'fields'  => rpFields([
            rpField(t('common.preview.type'),        $type),
            rpField(t('common.preview.size'),        $r['size_bytes'] !== null ? uploadFormatBytes((int)$r['size_bytes']) : null),
            rpField(t('common.preview.attached_to'), $parents ? implode(', ', $parents) : null),
            rpField(t('common.preview.uploaded'),    $uploaded),
        ]),
        // "Open" follows the download endpoint, which authorises and logs the access.
        // Not for a link document: the endpoint answers it with JSON (where it lives),
        // not a page, so there is nothing for a plain link to open.
        'url'     => $r['kind'] === DOCUMENT_KIND_LINK ? false : 'api/documents/download.php?id=' . $id,
    ];
}

// ── Configuration item (GH #651) ───────────────────────────────────────────
// @param int $id  the cmdb_objects id
function recordPreviewCmdbObject(PDO $conn, int $analystId, int $id): ?array
{
    // The CI's own gate (company and module), then the same summary MCP gives a reader of
    // these companies: a related CI outside them is counted, never named.
    if (!analystCanAccessCmdbObject($conn, $analystId, $id)) {
        return null;
    }
    require_once __DIR__ . '/services/cmdb.php';
    $o = CmdbService::objectSummaryFor($conn, readerCompanyScope($conn, $analystId, null), $id);
    if (!$o) return null;
    $state = ['in service' => 'state_in_service', 'planned' => 'state_planned', 'retired' => 'state_retired'][$o['state']] ?? null;
    return [
        'heading' => $o['name'],
        'fields'  => rpFields([
            rpField(t('common.preview.type'), $o['class_name']),
            rpField(t('common.preview.state'), $state ? t('common.preview.' . $state) : null),
            rpField(t('common.preview.part_of'), $o['parent']),
            rpField(t('common.preview.company'), isMultiTenant($conn) ? $o['company'] : null),
            rpField(t('common.preview.linked_asset'), $o['asset']),
        ]),
    ];
}

/**
 * GH #651: a preview with the longer sections a side panel has room for - for a change,
 * a problem and a configuration item. The same gate as recordPreview() (it calls it first),
 * so the panel can never show more than the badge's card would allow; the hover card
 * never asks for these, so it is unchanged.
 *
 * Each section is {title, items: [{text, label?}], note?}; every value is plain text.
 *
 * @param string $type  'change', 'problem' or 'cmdb_object' get sections; any other type is the plain preview
 */
function recordPreviewDetail(PDO $conn, int $analystId, string $type, int $id): ?array
{
    $p = recordPreview($conn, $analystId, $type, $id);
    if ($p === null) return null;
    $fn = 'recordPreviewDetail' . str_replace(' ', '', ucwords(str_replace('_', ' ', $type)));
    $p['sections'] = function_exists($fn) ? $fn($conn, $analystId, $id, $p) : [];
    return $p;
}

/** Plain text from stored rich text, cut to a length that reads as an excerpt. */
function rpExcerpt(?string $html, int $max = 400): string
{
    $txt = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', (string)$html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return mb_strlen($txt) > $max ? rtrim(mb_substr($txt, 0, $max - 1)) . '…' : $txt;
}

/** The open tickets an analyst may open among some ids - counted, so the panel never names one they could not. */
function rpVisibleOpenTickets(PDO $conn, int $analystId, array $ticketIds): int
{
    $n = 0;
    foreach (array_slice(array_unique(array_map('intval', $ticketIds)), 0, 200) as $tid) {
        if (analystCanAccessTicket($conn, $analystId, $tid)) $n++;
    }
    return $n;
}

/** @param array $p  the preview already built for this change */
function recordPreviewDetailChange(PDO $conn, int $analystId, int $id, array $p): array
{
    $st = $conn->prepare(
        "SELECT ct.name AS type_name, cp.name AS priority, ci.name AS impact, a.full_name AS owner,
                c.reason_for_change, c.rollback_plan
           FROM changes c
      LEFT JOIN change_types ct ON ct.id = c.change_type_id
      LEFT JOIN change_priorities cp ON cp.id = c.priority_id
      LEFT JOIN change_impacts ci ON ci.id = c.impact_id
      LEFT JOIN analysts a ON a.id = c.assigned_to_id
          WHERE c.id = ?");
    $st->execute([$id]);
    $c = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $sections = [];
    $facts = array_values(array_filter([
        rpField(t('common.preview.type'), $c['type_name'] ?? null),
        rpField(t('common.preview.priority'), $c['priority'] ?? null),
        rpField(t('common.preview.impact'), $c['impact'] ?? null),
        rpField(t('common.preview.assignee'), $c['owner'] ?? null),
    ]));
    if ($facts) $sections[] = ['title' => t('common.preview.details'), 'items' => array_map(fn($f) => ['label' => $f['label'], 'text' => $f['value']], $facts)];
    foreach (['reason_for_change' => 'reason', 'rollback_plan' => 'rollback'] as $col => $key) {
        $x = rpExcerpt($c[$col] ?? '');
        if ($x !== '') $sections[] = ['title' => t('common.preview.' . $key), 'items' => [['text' => $x]]];
    }
    // The configuration items it touches: each checked, the rest counted.
    $cis = [];
    $hidden = 0;
    try {
        $q = $conn->prepare("SELECT o.id, o.name FROM change_cmdb_objects l JOIN cmdb_objects o ON o.id = l.cmdb_object_id WHERE l.change_id = ? ORDER BY o.name LIMIT 50");
        $q->execute([$id]);
        $cmdb = analystCanAccessModule($conn, $analystId, 'cmdb');
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($cmdb && analystCanAccessCmdbObject($conn, $analystId, (int)$r['id'])) $cis[] = ['text' => $r['name']]; else $hidden++;
        }
    } catch (PDOException $e) { /* no CMDB links table yet */ }
    if ($cis || $hidden) {
        $sections[] = ['title' => t('common.preview.cis'), 'items' => $cis,
                       'note' => $hidden ? t('common.preview.hidden_n', ['n' => $hidden]) : null];
    }
    return $sections;
}

/** @param array $p  the preview already built for this problem */
function recordPreviewDetailProblem(PDO $conn, int $analystId, int $id, array $p): array
{
    $st = $conn->prepare(
        "SELECT pp.name AS priority, a.full_name AS owner, p.is_known_error, p.root_cause, p.workaround
           FROM problems p
      LEFT JOIN problem_priorities pp ON pp.id = p.priority_id
      LEFT JOIN analysts a ON a.id = p.assigned_analyst_id
          WHERE p.id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $sections = [];
    $facts = array_values(array_filter([
        rpField(t('common.preview.priority'), $r['priority'] ?? null),
        rpField(t('common.preview.assignee'), $r['owner'] ?? null),
        rpField(t('common.preview.known_error'), !empty($r['is_known_error']) ? t('common.preview.yes') : t('common.preview.no')),
    ]));
    if ($facts) $sections[] = ['title' => t('common.preview.details'), 'items' => array_map(fn($f) => ['label' => $f['label'], 'text' => $f['value']], $facts)];
    foreach (['root_cause' => 'root_cause', 'workaround' => 'workaround'] as $col => $key) {
        $x = rpExcerpt($r[$col] ?? '');
        if ($x !== '') $sections[] = ['title' => t('common.preview.' . $key), 'items' => [['text' => $x]]];
    }
    return $sections;
}

/** @param array $p  the preview already built for this configuration item */
function recordPreviewDetailCmdbObject(PDO $conn, int $analystId, int $id, array $p): array
{
    require_once __DIR__ . '/services/cmdb.php';
    require_once __DIR__ . '/cmdb_record_refs.php';
    $sections = [];

    // Key properties: those with a value, in the class's order. A reference to a record the
    // reader cannot reach says so without naming it (as the CI page does, GH #312).
    $props = [];
    try {
        $refCol = function_exists('cmdbRecordRefsReady') && cmdbRecordRefsReady($conn) ? 'op.value_ref_id' : 'NULL AS value_ref_id';
        $q = $conn->prepare(
            "SELECT p.label, p.property_type, op.value_text, op.value_number, op.value_date, op.value_boolean,
                    op.value_object_id, $refCol, refo.name AS ref_name
               FROM cmdb_objects o
               JOIN cmdb_class_properties p ON p.class_id = o.class_id
               JOIN cmdb_object_properties op ON op.object_id = o.id AND op.property_id = p.id
          LEFT JOIN cmdb_objects refo ON refo.id = op.value_object_id
              WHERE o.id = ?
           ORDER BY p.display_order, p.label");
        $q->execute([$id]);
        $reach = analystHasAllTenantAccess($conn, $analystId) ? null : getAccessibleTenantIds($conn, $analystId);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $type = $v['property_type'];
            $text = null;
            if (in_array($type, ['text', 'dropdown'], true)) $text = $v['value_text'];
            elseif ($type === 'number') $text = $v['value_number'] !== null ? rtrim(rtrim((string)$v['value_number'], '0'), '.') : null;
            elseif ($type === 'date') $text = $v['value_date'];
            elseif ($type === 'boolean') $text = $v['value_boolean'] === null ? null : t((int)$v['value_boolean'] ? 'common.preview.yes' : 'common.preview.no');
            elseif ($type === 'object_ref' && $v['value_object_id'] !== null) {
                $text = analystCanAccessCmdbObject($conn, $analystId, (int)$v['value_object_id']) ? $v['ref_name'] : t('common.preview.not_shown');
            } elseif (function_exists('cmdbIsRecordType') && cmdbIsRecordType($type) && $v['value_ref_id'] !== null) {
                $info = cmdbRecordResolve($conn, $type, [(int)$v['value_ref_id']], $reach)[(int)$v['value_ref_id']] ?? null;
                $text = ($info && ($info['state'] ?? '') !== 'hidden' && !empty($info['name'])) ? $info['name'] : t('common.preview.not_shown');
            }
            if ($text !== null && trim((string)$text) !== '') $props[] = ['label' => $v['label'], 'text' => (string)$text];
            if (count($props) >= 8) break;
        }
    } catch (PDOException $e) { /* properties not set up */ }
    if ($props) $sections[] = ['title' => t('common.preview.properties'), 'items' => $props];

    // Relationships one hop away, worded from this CI ("runs on X").
    $o = CmdbService::objectSummaryFor($conn, readerCompanyScope($conn, $analystId, null), $id);
    if ($o && ($o['relationships'] || $o['hidden_relationships'])) {
        $sections[] = ['title' => t('common.preview.relationships'),
            'items' => array_map(fn($r) => ['label' => $r['verb'], 'text' => $r['other']], array_slice($o['relationships'], 0, 15)),
            'note'  => $o['hidden_relationships'] ? t('common.preview.hidden_n', ['n' => $o['hidden_relationships']]) : null];
    }

    // Related work: open tickets and changes on this CI that the reader may open - counted.
    $work = [];
    try {
        $q = $conn->prepare("SELECT t.id FROM ticket_cmdb_objects l JOIN tickets t ON t.id = l.ticket_id
                         LEFT JOIN ticket_statuses s ON s.id = t.status_id
                             WHERE l.cmdb_object_id = ? AND COALESCE(s.is_closed, 0) = 0");
        $q->execute([$id]);
        $n = rpVisibleOpenTickets($conn, $analystId, $q->fetchAll(PDO::FETCH_COLUMN));
        if ($n) $work[] = ['label' => t('common.preview.open_tickets'), 'text' => (string)$n];
    } catch (PDOException $e) { /* table not present */ }
    if (analystCanAccessModule($conn, $analystId, 'changes')) try {
        $q = $conn->prepare("SELECT c.id FROM change_cmdb_objects l JOIN changes c ON c.id = l.change_id
                         LEFT JOIN change_statuses s ON s.id = c.status_id
                             WHERE l.cmdb_object_id = ? AND COALESCE(s.is_closed, 0) = 0");
        $q->execute([$id]);
        $n = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $cid) if (analystCanAccessChange($conn, $analystId, (int)$cid)) $n++;
        if ($n) $work[] = ['label' => t('common.preview.open_changes'), 'text' => (string)$n];
    } catch (PDOException $e) { /* table not present */ }
    if ($work) $sections[] = ['title' => t('common.preview.related_work'), 'items' => $work];
    return $sections;
}
