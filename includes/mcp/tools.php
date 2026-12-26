<?php
/**
 * The MCP server's tools (3.2.0) - api/mcp/index.php is the protocol, this is
 * what it offers.
 *
 * 🔑 A THIN ADAPTER OVER THE WARBOT REGISTRY (includes/warbot/tools.php), as
 * that file always intended: the same names, descriptions, schemas and plain PHP
 * handlers, plus a few tools only an MCP client gets (Projects, below).
 *
 * 🔑 READ-ONLY, EVERY ONE. Nothing here writes. An assistant reading tickets
 * can be fed instructions by whoever wrote the ticket; read-only makes that
 * embarrassing rather than dangerous. Writes are a later, separate decision.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * 🔴 THE GATE THIS FILE ADDS, AND WHY WARBOT DID NOT NEED IT
 *
 * Warbot answers in a war-room channel and checks only that the asker can open
 * the war room. Its tools are NOT company-scoped - its own header leaves "whose
 * data" open - and they do not check the module behind each answer. Exposed
 * as they are over MCP, an analyst limited to one company could read another
 * company's tickets through their assistant. So every tool here is declared
 * with:
 *
 *   module        the module whose data it reads - the key's analyst must be
 *                 able to open it (analystCanAccessModule);
 *   company_safe  true when the tool either reads install-wide data (services,
 *                 suppliers, the rota) or scopes itself (Knowledge visibility,
 *                 the Projects tools below). A tool that is NOT company-safe is
 *                 offered on a multi-company install only to a key that sees
 *                 every company (company_scope null) - never narrowed by guess.
 *                 company_scope here is the EFFECTIVE one (mcpEffectiveScope):
 *                 the key's companies narrowed to its analyst's.
 *
 * Plus the key's own API permission (mcp.read) and Warbot's capability rule. A
 * tool the key may not run is not LISTED, rather than listed and refused: an
 * assistant told about a tool it cannot use keeps reaching for it.
 */

require_once __DIR__ . '/../warbot/tools.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../service_context.php';   // ServiceError

/** name => [module, company_safe] for the Warbot tools. A Warbot tool not listed here is not offered. */
function mcpWarbotToolMap(): array
{
    return [
        'open_incidents'   => ['tickets',        false],
        'ticket_spike'     => ['tickets',        false],
        'related_tickets'  => ['tickets',        false],
        'on_call'          => ['tickets',        true],    // the rota is install-wide
        'service_status'   => ['service-status', true],    // services are install-wide
        'recent_changes'   => ['changes',        false],
        'asset_lookup'     => ['assets',         false],
        'impact_of'        => ['cmdb',           false],
        'known_errors'     => ['problems',       false],
        'supplier_contact' => ['contracts',      true],    // suppliers are install-wide; its contracts read the reader's companies (4th argument)
        'morning_checks'   => ['morning-checks', true],
        // NOT search_chat (security review, 2026-10-09): the war room's search
        // includes the analyst's DIRECT MESSAGES and private channels, and an
        // administrator can make a key act as any analyst - so a key would read
        // somebody's private conversations, which no screen lets an admin do.
        // NOT Warbot's search_knowledge either: it scopes by the analyst's ACTIVE
        // company (a session value an API call does not have) and ignores the
        // key's companies. MCP has its own, below, through KnowledgeViewer::forApiKey.
    ];
}

