<?php
/**
 * English (en) — Watchtower module strings.
 *
 * Source-of-truth locale. Every other lang/<code>/watchtower.php may omit keys;
 * missing keys fall back to the value here (see includes/i18n.php).
 *
 * Watchtower is a cross-module attention dashboard. Covers the header, the
 * dashboard chrome, the per-module card labels/metrics/attention lines rendered
 * by inline JS, and the full help guide.
 *
 * NOT covered here (data pulled live from other modules): ticket subjects,
 * event titles, article titles, service names, etc.
 */
return [
    // Browser setup runs offline. Run php scripts/gen_extension_locales.php before packaging.
    'extension_setup' => [
        'settings_title' => 'FreeITSM Watchtower — Settings',
        'settings_heading' => 'Watchtower Settings',
        'server_url' => 'Server URL',
        'server_hint' => 'The base URL of your FreeITSM installation (no trailing slash).',
        'connect' => 'Connect',
        'connect_hint' => 'Opens FreeITSM in a new tab: sign in if asked and click Allow. The extension then shows your own Watchtower summary - nothing to copy.',
        'scope' => 'Show',
        'mine' => 'Mine',
        'teams' => 'My teams',
        'all' => 'Everything I can see',
        'scope_hint' => 'Whose work the summary and the badge count - the same choice as on the Watchtower page.',
        'cards' => 'Cards',
        'cards_hint' => 'Switch a card off to leave it out of the popup. The list comes from your FreeITSM, so new cards appear here by themselves. Changes are saved straight away.',
        'paste_key' => 'Or paste a key',
        'paste_hint' => 'Only if Connect does not work in this browser: make a key in FreeITSM under Preferences > Browser extension, paste it here and click Save.',
        'poll_interval' => 'Poll Interval',
        'every_1' => 'Every 1 minute',
        'every_2' => 'Every 2 minutes',
        'every_5' => 'Every 5 minutes',
        'every_10' => 'Every 10 minutes',
        'every_15' => 'Every 15 minutes',
        'every_30' => 'Every 30 minutes',
        'save' => 'Save',
        'test' => 'Test',
        'paste_placeholder' => 'Paste your API key here',
        'toggle_key' => 'Show/hide',
        'connect_title' => 'FreeITSM Watchtower - Connect',
        'connecting' => 'Connecting...',
        'cards_saved' => 'Cards saved.',
        'enter_address' => 'Enter your FreeITSM address first.',
        'allow_access' => 'Enter a full address such as https://helpdesk.example.com, and choose Allow when the browser asks for access to it.',
        'finish_connect' => 'Finish in the FreeITSM tab: click Allow.',
        'enter_url' => 'Please enter a server URL.',
        'enter_key' => 'Please enter an API key.',
        'save_access' => 'Not saved: enter a full address such as https://helpdesk.example.com, and choose Allow when the browser asks for access to it.',
        'saved' => 'Settings saved.',
        'enter_both' => 'Enter both server URL and API key before testing.',
        'testing' => 'Testing connection...',
        'key_missing' => 'Failed: API key missing or not sent correctly.',
        'rate_limited' => 'Rate limited. The connection works, but too many requests were sent.',
        'test_success' => 'Connection successful! Watchtower data received.',
        'choose_cards' => 'Connect to a FreeITSM 6.1 or later to choose cards.',
        'failed' => 'Failed: {detail}',
        'key_invalid' => 'Invalid or revoked API key.',
        'http_error' => 'Failed: Server returned HTTP {detail}',
        'server_error' => 'Connected, but server returned an error: {detail}',
        'unknown' => 'Unknown',
        'connection_failed' => 'Connection failed: {detail}',
        'http_warning' => 'Warning: this address is not https, so your API key travels unencrypted.',
        'bad_state' => 'This did not come from a Connect started in the extension settings, so nothing was changed. Open the settings and click Connect again.',
        'cancelled' => 'Not connected - you chose Cancel. You can close this tab.',
        'invalid_connection' => 'FreeITSM did not send a connection. Open the settings and click Connect again.',
        'connected' => 'Connected. Your Watchtower summary is in the toolbar - you can close this tab.',
    ],

    'title' => 'Watchtower',

    // Settings screen. Everything here TRIMS a dashboard that is already correct
    // — leaving it alone shows every card and counts every status.
    'settings' => [
        'title'          => 'Settings',
        'loading'        => 'Loading…',
        'saved'          => 'Saved',
        'save_failed'    => 'Failed to save',
        'load_failed'    => 'Failed to load settings',

        'tab_cards'      => 'Cards',
        'tab_counts'     => 'Counts',

        'cards_heading'  => 'Which cards appear',
        'cards_intro'    => 'Watchtower shows every card by default. Turn off the ones your team does not watch — nothing is lost, and each module still shows everything in its own screens.',
        // Card order (GH #187) - shared by everybody, saved with the tick boxes.
        'order_intro'    => 'The order here is the order on Watchtower, for everybody. Drag a card by its handle, use the arrows, or select one and press Alt with the up or down arrow. Each person still only sees the cards they have access to, in this order.',
        'order_label'    => 'Watchtower cards, in order',
        'order_reset'    => 'Reset order',
        'order_reset_pending' => 'Back in the default order - press Save to keep it',

        'counts_heading' => 'What each count includes',
        'counts_intro'   => 'Each of these counts every status you have, which is why a status you rename or add keeps working without being listed anywhere in here. Narrow one only if a card is showing more than you want to read at a glance.',

        'choose_specific'      => 'Choose specific ones',
        'choose_specific_desc' => 'Leave this off to include everything, now and anything added later. Turn it on and only the ones ticked below are counted.',

        'item_tickets_status'       => 'Ticket statuses shown',
        'item_tickets_status_why'   => 'One figure per open status, plus a total. The total always matches what is listed beside it.',
        'item_tickets_priority'     => 'Priorities counted as high priority',
        'item_tickets_priority_why' => 'The red "high priority tickets" line. Left alone, it means any priority ranked above your default one — so a new priority added above it is included automatically.',
        'item_service_levels'       => 'Impact levels shown on the card',
        'item_service_levels_why'   => 'Which impact levels put a service on Watchtower. Left alone, anything other than your healthy level does. Untick planned maintenance, say, to keep it off an attention board without pretending it is not happening.',
        'item_service_serious'      => 'Impact levels that turn the light red',
        'item_service_serious_why'  => 'Everything else shows amber. Left alone, this follows the levels you have marked as counting towards downtime — but it is kept separate on purpose, because that setting decides your uptime percentages and you should not have to distort those to change a colour here.',
        'item_changes_status'       => 'Change statuses shown',
        'item_changes_status_why'   => 'One figure per open change status, plus a total. The three lines below it — scheduled, awaiting approval, in progress now — are worked out from dates and approvals rather than from statuses, so they are not affected by this.',
        'item_tasks_status'         => 'Task statuses shown',
        'item_tasks_status_why'     => 'One figure per open task status, plus a total.',
        'item_mc_attention'         => 'Morning check statuses that need attention',
        'item_mc_attention_why'     => 'Nothing in FreeITSM records which of your morning-check statuses is a pass and which is a problem. Until you say, the card treats only the first status in your order as good, and never claims checks have passed — just that they are done.',

        'paused_heading' => 'Paused too long',
        'paused_why'     => 'How long a ticket may sit with its SLA clock stopped before Watchtower mentions it.',
        'paused_unit'    => 'hours',

        'card_morning_checks'      => 'Morning Checks',
        'card_morning_checks_desc' => 'Whether today\'s round has been done, and how it went.',
        'card_tickets'             => 'Tickets',
        'card_tickets_desc'        => 'Open tickets by status, high priority, unassigned and paused.',
        'card_changes'             => 'Changes',
        'card_changes_desc'        => 'Awaiting approval, in progress now, and scheduled in the next 7 days.',
        'card_calendar'            => 'Calendar',
        'card_calendar_desc'       => 'Today\'s events and the week ahead.',
        'card_service_status'      => 'Service Status',
        'card_service_status_desc' => 'Degraded services and open incidents.',
        'card_contracts'           => 'Contracts',
        'card_contracts_desc'      => 'Contracts expiring and notice periods running out.',
        'card_software'            => 'Software',
        'card_software_desc'       => 'Licence renewals coming up and notice periods running out.',
        'card_domains'             => 'Domains',
        'card_domains_desc'        => 'Domain registrations and certificates about to lapse, and domains without a transfer lock.',
        'card_access'              => 'Access',
        'card_access_desc'         => 'Access reviews overdue, removals not done, leavers still holding access, services nobody owns, and privileged access given this week.',
        'card_purchase_orders'     => 'Purchase orders',   // 7.0.0
        'card_purchase_orders_desc' => 'Purchase orders waiting for you to approve, overdue and stuck approvals, and this month\'s spend.',
        'card_knowledge'           => 'Knowledge',
        'card_knowledge_desc'      => 'Recent articles and reviews now overdue.',
        'card_assets'              => 'Assets',
        'card_assets_desc'         => 'Warranties and leases expiring, and assets not seen recently.',
        'card_tasks'               => 'Tasks',
        'card_tasks_desc'          => 'Open tasks by status, overdue and due today.',
        'card_projects'            => 'Projects',
        'card_projects_desc'       => 'Live projects off track or at risk, by name, and stages ending in the next 7 days.',
        'card_workflows'           => 'Workflows',
        'card_workflows_desc'      => 'Failed or aborted runs, runs that skipped part of their job and left a note, webhooks that have stopped delivering, and access changes that failed.',

        // Some figures on a card are switched on in the module that owns them,
        // because the same setting also controls the calendar - so it cannot
        // move here without splitting one decision across two screens. These
        // lines are the signpost: one place to look, still one place to set.
        'configured_elsewhere_assets'   => 'Warranty and lease figures are set in Assets → Settings → Expiry alerts',
        'configured_elsewhere_software' => 'Renewal figures are set in Software → Settings → Renewals',
        'configured_elsewhere_domains'  => 'Whether this card shows is set in Domains → Settings → Alerts',
    ],

    'nav' => [
        'dashboard' => 'Dashboard',
        'help'      => 'Help',
    ],

    'dashboard' => [
        'heading'      => 'Attention Overview',
        'refresh'      => 'Refresh',
        'updated'      => 'Updated {time}',
    ],

    // Per-module card names shown in the card header (links to each module).
    'cards' => [
        'morning_checks' => 'Morning Checks',
        'tickets'        => 'Tickets',
        'changes'        => 'Changes',
        'calendar'       => 'Calendar',
        'service_status' => 'Service Status',
        'contracts'      => 'Contracts',
        'software'       => 'Software',
        'domains'        => 'Domains',
        'access'         => 'Access',
        'purchase_orders' => 'Purchase orders',   // 7.0.0
        'logistics'       => 'Logistics',         // #554
        'news'            => 'News',
        'major_incidents' => 'Major incidents',
        'knowledge'      => 'Knowledge',
        'assets'         => 'Assets',
        'tasks'          => 'Tasks',
        'projects'       => 'Projects',
        'workflows'      => 'Workflows',
    ],

    // Workflows card. The engine swallows its own errors by design (so a broken
    // workflow can't break the ticket save that triggered it) — which means a
    // failing workflow is silent. This card is what breaks that silence.
    'workflows' => [
        'all_clear'     => 'No workflow failures',
        'failed'        => '<span class="wt-attention-bold">{count}</span> workflow run(s) failed in the last 24h',
        'aborted'       => '<span class="wt-attention-bold">{count}</span> run(s) aborted by loop protection in the last 24h',
        'dead_webhooks' => '<span class="wt-attention-bold">{count}</span> webhook(s) gave up retrying — the message never arrived',
        'failures'      => '{count} failure(s)',
        'attention'     => '<span class="wt-attention-bold">{count}</span> run(s) skipped part of their job and left a note - latest: {name}',
        // GH #505: adding somebody to (or taking them out of) an access service's group failed.
        'access_failed' => '<span class="wt-attention-bold">{count}</span> access change(s) failed in the last 24h - latest: {name}',
    ],

    // Morning Checks card.
    'mc' => [
        'metric_done' => 'Done',
        // metric_ok / metric_warn / metric_fail are gone: the card now labels each
        // count with the status's own name from morningChecks_Statuses, so it reads
        // correctly whatever the statuses are called and in whatever language.
        'not_started'      => 'Checks not started today',
        'pending'          => '{count} checks still pending',
        // Was "All checks completed and passing" — which claimed something nothing
        // records. Nothing marks a morning-check status as a pass or a failure, and
        // the old test relied on status names that have never existed, so this was
        // shown even when every check was red. It now states only what is known.
        'all_completed'    => 'All checks completed',
    ],

    // Tickets card.
    'tickets' => [
        // metric_open is the TOTAL across every open status. The per-status metrics
        // beside it are labelled with the statuses' own names, so metric_new /
        // metric_active / metric_hold are gone — they hardcoded three of them, and
        // called the status "Open" by the different word "New".
        'metric_open'   => 'Open',
        'urgent_high'   => '<span class="wt-attention-bold">{count}</span> high priority tickets',
        'unassigned'    => '<span class="wt-attention-bold">{count}</span> unassigned tickets',
        'paused_one'    => '<span class="wt-attention-bold">{count}</span> ticket paused over {hours}h (SLA clock stopped)',
        'paused_many'   => '<span class="wt-attention-bold">{count}</span> tickets paused over {hours}h (SLA clock stopped)',
        'all_clear'     => 'No urgent items',
    ],

    // Changes card.
    'changes' => [
        // The metric row is now a total plus one figure per open status, under
        // its own name — as on Tickets and Tasks. metric_next_7d / metric_active
        // / metric_pending are gone: they repeated the three lines below them.
        'metric_open'    => 'Open',
        'awaiting'       => '<span class="wt-attention-bold">{count}</span> change(s) awaiting approval',
        'emergency_unapproved' => '<span class="wt-attention-bold">{count}</span> emergency change(s) awaiting retrospective approval',
        // Deliberately NOT "in progress now". There is a status called In
        // Progress sitting inches away in the metric row, and the two count
        // different things — where changes are, versus what is happening this
        // minute — so sharing a name made them look like a contradiction.
        'in_progress'    => '{count} change(s) inside their work window now',
        'overrunning'    => '<span class="wt-attention-bold">{count}</span> change(s) past their scheduled window and still open',
        'scheduled'      => '{count} change(s) scheduled this week',
        'all_clear'      => 'No upcoming changes',
    ],

    // Calendar card.
    'calendar' => [
        'metric_today' => 'Today',
        'metric_week'  => 'This week',
        'all_day'      => 'All day',
        'no_events'    => 'No events today',
    ],

    // Service Status card.
    'service' => [
        'all_operational' => 'All systems operational',
        'active_incidents' => '<span class="wt-attention-bold">{count}</span> active incident(s)',
    ],

    // Contracts card.
    'contracts' => [
        'metric_30d'     => '30 days',
        'metric_90d'     => '90 days',
        'metric_notices' => 'Notices',
        'expiring'       => '<span class="wt-attention-bold">{count}</span> contract(s) expiring within 30 days',
        'notices'        => '<span class="wt-attention-bold">{count}</span> notice period(s) approaching',
        'undecided'      => '<span class="wt-attention-bold">{count}</span> contract(s) need a renewal decision before the notice deadline',   // GH #570
        'all_clear'      => 'No contracts requiring attention',
    ],

    // Software card (#1550). Deliberately the same three windows as Contracts
    // above, so the two can be read against each other.
    'software' => [
        'metric_30d'     => '30 days',
        'metric_90d'     => '90 days',
        'metric_notices' => 'Notices',
        'expiring'       => '<span class="wt-attention-bold">{count}</span> software licence(s) renewing within 30 days',
        'notices'        => '<span class="wt-attention-bold">{count}</span> notice period(s) approaching',
        'all_clear'      => 'No software renewals requiring attention',
        // Not the same as all_clear: nothing is due BECAUSE nothing is recorded.
        // Reporting "all clear" on an empty list is how a dashboard lies quietly.
        'none'           => 'No renewal dates recorded against your licences',
    ],

    // Domains card (#154).
    'access' => [
        'metric_overdue'    => 'Reviews overdue',
        'metric_leavers'    => 'Leavers',
        'metric_privileged' => 'Privileged',
        'leavers'           => '<span class="wt-attention-bold">{count}</span> leaver(s) still holding access',
        'overdue'           => '<span class="wt-attention-bold">{count}</span> service review(s) overdue',
        'removals_open'     => '<span class="wt-attention-bold">{count}</span> removal(s) a review decided not done yet',
        'changes_failed'    => '<span class="wt-attention-bold">{count}</span> access change(s) failed',
        'no_owner'          => '<span class="wt-attention-bold">{count}</span> service(s) with nobody to own them',
        'privileged_new'    => '<span class="wt-attention-bold">{count}</span> person(s) given privileged access this week',
        'all_clear'         => 'All {count} access services in good order',
        'none'              => 'No access services yet',
    ],

    // Purchase orders (7.0.0 PO stage 2): what waits on me, overdue, stuck approvals, this month's spend.
    'purchase_orders' => [
        'metric_mine'    => 'Waiting for me',
        'metric_overdue' => 'Overdue',
        'metric_stuck'   => 'Stuck',
        'stuck'          => '<span class="wt-attention-bold">{count}</span> approval(s) stuck - nobody can decide the step; an administrator can override it',
        'overdue'        => '<span class="wt-attention-bold">{count}</span> purchase order(s) waiting too long',
        'spend_month'    => 'Spend this month: {amount}',
        'all_clear'      => 'Nothing waiting',
    ],
    'major_incidents' => [
        'metric_active'   => 'Live now',
        'metric_missing'  => 'Roles to fill',
        'metric_ended'    => 'Ended in 30 days',
        'roles_missing'   => '<span class="wt-attention-bold">{count}</span> live major incident(s) with a required role nobody holds yet',
        'active'          => '<span class="wt-attention-bold">{count}</span> major incident(s) live now',
        'reviews_overdue' => '<span class="wt-attention-bold">{count}</span> post-incident review(s) past their due date',
        'suggested'       => '<span class="wt-attention-bold">{count}</span> signal(s) suggesting a major incident',
        'all_clear'       => 'No live major incidents',
    ],
    // Logistics (#554)
    'logistics' => [
        'metric_exception' => 'Exceptions',
        'metric_overdue'   => 'Overdue',
        'metric_arrived'   => 'To confirm',
        'awaiting_ack'     => '<span class="wt-attention-bold">{count}</span> shipment(s) waiting for the person to acknowledge receipt',
        'in_transit'       => '<span class="wt-attention-bold">{count}</span> shipment(s) on the road',
        'all_clear'        => 'Nothing to chase',
    ],
    'news' => [
        'metric_overdue'     => 'Overdue',
        'metric_outstanding' => 'To confirm',
        'metric_live'        => 'Live',
        'scheduled'          => '<span class="wt-attention-bold">{count}</span> stor(ies) scheduled to go live',
        'drafts'             => '<span class="wt-attention-bold">{count}</span> draft(s) not yet published',
        'all_clear'          => 'No confirmations outstanding',
    ],
    'domains' => [
        'metric_30d' => '30 days',
        'metric_90d' => '90 days',
        'metric_ssl' => 'Certificates',
        'expired'    => '<span class="wt-attention-bold">{count}</span> domain(s) have EXPIRED',
        'expiring'   => '<span class="wt-attention-bold">{count}</span> domain(s) expiring within 30 days',
        'unlocked'   => '<span class="wt-attention-bold">{count}</span> domain(s) without a transfer lock',
        'weak'       => '<span class="wt-attention-bold">{count}</span> domain(s) with a D or F security grade',
        'services_at_risk' => '<span class="wt-attention-bold">{count}</span> Service Status service(s) at risk from a domain problem',
        'all_clear'  => 'All {count} domains in good order',
        'none'       => 'No domains in the register yet',
    ],

    // Projects card (3.2.0). {name} is a link, already escaped.
    'projects' => [
        'metric_red'     => 'Off track',
        'metric_amber'   => 'At risk',
        'metric_week'    => 'Projects with dates this week',
        'off_track'      => '{name} is off track',
        'more_off_track' => '<span class="wt-attention-bold">{count}</span> more project(s) off track',
        'breaches'       => '<span class="wt-attention-bold">{count}</span> project(s) beyond a tolerance',
        'stages_week'    => '<span class="wt-attention-bold">{count}</span> stage(s) end in the next 7 days',
        'milestones_week'   => '<span class="wt-attention-bold">{count}</span> milestone(s) due in the next 7 days',
        'milestones_missed' => '<span class="wt-attention-bold">{count}</span> milestone(s) missed',
        'all_clear'      => 'All {count} live projects on track',
        'none'           => 'No live projects',
    ],

    // Knowledge card.
    'knowledge' => [
        'overdue'         => '<span class="wt-attention-bold">{count}</span> article(s) overdue for review',
        'policy_overdue'  => '<span class="wt-attention-bold">{count}</span> overdue accepting a policy',   // Policies-Design stage 2
        'published_week'  => 'Published this week',
        'up_to_date'      => 'Knowledge base up to date',
    ],

    // Assets card.
    'assets' => [
        'metric_total'    => 'Total',
        'metric_offline'  => 'Offline',
        'metric_lease'    => 'Lease',
        'metric_consumables' => 'Low stock',   // Consumables (5.8.0)
        'metric_warranty' => 'Warranty',
        'warranty'        => '<span class="wt-attention-bold">{count}</span> asset(s) with warranty expired or expiring within {days} days',
        'lease'           => '<span class="wt-attention-bold">{count}</span> asset(s) with a lease ended or ending within {days} days',
        'offline'         => '<span class="wt-attention-bold">{count}</span> asset(s) not seen in 7+ days',
        'all_active'      => 'All assets recently active',
    ],

    // Tasks card.
    'tasks' => [
        // As with tickets: a total, then one per open status under its own name.
        'metric_open'   => 'Open',
        'overdue'       => '<span class="wt-attention-bold">{count}</span> overdue task(s)',
        'due_today'     => '<span class="wt-attention-bold">{count}</span> due today',
        'all_clear'     => 'No overdue tasks',
    ],

    // Help guide.
    'help' => [
        'page_title'   => 'Watchtower Guide',
        'sidebar_label' => 'Guide',
        'hero_title'   => 'Watchtower guide',
        'hero_subtitle' => 'A unified attention dashboard showing actionable items from every module at a single glance.',

        'nav_overview'  => 'Overview',
        'nav_layout'    => 'The dashboard layout',
        'nav_dots'      => 'Understanding status dots',
        'nav_whose'            => 'Whose work',
        's_whose_title'        => 'Mine, my team, or everyone',
        's_whose_p1'           => 'A toggle at the top of the dashboard narrows the board to your own responsibilities. Your choice is <strong>remembered</strong>, so Watchtower opens the way you left it.',
        's_whose_mine'         => '<strong>Mine</strong> &mdash; work assigned to you.',
        's_whose_team'         => '<strong>My team</strong> &mdash; work assigned to anyone on a team you belong to.',
        's_whose_all'          => '<strong>Everyone</strong> &mdash; the whole installation. This is the default, and what Watchtower has always shown, so nothing changes unless you ask it to.',
        's_whose_narrows'      => 'Four cards narrow: <strong>Tickets</strong>, <strong>Tasks</strong>, <strong>Changes</strong> and <strong>Morning Checks</strong>. Every figure on them follows the toggle &mdash; your open tickets by status, your overdue tasks, the changes assigned to you.',
        's_whose_impersonal'   => '<strong>Eight cards cannot narrow, and are labelled <em>everyone</em> so you are never reading a team-wide number as a personal one.</strong> A degraded service and a failed workflow belong to nobody. Equipment is assigned to <em>end users</em> rather than to analysts, so &ldquo;my equipment&rdquo; would be empty for almost everybody. The Calendar card is the shared team calendar. Contracts and Knowledge do record an owner, but a contract about to expire needs chasing whoever owns it, and an article overdue review is a gap in the library rather than in one person&rsquo;s workload. Software licences and Domains are the same: a renewal needs handling whoever is named on it.',
        's_whose_unassigned'   => '<strong>Unassigned tickets never narrow</strong>, on any setting. An unassigned ticket is by definition not yours, so &ldquo;mine&rdquo; would report nought for ever &mdash; and nought there reads as <em>the queue is clear</em>, which is the opposite of what an unclaimed pile means.',
        's_whose_checks'       => '<strong>Morning checks are matched through their group.</strong> A check is routed by putting it in a group and pointing that group at a team or a person, so <em>mine</em> means checks assigned to you, checks in a group pointed at you, or checks in a group pointed at a team you are in.',
        's_whose_setting'      => 'What happens to those eight cards while you are on <strong>Mine</strong> is your own choice, under <strong>Preferences &rarr; General</strong>: keep showing them, or hide them for a strictly personal board. They are kept by default, because a degraded service is the last thing that should disappear because you switched to your own work.',
        'nav_cards'     => 'Module cards explained',
        'nav_refresh'   => 'Auto-refresh',
        'nav_tips'      => 'Quick tips',
        'nav_settings'  => 'Settings',

        // Section 1 — Overview
        's1_title' => 'Overview',
        's1_intro' => 'Watchtower is your single pane of glass for IT operations. Instead of opening each module individually to check for urgent items, Watchtower pulls the most important information from every module into one dashboard. At a glance you can see what needs attention, what is running smoothly, and where to focus your time.',
        's1_feat1_title' => 'Attention board',
        's1_feat1_desc'  => 'See what needs your focus across all modules in one place. Morning checks, tickets, changes, calendar events, service status, contracts, knowledge articles, and assets are all summarised on a single screen.',
        's1_feat2_title' => 'Colour-coded status',
        's1_feat2_desc'  => 'Every module card displays a green, amber, or red status dot for instant triage. You can tell at a glance which areas are healthy, which need attention, and which require immediate action.',
        's1_feat3_title' => 'Auto-refresh',
        's1_feat3_desc'  => 'The dashboard refreshes itself every 5 minutes - or every 1, 2, 10 or 15, as you choose under Preferences → General - so the information stays current without any manual action. Leave Watchtower open and it keeps itself up to date in the background.',
        's1_feat4_title' => 'Click-through',
        's1_feat4_desc'  => 'Every number on a card is a link, and so is each card\'s icon. Click a count and its module opens already filtered to exactly the items that number counted - a ticket status opens the ticket list on that status, contracts ending in 30 days open those contracts - with a chip or a lit folder saying why the list is short. Remove it and you are back on the normal list.',

        // Section 2 — Dashboard layout
        's2_title' => 'The dashboard layout',
        's2_p1' => 'The Watchtower dashboard uses a responsive 3-column grid of module cards. On smaller screens the grid adapts to 2 columns or a single column, so it works on any device. Above the grid is the title bar with a refresh button and an "Updated" timestamp showing when data was last fetched.',
        's2_p2' => 'Each card in the grid follows a consistent structure so you can scan them quickly:',
        's2_diagram_name'   => 'Module Name',
        's2_diagram_open'   => 'OPEN',
        's2_diagram_active' => 'ACTIVE',
        's2_diagram_hold'   => 'HOLD',
        's2_diagram_clear'  => 'All clear — no urgent items',
        's2_field_icon'    => '<strong>Coloured icon</strong> &mdash; a small square icon in the module\'s theme colour (teal for Morning Checks, blue for Tickets, etc.) so you can identify each card instantly.',
        's2_field_name'    => '<strong>Module name</strong> &mdash; a clickable link that navigates directly to that module. Click to jump straight in and take action.',
        's2_field_dot'     => '<strong>Status dot</strong> &mdash; a green, amber, or red dot in the top-right corner showing the overall urgency level for that module.',
        's2_field_metrics' => '<strong>Key metrics</strong> &mdash; large numbers summarising the most important counts (e.g. open tickets, checks completed, contracts expiring).',
        's2_field_attention' => '<strong>Attention items</strong> &mdash; colour-coded message rows highlighting what specifically needs your attention within that module.',
        's2_tip' => 'The card layout is designed for scanning, not deep analysis. Use Watchtower to identify which modules need your attention, then click through to the module itself for full details.',

        // Section 3 — Status dots
        's3_title' => 'Understanding status dots',
        's3_intro' => 'Every module card displays a status dot in its header. This dot provides an instant visual indicator of whether that area of your IT operations needs attention. The colour is determined automatically based on the data returned from each module.',
        's3_green_label' => 'Green',
        's3_green_desc'  => 'Everything is fine. No action needed. The module is in a healthy state with no outstanding issues or items requiring attention.',
        's3_green_examples' => '<strong>Examples:</strong> All morning checks passing, no urgent tickets, all systems operational, no contracts expiring soon.',
        's3_amber_label' => 'Amber',
        's3_amber_desc'  => 'Something needs attention but is not critical. There are items you should review when you get a chance, but nothing is on fire.',
        's3_amber_examples' => '<strong>Examples:</strong> Checks with warnings, unassigned tickets, changes awaiting approval, contracts expiring within 90 days.',
        's3_red_label' => 'Red',
        's3_red_desc'  => 'Urgent items require immediate action. Something has failed, is overdue, or is critically impacted and needs to be addressed right away.',
        's3_red_examples' => '<strong>Examples:</strong> Morning checks not started or failed, urgent/high priority tickets, major service outages, contracts expiring within 30 days.',
        's3_tip' => 'Think of the dots like a traffic light. Green means go about your day, amber means review when possible, and red means stop what you are doing and investigate. The goal is to keep all dots green.',

        // Section 4 — Module cards explained
        's4_title' => 'Module cards explained',
        's4_intro' => 'Watchtower has thirteen cards, one for each area it watches. Each card is tailored to show the most relevant information for that area. Here is what the main cards display and what triggers their status dot colour.',
        's4_mc_title'    => 'Morning Checks',
        's4_mc_desc'     => 'Shows completion progress (e.g. 8/10 done) plus counts of OK, Warning, and Fail results. Attention items flag when checks have not been started or when any have failed.',
        's4_mc_triggers' => '<strong>Red:</strong> Checks not started today, or any checks failed. <strong>Amber:</strong> Checks incomplete or warnings present. <strong>Green:</strong> All checks completed and passing.',
        's4_tk_title'    => 'Tickets',
        's4_tk_desc'     => 'Displays the total open count broken down into New, Active, and On Hold. Attention items highlight urgent/high priority tickets and any that are unassigned.',
        's4_tk_triggers' => '<strong>Red:</strong> Urgent or high priority tickets exist. <strong>Amber:</strong> Unassigned tickets present. <strong>Green:</strong> No urgent items or unassigned tickets.',
        's4_ch_title'    => 'Changes',
        's4_ch_desc'     => 'Shows the number of changes scheduled in the next 7 days, how many are currently in progress, and how many are pending approval. Attention items call out unapproved and active changes.',
        's4_ch_triggers' => '<strong>Amber:</strong> Changes awaiting approval. <strong>Green:</strong> No unapproved changes.',
        's4_cal_title'    => 'Calendar',
        's4_cal_desc'     => 'Displays the number of events today and this week. If there are events today, they are listed with their times (or "All day" for all-day events).',
        's4_cal_triggers' => '<strong>Amber:</strong> Events scheduled for today. <strong>Green:</strong> No events today.',
        's4_ss_title'    => 'Service Status',
        's4_ss_desc'     => 'Shows the count of active incidents and lists affected services with their impact level badges (Major Outage, Partial Outage, Degraded, Maintenance). When everything is healthy, a green "All systems operational" banner appears.',
        's4_ss_triggers' => '<strong>Red:</strong> Major or partial outage on any service. <strong>Amber:</strong> Degraded or maintenance status. <strong>Green:</strong> All systems operational.',
        's4_ct_title'    => 'Contracts',
        's4_ct_desc'     => 'Displays contracts expiring within 30 days, within 90 days, and notice periods approaching. Attention items warn about imminent expirations and upcoming notice deadlines.',
        's4_ct_triggers' => '<strong>Red:</strong> Contracts expiring within 30 days. <strong>Amber:</strong> Contracts expiring within 90 days or notice periods approaching. <strong>Green:</strong> No contracts requiring attention.',
        // Software card (#1550). Same three windows as Contracts above, deliberately.
        's4_sw_title'    => 'Software',
        's4_sw_desc'     => 'Displays software licences renewing within 30 days, within 90 days, and notice periods running out. Licence renewal dates have always been on the record; this is what makes one visible before it lapses.',
        's4_sw_triggers' => '<strong>Red:</strong> Licences renewing within 30 days. <strong>Amber:</strong> Licences renewing within 90 days or notice periods approaching. <strong>Green:</strong> No software renewals requiring attention. The card says so plainly when no renewal dates are recorded at all, rather than reporting all-clear on an empty list.',
        's4_kb_title'    => 'Knowledge',
        's4_kb_desc'     => 'Shows the number of articles overdue for review and lists recently published articles from this week. When no reviews are overdue and the knowledge base is current, the card shows an all-clear message.',
        's4_kb_triggers' => '<strong>Amber:</strong> Articles overdue for review. <strong>Green:</strong> Knowledge base up to date.',
        's4_as_title'    => 'Assets',
        's4_as_desc'     => 'Displays the total number of tracked assets and how many have not been seen in 7 or more days. This helps identify devices that may be offline, decommissioned, or lost.',
        's4_as_triggers' => '<strong>Amber:</strong> Assets not seen in 7+ days. <strong>Green:</strong> All assets recently active.',

        // Section 5 — Auto-refresh
        's5_title' => 'Auto-refresh and manual refresh',
        's5_intro' => 'Watchtower is designed to be a passive monitoring tool that you can leave open in a browser tab throughout the day. The dashboard keeps itself current through automatic refresh cycles.',
        's5_step1' => '<strong>Automatic refresh</strong> &mdash; the dashboard fetches fresh data from all modules every 5 minutes, or as often as you choose under <strong>Preferences &rarr; General &rarr; Watchtower refreshes every</strong> (1, 2, 5, 10 or 15 minutes). You do not need to reload the page or click anything; the cards and status dots update silently in the background.',
        's5_step2' => '<strong>Manual refresh</strong> &mdash; click the <strong>Refresh</strong> button in the top-right corner to fetch the latest data immediately. The button icon spins while the request is in progress, confirming that new data is being loaded.',
        's5_step3' => '<strong>Updated timestamp</strong> &mdash; next to the refresh button, a timestamp shows the last time data was fetched (e.g. "Updated 09:15"). This tells you exactly how current the displayed information is.',
        's5_tip' => 'Keep Watchtower open in a dedicated browser tab for passive monitoring - or on a screen on the wall: sign in a user just for it, choose 1 minute, and it stays signed in and up to date on its own. Every number on a card is a link: a ticket status opens the ticket list on that status, and the rest open their module.',

        // Section 6 — Quick tips
        's6_title' => 'Quick tips',
        's6_tip1_title' => 'Start your day here',
        's6_tip1_desc'  => 'Open Watchtower first thing each morning for a quick operational overview. In seconds you can see if morning checks are done, whether any tickets are urgent, and if all services are healthy.',
        's6_tip2_title' => 'Red dots first',
        's6_tip2_desc'  => 'Address red status dots before anything else. These indicate urgent items that need immediate attention &mdash; failed checks, high-priority tickets, or service outages that are actively impacting users.',
        's6_tip3_title' => 'Click to jump in',
        's6_tip3_desc'  => 'Click any module name on a card to navigate straight to that module. No need to use the main menu or waffle navigation &mdash; Watchtower acts as a direct shortcut to wherever attention is needed.',
        's6_tip4_title' => 'Hit Refresh for the latest',
        's6_tip4_desc'  => 'While the dashboard auto-refreshes every 5 minutes, you can click the Refresh button any time you want the very latest data. Useful after resolving an issue to confirm the status dot has changed.',
        's6_tip5_title' => 'Use it in team meetings',
        's6_tip5_desc'  => 'Project Watchtower onto a screen during stand-ups or operational review meetings. The colour-coded dots make it easy to discuss which areas need attention and assign ownership of amber or red items.',
        's6_tip6_title' => 'Green means all clear',
        's6_tip6_desc'  => 'When every dot on the dashboard is green, your IT operations are in good shape. No urgent tickets, no failed checks, no expiring contracts, and all services operational. That is the goal.',

        // Section 7 — Settings
        's7_title'  => 'Settings',
        's7_intro'  => 'Watchtower → Settings decides which cards appear, in what order, and what each figure is counting. Everything there trims a dashboard that is already correct: leave the whole screen alone and every card is drawn and every status counted, so nothing needs configuring for the numbers to be right.',
        's7_cards_title'  => 'Cards',
        's7_cards_desc'   => 'Turn off any of the thirteen cards your team does not watch, and put the rest in the order your team reads them - drag a card by its handle, use the arrows, or select one and press Alt with an arrow key. The order is the same for everybody; each person still sees only the cards they have access to. Reset order puts the built-in order back. Nothing is lost - each module still shows everything in its own screens.',
        's7_counts_title' => 'Counts',
        's7_counts_desc'  => 'Each count includes every status you have, which is why renaming or adding one keeps working without being listed anywhere. Narrow one only if a card is showing more than you want to read at a glance. Each row is tagged with the module it affects, in that module\'s colour.',
        's7_mc_title'     => 'Which morning checks count as a problem',
        's7_mc_desc'      => 'Nothing in FreeITSM records which of your morning-check statuses is a pass and which is a failure — they are your labels. Until you say, the card treats only the first status in your own order as good, and reports that checks are completed rather than that they passed. Name the ones that mean trouble and it will use that instead.',
        's7_red_title'    => 'Which service problems turn the light red',
        's7_red_desc'     => 'Chosen separately from each impact level\'s "counts as downtime" setting, on purpose: that one decides your uptime percentages, so you should never have to distort your reporting to change a colour here. Left alone it follows those levels, so nothing changes until you say otherwise.',
        's7_paused_title' => 'Paused too long',
        's7_paused_desc'  => 'How many hours a ticket may sit with its SLA clock stopped before Watchtower mentions it. The default is 24.',
    ],
    // Whose work the dashboard is answering about (#58).
    'scope' => [
        'mine'                 => 'Mine',
        'team'                 => 'My team',
        'all'                  => 'Everyone',
        'everyone_tag'         => 'everyone',
        'impersonal_heading'   => 'On “Mine”, cards that have no owner',
        'impersonal_show'      => 'Keep showing them',
        'impersonal_hide'      => 'Hide them',
        'impersonal_note'      => 'Service status, workflows, equipment, the shared calendar, contracts, knowledge, software licences and domains belong to the team rather than to a person, so they cannot narrow to you. Keeping them is the safer answer: a degraded service is the last thing that should disappear because you switched to a personal view.',
        // Discussion #388
        'refresh_heading' => 'Watchtower refreshes every',
        'refresh_minutes' => '{n} min',
        'refresh_note' => 'Sooner suits a screen on the wall: a user signed in just for it stays signed in, and the dashboard updates itself.',
    ],

    // The browser extension's Connect page and its connections (includes/extension_keys.php).
    'extension' => [
        'connect_title'     => 'Connect the browser extension',
        'connect_intro'     => 'The FreeITSM Watchtower extension is asking to connect to your account.',
        'connect_as'        => 'Signed in as {name}.',
        'can_read'          => 'It can read your Watchtower summary - the same as you see on the Watchtower page.',
        'cannot_change'     => 'It cannot change anything, and it cannot see anything you cannot.',
        'can_remove'        => 'You can disconnect it at any time in Preferences -> Browser extension.',
        'allow'             => 'Allow',
        'handing_over'      => 'Connected - returning to the extension.',
        'connect_failed'    => 'Could not connect. Try again.',
        'bad_link'          => 'This link did not come from the FreeITSM browser extension, so nothing has been connected. Open the settings of the extension and click Connect.',
        'not_ready'         => 'Your administrator needs to run Database Verification before the browser extension can connect.',
        'not_allowed'       => 'Your FreeITSM administrator has not allowed you to connect the browser extension. Ask them to allow you on System -> Browser extension.',
        'prefs_heading'     => 'Browser extension',
        'prefs_intro'       => 'The Watchtower extension for Chrome and Edge shows your Watchtower summary in the browser toolbar. Connect it from the extension settings - or make a key here and paste it in.',
        'prefs_none'        => 'No browser is connected to your account.',
        'prefs_used'        => 'Connected {connected} - last used {used}',
        'prefs_never'       => 'never',
        'prefs_remove'      => 'Remove',
        'prefs_remove_confirm' => 'Disconnect this browser? It stops showing Watchtower until you connect it again.',
        'prefs_make'        => 'Key',
        'prefs_make_hint'   => 'Make a key to paste into the extension settings, for a browser where Connect does not work.',
        'prefs_key_once'    => 'Copy this key into the extension settings now - it is shown only once.',
        'unknown_extension' =>'This is not the published FreeITSM extension (its id is {id}). Only allow it if your IT team installed it for you.',
    ],
    'bell' => [
        'unread' => '{n} unread',
        'all_read' => 'All read',
        'empty' => 'Nothing in your bell.',
        'note' => 'Mark them read from the bell in FreeITSM.',
    ],
];
