<?php
/**
 * People — the section cards a person page and a company page share.
 *
 * Server-rendered: the page is one read of includes/people.php, and every
 * section in it has already been through its module's access and company
 * checks. A section the reader may not see is simply not in $sections, so
 * nothing here has to know about permissions.
 *
 * @wiki People-Developer-Guide
 */

const PPL_VISIBLE_ROWS = 10;

/**
 * HTML-escapes any value for output.
 *
 * @param mixed $s  the value to print; cast to string
 */
function pplE($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/**
 * An app-relative path made absolute with BASE_URL; '#' when there is none.
 *
 * @param ?string $rel  a path relative to the app root, e.g. 'tickets/?id=5'; null gives '#'
 */
function pplUrl(?string $rel): string { return $rel === null ? '#' : BASE_URL . $rel; }

/**
 * The coloured strip of counts across the top of a page.
 *
 * @param array $sections  the page's sections from includes/people.php, keyed by section ('tickets', 'assets'...)
 * @param bool $person  true on a person's page (person wording for assets, domains, projects), false elsewhere
 * @param array $labels  section key => label, replacing the standard label for that figure
 */
function pplStats(array $sections, bool $person, array $labels = []): string
{
    $out = '';
    // $labels renames a section's figure - a supplier's contracts are not "as customer".
    $add = function (string $key, string $label, string $value, string $class = '') use (&$out, $labels) {
        $label = $labels[$key] ?? $label;
        $out .= '<a class="ppl-stat ' . $class . '" href="#sec-' . $key . '"><span class="v">' . pplE($value) . '</span><span class="l">' . pplE($label) . '</span></a>';
    };
    if (isset($sections['people']))    $add('people', t('people.company.people'), (string)count($sections['people']));
    if (isset($sections['contacts']))  $add('contacts', t('people.supplier.contacts'), (string)count($sections['contacts']));
    if (isset($sections['groups']))    $add('groups', t('people.groups.title'), (string)count($sections['groups']));
    if (isset($sections['tickets']))   $add('tickets', t('people.section.tickets'), t('people.section.tickets_open', ['open' => $sections['tickets']['open'], 'total' => $sections['tickets']['total']]), $sections['tickets']['open'] > 0 ? 'accent' : '');
    if (isset($sections['assets']))    $add('assets', t($person ? 'people.section.assets_person' : 'people.section.assets'), (string)$sections['assets']['total']);
    if (isset($sections['contracts'])) $add('contracts', t('people.section.contracts'), (string)$sections['contracts']['total']);
    if (isset($sections['domains']))   $add('domains', t($person ? 'people.section.domains_person' : 'people.section.domains'), (string)$sections['domains']['total']);
    if (isset($sections['courses']))   $add('courses', t('people.section.courses'), (string)$sections['courses']['total']);
    if (isset($sections['forms']))     $add('forms', t('people.section.forms'), (string)$sections['forms']['total']);
    if (isset($sections['tasks']))     $add('tasks', t('people.section.contractor_tasks'), t('people.section.tickets_open', ['open' => $sections['tasks']['open'], 'total' => $sections['tasks']['total']]), $sections['tasks']['open'] > 0 ? 'accent' : '');
    if (isset($sections['projects']))  $add('projects', t($person ? 'people.section.projects_person' : 'people.section.projects'), (string)$sections['projects']['total']);
    if (isset($sections['access']))    $add('access', t('people.section.access'), (string)$sections['access']['total']);
    if (isset($sections['purchase_orders'])) $add('purchase_orders', t('people.section.purchase_orders'), (string)$sections['purchase_orders']['total']);
    if (isset($sections['shipments'])) $add('shipments', t('people.section.shipments'), (string)$sections['shipments']['total']);
    if (isset($sections['major_incidents'])) $add('major_incidents', t('people.section.major_incidents'), (string)$sections['major_incidents']['total']);
    if (isset($sections['news'])) $add('news', t('people.section.news'), t('people.section.news_open', ['open' => $sections['news']['open'], 'total' => $sections['news']['total']]), $sections['news']['open'] > 0 ? 'accent' : '');
    return $out === '' ? '' : '<div class="ppl-stats">' . $out . '</div>';
}

/**
 * One section card: a heading with its count, then a table or "Nothing yet".
 *
 * @param string $key  the section key, used for the card's id (sec-<key>) the stats strip links to
 * @param string $title  the card heading
 * @param int $count  the total shown beside the heading
 * @param array $head  the column headings, plain text
 * @param array $rows  one array of cells per row, each cell ALREADY-ESCAPED HTML; rows past PPL_VISIBLE_ROWS start hidden
 * @param bool $more  true to add the "only the first N are shown" note
 * @param string $extra  extra HTML after the count, e.g. an open/total line
 */
function pplCard(string $key, string $title, int $count, array $head, array $rows, bool $more = false, string $extra = ''): string
{
    $h = '<section class="ppl-card" id="sec-' . pplE($key) . '"><div class="ppl-card-h"><h3>' . pplE($title) . '</h3><span class="ppl-count">' . $count . '</span>' . $extra . '</div>';
    if (!$rows) return $h . '<div class="ppl-empty">' . pplE(t('people.section.empty')) . '</div></section>';
    $h .= '<div class="ppl-table-wrap"><table class="ppl-table"><thead><tr>';
    foreach ($head as $th) $h .= '<th>' . pplE($th) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $n => $cells) {
        $h .= $n >= PPL_VISIBLE_ROWS ? '<tr class="ppl-extra" hidden>' : '<tr>';
        foreach ($cells as $i => $c) $h .= '<td data-label="' . pplE($head[$i] ?? '') . '">' . $c . '</td>';
        $h .= '</tr>';
    }
    $h .= '</tbody></table></div>';
    if (count($rows) > PPL_VISIBLE_ROWS) {
        $h .= '<button type="button" class="ppl-showall" onclick="pplShowAll(this)">' . pplE(t('people.section.show_all', ['n' => count($rows)])) . '</button>';
    }
    if ($more) $h .= '<div class="ppl-more">' . pplE(t('people.section.more', ['n' => PEOPLE_SECTION_LIMIT])) . '</div>';
    return $h . '</section>';
}