/** Every tool: [description, schema, module, company_safe, capability, handler(conn, args, analystId, apiKey)]. */
function mcpTools(): array
{
    static $tools = null;
    if ($tools !== null) return $tools;
    $tools = [];
    $warbot = warbotTools();
    foreach (mcpWarbotToolMap() as $name => [$module, $safe]) {
        if (!isset($warbot[$name])) continue;
        $w = $warbot[$name];
        $tools[$name] = ['description' => $w['description'], 'schema' => $w['schema'], 'module' => $module, 'company_safe' => $safe,
            // The handler itself, NOT warbotRunTool(): that returns an exception's
            // message as the answer ('That lookup failed: SQLSTATE...'), which would
            // hand table and column names to the client. mcpRunTool() catches,
            // logs and answers generically. Capability is checked by mcpToolAllowed().
            'capability' => $w['capability'], 'feature' => $w['feature'] ?? null,   // GH #217: on_call needs the duty rota
            // The reader goes along as a 4th argument: a handler that reads company-scoped data
            // with it (supplier_contact's contracts) narrows to the KEY's companies too, not
            // just its analyst's. Handlers that take three ignore it.
            'handler' => fn($conn, $args, $analystId, $key) => call_user_func($w['handler'], $conn, $args, $analystId,
                ['analyst_id' => $analystId, 'company_scope' => $key['company_scope'] ?? null])];
    }
    $project = ['type' => 'string', 'description' => 'The project: its code (PRJ-0042, or its own number such as ORG-IT-2027-0001), its id, or enough of its name to be unique.'];
    $tools += [
        // Global Search: every module at once. Its module gate is the search's own
        // (searchScopeForApiKey: the analyst's modules, in the key's companies),
        // so 'module' is null and 'available' asks whether it is switched on.
        'global_search' => [
            'description' => 'Full-text search across tickets (subjects, messages, notes, attachments), tasks, changes, problems, contracts, projects, knowledge and documents. '
                           . 'Use it for "where did anyone mention X" when you do not know which module or record. Accepts in:<group>, after:YYYY-MM-DD, before:YYYY-MM-DD and company:<name> in the query.',
            'schema' => ['type' => 'object', 'properties' => [
                'query' => ['type' => 'string', 'description' => 'Words to find; may include in:tasks, after:2026-01-01, company:"Acme Ltd", "exact phrase", -excluded.'],
                'limit' => ['type' => 'integer', 'description' => 'With one in: group, how many records (default 20, max 100).'],
            ], 'required' => ['query']],
            // 'sensitive' (Ed, 7 December 2026): it starts OFF for Talk and Warbot - searching
            // everything is a visual job, done on the results page - until an administrator
            // ticks it on System -> AI tools. MCP keys are unaffected (no key_tick). It answers
            // with references, titles, companies and links (no record text); what it SEARCHES
            // follows the key's ticket text level (mcpTicketTextLevel()), and confidential
            // tickets stay out under the block policy (exclude_confidential_tickets).
            'module' => null, 'company_safe' => true, 'capability' => null, 'sensitive' => true, 'handler' => 'mcpToolGlobalSearch',
            'available' => function (PDO $conn, array $apiKey): bool {
                require_once __DIR__ . '/../search/global.php';
                return globalSearchEnabled($conn) && (bool)searchAllowedGroups(searchScopeForApiKey($conn, $apiKey, false, mcpTicketTextLevel($apiKey)));
            },
        ],
        // Talk (5 Dec 2026): Ed asked how to fix MFA prompts and was told to go and read article
        // 15 - the tools could find an article but not read it. Now the steps can be given.
        'read_article' => [
            'description' => 'Read one Knowledge article in full - its steps as plain text. Use it after search_knowledge when the person wants to know HOW to do something, '
                           . 'so you can walk them through it instead of sending them to read it.',
            'schema' => ['type' => 'object', 'properties' => [
                'article' => ['type' => 'string', 'description' => 'The article number from search_knowledge (15), or words from its title.'],
            ], 'required' => ['article']],
            'module' => 'knowledge', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolReadArticle',
        ],
        'search_knowledge' => [
            'description' => 'Search published Knowledge articles - titles AND text, any word order, the same search as the Knowledge page - with a line from each showing where the words appear. '
                           . 'Use it for "do we have an article about X", "is there a runbook for X", "how do we do Y". Try a second search with other words (VPN for remote access) before saying there is none.',
            'schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'The words to look for, e.g. remote access.']], 'required' => ['query']],
            'module' => 'knowledge', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolSearchKnowledge',
        ],
        // MCP expansion Wave 2 - Knowledge. KnowledgeService::reviewsDueFor(): the Review tab's rule
        // (live articles, company + access lists), the reader's companies narrowed, never widened.
        'reviews_due' => [
            'description' => 'Knowledge articles overdue for review or due in the next N days, soonest first, with their owner - by default the ones the person owns, or every article they can read. '
                           . 'Use it for "which of my articles need reviewing", "what knowledge is out of date".',
            'schema' => ['type' => 'object', 'properties' => [
                'whose' => ['type' => 'string', 'enum' => ['mine', 'all'], 'description' => 'mine (articles the person owns, the default) or all.'],
                'days'  => ['type' => 'integer', 'description' => 'How far ahead for upcoming reviews (default 30, max 365). Overdue ones are always included.'],
            ], 'required' => []],
            'module' => 'knowledge', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolReviewsDue',
        ],
        // Access-Module-Design stage 3: how access reviews are going and what needs acting on.
        // COUNTS ONLY, on purpose (the design's section 6): no tool lists who has which access.
        'access_overview' => [
            'description' => 'Access services at a glance: open access reviews and how far each has got, reviews overdue, removals a review decided that have not happened, '
                           . 'leavers still holding access, services with nobody to own them, and how many people hold privileged access. Counts and review names only - never who has what. '
                           . 'Use it for "how are the access reviews going", "is anything overdue in access", "do leavers still have access".',
            'schema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
            'module' => 'access', 'company_safe' => true, 'capability' => 'access.services', 'sensitive' => false, 'handler' => 'mcpToolAccessOverview',
        ],
        // Purchase orders (7.0.0, discussion #559): read only. Every answer goes through
        // PurchaseOrdersService with the key's own company list, so the AI sees exactly the
        // POs its person would on the Purchase orders screens.
        'search_purchase_orders' => [
            'description' => 'Find purchase orders (received or issued): their number, title, the other party, status, how long they have been waiting and the total. '
                           . 'Use it for "have we got any open purchase orders", "which POs are waiting for approval", "what is overdue", "POs with Dell this year", "the PO for the new starter\'s laptop".',
            'schema' => ['type' => 'object', 'properties' => [
                'q'         => ['type' => 'string', 'description' => 'Words in the number, their number, title, notes, the other party or the lines.'],
                'status'    => ['type' => 'string', 'enum' => ['open', 'waiting', 'overdue', 'new', 'documents', 'approval', 'returned', 'rejected', 'approved', 'ordered', 'part_delivered', 'delivered', 'closed', 'archived', 'all'],
                                'description' => 'open (not archived or rejected - the default), waiting (in a waiting stage), overdue, a stage, or all.'],
                'direction' => ['type' => 'string', 'enum' => ['received', 'issued'], 'description' => 'received (sent to us) or issued (we sent it).'],
                'from'      => ['type' => 'string', 'description' => 'PO date on or after, YYYY-MM-DD.'],
                'to'        => ['type' => 'string', 'description' => 'PO date on or before, YYYY-MM-DD.'],
                'limit'     => ['type' => 'integer', 'description' => 'How many (default 15, max 50).'],
            ], 'required' => []],
            'module' => 'purchase-orders', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolSearchPurchaseOrders',
        ],
        'get_purchase_order' => [
            'description' => 'One purchase order in full: who it is from or to, status and how long it has waited, total (net, tax and gross when taxed), its budget and what is left of it, '
                           . 'what it finally cost and when it arrived, cost centre and contract, its lines (with what arrived and the assets or stock made from them), '
                           . 'the tickets, changes, projects and assets it is linked to, its documents (names only; which one is the original), and its approval - '
                           . 'the chain, each step, who it is waiting on and every sign-off. Use after search_purchase_orders, or when someone names a PO number.',
            'schema' => ['type' => 'object', 'properties' => [
                'po' => ['type' => 'string', 'description' => 'The PO number (e.g. PO-2026-0042), or its id.'],
            ], 'required' => ['po']],
            'module' => 'purchase-orders', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolGetPurchaseOrder',
        ],
        // 7.0.0 PO stage 2: read only - deciding stays on the screens, the portal and REST.
        'purchase_orders_waiting_for_me' => [
            'description' => 'The purchase orders waiting for the person asking to approve them (their step of the approval is waiting on them), oldest first. '
                           . 'Use it for "what do I need to approve", "anything waiting for my sign-off", "my PO approvals". It does not approve anything.',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'module' => 'purchase-orders', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolPurchaseOrdersWaitingForMe',
        ],
        // 7.0.0 stage 3 (#533): read only - budgets are set on the screens.
        'purchase_order_budgets' => [
            'description' => 'Budgets for issued purchase orders: each named pool of money for a budget year (Software licences, Hardware refresh), its approved amount, '
                           . 'what is committed (approved or ordered, not yet delivered), spent (delivered, at the actual cost) and left - which can be below zero. '
                           . 'Use it for "how much is left in the software budget", "which budgets are overspent", "budget position this year".',
            'schema' => ['type' => 'object', 'properties' => [
                'year' => ['type' => 'integer', 'description' => 'A budget year, named by the year it starts in (default: every year).'],
                'q'    => ['type' => 'string', 'description' => 'Words in the budget id or name.'],
            ], 'required' => []],
            'module' => 'purchase-orders', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolPurchaseOrderBudgets',
        ],
        'purchase_order_spend' => [
            'description' => 'What purchase orders add up to, grouped by supplier, cost centre, contract, month or status - one figure per currency, rejected POs left out. '
                           . 'Use it for "what did we spend with Dell this year", "spend by cost centre", "how much is on the Microsoft contract so far".',
            'schema' => ['type' => 'object', 'properties' => [
                'by'        => ['type' => 'string', 'enum' => ['supplier', 'cost_centre', 'contract', 'month', 'status'], 'description' => 'How to group (default supplier).'],
                'q'         => ['type' => 'string', 'description' => 'Only POs with these words (e.g. a supplier name).'],
                'direction' => ['type' => 'string', 'enum' => ['received', 'issued']],
                'from'      => ['type' => 'string', 'description' => 'PO date on or after, YYYY-MM-DD.'],
                'to'        => ['type' => 'string', 'description' => 'PO date on or before, YYYY-MM-DD.'],
            ], 'required' => []],
            'module' => 'purchase-orders', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolPurchaseOrderSpend',
        ],
        'list_projects' => [
            'description' => 'List projects with their health (green / amber / red, worked out from the plan), status, progress, target finish, project manager and any tolerance exceptions. '
                           . 'Use it for "which projects are off track", "what is Sam running", "what finishes this month".',
            'schema' => ['type' => 'object', 'properties' => [
                'status' => ['type' => 'string', 'description' => 'live (proposed + active, the default), all, or one of proposed, active, on_hold, closed, cancelled.'],
                'health' => ['type' => 'string', 'description' => 'green, amber or red - worked out, as the portfolio shows it.'],
                'q'      => ['type' => 'string', 'description' => 'Words in the name, summary or goal.'],
                'limit'  => ['type' => 'integer', 'description' => 'How many (default 25, max 100).'],
            ], 'required' => []],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolListProjects',
        ],
        'project_overview' => [
            'description' => 'One project in full: goal, health and why, progress, dates, its stages with their gates, its milestones (reached, missed or due), open risks and issues, budget against actual, '
                           . 'linked changes not yet approved, and recent history. Use it before writing a status report or answering "how is X going".',
            'schema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolProjectOverview',
        ],
        'project_raid' => [
            'description' => 'A project\'s RAID log - risks (with probability x impact score), assumptions, issues, dependencies, decisions (who decided, when and why) and lessons, with what is escalated.',
            'schema' => ['type' => 'object', 'properties' => [
                'project' => $project,
                'type'    => ['type' => 'string', 'description' => 'risk, assumption, issue, dependency, decision or lesson. Omit for all.'],
                'status'  => ['type' => 'string', 'description' => 'open (default), closed or all.'],
            ], 'required' => ['project']],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolProjectRaid',
        ],
        'project_budget' => [
            'description' => 'A project\'s budget: planned against actual in its own currency, each budget line, and the labour from time logged on its tasks. It does not list hourly rates; with labour costed per analyst and only one person\'s time logged, cost divided by hours is that person\'s rate - as on the Budget tab.',
            'schema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolProjectBudget',
        ],
        'project_tasks' => [
            'description' => 'A project\'s tasks - overdue first, then by due date - with stage, status and who has them.',
            'schema' => ['type' => 'object', 'properties' => [
                'project'   => $project,
                'open_only' => ['type' => 'boolean', 'description' => 'Only tasks not yet done (default true).'],
            ], 'required' => ['project']],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolProjectTasks',
        ],
        // Voice assistant stage 1 (5 Dec 2026): what a manager asks first. One-to-one only -
        // they name requesters and quote tickets - so here, not in Warbot's registry.
        'my_tickets' => [
            'description' => 'The open tickets the person owns, most urgent priority first, with how long each has been open and where it stands against its SLA. '
                           . 'Use it for "what is in my queue", "what am I working on", "do I have any P1s".',
            'schema' => ['type' => 'object', 'properties' => [
                'priority' => ['type' => 'string', 'description' => 'Only this priority, by its name as the service desk uses it (e.g. P1, High).'],
                'limit'    => ['type' => 'integer', 'description' => 'How many to list (default 10, max 30); the count covers them all.'],
            ], 'required' => []],
            'module' => 'tickets', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolMyTickets',
        ],
        'sla_watch' => [
            'description' => 'Open tickets that have breached their SLA target, or will within the next N hours - every ticket the person may see, or only their own. '
                           . 'Use it for "what is about to breach", "are we missing any SLAs", "anything urgent".',
            'schema' => ['type' => 'object', 'properties' => [
                'hours' => ['type' => 'integer', 'description' => 'How far ahead (default 4, max 72).'],
                'mine'  => ['type' => 'boolean', 'description' => 'Only tickets the person owns (default false: all they may see).'],
            ], 'required' => []],
            'module' => 'tickets', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolSlaWatch',
        ],
        'ticket_summary' => [
            'description' => 'One ticket: subject, priority, status, owner, age, SLA, and - where this connection may read ticket text - its requester and what has happened '
                           . '(the latest AI summary from the ticket, or its last few messages and notes). Use it for "tell me about ticket 1234", "where are we with the VPN ticket" (find its number first).',
            'schema' => ['type' => 'object', 'properties' => [
                'ticket' => ['type' => 'string', 'description' => 'The ticket as the person said it - the full number (TICKET-000146) or just its number (146).'],
            ], 'required' => ['ticket']],
            'module' => 'tickets', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolTicketSummary',
        ],
        'my_approvals' => [
            'description' => 'Changes waiting for the person: those where they are the approver, and those where they sit on the CAB and have not voted yet. '
                           . 'Use it for "what is waiting for my approval", "do I have any CAB votes".',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'module' => 'changes', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolMyApprovals',
        ],
        // MCP expansion Wave 2 - Changes. Reads ChangesService::summaryFor() / upcomingFor() with the
        // key's narrowed companies; linked tickets follow the department rule and the AI rule.
        'change_summary' => [
            'description' => 'One change in full: status, type, priority, risk, the work and outage windows, who asked for it, who is doing it, who approves it, the CAB and their votes, '
                           . 'its description, reason and rollback plan, the linked tickets and configuration items. Use it for "tell me about CHG-0042" or "what is the rollback plan for change 42".',
            'schema' => ['type' => 'object', 'properties' => [
                'change' => ['type' => 'string', 'description' => 'The change: CHG-0042, or just 42.'],
            ], 'required' => ['change']],
            'module' => 'changes', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolChangeSummary',
        ],
        'upcoming_changes' => [
            'description' => 'Changes in their work window now, and those starting in the next N days - soonest first, with status, risk, the outage window and who is doing them. '
                           . 'Use it for "what changes are happening this week" or "is anything going on tonight". FreeITSM has no change freezes to report.',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far ahead (default 7, max 90).'],
            ], 'required' => []],
            'module' => 'changes', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolUpcomingChanges',
        ],
        // MCP expansion Wave 2 - Problems. Reads ProblemsService::summaryFor() / findFor() with the
        // key's narrowed companies (unlike Warbot's known_errors, which is not company_safe);
        // linked tickets follow the department rule and the AI rule.
        'problem_summary' => [
            'description' => 'One problem record in full: status, priority, whether it is a known error, who has it, its description, root cause and WORKAROUND, '
                           . 'the linked tickets (open ones first), linked changes and the latest notes. Use it for "tell me about PRB-00012", "is there a workaround for the printer problem".',
            'schema' => ['type' => 'object', 'properties' => [
                'problem' => ['type' => 'string', 'description' => 'The problem: PRB-00012, just 12, or words from its title.'],
            ], 'required' => ['problem']],
            'module' => 'problems', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolProblemSummary',
        ],
        // MCP expansion Wave 2 - Contracts. ContractsService::renewalsFor() with the key's narrowed companies.
        'renewals_due' => [
            'description' => 'Contracts with a notice date or an end date in the next N days - the ones someone must decide about (renew, give notice, re-tender) - soonest first, '
                           . 'with the supplier or customer, owner, value and whether the notice date has already passed. Use it for "what contracts are up for renewal", "anything I need to give notice on this month".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far ahead (default 30, max 365).'],
            ], 'required' => []],
            'module' => 'contracts', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolRenewalsDue',
        ],
        // MCP expansion Wave 2 - Calendar. CalendarService::eventsFor(): install-wide events, minus
        // those linked to a contract the reader may not see.
        'whats_on' => [
            'description' => 'Calendar events today, tomorrow or over the next week - the time (or all day), title, location and category, day by day. '
                           . 'Use it for "what is on today", "anything in the calendar this week". It is the shared team calendar; for who is on call use on_call.',
            'schema' => ['type' => 'object', 'properties' => [
                'when' => ['type' => 'string', 'enum' => ['today', 'tomorrow', 'week'], 'description' => 'today (default), tomorrow, or week (today and the six days after).'],
            ], 'required' => []],
            'module' => 'calendar', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolWhatsOn',
        ],
        // MCP expansion Wave 2 - Assets. AssetsService::findFor() / summaryFor() / warrantyExpiringFor()
        // in the key's narrowed companies (unlike Warbot's asset_lookup, which is not company_safe).
        'asset_summary' => [
            'description' => 'One asset in full, found by hostname, asset tag or service tag: type, status, company, location, make and model, operating system, '
                           . 'who holds it, last seen and last user, purchase, warranty and lease dates, supplier, its configuration item and the software found on it. '
                           . 'Use it for "tell me about LAPTOP-042", "who has asset LT0001", "is that machine still under warranty".',
            'schema' => ['type' => 'object', 'properties' => [
                'asset' => ['type' => 'string', 'description' => 'Hostname, asset tag or service tag - or part of one.'],
            ], 'required' => ['asset']],
            'module' => 'assets', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolAssetSummary',
        ],
        'warranty_expiring' => [
            'description' => 'Assets still in service whose warranty or lease ends in the next N days, soonest first, with who holds each. '
                           . 'Use it for "what warranties run out this quarter", "which leased laptops are due back".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far ahead (default 30, max 365).'],
            ], 'required' => []],
            'module' => 'assets', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolWarrantyExpiring',
        ],
        // MCP expansion Wave 2 - trends, not just today. Install-wide data, like morning_checks and
        // service_status. MorningChecksService::historyFor(), ServiceUptime::historyAll().
        'morning_check_history' => [
            'description' => 'Morning check results over the last N days, per check, worst first: how many days each was not clear, its results by status, and the last time it was not clear with the note. '
                           . 'Use it for "which checks keep failing", "how has the backup check done this month". For one day use morning_checks.',
            'schema' => ['type' => 'object', 'properties' => [
                'days'  => ['type' => 'integer', 'description' => 'How far back (default 7, max 90).'],
                'check' => ['type' => 'string', 'description' => 'Part of a check name, to look at one; leave out for all.'],
            ], 'required' => []],
            'module' => 'morning-checks', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolMorningCheckHistory',
        ],
        'status_history' => [
            'description' => 'Service Status history over the last N days: each service\'s uptime and downtime and the incidents that touched it, worst first - the same figures as the Service Status page. '
                           . 'Use it for "how reliable was email this month", "which services had outages this quarter". For right now use service_status.',
            'schema' => ['type' => 'object', 'properties' => [
                'days'    => ['type' => 'integer', 'description' => 'How far back (default 30, max 365).'],
                'service' => ['type' => 'string', 'description' => 'Part of a service name, to look at one; leave out for all.'],
            ], 'required' => []],
            'module' => 'service-status', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolStatusHistory',
        ],
        // MCP expansion Wave 2 - CMDB. CmdbService::findObjectsFor() / objectSummaryFor(), the reads
        // the CMDB assistant now shares; the key's narrowed companies (unlike Warbot's impact_of,
        // which reads every company and is not company_safe).
        'ci_summary' => [
            'description' => 'One configuration item (CI) from the CMDB by name: its class, company, parent, whether it is in service, planned or retired, '
                           . 'every relationship one hop away in both directions with the verb and which way a failure travels, and the asset linked to it. '
                           . 'Use it for "what is EXCH01 connected to", "what runs on the SAN".',
            'schema' => ['type' => 'object', 'properties' => [
                'ci' => ['type' => 'string', 'description' => 'The CI name, or part of it.'],
            ], 'required' => ['ci']],
            'module' => 'cmdb', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolCiSummary',
        ],
        // MCP expansion Wave 3 - Domains. DomainsService::expiringFor(): the register's company rule
        // for a reader, and the card's "live" rule (alerts on, not Do not renew).
        'expiring_soon' => [
            'description' => 'Domain registrations and certificates (checked by Domains or recorded by hand) that end in the next N days, or ended in the last 30, soonest first - '
                           . 'with the registrar or issuer, whether the domain auto-renews, and its owner. Use it for "which domains expire this month", "are any certificates about to run out".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far ahead (default 30, max 366).'],
            ], 'required' => []],
            'module' => 'domains', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolExpiringSoon',
        ],
        // MCP expansion Wave 3 - Watchtower. wtAlertsNow(): the browser extension's own cards, red and
        // amber lines only. NOT company_safe: Watchtower counts by the analyst's companies.
        'alerts_now' => [
            'description' => 'What is red or amber on Watchtower right now - urgent tickets, unapproved changes, failed morning checks, services down, overdue tasks, expiring contracts, domains, warranties and the like - red first. '
                           . 'Use it for "is anything on fire", "what needs my attention this morning". Optionally only your own work or your team\'s.',
            'schema' => ['type' => 'object', 'properties' => [
                'whose' => ['type' => 'string', 'enum' => ['all', 'mine', 'team'], 'description' => 'all (default), mine, or team - Watchtower\'s own switch.'],
            ], 'required' => []],
            'module' => 'watchtower', 'company_safe' => false, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolAlertsNow',
        ],
        // MCP expansion Wave 3 - Workflow. WorkflowRunsService::failuresFor(): the executions page's
        // company rule for a reader; never the run's payload or step log.
        'workflow_failures' => [
            'description' => 'Workflows whose runs failed or were aborted in the last N days, the one failing most first: how many times, the trigger, when last, and the last error message. '
                           . 'Use it for "did any workflows fail overnight", "why is the new-starter workflow failing".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far back (default 1, max 30).'],
            ], 'required' => []],
            'module' => 'workflow', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolWorkflowFailures',
        ],
        // MCP expansion Wave 3 - Reporting. rpListPacks(): the Report Packs list's own read - the
        // packs this analyst owns or has been shared. Names only, never a pack's figures.
        'report_packs' => [
            'description' => 'The Report Packs the person can open - their own and those shared with them - with the description, owner, whether they may edit it, and when it last changed. '
                           . 'Names only: it does not run a pack or read its figures (open it in Reporting for that). Use it for "what report packs do we have", "is there a pack about SLAs".',
            'schema' => ['type' => 'object', 'properties' => [
                'search' => ['type' => 'string', 'description' => 'Words to look for in the name or description; leave out for all.'],
            ], 'required' => []],
            'module' => 'reporting', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolReportPacks',
        ],
        // MCP expansion Wave 3 - LMS. lmsTrainingDueFor() (My Courses' own list) and, for LMS
        // managers only, lmsTeamTrainingDueFor(). Courses belong to no company.
        'training_due' => [
            'description' => 'Training (LMS courses, and policies to read and accept) due in the next N days or overdue and not yet finished - your own by default; your teams\' only if you manage the LMS. '
                           . 'Use it for "what training do I have to do", "do I have any policies to accept", "is anyone in my team behind on training".',
            'schema' => ['type' => 'object', 'properties' => [
                'whose' => ['type' => 'string', 'enum' => ['mine', 'team'], 'description' => 'mine (default) or team (LMS managers only).'],
                'days'  => ['type' => 'integer', 'description' => 'How far ahead (default 30, max 365). Overdue ones are always included.'],
            ], 'required' => []],
            'module' => 'lms', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolTrainingDue',
        ],
        // MCP expansion Wave 3 - Files. filesFindByName(): the Files search box's own search, the
        // folders the analyst holds View on. NOT company_safe: Files are permissioned by folder,
        // not by company, so a key limited to some companies could still reach any folder.
        'find_file' => [
            'description' => 'Find folders and files in Files by NAME (not their contents) - anywhere the person can see - with the folder path, size and when changed. '
                           . 'Wildcards: * and ? (e.g. *.pdf, invoice-2026-*). Use it for "where is the network diagram PDF", "do we have the firewall config backup".',
            'schema' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'description' => 'Part of the name, or a wildcard pattern like *.vsdx.'],
            ], 'required' => ['name']],
            'module' => 'files', 'company_safe' => false, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolFindFile',
        ],
        // MCP expansion Wave 3 - the Engineering wiki (System -> Engineering wiki: how this install's
        // code and database are built, and the team's handbook). ewSearch(), the page's own search.
        // Administrators only, like the page (admin_api_guard.php) - hence 'available'.
        'search_wiki' => [
            'description' => 'Search the Engineering wiki - how this FreeITSM install is built (its tables, files and functions) and the team\'s engineering handbook - by words, '
                           . 'with the page name and a line showing where they appear. Administrators only. Use it for "which table holds leases", "what does our handbook say about comments".',
            'schema' => ['type' => 'object', 'properties' => [
                'words' => ['type' => 'string', 'description' => 'The words to look for; every word must appear.'],
            ], 'required' => ['words']],
            'module' => null, 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolSearchWiki',
            'available' => fn(PDO $conn, array $key) => analystIsAdmin($conn, (int)$key['analyst_id']),
        ],
        // MCP expansion Wave 3 - Network and Process Mapper. DiagramSearch (includes/services/diagram_search.php).
        // NOT company_safe: diagrams have no company yet, so nothing could narrow them to a key's.
        'find_diagram' => [
            'description' => 'Find which diagrams show something: network diagrams (latest versions) whose title or description has the words or that place a CMDB item with that name, '
                           . 'and process maps whose title, description or a step has them. Use it for "which diagrams show the core switch", "is there a process map for onboarding".',
            'schema' => ['type' => 'object', 'properties' => [
                'words' => ['type' => 'string', 'description' => 'A device or item name, a process step, or words from a diagram title.'],
            ], 'required' => ['words']],
            'module' => null, 'company_safe' => false, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolFindDiagram',
            'covers' => ['network-mapper', 'process-mapper'],   // for the AI tools dictionary only: the modules it answers about
            'available' => fn(PDO $conn, array $key) => analystCanAccessModule($conn, (int)$key['analyst_id'], 'network-mapper') || analystCanAccessModule($conn, (int)$key['analyst_id'], 'process-mapper'),
        ],
        'project_dates' => [
            'description' => 'Project dates coming up across every project - stage ends, milestones and target finishes in the next N days - and milestones already missed. Use it for "is any project doing something big this week".',
            'schema' => ['type' => 'object', 'properties' => ['days' => ['type' => 'integer', 'description' => 'How far ahead (default 14, max 90).']], 'required' => []],
            'module' => 'projects', 'company_safe' => true, 'capability' => null, 'handler' => 'mcpToolProjectDates',
        ],
        // MCP expansion Wave 1 - Tasks (wiki MCP-Expansion-Design). Each handler asks
        // TasksService, the same reads the Tasks screens use; this file only shapes words.
        'my_tasks' => [
            'description' => 'The open tasks the person is working on - assigned to them or where they are a collaborator - soonest due first, with status, priority and due date. '
                           . 'Use it for "what tasks have I got", "what am I working on", "what is on my plate".',
            'schema' => ['type' => 'object', 'properties' => [
                'include_team' => ['type' => 'boolean', 'description' => 'Also tasks assigned to the person\'s teams (default false).'],
                'limit'        => ['type' => 'integer', 'description' => 'How many to list (default 10, max 30); the count covers them all.'],
            ], 'required' => []],
            'module' => 'tasks', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolMyTasks',
        ],
        'tasks_due' => [
            'description' => 'Open tasks that are overdue or due soon - the person\'s own, their teams\', or every task they may see. '
                           . 'Use it for "what tasks are overdue", "what is due this week", "is my team behind".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'Due within this many days from today, overdue included (default 7, max 90). 0 = overdue and due today only.'],
                'who'  => ['type' => 'string', 'enum' => ['mine', 'team', 'any'], 'description' => 'Whose tasks: mine (default), team, or any task the person may see.'],
            ], 'required' => []],
            'module' => 'tasks', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolTasksDue',
        ],
        'task_summary' => [
            'description' => 'One task in full: status, priority, dates, who it is assigned to, its description, subtasks done and outstanding, collaborators, project and stage, and its latest history. '
                           . 'Use it for "tell me about task 512" (find its number with my_tasks or tasks_due first if the person names it by title).',
            'schema' => ['type' => 'object', 'properties' => [
                'task' => ['type' => 'integer', 'description' => 'The task number.'],
            ], 'required' => ['task']],
            'module' => 'tasks', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolTaskSummary',
        ],
        // MCP expansion Wave 2 - Checklists. ChecklistsService::progressFor(): the panel's own read,
        // after the ticket rule (live, companies, departments) or TasksService::canRead().
        'checklist_progress' => [
            'description' => 'The checklists on one ticket or one task: each checklist with its steps done and outstanding, which are mandatory, who did each and any results recorded. '
                           . 'Use it for "how far through the new starter checklist is ticket 1234", "what steps are left on task 88". Give either ticket or task.',
            'schema' => ['type' => 'object', 'properties' => [
                'ticket' => ['type' => 'string', 'description' => 'The ticket reference, e.g. 1234 or its full number.'],
                'task'   => ['type' => 'integer', 'description' => 'The task number.'],
            ], 'required' => []],
            'module' => null, 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolChecklistProgress',
            'covers' => ['checklists', 'tickets', 'tasks'],   // for the AI tools dictionary only: the modules it answers about
            // Tickets or Tasks: whichever the record is - the handler checks the module of the one asked for.
            'available' => fn(PDO $conn, array $key) => analystCanAccessModule($conn, (int)$key['analyst_id'], 'tickets') || analystCanAccessModule($conn, (int)$key['analyst_id'], 'tasks'),
        ],
        // MCP expansion Wave 1 - People. SENSITIVE: personal data. An MCP key needs its own
        // tick (key_tick, mcp.people_details - decided with Ed 2026-12-06); Talk starts without
        // it (includes/ai_tool_doors.php). Reads personDetail() - the People page's own read.
        'person_summary' => [
            'description' => 'One person: job title, department, company, manager, email and phone, and what they have - open tickets, assets, licences, courses, access and projects. '
                           . 'Use it for "who is Jane Smith", "what does Sam have", "who is her manager". Give a name, email address, username or employee ID.',
            'schema' => ['type' => 'object', 'properties' => [
                'person' => ['type' => 'string', 'description' => 'The person as it was said - a name, an email address, a username or an employee ID.'],
            ], 'required' => ['person']],
            'module' => 'people', 'company_safe' => false, 'analyst_scoped' => true, 'capability' => null,
            'sensitive' => true, 'key_tick' => 'people_details', 'handler' => 'mcpToolPersonSummary',
        ],
        // MCP expansion Wave 1 - Software. Licences are install-wide (names nobody), so
        // licence_status suits any key; who_uses names people and machines as the analyst
        // sees them, so it is analyst_scoped like person_summary.
        'licence_status' => [
            'description' => 'Software licences: seats used and free, any over their quantity, and renewal dates - optionally for one application or publisher, or only those renewing soon. '
                           . 'Use it for "how many Visio licences are left", "which licences renew this quarter", "are we over on anything".',
            'schema' => ['type' => 'object', 'properties' => [
                'app'             => ['type' => 'string', 'description' => 'Only licences for this application or publisher (words from its name).'],
                'renewing_within' => ['type' => 'integer', 'description' => 'Only licences renewing within this many days (max 730).'],
                'over_only'       => ['type' => 'boolean', 'description' => 'Only licences with more seats given out than bought.'],
            ], 'required' => []],
            'module' => 'software', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolLicenceStatus',
        ],
        'who_uses' => [
            'description' => 'Who uses an application: the people and devices holding its licence seats, and the machines it is installed on (as the inventory reports them). '
                           . 'Use it for "who has Visio", "which machines have Chrome 119", "who is using our Adobe seats".',
            'schema' => ['type' => 'object', 'properties' => [
                'app'     => ['type' => 'string', 'description' => 'The application, as the person said it (words from its name).'],
                'version' => ['type' => 'string', 'description' => 'Only machines with this version.'],
            ], 'required' => ['app']],
            'module' => 'software', 'company_safe' => false, 'analyst_scoped' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolWhoUses',
        ],
        // MCP expansion Wave 1 - Starters & leavers. Joining, moving and LEAVING are HR facts
        // about named people, so both tools are sensitive and need the people_details tick,
        // like person_summary. They read StartersService::listCasesFor() / getCase().
        'starters_upcoming' => [
            'description' => 'Open starter, mover and leaver cases due within the next N days (overdue ones included): who, which company, the date, how many steps are done, and who owns the case. '
                           . 'Use it for "who starts on Monday", "who is leaving this month", "are we ready for the new starters".',
            'schema' => ['type' => 'object', 'properties' => [
                'days' => ['type' => 'integer', 'description' => 'How far ahead (default 14, max 90).'],
                'kind' => ['type' => 'string', 'enum' => ['starter', 'mover', 'leaver', 'any'], 'description' => 'Only starters, movers or leavers (default any).'],
            ], 'required' => []],
            'module' => 'starters', 'company_safe' => true, 'capability' => null, 'sensitive' => true, 'key_tick' => 'people_details', 'handler' => 'mcpToolStartersUpcoming',
        ],
        'case_status' => [
            'description' => 'One starter, mover or leaver case: the person, date, status, its steps done and outstanding (with who has each), and its tickets. '
                           . 'Use it for "is Sam\'s starter case ready", "what is left for the leaver on Friday". Give the case number or the person\'s name.',
            'schema' => ['type' => 'object', 'properties' => [
                'case' => ['type' => 'string', 'description' => 'The case number, or the person\'s name or email as it was said.'],
            ], 'required' => ['case']],
            'module' => 'starters', 'company_safe' => true, 'capability' => null, 'sensitive' => true, 'key_tick' => 'people_details', 'handler' => 'mcpToolCaseStatus',
        ],
        // MCP expansion Wave 1 - Forms (requests). The approvals inbox's own read,
        // catalogueApprovalsList(); requests have no company, so these read as the analyst
        // (analyst_scoped). A request's ANSWERS are never sent - only where it has got to.
        'requests_waiting' => [
            'description' => 'Requests (form submissions) waiting for the person\'s approval - as their approver, a member of the approving team who has not voted, or the current step of a multi-step approval: the form, who asked, when, and which step. '
                           . 'Use it for "what requests need my approval", "is anything waiting for me in Forms". Changes waiting for approval are my_approvals.',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'module' => 'forms', 'company_safe' => false, 'analyst_scoped' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolRequestsWaiting',
        ],
        'request_status' => [
            'description' => 'Where one request (form submission) has got to: approved, rejected or waiting - and if waiting, on whom and at which step - plus the ticket it raised. '
                           . 'Use it for "where has request 812 got to", "has the laptop request been approved". Give the request number.',
            'schema' => ['type' => 'object', 'properties' => [
                'request' => ['type' => 'integer', 'description' => 'The request (submission) number.'],
            ], 'required' => ['request']],
            'module' => 'forms', 'company_safe' => false, 'analyst_scoped' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolRequestStatus',
        ],
        // Job logs, point 4 (Job-Logs-Design, 9 Dec 2026): one background job run, digested in
        // code (includes/job_run_digest.php) - exact counts, errors grouped, the last lines -
        // for the AI to explain. The same digest Ask AI on the log viewer starts from.
        // 'sensitive': logs name servers, directories, accounts and devices, so it starts OFF
        // for Talk and Warbot until an administrator ticks it on System -> AI tools.
        // company_safe false: a run spans every company (who may see job health must reach them all).
        'job_run' => [
            'description' => 'One background job run (a directory sync, a mailbox check, an asset collector...), worked out from its log: the outcome, which sources failed and why, '
                           . 'the failed items, exact counts of log lines per level, every distinct error and warning with how often and when, the last lines, and the job\'s recent runs. '
                           . 'Use it for "why did the directory sync fail", "what went wrong in run 812", "did the run before this one fail the same way". The counts are exact - quote them, never estimate.',
            'schema' => ['type' => 'object', 'properties' => [
                'run'    => ['type' => 'integer', 'description' => 'The run number (#812).'],
                'job'    => ['type' => 'string', 'description' => 'Instead of a run: the job, by its key (directory_sync) or words from its name - gives its latest run.'],
                'before' => ['type' => 'integer', 'description' => 'Give the run of the same job that came before this run number.'],
            ], 'required' => []],
            'module' => 'reporting', 'company_safe' => false, 'capability' => 'reporting.job_health', 'sensitive' => true, 'handler' => 'mcpToolJobRun',
        ],

        // Logistics (#554, 22 Dec 2026). Read only, through LogisticsService with a non-ui
        // ActorContext - so every company the reader may see, narrowed by the key's companies
        // (LogisticsService::companyWhere), never the analyst's last-switched company.
        'search_shipments' => [
            'description' => 'Find Logistics shipments (assets being sent, collected or moved between offices): reference, direction, from and to, courier, tracking reference, state, how many assets, dates. '
                           . 'Use it for "any shipments in transit", "what is overdue in Logistics", "shipments to Jo Bloggs", "the laptop going to the Leeds office", "delivery exceptions".',
            'schema' => ['type' => 'object', 'properties' => [
                'q'         => ['type' => 'string', 'description' => 'Words in the reference (SHP-00012), tracking reference, what is in it, a person at either end, or an asset\'s hostname, tag or serial.'],
                'filter'    => ['type' => 'string', 'enum' => ['open', 'preparing', 'in_transit', 'arrived', 'exception', 'awaiting_ack', 'overdue', 'closed_30', 'all'],
                                'description' => 'open (not closed or cancelled - the default), preparing (draft or ready), in_transit, arrived (the courier delivered it, nobody has confirmed receipt), exception, awaiting_ack (waiting for the person to acknowledge receipt), overdue (past the expected date, not delivered), closed_30 (closed in the last 30 days), or all.'],
                'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'transfer'], 'description' => 'in (coming into the organisation), out (leaving it) or transfer (between two of its Locations).'],
                'limit'     => ['type' => 'integer', 'description' => 'How many (default 15, max 50).'],
            ], 'required' => []],
            'module' => 'logistics', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolSearchShipments',
        ],
        'get_shipment' => [
            'description' => 'One Logistics shipment in full: where it goes, how, the courier and its tracking link, its state, dates, the assets in it and its history. '
                           . 'Use it for "what is in SHP-00012", "where is the parcel with tracking number 1Z999", "has the new starter\'s laptop arrived".',
            'schema' => ['type' => 'object', 'properties' => [
                'shipment' => ['type' => 'string', 'description' => 'Its reference (SHP-00012), its number, or its courier tracking reference.'],
            ], 'required' => ['shipment']],
            'module' => 'logistics', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolGetShipment',
        ],
        'logistics_attention' => [
            'description' => 'What needs chasing in Logistics: the Dashboard counts, and the shipments delivered but not confirmed received, in delivery exception, past their expected date, or waiting for the person to acknowledge receipt. '
                           . 'Use it for "anything I need to chase in Logistics", "what is stuck with the courier".',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'module' => 'logistics', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolLogisticsAttention',
        ],

        // News (wiki News-Design). Read only, through NewsService with a non-ui ActorContext - so
        // the key's companies narrow what the reader sees (NewsService::aimScope), exactly as the
        // REST API. Story text is written by analysts, not outsiders, so it is not fenced.
        'search_news' => [
            'description' => 'Find News stories (the announcements published to the self-service portal): title, summary, state (draft, scheduled, live, expired, withdrawn), topic, who it is for, when it went live, how many have read it and confirmed. '
                           . 'Use it for "what news is live on the portal", "did we announce the office move", "any drafts waiting", "stories about the VPN".',
            'schema' => ['type' => 'object', 'properties' => [
                'q'     => ['type' => 'string', 'description' => 'Words in the title or summary.'],
                'state' => ['type' => 'string', 'enum' => ['live', 'scheduled', 'draft', 'expired', 'withdrawn', 'all'], 'description' => 'live (on the portal now - the default), scheduled, draft, expired, withdrawn, or all.'],
                'limit' => ['type' => 'integer', 'description' => 'How many (default 15, max 50).'],
            ], 'required' => []],
            'module' => 'news', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolSearchNews',
        ],
        'get_news_story' => [
            'description' => 'One News story in full: its text block by block, who it is for, when it goes up and comes down, and how many people have read and confirmed it (and how many still have to). '
                           . 'Use it for "what does the security alert say", "how many have confirmed the new policy".',
            'schema' => ['type' => 'object', 'properties' => [
                'story' => ['type' => 'string', 'description' => 'Its number, or words from its title.'],
            ], 'required' => ['story']],
            'module' => 'news', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolGetNewsStory',
        ],
        'news_attention' => [
            'description' => 'What needs attention in News: the Dashboard counts, the live stories still waiting for people to confirm (overdue first), and what is scheduled to go live. '
                           . 'Use it for "who still has to confirm the policy", "what news goes out this week".',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'module' => 'news', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolNewsAttention',
        ],

        // Major incidents. Read only, straight from the tables through mcpTicketScopeSql() - a major
        // incident is exactly as visible as its ticket (the key's companies, the analyst's departments) -
        // and the ticket AI rules: on a confidential ticket (block policy) the subject, summary and
        // timeline stay home. Hence company_safe = true.
        'search_major_incidents' => [
            'description' => 'Find major incidents - the incidents big enough to need a manager, roles and a timeline: reference (MI-0007), status, '
                           . 'summary, its ticket, the manager and when it was declared or ended. Use it for "is there a major incident on", '
                           . '"any major incidents right now", "major incidents this month", "the email outage last week".',
            'schema' => ['type' => 'object', 'properties' => [
                'q'      => ['type' => 'string', 'description' => 'Words in the summary or the ticket subject, the ticket number, or the reference (MI-0007).'],
                'status' => ['type' => 'string', 'enum' => ['active', 'ended', 'all'], 'description' => 'active (live now - the default), ended (resolved or stood down) or all.'],
                'limit'  => ['type' => 'integer', 'description' => 'How many (default 10, max 30).'],
            ], 'required' => []],
            'module' => 'major-incidents', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolSearchMajorIncidents',
        ],
        'get_major_incident' => [
            'description' => 'One major incident in full: status, summary, its ticket, who holds each role, the criteria it met, the meeting link '
                           . 'and the latest of its timeline. Use it for "what is happening with MI-0007", "who is running the outage", "latest update on the major incident".',
            'schema' => ['type' => 'object', 'properties' => [
                'major_incident' => ['type' => 'string', 'description' => 'Its reference (MI-0007) or number, or its ticket number.'],
            ], 'required' => ['major_incident']],
            'module' => 'major-incidents', 'company_safe' => true, 'capability' => null, 'sensitive' => false, 'handler' => 'mcpToolGetMajorIncident',
        ],
    ];
    // Every tool knows its own name and says whether it is sensitive (System -> AI -> Tools).
    foreach ($tools as $n => &$def) { $def['name'] = $n; $def['sensitive'] = $def['sensitive'] ?? false; }
    unset($def);
    return $tools;
}

/**
 * 🔴 THE KEY'S EFFECTIVE COMPANIES (security review, 2026-10-09). A key's own
 * company_scope is null when an administrator left it on "all companies" - and
 * the REST API reads null as EVERY company, even when the analyst the key acts
 * as is limited to one. The MCP server promises "you see what that analyst may
 * see", so it intersects: the key's companies AND the analyst's.
 *
 *   single-company install                     -> null (nothing to narrow)
 *   analyst who may see every company          -> the key's own scope (null = all)
 *   analyst limited to some companies          -> key scope ∩ theirs (null key = theirs)
 *
 * The endpoint stores the result back in $apiKey['company_scope'] straight after
 * authenticating, so every tool and helper below reads the narrowed value.
 *
 * @param array $apiKey  the authenticated api_keys row (analyst_id, company_scope)
 */
function mcpEffectiveScope(PDO $conn, array $apiKey): ?array
{
    // apiAuthenticate() now narrows every key this way (api/v1/lib/auth.php), so
    // this is the same rule applied again - harmless, and it keeps the MCP server
    // safe if it is ever authenticated by another route.
    return apiEffectiveCompanyScope($conn, (int)$apiKey['analyst_id'], $apiKey['company_scope'] ?? null);
}

/**
 * May this key run this tool? (permission is checked once, by the endpoint)
 *
 * @param array $apiKey  the authenticated api_keys row, company_scope already narrowed by mcpEffectiveScope()
 * @param array $t  the tool's entry from mcpTools() (module, capability, company_safe)
 */
