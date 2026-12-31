<?php
/**
 * Reporting views - the read-only, documented way to report on FreeITSM's data from
 * Excel, Power BI or any SQL tool (enterprise readiness AR-17: "published reporting
 * views"; wiki Reporting-On-Your-Data).
 *
 * WHY VIEWS, NOT THE TABLES
 *
 * The tables change in almost every release and carry traps that give believable,
 * wrong numbers: a ticket's assignee is stored twice and the older column is stale
 * (owner_id is the truth - wiki Code-Traps), a company of NULL means the Default
 * company, a "Resolved" status is not a closed one, deleted tickets sit in the trash
 * in the same table, and every time is UTC. A view settles each of these ONCE, and
 * its columns are a promise: they are only ever added to, never renamed or removed,
 * so a report built on them keeps working after an upgrade. (The tables stay free to
 * change - that is the point.)
 *
 * THIS FILE IS THE SINGLE SOURCE
 *
 * Each view has: what one row is, its columns with a plain-English meaning, and its
 * SELECT. Three things read it:
 *   - Database Verification creates the views (api/system/db_verify.php), only when
 *     this file changed or a view is missing - see reportingViewsApply();
 *   - scripts/gen_reporting_dictionary.php writes the wiki's data dictionary from it;
 *   - tests/reporting-views.php checks every SELECT gives exactly the columns listed,
 *     in that order (so the dictionary can never describe a column that is not there).
 *
 * TRAP: every column in a SELECT is written `expression AS name` on its own line, and
 * the names match the 'columns' keys in order. The test parses that; a column without
 * an alias would make the dictionary and the view disagree.
 *
 * TRAP: a view's columns are only ever ADDED (at the end). Renaming or dropping one
 * breaks every report built on it, silently, on upgrade. A wrong column gets a new,
 * correct one beside it and a "deprecated" note.
 *
 * PRIVACY: no message bodies, notes or descriptions - counts, dates and names only.
 * A confidential ticket's subject is NULL (is_confidential says which), so a
 * reporting account that can read only these views never sees what it is about.
 * Granting a read-only account SELECT on just these views is the recommended setup
 * (the views run with the definer's rights, so the account needs no table rights).
 */

/** Bump only to force every view to be recreated without changing its SQL. */
const REPORTING_VIEWS_REVISION = 1;

/**
 * The views, in the order the dictionary lists them.
 *
 * @return array<string, array{about: string, row: string, columns: array<string,string>, sql: string}>
 */
