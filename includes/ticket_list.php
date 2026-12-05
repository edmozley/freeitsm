<?php
/**
 * The ticket list query, shared by everything that lists tickets in the inbox:
 *
 *   api/tickets/get_emails.php     the message list (one row per ticket)
 *   api/tickets/table.php          the ticket table, a page at a time (PR #213)
 *   api/tickets/table_export.php   the ticket table as CSV (PR #213)
 *
 * The inbox's query used to live inside get_emails.php. It moved here (PR #213,
 * by @Dr4inder) so the table and its export start from exactly the same rows -
 * the same company scope, trash and snooze rules, and "My tickets" / "Hide
 * closed" filter - and can never show a ticket the message list would not.
 *
 * TRAP: change WHICH tickets an analyst may see in ticketListBase() only. A rule
 * added in one endpoint and not here is a list and a table that disagree.
 *
 * @wiki Ticket-Table-Developer-Guide
 */
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/ticket_snooze.php';
require_once __DIR__ . '/inbox_view_filter.php';

/**
 * The inbox's query: one row per ticket the analyst may see in this folder, with
 * its latest email. Returns [$sql, $params, $snoozeReady], with no ORDER BY - the
 * caller sorts.
 *
 * @param array $request  department_id, assignee_id, team_id, status ('unassigned'
 *                        for "none"), trashed, snoozed, mine, hide_closed - the
 *                        message list passes $_GET straight through
 * @param array $extraColumns  more SELECT expressions, for the table. Trusted
 *                             code only, never request values.
 * @param array $extraJoins    the LEFT JOINs those columns need. Same rule.
 */