/**
 * A link to an app-relative URL, or just the escaped text when the reader has nowhere to go.
 *
 * @param ?string $url  a path relative to the app root; null for plain text with no link
 * @param string $text  the link text, escaped here
 */
function pplLink(?string $url, string $text): string
{
    return $url === null ? pplE($text) : '<a href="' . pplE(pplUrl($url)) . '">' . pplE($text) . '</a>';
}

/**
 * A status pill, optionally in a colour (passed as the --pill CSS variable); '' for empty text.
 *
 * @param ?string $text  the pill text, escaped here; null or '' gives ''
 * @param ?string $colour  a CSS colour for the pill; null for the default
 * @param string $class  extra CSS classes, e.g. 'muted', 'good', 'bad'
 */
function pplPill(?string $text, ?string $colour = null, string $class = ''): string
{
    if ($text === null || $text === '') return '';
    $style = $colour ? ' style="--pill:' . pplE($colour) . '"' : '';
    return '<span class="ppl-pill ' . $class . ($colour ? ' coloured' : '') . '"' . $style . '>' . pplE($text) . '</span>';
}

/**
 * The Tickets card: number, subject, status, priority, then the analyst (person page) or requester (company page), and the open/total count.
 *
 * @param array $s  the tickets section from includes/people.php: rows, total, open
 * @param bool $person  true on a person's page (shows the analyst), false on a company page (shows the requester)
 */