function mcpToolAllowed(PDO $conn, array $apiKey, array $t): bool
{
    $analystId = (int)$apiKey['analyst_id'];
    if ($t['module'] !== null && !analystCanAccessModule($conn, $analystId, $t['module'])) return false;
    // A tool that spans modules gates itself (global_search: switched on, and at least one module to search).
    if (isset($t['available']) && !($t['available'])($conn, $apiKey)) return false;
    if (!empty($t['feature']) && !moduleIsEnabled($conn, $t['feature'])) return false;   // GH #217: a switched-off Tickets feature
    if ($t['capability'] !== null && !analystHasCapability($conn, $analystId, Cap::from($t['capability']))) return false;
    if (!$t['company_safe'] && isMultiTenant($conn) && $apiKey['company_scope'] !== null) {
        // An 'analyst_scoped' tool reads as the analyst (every company they may open), so it
        // may answer a key whose companies are exactly the analyst's own - never one that
        // narrows below them, which it could not honour. Other tools: no company-limited key.
        if (empty($t['analyst_scoped'])) return false;
        $own = readerCompanyScope($conn, $analystId, null);
        $key = array_map('intval', $apiKey['company_scope']);
        if ($own === null) return false;
        sort($own); sort($key);
        if ($own !== $key) return false;
    }
    // TRAP: the per-tool rules (MCP expansion design). FreeITSM's own doors (Talk, Warbot)
    // carry 'door' and follow System -> AI -> Tools - sensitive tools start off there. An MCP
    // key follows its own ticks: a tool with a key_tick needs that tick under mcp.
    $door = $apiKey['door'] ?? 'mcp';
    // Ask AI on a job run (includes/job_ask.php) is a FIXED door: it offers exactly the tools
    // it names (job_run, search_knowledge, read_article), the person pressed Ask on that one
    // run, and its AI is Reporting AI, set up by an administrator for this. Everything above
    // (module, capability, companies) still applies; the Talk/Warbot ticks do not.
    // TRAP: the three names below ARE the door - adding a tool here hands it to Ask AI without
    // the System -> AI tools tick, so only ever add a read tool about job runs or Knowledge.
    if ($door === 'job_ask') return in_array((string)($t['name'] ?? ''), ['job_run', 'search_knowledge', 'read_article'], true);
    if ($door === 'mcp') {
        if (!empty($t['key_tick']) && !in_array($t['key_tick'], (array)($apiKey['permissions']['mcp'] ?? []), true)) return false;
    } else {
        require_once __DIR__ . '/../ai_tool_doors.php';
        if (!aiDoorToolAllowed($conn, $door, (string)($t['name'] ?? ''), $t)) return false;
    }
    return true;
}

/**
 * tools/list: what this key may use, in MCP's shape.
 *
 * @param array $apiKey  the authenticated api_keys row, company_scope already narrowed
 */