function reportingViews(): array
{
    // The Default company owns the rows whose tenant_id is NULL.
    // TRAP: a location is named only when the record's company may use it - its own, or a
    // shared one (includes/asset_locations.php, decided 26 Dec 2026) - so an export never
    // carries another company's private site.
    $company = "COALESCE(%s.tenant_id, (SELECT d.id FROM tenants d WHERE d.is_default = 1 ORDER BY d.id LIMIT 1))";

    return [
        'reporting_tickets' => [
            'about' => 'Every ticket that is not in the trash: what it is, who raised it, who owns it, where it is now and when it opened and closed.',
            'row'   => 'One ticket.',
            'columns' => [
                'ticket_id'             => 'The ticket\'s id (the number in its web address).',
                'ticket_number'         => 'The ticket number people see, e.g. SD-2026-0042.',
                'subject'               => 'The subject line. NULL for a confidential ticket - see is_confidential.',
                'company_id'            => 'The company it belongs to. Never NULL: tickets with no company belong to the Default company.',
                'company_name'          => 'That company\'s name.',
                'status'                => 'The status name now, e.g. Open, In Progress, Resolved, Closed.',
                'status_is_closed'      => '1 when the status counts as closed. Count closed tickets with this (or closed_utc), never by the status name: a status called "Resolved" may not be a closed one.',
                'status_pauses_sla'     => '1 when the status pauses the SLA clock (waiting on the requester or a supplier).',
                'priority'              => 'The priority name.',
                'department'            => 'The department name.',
                'ticket_type'           => 'The ticket type (Incident, Service request ...).',
                'category'              => 'The category name.',
                'parent_category'       => 'The category\'s parent, when categories are nested.',
                'closure_category'      => 'The category chosen when it was closed, if your install asks for one.',
                'resolution_code'       => 'The resolution code chosen when it was closed, if your install asks for one.',
                'origin'                => 'How it came in: Email, Portal, Phone, Web chat ...',
                'team'                  => 'The team it is assigned to.',
                'owner_id'              => 'The analyst who owns it (the "Owner" on the ticket). Use this one: the older assigned-analyst column in the tickets table can be out of date.',
                'owner_name'            => 'That analyst\'s name.',
                'requester_id'          => 'The person who raised it (a portal user / requester).',
                'requester_name'        => 'Their name, or their email address when no name is recorded.',
                'requester_email'       => 'Their email address.',
                'location'              => 'The location set on the ticket, if any.',
                'created_utc'           => 'When it was opened, in UTC. Convert to your own time zone before grouping by day.',
                'closed_utc'            => 'When it was last closed, in UTC. NULL while it is open.',
                'minutes_to_close'      => 'Clock minutes from opened to closed. Not business hours and not SLA time (pauses are not taken off) - for SLA results use the Report Packs SLA compliance block.',
                'first_time_fix'        => '1 when it was marked as fixed first time, 0 when not, NULL when not answered.',
                'is_confidential'       => '1 for a confidential ticket (kept from the requester\'s managers). Its subject is NULL here.',
                'merged_into_ticket_id' => 'The ticket it was merged into, or NULL. Leave these out to count each request once.',
                'is_demo'               => '1 for demo data loaded by System -> Demo data. Leave these out of real reports.',
                // GH #653: the service interruption - apart from the ticket's age (minutes_to_close) and effort.
                'service_interruptions'      => 'How many service interruptions are recorded on the ticket (Time and SLA). 0 when none.',
                'service_impact_started_utc' => 'When the first interruption\'s impact started, in UTC. NULL when not recorded.',
                'service_first_restored_utc' => 'When service was first restored, in UTC. NULL when not recorded.',
                'service_last_restored_utc'  => 'When service was last restored, in UTC. NULL when not recorded.',
                'service_incomplete'         => '1 while an interruption is still open or a time is not known, 0 when every one is complete, NULL when none is recorded. The ticket\'s own total (Time and SLA, the case report, the REST API) counts overlapping minutes once.',
            ],
            'sql' => "SELECT
    t.id AS ticket_id,
    t.ticket_number AS ticket_number,
    CASE WHEN t.sensitivity = 'confidential' THEN NULL ELSE t.subject END AS subject,
    " . sprintf($company, 't') . " AS company_id,
    tn.name AS company_name,
    ts.name AS status,
    COALESCE(ts.is_closed, 0) AS status_is_closed,
    COALESCE(ts.pauses_sla, 0) AS status_pauses_sla,
    tp.name AS priority,
    dp.name AS department,
    tt.name AS ticket_type,
    tc.name AS category,
    tcp.name AS parent_category,
    cc.name AS closure_category,
    rc.name AS resolution_code,
    tor.name AS origin,
    tm.name AS team,
    t.owner_id AS owner_id,
    ow.full_name AS owner_name,
    t.user_id AS requester_id,
    COALESCE(NULLIF(TRIM(u.display_name), ''), u.email) AS requester_name,
    u.email AS requester_email,
    lo.name AS location,
    t.created_datetime AS created_utc,
    t.closed_datetime AS closed_utc,
    CASE WHEN t.closed_datetime IS NULL THEN NULL ELSE TIMESTAMPDIFF(MINUTE, t.created_datetime, t.closed_datetime) END AS minutes_to_close,
    t.first_time_fix AS first_time_fix,
    CASE WHEN t.sensitivity = 'confidential' THEN 1 ELSE 0 END AS is_confidential,
    t.merged_into_id AS merged_into_ticket_id,
    t.is_demo AS is_demo,
    (SELECT COUNT(*) FROM ticket_service_intervals si WHERE si.ticket_id = t.id) AS service_interruptions,
    (SELECT MIN(si.impact_started_utc) FROM ticket_service_intervals si WHERE si.ticket_id = t.id) AS service_impact_started_utc,
    (SELECT MIN(si.restored_utc) FROM ticket_service_intervals si WHERE si.ticket_id = t.id) AS service_first_restored_utc,
    (SELECT MAX(si.restored_utc) FROM ticket_service_intervals si WHERE si.ticket_id = t.id) AS service_last_restored_utc,
    (SELECT CASE WHEN COUNT(*) = 0 THEN NULL WHEN SUM(si.impact_started_utc IS NULL OR si.restored_utc IS NULL) > 0 THEN 1 ELSE 0 END FROM ticket_service_intervals si WHERE si.ticket_id = t.id) AS service_incomplete
FROM tickets t
LEFT JOIN tenants tn ON tn.id = " . sprintf($company, 't') . "
LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
LEFT JOIN departments dp ON dp.id = t.department_id
LEFT JOIN ticket_types tt ON tt.id = t.ticket_type_id
LEFT JOIN ticket_categories tc ON tc.id = t.category_id
LEFT JOIN ticket_categories tcp ON tcp.id = tc.parent_id
LEFT JOIN ticket_categories cc ON cc.id = t.closure_category_id
LEFT JOIN ticket_resolution_codes rc ON rc.id = t.resolution_code_id
LEFT JOIN ticket_origins tor ON tor.id = t.origin_id
LEFT JOIN teams tm ON tm.id = t.assigned_team_id
LEFT JOIN analysts ow ON ow.id = t.owner_id
LEFT JOIN users u ON u.id = t.user_id
LEFT JOIN asset_locations lo ON lo.id = t.location_id AND (lo.is_shared = 1 OR " . sprintf($company, 'lo') . " = " . sprintf($company, 't') . ")
WHERE t.deleted_datetime IS NULL",
        ],

        'reporting_changes' => [
            'about' => 'Every change: its type, status and risk, who asked for it and who is doing it, and when it is planned.',
            'row'   => 'One change.',
            'columns' => [
                'change_id'            => 'The change\'s id.',
                'change_ref'           => 'The reference people see, e.g. CHG-0042.',
                'title'                => 'The title.',
                'company_id'           => 'The company it belongs to (never NULL - see reporting_tickets).',
                'company_name'         => 'That company\'s name.',
                'change_type'          => 'Standard, Normal, Emergency ... (your own types).',
                'status'               => 'The status name now.',
                'status_stage'         => 'The stage that status belongs to (your statuses each sit in a stage).',
                'status_is_closed'     => '1 when the status counts as closed (finished, cancelled, rejected ...).',
                'priority'             => 'The priority name.',
                'impact'               => 'The impact name.',
                'category'             => 'The category name (or the older free-text category, for changes made before categories were a list).',
                'risk_level'           => 'The risk level worked out from its risk policy, e.g. Low, Medium, High.',
                'risk_score'           => 'The risk score (likelihood x impact).',
                'cab_required'         => '1 when it needs the change advisory board.',
                'requester_id'         => 'The analyst who requested it.',
                'requester_name'       => 'Their name.',
                'assigned_to_id'       => 'The analyst doing it.',
                'assigned_to_name'     => 'Their name.',
                'approved_utc'         => 'When it was approved, in UTC, or NULL.',
                'work_start_utc'       => 'Planned start of the work, in UTC.',
                'work_end_utc'         => 'Planned end of the work, in UTC.',
                'outage_start_utc'     => 'Planned start of any outage, in UTC.',
                'outage_end_utc'       => 'Planned end of any outage, in UTC.',
                'pir_was_successful'   => 'From the post-implementation review: 1 successful, 0 not, NULL not reviewed.',
                'created_utc'          => 'When it was raised, in UTC.',
                'modified_utc'         => 'When it was last changed, in UTC.',
                'is_demo'              => '1 for demo data.',
            ],
            'sql' => "SELECT
    c.id AS change_id,
    CONCAT('CHG-', LPAD(c.id, 4, '0')) AS change_ref,
    c.title AS title,
    " . sprintf($company, 'c') . " AS company_id,
    tn.name AS company_name,
    ct.name AS change_type,
    cs.name AS status,
    cs.stage AS status_stage,
    COALESCE(cs.is_closed, 0) AS status_is_closed,
    cp.name AS priority,
    ci.name AS impact,
    COALESCE(cg.name, NULLIF(TRIM(c.category), '')) AS category,
    c.risk_level AS risk_level,
    c.risk_score AS risk_score,
    c.cab_required AS cab_required,
    c.requester_id AS requester_id,
    rq.full_name AS requester_name,
    c.assigned_to_id AS assigned_to_id,
    asg.full_name AS assigned_to_name,
    c.approval_datetime AS approved_utc,
    c.work_start_datetime AS work_start_utc,
    c.work_end_datetime AS work_end_utc,
    c.outage_start_datetime AS outage_start_utc,
    c.outage_end_datetime AS outage_end_utc,
    c.pir_was_successful AS pir_was_successful,
    c.created_datetime AS created_utc,
    c.modified_datetime AS modified_utc,
    c.is_demo AS is_demo
FROM changes c
LEFT JOIN tenants tn ON tn.id = " . sprintf($company, 'c') . "
LEFT JOIN change_types ct ON ct.id = c.change_type_id
LEFT JOIN change_statuses cs ON cs.id = c.status_id
LEFT JOIN change_priorities cp ON cp.id = c.priority_id
LEFT JOIN change_impacts ci ON ci.id = c.impact_id
LEFT JOIN change_categories cg ON cg.id = c.category_id
LEFT JOIN analysts rq ON rq.id = c.requester_id
LEFT JOIN analysts asg ON asg.id = c.assigned_to_id",
        ],

        'reporting_problems' => [
            'about' => 'Every problem: its status and priority, whether it is a known error, who owns it, and how many tickets are linked to it.',
            'row'   => 'One problem.',
            'columns' => [
                'problem_id'           => 'The problem\'s id.',
                'problem_number'       => 'The number people see, e.g. PRB-0007.',
                'title'                => 'The title.',
                'company_id'           => 'The company it belongs to (never NULL - see reporting_tickets).',
                'company_name'         => 'That company\'s name.',
                'status'               => 'The status name now.',
                'status_is_closed'     => '1 when the status counts as closed.',
                'priority'             => 'The priority name.',
                'is_known_error'       => '1 when it is recorded as a known error (a root cause or workaround is known).',
                'owner_id'             => 'The analyst who owns it.',
                'owner_name'           => 'Their name.',
                'linked_ticket_count'  => 'How many tickets are linked to it.',
                'created_utc'          => 'When it was raised, in UTC.',
                'closed_utc'           => 'When it was closed, in UTC, or NULL.',
                'is_demo'              => '1 for demo data.',
            ],
            'sql' => "SELECT
    p.id AS problem_id,
    p.problem_number AS problem_number,
    p.title AS title,
    " . sprintf($company, 'p') . " AS company_id,
    tn.name AS company_name,
    ps.name AS status,
    COALESCE(ps.is_closed, 0) AS status_is_closed,
    pp.name AS priority,
    p.is_known_error AS is_known_error,
    p.assigned_analyst_id AS owner_id,
    ow.full_name AS owner_name,
    (SELECT COUNT(*) FROM problem_tickets pt WHERE pt.problem_id = p.id) AS linked_ticket_count,
    p.created_datetime AS created_utc,
    p.closed_datetime AS closed_utc,
    p.is_demo AS is_demo
FROM problems p
LEFT JOIN tenants tn ON tn.id = " . sprintf($company, 'p') . "
LEFT JOIN problem_statuses ps ON ps.id = p.status_id
LEFT JOIN problem_priorities pp ON pp.id = p.priority_id
LEFT JOIN analysts ow ON ow.id = p.assigned_analyst_id",
        ],

        'reporting_assets' => [
            'about' => 'Every asset: what it is, where it is, its status, what it cost and when its warranty ends.',
            'row'   => 'One asset.',
            'columns' => [
                'asset_id'             => 'The asset\'s id.',
                'asset_tag'            => 'Its asset tag, if it has one.',
                'hostname'             => 'Its name on the network.',
                'manufacturer'         => 'The manufacturer.',
                'model'                => 'The model.',
                'serial_number'        => 'The serial number (service tag).',
                'operating_system'     => 'The operating system reported by inventory.',
                'company_id'           => 'The company it belongs to (never NULL - see reporting_tickets).',
                'company_name'         => 'That company\'s name.',
                'asset_type'           => 'Its type (Laptop, Server, Phone ...).',
                'status'               => 'Its status now.',
                'status_is_retired'    => '1 when the status counts as retired.',
                'location'             => 'Its location.',
                'supplier'             => 'The supplier it was bought from.',
                'cost_centre_code'     => 'The cost centre it is charged to: its code ...',
                'cost_centre_name'     => '... and its name.',
                'purchase_date'        => 'When it was bought.',
                'purchase_cost'        => 'What it cost.',
                'warranty_expiry'      => 'When its warranty ends.',
                'lease_expiry'         => 'When its lease ends, if leased.',
                'assigned_people'      => 'How many people it is assigned to now.',
                'first_seen_utc'       => 'When inventory first saw it, in UTC.',
                'last_seen_utc'        => 'When inventory last saw it, in UTC.',
                'retired_utc'          => 'When it was retired, in UTC, or NULL.',
                'is_demo'              => '1 for demo data.',
            ],
            'sql' => "SELECT
    a.id AS asset_id,
    a.asset_tag AS asset_tag,
    a.hostname AS hostname,
    a.manufacturer AS manufacturer,
    a.model AS model,
    a.service_tag AS serial_number,
    a.operating_system AS operating_system,
    " . sprintf($company, 'a') . " AS company_id,
    tn.name AS company_name,
    aty.name AS asset_type,
    ast.name AS status,
    COALESCE(ast.is_retired, 0) AS status_is_retired,
    lo.name AS location,
    COALESCE(NULLIF(TRIM(sp.trading_name), ''), sp.legal_name) AS supplier,
    ccn.code AS cost_centre_code,
    ccn.name AS cost_centre_name,
    a.purchase_date AS purchase_date,
    a.purchase_cost AS purchase_cost,
    a.warranty_expiry AS warranty_expiry,
    a.lease_expiry AS lease_expiry,
    (SELECT COUNT(*) FROM users_assets ua WHERE ua.asset_id = a.id) AS assigned_people,
    a.first_seen AS first_seen_utc,
    a.last_seen AS last_seen_utc,
    a.retired_datetime AS retired_utc,
    a.is_demo AS is_demo
FROM assets a
LEFT JOIN tenants tn ON tn.id = " . sprintf($company, 'a') . "
LEFT JOIN asset_types aty ON aty.id = a.asset_type_id
LEFT JOIN asset_status_types ast ON ast.id = a.asset_status_id
LEFT JOIN asset_locations lo ON lo.id = a.location_id AND (lo.is_shared = 1 OR " . sprintf($company, 'lo') . " = " . sprintf($company, 'a') . ")
LEFT JOIN suppliers sp ON sp.id = a.supplier_id
LEFT JOIN cost_centres ccn ON ccn.id = a.cost_centre_id",
        ],
    ];
}