function pplSectionTickets(array $s, bool $person): string
{
    $head = [t('people.section.col_number'), t('people.section.col_subject'), t('people.section.col_status'), t('people.section.col_priority')];
    $head[] = $person ? t('people.section.col_analyst') : t('people.section.col_requester');
    $head[] = t('people.section.col_raised');
    $rows = array_map(fn($r) => [
        '<span class="ppl-ref">' . pplLink($r['url'], $r['number'] ?: '#' . $r['id']) . '</span>',
        pplE($r['subject']),
        pplPill($r['status'], $r['status_colour']),
        pplE($r['priority']),
        pplE($person ? $r['analyst'] : $r['requester']),
        pplE(fmt_date($r['created'])),
    ], $s['rows']);
    $extra = '<span class="ppl-sub">' . pplE(t('people.section.tickets_open', ['open' => $s['open'], 'total' => $s['total']])) . '</span>';
    return pplCard('tickets', t('people.section.tickets'), $s['total'], $head, $rows, $s['total'] > count($s['rows']), $extra);
}

/**
 * The Assets card: asset, type, model, status, then the date assigned (person page) or who holds it (company page).
 *
 * @param array $s  the assets section from includes/people.php: rows, total
 * @param bool $person  true on a person's page (shows the date assigned), false elsewhere (shows who holds it)
 * @param ?string $title  a heading to use instead of the standard one; null for the standard
 */
function pplSectionAssets(array $s, bool $person, ?string $title = null): string
{
    $head = [t('people.section.col_asset'), t('people.section.col_type'), t('people.section.col_model'), t('people.section.col_status')];
    $head[] = $person ? t('people.section.col_since') : t('people.section.col_holder');
    $rows = array_map(fn($r) => [
        pplLink($r['url'], $r['name']),
        pplE($r['type']),
        pplE($r['model']),
        pplE($r['status']),
        pplE($person ? fmt_date($r['assigned']) : ($r['holder'] ?? '')),
    ], $s['rows']);
    return pplCard('assets', $title ?? t($person ? 'people.section.assets_person' : 'people.section.assets'), $s['total'], $head, $rows, $s['total'] > count($s['rows']));
}

/**
 * The Contracts card: contract, the other party (unless $withParty is false), status and end date, with inactive contracts marked.
 *
 * @param array $s  the contracts section from includes/people.php: rows, total
 * @param bool $withParty  false on a supplier's own page, to leave out the "With" column
 * @param ?string $title  a heading to use instead of the standard one; null for the standard
 */
function pplSectionContracts(array $s, bool $withParty = true, ?string $title = null): string
{
    // A supplier's own page leaves out "With" - every row would name the supplier.
    $head = $withParty
        ? [t('people.section.col_contract'), t('people.section.col_with'), t('people.section.col_status'), t('people.section.col_ends')]
        : [t('people.section.col_contract'), t('people.section.col_status'), t('people.section.col_ends')];
    $rows = array_map(function ($r) use ($withParty) {
        $cells = [pplLink($r['url'], trim(($r['number'] ? $r['number'] . ' - ' : '') . $r['title'])) . ($r['is_active'] ? '' : ' ' . pplPill(t('people.section.inactive'), null, 'muted'))];
        if ($withParty) $cells[] = pplE($r['party']);
        $cells[] = pplE($r['status']);
        $cells[] = pplE(peopleBareDate($r['end']));
        return $cells;
    }, $s['rows']);
    return pplCard('contracts', $title ?? t('people.section.contracts'), $s['total'], $head, $rows);
}

/**
 * The Purchase orders card (7.0.0): number and title, status, date and total, with what they
 * add up to by year beside the count - one figure per currency, never added across them.
 *
 * @param array $s  the purchase_orders section from includes/people.php: rows, total, by_year
 */