function mcpToolsFor(PDO $conn, array $apiKey): array
{
    $out = [];
    foreach (mcpTools() as $name => $t) {
        if (!mcpToolAllowed($conn, $apiKey, $t)) continue;
        $schema = $t['schema'];
        if (isset($schema['properties']) && is_array($schema['properties']) && !$schema['properties']) $schema['properties'] = new stdClass();
        $out[] = [
            'name'        => $name,
            'description' => $t['description'],
            'inputSchema' => $schema,
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }
    return $out;
}

/**
 * tools/call. Returns [text, isError]. An unknown or forbidden tool is null -
 * the endpoint answers that as a protocol error, not as tool output.
 *
 * @param array $apiKey  the authenticated api_keys row, company_scope already narrowed
 * @param string $name  the tool name the client asked for
 * @param array $args  the tool arguments from the client - untrusted
 */
function mcpRunTool(PDO $conn, array $apiKey, string $name, array $args): ?array
{
    $t = mcpTools()[$name] ?? null;
    if (!$t || !mcpToolAllowed($conn, $apiKey, $t)) return null;
    try {
        return [(string)call_user_func($t['handler'], $conn, $args, (int)$apiKey['analyst_id'], $apiKey), false];
    } catch (ServiceError $e) {
        return [$e->getMessage(), true];
    } catch (Throwable $e) {
        error_log('MCP tool ' . $name . ': ' . $e->getMessage());
        return ['That lookup failed.', true];
    }
}

/* ══════════════════════════════════════════════════════════════════════════
   PROJECTS - company-scoped by the key. The answers themselves live in
   includes/projects/assistant.php, shared with Warbot (3.3.0); only the
   scope (the key's effective companies) and the budget are the MCP server's.
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * " AND p.tenant_id ..." for the key's companies (NULL company = the Default one).
 *
 * @param array $apiKey  the authenticated api_keys row (analyst_id, narrowed company_scope)
 */
function mcpProjectScopeSql(PDO $conn, array $apiKey): array
{
    // Members-only projects (3.3.0): as the key's analyst.
    require_once __DIR__ . '/../projects/visibility.php';
    [$vSql, $vArgs] = projectVisibleSql($conn, (int)($apiKey['analyst_id'] ?? 0), 'p');
    [$sql, $args] = mcpProjectCompanySql($conn, $apiKey);
    return [$sql . $vSql, array_merge($args, $vArgs)];
}

/**
 * The company part of the MCP project filter - limits projects to the API key's companies.
 *
 * Returns ['', []] when multi-tenancy is off or the key covers every company; a key with no
 * companies sees nothing. Projects with no company count as the Default company's.
 *
 * @param array $apiKey  the authenticated api_keys row; a null company_scope means every company
 */
function mcpProjectCompanySql(PDO $conn, array $apiKey): array
{
    return mcpCompanySql($conn, $apiKey, 'p.tenant_id');
}

/**
 * MCP tool: lists the projects the API key may see.
 *
 * @param array $args  the tool arguments from the client - status, health, q, limit; see projectAssistList()
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolListProjects(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    return projectAssistList($conn, mcpProjectScopeSql($conn, $apiKey), $args);
}

/**
 * MCP tool: one project's overview.
 *
 * @param array $args  the tool arguments from the client - 'project' names the project
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolProjectOverview(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    return projectAssistOverview($conn, mcpProjectScopeSql($conn, $apiKey), $analystId, $args, true);
}

/**
 * MCP tool: a project's RAID log - risks, assumptions, issues and dependencies.
 *
 * @param array $args  the tool arguments from the client - 'project' names the project
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolProjectRaid(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    return projectAssistRaid($conn, mcpProjectScopeSql($conn, $apiKey), $args);
}

/**
 * MCP tool: a project's tasks.
 *
 * @param array $args  the tool arguments from the client - 'project' names the project
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolProjectTasks(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    return projectAssistTasks($conn, mcpProjectScopeSql($conn, $apiKey), $args);
}

/**
 * MCP tool: a project's key dates.
 *
 * @param array $args  the tool arguments from the client - days ahead (1-90, default 14); covers every project in scope
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolProjectDates(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    return projectAssistDates($conn, mcpProjectScopeSql($conn, $apiKey), $args);
}

/**
 * The budget stays MCP-only: Warbot answers in a channel everyone in it can read.
 *
 * @param array $args  the tool arguments from the client - 'project' names the project
 * @param array $apiKey  the authenticated api_keys row, used for the project scope
 */
function mcpToolProjectBudget(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../projects/assistant.php';
    require_once __DIR__ . '/../projects/budget.php';
    $p = projectAssistFind($conn, mcpProjectScopeSql($conn, $apiKey), $args['project'] ?? '');
    if (!projectBudgetReady($conn)) return 'Budgets are not switched on yet (Database Verification).';
    $d = projectBudgetDetail($conn, $p, $analystId);
    $cur = $d['currency'];
    $lines = [sprintf('%s %s budget (%s): %s planned, %s spent, %s remaining.', $p['code'], $p['name'], $cur,
        projectAssistMoney($d['planned'], $cur), projectAssistMoney($d['actual'], $cur), projectAssistMoney($d['remaining'], $cur))];
    $lab = $d['labour'];
    $lines[] = 'Labour: ' . round($lab['minutes'] / 60, 1) . ' hours logged'
        . ($lab['cost'] !== null ? ', costed at ' . projectAssistMoney($lab['cost'], $cur) : ' (shown in hours, not priced)')
        . ($lab['unpriced_minutes'] > 0 ? '; ' . round($lab['unpriced_minutes'] / 60, 1) . ' hours have no rate in ' . $cur : '') . '.';
    foreach ($d['lines'] as $l) {
        $lines[] = sprintf('- %s (%s): planned %s, actual %s%s%s', $l['title'], $l['category'], projectAssistMoney($l['planned'], $cur),
            $l['currency_mismatch'] ? 'not counted - its contract is in ' . $l['contract']['currency'] : projectAssistMoney($l['actual'], $cur),
            $l['actual_source'] === 'contract' ? ' (the contract\'s value)' : '',
            !empty($l['task']) ? ' - a cost of the task "' . $l['task']['title'] . '"' : '');
    }
    return implode("\n", $lines);
}

/* ══════════════════════════════════════════════════════════════════════════
   GLOBAL SEARCH - GlobalSearchService with the analyst's modules in the KEY's
   companies (searchScopeForApiKey(..., false)). One line per record.
   ══════════════════════════════════════════════════════════════════════════ */
/**
 * @param array $args  query (required), limit - untrusted
 * @param int $analystId  the analyst the key acts as
 * @param array $apiKey  the authenticated api_keys row, company_scope already narrowed
 */
function mcpToolGlobalSearch(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/search.php';
    $q = trim((string)($args['query'] ?? ''));
    if ($q === '') throw new ServiceError('validation', 'missing_field', 'Give some words to search for.');
    $res = GlobalSearchService::search($conn, searchScopeForApiKey($conn, $apiKey, false, mcpTicketTextLevel($apiKey)), $q,
                                       ['limit' => (int)($args['limit'] ?? 20), 'tz' => 'UTC']);
    if (!$res['ok']) {
        if ($res['reason'] !== 'no_usable_terms') return 'The search index is not available.';
        return $res['dropped']
            ? 'Nothing searchable in that query - words shorter than ' . $res['min_length'] . ' letters are ignored (' . implode(', ', $res['dropped']) . ').'
            : 'Add at least one word to search for: in:, after:, before: and company: only narrow a search.';
    }
    $line = function (string $group, array $r): string {
        return sprintf('- [%s] %s%s%s%s', $group, $r['reference'] ? $r['reference'] . ' ' : '', $r['title'],
            $r['company_name'] ? ' - ' . $r['company_name'] : '', $r['link'] ? ' - ' . $r['link'] : '');
    };
    $out = [];
    if (isset($res['group'])) {
        $out[] = sprintf('%d %s found.', $res['total'], $res['group']);
        foreach ($res['results'] as $r) $out[] = $line($res['group'], $r);
    } else {
        foreach ($res['groups'] as $g) {
            $out[] = sprintf('%s: %d found%s', $g['group'], $g['total'], $g['total'] > count($g['results']) ? ' (best ' . count($g['results']) . ' shown; add in:' . $g['group'] . ' for all)' : '');
            foreach ($g['results'] as $r) $out[] = $line($g['group'], $r);
        }
    }
    if (in_array('company_not_found', $res['notices'], true)) $out[] = 'No company by that name that this key can see.';
    return $out ? implode("\n", $out) : 'Nothing found.';
}

/* ══════════════════════════════════════════════════════════════════════════
   KNOWLEDGE - by the KEY's companies (KnowledgeViewer::forApiKey), not the
   analyst's active company, which an API call does not have.
   @param array $args  the tool arguments from the client - query is matched against article titles
   @param array $apiKey  the authenticated api_keys row; its companies decide which articles are searched
   ══════════════════════════════════════════════════════════════════════════ */
function mcpToolSearchKnowledge(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../knowledge/visibility.php';
    $q = trim((string)($args['query'] ?? ''));
    if ($q === '') return 'Give me something to search for.';
    [$visSql, $visParams] = knowledgeVisibilitySql($conn, KnowledgeViewer::forApiKey($conn, $apiKey), 'a', ['lifecycle' => 'live']);

    // The Knowledge page's own search (GH #477, includes/search/search.php): the full-text
    // corpus, titles and text, any word order, title hits first. It used to match TITLES only,
    // as one exact phrase - Ed asked Talk for articles about "remote access" and was told there
    // were none, with three published articles saying it in their text (5 Dec 2026).
    require_once __DIR__ . '/../search/search.php';
    $rank = searchKnowledgeRankJoin($conn, $q, 'a');
    if ($rank) {
        $st = $conn->prepare("SELECT a.id, a.title, f.name AS folder, kr.kb_text FROM knowledge_articles a" . $rank[0] . "
                         LEFT JOIN knowledge_folders f ON f.id = a.folder_id
                             WHERE 1 = 1" . $visSql . " ORDER BY kr.title_score DESC, kr.score DESC, a.view_count DESC LIMIT 8");
        $st->execute(array_merge($rank[1], $visParams));
    } else {
        // No corpus yet (or nothing indexable in the words): every word, in the title or the text.
        $words = array_slice(array_values(array_filter(preg_split('/\s+/u', $q), fn($w) => mb_strlen($w) > 1)), 0, 6) ?: [$q];
        $where = ''; $wArgs = [];
        foreach ($words as $w) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
            $where .= " AND (a.title LIKE ? OR a.body LIKE ?)"; $wArgs[] = $like; $wArgs[] = $like;
        }
        $st = $conn->prepare("SELECT a.id, a.title, f.name AS folder, a.body AS kb_text FROM knowledge_articles a
                         LEFT JOIN knowledge_folders f ON f.id = a.folder_id
                             WHERE 1 = 1" . $where . $visSql . " ORDER BY a.view_count DESC, a.title LIMIT 8");
        $st->execute(array_merge($wArgs, $visParams));
    }
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return "No published article mentions \"$q\" - in its title or its text. Try other words for the same thing.";
    $lines = [count($rows) . " article(s) about \"$q\":"];
    foreach ($rows as $r) {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$r['kb_text']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $snip = $rank ? searchSnippet($text, $rank[2], 160) : mb_substr($text, 0, 160);
        $lines[] = sprintf('- #%d %s%s%s', $r['id'], $r['title'], $r['folder'] ? ' (folder ' . $r['folder'] . ')' : '', $snip !== '' ? ' - "' . $snip . '"' : '');
    }
    $lines[] = 'Open an article in Knowledge to read it in full.';
    return implode("\n", $lines);
}

/* ══════════════════════════════════════════════════════════════════════════
   ONE-TO-ONE TICKET AND APPROVAL TOOLS (voice assistant stage 1, 5 Dec 2026;
   wiki Voice-Assistant-Design, How-AI-Fits-Together). The questions a manager
   asks first - my queue, what is about to breach, tell me about ticket N, what
   is waiting for me - for every door onto this set: the MCP server now, the
   Talk page next. Not Warbot's: they name requesters and quote tickets, which
   is for one person, never a channel.

   Scoped HERE, like the project tools: the key's (or person's) companies via
   mcpCompanySql(), and the analyst's departments via ticketDepartmentScopeSql()
   - the same department rule the ticket list uses. Hence company_safe = true.
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * " AND <col> IN (...)" for the key's companies - a NULL company counts as the Default one.
 * ['', []] when multi-tenancy is off or the key covers every company; no companies = nothing.
 *
 * @param array  $apiKey  analyst_id + company_scope (narrowed by mcpEffectiveScope(), or mcpPersonContext())
 * @param string $col     the qualified tenant column, e.g. 't.tenant_id' - a developer literal
 */
function mcpCompanySql(PDO $conn, array $apiKey, string $col): array
{
    if (!isMultiTenant($conn) || $apiKey['company_scope'] === null) return ['', []];
    $ids = array_map('intval', $apiKey['company_scope']);
    if (!$ids) return [' AND 1 = 0', []];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    return in_array((int)getDefaultTenantId($conn), $ids, true)
        ? [" AND ($col IN ($ph) OR $col IS NULL)", $ids]
        : [" AND $col IN ($ph)", $ids];
}

/** The tickets this key's analyst may see: live (not deleted, not merged away), their companies, their departments. */
function mcpTicketScopeSql(PDO $conn, array $apiKey, string $alias = 't'): array
{
    require_once __DIR__ . '/../ticket_department_scope.php';
    [$cSql, $cArgs] = mcpCompanySql($conn, $apiKey, "$alias.tenant_id");
    [$dSql, $dArgs] = ticketDepartmentScopeSql($conn, (int)$apiKey['analyst_id'], $alias);
    return [" AND $alias.deleted_datetime IS NULL AND $alias.merged_into_id IS NULL" . $cSql . $dSql, array_merge($cArgs, $dArgs)];
}

/**
 * The context a signed-in person's door (the Talk page) passes to these tools in place of an
 * API key: their analyst id, and every company they may see - the same narrowing an API key
 * acting as them would get. Not their header's active company: a question asked out loud is
 * about everything they look after.
 */
function mcpPersonContext(PDO $conn, int $analystId): array
{
    require_once __DIR__ . '/../../api/v1/lib/auth.php';
    // ticket_text 'messages': FreeITSM's own door, answered by FreeITSM's own AI settings for
    // the person signed in - the same reading the Tickets AI panel already does for them. The
    // defences in includes/ai_untrusted.php still apply (cleaned, fenced, limited, recorded).
    return ['analyst_id' => $analystId, 'company_scope' => apiEffectiveCompanyScope($conn, $analystId, null), 'ticket_text' => 'messages', 'door' => 'talk'];
}

/**
 * How much of a ticket ticket_summary may quote - two levels, because nearly all the risk is
 * in what CUSTOMERS wrote:
 *   'none'     the header only (subject, status, owner, SLA);
 *   'notes'    + the requester, the ticket's AI summary and staff notes - mcp.ticket_text;
 *   'messages' + the messages themselves, customers' emails included - mcp.ticket_messages.
 * A signed-in person's door (mcpPersonContext) is 'messages'.
 *
 * TRAP: never default a key to more than 'none'. The text is written by customers; an AI app
 * that can also run commands or send email can be steered by a sentence planted in a ticket,
 * and keys made before these existed must not start receiving it on upgrade.
 */
function mcpTicketTextLevel(array $apiKey): string
{
    if (in_array($apiKey['ticket_text'] ?? null, ['notes', 'messages'], true)) return $apiKey['ticket_text'];
    $mcp = $apiKey['permissions']['mcp'] ?? [];
    if (in_array('ticket_messages', $mcp, true)) return 'messages';
    return in_array('ticket_text', $mcp, true) ? 'notes' : 'none';
}

/** "40 minutes", "3 hours", "2 days" since a UTC datetime - spoken, so no dates. */
function mcpAgo(?string $utc): string
{
    if (!$utc) return 'unknown';
    $m = max(0, (int)floor((time() - strtotime($utc . ' UTC')) / 60));
    if ($m < 60) return $m . ' minute' . ($m === 1 ? '' : 's');
    $h = intdiv($m, 60);
    if ($h < 48) return $h . ' hour' . ($h === 1 ? '' : 's');
    $d = intdiv($h, 24);
    return $d . ' days';
}

/** One line on where a ticket stands against its resolution target (or response, before the first response). */
function mcpSlaLine(PDO $conn, int $ticketId): string
{
    require_once __DIR__ . '/../sla.php';
    try { $s = sla_get_state($conn, $ticketId); } catch (Throwable $e) { return ''; }
    if (empty($s['enabled'])) return '';
    foreach (['response' => 'response', 'resolution' => 'resolution'] as $k => $word) {
        $t = $s[$k] ?? null;
        if (!$t || !empty($t['achieved_at'])) continue;
        if (!empty($t['breached'])) return "$word target breached";
        if (isset($t['remaining_minutes'])) return "$word due in " . mcpMinutesWords((int)$t['remaining_minutes']);
    }
    return '';
}

/** SLA minutes as words: "25 minutes", "3 hours", "2 days". */
function mcpMinutesWords(int $m): string
{
    if ($m < 60) return $m . ' minute' . ($m === 1 ? '' : 's');
    $h = intdiv($m, 60);
    return $h < 48 ? $h . ' hour' . ($h === 1 ? '' : 's') : intdiv($h, 24) . ' days';
}

/**
 * The columns every ticket line reads. The subject through ticketAiSubjectSql(): a confidential
 * ticket's is "Confidential ticket" (under the default block policy) - these answers go to an AI.
 */
function mcpTicketSelect(PDO $conn): string
{
    require_once __DIR__ . '/../ticket_sensitivity.php';
    return "t.id, t.ticket_number, " . ticketAiSubjectSql($conn, 't') . " AS subject, t.created_datetime, t.updated_datetime,
            tp.name AS priority, ts.name AS status, own.full_name AS owner";
}
const MCP_TICKET_JOINS  = "LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
                           LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                           LEFT JOIN analysts own ON own.id = t.owner_id";

/**
 * MCP tool: the open tickets the analyst owns, most urgent priority first, oldest first within it.
 * "Most urgent" = highest display_order: the order set in Tickets -> Settings runs Low ... Urgent, the rule
 * Watchtower's needs-attention tile reads (ranked above the default = more urgent).
 *
 * TRAP: owner_id, not assigned_analyst_id - tickets store the assignee twice, and owner_id is the
 * one the screen shows ("Owner:"); the other column carries stale data. Never reconcile them.
 */
function mcpToolMyTickets(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    [$scope, $sArgs] = mcpTicketScopeSql($conn, $apiKey);
    $limit = max(1, min(30, (int)($args['limit'] ?? 10)));
    $where = 't.owner_id = ? AND COALESCE(ts.is_closed, 0) = 0';
    $wArgs = [$analystId];
    if (trim((string)($args['priority'] ?? '')) !== '') { $where .= ' AND tp.name = ?'; $wArgs[] = trim((string)$args['priority']); }
    $st = $conn->prepare("SELECT " . mcpTicketSelect($conn) . " FROM tickets t " . MCP_TICKET_JOINS . "
                          WHERE $where $scope ORDER BY COALESCE(tp.display_order, -1) DESC, t.created_datetime LIMIT 200");
    $st->execute(array_merge($wArgs, $sArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 'You have no open tickets' . (isset($wArgs[1]) ? ' at that priority' : '') . '.';
    $byPriority = [];
    foreach ($rows as $r) $byPriority[$r['priority'] ?? 'No priority'] = ($byPriority[$r['priority'] ?? 'No priority'] ?? 0) + 1;
    $out = ['You have ' . count($rows) . ' open ticket' . (count($rows) === 1 ? '' : 's') . (count($rows) === 200 ? ' or more' : '') . ': '
        . implode(', ', array_map(fn($p, $n) => "$n $p", array_keys($byPriority), $byPriority)) . '.'];
    foreach (array_slice($rows, 0, $limit) as $r) {
        $sla = mcpSlaLine($conn, (int)$r['id']);
        $out[] = sprintf('- %s "%s" - %s, %s, open %s%s', $r['ticket_number'], $r['subject'], $r['priority'] ?? 'no priority', $r['status'] ?? '?',
            mcpAgo($r['created_datetime']), $sla !== '' ? ", $sla" : '');
    }
    if (count($rows) > $limit) $out[] = '(' . (count($rows) - $limit) . ' more not listed.)';
    return implode("\n", $out);
}

/**
 * MCP tool: open tickets that have breached a target or will within N hours - all the analyst may
 * see, or only their own. The SLA engine computes on read, ticket by ticket, so this reads the
 * oldest 150 open tickets that have a priority with a target, and says so when it stopped there.
 */
function mcpToolSlaWatch(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    [$scope, $sArgs] = mcpTicketScopeSql($conn, $apiKey);
    $hours = max(1, min(72, (int)($args['hours'] ?? 4)));
    $mine  = !empty($args['mine']);
    $st = $conn->prepare("SELECT " . mcpTicketSelect($conn) . " FROM tickets t " . MCP_TICKET_JOINS . "
                          WHERE COALESCE(ts.is_closed, 0) = 0 AND COALESCE(ts.pauses_sla, 0) = 0
                            AND (tp.sla_response_minutes IS NOT NULL OR tp.sla_resolution_minutes IS NOT NULL)"
                          . ($mine ? ' AND t.owner_id = ?' : '') . " $scope
                          ORDER BY t.created_datetime LIMIT 151");
    $st->execute(array_merge($mine ? [$analystId] : [], $sArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $capped = count($rows) > 150;
    require_once __DIR__ . '/../sla.php';
    $breached = []; $soon = [];
    foreach (array_slice($rows, 0, 150) as $r) {
        try { $s = sla_get_state($conn, (int)$r['id']); } catch (Throwable $e) { continue; }
        if (empty($s['enabled'])) continue;
        foreach (['response', 'resolution'] as $k) {
            $t = $s[$k] ?? null;
            if (!$t || !empty($t['achieved_at'])) continue;
            if (!empty($t['breached'])) { $breached[] = [$r, $k]; break; }
            if (isset($t['remaining_minutes']) && (int)$t['remaining_minutes'] <= $hours * 60) { $soon[] = [$r, $k, (int)$t['remaining_minutes']]; break; }
        }
    }
    $who = $mine ? 'your' : 'the';
    if (!$breached && !$soon) return "None of $who open tickets has breached a target or will in the next $hours hours." . ($capped ? ' (I checked the oldest 150.)' : '');
    usort($soon, fn($a, $b) => $a[2] <=> $b[2]);
    $out = [count($breached) . " breached, " . count($soon) . " due within $hours hours" . ($capped ? ' (of the oldest 150 open tickets I checked)' : '') . '.'];
    foreach (array_slice($breached, 0, 8) as [$r, $k]) $out[] = sprintf('- BREACHED %s: %s "%s" - %s, owner %s', $k, $r['ticket_number'], $r['subject'], $r['priority'] ?? '?', $r['owner'] ?? 'nobody');
    foreach (array_slice($soon, 0, 8) as [$r, $k, $m]) $out[] = sprintf('- %s due in %s: %s "%s" - %s, owner %s', $k, mcpMinutesWords($m), $r['ticket_number'], $r['subject'], $r['priority'] ?? '?', $r['owner'] ?? 'nobody');
    return implode("\n", $out);
}

/**
 * MCP tool: one ticket - where it stands, and what has happened. The latest summary the Tickets
 * AI panel already wrote when there is one (with how many messages have come since), else the
 * last few messages and notes from the same transcript builder the panel uses
 * (includes/ticket_ai.php) - never a second copy of that logic.
 *
 * A confidential ticket gives its header only: its text is not sent to an AI provider unless
 * Tickets -> Settings allows it, and this answer goes straight to one.
 */
function mcpToolTicketSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ref = trim((string)($args['ticket'] ?? ''));
    if ($ref === '') return 'Which ticket? Give its number.';
    [$scope, $sArgs] = mcpTicketScopeSql($conn, $apiKey);
    // As a person says it: "146" finds TICKET-000146 (includes/ticket_reference.php).
    require_once __DIR__ . '/../ticket_reference.php';
    $st = $conn->prepare("SELECT " . mcpTicketSelect($conn) . ", tt.name AS ticket_type,
                                 COALESCE(u.preferred_name, u.display_name) AS requester
                            FROM tickets t " . MCP_TICKET_JOINS . "
                       LEFT JOIN ticket_types tt ON tt.id = t.ticket_type_id
                       LEFT JOIN users u ON u.id = t.user_id
                           WHERE 1 = 1" . ticketRefIdSql(ticketRefCandidates($conn, $ref)) . " $scope ORDER BY t.id DESC LIMIT 6");
    $st->execute($sArgs);
    $found = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$found) return "I can't find ticket $ref among the tickets you can see.";
    if (count($found) > 1) {
        return "More than one ticket you can see matches \"$ref\": "
            . implode(', ', array_map(fn($r) => $r['ticket_number'] . ' "' . $r['subject'] . '"', $found)) . '. Which one?';
    }
    $t = $found[0];
    $id = (int)$t['id'];
    require_once __DIR__ . '/../ticket_sensitivity.php';
    $aiOk = ticketAiAllowed($conn, $id);
    $level = mcpTicketTextLevel($apiKey);
    if (!$aiOk || $level === 'none') $t['requester'] = 'someone';   // a confidential ticket's header names nobody either
    $sla = mcpSlaLine($conn, $id);
    $out = [sprintf('%s "%s" - %s, %s%s. Owner %s; raised by %s %s ago, last updated %s ago.%s',
        $t['ticket_number'], $t['subject'], $t['priority'] ?? 'no priority', $t['status'] ?? '?', $t['ticket_type'] ? ', ' . $t['ticket_type'] : '',
        $t['owner'] ?? 'nobody', $t['requester'] ?? 'an unknown requester', mcpAgo($t['created_datetime']), mcpAgo($t['updated_datetime']),
        $sla !== '' ? " SLA: $sla." : '')];
    if (!$aiOk) {
        $out[] = 'It is confidential, so I cannot read its messages to you - open it in Tickets.';
        return implode("\n", $out);
    }
    if ($level === 'none') {
        $out[] = 'Its messages are not shared with this app (the API key does not have the MCP "ticket_text" permission) - open it in Tickets.';
        return implode("\n", $out);
    }
    // The reading limit and the record (includes/ai_untrusted.php): a hijacked app cannot quietly
    // read every ticket, and an administrator can see afterwards which ones it read.
    require_once __DIR__ . '/../ai_untrusted.php';
    $door = ['api_key_id' => isset($apiKey['id']) ? (int)$apiKey['id'] : null, 'analyst_id' => $analystId];
    if (!aiTextReadAllowed($conn, $door, $id)) {
        $out[] = 'I have read as many tickets\' text as I may in an hour (' . aiTextReadLimit($conn) . '). Try again later, or open it in Tickets.';
        return implode("\n", $out);
    }
    aiTextReadRecord($conn, $door, $id, $level);

    require_once __DIR__ . '/../ticket_ai.php';
    $text = '';
    $latest = ticketAiLatestSummary($conn, $id);
    $behind = 0;
    if ($latest) {
        $behind = ticketAiMessagesSince($conn, $id, $latest['last_email_id'] !== null ? (int)$latest['last_email_id'] : null);
        $text .= 'Summary (written ' . mcpAgo((string)$latest['created_at']) . ' ago' . ($behind > 0 ? ", $behind message" . ($behind === 1 ? '' : 's') . ' since' : '') . "):\n"
               . trim((string)$latest['summary']) . "\n\n";
    }
    if ($level === 'messages') {
        if (!$latest || $behind > 0) {
            $tr = ticketAiTranscript($conn, $id, ['max_messages' => $latest ? min(5, $behind) : 5, 'max_notes' => 3]);
            $text .= ($latest ? "Since then:\n" : '') . trim($tr['text']);
        }
    } else {
        // 'notes': staff notes only - never a customer's message.
        $tr = ticketAiTranscript($conn, $id, ['include_messages' => false, 'max_notes' => 3]);
        $text .= trim($tr['text']) !== '' ? "Latest staff notes:\n" . trim($tr['text']) : '';
        $out[] = '(Customers\' messages are not shared with this app - the API key has "ticket_text" but not "ticket_messages".)';
    }
    $text = trim($text);
    // Cleaned and fenced, whoever wrote it: a summary or a note can quote a customer too.
    $out[] = $text !== '' ? aiUntrustedWrap(mb_substr($text, 0, 4000)) : 'No messages or notes yet.';
    return implode("\n", $out);
}

/**
 * MCP tool: changes waiting for the analyst's decision - those naming them as the approver, and
 * those where they sit on the CAB and have not voted. The same two questions the Changes
 * Approvals page asks (api/change-management/get_approvals.php, filters assigned + cab), by
 * the status's STAGE, never its name.
 */
function mcpToolMyApprovals(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/changes.php';
    $rows = ChangesService::awaitingFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null]);
    if (!$rows) return 'No change is waiting for your approval or your CAB vote.';
    $out = [count($rows) . ' change' . (count($rows) === 1 ? ' is' : 's are') . ' waiting for you:'];
    foreach ($rows as $r) {
        $out[] = sprintf('- %s "%s" - %s, %s, requested by %s %s ago%s', $r['reference'], $r['title'], $r['priority'] ?? 'no priority',
            $r['as_approver'] ? 'you are the approver' : 'your CAB vote', $r['requester'] ?? 'someone', mcpAgo($r['created_datetime']),
            $r['work_start_datetime'] ? ', work planned ' . substr((string)$r['work_start_datetime'], 0, 16) . ' UTC' : '');
    }
    $out[] = 'Approving is done in Changes - I can only tell you about them.';
    return implode("\n", $out);
}

/* ══════════════════════════════════════════════════════════════════════════
   CHANGES (MCP expansion Wave 2) - ChangesService reads; no SQL here.
   ══════════════════════════════════════════════════════════════════════════ */

/** A window as "Tue 9 Dec 19:00 - 23:00 UTC" (or across days). */
function mcpWindow(?string $from, ?string $to): string
{
    if (!$from) return 'no time set';
    $f = strtotime($from);
    $t = $to ? strtotime($to) : null;
    $out = gmdate('D j M H:i', $f);
    if ($t) $out .= ' - ' . (gmdate('Y-m-d', $t) === gmdate('Y-m-d', $f) ? gmdate('H:i', $t) : gmdate('D j M H:i', $t));
    return $out . ' UTC';
}

/**
 * @param array $args  change (CHG-0042 or 42) - untrusted
 */
function mcpToolChangeSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/changes.php';
    $id = ChangesService::idFromReference((string)($args['change'] ?? ''));
    if ($id <= 0) return 'Which change? Give its number, like CHG-0042.';
    $c = ChangesService::summaryFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $id);
    if (!$c) return 'There is no change ' . ChangesService::reference($id) . ' that you can see.';
    $out = [sprintf('%s "%s" - %s%s.', $c['reference'], $c['title'], $c['status'] ?? 'no status', !empty($c['is_closed']) ? ' (closed)' : '')];
    $facts = array_filter([
        $c['change_type'] ? 'Type: ' . $c['change_type'] : null,
        $c['priority'] ? 'Priority: ' . $c['priority'] : null,
        $c['impact'] ? 'Impact: ' . $c['impact'] : null,
        $c['risk_level'] ? 'Risk: ' . $c['risk_level'] . ($c['risk_score'] !== null ? ' (score ' . (int)$c['risk_score'] . ')' : '') : null,
    ]);
    if ($facts) $out[] = implode('. ', $facts) . '.';
    $out[] = 'Work window: ' . mcpWindow($c['work_start_datetime'], $c['work_end_datetime']) . '.'
           . ($c['outage_start_datetime'] ? ' Outage: ' . mcpWindow($c['outage_start_datetime'], $c['outage_end_datetime']) . '.' : ' No outage set.');
    $out[] = 'Requested by ' . ($c['requester'] ?: 'nobody named') . '; assigned to ' . ($c['assignee'] ?: 'nobody') . '; approver ' . ($c['approver'] ?: 'none set')
           . ($c['approval_datetime'] ? ', approved ' . date('j M Y', strtotime($c['approval_datetime'])) : '') . '.';
    if ($c['cab']) {
        $out[] = 'CAB: ' . implode(', ', array_map(fn($m) => ($m['name'] ?: 'someone') . ' - ' . ($m['vote'] ?: 'not voted') . (!(int)$m['is_required'] ? ' (optional)' : ''), $c['cab'])) . '.';
    }
    // Change text is written by staff, but can be pasted from anywhere: cleaned and fenced as
    // outsider text, as task descriptions are (includes/ai_untrusted.php).
    require_once __DIR__ . '/../ai_untrusted.php';
    foreach (['description_text' => 'Description', 'reason_text' => 'Reason for the change', 'rollback_text' => 'Rollback plan'] as $k => $label) {
        if ($c[$k] !== '') { $out[] = ''; $out[] = $label . ':'; $out[] = aiUntrustedWrap(mb_substr($c[$k], 0, 1200), 'change'); }
    }
    if ($c['tickets']) {
        require_once __DIR__ . '/../ticket_sensitivity.php';
        $block = ticketAiConfidentialPolicy($conn) !== 'allow';
        $out[] = '';
        $out[] = 'Linked tickets:';
        foreach ($c['tickets'] as $t) {
            $subject = ($block && $t['sensitivity'] === 'confidential') ? 'Confidential ticket' : $t['subject'];
            $out[] = '- ' . ($t['ticket_number'] ?: '#' . (int)$t['id']) . ' "' . $subject . '" - ' . ($t['status'] ?: '?');
        }
    }
    if ($c['cis']['count']) {
        $out[] = '';
        $out[] = $c['cis']['names'] !== null ? 'Configuration items: ' . implode(', ', $c['cis']['names']) . '.'
                                             : $c['cis']['count'] . ' configuration item(s) linked (you do not have CMDB access to see which).';
    }
    return implode("\n", $out);
}

/**
 * @param array $args  days (1-90, default 7) - untrusted
 */
function mcpToolUpcomingChanges(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/changes.php';
    $days = max(1, min(90, (int)($args['days'] ?? 7)));
    $rows = ChangesService::upcomingFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $days);
    if (!$rows) return "No change is in its work window now or starts in the next $days day" . ($days === 1 ? '' : 's') . '.';
    $now = array_filter($rows, fn($r) => $r['in_window']);
    $out = [];
    if ($now) {
        $out[] = 'In their work window now:';
        foreach ($now as $r) $out[] = mcpChangeLine($r);
    }
    $later = array_filter($rows, fn($r) => !$r['in_window']);
    if ($later) {
        $out[] = "Starting in the next $days day" . ($days === 1 ? '' : 's') . ':';
        foreach ($later as $r) $out[] = mcpChangeLine($r);
    }
    return implode("\n", $out);
}

/** One upcoming change on a line. */
function mcpChangeLine(array $r): string
{
    return sprintf('- %s "%s" - %s%s, %s%s%s', $r['reference'], $r['title'], $r['status'] ?? '?', $r['stage'] === 'awaiting' ? ' (not yet approved)' : '',
        mcpWindow($r['work_start_datetime'], $r['work_end_datetime']),
        $r['outage_start_datetime'] ? '; outage ' . mcpWindow($r['outage_start_datetime'], $r['outage_end_datetime']) : '',
        ($r['risk_level'] ? '; risk ' . $r['risk_level'] : '') . ($r['assignee'] ? '; ' . $r['assignee'] : ''));
}
/**
 * MCP tool: one problem in full (ProblemsService::summaryFor). By number, or by words from its
 * title - one match is read, several are listed so the person can say which.
 *
 * @param array $args  problem - untrusted
 */
function mcpToolProblemSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/problems.php';
    $reader = ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null];
    $ask = trim((string)($args['problem'] ?? ''));
    if ($ask === '') return 'Which problem? Give its number, like PRB-00012, or words from its title.';
    $id = ProblemsService::idFromReference($ask);
    if ($id <= 0) {
        $found = ProblemsService::findFor($conn, $reader, $ask);
        if (!$found) return "No problem you can see has \"$ask\" in its title.";
        if (count($found) > 1) {
            $out = [count($found) . " problems match \"$ask\" - which one?"];
            foreach ($found as $f) $out[] = sprintf('- %s "%s" - %s%s', $f['reference'], $f['title'], $f['status'] ?? '?', (int)$f['is_known_error'] ? ', known error' : '');
            return implode("
", $out);
        }
        $id = (int)$found[0]['id'];
    }
    $p = ProblemsService::summaryFor($conn, $reader, $id);
    if (!$p) return 'There is no problem ' . ProblemsService::reference($id) . ' that you can see.';

    $out = [sprintf('%s "%s" - %s%s%s.', $p['reference'], $p['title'], $p['status'] ?? 'no status', (int)$p['is_closed'] ? ' (closed)' : '', (int)$p['is_known_error'] ? ', KNOWN ERROR' : '')];
    $out[] = 'Priority: ' . ($p['priority'] ?: 'none') . '. Assigned to ' . ($p['assignee'] ?: 'nobody') . '. Raised ' . date('j M Y', strtotime($p['created_datetime']))
           . ($p['closed_datetime'] ? ', closed ' . date('j M Y', strtotime($p['closed_datetime'])) : '') . '.';
    // Problem text is written by staff but often pasted from vendor notes or emails: cleaned and
    // fenced as outsider text (includes/ai_untrusted.php). The workaround is the reason most
    // people ask, so it comes first and is not cut short as much.
    require_once __DIR__ . '/../ai_untrusted.php';
    foreach (['workaround_text' => ['Workaround', 2000], 'root_cause_text' => ['Root cause', 1200], 'description_text' => ['Description', 1200]] as $k => [$label, $max]) {
        if ($p[$k] !== '') { $out[] = ''; $out[] = $label . ':'; $out[] = aiUntrustedWrap(mb_substr($p[$k], 0, $max), 'problem'); }
    }
    if ($p['workaround_text'] === '') { $out[] = ''; $out[] = 'No workaround has been written down.'; }

    $out[] = '';
    if ($p['tickets']) {
        require_once __DIR__ . '/../ticket_sensitivity.php';
        $block = ticketAiConfidentialPolicy($conn) !== 'allow';
        $open = count(array_filter($p['tickets'], fn($t) => !(int)$t['is_closed']));
        $out[] = 'Linked tickets (' . $open . ' open):';
        foreach ($p['tickets'] as $t) {
            $subject = ($block && $t['sensitivity'] === 'confidential') ? 'Confidential ticket' : $t['subject'];
            $out[] = '- ' . ($t['ticket_number'] ?: '#' . (int)$t['id']) . ' "' . $subject . '" - ' . ($t['status'] ?: '?');
        }
    }
    $hidden = $p['ticket_count'] - count($p['tickets']);
    if ($hidden > 0) $out[] = ($p['tickets'] ? 'And ' : '') . $hidden . ' linked ticket(s) you cannot see (another department or company).';
    elseif (!$p['tickets']) $out[] = 'No tickets are linked.';

    if ($p['changes']) {
        $out[] = '';
        $out[] = 'Linked changes: ' . implode('; ', array_map(fn($c) => $c['reference'] . ' "' . $c['title'] . '" (' . ($c['status'] ?: '?') . ')', $p['changes'])) . '.';
    }
    if ($p['notes']) {
        $out[] = '';
        $out[] = 'Latest notes:';
        foreach ($p['notes'] as $n) {
            $out[] = '- ' . date('j M Y', strtotime($n['created_datetime'])) . ', ' . ($n['author'] ?: 'someone') . ':';
            $out[] = aiUntrustedWrap(mb_substr($n['text'], 0, 600), 'problem');
        }
    }
    return implode("
", $out);
}

/**
 * MCP tool: contracts to decide about - notice or end date in the next N days (ContractsService::renewalsFor).
 *
 * @param array $args  days (1-365, default 30) - untrusted
 */
function mcpToolRenewalsDue(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/contracts.php';
    require_once __DIR__ . '/../money.php';
    $days = max(1, min(365, (int)($args['days'] ?? 30)));
    $rows = ContractsService::renewalsFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $days);
    $span = "the next $days day" . ($days === 1 ? '' : 's');
    if (!$rows) return "No active contract has a notice date or end date in $span.";
    $d = fn($v) => $v ? date('j M Y', strtotime($v)) : null;
    $out = [count($rows) . " contract(s) with a notice or end date in $span:"];
    foreach ($rows as $r) {
        $bits = [];
        if ($r['notice_due'])        $bits[] = 'NOTICE BY ' . $d($r['notice_date']);
        elseif ($r['notice_passed']) $bits[] = 'notice date passed (' . $d($r['notice_date']) . ')';
        if ($r['contract_end'])      $bits[] = 'ends ' . $d($r['contract_end']);
        if ($r['value'] !== null) {
            $code = (string)($r['currency'] ?? '');
            $decimals = Money::registry()[strtoupper($code)][2] ?? 2;
            $bits[] = trim($code . ' ' . number_format((float)$r['value'], $decimals));
        }
        $bits[] = 'owner ' . ($r['owner'] ?: 'none');
        $out[] = sprintf('- %s "%s"%s [%s] - %s', $r['contract_number'], $r['title'], $r['party'] ? ' with ' . $r['party'] : '', $r['status'] ?: '?', implode('; ', $bits));
    }
    return implode("
", $out);
}

/**
 * MCP tool: Knowledge articles overdue or due for review (KnowledgeService::reviewsDueFor).
 *
 * @param array $args  whose (mine|all, default mine), days (1-365, default 30) - untrusted
 */
function mcpToolReviewsDue(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/knowledge.php';
    $mine = ($args['whose'] ?? 'mine') !== 'all';
    $days = max(1, min(365, (int)($args['days'] ?? 30)));
    $r = KnowledgeService::reviewsDueFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $mine, $days);
    $whose = $mine ? 'you own' : 'you can read';
    $span = "the next $days day" . ($days === 1 ? '' : 's');
    $out = [];
    if (!$r['rows']) {
        $out[] = "No article $whose is overdue for review or due in $span.";
    } else {
        $over = array_filter($r['rows'], fn($x) => $x['overdue']);
        $soon = array_filter($r['rows'], fn($x) => !$x['overdue']);
        $line = fn($x) => sprintf('- #%d "%s" - review %s%s', (int)$x['id'], $x['title'], date('j M Y', strtotime($x['next_review_date'])), $mine ? '' : '; owner ' . ($x['owner'] ?: 'none'));
        if ($over) { $out[] = count($over) . " overdue for review (articles $whose):"; foreach ($over as $x) $out[] = $line($x); }
        if ($soon) { $out[] = count($soon) . " due in $span:"; foreach ($soon as $x) $out[] = $line($x); }
    }
    if ($r['no_date']) $out[] = $r['no_date'] . " published article(s) $whose have no review date set.";
    return implode("
", $out);
}

/**
 * The reader of a purchase order tool: the key's analyst, narrowed to the key's companies -
 * PurchaseOrdersService then applies the module's own rule (readerCompanySql).
 */
function mcpPurchaseOrderReader(int $analystId, array $apiKey): ActorContext
{
    require_once __DIR__ . '/../services/purchase_orders.php';
    return new ActorContext($analystId, $apiKey['company_scope'] ?? null, 'api', 'en', (string)($apiKey['analyst_name'] ?? ''));
}

/** One PO as a line of text: number, title, party, status (waiting / overdue), total, date. */
function mcpPurchaseOrderLine(array $p): string
{
    require_once __DIR__ . '/../money.php';
    $wait = $p['waiting_days'] !== null ? ' (' . $p['waiting_days'] . ' working day' . ($p['waiting_days'] === 1 ? '' : 's') . ($p['overdue'] ? ', overdue' : '') . ')' : '';
    return sprintf('- %s "%s" - %s %s, %s%s%s%s', $p['number'], $p['title'], $p['direction'] === 'issued' ? 'issued to' : 'from', $p['party'] ?: '(no one named)',
        $p['status'] ?: 'no status', $wait, $p['total'] !== null ? ', ' . Money::format($p['total'], $p['currency']) : '',
        $p['po_date'] ? ', dated ' . date('j M Y', strtotime($p['po_date'])) : '');
}

/**
 * MCP tool: find purchase orders (7.0.0).
 *
 * @param array $args  q, status, direction, from, to, limit - untrusted, each checked here
 */
function mcpToolSearchPurchaseOrders(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpPurchaseOrderReader($analystId, $apiKey);
    if (!PurchaseOrdersService::ready($conn)) return 'Purchase orders are not set up on this install yet.';
    $f = ['limit' => 500];
    foreach (['q', 'from', 'to'] as $k) if (isset($args[$k]) && is_string($args[$k]) && trim($args[$k]) !== '') $f[$k] = trim($args[$k]);
    if (in_array($args['direction'] ?? '', PurchaseOrdersService::DIRECTIONS, true)) $f['direction'] = $args['direction'];
    $status = (string)($args['status'] ?? 'open');
    if (in_array($status, PurchaseOrdersService::STAGES, true)) $f['stage'] = $status;
    if ($status === 'overdue') $f['overdue'] = 1;
    $rows = PurchaseOrdersService::list($conn, $ctx, $f);
    // #603: the same "open" as the dashboard (PurchaseOrdersService::isOpenStage + the setting).
    if ($status === 'open') { $fin = PurchaseOrdersService::settings($conn)['finished_at']; $rows = array_values(array_filter($rows, fn($p) => PurchaseOrdersService::isOpenStage($p['stage'], $fin))); }
    if ($status === 'waiting') $rows = array_values(array_filter($rows, fn($p) => in_array($p['stage'], PurchaseOrdersService::WAITING_STAGES, true)));
    $limit = max(1, min(50, (int)($args['limit'] ?? 15)));
    $label = ['open' => 'open', 'waiting' => 'waiting', 'overdue' => 'overdue', 'all' => ''][$status] ?? "in the $status stage";
    if (!$rows) return 'No ' . trim($label . ' purchase orders') . (($f['q'] ?? '') !== '' ? ' match "' . $f['q'] . '"' : '') . ' that you can see.';
    $out = [count($rows) . ' ' . trim($label . ' purchase order(s)') . (count($rows) > $limit ? ", the newest $limit:" : ':')];
    foreach (array_slice($rows, 0, $limit) as $p) $out[] = mcpPurchaseOrderLine($p);
    return implode("\n", $out);
}

/**
 * MCP tool: one purchase order in full (7.0.0).
 *
 * @param array $args  po - a PO number or id, untrusted
 */
function mcpToolGetPurchaseOrder(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpPurchaseOrderReader($analystId, $apiKey);
    if (!PurchaseOrdersService::ready($conn)) return 'Purchase orders are not set up on this install yet.';
    $ref = trim((string)($args['po'] ?? ''));
    if ($ref === '') return 'Say which purchase order - its number, e.g. PO-2026-0042.';
    // By its number (exactly, ignoring capitals), else by id - both through the scoped list.
    $match = array_values(array_filter(PurchaseOrdersService::list($conn, $ctx, ['q' => $ref, 'limit' => 50]),
        fn($p) => strcasecmp($p['number'], $ref) === 0 || strcasecmp((string)$p['their_reference'], $ref) === 0));
    $id = $match ? $match[0]['id'] : (ctype_digit($ref) ? (int)$ref : 0);
    // 7.0.0 stage 4: the text is PurchaseOrderAssistant::facts() - the PO assistant reads a PO
    // exactly the same way (one read, one fix).
    require_once __DIR__ . '/../services/purchase_order_assistant.php';
    try {
        return PurchaseOrderAssistant::facts($conn, $ctx, $id);
    } catch (ServiceError $e) {
        return "No purchase order \"$ref\" that you can see.";
    }
}

/**
 * MCP tool: the POs waiting on the person asking to approve them (7.0.0 stage 2). Read only.
 */
function mcpToolPurchaseOrdersWaitingForMe(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpPurchaseOrderReader($analystId, $apiKey);
    if (!PurchaseOrdersService::ready($conn) || !PurchaseOrdersService::stage2Ready($conn)) return 'Purchase order approvals are not set up on this install yet.';
    $rows = PurchaseOrdersService::list($conn, $ctx, ['tile' => 'mine', 'limit' => 500]);
    if (!$rows) return 'No purchase orders are waiting for you to approve.';
    $out = [count($rows) . ' purchase order(s) waiting for you to approve:'];
    foreach ($rows as $p) $out[] = mcpPurchaseOrderLine($p);
    $out[] = 'Approve, return or reject them on each PO in FreeITSM.';
    return implode("\n", $out);
}

/**
 * MCP tool: purchase order budgets (7.0.0 stage 3, #533) - read only, through
 * PurchaseOrderBudgets with the key's own company list.
 *
 * @param array $args  year, q - untrusted, each checked here
 */
function mcpToolPurchaseOrderBudgets(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpPurchaseOrderReader($analystId, $apiKey);
    if (!PurchaseOrderBudgets::ready($conn)) return 'Budgets are not set up on this install yet.';
    require_once __DIR__ . '/../money.php';
    $f = [];
    if (isset($args['year']) && (int)$args['year'] >= 2000 && (int)$args['year'] <= 2200) $f['year'] = (int)$args['year'];
    if (isset($args['q']) && is_string($args['q'])) $f['q'] = mb_substr($args['q'], 0, 100);
    $rows = PurchaseOrderBudgets::list($conn, $ctx, $f);
    if (!$rows) return 'No budgets' . (isset($f['year']) ? ' for budget year ' . $f['year'] : '') . ' that you can see.';
    $out = [count($rows) . ' budget(s):'];
    foreach (array_slice($rows, 0, 50) as $b) {
        $out[] = sprintf('- %s "%s" (budget year %d%s): %s approved, %s committed, %s spent, %s left%s', $b['code'] ?: '(no id)', $b['name'], $b['budget_year'],
            $b['cost_centre'] ? ', cost centre ' . $b['cost_centre'] : '', Money::format($b['amount'], $b['currency']), Money::format($b['committed'], $b['currency']),
            Money::format($b['spent'], $b['currency']), Money::format($b['remaining'], $b['currency']), $b['over'] ? ' - OVER BUDGET' : '') . ($b['is_active'] ? '' : ' (closed)');
    }
    return implode("
", $out);
}

/**
 * MCP tool: what purchase orders add up to (7.0.0).
 *
 * @param array $args  by, q, direction, from, to - untrusted, each checked here
 */
function mcpToolPurchaseOrderSpend(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpPurchaseOrderReader($analystId, $apiKey);
    if (!PurchaseOrdersService::ready($conn)) return 'Purchase orders are not set up on this install yet.';
    require_once __DIR__ . '/../money.php';
    $by = in_array($args['by'] ?? '', ['supplier', 'cost_centre', 'contract', 'month', 'status'], true) ? $args['by'] : 'supplier';
    $f = [];
    foreach (['q', 'from', 'to'] as $k) if (isset($args[$k]) && is_string($args[$k]) && trim($args[$k]) !== '') $f[$k] = trim($args[$k]);
    if (in_array($args['direction'] ?? '', PurchaseOrdersService::DIRECTIONS, true)) $f['direction'] = $args['direction'];
    $groups = PurchaseOrdersService::spend($conn, $ctx, $by, $f);
    if (!$groups) return 'No purchase orders that you can see match that, so nothing to add up.';
    $out = ['Purchase order totals by ' . str_replace('_', ' ', $by) . ' (rejected POs left out; currencies never added together):'];
    foreach (array_slice($groups, 0, 25) as $g) $out[] = sprintf('- %s: %s across %d PO(s)', $g['group'], Money::format($g['total'], $g['currency']), $g['count']);
    if (count($groups) > 25) $out[] = '...and ' . (count($groups) - 25) . ' smaller group(s).';
    return implode("\n", $out);
}

/**
 * MCP tool: the Access module at a glance (Access-Module-Design stage 3). Counts and review
 * names only - the Watchtower card's figures, in the key's companies.
 */
function mcpToolAccessOverview(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/access_services.php';
    $scope = $apiKey['company_scope'] ?? null;
    $sql = is_array($scope) ? ' AND s.tenant_id IN (' . (implode(',', array_map('intval', $scope)) ?: '0') . ')' : '';
    $w = AccessServicesService::watchtower($conn, $sql, []);
    if (!$w['show']) return 'There are no access services yet.';
    $out = [
        $w['services'] . ' access service(s); ' . $w['privileged_holders'] . ' person(s) hold privileged (high-sensitivity) access.',
        $w['reviews_overdue'] . ' service review(s) overdue; ' . $w['removals_open'] . ' removal(s) a review decided are not done yet; '
            . $w['changes_failed'] . ' access change(s) failed.',
        $w['leavers'] . ' leaver(s) still hold access; ' . $w['no_owner'] . ' service(s) have nobody to own them; '
            . $w['privileged_new'] . ' person(s) were given privileged access in the last 7 days.',
    ];
    try {
        $r = $conn->query("SELECT c.name, c.due_date, COUNT(*) AS n, SUM(i.state = 'done') AS done
                             FROM access_review_campaigns c JOIN access_review_items i ON i.campaign_id = c.id JOIN access_services s ON s.id = i.service_id
                            WHERE c.state = 'open'$sql GROUP BY c.id ORDER BY c.due_date")->fetchAll(PDO::FETCH_ASSOC);
        if ($r) {
            $out[] = 'Open reviews:';
            foreach ($r as $c) {
                $out[] = sprintf('- "%s" - %d of %d service(s) done, due %s%s', $c['name'], (int)$c['done'], (int)$c['n'],
                    date('j M Y', strtotime($c['due_date'])), $c['due_date'] < gmdate('Y-m-d') ? ' (overdue)' : '');
            }
        } else {
            $out[] = 'No access review is open.';
        }
    } catch (Throwable $e) { /* the review tables are not there yet */ }
    return implode("\n", $out);
}

/**
 * MCP tool: the shared calendar for a day or a week (CalendarService::eventsFor).
 *
 * @param array $args  when (today|tomorrow|week) - untrusted
 */
function mcpToolWhatsOn(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/calendar.php';
    $when = in_array($args['when'] ?? '', ['today', 'tomorrow', 'week'], true) ? $args['when'] : 'today';
    $from = $when === 'tomorrow' ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
    $days = $when === 'week' ? 7 : 1;
    $rows = CalendarService::eventsFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $from, $days);
    $label = ['today' => 'today', 'tomorrow' => 'tomorrow', 'week' => 'in the next seven days'][$when];
    if (!$rows) return "Nothing in the calendar $label.";
    $out = [count($rows) . " event(s) in the calendar $label:"];
    // Day by day: an event spanning several days is listed on each day of the period it covers.
    for ($i = 0; $i < $days; $i++) {
        $day = date('Y-m-d', strtotime("$from +$i days"));
        $on = array_filter($rows, function ($r) use ($day) {
            $start = substr($r['start_datetime'], 0, 10);
            $end = substr($r['end_datetime'] ?: $r['start_datetime'], 0, 10);
            return $start <= $day && $end >= $day;
        });
        if (!$on) continue;
        if ($days > 1) $out[] = date('l j M', strtotime($day)) . ':';
        foreach ($on as $r) {
            $time = $r['all_day'] ? 'all day' : (substr($r['start_datetime'], 0, 10) < $day ? 'continues' : substr($r['start_datetime'], 11, 5))
                  . (!$r['all_day'] && $r['end_datetime'] && substr($r['end_datetime'], 0, 10) === $day ? '-' . substr($r['end_datetime'], 11, 5) : '');
            $out[] = sprintf('- %s %s%s%s', $time, $r['title'], $r['location'] ? ' @ ' . $r['location'] : '', $r['category'] ? ' (' . $r['category'] . ')' : '');
        }
    }
    return implode("
", $out);
}

/**
 * MCP tool: a ticket's or a task's checklists (ChecklistsService::progressFor).
 *
 * @param array $args  ticket (a reference) or task (an id) - untrusted
 */
function mcpToolChecklistProgress(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/checklists.php';
    require_once __DIR__ . '/../ticket_reference.php';
    $reader = ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null];
    $ticketRef = trim((string)($args['ticket'] ?? ''));
    $taskId = (int)($args['task'] ?? 0);
    if ($ticketRef !== '') {
        if (!analystCanAccessModule($conn, $analystId, 'tickets')) return 'You do not have the Tickets module.';
        $found = ChecklistsService::readableTickets($conn, $reader, ticketRefCandidates($conn, $ticketRef));
        if (!$found) return "There is no ticket \"$ticketRef\" that you can see.";
        if (count($found) > 1) return "\"$ticketRef\" matches " . count($found) . ' tickets (' . implode(', ', array_column($found, 'ticket_number')) . ') - which one?';
        [$kind, $id, $name] = ['ticket', (int)$found[0]['id'], 'Ticket ' . $found[0]['ticket_number']];
    } elseif ($taskId > 0) {
        if (!analystCanAccessModule($conn, $analystId, 'tasks')) return 'You do not have the Tasks module.';
        [$kind, $id, $name] = ['task', $taskId, 'Task #' . $taskId];
    } else {
        return 'Which ticket or task? Give a ticket reference or a task number.';
    }
    $p = ChecklistsService::progressFor($conn, $reader, $kind, $id);
    if ($p === null) return "There is no $kind " . ($kind === 'task' ? "#$id" : "\"$ticketRef\"") . ' that you can see.';
    if (!$p['lists']) return "$name has no checklist.";
    // A confidential ticket under the default 'block' policy: progress and step names (they come
    // from templates), but not what anyone typed into a step - that is the ticket's own content.
    require_once __DIR__ . '/../ticket_sensitivity.php';
    $hideValues = $p['confidential'] && ticketAiConfidentialPolicy($conn) !== 'allow';
    $out = [];
    foreach ($p['lists'] as $l) {
        $out[] = sprintf('%s - checklist "%s": %d of %d steps done (%d%%)%s.', $name, $l['title'], $l['completed_items'], $l['total_items'], $l['percent'],
            $l['effective_closure_mode'] === 'block' ? '; mandatory steps must be done before it can close' : '');
        foreach ($l['items'] as $i) {
            $line = '- [' . (!empty($i['is_completed']) ? 'done' : 'to do') . '] ' . $i['title'] . (!empty($i['is_mandatory']) ? ' (mandatory)' : '');
            if (!empty($i['is_completed']) && !empty($i['completed_by_name'])) $line .= ' - ' . $i['completed_by_name'] . ($i['completed_datetime'] ? ', ' . date('j M', strtotime($i['completed_datetime'])) : '');
            if (!empty($i['result'])) $line .= ' - result: ' . $i['result'];
            if (!$hideValues && trim((string)($i['response_value'] ?? '')) !== '') $line .= ' - recorded: "' . mb_substr(trim((string)$i['response_value']), 0, 200) . '"';
            $out[] = $line;
        }
    }
    if ($hideValues) $out[] = '(This ticket is confidential: what was typed into its steps is not shared with AI.)';
    return implode("\n", $out);
}

/**
 * MCP tool: one asset in full (AssetsService::findFor + summaryFor).
 *
 * @param array $args  asset (hostname, asset tag or service tag) - untrusted
 */
function mcpToolAssetSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/assets.php';
    $reader = ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null];
    $ask = trim((string)($args['asset'] ?? ''));
    if ($ask === '') return 'Which asset? Give its hostname, asset tag or service tag.';
    $found = AssetsService::findFor($conn, $reader, $ask);
    if (!$found) return "No asset you can see has \"$ask\" in its hostname, asset tag or service tag.";
    $exact = array_values(array_filter($found, fn($f) => in_array(mb_strtolower($ask), array_map('mb_strtolower', array_filter([$f['hostname'], $f['asset_tag'], $f['service_tag']])), true)));
    if (count($exact) === 1) $found = $exact;
    if (count($found) > 1) {
        $out = [count($found) . " assets match \"$ask\" - which one?"];
        foreach ($found as $f) $out[] = sprintf('- %s%s [%s, %s]', $f['hostname'] ?: '(no hostname)', $f['asset_tag'] ? ' tag ' . $f['asset_tag'] : '', $f['type'] ?: '?', $f['status'] ?: '?');
        return implode("\n", $out);
    }
    $a = AssetsService::summaryFor($conn, $reader, (int)$found[0]['id']);
    if (!$a) return "No asset you can see has \"$ask\" in its hostname, asset tag or service tag.";
    $d = fn($v) => $v ? date('j M Y', strtotime($v)) : null;
    $name = $a['hostname'] ?: ($a['asset_tag'] ? 'Asset ' . $a['asset_tag'] : 'Asset #' . (int)$a['id']);
    $out = [sprintf('%s - %s, %s%s.', $name, $a['type'] ?: 'no type', $a['status'] ?: 'no status', (int)$a['is_retired'] ? ' (retired' . ($a['retired_reason'] ? ': ' . $a['retired_reason'] : '') . ')' : '')];
    $out[] = implode('. ', array_filter([
        $a['asset_tag'] ? 'Asset tag ' . $a['asset_tag'] : null,
        $a['service_tag'] ? 'Service tag ' . $a['service_tag'] : null,
        $a['company'] ? 'Company ' . $a['company'] : null,
        $a['location'] ? 'Location ' . $a['location'] : null,
    ])) ?: null;
    $out[] = implode('. ', array_filter([
        trim(($a['manufacturer'] ?? '') . ' ' . ($a['model'] ?? '')) ?: null,
        $a['operating_system'] ? $a['operating_system'] . ($a['feature_release'] ? ' ' . $a['feature_release'] : '') : null,
        $a['cpu_name'] ?: null,
        $a['memory'] ? round($a['memory'] / 1073741824) . ' GB memory' : null,
    ])) ?: null;
    if ($a['last_seen']) $out[] = 'Last seen ' . $d($a['last_seen']) . ($a['logged_in_user'] ? ', last user ' . $a['logged_in_user'] : '') . '.';
    $out[] = $a['holders']
        ? 'Held by ' . implode(', ', array_map(fn($h) => ($h['name'] ?: 'someone') . ($h['kind'] === 'analyst' ? ' (analyst)' : '') . ($h['since'] ? ' since ' . $d($h['since']) : '') . ($h['expected_return_date'] ? ', due back ' . $d($h['expected_return_date']) : ''), $a['holders'])) . '.'
        : 'Not assigned to anyone.';
    $today = date('Y-m-d');
    $dates = array_filter([
        $a['purchase_date'] ? 'bought ' . $d($a['purchase_date']) . ($a['supplier'] ? ' from ' . $a['supplier'] : '') . ($a['order_number'] ? ' (order ' . $a['order_number'] . ')' : '') : ($a['supplier'] ? 'supplier ' . $a['supplier'] : null),
        $a['warranty_expiry'] ? 'warranty ' . ($a['warranty_expiry'] < $today ? 'ENDED ' : 'until ') . $d($a['warranty_expiry']) : 'no warranty date',
        $a['lease_expiry'] ? 'lease ' . ($a['lease_expiry'] < $today ? 'ENDED ' : 'until ') . $d($a['lease_expiry']) : null,
    ]);
    $out[] = ucfirst(implode('; ', $dates)) . '.';
    if ($a['ci']) $out[] = $a['ci']['name'] !== null ? 'Configuration item: ' . $a['ci']['name'] . '.' : 'Linked to a configuration item (you do not have CMDB access to see which).';
    if ($a['software']['count']) {
        $out[] = 'Software found (' . $a['software']['count'] . '): ' . implode(', ', $a['software']['names']) . ($a['software']['count'] > count($a['software']['names']) ? ', ...' : '') . '.';
    }
    return implode("\n", array_values(array_filter($out, fn($l) => $l !== null && $l !== '')));
}

/**
 * MCP tool: warranties and leases ending soon (AssetsService::warrantyExpiringFor).
 *
 * @param array $args  days (1-365, default 30) - untrusted
 */
function mcpToolWarrantyExpiring(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/assets.php';
    $days = max(1, min(365, (int)($args['days'] ?? 30)));
    $rows = AssetsService::warrantyExpiringFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $days);
    $span = "the next $days day" . ($days === 1 ? '' : 's');
    if (!$rows) return "No asset in service has a warranty or lease ending in $span.";
    $d = fn($v) => date('j M Y', strtotime($v));
    $out = [count($rows) . " asset(s) with a warranty or lease ending in $span:"];
    foreach ($rows as $r) {
        $ends = array_filter([$r['warranty_due'] ? 'warranty ends ' . $d($r['warranty_expiry']) : null, $r['lease_due'] ? 'LEASE ends ' . $d($r['lease_expiry']) . ' (to hand back)' : null]);
        $out[] = sprintf('- %s%s [%s] - %s; %s', $r['hostname'] ?: '(no hostname)', $r['asset_tag'] ? ' tag ' . $r['asset_tag'] : '', $r['type'] ?: '?', implode(', ', $ends), $r['holder'] ? 'held by ' . $r['holder'] : 'not assigned');
    }
    return implode("\n", $out);
}