/** A fingerprint of every view's SQL: when it changes, Database Verification recreates them. */
function reportingViewsFingerprint(): string
{
    $parts = [REPORTING_VIEWS_REVISION];
    foreach (reportingViews() as $name => $v) $parts[] = $name . "\n" . $v['sql'];
    return sha1(implode("\n--\n", $parts));
}

/**
 * Create or refresh the reporting views. Called by Database Verification after every
 * table, column and index is in place. Recreates them only when reporting_views.php
 * changed since the last run, or a view is missing - so a second run changes nothing.
 *
 * Never throws: a database user without the CREATE VIEW right is common on shared
 * hosting, and that must not stop Verification finishing. The result says what happened,
 * in words for the administrator, and the caller shows it as a warning.
 *
 * @return array{status: string, details: string[]} status ok | updated | warning
 */
function reportingViewsApply(PDO $conn): array
{
    $views = reportingViews();
    $fingerprint = reportingViewsFingerprint();
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'reporting_views_fingerprint'");
        $st->execute();
        $stored = (string)$st->fetchColumn();
        $have = $conn->query("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return ['status' => 'warning', 'details' => ['Could not check the reporting views: ' . $e->getMessage()]];
    }
    $missing = array_values(array_diff(array_keys($views), $have));
    if ($stored === $fingerprint && !$missing) {
        return ['status' => 'ok', 'details' => []];
    }

    $done = []; $failed = [];
    foreach ($views as $name => $v) {
        try {
            // TRAP: CREATE OR REPLACE, never DROP then CREATE - a reporting tool reading the
            // view in between would get "table not found" instead of the old rows.
            $conn->exec("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `$name` AS " . $v['sql']);
            $done[] = $name;
        } catch (Throwable $e) {
            $failed[] = "$name: " . $e->getMessage();
        }
    }
    if ($failed) {
        return ['status' => 'warning', 'details' => array_merge(
            ['Your data is fine. The reporting views (for Excel, Power BI and other reporting tools) could not all be created. '
             . 'The most common reason is that the database user FreeITSM connects as is not allowed to create views: '
             . 'ask whoever runs your database to grant it CREATE VIEW, then run Database Verification again. '
             . 'Everything else in FreeITSM works without them.'],
            array_slice($failed, 0, 6)
        )];
    }
    try {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('reporting_views_fingerprint', ?)
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$fingerprint]);
    } catch (Throwable $e) {
        // The views are made; without the fingerprint they are simply made again next run.
    }
    return ['status' => 'updated', 'details' => ['Created or refreshed reporting views: ' . implode(', ', $done)]];
}