function pplSectionPurchaseOrders(array $s): string
{
    require_once __DIR__ . '/../../includes/money.php';
    $head = [t('people.section.col_po'), t('people.section.col_status'), t('people.section.col_po_date'), t('people.section.col_po_total')];
    $rows = array_map(fn($r) => [
        pplLink($r['url'], $r['number'] . ' - ' . $r['title']),
        pplPill((string)$r['status'], $r['status_colour']),
        pplE(peopleBareDate($r['date'])),
        pplE($r['total'] !== null ? Money::format($r['total'], $r['currency']) : ''),
    ], $s['rows']);
    $spend = array_map(fn($y) => t('people.section.po_spend_year', ['year' => $y['year'], 'amount' => Money::format($y['total'], $y['currency'])]), $s['by_year']);
    $extra = $spend ? '<span class="ppl-dim" style="margin-left:auto">' . pplE(implode(' · ', array_slice($spend, 0, 3))) . '</span>' : '';
    return pplCard('purchase_orders', t('people.section.purchase_orders'), $s['total'], $head, $rows, $s['total'] > count($s['rows']), $extra);
}

/**
 * The Domains card: domain, the roles it plays when the rows carry them, status, expiry and grade.
 *
 * @param array $s  the domains section from includes/people.php: rows (with roles on supplier and contact pages), total
 * @param bool $person  true on a person's page, for the heading only
 * @param ?string $title  a heading to use instead of the standard one; null for the standard
 */
function pplSectionDomains(array $s, bool $person, ?string $title = null): string
{
    // Supplier and contact pages say HOW each domain involves them (#162).
    $roles = $s['rows'] && array_key_exists('roles', $s['rows'][0]);
    $head = [t('people.section.col_domain')];
    if ($roles) $head[] = t('people.section.col_as');
    array_push($head, t('people.section.col_status'), t('people.section.col_expires'), t('people.section.col_grade'));
    $rows = array_map(function ($r) use ($roles) {
        $cells = [pplLink($r['url'], $r['name']) . ($r['name'] !== $r['domain'] ? '<div class="ppl-dim">' . pplE($r['domain']) . '</div>' : '')];
        if ($roles) $cells[] = implode(' ', array_map(fn($x) => pplPill(t('people.section.domain_role.' . $x), null, 'muted'), $r['roles']));
        array_push($cells, pplPill($r['status'], $r['status_colour']), pplE(peopleBareDate($r['expiry'])), pplE($r['grade']));
        return $cells;
    }, $s['rows']);
    return pplCard('domains', $title ?? t($person ? 'people.section.domains_person' : 'people.section.domains'), $s['total'], $head, $rows);
}

/**
 * A person's Courses card: each course with its status pill, progress (or completion date) and deadline, overdue ones marked.
 *
 * @param array $s  the person's courses section from includes/people.php: rows, total
 */
function pplSectionCoursesPerson(array $s): string
{
    $head = [t('people.section.col_course'), t('people.section.col_status'), t('people.section.col_progress'), t('people.section.col_deadline')];
    $rows = array_map(function ($r) {
        $status = t('people.section.course_status.' . $r['status']);
        if (str_starts_with($status, 'people.')) $status = $r['status'];
        $done = in_array($r['status'], ['completed', 'passed'], true);
        $progress = $done ? pplE(fmt_date($r['completed'])) : ($r['lesson_count'] > 0 ? pplE(t('people.section.lesson_of', ['n' => $r['lesson_position'], 'total' => $r['lesson_count']])) : '');
        return [
            pplE($r['title']),
            pplPill($status, null, $done ? 'good' : ($r['is_overdue'] ? 'bad' : '')),
            $progress,
            pplE(peopleBareDate($r['deadline'])) . ($r['is_overdue'] ? ' ' . pplPill(t('people.section.overdue'), null, 'bad') : ''),
        ];
    }, $s['rows']);
    return pplCard('courses', t('people.section.courses'), $s['total'], $head, $rows);
}

/**
 * A company's Courses card: each course with how many of its people have finished it and how many are part-way.
 *
 * @param array $s  the company's courses section from includes/people.php: rows (finished, in_progress), total
 */
function pplSectionCoursesCompany(array $s): string
{
    $head = [t('people.section.col_course'), t('people.section.col_finished'), t('people.section.col_in_progress')];
    $rows = array_map(fn($r) => [pplE($r['title']), (string)$r['finished'], (string)$r['in_progress']], $s['rows']);
    return pplCard('courses', t('people.section.courses'), $s['total'], $head, $rows);
}