/**
 * MCP tool: morning checks over a period (MorningChecksService::historyFor).
 *
 * @param array $args  days (1-90, default 7), check (part of a name) - untrusted
 */
function mcpToolMorningCheckHistory(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/morning_checks.php';
    $h = MorningChecksService::historyFor($conn, (int)($args['days'] ?? 7), (string)($args['check'] ?? ''));
    $span = 'the last ' . $h['days'] . ' day' . ($h['days'] === 1 ? '' : 's');
    if (!$h['checks']) return trim((string)($args['check'] ?? '')) !== '' ? 'No active morning check has that in its name.' : 'There are no active morning checks.';
    $bad = array_filter($h['checks'], fn($c) => $c['not_clear'] > 0);
    $out = [count($h['checks']) . " check(s) over $span; " . count($bad) . (count($bad) === 1 ? ' was' : ' were') . ' not ' . ($h['clear'] ?: 'clear') . ' at least once.'];
    require_once __DIR__ . '/../ai_untrusted.php';
    foreach ($h['checks'] as $c) {
        if (!$c['recorded']) { $out[] = '- ' . $c['name'] . ': nothing recorded'; continue; }
        $counts = implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($c['by_status']), $c['by_status']));
        $line = sprintf('- %s: %s (recorded on %d day%s)', $c['name'], $counts, $c['recorded'], $c['recorded'] === 1 ? '' : 's');
        if ($c['last_not_clear']) $line .= '; last not clear ' . date('j M', strtotime($c['last_not_clear']['date'])) . ' (' . $c['last_not_clear']['status'] . ')';
        $out[] = $line;
        if ($c['last_not_clear'] && $c['last_not_clear']['notes'] !== '') $out[] = aiUntrustedWrap(mb_substr($c['last_not_clear']['notes'], 0, 300), 'check');
    }
    return implode("\n", $out);
}

/**
 * MCP tool: Service Status over a period (ServiceUptime::historyAll - the page's own figures).
 *
 * @param array $args  days (1-365, default 30), service (part of a name) - untrusted
 */
function mcpToolStatusHistory(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/service_uptime.php';
    $days = max(1, min(365, (int)($args['days'] ?? 30)));
    $rows = ServiceUptime::historyAll($conn, $days, (string)($args['service'] ?? ''));
    if (!$rows) return trim((string)($args['service'] ?? '')) !== '' ? 'No active service has that in its name.' : 'There are no services on Service Status.';
    $out = ["Service history over the last $days day" . ($days === 1 ? '' : 's') . ':'];
    foreach ($rows as $s) {
        $sum = $s['summary'];
        $out[] = sprintf('- %s: %s%% up%s, %d incident(s)', $s['name'], rtrim(rtrim(number_format($sum['uptime_percent'], 3), '0'), '.'),
            $sum['downtime_seconds'] ? ', down ' . ServiceUptime::humanDuration((int)$sum['downtime_seconds']) : '', count($s['incidents']));
        foreach (array_slice($s['incidents'], 0, 5) as $i) {
            $out[] = sprintf('    %s "%s" - %s, %s%s', date('j M', strtotime($i['started'] . ' UTC')), $i['title'], $i['impact'],
                $i['ongoing'] ? 'still going' : 'lasted ' . ServiceUptime::humanDuration((int)$i['seconds']), $i['counts'] ? '' : ' (not counted as downtime)');
        }
        if (count($s['incidents']) > 5) $out[] = '    and ' . (count($s['incidents']) - 5) . ' more';
    }
    return implode("\n", $out);
}

/**
 * MCP tool: one configuration item and its neighbours (CmdbService::findObjectsFor + objectSummaryFor).
 *
 * @param array $args  ci (a name or part of one) - untrusted
 */
function mcpToolCiSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/cmdb.php';
    $companies = readerCompanyScope($conn, $analystId, $apiKey['company_scope'] ?? null);
    $ask = trim((string)($args['ci'] ?? ''));
    if ($ask === '') return 'Which configuration item? Give its name.';
    $found = CmdbService::findObjectsFor($conn, $companies, $ask);
    if (!$found) return "No configuration item you can see has \"$ask\" in its name.";
    $exact = array_values(array_filter($found, fn($f) => mb_strtolower($f['name']) === mb_strtolower($ask)));
    if (count($exact) === 1) $found = $exact;
    if (count($found) > 1) {
        $out = [count($found) . " configuration items match \"$ask\" - which one?"];
        foreach ($found as $f) $out[] = '- ' . $f['name'] . ' (' . ($f['class_name'] ?: 'no class') . ')';
        return implode("\n", $out);
    }
    $o = CmdbService::objectSummaryFor($conn, $companies, (int)$found[0]['id']);
    if (!$o) return "No configuration item you can see has \"$ask\" in its name.";
    $out = [sprintf('%s - %s, %s.', $o['name'], $o['class_name'] ?: 'no class', $o['state'])];
    $facts = array_filter([$o['company'] ? 'Company ' . $o['company'] : null, $o['parent'] ? 'Part of ' . $o['parent'] : null, $o['asset'] ? 'Linked asset ' . $o['asset'] : null]);
    if ($facts) $out[] = implode('. ', $facts) . '.';
    if ($o['relationships']) {
        $out[] = 'Relationships:';
        foreach ($o['relationships'] as $r) $out[] = '- ' . $r['verb'] . ' ' . $r['other'] . ($r['impact'] ? ' (' . $r['impact'] . ')' : '');
    } else {
        $out[] = 'No relationships recorded' . ($o['hidden_relationships'] ? '' : '.');
    }
    if ($o['hidden_relationships']) $out[] = 'And ' . $o['hidden_relationships'] . ' relationship(s) with CIs in companies you cannot see.';
    return implode("\n", $out);
}

/**
 * MCP tool: domains and certificates ending soon (DomainsService::expiringFor).
 *
 * @param array $args  days (1-366, default 30) - untrusted
 */