function ticketListBase(PDO $conn, int $analystId, array $request, array $extraColumns = [], array $extraJoins = []): array
{
    // Get filter parameters
    $department_id = $request['department_id'] ?? null;
    $status = $request['status'] ?? null;
    $assignee_id = $request['assignee_id'] ?? null;
    $team_id     = $request['team_id'] ?? null;   // #1566

    // Pre-upgrade installs have no snooze columns; the busiest query in the
    // product must not name them until Database Verification has run.
    $snoozeReady = snoozeSchemaReady($conn);
    $snoozeCols  = $snoozeReady ? "t.snoozed_until, t.snooze_reason," : "NULL AS snoozed_until, NULL AS snooze_reason,";
    // Normal / Confidential (discussion #62) - same guard, for the same reason.
    require_once __DIR__ . '/ticket_sensitivity.php';
    $sensCol     = ticketSensitivityReady($conn) ? "t.sensitivity," : "'normal' AS sensitivity,";

    // The schedule travels with the row so the context menu can open Schedule on
    // ANY ticket, not just the one in the reading pane — right-clicking a row
    // that is not open is the normal case, and a round-trip per right-click to
    // fetch three columns we are already reading would be a poor trade.
    //
    // Guarded exactly as snooze is, and for the same reason: work_end_datetime /
    // work_all_day are new (#1161), and the busiest query in the product must not
    // name a column until Database Verification has run. work_start_datetime has
    // been there for years but is gated with them so there is ONE condition to
    // reason about rather than two overlapping ones.
    $schedReady = scheduleSchemaReady($conn);
    $schedCols  = $schedReady
        ? "t.work_start_datetime, t.work_end_datetime, t.work_all_day,"
        : "NULL AS work_start_datetime, NULL AS work_end_datetime, 0 AS work_all_day,";

    $selectExtras = $extraColumns ? implode(', ', $extraColumns) . ',' : '';
    $joinExtras = implode(' ', $extraJoins);

    // Build query with filters - show only the most recent email per ticket
    $sql = "WITH LatestEmails AS (
                SELECT
                    e.id,
                    e.from_address,
                    e.from_name,
                    e.received_datetime,
                    e.body_preview,
                    e.is_read,
                    e.has_attachments,
                    e.importance,
                    e.ticket_id,
                    ROW_NUMBER() OVER (PARTITION BY e.ticket_id ORDER BY e.received_datetime DESC, e.id DESC) as rn
                FROM emails e
            )
            SELECT
                -- 🔑 A ROW STILL NEEDS A UNIQUE ID WHEN THERE IS NO EMAIL.
                -- The inbox keys selection, drag and the reading pane off this.
                -- Email ids are positive, so the negative ticket id can never
                -- collide with one, and its sign is what tells the front end to
                -- open the ticket directly instead of an email.
                COALESCE(le.id, -t.id) AS id,
                le.id AS email_id,
                -- With no email there is no sender, so the row falls back to the
                -- ticket's requester. A row showing a ticket number and then a
                -- blank sender would be worse than the bug this fixes.
                COALESCE(le.from_address, u.email) AS from_address,
                COALESCE(le.from_name, u.display_name, u.username) AS from_name,
                -- Who RAISED the ticket, as opposed to who spoke last (#143).
                -- Sent on every row regardless of the row-display setting, for
                -- the same reason the colours are: switching the choice is then
                -- instant rather than a reload. Costs nothing new — the users
                -- join was already here for the no-email fallback above.
                -- NULLIF(TRIM(...)) because a requester with a blank name must
                -- fall through to the next option rather than render an empty
                -- space where a person should be; 2 of 118 rows on the
                -- development install are in exactly that state.
                COALESCE(NULLIF(TRIM(u.display_name), ''), NULLIF(TRIM(u.username), '')) AS requester_name,
                u.email AS requester_address,
                COALESCE(le.received_datetime, t.created_datetime) AS received_datetime,
                le.body_preview,
                -- No email means nothing to have left unread.
                COALESCE(le.is_read, 1) AS is_read,
                COALESCE(le.has_attachments, 0) AS has_attachments,
                le.importance,
                t.id AS ticket_id,
                $selectExtras
                t.ticket_number,
                t.subject,
                ts.name AS status,
                t.department_id,
                t.assigned_analyst_id,
                -- #1566. So a drag onto a team folder can audit the team it came FROM.
                t.assigned_team_id,
                $snoozeCols
                $sensCol
                $schedCols
                tp.name AS priority,
                -- Row-display fields (discussion #61). The names and the analyst id
                -- were already selected here; only the colours and the analyst's
                -- display name are new, and both come off joins that already exist
                -- or cost one more. What the row actually SHOWS is decided per
                -- analyst — see includes/inbox_display.php — but the data is sent
                -- regardless so switching a chip on is instant rather than a reload.
                tp.colour AS priority_colour,
                ts.colour AS status_colour,
                aa.full_name AS assignee_name,
                -- The consolidated view (#1554). Always selected, rendered only
                -- when the analyst is looking at more than one company — one
                -- LEFT JOIN is cheaper than a second query shape to maintain.
                t.tenant_id,
                tn.name AS company_name,
                (SELECT COUNT(*) FROM emails WHERE ticket_id = t.id) as email_count
            -- 🔴 DRIVEN FROM `tickets`, NOT FROM `emails`.
            --
            -- This used to be `FROM LatestEmails le INNER JOIN tickets t`, which
            -- quietly made the inbox a list of EMAILS wearing a ticket's clothes:
            -- a ticket with no email row was counted in every folder badge and
            -- appeared in none of them, and could not be opened by any route.
            -- The folder said 99 and the list showed 96.
            --
            -- A ticket with no email is not exotic. A merge moves the emails to
            -- the surviving ticket; anything that removes the last email leaves
            -- one behind. The inbox lists TICKETS, so tickets is what it reads.
            FROM tickets t
            LEFT JOIN LatestEmails le ON le.ticket_id = t.id AND le.rn = 1
            $joinExtras
            LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
            LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
            LEFT JOIN analysts aa ON aa.id = t.assigned_analyst_id
            LEFT JOIN users u ON u.id = t.user_id
            LEFT JOIN tenants tn ON tn.id = t.tenant_id
            -- A merged-away ticket has been absorbed into another. It is kept, and
            -- kept findable by number, but it is not sitting in a queue. The old
            -- query dropped it only by accident (the merge took its emails); now
            -- it is excluded deliberately, and the counts exclude it to match.
            WHERE t.merged_into_id IS NULL";

    $params = [];

    if ($department_id === 'unassigned') {
        $sql .= " AND t.department_id IS NULL";
    } elseif ($department_id !== null && $department_id !== '') {
        $sql .= " AND t.department_id = ?";
        $params[] = $department_id;
    }

    if ($assignee_id === 'unassigned') {
        $sql .= " AND t.assigned_analyst_id IS NULL";
    } elseif ($assignee_id !== null && $assignee_id !== '') {
        $sql .= " AND t.assigned_analyst_id = ?";
        $params[] = $assignee_id;
    }

    // Which team owns the ticket (#1566).
    //
    // 🔴 A FILTER, NOT A PERMISSION. This narrows what is on screen; it does not
    // widen what the analyst may see. The tenancy predicate and the department
    // visibility rules above still apply exactly as they did — asking for one
    // team's queue can only ever return a subset of what you could already read.
    if ($team_id === 'unassigned') {
        $sql .= " AND t.assigned_team_id IS NULL";
    } elseif ($team_id !== null && $team_id !== '') {
        $sql .= " AND t.assigned_team_id = ?";
        $params[] = (int)$team_id;
    }

    if ($status !== null && $status !== '') {
        $sql .= " AND ts.name = ?";
        $params[] = $status;
    }

    // Multi-tenancy: scope the list to the analyst's active company (no-op at N=1).
    list($tenantSql, $tenantParams) = ticketScopeFilter($conn, $analystId);
    $sql .= $tenantSql;
    $params = array_merge($params, $tenantParams);

    // Trash: the Trash folder shows ONLY soft-deleted tickets; every other view
    // hides them.
    $sql .= !empty($request['trashed'])
        ? " AND t.deleted_datetime IS NOT NULL"
        : " AND t.deleted_datetime IS NULL";

    // Snoozed (#933): sleeping tickets leave every folder and gather in their own,
    // exactly as trashed ones do. The Trash view is excepted so a ticket that was
    // snoozed and then binned is still findable where it was put last.
    if (!empty($request['snoozed'])) {
        $sql .= snoozeOnlySql($conn, 't');
    } elseif (empty($request['trashed'])) {
        $sql .= snoozeHiddenSql($conn, 't');
    }

    // The view filter (#149) - "My tickets" / "Hide closed". The same helper the
    // folder counts use, so the list and its badge cannot disagree. Trash and
    // Snoozed are exempt on both sides: their counts are unfiltered too.
    if (empty($request['trashed']) && empty($request['snoozed'])) {
        $sql .= inboxViewFilterSql(['mine'=>!empty($request['mine']), 'hide_closed'=>!empty($request['hide_closed'])], $analystId, 't');
    }

    return [$sql, $params, $snoozeReady];
}

/** Keep the legacy timestamp, boolean and expired-snooze response semantics. */
function ticketListFormat(array $emails): array
{
    // Format dates for display
    foreach ($emails as &$email) {
        if ($email['received_datetime']) {
            $email['received_datetime'] = date('Y-m-d\TH:i:s', strtotime($email['received_datetime']));
        }
        // Convert bit fields to boolean
        $email['is_read'] = (bool)$email['is_read'];
        $email['has_attachments'] = (bool)$email['has_attachments'];
        // Only report a snooze that is still in the future — an expired one has
        // already woken, and a row badge saying "until last Tuesday" is noise.
        if (!empty($email['snoozed_until']) && strtotime($email['snoozed_until'] . ' UTC') <= time()) {
            $email['snoozed_until'] = null;
            $email['snooze_reason'] = null;
        }
    }

    return $emails;
}


// ===========================================================================
// THE TICKET TABLE (PR #213) - a paginated, server-side queue
// ===========================================================================
//
// Everything below serves api/tickets/table.php (a page of rows plus the filter
// counts) and api/tickets/table_export.php (the whole matching list as CSV).
// Both start from ticketListBase(), so the table, its export and the message
// list can never disagree about which tickets an analyst may see.
//
// 🔑 THE REQUEST IS VALIDATED BEFORE ANY SQL IS BUILT. ticketListQuery() turns
// the raw $_GET into a checked array, and nothing after it reads $_GET. Sort
// columns, filter columns and export columns are looked up in the fixed maps
// below - a value the caller sends is only ever a KEY into one of them, never
// text that reaches the SQL.

/**
 * How the table can be exported (Tickets -> Settings -> General -> Who can export
 * the ticket list). The value is stored in system_settings 'ticket_list_export',
 * so a case's value must never change.
 *
 * Administrators only is the default, including on an install that has never
 * saved the setting: it is a one-click export of the whole filtered queue, a new
 * way for ticket data to leave FreeITSM, so it starts narrow (design decision 2).
 */
enum TicketListExport: string
{
    case Admins      = 'admins';         // "Administrators only"
    case TicketUsers = 'ticket_users';   // "Anyone with Tickets"
    case Nobody      = 'nobody';
}

/**
 * The six columns the table can filter on, and what each needs.
 *
 *   key (the column key the browser uses) => [
 *       the field in a row from ticketListBase(),
 *       the tickets column to filter in SQL,
 *       the lookup table and its label column, for the filter's counts,
 *   ]
 *
 * One map for all three uses, so a seventh filter is added in one place.
 */
function ticketListFilters(): array
{
    return [
        'department_id'  => ['department_id',       't.department_id',       'departments',       'name'],
        'team_id'        => ['assigned_team_id',    't.assigned_team_id',    'teams',             'name'],
        'assignee_id'    => ['assigned_analyst_id', 't.assigned_analyst_id', 'analysts',          'full_name'],
        'status_id'      => ['status_id',           't.status_id',           'ticket_statuses',   'name'],
        'ticket_type_id' => ['ticket_type_id',      't.ticket_type_id',      'ticket_types',      'name'],
        'priority_id'    => ['priority_id',         't.priority_id',         'ticket_priorities', 'name'],
    ];
}

/**
 * The columns the table can sort on: column key => the field in a row from
 * ticketListBase() to order by. Priority sorts by its display order, not its
 * name, so Critical comes before Low rather than after it.
 */
function ticketListSorts(): array
{
    return [
        'ticket_number'       => 'ticket_number',
        'created_datetime'    => 'created_datetime',
        'priority_id'         => 'priority_order',
        'status_id'           => 'status',
        'assignee_id'         => 'assignee_name',
        'work_start_datetime' => 'work_start_datetime',
        'work_end_datetime'   => 'work_end_datetime',
        'snoozed_until'       => 'snoozed_until',
        'requester_name'      => 'requester_name',      // GH #292
        'requester_address'   => 'requester_address',
    ];
}

/**
 * The columns that may leave through the CSV: column key => the field in a row.
 * Only what the table itself offers - an export is never a way to reach a field
 * the screen does not show.
 */
function ticketListExportColumns(): array
{
    return [
        'ticket_number'       => 'ticket_number',
        'subject'             => 'subject',
        'created_datetime'    => 'created_datetime',
        'priority_id'         => 'priority',
        'status_id'           => 'status',
        'assignee_id'         => 'assignee_name',
        'department_id'       => 'department_name',
        'team_id'             => 'team_name',
        'ticket_type_id'      => 'ticket_type_name',
        'work_start_datetime' => 'work_start_datetime',
        'work_end_datetime'   => 'work_end_datetime',
        'snoozed_until'       => 'snoozed_until',
        'company_name'        => 'company_name',
        'requester_name'      => 'requester_name',      // GH #292
        'requester_address'   => 'requester_address',
    ];
}

/**
 * Check the table's request and turn it into the array the functions below take.
 * Throws InvalidArgumentException (a 400) on anything it does not recognise,
 * rather than quietly ignoring it - a request the page did not build is not one
 * worth guessing at.
 *
 * Returns:
 *   page, pageSize    1-based page; 25, 50 or 100 rows
 *   sort              ['key' => a ticketListSorts() key, 'dir' => 'asc'|'desc']
 *   search            the search box, trimmed (500 characters at most)
 *   filters           filter key => list of ids, or 'unassigned' for "none"
 *   context           what the folder pane says: view (active/snoozed/trash),
 *                     mine, includeClosed, and searchContent (search message
 *                     bodies, notes and documents rather than the subject line)
 *
 * @param array $input  the request, normally $_GET
 */
function ticketListQuery(array $input): array
{
    // A scalar parameter as a string. An array where a string belongs (?q[]=x) is
    // refused rather than turned into "Array".
    $string = static function (string $key, string $default = '') use ($input): string {
        if (!isset($input[$key])) return $default;
        if (!is_scalar($input[$key])) throw new InvalidArgumentException('Invalid ' . $key);
        return (string)$input[$key];
    };
    $bool = static function (string $key, string $default) use ($string): bool {
        $value = $string($key, $default);
        if (!in_array($value, ['0', '1'], true)) throw new InvalidArgumentException('Invalid ' . $key);
        return $value === '1';
    };

    $page = $string('page', '1');
    $size = $string('page_size', '50');
    if (!ctype_digit($page) || (int)$page < 1 || (int)$page > 10000000 || !in_array($size, ['25', '50', '100'], true)) {
        throw new InvalidArgumentException('Invalid page');
    }

    $sort = $string('sort', 'created_datetime');
    $dir  = $string('dir', 'desc');
    $view = $string('view', 'active');
    if (!isset(ticketListSorts()[$sort]) || !in_array($dir, ['asc', 'desc'], true)
        || !in_array($view, ['active', 'snoozed', 'trash'], true)) {
        throw new InvalidArgumentException('Invalid list option');
    }

    // Filters arrive as JSON: {"status_id": ["3", "unassigned"], ...}. Bounded so a
    // hand-built request cannot ask for an IN() list of a million ids.
    $filters = json_decode($string('filters', '{}'), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($filters) || count($filters) > count(ticketListFilters())) {
        throw new InvalidArgumentException('Invalid filters');
    }
    foreach ($filters as $key => &$values) {
        if (!isset(ticketListFilters()[$key]) || !is_array($values) || count($values) > 200) {
            throw new InvalidArgumentException('Invalid filter');
        }
        foreach ($values as &$value) {
            // Every filter is an id column, so a value is a positive whole number -
            // or 'unassigned', which means "this column is empty".
            $isId = is_scalar($value) && ctype_digit((string)$value) && (int)$value >= 1;
            if (!$isId && $value !== 'unassigned') throw new InvalidArgumentException('Invalid filter value');
            $value = (string)$value;
        }
        unset($value);
        $values = array_values(array_unique($values));
    }
    unset($values);

    $search = trim($string('q'));
    if (mb_strlen($search) > 500) throw new InvalidArgumentException('Search is too long');

    return [
        'page'     => (int)$page,
        'pageSize' => (int)$size,
        'sort'     => ['key' => $sort, 'dir' => $dir],
        'search'   => $search,
        'filters'  => $filters,
        'context'  => [
            'view'          => $view,
            'mine'          => $bool('mine', '0'),
            'includeClosed' => $bool('include_closed', '1'),
            'searchContent' => $bool('search_content', '0'),
        ],
    ];
}

/**
 * The SQL for every ticket that matches the query - not one page of them. The
 * page, the filter counts and the CSV all wrap this, so all three answer the same
 * question.
 *
 * 🔑 THE ANALYST'S SCOPE COMES FROM ticketListBase(), the inbox's own query, with
 * its company filter, trash, snooze and "My tickets" / "Hide closed" rules. The
 * table only ever narrows that; nothing here can widen it.
 *
 * @param array $query  from ticketListQuery()
 * @param string|null $omitFilter  leave this one filter out. Used for that
 *                                 filter's own counts, so its list still shows
 *                                 the values you could switch to.
 * @return array [$sql, $params]
 */
function ticketListSql(PDO $conn, int $analystId, array $query, ?string $omitFilter = null): array
{
    $ctx = $query['context'];
    [$sql, $args] = ticketListBase(
        $conn,
        $analystId,
        [
            'trashed'     => $ctx['view'] === 'trash',
            'snoozed'     => $ctx['view'] === 'snoozed',
            'mine'        => $ctx['mine'],
            'hide_closed' => !$ctx['includeClosed'],
        ],
        // The extra columns the table shows, sorts or filters on. Passed in rather
        // than spliced into the inbox's SQL, so a later change to that query cannot
        // make them silently disappear (design page, section 7).
        ['t.created_datetime', 't.status_id', 't.ticket_type_id', 't.priority_id',
         'tp.display_order AS priority_order', 'qd.name AS department_name',
         'qt.name AS team_name', 'qtt.name AS ticket_type_name'],
        ['LEFT JOIN departments qd ON qd.id = t.department_id',
         'LEFT JOIN teams qt ON qt.id = t.assigned_team_id',
         'LEFT JOIN ticket_types qtt ON qtt.id = t.ticket_type_id']
    );

    if ($query['search'] !== '') {
        if ($ctx['searchContent']) {
            // "Search message bodies, notes and documents": the same full-text index
            // and the same per-analyst scope as the search panel (#144), so it finds
            // nothing the analyst could not find there.
            require_once __DIR__ . '/search/search.php';
            if (!searchCorpusReady($conn)) throw new RuntimeException('Content search is unavailable');
            $parsed = searchParseQuery($query['search'], searchMinTokenSize($conn), searchStopwords($conn));
            if (!$parsed['terms'] && !$parsed['phrases']) {
                throw new InvalidArgumentException('No searchable words; use longer words');
            }
            [$scope, $scopeArgs] = searchScopeToSql(searchScopeForAnalyst($conn, $analystId, [
                'require_ticket'   => true,
                'include_internal' => true,
                'include_deleted'  => $ctx['view'] === 'trash',
            ]), 'sd');
            $sql .= ' AND EXISTS (SELECT 1 FROM search_documents sd WHERE sd.ticket_id = t.id'
                  . ' AND MATCH(sd.title, sd.body) AGAINST (? IN BOOLEAN MODE)' . $scope . ')';
            $args = array_merge($args, [$parsed['expr']], $scopeArgs);
        } else {
            // The plain search box: number, subject, requester, and any email's
            // subject, sender or recipients.
            $sql .= ' AND (t.ticket_number LIKE ? OR t.subject LIKE ? OR u.email LIKE ?'
                  . ' OR EXISTS (SELECT 1 FROM emails se WHERE se.ticket_id = t.id'
                  . ' AND (se.subject LIKE ? OR se.from_address LIKE ? OR se.to_recipients LIKE ?)))';
            $args = array_merge($args, array_fill(0, 6, likeContainsPattern($query['search'])));
        }
    }

    // Each filter is (column IS NULL OR column IN (...)), the NULL half only when
    // 'unassigned' was ticked. Filters combine with AND, values within one with OR.
    foreach ($query['filters'] as $key => $values) {
        if ($key === $omitFilter || !$values) continue;
        $column = ticketListFilters()[$key][1];
        $ids    = array_values(array_filter($values, fn($v) => $v !== 'unassigned'));
        $parts  = [];
        if (count($ids) !== count($values)) $parts[] = "$column IS NULL";
        if ($ids) {
            $parts[] = "$column IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = array_merge($args, $ids);
        }
        $sql .= ' AND (' . implode(' OR ', $parts) . ')';
    }

    return [$sql, $args];
}

/**
 * The ORDER BY for the query. Empty values sort last whichever way you sort, and
 * the ticket id breaks ties - without it, rows with the same value could swap
 * between two page loads and one would appear on both pages and the other on
 * neither.
 */
function ticketListOrder(array $query): string
{
    $column = ticketListSorts()[$query['sort']['key']];
    return " ORDER BY ($column IS NULL) ASC, $column " . $query['sort']['dir'] . ', ticket_id DESC';
}

/**
 * One page of rows, the total, and the counts for each filter's list.
 *
 * A filter's counts leave that filter out (see ticketListSql's $omitFilter) and
 * keep every other one, so ticking Status = Open still shows how many are Closed.
 *
 * @param array $query  from ticketListQuery()
 */
function ticketListRead(PDO $conn, int $analystId, array $query): array
{
    [$sql, $args] = ticketListSql($conn, $analystId, $query);

    $count = $conn->prepare("SELECT COUNT(*) FROM ($sql) queue");
    $count->execute($args);
    $total = (int)$count->fetchColumn();

    // A page past the end (the list shrank since the last click) shows the last page.
    $page   = min($query['page'], max(1, (int)ceil($total / $query['pageSize'])));
    $offset = ($page - 1) * $query['pageSize'];
    $stmt = $conn->prepare("SELECT * FROM ($sql) queue" . ticketListOrder($query)
        . ' LIMIT ' . $query['pageSize'] . ' OFFSET ' . $offset);
    $stmt->execute($args);
    $rows = ticketListFormat($stmt->fetchAll(PDO::FETCH_ASSOC));
    // The message list's row id - an email id, or the negative ticket id for a
    // ticket with no email (see the 🔑 in ticketListBase). Selection, drag and the
    // reading pane all key off it, so the table rows carry the same one.
    foreach ($rows as &$row) $row['inbox_id'] = (int)$row['id'];
    unset($row);

    $facets = [];
    foreach (ticketListFilters() as $key => [$field, , $table, $label]) {
        [$facetSql, $facetArgs] = ticketListSql($conn, $analystId, $query, $key);
        $stmt = $conn->prepare("SELECT COALESCE(CAST(queue.$field AS CHAR), 'unassigned') AS value,
                                       COALESCE(l.$label, '—') AS label, COUNT(*) AS count
                                FROM ($facetSql) queue
                                LEFT JOIN $table l ON l.id = queue.$field
                                GROUP BY queue.$field, l.$label
                                ORDER BY label");
        $stmt->execute($facetArgs);
        $facets[$key] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $query['pageSize'], 'facets' => $facets];
}

/**
 * One CSV cell, made safe to open in a spreadsheet. A cell starting with = + - @
 * (after any spaces or control characters) is a formula to Excel, and a ticket
 * subject is text a stranger wrote - "=HYPERLINK(...)" in a subject must arrive
 * as text, not as a link. A leading apostrophe is the conventional fix.
 */
function ticketListCsvCell($value): string
{
    $text = (string)($value ?? '');
    return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $text) ? "'" . $text : $text;
}

/**
 * May this analyst export the ticket list? Checked by table_export.php on EVERY
 * request, not just by hiding the button, so a direct request is refused too.
 * The caller has already required Tickets access.
 */
function ticketListCanExport(PDO $conn, int $analystId): bool
{
    try {
        $stored = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_list_export'")->fetchColumn();
    } catch (Throwable) {
        $stored = false;
    }
    return match (TicketListExport::tryFrom((string)$stored) ?? TicketListExport::Admins) {
        TicketListExport::Nobody      => false,
        TicketListExport::TicketUsers => true,
        TicketListExport::Admins      => analystIsAdmin($conn, $analystId),
    };
}

/**
 * This analyst's choice of list: 'messages' (the default) or 'table'. Personal,
 * and independent of the workspace - it changes how the list is shown, never how
 * a ticket is.
 */
function ticketListLayout(PDO $conn, int $analystId): string
{
    try {
        $stmt = $conn->prepare('SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = ?');
        $stmt->execute([$analystId, 'tickets_list_layout']);
        return $stmt->fetchColumn() === 'table' ? 'table' : 'messages';
    } catch (Throwable) {
        return 'messages';
    }
}

/**
 * How the inbox's Folders column behaves for this analyst (discussion #292):
 * 'always' (shown, the default), 'click' (a thin strip; click it, or press [, to
 * open the folders over the list) or 'hover' (the strip opens when the pointer is
 * on it). Preferences -> Left panels. Desktop only - phones keep their panes.
 */
function ticketFoldersMode(PDO $conn, int $analystId): string
{
    try {
        $stmt = $conn->prepare('SELECT preference_value FROM user_preferences WHERE analyst_id = ? AND preference_key = ?');
        $stmt->execute([$analystId, 'tickets_sidebar_mode']);
        $v = (string)$stmt->fetchColumn();
        return in_array($v, ['click', 'hover'], true) ? $v : 'always';
    } catch (Throwable) {
        return 'always';
    }
}

/** The Messages / Table dropdown in the inbox's action row. */
function ticketListSelector(string $layout): string
{
    $html = '<span class="ticket-list-choice"><label for="ticketListSelect">' . htmlspecialchars(t('tickets.queue.layout')) . '</label>';
    $html .= '<select id="ticketListSelect" class="action-row-search" onchange="TicketTable.requestMode(this.value)">';
    foreach (['messages', 'table'] as $value) {
        $html .= '<option value="' . $value . '"' . ($value === $layout ? ' selected' : '') . '>'
               . htmlspecialchars(t('tickets.queue.' . $value)) . '</option>';
    }
    return $html . '</select></span>';
}