/**
 * The Forms card: form, when submitted, who by (company page), approval state and the ticket it raised.
 *
 * @param array $s  the forms section from includes/people.php: rows, total
 * @param bool $person  true on a person's page; false adds the "By" column
 */
function pplSectionForms(array $s, bool $person): string
{
    $head = [t('people.section.col_form'), t('people.section.col_submitted')];
    if (!$person) $head[] = t('people.section.col_by');
    array_push($head, t('people.section.col_approval'), t('people.section.col_ticket'));
    $rows = array_map(function ($r) use ($person) {
        $cells = [pplLink($r['url'], $r['form']), pplE(fmt_datetime($r['submitted']))];
        if (!$person) $cells[] = pplE($r['submitter']);
        $cells[] = pplE($r['approval'] ? ucfirst(str_replace('_', ' ', $r['approval'])) : '');
        $cells[] = $r['ticket'] ? pplLink($r['ticket_url'], $r['ticket']) : '';
        return $cells;
    }, $s['rows']);
    return pplCard('forms', t('people.section.forms'), $s['total'], $head, $rows, $s['total'] >= PEOPLE_SECTION_LIMIT);
}

/**
 * A person's RACI duties on one project, one line per letter: "Accountable for
 * Phones working on day one, Every desk patched and 2 more". The full list is
 * the line's tooltip.
 *
 * @param array $duties  RACI letter ('R', 'A', 'C', 'I') => list of item titles
 */
function pplRaciDuties(array $duties): string
{
    $h = '';
    foreach ($duties as $letter => $titles) {
        $shown = array_slice($titles, 0, 2);
        $items = implode(', ', $shown) . (count($titles) > 2 ? ' ' . t('people.section.duty_more', ['n' => count($titles) - 2]) : '');
        $h .= '<div class="ppl-dim" title="' . pplE(implode("\n", $titles)) . '">'
            . pplE(t('people.section.duty', ['role' => t('projects.raci.' . strtolower($letter)), 'items' => $items])) . '</div>';
    }
    return $h;
}

/**
 * Projects (3.2.0): a person's memberships with their role and RACI duties, or a company's projects.
 *
 * @param array $s  the projects section from includes/people.php: rows, total
 * @param bool $person  true on a person's page, adding the role and RACI duties column
 */
function pplSectionProjects(array $s, bool $person): string
{
    $head = [t('people.section.col_project')];
    if ($person) $head[] = t('people.section.col_role');
    array_push($head, t('people.section.col_status'), t('people.section.col_progress'), t('people.section.col_owner'), t('people.section.col_target'));
    $health = ['green' => 'good', 'amber' => '', 'red' => 'bad'];
    $rows = array_map(function ($r) use ($person, $health) {
        $status = t('projects.status.' . $r['status']);
        $cells = ['<span class="ppl-swatch" style="background:' . pplE($r['colour']) . '"></span>' . pplLink($r['url'], $r['name']) . '<div class="ppl-dim">' . pplE($r['code']) . '</div>'];
        if ($person) $cells[] = pplE($r['role'] ?? '') . pplRaciDuties($r['duties'] ?? []);
        array_push($cells,
            pplPill($status, null, $health[$r['health']] ?? 'muted'),
            pplE($r['progress'] . '%'),
            pplE($r['owner'] ?? ''),
            pplE(peopleBareDate($r['target_end_date'])));
        return $cells;
    }, $s['rows']);
    return pplCard('projects', t($person ? 'people.section.projects_person' : 'people.section.projects'), $s['total'], $head, $rows, $s['total'] >= PEOPLE_SECTION_LIMIT);
}

/**
 * Contractors (3.3.0): the tasks given to a supplier, or to one person there.
 *
 * @param array $s  the contractor tasks section from includes/people.php: rows, total, open
 * @param bool $byContact  true on a contact's page; false (supplier page) adds the contact column
 */