function mcpToolExpiringSoon(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/domains.php';
    $days = max(1, min(366, (int)($args['days'] ?? 30)));
    $rows = DomainsService::expiringFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $days);
    $span = "the next $days day" . ($days === 1 ? '' : 's');
    if (!$rows) return "No domain registration or certificate ends in $span (or ended in the last 30 days).";
    $what = ['registration' => 'registration', 'certificate' => 'certificate', 'manual_certificate' => 'certificate (recorded by hand)'];
    $out = [count($rows) . " ending in $span or recently ended:"];
    foreach ($rows as $r) {
        $when = $r['days_left'] < 0 ? 'ENDED ' . date('j M Y', strtotime($r['expires'])) . ' (' . -$r['days_left'] . ' days ago)'
              : 'ends ' . date('j M Y', strtotime($r['expires'])) . ($r['days_left'] === 0 ? ' (today)' : ' (in ' . $r['days_left'] . ' days)');
        $extra = array_filter([
            $r['kind'] === 'registration' ? ($r['renewal_mode'] === 'auto' ? 'auto-renews - check the payment card' : ($r['renewal_mode'] === 'manual' ? 'renewed by hand' : 'renewal not known')) : null,
            $r['detail'] ? ($r['kind'] === 'registration' ? 'registrar ' : ($r['kind'] === 'certificate' ? 'issuer ' : 'for ')) . $r['detail'] : null,
            $r['owner'] ? 'owner ' . $r['owner'] : null,
        ]);
        $out[] = sprintf('- %s %s %s%s', $r['domain'], $what[$r['kind']], $when, $extra ? '; ' . implode('; ', $extra) : '');
    }
    return implode("\n", $out);
}

/**
 * MCP tool: Watchtower's red and amber lines now (wtAlertsNow).
 *
 * @param array $args  whose (all|mine|team) - untrusted
 */
function mcpToolAlertsNow(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../watchtower_extension_cards.php';
    $whose = in_array($args['whose'] ?? '', ['mine', 'team'], true) ? $args['whose'] : 'all';
    $rows = wtAlertsNow($conn, $analystId, $whose);
    if (!$rows) return 'Nothing is red or amber on Watchtower' . ($whose === 'all' ? '' : " for $whose") . ' right now.';
    $out = [count($rows) . ' thing(s) red or amber on Watchtower' . ($whose === 'all' ? '' : " ($whose)") . ':'];
    foreach ($rows as $r) $out[] = '- ' . strtoupper($r['tone']) . ' ' . $r['card'] . ': ' . $r['text'];
    return implode("\n", $out);
}

/**
 * MCP tool: failed and aborted workflow runs (WorkflowRunsService::failuresFor).
 *
 * @param array $args  days (1-30, default 1) - untrusted
 */
function mcpToolWorkflowFailures(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/workflow_runs.php';
    require_once __DIR__ . '/../ai_untrusted.php';
    $days = max(1, min(30, (int)($args['days'] ?? 1)));
    $rows = WorkflowRunsService::failuresFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], $days);
    $span = $days === 1 ? 'the last 24 hours' : "the last $days days";
    if (!$rows) return "No workflow run failed or was aborted in $span.";
    $out = [count($rows) . " workflow(s) with failed or aborted runs in $span:"];
    foreach ($rows as $r) {
        $n = array_filter([$r['failed'] ? $r['failed'] . ' failed' : null, $r['aborted'] ? $r['aborted'] . ' aborted' : null]);
        $out[] = sprintf('- "%s" (%s) - %s, last %s%s', $r['workflow'], $r['trigger_event'], implode(', ', $n),
            date('j M H:i', strtotime($r['last_at'] . ' UTC')), $r['workflow_id'] === null ? '; the workflow has since been deleted' : ($r['is_active'] === false ? '; now switched off' : ''));
        // An error message can quote the record it was working on - a name, an address, a
        // subject - so it is cleaned and fenced like any other outsider text.
        if (trim((string)$r['last_error']) !== '') $out[] = aiUntrustedWrap(mb_substr(trim((string)$r['last_error']), 0, 400), 'workflow run');
    }
    return implode("\n", $out);
}

/**
 * MCP tool: the Report Packs this person can open (rpListPacks - the Reporting list's own read).
 *
 * @param array $args  search (words in the name or description) - untrusted
 */
function mcpToolReportPacks(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../report_packs/access.php';
    $packs = rpListPacks($conn, $analystId);
    $q = mb_strtolower(trim((string)($args['search'] ?? '')));
    if ($q !== '') $packs = array_values(array_filter($packs, fn($p) => str_contains(mb_strtolower($p['name'] . ' ' . ($p['description'] ?? '')), $q)));
    if (!$packs) return $q !== '' ? "No Report Pack you can open mentions \"$q\"." : 'You cannot open any Report Packs yet - make one in Reporting, or ask someone to share theirs.';
    $role = ['owner' => 'yours', 'edit' => 'shared with you to edit', 'view' => 'shared with you to view'];
    $out = [count($packs) . ' Report Pack(s) you can open' . ($q !== '' ? " mentioning \"$q\"" : '') . ':'];
    foreach (array_slice($packs, 0, 30) as $p) {
        $out[] = sprintf('- "%s"%s - %s%s, changed %s', $p['name'], $p['description'] ? ' (' . mb_substr($p['description'], 0, 150) . ')' : '',
            $role[$p['role']] ?? $p['role'], $p['role'] !== 'owner' && $p['owner_name'] ? ' by ' . $p['owner_name'] : '', date('j M Y', strtotime($p['updated'])));
    }
    if (count($packs) > 30) $out[] = 'and ' . (count($packs) - 30) . ' more - search to narrow it.';
    $out[] = 'Each pack\'s figures are worked out when it is opened in Reporting, with the reader\'s own access; FreeITSM keeps no run history for packs.';
    return implode("\n", $out);
}

/**
 * MCP tool: training due or overdue (lmsTrainingDueFor / lmsTeamTrainingDueFor).
 *
 * @param array $args  whose (mine|team), days (1-365, default 30) - untrusted
 */
function mcpToolTrainingDue(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../lms_access.php';
    $days = max(1, min(365, (int)($args['days'] ?? 30)));
    $span = "the next $days day" . ($days === 1 ? '' : 's');
    $d = fn($v) => date('j M Y', strtotime($v));
    if (($args['whose'] ?? 'mine') === 'team') {
        $rows = lmsTeamTrainingDueFor($conn, $analystId, $days);
        if ($rows === null) return 'Only someone who manages the LMS can see other people\'s training. Ask about your own instead.';
        if (!$rows) return "Nobody in your teams has training overdue or due in $span.";
        $out = [count($rows) . " course(s) overdue or due in $span across your teams:"];
        foreach ($rows as $r) $out[] = sprintf('- %s: "%s" - %s %s (%s)', $r['analyst'], $r['course'], $r['is_overdue'] ? 'OVERDUE since' : 'due', $d($r['deadline']), str_replace('_', ' ', $r['status']));
        return implode("\n", $out);
    }
    $rows = lmsTrainingDueFor($conn, $analystId, $days);
    if (!$rows) return "You have no training overdue or due in $span.";
    $out = [count($rows) . " course(s) for you, overdue or due in $span:"];
    foreach ($rows as $r) {
        $where = !empty($r['lesson_count']) ? ', lesson ' . (int)$r['lesson_position'] . ' of ' . (int)$r['lesson_count'] : '';
        $out[] = sprintf('- "%s" - %s %s (%s%s)', $r['title'], $r['is_overdue'] ? 'OVERDUE since' : 'due', $d($r['deadline']), str_replace('_', ' ', $r['status']), $where);
    }
    return implode("\n", $out);
}

/**
 * MCP tool: find files and folders by name (filesFindByName - the Files search box's search).
 * Audited like the search box, marked as asked through an AI tool.
 *
 * @param array $args  name - untrusted
 */
function mcpToolFindFile(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../files/search.php';
    require_once __DIR__ . '/../files/audit.php';
    $q = trim((string)($args['name'] ?? ''));
    if (mb_strlen($q) < 2 && strpbrk($q, '*?') === false) return 'Give at least two letters of the name, or a pattern like *.pdf.';
    $found = filesFindByName($conn, $analystId, $q, 20, 30);
    if (FilesAcl::levels($conn, $analystId)) {
        filesAudit($conn, $analystId, 'search', ['path' => '(Search)'], ['q' => mb_substr($q, 0, 200), 'found' => count($found['folders']) + count($found['items']), 'via' => 'ai_tool']);
    }
    if (!$found['folders'] && !$found['items']) return "Nothing in Files that you can see is named like \"$q\". (Only names are searched, not what is inside the files.)";
    $out = [];
    if ($found['folders']) {
        $out[] = count($found['folders']) . ' folder(s):';
        foreach ($found['folders'] as $f) $out[] = '- ' . $f['path'];
    }
    if ($found['items']) {
        $out[] = count($found['items']) . ' file(s)' . (count($found['items']) >= 30 ? ' (the first 30 - be more specific)' : '') . ':';
        foreach ($found['items'] as $i) {
            $size = $i['size'] >= 1048576 ? round($i['size'] / 1048576, 1) . ' MB' : max(1, (int)round($i['size'] / 1024)) . ' KB';
            $out[] = sprintf('- %s - in %s, %s, changed %s', $i['name'], $i['path'], $size, date('j M Y', strtotime($i['modified'])));
        }
    }
    return implode("\n", $out);
}

/**
 * MCP tool: search the Engineering wiki (ewSearch - the System page's own search). The tool is
 * offered only to administrators ('available'); the handler checks again.
 *
 * @param array $args  words - untrusted
 */
function mcpToolSearchWiki(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    if (!analystIsAdmin($conn, $analystId)) return 'The Engineering wiki is for administrators only.';
    require_once __DIR__ . '/../engineering_wiki/store.php';
    $q = trim((string)($args['words'] ?? ''));
    if (mb_strlen($q) < 2) return 'Give a word or two to look for.';
    $hits = ewSearch($q, 10);
    if (!$hits) return "No Engineering wiki page has all of \"$q\". (Has System -> Engineering wiki been scanned on this install?)";
    $out = [count($hits) . " Engineering wiki page(s) with \"$q\":"];
    foreach ($hits as $h) $out[] = '- ' . $h['title'] . ' (' . $h['page'] . ')' . ($h['snippet'] !== '' ? ' - "' . $h['snippet'] . '"' : '');
    $out[] = 'Open them on System -> Engineering wiki.';
    return implode("\n", $out);
}

/**
 * MCP tool: which network diagrams and process maps show something (DiagramSearch). Each half
 * only for someone with that module.
 *
 * @param array $args  words - untrusted
 */
function mcpToolFindDiagram(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/diagram_search.php';
    $q = trim((string)($args['words'] ?? ''));
    if (mb_strlen($q) < 2) return 'Give a name or a few words to look for.';
    $out = [];
    $looked = [];
    if (analystCanAccessModule($conn, $analystId, 'network-mapper')) {
        $looked[] = 'network diagrams';
        $rows = DiagramSearch::networkDiagrams($conn, $q);
        if ($rows) {
            $out[] = count($rows) . ' network diagram(s):';
            foreach ($rows as $r) $out[] = '- "' . $r['title'] . '"' . ($r['version_label'] ? ' (' . $r['version_label'] . ')' : '') . ($r['matched'] ? ' - shows ' . implode(', ', $r['matched']) : ' - by its title or description');
        }
    }
    if (analystCanAccessModule($conn, $analystId, 'process-mapper')) {
        $looked[] = 'process maps';
        $rows = DiagramSearch::processMaps($conn, $q);
        if ($rows) {
            $out[] = count($rows) . ' process map(s):';
            foreach ($rows as $r) $out[] = '- "' . $r['title'] . '"' . ($r['matched'] ? ' - steps: ' . implode(', ', $r['matched']) : ' - by its title or description');
        }
    }
    if (!$looked) return 'You do not have the Network Mapper or the Process Mapper.';
    return $out ? implode("\n", $out) : 'No ' . implode(' or ', $looked) . " mention \"$q\".";
}

/**
 * MCP tool: one Knowledge article, as plain text a model can walk someone through - headings on
 * their own lines, list items as "1." / "-" lines. Only an article this key / person may read
 * (KnowledgeViewer::forApiKey, live: published and not archived) - the same rule as
 * search_knowledge. By number, or failing that the best title match from the Knowledge search.
 *
 * Not fenced as untrusted: articles are written and published by the service desk. Talk and
 * MCP are read-only either way.
 */
function mcpToolReadArticle(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../knowledge/visibility.php';
    $ref = trim((string)($args['article'] ?? ''));
    if ($ref === '') return 'Which article? Give its number or words from its title.';
    $viewer = KnowledgeViewer::forApiKey($conn, $apiKey);
    $id = 0;
    if (preg_match('/^#?(\d+)$/', $ref, $m)) {
        $id = (int)$m[1];
    } else {
        // Words from the title: the Knowledge search's best match.
        $found = mcpToolSearchKnowledge($conn, ['query' => $ref], $analystId, $apiKey);
        if (preg_match('/^- #(\d+) /m', $found, $m)) $id = (int)$m[1];
    }
    if ($id <= 0 || !knowledgeCanRead($conn, $viewer, $id, ['lifecycle' => 'live'])) {
        return "I can't find article $ref among the published articles you can read.";
    }
    $st = $conn->prepare('SELECT a.id, a.title, a.body, a.modified_datetime, f.name AS folder FROM knowledge_articles a LEFT JOIN knowledge_folders f ON f.id = a.folder_id WHERE a.id = ?');
    $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return "I can't find article $ref.";
    return sprintf("Article #%d \"%s\"%s, last changed %s ago:\n%s", $a['id'], $a['title'], $a['folder'] ? ' (folder ' . $a['folder'] . ')' : '',
        mcpAgo($a['modified_datetime']), mcpArticleText((string)$a['body']));
}

/** An article's HTML as plain lines: headings, numbered and bulleted steps, paragraphs. Capped. */
function mcpArticleText(string $html): string
{
    $html = preg_replace('~<(script|style)\b.*?</\1>~is', '', $html);
    // Number the items of each ordered list, so "step 3" means something when spoken.
    $html = preg_replace_callback('~<ol\b[^>]*>(.*?)</ol>~is', function ($m) {
        $i = 0;
        return "\n" . preg_replace_callback('~<li\b[^>]*>~i', function () use (&$i) { return "\n" . (++$i) . '. '; }, $m[1]) . "\n";
    }, $html);
    $html = preg_replace('~<li\b[^>]*>~i', "\n- ", $html);
    $html = preg_replace('~<h[1-6]\b[^>]*>~i', "\n\n## ", $html);
    $html = preg_replace('~</(p|div|h[1-6]|li|tr|pre|blockquote)>|<br\s*/?>~i', "\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/u', ' ', $text);
    $text = trim(preg_replace('/\n\s*\n\s*\n+/u', "\n\n", preg_replace('/ *\n */u', "\n", $text)));
    return mb_strlen($text) > 6000 ? mb_substr($text, 0, 6000) . "\n[... the rest is in the article]" : $text;
}

// ── Tasks (MCP expansion Wave 1) ──────────────────────────────────────────────
// TRAP: no SQL here. The reading is TasksService::listFor() / summaryFor(), shared
// with the Tasks screens, and the reader carries the key's narrowed companies - so
// the tool, the board and the REST API cannot disagree about who sees a task.

/** The reader a task tool asks as: the key's analyst, narrowed to the key's companies. */
function mcpTaskReader(int $analystId, array $apiKey): array
{
    require_once __DIR__ . '/../services/tasks.php';
    return ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null];
}

/** One task as a line: "#512 Renew the SSL certificate - In progress, High, due 8 Dec (2 days overdue), Jane Smith". */
function mcpTaskLine(array $t, bool $withAssignee = false): string
{
    $bits = [$t['status'] ?? 'No status'];
    if (!empty($t['priority'])) $bits[] = $t['priority'];
    if (!empty($t['due_date'])) {
        $days = (int)floor((strtotime($t['due_date']) - strtotime(gmdate('Y-m-d'))) / 86400);
        $when = 'due ' . date('j M', strtotime($t['due_date']));
        if ($days < 0) $when .= ' (' . (-$days) . ' day' . ($days === -1 ? '' : 's') . ' overdue)';
        elseif ($days === 0) $when .= ' (today)';
        $bits[] = $when;
    }
    if ($withAssignee) $bits[] = $t['assignee'] ?: ($t['team'] ? 'team ' . $t['team'] : 'unassigned');
    $parent = !empty($t['parent_title']) ? ' (subtask of "' . $t['parent_title'] . '")' : '';
    return '#' . (int)$t['id'] . ' ' . $t['title'] . $parent . ' - ' . implode(', ', $bits);
}

function mcpToolMyTasks(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $reader = mcpTaskReader($analystId, $apiKey);
    $limit  = max(1, min(30, (int)($args['limit'] ?? 10)));
    $mine   = TasksService::listFor($conn, $reader, ['who' => 'mine', 'limit' => $limit]);
    $out    = [$mine['total']
        ? 'You have ' . $mine['total'] . ' open task' . ($mine['total'] === 1 ? '' : 's') . ($mine['total'] > count($mine['tasks']) ? ' (the first ' . count($mine['tasks']) . ' below)' : '') . ':'
        : 'You have no open tasks assigned to you.'];
    foreach ($mine['tasks'] as $t) $out[] = '- ' . mcpTaskLine($t);
    if (!empty($args['include_team'])) {
        $team = TasksService::listFor($conn, $reader, ['who' => 'team', 'limit' => $limit]);
        $out[] = '';
        $out[] = $team['total'] ? 'Your teams have ' . $team['total'] . ' open task' . ($team['total'] === 1 ? '' : 's') . ':' : 'Your teams have no open tasks.';
        foreach ($team['tasks'] as $t) $out[] = '- ' . mcpTaskLine($t, true);
    }
    return implode("\n", $out);
}

function mcpToolTasksDue(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $who  = in_array($args['who'] ?? 'mine', ['mine', 'team', 'any'], true) ? ($args['who'] ?? 'mine') : 'mine';
    $days = max(0, min(90, (int)($args['days'] ?? 7)));
    $res  = TasksService::listFor($conn, mcpTaskReader($analystId, $apiKey), ['who' => $who, 'days' => $days, 'limit' => 30]);
    $whose = ['mine' => 'your', 'team' => 'your teams\'', 'any' => 'the'][$who];
    if (!$res['total']) return 'None of ' . $whose . ' open tasks are overdue or due ' . ($days === 0 ? 'today' : 'in the next ' . $days . ' day' . ($days === 1 ? '' : 's')) . '.';
    $overdue = count(array_filter($res['tasks'], fn($t) => $t['due_date'] < gmdate('Y-m-d')));
    $out = [ucfirst($whose) . ' tasks overdue or due ' . ($days === 0 ? 'today' : 'within ' . $days . ' day' . ($days === 1 ? '' : 's')) . ': ' . $res['total']
            . ($overdue ? ' (' . $overdue . ($res['total'] > count($res['tasks']) ? '+' : '') . ' overdue)' : '')
            . ($res['total'] > count($res['tasks']) ? ' - the first ' . count($res['tasks']) . ' below.' : '.')];
    foreach ($res['tasks'] as $t) $out[] = '- ' . mcpTaskLine($t, $who !== 'mine');
    return implode("\n", $out);
}

function mcpToolTaskSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $id = (int)($args['task'] ?? 0);
    if ($id <= 0) return 'Which task? Give its number.';
    $t = TasksService::summaryFor($conn, mcpTaskReader($analystId, $apiKey), $id);
    if (!$t) return 'There is no task #' . $id . ' that you can see.';
    $out = [mcpTaskLine($t, true)];
    if (!empty($t['start_date'])) $out[] = 'Starts ' . date('j M Y', strtotime($t['start_date'])) . '.';
    if (!empty($t['project'])) $out[] = 'Project: ' . $t['project']['name'] . (!empty($t['project']['stage']) ? ', stage ' . $t['project']['stage'] : '') . '.';
    if (!empty($t['ticket_id'])) $out[] = 'Linked to ticket ' . ($t['ticket_number'] ?: ('id ' . (int)$t['ticket_id'])) . '.';
    if ($t['description_text'] !== '') {
        // Task text can be copied from a form a customer filled in: cleaned and fenced
        // as outsider text, like ticket text (includes/ai_untrusted.php).
        require_once __DIR__ . '/../ai_untrusted.php';
        $out[] = '';
        $out[] = 'Description:';
        $out[] = aiUntrustedWrap(mb_substr($t['description_text'], 0, 1500), 'task');
    }
    if ($t['subtasks']) {
        $done = count(array_filter($t['subtasks'], fn($s) => !empty($s['done'])));
        $out[] = '';
        $out[] = 'Subtasks: ' . $done . ' of ' . count($t['subtasks']) . ' done.';
        foreach ($t['subtasks'] as $s) $out[] = '- ' . (!empty($s['done']) ? '[done] ' : '[open] ') . '#' . (int)$s['id'] . ' ' . $s['title'] . (!empty($s['assignee']) ? ' (' . $s['assignee'] . ')' : '');
    }
    if ($t['collaborators']) {
        $out[] = '';
        $out[] = 'Collaborators: ' . implode(', ', array_map(fn($c) => $c['name'] . ($c['done'] ? ' (done)' : ''), $t['collaborators'])) . '.';
    }
    if ($t['history']) {
        $out[] = '';
        $out[] = 'Latest history:';
        foreach ($t['history'] as $h) {
            $change = ($h['from'] !== null || $h['to'] !== null) ? ': ' . ($h['from'] ?? '-') . ' -> ' . ($h['to'] ?? '-') : '';
            $out[] = '- ' . ($h['at'] ? date('j M H:i', strtotime($h['at'])) : '') . ' ' . str_replace('_', ' ', (string)$h['type']) . $change . (!empty($h['who']) ? ' (' . $h['who'] . ')' : '');
        }
    }
    return implode("\n", $out);
}

// ── People (MCP expansion Wave 1) ─────────────────────────────────────────────
// TRAP: no SQL here either. The person is found with the People page's own search
// (peopleListRows) and read with its own personDetail() - the same two gates as the
// page: each section only for a module the analyst may open, each by its module's
// company rule (and tickets by department too). This only turns it into words.

/** A section's first few rows as "a, b, c (and N more)". */
function mcpPeopleList(array $section, callable $label, int $max = 5): string
{
    $rows = array_slice($section['rows'] ?? [], 0, $max);
    $names = array_values(array_filter(array_map($label, $rows), fn($x) => $x !== ''));
    $more = (int)($section['total'] ?? count($section['rows'] ?? [])) - count($rows);
    return implode('; ', $names) . ($more > 0 ? " (and $more more)" : '');
}