function pplSectionContractorTasks(array $s, bool $byContact): string
{
    $head = [t('people.section.col_task'), t('people.section.col_status'), t('people.section.col_due'), t('people.section.col_project')];
    if (!$byContact) $head[] = t('people.section.col_contact');
    $head[] = t('people.section.col_chased_by');
    $rows = array_map(function ($r) use ($byContact) {
        $cells = [pplLink($r['url'], $r['title']), pplPill((string)$r['status'], $r['status_colour']),
                  pplE(peopleBareDate($r['due_date'])) . ($r['late'] ? ' ' . pplPill(t('people.section.overdue'), null, 'bad') : ''),
                  $r['project'] ? pplLink($r['project_url'], $r['project']) : ''];
        if (!$byContact) $cells[] = pplE($r['contact'] ?? '');
        $cells[] = pplE($r['owner'] ?? '');
        return $cells;
    }, $s['rows']);
    return pplCard('tasks', t('people.section.contractor_tasks'), $s['total'], $head, $rows, $s['total'] >= PEOPLE_SECTION_LIMIT);
}

/**
 * A directory group's type in the words the Entra portal uses, or '' when unknown.
 *
 * @param ?string $kind  directory_groups.group_kind: security | mail-security | microsoft365 | distribution
 */
function pplGroupKind(?string $kind): string
{
    $known = ['security', 'mail-security', 'microsoft365', 'distribution'];
    return in_array($kind, $known, true) ? t('people.groups.kind_' . str_replace('-', '_', $kind)) : '';
}

/**
 * The company page's Groups card: each group with members here, and how many.
 *
 * @param array $rows  from peopleCompanyGroups(): id, name, kind, here
 */
function pplSectionCompanyGroups(array $rows): string
{
    $head = [t('people.groups.col_name'), t('people.groups.col_kind'), t('people.groups.col_here')];
    $cells = array_map(fn($g) => [
        '<a href="group.php?id=' . (int)$g['id'] . '">' . pplE($g['name']) . '</a>',
        pplE(pplGroupKind($g['kind'])),
        (string)(int)$g['here'],
    ], $rows);
    return pplCard('groups', t('people.groups.title'), count($rows), $head, $cells);
}

/**
 * Every section present, in a fixed order.
 *
 * @param array $sections  the page's sections from includes/people.php, keyed by section
 * @param bool $person  true on a person's page, false on a company page
 */
function pplSections(array $sections, bool $person): string
{
    $h = '';
    if (isset($sections['tickets']))   $h .= pplSectionTickets($sections['tickets'], $person);
    if (isset($sections['assets']))    $h .= pplSectionAssets($sections['assets'], $person);
    if (isset($sections['contracts'])) $h .= pplSectionContracts($sections['contracts']);
    if (isset($sections['domains']))   $h .= pplSectionDomains($sections['domains'], $person);
    if (isset($sections['courses']))   $h .= $person ? pplSectionCoursesPerson($sections['courses']) : pplSectionCoursesCompany($sections['courses']);
    if (isset($sections['forms']))     $h .= pplSectionForms($sections['forms'], $person);
    if (isset($sections['projects']))  $h .= pplSectionProjects($sections['projects'], $person);
    if (isset($sections['starters']))  $h .= pplSectionStarters($sections['starters']);
    if (isset($sections['licences']))  $h .= pplSectionLicences($sections['licences']);
    if (isset($sections['access']))    $h .= pplSectionAccess($sections['access']);
    if (isset($sections['shipments'])) $h .= pplSectionShipments($sections['shipments']);
    if (isset($sections['major_incidents'])) $h .= pplSectionMajorIncidents($sections['major_incidents']);
    if (isset($sections['news'])) $h .= pplSectionNews($sections['news']);
    return $h;
}

/**
 * Shipments (Logistics, #554): reference and what is in it, from -> to, the state in its own
 * colour, and the dispatched date (or the day it was created, before it leaves).
 *
 * @param array $s  the shipments section from includes/people.php peopleShipments(): rows, total
 * @param ?string $title  the card's title (the supplier page says "Shipments they carried")
 */
function pplSectionMajorIncidents(array $s): string
{
    $head = [t('people.section.col_mi'), t('people.section.col_ticket_ref'), t('people.section.col_mi_status'), t('people.section.col_mi_declared')];
    $rows = array_map(fn($r) => [
        pplLink($r['url'], $r['reference'] . ' - ' . $r['summary']),
        pplE((string)$r['ticket']),
        pplPill(t('major-incidents.status.' . $r['status']), null, $r['status'] === 'active' ? '' : 'muted'),
        pplE(peopleBareDate(substr((string)$r['declared'], 0, 10))),
    ], $s['rows']);
    return pplCard('major_incidents', t('people.section.major_incidents'), $s['total'], $head, $rows, $s['total'] > count($s['rows']));
}

/**
 * News (wiki News-Design): the live stories asking this person to confirm they have read them -
 * the story, when it is due, and whether they have (with when), are waiting, or are overdue.
 *
 * @param array $s  the news section from includes/people.php: rows, total, open
 */
function pplSectionNews(array $s): string
{
    $head = [t('people.section.col_story'), t('people.section.col_confirm_by'), t('people.section.col_confirmed')];
    $rows = array_map(fn($r) => [
        pplLink($r['url'], (string)$r['title']),
        pplE($r['confirm_by'] ? peopleBareDate($r['confirm_by']) : '-'),
        $r['state'] === 'confirmed'
            ? pplPill(t('people.section.news_confirmed_on', ['date' => peopleBareDate(substr((string)$r['confirmed_utc'], 0, 10))]), null, 'muted')
            : pplPill(t('people.section.news_' . $r['state'])),
    ], $s['rows']);
    return pplCard('news', t('people.section.news'), $s['total'], $head, $rows, $s['total'] > count($s['rows']));
}

function pplSectionShipments(array $s, ?string $title = null): string
{
    $end = function ($e) {
        if (!$e || empty($e['type'])) return '-';
        $label = trim((string)($e['label'] ?? ''));
        if ($e['type'] === 'address') $label = trim((string)strtok($label, "\n"));
        return $label !== '' ? $label : t('people.section.end_' . $e['type']);
    };
    $head = [t('people.section.col_shipment'), t('people.section.col_route'), t('people.section.col_ship_state'), t('people.section.col_ship_date')];
    $rows = array_map(fn($r) => [
        pplLink($r['url'], $r['reference'] . ($r['title'] ? ' - ' . $r['title'] : '')),
        pplE($end($r['from']) . ' -> ' . $end($r['to'])),
        pplPill((string)$r['state'], $r['state_colour']),
        pplE(peopleBareDate($r['date'])),
    ], $s['rows']);
    return pplCard('shipments', $title ?? t('people.section.shipments'), $s['total'], $head, $rows, $s['total'] > count($s['rows']));
}

/**
 * Access (Access-Module-Design stage 4): the services they have, then the ones they had.
 *
 * @param array $s  the access section: rows from AccessServicesService::forPerson(), total (current)
 */
function pplSectionAccess(array $s): string
{
    $head = [t('people.section.col_service'), t('people.section.col_status'), t('people.section.col_since'), t('people.section.col_access_why')];
    $rows = array_map(function ($r) {
        $state = $r['state'] === 'removed'
            ? pplPill(t('people.section.access_removed', ['date' => fmt_date($r['removed'])]), null, 'muted')
            : ($r['state'] === 'active' ? pplPill(t('people.section.access_has'), null, 'good') : pplPill(t('people.section.access_changing'), null, ''));
        return [
            pplLink('access/service.php?id=' . (int)$r['service_id'], $r['name'])
                . ($r['sensitivity'] === 'high' ? ' ' . pplPill(t('access.service.privileged'), null, 'bad') : ''),
            $state,
            pplE(fmt_date($r['since'])),
            pplE($r['state'] === 'removed' && $r['reason'] ? $r['reason'] : t('people.section.access_source_' . ($r['source'] ?: 'analyst'))),
        ];
    }, $s['rows']);
    return pplCard('access', t('people.section.access'), $s['total'], $head, $rows);
}