function mcpToolPersonSummary(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../people.php';
    $q = trim((string)($args['person'] ?? ''));
    if ($q === '') return 'Who? Give a name, an email address, a username or an employee ID.';

    $found = peopleListRows($conn, $analystId, ['q' => $q, 'status' => 'all'], 6);
    if (!$found) return 'I can\'t find anyone matching "' . $q . '" that you can see.';
    if (count($found) > 1) {
        $exact = array_values(array_filter($found, fn($p) => strcasecmp((string)($p['email'] ?? ''), $q) === 0 || strcasecmp((string)$p['name'], $q) === 0));
        if (count($exact) !== 1) {
            $out = ['More than one person matches "' . $q . '" - which one?'];
            foreach (array_slice($found, 0, 5) as $p) $out[] = '- ' . $p['name'] . ($p['job_title'] ?? '' ? ', ' . $p['job_title'] : '') . (!empty($p['company']) ? ' (' . $p['company'] . ')' : '') . (empty($p['is_active']) ? ' - has left' : '');
            return implode("\n", $out);
        }
        $found = $exact;
    }
    $d = personDetail($conn, $analystId, (int)$found[0]['id']);
    if (!$d) return 'I can\'t find anyone matching "' . $q . '" that you can see.';
    $p = $d['person']; $s = $d['sections'];

    $line = $p['name'];
    $role = array_filter([$p['job_title'], $p['department'] ? 'in ' . $p['department'] : null]);
    if ($role) $line .= ' - ' . implode(' ', $role);
    if (!empty($p['company'])) $line .= ', ' . $p['company'];
    $out = [$line . ($p['is_active'] ? '.' : '. Has left (deactivated).')];
    $contact = array_filter(['email ' . ($p['email'] ?? '') => !empty($p['email']), 'phone ' . ($p['phone'] ?? '') => !empty($p['phone']), 'mobile ' . ($p['mobile'] ?? '') => !empty($p['mobile']), 'office ' . ($p['office'] ?? '') => !empty($p['office'])]);
    if ($contact) $out[] = ucfirst(implode(', ', array_keys($contact))) . '.';
    if (!empty($p['manager'])) $out[] = 'Manager: ' . $p['manager']['name'] . '.';
    if (!empty($p['reports'])) $out[] = count($p['reports']) . ' direct report' . (count($p['reports']) === 1 ? '' : 's') . ': ' . implode(', ', array_slice(array_column($p['reports'], 'name'), 0, 8)) . (count($p['reports']) > 8 ? ', ...' : '') . '.';

    if (isset($s['tickets'])) {
        // A confidential ticket's subject is not sent to an AI (Tickets -> Settings).
        require_once __DIR__ . '/../ticket_sensitivity.php';
        $open = array_values(array_filter($s['tickets']['rows'], fn($t) => empty($t['is_closed'])));
        $out[] = '';
        $out[] = 'Tickets: ' . (int)$s['tickets']['open'] . ' open of ' . (int)$s['tickets']['total'] . ($open ? ':' : '.');
        foreach (array_slice($open, 0, 5) as $t) {
            $subject = ticketAiAllowed($conn, (int)$t['id']) ? $t['subject'] : 'Confidential ticket';
            $out[] = '- ' . $t['number'] . ' "' . $subject . '" - ' . ($t['status'] ?? '') . ($t['analyst'] ? ', with ' . $t['analyst'] : '');
        }
    }
    $sections = [
        'assets'    => ['Assets',    fn($r) => trim($r['name'] . ($r['type'] ? ' (' . $r['type'] . ')' : ''))],
        'licences'  => ['Licences',  fn($r) => trim(($r['app'] ?? '') . (!empty($r['via_asset']) ? ' (through ' . $r['via_asset'] . ')' : ''))],
        'starters'  => ['Starters & leavers', fn($r) => trim(($r['kind'] ?? '') . ' ' . ($r['effective_date'] ?? '') . ' - ' . ($r['status'] ?? '') . (isset($r['steps_total']) ? ', ' . (int)$r['steps_done'] . ' of ' . (int)$r['steps_total'] . ' steps' : ''))],
        'courses'   => ['Courses',   fn($r) => trim(($r['title'] ?? '') . ' - ' . ($r['status'] ?? ''))],
        'projects'  => ['Projects',  fn($r) => trim(($r['name'] ?? '') . (!empty($r['role']) ? ' (' . $r['role'] . ')' : ''))],
        'contracts' => ['Contracts', fn($r) => trim(($r['title'] ?? '') . (!empty($r['end']) ? ', ends ' . $r['end'] : ''))],
        'forms'     => ['Requests',  fn($r) => trim(($r['form'] ?? '') . (!empty($r['approval']) ? ' - ' . $r['approval'] : ''))],
    ];
    foreach ($sections as $key => [$label, $fmt]) {
        if (!isset($s[$key])) continue;   // a module the reader may not open: absent, not "none"
        $n = (int)($s[$key]['total'] ?? count($s[$key]['rows'] ?? []));
        $out[] = $label . ': ' . ($n ? $n . ' - ' . mcpPeopleList($s[$key], $fmt) : 'none') . '.';
    }
    return implode("\n", $out);
}

// ── Software (MCP expansion Wave 1) ───────────────────────────────────────────
// No SQL here: SoftwareSeats::licenceStatus(), ::forLicence() and ::machinesFor() -
// the Software screens' own reads. Machines and seat holders follow the seat rule:
// every one COUNTED, only the reader's NAMED.

function mcpToolLicenceStatus(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/software_seats.php';
    $f = ['q' => (string)($args['app'] ?? ''), 'over_only' => !empty($args['over_only'])];
    if (isset($args['renewing_within'])) $f['renewing_within'] = (int)$args['renewing_within'];
    $rows = SoftwareSeats::licenceStatus($conn, $f);
    if (!$rows) return 'No active licences' . ($f['q'] !== '' ? ' for "' . $f['q'] . '"' : '') . (isset($f['renewing_within']) ? ' renewing within ' . (int)$f['renewing_within'] . ' days' : '') . ($f['over_only'] ? ' over their quantity' : '') . '.';
    $out = [count($rows) . ' licence' . (count($rows) === 1 ? '' : 's') . ':'];
    foreach (array_slice($rows, 0, 30) as $r) {
        $seats = $r['quantity'] === null ? 'no quantity recorded' : ($r['used'] === null ? (int)$r['quantity'] . ' seats' : (int)$r['used'] . ' of ' . (int)$r['quantity'] . ' seats used' . ($r['over'] ? ' - OVER by ' . ((int)$r['used'] - (int)$r['quantity']) : ', ' . ((int)$r['quantity'] - (int)$r['used']) . ' free'));
        $renew = $r['renewal_date'] ? ', renews ' . date('j M Y', strtotime($r['renewal_date'])) : '';
        $out[] = '- ' . $r['app'] . ($r['licence_type'] ? ' (' . $r['licence_type'] . ($r['licence_term'] ? ', ' . $r['licence_term'] : '') . ')' : '') . ': ' . $seats . $renew . '.';
    }
    if (count($rows) > 30) $out[] = '(and ' . (count($rows) - 30) . ' more)';
    return implode("\n", $out);
}

function mcpToolWhoUses(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/software_seats.php';
    $q = trim((string)($args['app'] ?? ''));
    $apps = SoftwareSeats::searchApps($conn, $q);
    if (!$apps) return 'I can\'t find an application matching "' . $q . '" in the software inventory.';
    if (count($apps) > 1) {
        $exact = array_values(array_filter($apps, fn($a) => strcasecmp($a['name'], $q) === 0));
        if (count($exact) !== 1) {
            return 'More than one application matches "' . $q . '" - which one?' . "\n- " . implode("\n- ", array_map(fn($a) => $a['name'] . ($a['publisher'] ? ' (' . $a['publisher'] . ')' : ''), array_slice($apps, 0, 8)));
        }
        $apps = $exact;
    }
    $app = $apps[0];
    $out = [$app['name'] . ($app['publisher'] ? ' (' . $app['publisher'] . ')' : '') . ':'];

    if (SoftwareSeats::ready($conn)) {
        $lic = $conn->prepare("SELECT id FROM software_licences WHERE app_id = ? AND status = 'Active' ORDER BY id");
        $lic->execute([$app['id']]);
        foreach ($lic->fetchAll(PDO::FETCH_COLUMN) as $licId) {
            $l = SoftwareSeats::forLicence($conn, $analystId, (int)$licId);
            $named = array_values(array_filter($l['seats'], fn($x) => $x['name'] !== null));
            $hidden = count($l['seats']) - count($named);
            $out[] = 'Licence seats' . ($l['licence']['licence_type'] ? ' (' . $l['licence']['licence_type'] . ')' : '') . ': ' . count($l['seats'])
                   . ($l['licence']['quantity'] !== null ? ' of ' . $l['licence']['quantity'] : '') . ($l['licence']['over'] ? ' - over the quantity' : '') . '.';
            foreach (array_slice($named, 0, 25) as $x) $out[] = '- ' . $x['name'] . ($x['kind'] === 'asset' ? ' (device)' : '');
            if (count($named) > 25) $out[] = '- (and ' . (count($named) - 25) . ' more)';
            if ($hidden) $out[] = '- and ' . $hidden . ' in companies you cannot see';
        }
    }

    $m = SoftwareSeats::machinesFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null], (int)$app['id'],
                                    trim((string)($args['version'] ?? '')) !== '' ? trim((string)$args['version']) : null);
    $hosts = array_values(array_unique(array_column($m['rows'], 'hostname')));
    $out[] = 'Installed on ' . (count($hosts) + $m['hidden']) . ' machine' . (count($hosts) + $m['hidden'] === 1 ? '' : 's') . (trim((string)($args['version'] ?? '')) !== '' ? ' at version ' . trim((string)$args['version']) : '') . (count($hosts) ? ':' : '.');
    $versions = [];
    foreach ($m['rows'] as $r) $versions[$r['hostname']] = $r['display_version'];
    foreach (array_slice($hosts, 0, 25) as $h) $out[] = '- ' . $h . ($versions[$h] ? ' (' . $versions[$h] . ')' : '');
    if (count($hosts) > 25) $out[] = '- (and ' . (count($hosts) - 25) . ' more)';
    if ($m['hidden']) $out[] = '- and ' . $m['hidden'] . ' in companies you cannot see';
    return implode("\n", $out);
}

// ── Starters & leavers (MCP expansion Wave 1) ─────────────────────────────────
// No SQL here: StartersService::listCasesFor() / canReadCase() / getCase(). A case is
// checked against the READER's companies before it is loaded (getCase() itself scopes by
// the session's active company, which an MCP or Talk call does not have).

/** "Starter Sam Jones (Acme), 8 Dec - 3 of 7 steps done, owner Pat". */
function mcpCaseLine(array $c): string
{
    $total = (int)($c['steps_total'] ?? 0);
    $date = $c['effective_date'] ? date('j M', strtotime($c['effective_date'])) : 'no date';
    $late = $c['effective_date'] && $c['effective_date'] < gmdate('Y-m-d') && ($c['status'] ?? '') === 'open' ? ' (date passed)' : '';
    return '#' . (int)$c['id'] . ' ' . ucfirst((string)$c['kind']) . ' ' . ($c['person_name'] ?: ($c['person_email'] ?: 'unnamed'))
         . (!empty($c['company_name']) ? ' (' . $c['company_name'] . ')' : '') . ', ' . $date . $late
         . ($total ? ' - ' . (int)($c['steps_done'] ?? 0) . ' of ' . $total . ' steps done' : ' - no steps yet')
         . (!empty($c['owner_name']) ? ', owner ' . $c['owner_name'] : '');
}

function mcpToolStartersUpcoming(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../starters/service.php';
    $days = max(0, min(90, (int)($args['days'] ?? 14)));
    $kind = in_array($args['kind'] ?? 'any', ['starter', 'mover', 'leaver'], true) ? $args['kind'] : null;
    $rows = StartersService::listCasesFor($conn, ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null],
                                          ['within_days' => $days] + ($kind ? ['kind' => $kind] : []));
    $what = $kind ? $kind . ($kind === 'mover' ? '' : '') . ' cases' : 'starter, mover or leaver cases';
    if (!$rows) return 'No open ' . $what . ' due in the next ' . $days . ' day' . ($days === 1 ? '' : 's') . '.';
    $out = [count($rows) . ' open ' . $what . ' due in the next ' . $days . ' day' . ($days === 1 ? '' : 's') . ' (or already past their date):'];
    foreach (array_slice($rows, 0, 30) as $c) $out[] = '- ' . mcpCaseLine($c);
    if (count($rows) > 30) $out[] = '(and ' . (count($rows) - 30) . ' more)';
    return implode("\n", $out);
}

function mcpToolCaseStatus(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../starters/service.php';
    $reader = ['analyst_id' => $analystId, 'company_scope' => $apiKey['company_scope'] ?? null];
    $q = trim((string)($args['case'] ?? ''));
    if ($q === '') return 'Which case? Give its number or the person\'s name.';
    $id = ctype_digit(ltrim($q, '#')) ? (int)ltrim($q, '#') : 0;
    if (!$id) {
        $found = StartersService::listCasesFor($conn, $reader, ['q' => $q]);
        if (!$found) $found = StartersService::listCasesFor($conn, $reader, ['q' => $q, 'status' => 'done']);
        if (!$found) return 'I can\'t find a case for "' . $q . '" that you can see.';
        if (count($found) > 1) return 'More than one case matches "' . $q . '" - which one?' . "\n- " . implode("\n- ", array_map('mcpCaseLine', array_slice($found, 0, 8)));
        $id = (int)$found[0]['id'];
    }
    if (!StartersService::canReadCase($conn, $reader, $id)) return 'There is no case #' . $id . ' that you can see.';
    // Visibility is settled above, by the reader's companies; the system context only loads.
    $c = StartersService::getCase($conn, ActorContext::system(), $id);
    $steps = $c['steps'] ?? [];
    $done = count(array_filter($steps, fn($x) => !empty($x['is_closed'])));
    $out = [mcpCaseLine(array_merge($c, ['steps_total' => count($steps), 'steps_done' => $done])) . '. Status: ' . $c['status'] . '.'];
    $open = array_values(array_filter($steps, fn($x) => empty($x['is_closed'])));
    if ($open) {
        $out[] = 'Outstanding steps:';
        foreach (array_slice($open, 0, 20) as $x) $out[] = '- ' . ($x['title'] ?? '') . (!empty($x['analyst_name']) ? ' (' . $x['analyst_name'] . ')' : (!empty($x['team_name']) ? ' (team ' . $x['team_name'] . ')' : '')) . (!empty($x['due_date']) ? ', due ' . date('j M', strtotime($x['due_date'])) : '');
    } elseif ($steps) {
        $out[] = 'Every step is done.';
    }
    $tickets = array_values(array_filter($c['tickets'] ?? [], fn($t) => empty($t['in_trash'])));
    if ($tickets) {
        $out[] = 'Tickets: ' . implode('; ', array_map(fn($t) => ($t['ticket_number'] ?? ('#' . $t['id'])) . (!empty($t['is_closed']) ? ' (closed)' : ' (open)'), array_slice($tickets, 0, 10))) . '.';
    }
    return implode("\n", $out);
}

// ── Forms / requests (MCP expansion Wave 1) ───────────────────────────────────
// No SQL here: catalogueApprovalsList() - 'mine' is the approvals inbox, 'one' the same
// work for one request. A request's answers are left out on purpose.

/** "#812 Laptop request from Sam Jones, 3 Dec - step 2 of 3 (Finance)". */
function mcpRequestLine(array $it): string
{
    $step = !empty($it['steps']) && ($it['steps']['total'] ?? 0) > 1
        ? ' - step ' . (int)$it['steps']['step_no'] . ' of ' . (int)$it['steps']['total'] . ($it['steps']['name'] !== '' ? ' (' . $it['steps']['name'] . ')' : '')
        : '';
    return '#' . (int)$it['id'] . ' ' . $it['form_title'] . ' from ' . ($it['requester_name'] ?: ($it['requester_username'] ?: 'someone'))
         . ', ' . date('j M', strtotime((string)$it['submitted_date'])) . $step . (!empty($it['price_label']) ? ', ' . $it['price_label'] : '');
}

function mcpToolRequestsWaiting(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../catalogue_approvals.php';
    $items = catalogueApprovalsList($conn, $analystId, 'mine')['items'] ?? [];
    if (!$items) return 'No requests are waiting for your approval.';
    $out = [count($items) . ' request' . (count($items) === 1 ? '' : 's') . ' waiting for your approval:'];
    foreach (array_slice($items, 0, 25) as $it) $out[] = '- ' . mcpRequestLine($it) . ($it['mode'] === 'team' ? ' - your team\'s vote' : '');
    if (count($items) > 25) $out[] = '(and ' . (count($items) - 25) . ' more)';
    return implode("\n", $out);
}

function mcpToolRequestStatus(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../catalogue_approvals.php';
    $id = (int)($args['request'] ?? 0);
    if ($id <= 0) return 'Which request? Give its number.';
    $it = (catalogueApprovalsList($conn, $analystId, 'one', $id)['items'] ?? [])[0] ?? null;
    if (!$it) return 'There is no request #' . $id . '.';
    $out = [mcpRequestLine($it) . '.'];
    $status = (string)$it['approval_status'];
    if ($status === 'pending') {
        $who = [];
        if (!empty($it['people']['names'])) $who = $it['people']['names'];
        elseif (!empty($it['progress']['waiting_on'])) {
            $in = implode(',', array_map('intval', $it['progress']['waiting_on']));
            $who = $conn->query("SELECT full_name FROM analysts WHERE id IN ($in) ORDER BY full_name")->fetchAll(PDO::FETCH_COLUMN);
        } elseif (!empty($it['approver_name'])) $who = [$it['approver_name']];
        $out[] = 'Waiting for approval' . ($who ? ' from ' . implode(', ', array_slice($who, 0, 8)) . (count($who) > 8 ? ' and others' : '') : '') . '.';
        if ($it['mode'] === 'team') $out[] = (int)$it['progress']['approvals'] . ' of ' . (int)$it['progress']['approvals_required'] . ' approvals so far.';
        if (!empty($it['progress']['stuck'])) $out[] = 'It is stuck: ' . ($it['progress']['stuck_reason'] ?: 'nobody can decide it') . '.';
    } elseif ($status === 'approved' || $status === 'rejected') {
        $by = $it['decided_by_name'] ?? ($it['decided_by_person'] ?? null);
        $out[] = ucfirst($status) . ($by ? ' by ' . $by : '') . (!empty($it['approval_decided_datetime']) ? ' on ' . date('j M Y', strtotime($it['approval_decided_datetime'])) : '') . '.'
               . (!empty($it['approval_comment']) ? ' Comment: "' . mb_substr((string)$it['approval_comment'], 0, 300) . '"' : '');
    } else {
        $out[] = 'Status: ' . ($status !== '' ? $status : 'no approval needed') . '.';
    }
    if (!empty($it['ticket_number'])) $out[] = 'It raised ticket ' . $it['ticket_number'] . '.';
    return implode("\n", $out);
}

/* ══════════════════════════════════════════════════════════════════════════
   BACKGROUND JOBS - Job logs, point 4 (Job-Logs-Design, 9 Dec 2026)
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * job_run: one run, digested in code (includes/job_run_digest.php) and fenced as outsider
 * text. By run number; by job (its latest run); or the run of the same job before a number.
 * Who may see job health is checked again here - the capability on the tool is the first
 * check, jobHealthMayView() (administrator, or the permission AND every company) the rule.
 *
 * @param array $args  run, job, before - untrusted
 */
function mcpToolJobRun(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../job_run_digest.php';
    if (!jobHealthMayView($conn, $analystId)) return 'You may not see background job health.';
    $run = (int)($args['run'] ?? 0);
    $before = (int)($args['before'] ?? 0);
    $job = trim((string)($args['job'] ?? ''));

    if ($before > 0) {
        $st = $conn->prepare("SELECT p.id FROM job_runs r JOIN job_runs p ON p.job_key = r.job_key AND p.id < r.id WHERE r.id = ? ORDER BY p.id DESC LIMIT 1");
        $st->execute([$before]);
        $run = (int)$st->fetchColumn();
        if (!$run) return "Run #$before has no earlier run of the same job (or there is no run #$before).";
    } elseif ($run <= 0 && $job !== '') {
        $key = null;
        $all = jobRegistryAll($conn);
        if (isset($all[$job])) $key = $job;
        else {
            foreach ($all as $k => $def) {
                if (mb_stripos(jobHealthName($def), $job) !== false || stripos($k, str_replace(' ', '_', $job)) !== false) { $key = $k; break; }
            }
        }
        if ($key === null) return "No background job is called \"$job\". Jobs: " . implode(', ', array_map(fn($k, $d) => jobHealthName($d) . " ($k)", array_keys($all), $all)) . '.';
        $st = $conn->prepare("SELECT id FROM job_runs WHERE job_key = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$key]);
        $run = (int)$st->fetchColumn();
        if (!$run) return 'That job has no runs recorded yet.';
    }
    if ($run <= 0) return 'Which run? Give its number, or the job.';
    $d = jobRunDigest($conn, $run);
    if (!$d) return "There is no run #$run.";
    return jobRunDigestForAi($d);
}

/* ══════════════════════════════════════════════════════════════════════════
   LOGISTICS (#554) - read only, through LogisticsService. The reader is a
   non-ui ActorContext carrying the key's company scope, so the service reads
   every company the reader may see, narrowed by the key (companyWhere()).
   ══════════════════════════════════════════════════════════════════════════ */

function mcpLogisticsReader(int $analystId, array $apiKey): ActorContext
{
    require_once __DIR__ . '/../services/logistics.php';
    return new ActorContext($analystId, $apiKey['company_scope'] ?? null, 'api', 'en', (string)($apiKey['analyst_name'] ?? ''));
}

/** One end of a shipment in words: a Location's path, a person's name, an address's first line. */
function mcpShipmentEnd(?array $e): string
{
    if (!$e || empty($e['type'])) return '(not set)';
    $label = trim((string)($e['label'] ?? ''));
    if ($e['type'] === 'address') $label = trim(strtok($label, "\n") ?: '');
    return $label !== '' ? $label : '(' . $e['type'] . ' not set)';
}

/** One shipment as a line of text. */
function mcpShipmentLine(array $s): string
{
    $courier = trim(implode(' - ', array_filter([$s['supplier_name'] ?? '', $s['service_name'] ?? ''])));
    $bits = [
        $s['reference'] . ($s['title'] ? ' "' . $s['title'] . '"' : ''),
        ucfirst($s['direction']) . ($s['purpose_name'] ? ' (' . $s['purpose_name'] . ')' : ''),
        mcpShipmentEnd($s['from']) . ' -> ' . mcpShipmentEnd($s['to']),
        $s['state_name'] ?: 'Draft',
    ];
    if ($courier !== '') $bits[] = $courier;
    if ($s['tracking_ref']) $bits[] = 'tracking ' . $s['tracking_ref'] . ($s['tracking_url'] ? ' (' . $s['tracking_url'] . ')' : '');
    $bits[] = $s['asset_count'] . ' asset' . ($s['asset_count'] === 1 ? '' : 's');
    if ($s['dispatched_date']) $bits[] = 'dispatched ' . date('j M Y', strtotime($s['dispatched_date']));
    if ($s['expected_date'] && !in_array($s['meaning'], ['delivered', 'received', 'closed', 'cancelled'], true)) $bits[] = 'expected ' . date('j M Y', strtotime($s['expected_date']));
    return '- ' . implode(', ', $bits);
}

/**
 * MCP tool: find shipments.
 *
 * @param array $args  q, filter, direction, limit - untrusted, each checked here
 */
function mcpToolSearchShipments(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpLogisticsReader($analystId, $apiKey);
    if (!LogisticsService::ready($conn)) return 'Logistics is not set up on this install yet.';
    $f = [];
    if (isset($args['q']) && is_string($args['q']) && trim($args['q']) !== '') $f['q'] = mb_substr(trim($args['q']), 0, 200);
    if (in_array($args['direction'] ?? '', LogisticsService::DIRECTIONS, true)) $f['direction'] = $args['direction'];
    $filter = (string)($args['filter'] ?? 'open');
    if (in_array($filter, LogisticsService::TILES, true)) $f['tile'] = $filter;
    elseif ($filter !== 'all') $f['tile'] = $filter = 'open';
    $rows = LogisticsService::listShipments($conn, $ctx, $f);
    $limit = max(1, min(50, (int)($args['limit'] ?? 15)));
    $label = ['open' => 'open', 'preparing' => 'being prepared', 'in_transit' => 'in transit', 'arrived' => 'delivered but not yet received',
              'exception' => 'in delivery exception', 'awaiting_ack' => 'waiting for acknowledgement', 'overdue' => 'past their expected date',
              'closed_30' => 'closed in the last 30 days', 'all' => ''][$filter];
    if (!$rows) return 'No shipments' . ($label !== '' ? " $label" : '') . (isset($f['q']) ? ' match "' . $f['q'] . '"' : '') . ' that you can see.';
    $out = [count($rows) . ' shipment(s)' . ($label !== '' ? " $label" : '') . (count($rows) > $limit ? ", the newest $limit:" : ':')];
    foreach (array_slice($rows, 0, $limit) as $s) $out[] = mcpShipmentLine($s);
    return implode("\n", $out);
}

/**
 * MCP tool: one shipment in full - by reference (SHP-00012), number, or tracking reference.
 *
 * @param array $args  shipment - untrusted
 */
function mcpToolGetShipment(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpLogisticsReader($analystId, $apiKey);
    if (!LogisticsService::ready($conn)) return 'Logistics is not set up on this install yet.';
    $ref = mb_substr(trim((string)($args['shipment'] ?? '')), 0, 100);
    if ($ref === '') return 'Say which shipment - its reference (SHP-00012) or its tracking reference.';
    // A reference or number first (through the scoped list), else a tracking reference (Quick Track).
    $id = preg_match('/^(?:SHP-?)?0*(\d+)$/i', $ref, $m) ? (int)$m[1] : 0;
    if ($id) {
        $hit = array_filter(LogisticsService::listShipments($conn, $ctx, ['q' => $ref]), fn($s) => $s['id'] === $id);
        if (!$hit) $id = 0;
    }
    if (!$id) {
        $q = LogisticsService::quickTrack($conn, $ctx, $ref)['shipments'];
        if (count($q) > 1) {
            return count($q) . " shipments have the tracking reference \"$ref\":\n" . implode("\n", array_map('mcpShipmentLine', $q));
        }
        $id = $q ? $q[0]['id'] : 0;
    }
    if (!$id) return "No shipment \"$ref\" that you can see.";
    try {
        $s = LogisticsService::getShipment($conn, $ctx, $id);
    } catch (ServiceError $e) {
        return "No shipment \"$ref\" that you can see.";
    }
    $lines = ['Shipment ' . $s['reference'] . ($s['title'] ? ' - ' . $s['title'] : ''), mcpShipmentLine($s)];
    if ($s['needs_ack']) $lines[] = $s['acknowledged_datetime'] ? 'Receipt acknowledged ' . $s['acknowledged_datetime'] . ' (UTC).' : 'Its purpose needs the person to acknowledge receipt - not yet recorded.';
    if (in_array($s['meaning'], LogisticsService::LOCKED, true)) $lines[] = 'Its assets are locked while it is under way (status, Location, holder and company cannot change).';
    foreach (['delivered_date' => 'Delivered (courier)', 'received_date' => 'Received'] as $k => $w) if ($s[$k]) $lines[] = "$w: " . date('j M Y', strtotime($s[$k]));
    if ($s['notes']) $lines[] = 'Notes: ' . mb_substr(preg_replace('/\s+/', ' ', $s['notes']), 0, 500);
    $lines[] = $s['assets'] ? 'Assets:' : 'No assets in it.';
    foreach ($s['assets'] as $a) {
        $lines[] = '- ' . $a['name'] . ($a['asset_tag'] ? ' (' . $a['asset_tag'] . ')' : '') . ($a['model'] ? ', ' . $a['model'] : '')
                 . ($a['location'] ? ', at ' . $a['location'] : '') . ($a['status'] ? ', ' . $a['status'] : '');
    }
    if ($s['history']) {
        $lines[] = 'History, newest first:';
        foreach (array_slice($s['history'], 0, 15) as $h) {
            $lines[] = '- ' . $h['created_datetime'] . ' ' . $h['field_name'] . ': ' . ($h['old_value'] !== null ? $h['old_value'] . ' -> ' : '') . ($h['new_value'] ?? '')
                     . ($h['analyst_name'] ? ' (' . $h['analyst_name'] . ')' : '');
        }
    }
    return implode("\n", $lines);
}

/** MCP tool: what needs chasing - the Dashboard counts, then the shipments behind the four that need action. */
function mcpToolLogisticsAttention(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpLogisticsReader($analystId, $apiKey);
    if (!LogisticsService::ready($conn)) return 'Logistics is not set up on this install yet.';
    $words = ['open' => 'open', 'preparing' => 'being prepared', 'in_transit' => 'in transit', 'arrived' => 'delivered, not yet received',
              'exception' => 'in delivery exception', 'awaiting_ack' => 'waiting for acknowledgement', 'overdue' => 'past their expected date',
              'closed_30' => 'closed in the last 30 days'];
    $counts = array_column(LogisticsService::dashboard($conn, $ctx), 'count', 'key');
    $out = ['Logistics: ' . implode(', ', array_map(fn($k) => $counts[$k] . ' ' . $words[$k], array_keys($words))) . '.'];
    foreach (['exception', 'overdue', 'arrived', 'awaiting_ack'] as $k) {
        if (!$counts[$k]) continue;
        $rows = LogisticsService::listShipments($conn, $ctx, ['tile' => $k]);
        $out[] = ucfirst($words[$k]) . ':';
        foreach (array_slice($rows, 0, 10) as $s) $out[] = mcpShipmentLine($s);
        if (count($rows) > 10) $out[] = '- ... and ' . (count($rows) - 10) . ' more';
    }
    if (count($out) === 1) $out[] = 'Nothing needs chasing.';
    return implode("\n", $out);
}

/* ══════════════════════════════════════════════════════════════════════════
   NEWS (wiki News-Design) - read only, through NewsService. The reader is a
   non-ui ActorContext carrying the key's company scope, so a key limited to some
   companies never sees a story aimed only at others (NewsService::aimScope).
   ══════════════════════════════════════════════════════════════════════════ */

function mcpNewsReader(int $analystId, array $apiKey): ActorContext
{
    require_once __DIR__ . '/../services/news.php';
    return new ActorContext($analystId, $apiKey['company_scope'] ?? null, 'api', 'en', (string)($apiKey['analyst_name'] ?? ''));
}

/** Who a story is for, in words. */
function mcpNewsAudience(array $s): string
{
    if ($s['is_everyone']) return 'everyone';
    $bits = [];
    if ($s['company_count']) $bits[] = $s['company_count'] . ' compan' . ($s['company_count'] === 1 ? 'y' : 'ies');
    if ($s['group_count']) $bits[] = $s['group_count'] . ' group' . ($s['group_count'] === 1 ? '' : 's');
    return $bits ? implode(' and ', $bits) : 'nobody yet';
}

/** One story as a line of text. Times are UTC. */
function mcpNewsLine(array $s): string
{
    $bits = ['#' . $s['id'] . ' "' . $s['title'] . '"', $s['state'] . ($s['is_pinned'] ? ', pinned' : '')];
    if ($s['topic']) $bits[] = 'topic ' . $s['topic']['name'];
    $bits[] = 'for ' . mcpNewsAudience($s);
    if ($s['state'] === 'scheduled' && $s['publish_at_utc']) $bits[] = 'goes live ' . $s['publish_at_utc'] . ' UTC';
    elseif ($s['published_utc']) $bits[] = 'published ' . substr($s['published_utc'], 0, 10);
    if ($s['expire_at_utc'] && in_array($s['state'], ['live', 'scheduled'], true)) $bits[] = 'comes down ' . $s['expire_at_utc'] . ' UTC';
    $bits[] = $s['reads'] . ' read' . ($s['confirm_required'] ? ', ' . $s['confirmed'] . ' confirmed' . ($s['confirm_by'] ? ' (due ' . $s['confirm_by'] . ')' : '') : '');
    return '- ' . implode(', ', $bits) . ($s['summary'] ? "\n  " . mb_substr($s['summary'], 0, 300) : '');
}

/** A block's words as plain text (rich text stripped, links kept as text). */
function mcpNewsBlockText(array $b): string
{
    $c = $b['content'] ?? [];
    $plain = fn($h) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '</li>'], ["\n", "\n", "\n", "\n"], (string)$h)), ENT_QUOTES, 'UTF-8')));
    $list = fn($a) => is_array($a) ? $a : [];
    switch ($b['type']) {
        case 'headline': return '';
        case 'text':  return $plain($c['html'] ?? '');
        case 'quote': return 'Quote: "' . $plain($c['text'] ?? '') . '"' . (!empty($c['by']) ? ' - ' . $c['by'] : '');
        case 'facts': return 'Facts: ' . implode('; ', array_map(fn($i) => trim(($i['label'] ?? '') . ': ' . ($i['value'] ?? ''), ': '), $list($c['items'] ?? [])));
        case 'steps': return 'Steps: ' . implode('; ', array_map(fn($i, $n) => ($n + 1) . '. ' . $plain(is_array($i) ? ($i['text'] ?? '') : $i), $list($c['items'] ?? []), array_keys($list($c['items'] ?? []))));
        case 'cta':   return 'Button: ' . trim(($c['text'] ?? '') . ' [' . ($c['label'] ?? '') . ']') . (!empty($c['url']) ? ' ' . $c['url'] : '');
        case 'event': return 'Event: ' . trim(($c['title'] ?? '') . ' on ' . ($c['date'] ?? '?') . (!empty($c['start']) ? ' ' . $c['start'] . (!empty($c['end']) ? '-' . $c['end'] : '') : '') . (!empty($c['place']) ? ' at ' . $c['place'] : ''));
        case 'people': return 'People: ' . implode('; ', array_map(fn($p) => trim(($p['name'] ?? '') . (!empty($p['line']) ? ' - ' . $p['line'] : '')), $list($c['people'] ?? [])));
        case 'gallery': return count($list($c['images'] ?? [])) . ' picture(s)';
        case 'items': return implode("\n", array_map(fn($i) => '* ' . trim(($i['heading'] ?? '') . ': ' . ($i['text'] ?? ''), ': ') . (!empty($i['url']) ? ' ' . $i['url'] : ''), $list($c['items'] ?? [])));
    }
    return '';
}