/**
 * Licences (GH #437): the seats the person uses, theirs or on a device they hold.
 *
 * @param array $s  the licences section: rows from SoftwareSeats::forPerson(), total
 */
function pplSectionLicences(array $s): string
{
    $head = [t('people.section.col_licence'), t('people.section.col_type'), t('people.section.col_for'), t('people.section.col_since')];
    $rows = array_map(fn($r) => [
        pplLink('software/licences/?licence=' . (int)$r['licence_id'], $r['app']) . ($r['publisher'] ? '<div class="ppl-dim">' . pplE($r['publisher']) . '</div>' : ''),
        // Stored as the English words; shown as the licences page shows them.
        pplE(['Per User' => t('software.licences.type_per_user'), 'Per Device' => t('software.licences.type_per_device'),
              'Site' => t('software.licences.type_site'), 'Concurrent' => t('software.licences.type_concurrent'),
              'Other' => t('software.licences.type_other')][$r['type'] ?? ''] ?? ($r['type'] ?? '')),
        $r['via_asset_id'] ? pplLink(entityLink('asset', (int)$r['via_asset_id']), (string)$r['via_asset']) : pplE(t('people.section.licence_them')),
        pplE(fmt_date($r['assigned'])),
    ], $s['rows']);
    return pplCard('licences', t('people.section.licences'), $s['total'], $head, $rows);
}

/**
 * Starters & leavers (4.6.0): the person's joining, moving and leaving cases.
 *
 * @param array $s  the starters section from includes/people.php: rows, total
 */
function pplSectionStarters(array $s): string
{
    $head = [t('people.section.col_case'), t('people.section.col_date'), t('people.section.col_status'), t('people.section.col_progress')];
    $tone = ['open' => '', 'done' => 'good', 'cancelled' => 'muted'];
    $rows = array_map(function ($r) use ($tone) {
        return [
            pplLink($r['url'], t('starters.kind.' . $r['kind'])) . ($r['template'] ? '<div class="ppl-dim">' . pplE($r['template']) . '</div>' : ''),
            pplE(peopleBareDate($r['effective_date'])),
            pplPill(t('starters.status.' . $r['status']), null, $tone[$r['status']] ?? ''),
            $r['steps_total'] ? pplE(t('people.section.steps_of', ['done' => $r['steps_done'], 'total' => $r['steps_total']])) : '',
        ];
    }, $s['rows']);
    return pplCard('starters', t('people.section.starters'), $s['total'], $head, $rows);
}

/** The <head> every People page shares. $extraCss: page stylesheets, linked
 *  BEFORE mobile.css so the mobile layer still wins its ties (Techniques §9).
 *
 * @param string $title  the page's own title, put into the <title> by pageTitle()
 * @param array $namespaces  the translation namespaces published to the page's JS
 * @param array $extraCss  stylesheet paths relative to the app root, e.g. 'assets/css/help.css?v=6'
 */
function pplHead(string $title, array $namespaces = ['common', 'people'], array $extraCss = []): void
{
    ?>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo pplE(pageTitle('people', $title)); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($namespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/tz.js?v=5"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/people.css?v=36">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/person-photo.css?v=1">
    <?php foreach ($extraCss as $css): ?><link rel="stylesheet" href="<?php echo BASE_URL . pplE($css); ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/mobile.css?v=213">
    <script>function pplShowAll(b) { b.closest('.ppl-card').querySelectorAll('tr.ppl-extra').forEach(function (r) { r.hidden = false; }); b.remove(); }</script>
    <?php
}

/**
 * Two letters for an avatar.
 *
 * @param string $name  a name or an email address
 */
function pplInitials(string $name): string
{
    $parts = preg_split('/[\s@._-]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    $i = mb_strtoupper(mb_substr($parts[0] ?? '?', 0, 1));
    if (count($parts) > 1) $i .= mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));
    return $i;
}