/**
 * MCP tool: find stories.
 *
 * @param array $args  q, state, limit - untrusted, each checked here
 */
function mcpToolSearchNews(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpNewsReader($analystId, $apiKey);
    if (!NewsService::ready($conn)) return 'News is not set up on this install yet.';
    $f = [];
    if (isset($args['q']) && is_string($args['q']) && trim($args['q']) !== '') $f['q'] = mb_substr(trim($args['q']), 0, 200);
    $state = in_array($args['state'] ?? '', ['live', 'scheduled', 'draft', 'expired', 'withdrawn', 'all'], true) ? $args['state'] : 'live';
    if ($state !== 'all') $f['state'] = $state;
    $rows = NewsService::listFor($conn, $ctx, $f, 500);
    $limit = max(1, min(50, (int)($args['limit'] ?? 15)));
    $label = $state === 'all' ? '' : " $state";
    if (!$rows) return 'No' . $label . ' stories' . (isset($f['q']) ? ' match "' . $f['q'] . '"' : '') . ' that you can see.';
    $out = [count($rows) . $label . ' stor' . (count($rows) === 1 ? 'y' : 'ies') . (count($rows) > $limit ? ", the first $limit (pinned, then newest):" : ':')];
    foreach (array_slice($rows, 0, $limit) as $s) $out[] = mcpNewsLine($s);
    return implode("\n", $out);
}

/**
 * MCP tool: one story in full - by number, or by words from its title.
 *
 * @param array $args  story - untrusted
 */
function mcpToolGetNewsStory(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpNewsReader($analystId, $apiKey);
    if (!NewsService::ready($conn)) return 'News is not set up on this install yet.';
    $ref = mb_substr(trim((string)($args['story'] ?? '')), 0, 200);
    if ($ref === '') return 'Say which story - its number or words from its title.';
    $id = preg_match('/^#?(\d+)$/', $ref, $m) ? (int)$m[1] : 0;
    if (!$id) {
        $hits = NewsService::listFor($conn, $ctx, ['q' => $ref], 20);
        if (count($hits) > 1) return count($hits) . " stories match \"$ref\" - which one?\n" . implode("\n", array_map('mcpNewsLine', $hits));
        $id = $hits ? $hits[0]['id'] : 0;
    }
    try {
        if (!$id) throw new ServiceError('not_found', 'not_found', '');
        $s = NewsService::get($conn, $ctx, $id);
    } catch (ServiceError $e) {
        return "No story \"$ref\" that you can see.";
    }
    $lines = ['Story #' . $s['id'] . ': ' . $s['title'], mcpNewsLine($s), 'It reaches ' . $s['audience_size'] . ' people on the portal.'];
    if ($s['confirm_required'] && in_array($s['state'], ['live', 'expired'], true)) {
        $lines[] = max(0, $s['audience_size'] - $s['confirmed']) . ' still have to confirm they have read it.';
    }
    $lines[] = 'The story:';
    foreach ($s['blocks'] as $b) {
        $t = mcpNewsBlockText($b);
        if ($t !== '') $lines[] = mb_substr($t, 0, 2000);
    }
    return implode("\n", $lines);
}

/** MCP tool: what needs attention - the Dashboard counts, confirmations waiting, what is scheduled. */
function mcpToolNewsAttention(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    $ctx = mcpNewsReader($analystId, $apiKey);
    if (!NewsService::ready($conn)) return 'News is not set up on this install yet.';
    $d = NewsService::dashboard($conn, $ctx);
    $c = $d['counts'];
    $out = ["News: {$c['live']} live, {$c['scheduled']} scheduled, {$c['draft']} draft(s), {$c['confirmations_outstanding']} confirmation(s) outstanding"
            . ($c['confirmations_overdue'] ? " on {$c['confirmations_overdue']} story(ies) past their confirm-by date" : '') . ", {$c['reads_7_days']} read(s) in the last 7 days."];
    $waiting = array_values(array_filter($d['confirm'], fn($s) => $s['waiting'] > 0));
    usort($waiting, fn($a, $b) => strcmp((string)($a['confirm_by'] ?? '9999'), (string)($b['confirm_by'] ?? '9999')));
    if ($waiting) {
        $out[] = 'Waiting for confirmation:';
        foreach ($waiting as $s) {
            $late = $s['confirm_by'] && $s['confirm_by'] < gmdate('Y-m-d');
            $out[] = '- #' . $s['id'] . ' "' . $s['title'] . '": ' . $s['waiting'] . ' of ' . $s['audience'] . ' still to confirm'
                   . ($s['confirm_by'] ? ($late ? ', OVERDUE since ' : ', due ') . $s['confirm_by'] : '');
        }
    }
    $sched = array_values(array_filter($d['recent'], fn($s) => $s['state'] === 'scheduled'));
    if ($sched) {
        $out[] = 'Scheduled:';
        foreach ($sched as $s) $out[] = mcpNewsLine($s);
    }
    if (!$waiting && !$sched && !$c['draft']) $out[] = 'Nothing needs attention.';
    return implode("\n", $out);
}

/* ══════════════════════════════════════════════════════════════════════════
   MAJOR INCIDENTS - read only. Visible exactly as its ticket is (mcpTicketScopeSql),
   and under the ticket AI rules: a confidential ticket's subject, the major
   incident's summary and its timeline are not sent while the block policy holds.
   ══════════════════════════════════════════════════════════════════════════ */

/** The columns a major incident line reads, the confidential parts already masked. */
function mcpMajorIncidentSelect(PDO $conn): string
{
    require_once __DIR__ . '/../ticket_sensitivity.php';
    $conf = ticketAiExclusionSql($conn, 't') !== '';   // the block policy is on and the column exists
    $summary = $conf ? "CASE WHEN t.sensitivity = 'confidential' THEN NULL ELSE m.summary END" : 'm.summary';
    return "m.id, m.status, $summary AS summary, m.declared_datetime, m.resolved_datetime, m.bridge_url,
            t.id AS ticket_id, t.ticket_number, " . ticketAiSubjectSql($conn, 't') . " AS subject,
            " . ($conf ? "(t.sensitivity = 'confidential')" : '0') . " AS confidential,
            (SELECT a.full_name FROM major_incident_role_holders h JOIN major_incident_roles r ON r.id = h.role_id
               JOIN analysts a ON a.id = h.analyst_id WHERE h.major_incident_id = m.id AND r.is_manager = 1 LIMIT 1) AS manager";
}

/** One major incident as a line of text. */
function mcpMajorIncidentLine(array $m): string
{
    $status = ['active' => 'LIVE', 'resolved' => 'resolved', 'stood_down' => 'stood down'][$m['status']] ?? $m['status'];
    $bits = [MajorIncidentsService::reference((int)$m['id']), $status];
    $bits[] = $m['summary'] !== null && $m['summary'] !== '' ? '"' . mb_substr($m['summary'], 0, 200) . '"' : '(no summary)';
    $bits[] = 'ticket ' . $m['ticket_number'] . ' "' . $m['subject'] . '"';
    if ($m['manager']) $bits[] = 'manager ' . $m['manager'];
    $bits[] = 'declared ' . date('j M Y H:i', strtotime($m['declared_datetime'])) . ' UTC';
    if ($m['resolved_datetime']) $bits[] = 'ended ' . date('j M Y H:i', strtotime($m['resolved_datetime'])) . ' UTC';
    return '- ' . implode(', ', $bits);
}

/**
 * MCP tool: find major incidents.
 *
 * @param array $args  q, status, limit - untrusted, each checked here
 */
function mcpToolSearchMajorIncidents(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/major_incidents.php';
    if (!MajorIncidentsService::ready($conn)) return 'Major incidents is not set up on this install yet.';
    [$scope, $sArgs] = mcpTicketScopeSql($conn, $apiKey);
    $status = in_array($args['status'] ?? '', ['active', 'ended', 'all'], true) ? $args['status'] : 'active';
    $where = $status === 'active' ? "m.status = 'active'" : ($status === 'ended' ? "m.status IN ('resolved', 'stood_down')" : '1 = 1');
    $wArgs = [];
    $q = isset($args['q']) && is_string($args['q']) ? mb_substr(trim($args['q']), 0, 200) : '';
    if ($q !== '') {
        $refId = preg_match('/^(?:mi-?)?0*(\d{1,9})$/i', $q, $rm) ? (int)$rm[1] : 0;
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        // Words never match the hidden parts of a confidential one: the match itself would tell the AI they are there.
        $conf = ticketAiExclusionSql($conn, 't');
        $text = $conf !== '' ? "(t.sensitivity <> 'confidential' AND (m.summary LIKE ? OR t.subject LIKE ?))" : '(m.summary LIKE ? OR t.subject LIKE ?)';
        $where .= " AND ($text OR t.ticket_number LIKE ?" . ($refId > 0 ? ' OR m.id = ?' : '') . ')';
        array_push($wArgs, $like, $like, $like);
        if ($refId > 0) $wArgs[] = $refId;
    }
    $limit = max(1, min(30, (int)($args['limit'] ?? 10)));
    $st = $conn->prepare("SELECT " . mcpMajorIncidentSelect($conn) . " FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
                          WHERE $where $scope ORDER BY (m.status = 'active') DESC, m.declared_datetime DESC LIMIT " . ($limit + 1));
    $st->execute(array_merge($wArgs, $sArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $what = ['active' => 'live', 'ended' => 'ended', 'all' => ''][$status];
    if (!$rows) return 'No ' . ($what !== '' ? $what . ' ' : '') . 'major incidents' . ($q !== '' ? ' matching "' . $q . '"' : '') . '.';
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $out = [count($rows) . ($more ? '+' : '') . ' ' . ($what !== '' ? $what . ' ' : '') . 'major incident' . (count($rows) === 1 && !$more ? '' : 's') . ':'];
    foreach ($rows as $m) $out[] = mcpMajorIncidentLine($m);
    return implode("\n", $out);
}

/**
 * MCP tool: one major incident in full.
 *
 * @param array $args  major_incident - MI-0007, 7, or its ticket number - untrusted
 */
function mcpToolGetMajorIncident(PDO $conn, array $args, int $analystId, array $apiKey): string
{
    require_once __DIR__ . '/../services/major_incidents.php';
    require_once __DIR__ . '/../ai_untrusted.php';
    if (!MajorIncidentsService::ready($conn)) return 'Major incidents is not set up on this install yet.';
    $ask = isset($args['major_incident']) && is_string($args['major_incident']) ? mb_substr(trim($args['major_incident']), 0, 60) : '';
    if ($ask === '') return 'Say which major incident: its reference (MI-0007) or its ticket number.';
    [$scope, $sArgs] = mcpTicketScopeSql($conn, $apiKey);
    if (preg_match('/^(?:mi-?)?0*(\d{1,9})$/i', $ask, $rm)) { $where = 'm.id = ?'; $w = [(int)$rm[1]]; }
    else { $where = "t.ticket_number = ? ORDER BY (m.status = 'active') DESC, m.declared_datetime DESC"; $w = [$ask]; }
    // TRAP: the scope must come before any ORDER BY, so it is joined into the WHERE first.
    $sql = "SELECT " . mcpMajorIncidentSelect($conn) . " FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id WHERE 1 = 1 $scope AND ";
    $st = $conn->prepare($sql . $where . ' LIMIT 1');
    $st->execute(array_merge($sArgs, $w));
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'No major incident "' . $ask . '" that you can see.';
    $id = (int)$m['id'];
    $out = [mcpMajorIncidentLine($m)];
    if ($m['bridge_url'] && !$m['confidential']) $out[] = 'Meeting link: ' . $m['bridge_url'];
    $roles = $conn->prepare("SELECT r.name, r.is_manager, r.is_required, a.full_name FROM major_incident_roles r
                        LEFT JOIN major_incident_role_holders h ON h.role_id = r.id AND h.major_incident_id = ?
                        LEFT JOIN analysts a ON a.id = h.analyst_id
                            WHERE r.is_active = 1 OR h.id IS NOT NULL ORDER BY r.is_manager DESC, r.display_order, r.id");
    $roles->execute([$id]);
    $out[] = '';
    $out[] = 'Roles:';
    foreach ($roles->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = '- ' . $r['name'] . ': ' . ($r['full_name'] ?: ((int)$r['is_required'] || (int)$r['is_manager'] ? 'NOBODY YET (required)' : 'nobody'));
    }
    $cm = $conn->prepare("SELECT name FROM major_incident_criteria_met WHERE major_incident_id = ? ORDER BY id");
    $cm->execute([$id]);
    $crit = $cm->fetchAll(PDO::FETCH_COLUMN);
    if ($crit) $out[] = 'Criteria met: ' . implode('; ', $crit) . '.';
    // Stage 2: the child tickets - a count only (the children are ordinary tickets, read with the ticket tools).
    $kids = $conn->prepare("SELECT COUNT(*) AS n, SUM(COALESCE(ts.is_closed, 0) = 0) AS open FROM ticket_links tl
                              JOIN tickets c ON c.id = tl.target_ticket_id AND c.deleted_datetime IS NULL
                         LEFT JOIN ticket_statuses ts ON ts.id = c.status_id
                             WHERE tl.relation_type = 'parent' AND tl.source_ticket_id = ?");
    $kids->execute([(int)$m['ticket_id']]);
    $k = $kids->fetch(PDO::FETCH_ASSOC);
    if ((int)$k['n'] > 0) $out[] = 'Child tickets: ' . (int)$k['n'] . ' (' . (int)$k['open'] . ' open) - other tickets about the same outage.';
    // Stage 3: communication - when the last update went out and whether the next is late (facts, no text).
    if (MajorIncidentsService::commsReady($conn)) {
        $c = $conn->prepare("SELECT status, declared_datetime, last_comms_datetime, update_every_minutes, status_incident_id, warroom_channel_id FROM major_incidents WHERE id = ?");
        $c->execute([$id]);
        $cm = $c->fetch(PDO::FETCH_ASSOC);
        $every = $cm['update_every_minutes'] !== null ? (int)$cm['update_every_minutes'] : MajorIncidentsService::settings($conn)['update_every_minutes'];
        $line = 'Updates: ' . ($every > 0 ? "every $every minutes" : 'no set interval') . '; last sent ' . ($cm['last_comms_datetime'] ? $cm['last_comms_datetime'] . ' UTC' : 'never');
        if ($cm['status'] === 'active' && $every > 0) {
            $due = strtotime(($cm['last_comms_datetime'] ?: $cm['declared_datetime']) . ' UTC') + $every * 60;
            $line .= $due <= time() ? '; the next update is OVERDUE by ' . (int)ceil((time() - $due) / 60) . ' minutes' : '; the next is due in ' . (int)ceil(($due - time()) / 60) . ' minutes';
        }
        $out[] = $line . '.';
        if ($cm['status_incident_id']) $out[] = 'It is on the Service Status page (a status incident is linked).';
        if ($cm['warroom_channel_id']) $out[] = 'It has a War Room channel.';
    }
    // Stage 4: the post-incident review - its state only (the answers are people's words, kept for the page).
    if (MajorIncidentsService::reviewReady($conn)) {
        $rv = $conn->prepare("SELECT status, due_date, root_cause_known, problem_id, (SELECT COUNT(*) FROM major_incident_review_actions a WHERE a.review_id = r.id) AS actions
                                FROM major_incident_reviews r WHERE major_incident_id = ?");
        $rv->execute([$id]);
        if ($r = $rv->fetch(PDO::FETCH_ASSOC)) {
            $out[] = 'Post-incident review: ' . ($r['status'] === 'completed' ? 'completed' : 'open, due ' . $r['due_date'] . ($r['due_date'] < date('Y-m-d') ? ' (OVERDUE)' : ''))
                   . '; root cause ' . ($r['root_cause_known'] === null ? 'not decided' : ((int)$r['root_cause_known'] ? 'known' : 'not known' . ($r['problem_id'] ? ' (a problem is open for it)' : '')))
                   . '; ' . (int)$r['actions'] . ' action(s) as tasks.';
        }
    }
    if ($m['confidential']) {
        $out[] = '';
        $out[] = 'Its ticket is confidential, so its summary and timeline are not sent to AI. An administrator can change that in Tickets -> Settings -> General.';
        return implode("\n", $out);
    }
    $ev = $conn->prepare("SELECT e.event, e.detail, e.created_datetime, a.full_name FROM major_incident_events e
                     LEFT JOIN analysts a ON a.id = e.analyst_id WHERE e.major_incident_id = ? ORDER BY e.created_datetime DESC, e.id DESC LIMIT 15");
    $ev->execute([$id]);
    $lines = [];
    foreach (array_reverse($ev->fetchAll(PDO::FETCH_ASSOC)) as $e) {
        $lines[] = date('j M H:i', strtotime($e['created_datetime'])) . ' ' . str_replace('_', ' ', $e['event'])
                 . ($e['full_name'] ? ' (' . $e['full_name'] . ')' : '') . ($e['detail'] !== null && $e['detail'] !== '' ? ': ' . $e['detail'] : '');
    }
    $out[] = '';
    $out[] = 'Timeline (latest 15, oldest first, UTC):';
    // Updates are typed by people and often pasted from outside: fenced as outsider text.
    $out[] = $lines ? aiUntrustedWrap(mb_substr(implode("\n", $lines), 0, 4000), 'major incident') : 'Nothing on the timeline yet.';
    return implode("\n", $out);
}
