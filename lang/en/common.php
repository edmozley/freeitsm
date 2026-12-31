<?php
/**
 * English (en) — Common shared UI strings.
 *
 * Used everywhere. Keep it small — module-specific strings belong in lang/en/<module>.php.
 * Other locales mirror this file structure under lang/<locale>/common.php.
 */
return [
    'inventory_source' => 'Source',
    // Every currency dropdown and every amount (includes/money.php +
    // assets/js/money.js, GH #189). Published to the browser by
    // Money::scriptTag(), so a page needs no namespace for them.
    // Click-to-call (System → Integrations → 3CX): the button beside a phone number.
    // GH #569: the ⓘ beside an unfamiliar label (includes/info_tip.php).
    'info_tip' => [
        'more' => 'More about this',
    ],
    // GH #556: the shared task side panel (assets/js/task-side-panel.js).
    'task_panel' => [
        'title'         => 'Task',
        'open_in_tasks' => 'Open in Tasks',
        'close'         => 'Close',
        'not_loaded'    => 'This task could not be opened here - you may not have access to it.',
    ],
    'phone_dial' => [
        'call'       => 'Call',
        'call_title' => 'Call {number}',
    ],
    'currency' => [
        'favourites' => 'Favourites',
        'all'        => 'All currencies',
        'none'       => 'None',
        'retired'    => '{code} - {name} (no longer issued)',
        'unknown'    => '{code} - not a recognised currency',
        'sep'        => 'Separators',
        'symbol'     => 'Symbol',
        'decimals'   => 'Decimal places',
        'dec_std'    => 'As the currency ({n})',
        'dec_0'      => 'None',
        'dec_2'      => 'Two',
    ],
    // The shared "put these in order" control (assets/js/reorder-list.js, GH #187):
    // module order in Preferences, card order in Watchtower settings.
    // The action row under every module header (includes/action_row.php, #185).
    // One word on the button; the tooltip names the thing.
    'action_row' => [
        'new' => 'New',
        // On a phone the row's other buttons fold behind one button (mobile.js, mobile polish).
        'more' => 'More actions',
    ],
    // Custom ticket fields (#179) as the inbox and the portal draw them
    // (assets/js/ticket-fields.js).
    'ticket_fields' => [
        'not_set'   => 'Not set',
        'yes'       => 'Yes',
        'no'        => 'No',
        'heading'   => 'More details',
        'saved'     => 'Saved',
        'required'  => 'Fill in {name}',
    ],
    // The optional module sidebar (#124, includes/app_sidebar.php).
    'sidebar' => [
        'label'     => 'Modules',
        'customise' => 'Choose what is on the sidebar',
        // Beside the icon once names show (#124); the line above is its tooltip.
        'customise_short' => 'Choose',
        'pin'       => 'Pin',
        'unpin'     => 'Unpin',
        'pin_tip'   => 'Keep the sidebar open with names',
        'unpin_tip' => 'Open the sidebar only when you point at it',
        // The arrows that appear when the modules do not all fit (#124).
        'scroll_top'    => 'Scroll to the top',
        'scroll_bottom' => 'Scroll to the bottom',
    ],
    'reorder' => [
        'drag'     => 'Drag to move',
        'up'       => 'Move {name} up',
        'down'     => 'Move {name} down',
        'position' => '{name}, {n} of {total}. Alt and the arrow keys move it.',
        'moved'    => '{name} moved to position {n} of {total}',
    ],
    // Shared "add this calendar to your phone" dialogue
    // (includes/subscribe_modal.php + assets/js/subscribe.js). Only the strings
    // that are genuinely identical for every feed live here; each caller passes
    // its own title, intro and field labels.
    'subscribe' => [
        'insecure'      => 'This system is not using HTTPS, so this link — and everything it shows — travels across the network unprotected every time your calendar refreshes. Ask your administrator to enable HTTPS before using it outside a trusted network.',
        'copied'        => 'Link copied',
        'reset'         => 'Reset',
        'reset_confirm' => 'Every device already subscribed will stop updating until you give it the new link. Continue?',
        'reset_done'    => 'Link reset — the old one no longer works',
    ],
    // "Add to address book" on a person - Tickets → Users and Assets → Users (#133).
    'address_book_add' => [
        'button'        => 'Add to address book',
        'button_named'  => 'Add to {name}',
        'title'         => 'Add to {name}?',
        'intro'         => 'FreeITSM will create a new contact for {person} in {name} and link them to it. From then on {name} is in charge of their contact details.',
        'will_write'    => 'The card will have: {fields}.',
        'will_tag'      => 'It will be tagged "{value}", which is what this address book imports.',
        'will_group'    => 'It will be added to the group "{value}", which is what this address book imports.',
        'checks'        => 'If the address book already has this email address, or the new card would not be picked up by the next import, nothing is kept.',
        'ok'            => 'Add',
        'added'         => 'Added to {name} and linked',
        'failed'        => 'Not added: {error}',
        'field_display_name' => 'name',
        'field_email'        => 'email',
        'field_job_title'    => 'job title',
        'field_department'   => 'department',
        'field_office'       => 'office',
        'field_phone'        => 'phone',
        'field_mobile'       => 'mobile',
    ],
    // Left-panel visibility preference — shared labels reused by every module
    // that has a left panel (settings pages + System → Preferences). Only the
    // identical strings live here; per-module intro/description copy stays in
    // each module's own file.
    // GH #399: a settings page as tabs or as one page with an index and search (assets/js/settings-view.js).
    'settings_view' => [
        'view'      => 'View',
        'tabs'      => 'Tabs',
        'page'      => 'One page',
        'search'    => 'Search settings',
        'none'      => 'No settings match',
        'index'     => 'Settings sections',
        'elsewhere' => 'On another page',
    ],
    'left_panel' => [
        'tab'        => 'Left panel',
        'visibility' => 'Visibility',
        'always'     => 'Always visible',
        'hover'      => 'Show on hover',
        // Discussion #292: a thin strip you click (or press [) to open. Tickets only, for now.
        'click'      => 'Click to open',
    ],

    // Shared AI provider/model/key panel (includes/ai_settings_panel.php),
    // reused by every module's AI settings tab.
    'ai' => [
        'provider'            => 'Provider',
        'provider_anthropic'  => 'Anthropic (Claude)',
        'provider_openai'     => 'OpenAI (GPT)',
        'provider_openrouter' => 'OpenRouter (one key, many models)',
        'openrouter_note'     => 'With OpenRouter, a single key reaches hundreds of models. Note that prompts are routed through OpenRouter\'s service.',

        // Azure OpenAI deployment-based endpoints (discussion #86). Named
        // "Azure OpenAI" rather than "Azure" because Azure hosts a great many
        // things and the distinction matters to the person choosing it.
        'provider_azure'        => 'Azure OpenAI (your own deployment)',
        'azure_note'            => 'Requests go to a deployment in your own Azure subscription rather than to a shared service, so prompts never leave your tenant. Copy all three values from the Azure portal, under your resource\'s Deployments.',
        'azure_endpoint'        => 'Azure endpoint',
        'azure_endpoint_help'   => 'The resource address from the Azure portal. Pasting the deployment\'s whole Target URI is fine too - only the resource part is used.',
        'azure_deployment'      => 'Deployment name',
        'azure_deployment_help' => 'The name YOU gave the deployment, which need not match the model it runs. This replaces the model box — on a deployment endpoint the deployment decides the model.',
        'azure_api_version'     => 'API version',
        'azure_api_version_help'=> 'The api-version at the end of the deployment\'s Target URI - not the date beside the model, which is the model\'s own version. Leave it blank to use 2024-02-01, or enter v1 for Azure\'s newer route.',
        // A custom OpenAI-compatible endpoint (GH #192): Ollama, LM Studio, vLLM...
        'provider_compatible'      => 'OpenAI-compatible (custom endpoint)',
        'compatible_note'          => 'For a model server you run yourself - Ollama, LM Studio, vLLM, LocalAI - or any other service that speaks the OpenAI API. Requests go only to the address below; if it fails, nothing is sent anywhere else. The request comes from the FreeITSM server, so "localhost" means that server (in Docker, the FreeITSM container), not the machine running the model.',
        'compatible_base_url'      => 'Base URL',
        'compatible_base_url_help' => 'The server\'s OpenAI-compatible address, usually ending in /v1 - for Ollama, http://llm-host:11434/v1. FreeITSM adds /chat/completions itself.',
        'compatible_model_help'    => 'The model\'s exact name on that server, for example llama3.1:8b (Ollama: ollama list).',
        'api_key_optional_help'    => 'Optional. Leave blank if the server needs no key. Stored encrypted.',
        'api_key_clear'            => 'Remove the saved key',
        'test_tools_supported'     => 'Tool calling works with this model, so every AI feature can use it.',
        'test_thinking'            => 'This model thinks before it answers. It used up the test\'s small budget on thinking, so FreeITSM asked again with more room - which every feature does by itself. It works, but each answer costs more tokens and takes longer.',
        'test_tools_not_used'      => 'The model answered but did not call the test tool. The war room bot and the Projects assistant need tool calling and may not work well with it.',
        'test_tools_unsupported'   => 'Tool calling did not work with this model. Everything else can use it, but the war room bot and the Projects assistant need tool calling.',
        'model'               => 'Model',
        'model_placeholder'   => 'Type or pick a model…',
        'model_set'           => 'Model',
        'loading_models'      => 'Loading model list…',
        'no_models'           => 'No matching models — you can type any model id',
        'openrouter_pricing'  => 'Prices shown per 1M tokens (in / out).',
        'models_stale'        => 'cached',
        'api_key'             => 'API key',
        'api_key_help'        => 'Stored encrypted. Leave blank to keep the saved key.',
        'api_key_set'         => 'A key is saved. Leave blank to keep it.',
        'verify_ssl'          => 'Verify SSL certificate',
        'verify_ssl_help'     => 'Leave on in production. Turn off only if your server can\'t validate the provider\'s certificate.',
        'save'                => 'Save',
        'test'                => 'Test',
        'testing'             => 'Testing…',
        'test_ok'             => 'Connection OK',
        'test_failed'         => 'Test failed',
        'debug_link'          => 'See exactly what was sent and what came back (debug tool D014)',
        'saved'               => 'Saved',
        'save_failed'         => 'Failed to save',
    ],

    // Buttons
    'save'         => 'Save',
    'cancel'       => 'Cancel',
    'delete'       => 'Delete',
    'add'          => 'Add',
    'edit'         => 'Edit',
    'remove'       => 'Remove',
    'close'        => 'Close',
    'dismiss'      => 'Dismiss',
    'note_code' => [
        'label' => 'Code',
        'continue' => 'Continue',
        'plain' => 'Convert to text',
        'copy_failed' => 'Copy failed',
    ],
    'copy'         => 'Copy',
    'copied'       => 'Copied',
    'retry'        => 'Retry',
    'export'       => 'Export',
    'back'         => 'Back',
    'open'         =>  'Open',
    'apply'        => 'Apply',

    // Confirm / state
    'yes'          => 'Yes',
    'no'           => 'No',
    'ok'           => 'OK',
    'loading'      => 'Loading...',
    'saving'       => 'Saving...',
    'saved'        => 'Saved',
    'unsaved'      => 'Unsaved',
    'unsaved_changes' => 'Unsaved changes',
    'failed'       => 'Failed',

    // Time / units (often inlined)
    'just_now'     => 'just now',
    'today'        => 'Today',
    'yesterday'    => 'Yesterday',

    // Form helpers
    'required'     => 'Required',
    'optional'     => 'Optional',
    'select_one'   => 'Select…',
    'search'       => 'Search',
    'filter'       => 'Filter',
    // #659 follow-up: the small (?) beside Directory groups, Chosen people groups and Observers - opens Tickets help on groups from the directory.
    'groups_help'  => 'How groups fit together',

    // Errors
    'error_generic'        => 'Something went wrong.',
    'error_network'        => 'Network error',
    'error_not_logged_in'  => 'You need to be logged in.',

    // Home / landing page (index.php)
    // ── The shared OK/Cancel dialog (assets/js/confirm.js) ──────────────
    // Only the DEFAULTS live here. Every caller passes its own title and
    // message, and those are translated where they are written.
    'confirm_dialog' => [
        'title' => 'Confirm',
    ],

    // ── CMDB references in delete dialogs (assets/js/cmdb-ref-summary.js, GH #312)
    // Shown inside the confirm dialog before deleting a person, team, location,
    // supplier or contract that CMDB items point at. Each sentence is its own
    // line; the item names ("Web01 (Owner), DB02 (Owner)") go on the line
    // after points_*, with `more` on the end when there are too many to list.
    'cmdb_refs' => [
        'points_one'    => '1 configuration item points at this record.',
        'points_other'  => '{count} configuration items point at this record.',
        'more'          => 'and {count} more',
        'hidden_one'    => '1 of them is in a company you cannot see.',
        'hidden_other'  => '{count} of them are in companies you cannot see.',
        'removed_one'   => 'After the delete, that item will show "(removed)" instead.',
        'removed_other' => 'After the delete, those items will show "(removed)" instead.',
    ],

    // ── Command palette (assets/js/command-palette.js) ──────────────────
    // Loaded from the waffle menu on every in-app page, so it uses tf() and
    // carries its own English: not every one of those pages exports
    // window.translations, and a palette showing "common.palette.search_ph"
    // would be worse than one showing English.
    'palette' => [
        'aria_dialog'   => 'Command palette',
        'links'         => 'Links',   // discussion #599: the launcher's links, in the palette
        'search_ph'     => 'Search tickets, assets, items — or jump to a module…',
        'hint_navigate' => 'navigate',
        'hint_open'     => 'open',
        'hint_close'    => 'close',
        'cmd_theme'     => 'Toggle dark mode',
        'cmd_signout'   => 'Sign out',
        'doc_details'   => 'Document details',
        'no_matches'    => 'No matches for “{q}”',
        'type_to_search' => 'Type to search',
        'global_search'  => 'Search everything',       // Global Search, when switched on
        'see_all'        => 'See all results for “{q}”',

        // The tag on a single result row.
        'type_ticket'    => 'Ticket',
        'type_change'    => 'Change',
        'type_problem'   => 'Problem',
        'type_article'   => 'Article',
        'type_contract'  => 'Contract',
        'type_domain'    => 'Domain',
        'type_project'   => 'Project',
        'type_person'    => 'Person',
        'type_company'   => 'Company',
        'type_supplier'  => 'Supplier',
        'type_purchase_order' => 'Purchase order',
        'type_shipment'  => 'Shipment',   // Logistics (#554)
        'type_news_story' => 'News story',
        'type_major_incident' => 'Major incident',
        'type_supplier_contact' => 'Supplier contact',
        'type_ci'        => 'Config item',
        'type_asset'     => 'Asset',
        'type_document'  => 'Document',

        // The heading above a group of results.
        'group_ticket'    => 'Tickets',
        'group_change'    => 'Changes',
        'group_problem'   => 'Problems',
        'group_knowledge' => 'Knowledge',
        'group_contract'  => 'Contracts',
        'group_domain'    => 'Domains',
        'group_project'   => 'Projects',
        'group_person'    => 'People',
        'group_company'   => 'Companies',
        'group_supplier'  => 'Suppliers',
        'group_supplier_contact' => 'Supplier contacts',
        'group_purchase_order' => 'Purchase orders',
        'group_shipment'  => 'Shipments',
        'group_news_story' => 'News',
        'group_major_incident' => 'Major incidents',
        'group_asset'     => 'Assets',
        'group_ci'        => 'Configuration items',
        'group_document'  => 'Documents',
        // These three say WHERE the match was, not what the thing is.
        'group_in_tickets'   => 'Found inside tickets',
        'group_in_articles'  => 'Found inside articles',
        'group_in_documents' => 'Found inside documents',
    ],

    'home' => [
        'header_title'     => 'Service Desk',
        'browser_title'    => 'Service Desk - ITSM',
        'welcome_heading'  => 'What would you like to do?',
        'welcome_subtitle' => 'Select a module to get started',
        'footer'           => 'Service Desk ITSM',
    ],

    // Waffle module-switcher panel (shared header)
    // A Read only grant (#180): the analyst can see this module but not change it.
    'module_read_only'       => 'You have read-only access to this module.',
    'module_read_only_badge' => 'Read only',

    'waffle' => [
        'title' => 'ITSM Modules',
        // The recent trail (#124). "Recent" rather than "History": history is a
        // record of what happened, and this is a way back to it.
        'tab_modules'  => 'Modules',
        'home'         => 'Home',   // GH #668: the landing page, every module on one page
        'form_approvals' => 'Form approvals',   // a catalogue approver without the Forms module (#180)
        'tab_recent'   => 'Recent',
        // GH #591: the other tools a team uses, set under System -> Links
        'tab_links'    => 'Links',
        'links_search'   => 'Search links',   // discussion #599
        'my_links'       => 'My links',       // discussion #599 stage 2: a person's own links, first in the Links tab
        'my_links_edit'  => 'Edit',
        'shared_links'   => 'Shared links',   // the ungrouped shared links, once My links are above them
        'link_opens'   => '{name} - opens in a new tab',
        'trail_search' => 'Search your trail',
        'trail_loading' => 'Loading…',
        // Shown before anybody has opened a record. It says what the pane WILL
        // hold rather than that it is empty, because an empty list with no
        // explanation reads as something that is broken.
        'trail_empty'  => 'Records you open will appear here, grouped by the module you were in.',
        'trail_no_matches' => 'Nothing in your trail matches that.',
        'trail_unavailable' => 'Run Database Verification in System to switch this on.',
    ],

    // Per-module display name + one-line description.
    // Used by the home cards (name + description tooltip) and the waffle panel (name only).
    'modules' => [
        'watchtower'     => ['name' => 'Watchtower',  'description' => 'Unified attention dashboard across all modules'],
        'tickets'        => ['name' => 'Tickets',     'description' => 'Manage support requests, emails, and user issues'],
        'assets'         => ['name' => 'Assets',      'description' => 'Track IT assets and user assignments'],
        'knowledge'      => ['name' => 'Knowledge',   'description' => 'Create and browse knowledge base articles'],
        'changes'        => ['name' => 'Changes',     'description' => 'Plan, track and manage IT changes'],
        'problems'       => ['name' => 'Problem Management', 'name_short' => 'Problems', 'description' => 'Track the root cause behind recurring incidents'],
        'major-incidents' => ['name' => 'Major incidents', 'description' => 'Declare and run a major incident - roles, a single timeline, communication and the review afterwards'],
        'news'           => ['name' => 'News', 'description' => 'Write news stories for the self-service portal, aimed at the people they are for'],
        'calendar'       => ['name' => 'Calendar',    'description' => 'Track events, deadlines and schedules'],
        'morning-checks' => ['name' => 'Checks',      'description' => 'Record daily infrastructure checks'],
        'reporting'      => ['name' => 'Reporting',   'description' => 'View system logs and analytics'],
        'software'       => ['name' => 'Software',    'description' => 'Browse software inventory and licensing'],
        'forms'          => ['name' => 'Forms',       'description' => 'Design custom forms and view submissions'],
        'access'         => ['name' => 'Access',      'description' => 'Who has access to what - access services, their owners and the directory groups behind them'],
        'contracts'      => ['name' => 'Contracts',   'description' => 'Manage suppliers, contacts and contracts'],
        'purchase-orders' => ['name' => 'Purchase orders', 'description' => 'Register, track and find purchase orders you receive or issue, with their documents'],
        'logistics' => ['name' => 'Logistics', 'description' => 'Send, collect and move assets - couriers, tracking, and where each asset is while it travels'],   // #554
        'domains'        => ['name' => 'Domains',     'description' => 'Track domain names, renewals, DNS, email security and certificates'],
        'files'          => ['name' => 'Files',       'description' => 'Share files and folders securely, with a record of who opened what and when'],
        'people'         => ['name' => 'People',      'description' => 'Everything about a person or a company, from every module, on one page'],
        'starters'       => ['name' => 'Starters & leavers', 'description' => 'Everything that has to happen when someone joins, moves or leaves - tasks, kit and accounts, from one checklist'],
        'service-status' => ['name' => 'Status',      'description' => 'Monitor service health and track incidents'],
        'war-room'       => ['name' => 'War room',    'description' => 'Fallback chat for when Teams or Slack is unavailable'],
        'wiki'           => ['name' => 'Wiki',        'description' => 'Browse auto-generated codebase documentation'],
        'lms'            => ['name' => 'LMS',         'description' => 'Learning Management System with SCORM course player'],
        'process-mapper' => ['name' => 'Processes',   'description' => 'Visual flowchart and process mapping tool'],
        'checklists'     => ['name' => 'Checklists',  'description' => 'Step-by-step checklists and SOPs you can run against a ticket or task'],
        'tasks'          => ['name' => 'Tasks',       'description' => 'Kanban board and list view for tracking tasks'],
        'projects'       => ['name' => 'Projects',    'description' => 'Plan and run IT projects, built on your tasks and linked to everything else'],
        'cmdb'           => ['name' => 'CMDB',        'description' => 'Configuration Management Database'],
        'network-mapper' => ['name' => 'Network',     'description' => 'Design and document network diagrams'],
        'workflow'       => ['name' => 'Workflows',   'description' => 'Cross-module automation — triggers, conditions, actions'],
        'system'         => ['name' => 'System',      'description' => 'System administration and configuration'],
    ],

    // Account / user menu in the shared header
    // The global notification bell (discussion #55). Event descriptions are
    // resolved when the bell renders, not when the row is written, so a
    // notification reads in the LANGUAGE OF WHOEVER IS READING IT rather than
    // whoever happened to trigger it.

    // GH #201: the link between an asset and its configuration item - the same card on
    // the asset page and the CI page (assets/js/ci-asset-link.js).
    'ci_link' => [
        'title_asset'              => 'Configuration item',
        'title_cmdb'               => 'Asset',
        'module_cmdb'              => 'the CMDB',
        'module_assets'            => 'Assets',
        'none_ci'                  => 'No configuration item.',
        'none_asset'               => 'No asset.',
        'link'                     => 'Link',
        'replace'                  => 'Replace',
        'unlink'                   => 'Unlink',
        'cancel'                   => 'Cancel',
        'loading'                  => 'Loading...',
        'not_ready'                => 'Run Database Verification to use links between assets and configuration items.',
        'restricted_heading_ci'    => 'Linked configuration item - restricted',
        'restricted_heading_asset' => 'Linked asset - restricted',
        'restricted_ci'            => 'a restricted configuration item',
        'restricted_asset'         => 'a restricted asset',
        'no_access'                => 'Linking is not available because you cannot open {module}.',
        'from_asset'               => 'From the asset',
        'field_type'               => 'Type',
        'field_manufacturer'       => 'Manufacturer',
        'field_model'              => 'Model',
        'field_serial'             => 'Serial number',
        'field_asset_tag'          => 'Asset tag',
        'field_status'             => 'Status',
        'field_location'           => 'Location',
        'field_freshness'          => 'Inventory',
        'fresh_current'            => 'Current',
        'fresh_stale'              => 'Stale',
        'fresh_failed'             => 'Last read failed',
        'fresh_none'               => 'Nothing reports this asset',
        'last_seen'                => 'last seen {when}',
        'linked_by'                => 'Linked {by}',
        'by'                       => 'by {name}',
        'by_system'                => 'automatically',
        'via_api'                  => 'REST: {key}',
        'history'                  => 'Link history',
        'live'                     => 'Linked now',
        'made_on'                  => '(made on {name}, since merged)',
        'reason_unlinked'          => 'Unlinked',
        'reason_replaced'          => 'Replaced',
        'reason_ci_deleted'        => 'Configuration item deleted',
        'reason_asset_merged'      => 'Ended when two assets were merged',
        'pick_ci'                  => 'Search configuration items...',
        'pick_asset'               => 'Search assets by name, serial or asset tag...',
        'already_linked'           => 'already linked',
        'no_results'               => 'Nothing matches.',
        'replace_title'            => 'Replace the link?',
        'replace_body'             => 'Replacing ends that link - it stays in the link history - and links {name} instead. Nothing is deleted.',
        'unlink_title'             => 'Unlink?',
        'unlink_body'              => 'The link to {name} ends and stays in the link history. Both records are kept.',
        'linked'                   => 'Linked',
        'unlinked'                 => 'Unlinked',
        'unchanged'                => 'Already linked',
        'failed'                   => 'The link could not be saved.',
        'impact_show'              => 'Show',
        'create'                   => 'Create linked CI',
        'create_title'             => 'New {class} linked to this asset',
        'create_matches'           => 'These already exist with the same name. A name alone does not prove it is the same equipment - link one if it is.',
        'create_link_instead'      => 'Link this one instead',
        'create_name'              => 'Name',
        'create_go'                => 'Create',
        'create_anyway'            => 'Create a new one',
        'create_unmapped'          => 'This asset\'s type is not mapped to a CMDB class.',
        'created'                  => 'Configuration item created and linked',
        'impact_diagram'           => 'Open as diagram',
        'impact_diagram_empty'     => 'Nothing would be affected, so there is nothing to draw.',
        'impact_some'              => 'If this failed, affected: {n}',
        'impact_some_more'         => 'If this failed, affected: at least {n}',
        'impact_none'              => 'If this failed: nothing else in the CMDB depends on it.',
        'impact_unconfigured'      => 'If this failed: nothing is set to carry impact in the CMDB yet.',
        'impact_graded'            => 'If this failed: {summary}',
        'grade_affected'           => 'affected',
        'grade_may_be_interrupted' => 'may be interrupted',
        'grade_redundancy_reduced' => 'redundancy reduced',
        'grade_unknown'            => 'unknown',
    ],

    // The documents panel, shared by every module that attaches files or links
    // to a record. Lives in `common` because it belongs to no single module.
    // Pick a file from Files (GH #303) - assets/js/files-picker.js
    'files_picker' => [
        'title'         => 'Choose a file from Files',
        'search'        => 'Search all of Files',
        'documents'     => 'Documents',
        'col_name'      => 'Name',
        'col_size'      => 'Size',
        'col_modified'  => 'Modified',
        'link'          => 'Link',
        'copy'          => 'Copy',
        'cancel'        => 'Cancel',
        'link_tip'      => 'A link: opened through Files, under its folder\'s permissions, always the latest version',
        'copy_tip'      => 'A copy of the current version, readable by everyone who can see it',
        'none_selected' => 'Choose a file',
        'empty'         => 'This folder has no files.',
        'no_match'      => 'No files match that you can open.',
        'no_folders'    => 'There is no folder in Files you can open.',
        'pick_folder'   => 'Open a folder on the left, or search.',
        'results_for'   => 'Results for "{q}"',
    ],
    // Save to Files (GH #303) - assets/js/save-to-files.js
    'save_to_files' => [
        'title'          => 'Save to Files',
        'loading'        => 'Loading...',
        'folder'         => 'Folder',
        'filter'         => 'Type to narrow the list',
        'ticket_folder'  => 'In a folder for this ticket',
        'save'           => 'Save',
        'cancel'         => 'Cancel',
        'close'          => 'Close',
        'saving'         => 'Saving...',
        'saved'          => 'Saved as "{name}".',
        'open'           => 'Open in Files',
        'conflict'       => 'This folder already has a file called "{name}".',
        'no_folders'     => 'There is no folder in Files you can save into. Ask for Upload on a folder.',
        'choice_version' => 'New version',
        'choice_rename'  => 'Keep both',
        'choice_overwrite' => 'Overwrite',
        'choice_skip'    => 'Skip',
    ],
    // Email a report to yourself (5.3.0) - assets/js/email-report.js
    'email_report' => [
        'sent'          => 'Emailed to {email}.',
        'not_signed_in' => 'You are no longer signed in. Sign in again and retry.',
        'bad_request'   => 'The report could not be sent.',
        'not_pdf'       => 'Only a PDF can be emailed this way.',
        'too_large'     => 'The report is too large to email (the limit is 3 MB). Download it instead.',
        'no_email'      => 'Your account has no valid email address. Add one in My Account, or download the report instead.',
        'no_mailbox'    => 'Email is not set up on this system. Download the report instead.',
        'send_failed'   => 'The email could not be sent. The reason is in the email send log.',
        'network'       => 'The report could not be sent - the server did not answer.',
    ],
    'documents' => [
        'heading'        => 'Documents',
        'count_one'      => '1 document',
        'count_many'     => '{n} documents',
        'none'           => 'No documents attached yet.',
        'drop'           => 'Drop a file here, or click to choose one',
        'drop_or'        => 'or paste a link to it in your document system below',
        'link_url'       => 'https://link-to-your-document',
        'link_title'     => 'What is it? (optional)',
        'add_link'       => 'Add link',
        'open'           => 'Open',
        'download'       => 'Download',
        'remove'         => 'Remove',
        'remove_confirm' => 'Remove "{name}" from this record?',
        // Said only when that was the LAST place it was attached. Everywhere else
        // "Remove" means detach, and the file stays where others can still see it.
        'removed_last'   => 'That was the last place it was attached, so the document has been deleted.',
        'also_on'        => 'Also on {label}',
        'uploading'      => 'Uploading…',
        'show_more'      => 'Show more',
        'failed'         => 'Something went wrong.',
        'by'             => 'by {name}',
        'loading'        => 'Loading…',
        'close'          => 'Close',
        // The ⓘ dialogue: where a document is attached, and whether it is searchable.
        'info_title'     => 'Document details',
        'attached_to'    => 'Attached to',
        'attached_none'  => 'Not attached to anything you can see.',
        // A COUNT, never a name — it says the document is more widely attached
        // than you can see, which matters before you attach it somewhere new,
        // and identifies nothing.
        'attached_hidden' => 'And {n} other record(s) you do not have access to.',
        'kind_link'      => 'A link to an external document',
        // "Not indexed yet" and "nothing readable in it" look identical without this.
        'idx_ok'          => 'Searchable — {n} characters of text indexed.',
        'idx_pending'     => 'Not searchable yet — the text is still being read.',
        'idx_unsupported' => 'Its contents cannot be read, so only its name and description are searchable.',
        'idx_failed'      => 'Its contents could not be read.',
        // Attaching an existing document: the other half of the join table.
        'find_existing'   => 'Or attach a document already in FreeITSM — start typing its name',
        'find_none'       => 'No documents match, that you can see and that are not already here.',
        // GH #303: files from Files
        'from_files'        => 'In Files',
        'attach_link'       => 'Link',
        'attach_copy'       => 'Copy',
        'attach_link_title' => 'Attach a link - opened through Files, under its folder permissions',
        'attach_copy_title' => 'Attach a copy of the current version - readable by everyone who can see this',
        'kind_files'        => 'In Files',
        'files_no_access'   => 'A file in Files you do not have access to',
        'files_gone'        => 'A file that has been deleted from Files',
        'save_to_files'     => 'Save to Files',
        'from_files'        => 'From Files',
        // Shown against each candidate, because attaching WIDENS who can read it.
        'currently_on'    => 'currently on {where}',
        // The Help Centre - knowledge articles only (GH #177).
        'hc_customer'     => 'Customers who can read this article in the Help Centre can download the documents marked Shown.',
        'hc_internal'     => 'Customers cannot read this article, so none of its documents are in the Help Centre.',
        'hc_verify'       => 'Run System → Database Verification to choose which documents customers can download.',
        'hc_how'          => 'How this works',
        'hc_shown'        => 'Shown in Help Centre',
        'hc_hidden'       => 'Hidden from Help Centre',
        'hc_show'         => 'Show',
        'hc_hide'         => 'Hide',
    ],

    // GH #267: live updates (assets/js/live-pulse.js).
    'live' => [
        'updated' => 'Updated by someone else just now.',
        'refresh' => 'Refresh',
        // GH #501: the session ended while the page was open.
        'signed_out' => 'You have been signed out, so this page has stopped updating.',
        'sign_in'    => 'Sign in',
    ],
    'interface_labels' => [
        'asset' => 'Asset',
        'folders' => 'Folders',
        'ticket_ref' => 'Ticket reference',
        'failed_to_load_teams' => 'Failed to load teams.',
        'war_room_notifications' => 'War room notifications',
        'war_room' => 'War room',
        'failed_to_load_mfa_status' => 'Failed to load MFA status',
        'mfa_is_enabled' => 'MFA is enabled',
        'enter_your_password' => 'Enter your password',
        'your_account_is_protected_with_a_time_based' => 'Your account is protected with a time-based one-time password (TOTP). You will be asked for a code from your authenticator app each time you log in.',
        'to_disable_mfa_enter_your_password_below' => 'To disable MFA, enter your password below:',
        'disable_mfa' => 'Disable MFA',
        'mfa_is_not_enabled' => 'MFA is not enabled',
        'add_an_extra_layer_of_security_by_setting_up' => 'Add an extra layer of security by setting up a time-based one-time password (TOTP) with an authenticator app like Google Authenticator or Microsoft Authenticator.',
        'set_up_mfa' => 'Set Up MFA',
        'generating_secret' => 'Generating secret...',
        'qr_generation_failed_use_the_manual_key_belo' => 'QR generation failed. Use the manual key below.',
        'step_1' => 'Step 1:',
        'scan_this_qr_code_with_your_authenticator_ap' => 'Scan this QR code with your authenticator app',
        'or_enter_this_key_manually_in_your_authentic' => 'Or enter this key manually in your authenticator app',
        'step_2' => 'Step 2:',
        'enter_the_6_digit_code_from_your_app_to_veri' => 'Enter the 6-digit code from your app to verify',
        'verify' => 'Verify',
        'failed_to_start_mfa_setup' => 'Failed to start MFA setup',
        'please_enter_a_6_digit_code' => 'Please enter a 6-digit code',
        'mfa_has_been_enabled_successfully' => 'MFA has been enabled successfully',
        'verification_failed' => 'Verification failed',
        'password_is_required' => 'Password is required',
        'mfa_has_been_disabled' => 'MFA has been disabled',
        'failed_to_disable_mfa' => 'Failed to disable MFA',
    ],
    'notifications' => [
        'title'       => 'Notifications',
        'aria'        => 'Notifications',
        'mark_all'    => 'Mark all read',
        // Clearing is separate from reading: "read" silences the badge and keeps
        // the row, "clear" deletes it (discussion #111).
        'clear_all'         => 'Clear all',
        'clear_one'         => 'Clear this notification',
        'clear_one_title'   => 'Clear this notification?',
        'clear_one_msg'     => 'It will be removed from your bell for good. This cannot be undone.',
        'clear_title'       => 'Clear notifications?',
        'clear_msg'         => 'This removes them from your bell for good. It cannot be undone.',
        'clear_msg_read'    => 'This removes read notifications from your bell for good. It cannot be undone.',
        'clear_unread'      => 'Also clear the {n} you have not read yet',
        'clear_unread_one'  => 'Also clear the 1 you have not read yet',
        'clear_ok'          => 'Clear',
        'clear_failed'      => 'Could not clear notifications.',
        'clear_nothing'     => 'Nothing to clear — all of these are unread.',
        'empty'       => 'Nothing new.',
        'desktop_more' => 'And {n} more new notifications',
        'loading'     => 'Loading…',
        'load_failed' => 'Could not load notifications.',
        'jump_end'    => 'Jump to the end',
        'jump_top'    => 'Back to the top',
        'someone'     => 'Someone',
        // GH #365: named after "by" when no person did it.
        'actor_workflow' => 'the workflow "{name}"',
        'actor_system' => 'FreeITSM',
        'actor_email' => 'email',
        // The bell's (i) panel - "why is this here?" (5.8.0).
        'explain' => [
            'info' => 'Why is this here?',
            'title' => 'Why this is here',
            'loading' => 'Loading...',
            'failed' => 'Could not load the explanation.',
            'by' => 'Done by',
            'how' => 'How',
            'when' => 'When',
            'why' => 'Why you',
            'history' => 'Ticket history',
            'workflows' => 'Workflows then',
            'auto' => 'automatic',
            'via_api' => 'through the REST API',
            'by_system' => 'System (automatic)',
            'by_former' => 'a former analyst',
            'hist_by' => 'by {who}',
            'hist_note' => 'a note',
            'hist_email' => 'an email',
            'agrees' => 'The ticket history agrees.',
            'differs' => 'The ticket history says {who} made this change.',
            'grouped' => '{n} updates were merged into this one row; this explains the latest.',
            'old_row' => 'Written before 5.8.0: only a name was kept, not what made the change.',
            'source' => [
                'screen' => 'Changed on screen',
                'portal' => 'In the self-service portal',
                'api' => 'Through the REST API',
                'workflow' => 'By a workflow',
                'mail_import' => 'When new mail arrived',
                'scheduled' => 'By a scheduled job',
            ],
            'reason' => [
                'new_owner' => 'It was assigned to you',
                'ticket_owner' => 'You own this ticket',
                'team_member' => 'You are in the team it was handed to',
                'watcher' => 'You are watching this ticket',
                'task_owner' => 'You own this task',
                'task_involved' => 'You are involved in this task',
                'project' => 'Projects names you for this',
                'domain_owner' => 'You own this domain',
                'owner' => 'It is yours',
                'unknown' => 'Not recorded',
            ],
            'hist_notes' => [
                'no_access' => 'You can no longer see this ticket.',
                'not_found' => 'No matching line in the ticket history.',
                'none' => 'This kind of notification has no line in the ticket history.',
            ],
        ],
        'history_field' => [
            'owner' => 'owner',
            'team' => 'team',
            'status' => 'status',
            'priority' => 'priority',
            'ticket created' => 'ticket created',
        ],
        'just_now'    => 'just now',
        'minutes'     => '{n}m ago',
        'hours'       => '{n}h ago',
        'days'        => '{n}d ago',
        // ⚠️ NESTED BY ENTITY, not keyed by the literal event name. I18n::t()
        // splits the key on EVERY dot, so a flat 'ticket.assigned' key here is
        // unreachable — the lookup silently misses and the bell falls back to
        // showing a bare name with no explanation of what happened.
        // Event types are 'ticket.assigned' etc, so 'event.' . $type resolves
        // through this nesting exactly as intended.
        'event' => [
            'ticket' => [
                'assigned'         => 'Assigned to you by {actor}',
                'team_assigned'    => 'Handed to your team by {actor}',
                'reassigned'       => '{actor} reassigned it',   // GH #277: to a watcher
                'reply_received'   => 'The requester replied',
                'note_added'       => '{actor} added a note',
                'status_changed'   => '{actor} changed the status',
                'priority_changed' => '{actor} changed the priority',
                'created'          => 'Raised by {actor}',
            ],
            'sla' => [
                'warning'  => 'Approaching its SLA target',
                'breached' => 'SLA target breached',
            ],
            'task' => [
                'assigned'  => 'Assigned to you by {actor}',
                'created'   => '{actor} created a task for you',
                'completed' => '{actor} completed a task',
                // These had no wording, so the bell showed the task's title and nothing
                // else - and nothing at all when no person did it (a repeat, a workflow).
                'status_changed'        => '{actor} moved it to {to}',
                'status_changed_plain'  => '{actor} changed the status',
                'due_date_changed'      => '{actor} changed the due date to {to}',
                'due_date_changed_plain'=> '{actor} changed the due date',
                'comment_added'         => '{actor} added a comment',
                'collaborator_added'    => '{actor} added you to it',
                'collaborator_removed'  => '{actor} took you off it',
            ],
            'domain' => [
                'expiring'     => 'A domain you own is due for renewal',
                'ssl_expiring' => 'A certificate on your domain is expiring',
                'changed'      => 'Something changed on a domain you own',
                'finding_review_due' => 'An accepted finding on your domain is due for review',
                'certificate_issued' => 'A certificate with a new host name or issuer was issued for your domain',
            ],
            'api' => [
                'security' => 'An API key needs your attention',
            ],
            'project' => [
                'health_changed'     => 'The health of a project you manage changed',
                'tolerance_breached' => 'A project you manage went beyond a tolerance',
                'stage_due'          => 'A stage of a project you manage ends soon',
                'stage_closed'       => 'A stage of a project you manage closed',
                'milestone_due'      => 'A milestone of a project you manage is coming up',
                'milestone_missed'   => 'A milestone of a project you manage was missed',
                'milestone_reached'  => 'A milestone of a project you manage was reached',
                'raid_escalated'     => 'Something on a project you manage was escalated',
                'change_raised'      => 'A change request was raised on a project you manage',
                'change_decided'     => 'A change request on a project you manage was decided',
                'proposal_submitted' => 'A project proposal is waiting for your approval',
                'proposal_decided'   => 'A project you proposed was approved or rejected',
                'benefit_review_due' => 'A project benefit is due for review',
                'signoff_requested'  => 'Your sign-off is needed at a project gate',
                'tasks_overdue'      => 'Overdue tasks on a project you manage',
                'approval_stalled'   => 'Something on a project is still waiting for your decision',
                'report_drafted'     => 'A scheduled report on a project you manage is drafted',
            ],
            // The help assistant (wiki Help-Assistant-Design) - administrators only.
            'help' => [
                'unanswered' => 'The help assistant could not answer a question',
            ],
            'consumable' => [
                'low_stock' => 'Running low - time to reorder',
            ],
            'knowledge' => [
                'review_due' => 'Knowledge articles are due for review',   // GH #469
                'feedback'   => 'Feedback on an article you own',   // GH #468
            ],
            'catalogue_request' => [
                'awaiting' => 'A request is waiting for your approval',   // GH #160
            ],
            'purchase_order' => [   // 7.0.0 PO stage 2
                'awaiting' => 'A purchase order is waiting for your approval',
                'decided'  => 'A purchase order you sent has been decided',
            ],
            'major_incident' => [
                'role'  => 'You were given a role on a major incident',
                'ended' => 'A major incident you hold a role on has ended',
                'update_due' => 'The next update on a major incident is due',
                'review' => 'A major incident review is yours to write',
                'suggested' => 'Something may be a major incident',
            ],
            'shipment' => [   // Logistics #554
                'delivered' => 'A shipment you created was delivered - confirm it was received',
                'exception' => 'A shipment you created has a delivery exception',
            ],
            'news_story' => [   // News (wiki News-Design)
                'published' => 'A news story you wrote was published',
                'withdrawn' => 'A news story you wrote was withdrawn',
            ],
            // Storage series N1 - administrators only.
            'storage' => [
                'changed' => 'Where stored files are kept has changed',
            ],
            'access' => [
                'change_failed' => 'An access change failed',   // GH #505
                'given'         => 'You have been given access',   // GH #572
                'emergency_add' => 'Somebody was added to a service you own in an emergency',   // GH #574
            ],
            'problem' => [
                'resolved' => 'A problem linked to your tickets was resolved',   // GH #513
            ],
            'hyperv' => [
                'collector' => 'A Hyper-V collector needs your attention',
            ],
            'portal' => [
                'registration_pending' => 'Somebody is waiting to be let into the portal',
            ],
            'reply_template' => [
                'suggested' => 'A reply template was suggested for everyone',   // GH #564
                'decided'   => 'Your suggested reply template was decided',      // GH #564
            ],
        ],
        // Labels for the per-type switches on the Preferences page. Same nesting
        // rule as above, and for the same reason.
        'pref' => [
            'ticket' => [
                'assigned'         => 'A ticket is assigned to me',
                'team_assigned'    => 'A ticket is handed to one of my teams',
                'reassigned'       => 'A ticket I watch is reassigned',
                'reply_received'   => 'A requester replies to my ticket, or one I watch',
                'note_added'       => 'Someone adds a note to my ticket, or one I watch',
                'status_changed'   => 'Someone changes the status of my ticket, or one I watch',
                'priority_changed' => 'Someone changes the priority of my ticket, or one I watch',
                'created'          => 'A ticket is raised',
            ],
            'sla' => [
                'warning'  => 'My ticket, or one I watch, is approaching its SLA target',
                'breached' => 'My ticket, or one I watch, breaches its SLA target',
            ],
            // ⚠️ "on a task I am on" rather than "my task": since GH #89 these
            // reach the owner AND everybody listed as Involved, so wording them
            // as ownership would be wrong for most of the people reading them.
            'task' => [
                'assigned'            => 'A task is assigned to me',
                'created'             => 'A task is created for me',
                'completed'           => 'A task I am on is completed',
                'collaborator_added'  => 'I am added to a task',
                'collaborator_removed'=> 'I am taken off a task',
                'comment_added'       => 'Someone comments on a task I am on',
                'status_changed'      => 'Someone changes the status of a task I am on',
                'due_date_changed'    => 'Someone changes the due date of a task I am on',
            ],
            'domain' => [
                'expiring'     => 'A domain I own is approaching its expiry date',
                'ssl_expiring' => 'A certificate on a domain I own is approaching expiry',
                'changed'      => 'Name servers, registrar, locks or mail records change on a domain I own',
                'finding_review_due' => 'A security finding accepted on a domain I own reaches its review date',
                'certificate_issued' => 'Certificate Transparency finds a certificate for a new host name, or from a new issuer, on a domain I own (not routine renewals)',
            ],
            'api' => [
                'security' => 'An API key downloads a lot of documents, reaches its limit, or is used from a new address or where or when it may not be (administrators)',
            ],
            'project' => [
                'health_changed'     => 'The health of a project I manage changes',
                'tolerance_breached' => 'A project I manage goes beyond a time or risk tolerance',
                'stage_due'          => 'A stage of a project I manage ends in 7 days, and the day before',
                'stage_closed'       => 'A stage of a project I manage closes',
                'milestone_due'      => 'A milestone of a project I manage is 7 days away, and the day before',
                'milestone_missed'   => 'A milestone of a project I manage passes without being reached',
                'milestone_reached'  => 'A milestone of a project I manage is marked reached',
                'raid_escalated'     => 'Somebody escalates a risk, issue, dependency or decision on a project I manage',
                'change_raised'      => 'Somebody raises a change request on a project I manage',
                'change_decided'     => 'Somebody approves or rejects a change request on a project I manage',
                'proposal_submitted' => 'A project is proposed and I am one of the people who approve proposals',
                'proposal_decided'   => 'A project I proposed is approved or rejected',
                'benefit_review_due' => 'A benefit I own, or of a project I manage, is due for review',
                'signoff_requested'  => 'I am named to sign something off at a project stage gate',
                'tasks_overdue'      => 'A project I manage has overdue tasks (weekly or daily, as Projects - Settings says)',
                'approval_stalled'   => 'A proposal, change request, sign-off or report I decide has been waiting for days',
                'report_drafted'     => 'A project I manage has a scheduled report drafted for me to check',
            ],
            // The help assistant (wiki Help-Assistant-Design) - administrators only.
            'help' => [
                'unanswered' => 'The help assistant cannot answer a question someone asked (administrators)',
            ],
            'consumable' => [
                'low_stock' => 'A consumable falls to its reorder point (who is told is chosen in Assets -> Settings -> Consumables)',
            ],
            'knowledge' => [
                'review_due' => 'Knowledge articles I own are due or overdue for review (when reminders are on in Knowledge -> Settings -> Reviews)',   // GH #469
                'feedback'   => 'A reader says an article I own did not help, with a comment, or reports it as outdated',   // GH #468
            ],
            'catalogue_request' => [
                'awaiting' => 'A catalogue request reaches an approval step I decide (as its approver, or a member of the approving team)',   // GH #160
            ],
            'purchase_order' => [   // 7.0.0 PO stage 2
                'awaiting' => 'A purchase order reaches an approval step I decide',
                'decided'  => 'A purchase order I sent for approval, or registered, is approved, returned for corrections or rejected',
            ],
            'major_incident' => [
                'role'  => 'I am given a role on a major incident (the manager when one is declared)',
                'ended' => 'A major incident I hold a role on is resolved or stood down',
                'update_due' => 'The next update is due on a major incident I manage, or hold a role reminded about updates',
                'review' => 'A post-incident review is mine to write (I managed it, or it was handed to me)',
                'suggested' => 'A signal suggests a major incident (I am allowed to declare one)',
            ],
            'shipment' => [   // Logistics #554
                'delivered' => 'A shipment I created is delivered by the courier (so I can confirm it was received)',
                'exception' => 'A shipment I created goes into a delivery exception',
            ],
            'news_story' => [   // News (wiki News-Design)
                'published' => 'Someone else publishes a news story I wrote (or schedules it to go live)',
                'withdrawn' => 'Someone else withdraws a news story I wrote',
            ],
            'storage' => [
                'changed' => 'Where stored files are kept changes, or a move between storage locations starts or ends (administrators)',
            ],
            'access' => [
                'change_failed' => 'Adding somebody to a group, or taking them out, fails for an access service (people who manage access services, and whoever asked)',   // GH #505
                'given'         => 'Somebody asked for access for me and it has been given (portal)',   // GH #572
                'emergency_add' => 'Somebody is added to an access service I own as an emergency, without the approved request it needs (portal)',   // GH #574
            ],
            'problem' => [
                'resolved' => 'A problem is resolved while open tickets I am working are linked to it (once per problem)',   // GH #513
            ],
            'hyperv' => [
                'collector' => 'A Hyper-V collector stops reporting, or a cluster\'s storage cannot be read (people who manage Hyper-V connections)',
            ],
            'portal' => [
                'registration_pending' => 'Somebody signs up for the portal from a domain nobody approved and waits to be let in (administrators)',
            ],
            'reply_template' => [
                'suggested' => 'An analyst suggests one of their own reply templates for everyone (people who manage the shared reply templates)',   // GH #564
                'decided'   => 'A reply template I suggested for everyone is accepted or declined',   // GH #564
            ],
        ],
    ],

    // GH #398: per-company tables list only the companies with their own setting.
    'company_overrides' => [
        'add_placeholder' => 'Give a company its own setting - type its name',
        'add'             => 'Add',
        'remove'          => 'Remove',
        'others'          => 'Every other company ({n}) follows the setting above.',
        'none'            => 'Every company follows the setting above.',
        'not_found'       => 'No company by that name, or it already has its own setting.',
    ],

    // GH #430: the history timeline - a task's History and a ticket's Audit (assets/js/history-timeline.js).
    'history' => [
        'title'      => 'History',
        'filter'     => 'Show one kind of change',
        'all'        => 'All ({n})',
        'nobody'     => 'Not a person',
        'none'       => 'Nothing recorded yet.',
        'before'     => 'Before',
        'after'      => 'After',
        'empty_text' => '(empty)',
        'as_now'     => 'as it is now - earlier changes to it were not kept',
    ],

    'account' => [
        'mail_check'      => 'Check for new emails',
        'preferences'     => 'Preferences',
        'trust_center'    => 'Trust Center',
        'appearance'      => 'Appearance',
        'change_password' => 'Change Password',
        'mfa'             => 'Multi-Factor Auth',
        'trusted_device'  => 'Trusted Device',
        // GH #443: Signed-in devices (avatar menu)
        'devices'         => 'Signed-in devices',
        'devices_title'   => 'Signed-in devices',
        'devices_intro'   => 'Every browser you are signed in on. Sign one out and it is asked to sign in again at its next click - wherever it is.',
        'devices_meta'    => '{ip} - signed in {signed_in} - last active {last_seen}',
        'devices_kept'    => 'Kept signed in until {until}',
        'devices_kept_title' => 'Keep me signed in was ticked here: it signs back in by itself until then, unless you sign it out.',
        'devices_sign_out' => 'Sign out',
        'devices_sign_out_others' => 'Sign out of all other devices',
        'devices_others_title' => 'Sign out of all other devices?',
        'devices_others_msg'   => 'Every other browser will be asked to sign in again at its next click, and none of them stays kept signed in. This one stays signed in.',
        'devices_done'    => 'Signed out.',
        'devices_none'    => 'No other devices.',
        // System -> Analysts -> edit: an administrator's view of another analyst's devices
        'admin_devices_heading' => 'Signed-in devices',
        'admin_devices_help'    => 'Every browser this analyst is signed in on. Signing one out asks it to sign in again at its next click, and ends its Keep me signed in.',
        'admin_devices_sign_out_all' => 'Sign out everywhere',
        'admin_devices_none'    => 'Not signed in anywhere.',
        'admin_devices_all_title' => 'Sign this analyst out everywhere?',
        'admin_devices_all_msg'   => 'Every browser they are signed in on will be asked to sign in again at its next click, and none of them stays kept signed in.',
        'kept_this'       => 'This device',
        'kept_browser_on' => '{browser} on {os}',
        'kept_unknown'    => 'Unknown browser',
        'kept_failed'     => 'Could not load the list. Try again.',
        // Only rendered when the analyst also has a portal account they could sign
        // in to. See includes/waffle-menu.php (#81).
        'portal'          => 'Self-Service Portal',
        'logout'          => 'Logout',
        'logout_confirm'  => 'Are you sure you want to logout?',
        'badge_off'       => 'Off',
        'badge_on'        => 'On',
    ],

    // Change-password modal (static labels — dynamic JS toasts stay English for now)
    'password_modal' => [
        'title'            => 'Change Password',
        'current_password' => 'Current Password',
        'new_password'     => 'New Password',
        'confirm_password' => 'Confirm New Password',
        'submit'           => 'Change Password',
        // An account that signs in through SSO or a directory: its FreeITSM password is
        // never used (includes/password_managed_elsewhere.php). Also the endpoint's refusal.
        'managed_sso'       => 'You sign in to FreeITSM with single sign-on, so your password is not managed here. To change it, follow your organisation\'s usual password process.',
        'managed_directory' => 'You sign in to FreeITSM with your organisation\'s directory account, so your password is not managed here. To change it, follow your organisation\'s usual password process.',
        'managed_badge'     => 'Not here',
    ],

    // MFA modal (just the static title — the dynamic content is JS-rendered)
    'mfa_modal' => [
        'title' => 'Multi-Factor Authentication',
    ],

    // Calendar primitives — months, weekdays, navigation. Shared across any module
    // that renders a calendar (tickets/calendar.php today; top-level calendar/ next).
    'calendar' => [
        'previous'   => 'Previous',
        'next'       => 'Next',
        'today'      => 'Today',
        'view_month' => 'Month',
        'view_week'  => 'Week',
        'view_day'   => 'Day',

        'months' => [
            'january'   => 'January',
            'february'  => 'February',
            'march'     => 'March',
            'april'     => 'April',
            'may'       => 'May',
            'june'      => 'June',
            'july'      => 'July',
            'august'    => 'August',
            'september' => 'September',
            'october'   => 'October',
            'november'  => 'November',
            'december'  => 'December',
        ],

        'weekdays' => [
            'monday'    => 'Monday',
            'tuesday'   => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday'  => 'Thursday',
            'friday'    => 'Friday',
            'saturday'  => 'Saturday',
            'sunday'    => 'Sunday',
        ],

        // Abbreviated forms, used by the date formatter (DateFmt / fmtDate) for
        // the "25 Aug 2026" family of formats. Kept beside the full names so a
        // translator sees both together. Where a language does not abbreviate a
        // month, repeat the full word - do NOT invent an abbreviation.
        'months_short' => [
            'january'   => 'Jan',
            'february'  => 'Feb',
            'march'     => 'Mar',
            'april'     => 'Apr',
            'may'       => 'May',
            'june'      => 'Jun',
            'july'      => 'Jul',
            'august'    => 'Aug',
            'september' => 'Sep',
            'october'   => 'Oct',
            'november'  => 'Nov',
            'december'  => 'Dec',
        ],

        'weekdays_short' => [
            'monday'    => 'Mon',
            'tuesday'   => 'Tue',
            'wednesday' => 'Wed',
            'thursday'  => 'Thu',
            'friday'    => 'Fri',
            'saturday'  => 'Sat',
            'sunday'    => 'Sun',
        ],
    ],
    // Saved table views, shared by every module running the data-table engine (#96)
    'table_views' => [
        'button'               => 'Views',
        'heading'              => 'Saved views',
        'search_placeholder'   => 'Search views by name, description or who made them',
        'layout_list'          => 'List',
        'layout_cards'         => 'Cards',
        'save_current'         => 'Save current view',
        'close'                => 'Close',
        'none_yet'             => 'No saved views yet. Set the table up how you like it, then use Save view in the toolbar.',
        'none_matching'        => 'No views match what you typed.',
        'vis_private'          => 'Only me',
        'vis_team'             => 'Team',
        'vis_public'           => 'Everyone',
        'vis_team_label'       => 'A team',
        'vis_public_label'     => 'Everyone',
        'default'              => 'Default',
        'set_default'          => 'Open this table with this view',
        'unset_default'        => 'Stop opening this table with this view',
        'edit'                 => 'Edit',
        'delete'               => 'Delete',
        'by'                   => 'by {name}',
        'by_nobody'            => 'owner removed',
        'created'              => 'Created {d}',
        'modified'             => 'Modified {d}',
        'last_used'            => 'Last used {d}',
        'never_used'           => 'Never used',
        'save_heading'         => 'Save this view',
        'edit_heading'         => 'Edit view',
        'field_name'           => 'Name',
        'field_description'    => 'Description',
        'field_visibility'     => 'Who can see it',
        'name_placeholder'     => 'My end user devices',
        'desc_placeholder'     => 'What this view is for, so somebody else knows whether to use it',
        'no_teams'             => 'You are not in a team, so there is nobody to share a team view with.',
        'edit_hint'            => 'This changes the name and who can see it. What the view SHOWS is left as it was saved - use "Save current view" to capture the table as it looks now.',
        'save'                 => 'Save',
        'cancel'               => 'Cancel',
        'failed'               => 'That did not work.',
    ],

    // At-a-glance previews of a linked record (#91). Shared, because several
    // modules and the Global Search results render them.
    // The Purchase orders panel on other records (7.0.0) - assets/js/po-links.js.
    // The Shipments panel other modules show (assets/js/shipment-links.js, Logistics #554)
    'shipment_panel' => [
        'title'        => 'Shipments',
        'none'         => 'Not in any shipment yet.',
        'end_location' => 'a Location',
        'end_person'   => 'a person',
        'end_address'  => 'an address',
        'pill_tip'     => 'Shipment: {title}',
    ],
    'po_panel' => [
        'title'    => 'Purchase orders',
        'none'     => 'No purchase orders yet.',
        'spent'    => 'Spent so far: {spent}',
        'spent_of' => 'Spent so far: {spent} of {value}',
        'pill_tip' => 'Purchase order: {title}',
        'involved_as' => 'As {role}',   // #603: a supplier's page - a PO it is involved in, not its own
        'involved'    => 'Involved',
    ],

    'preview' => [
        'unavailable'        => 'That record cannot be shown here.',
        'status'             => 'Status',
        'priority'           => 'Priority',
        'with'               => 'With',
        'requester'          => 'Requester',
        'assignee'           => 'Assignee',
        'due'                => 'Due',
        'subtasks'           => 'Subtasks',
        'subtask_progress'   => '{done} of {total} done',
        'risk'               => 'Risk',
        'window'             => 'Planned',
        'tickets'            => 'Tickets attached',
        'tag'                => 'Asset tag',
        'type'               => 'Type',
        'model'              => 'Make and model',
        'serial'             => 'Serial',
        'held_by'            => 'Held by',
        'held_by_many'       => '{name} and {n} other(s)',
        'warranty'           => 'Warranty',
        'supplier'           => 'Supplier',
        'customer'           => 'Customer',
        'renewal'            => 'Renews',
        'notice'             => 'Notice by',
        'expires'            => 'Expires',
        'grade'              => 'Security grade',
        'registrar'          => 'Registrar',
        'owner'              => 'Owner',
        'certificate'        => 'Certificate expires',
        // Purchase orders (7.0.0)
        'po_party'           => 'From / to',
        'their_ref'          => 'Their number',
        'po_date'            => 'PO date',
        'total'              => 'Total',
        // Logistics (#554)
        'ship_route'         => 'From -> To',
        'ship_courier'       => 'Courier',
        'ship_tracking'      => 'Tracking',
        'ship_expected'      => 'Expected',
        'ship_assets'        => 'Assets',
        // News
        'news_topic'         => 'Topic',
        'news_for'           => 'For',
        'news_live'          => 'Went live',
        'news_reads'         => 'Read',
        'news_confirmed'     => '{n} confirmed',
        // Major incidents
        'mi_ticket'          => 'Ticket',
        'mi_manager'         => 'Manager',
        'mi_declared'        => 'Declared (UTC)',
        'mi_resolved'        => 'Ended (UTC)',
        // Global Search's previews (project, document)
        'health'             => 'Health',
        'starts'             => 'Starts',
        'target_end'         => 'Target end',
        'ended'              => 'Ended',
        'company'            => 'Company',
        'size'               => 'Size',
        'attached_to'        => 'Attached to',
        'uploaded'           => 'Uploaded',
        'uploaded_value'     => '{name}, {date}',
        'open'               => 'Open',
        'loading'            => 'Loading…',
        'aria'               => 'Preview this record',
        // GH #651: a configuration item, and the side panel's longer sections.
        'state'              => 'State',
        'state_in_service'   => 'In service',
        'state_planned'      => 'Planned',
        'state_retired'      => 'Retired',
        'part_of'            => 'Part of',
        'linked_asset'       => 'Linked asset',
        'details'            => 'Details',
        'impact'             => 'Impact',
        'reason'             => 'Reason for change',
        'rollback'           => 'Rollback plan',
        'cis'                => 'Configuration items',
        'hidden_n'           => '{n} more you do not have access to.',
        'known_error'        => 'Known error',
        'root_cause'         => 'Root cause',
        'workaround'         => 'Workaround',
        'yes'                => 'Yes',
        'no'                 => 'No',
        'not_shown'          => 'Not shown - outside your access',
        'properties'         => 'Properties',
        'relationships'      => 'Relationships',
        'related_work'       => 'Related work',
        'open_tickets'       => 'Open tickets',
        'open_changes'       => 'Changes not yet closed',
    ],

    // The shared data table's server mode (assets/js/data-table.js, PR #213): a
    // table that asks the server for one page at a time. Only Tickets uses it so far.
    'table_server' => [
        'retry'         => 'Retry',
        'failed'        => 'Could not refresh this list. The previous rows are unavailable for actions.',
        'previous'      => 'Previous',
        'next'          => 'Next',
        'page_size'     => 'Rows per page',
        'range'         => '{from}-{to} of {total}',
        'page'          => 'Page {page} of {pages}',
        'cancel_export' => 'Cancel export',
        'export_failed' => 'The export could not be completed.',
    ],
    // A catalogue item's price (GH #348): the portal card, the approvals inbox, the ticket.
    'catalogue_price' => [
        'label' => 'Price',
        'month' => '{price} a month',
        'free'  => 'Free',
    ],
    // GH #355: FreeITSM's own date and time picker (assets/js/date-input.js).
    'date_input' => [
        'invalid'    => 'Type a date like {example}, or pick one.',
        'invalid_time' => 'Type a time like {example}, or pick one.',
        'today'      => 'Today',
        'now'        => 'Now',
        'clear'      => 'Clear',
        'prev_month' => 'Previous month',
        'next_month' => 'Next month',
        'open'       => 'Choose from a calendar',
        'hour'       => 'Hour',
        'minute'     => 'Minute',
    ],
    // GH #369: the database is behind the code (includes/db_verify_status.php, waffle-menu.php).
    'db_behind' => [
        'notice' => 'FreeITSM has been updated to {version}. Run Database Verification so the database matches, or some pages will not work.',
        'verify' => 'Verify',
        'hide'   => 'Hide',
        'error'  => 'The database needs updating for this version of FreeITSM. Ask an administrator to run System → Database Verification.',
    ],
    // GH #632: a test system (includes/test_system.php, waffle-menu.php renderTestSystemNotice()).
    'test_system' => [
        'label'           => 'Test system',
        'notice_redirect' => 'Email to anyone not on the allow-list goes to {address} instead.',
        'notice_held'     => 'Email goes only to the addresses on the allow-list; the rest is not sent.',
        'notice_no_read'  => 'Mailboxes are not checked for new email.',
        'mail_note'       => 'Sent from a test system. This email was meant for: {who}',
    ],
    // The company switcher in the header (includes/tenancy-switcher.php) - it was English only.
    'tenant_switcher' => [
        'title'  => 'Switch company',
        'head'   => 'Company',
        'all'    => 'All companies',
        'triage' => 'Triage queue',
        'failed' => 'Could not switch company',
    ],
    // GH #358: a long company list becomes a search box (assets/js/select-search.js).
    'select_search' => [
        'search' => 'Type to search',
        'none'   => 'No matches.',
        'more'   => 'Showing {n} of {total} - type to narrow.',
    ],
    // Profile photos (discussion #545): the Upload and Remove buttons on an avatar
    // (includes/person_photos.php, assets/js/person-photo.js).
    'person_photo' => [
        'upload_title'         => 'Upload a photo (JPEG, PNG or WebP, at least 96 pixels, at most 5 MB)',
        'remove_title'         => 'Remove the photo',
        'remove_confirm_title' => 'Remove this photo?',
        'remove_confirm'       => 'Initials show instead. A photo from a directory comes back at the next sync unless one is set by hand.',
        'saved'                => 'Photo saved',
        'failed'               => 'The photo could not be saved.',
        'too_big'              => 'A photo can be at most 5 MB.',
        'dialog_hint'          => 'Use the camera to upload a JPEG, PNG or WebP picture of at least 96 by 96 pixels and at most 5 MB. It is cropped to a square from the middle and saved straight away.',
    ],

    // #625: the File question on a form, on the analyst's filler and the portal.
    'form_files' => [
        'add'         => 'Add files',
        'remove'      => 'Remove',
        'hint_one'    => 'One file.',
        'hint_many'   => 'Up to {n} files.',
        'hint_mb'     => 'Up to {n} MB each.',
        'kind_documents' => 'Documents only.',
        'kind_pdf'    => 'PDF only.',
        'kind_images' => 'Pictures only.',
        'kind_spreadsheets' => 'Spreadsheets only.',
        'sent_note'   => 'Files are sent with the form. A saved draft keeps your answers, not the files.',
        'too_big'     => '{name} is larger than {n} MB.',
        'not_on_task' => 'Files cannot be added to the form of a task - remove them, or send the request through Forms.',
    ],
    'bell' => [
        'api_log' => 'System → API → Security has the full log.',
        'storage_log' => 'Files → Settings → Storage has the details.',
        'unknown_ip' => 'an unknown address',
        'download_alert' => 'API key downloading a lot of documents',
        'download_limit' => 'API key reached its download limit',
        'ip_refused' => 'API key used from an address it may not use',
        'outside_hours' => 'API key used outside its hours',
        'refusals' => 'API key refused again and again',
        'admin_key_refused' => 'Administrator API key refused',
        'ip_refused_body' => 'API key "{name}" was used from {ip}, which it is not allowed to use. The request was refused.',
        'usual_body' => 'API key "{name}" was used outside its usual hours, from {ip}. It was allowed (alert only).',
        'outside_hours_body' => 'API key "{name}" was used outside its allowed hours, from {ip}. The request was refused.',
        'admin_key_refused_body' => 'API key "{name}" acts as an administrator, which Threat protection does not allow. Its requests are refused.',
        'admin_no_addresses_body' => 'API key "{name}" acts as an administrator but has no allowed addresses, which Threat protection requires. Its requests are refused until it is given some.',
        'new_address' => 'API key used from a new address',
        'new_address_body' => 'API key "{name}" was used from {ip} - an address it has not used in the last 30 days (it was last used from {last}). If you do not recognise it, switch the key off on System -> API.',
        'blocked' => 'An address is trying API keys',
        'blocked_body' => '{ip} sent {count} requests with a missing or invalid API key or MCP sign-in token in {mins} minutes, and is blocked from the API, MCP and MCP sign-in for {mins} minutes. Someone may be guessing keys.',
        'probing' => 'API key switched off - probing',
        'probing_body' => 'API key "{name}" was refused {n} times in 10 minutes, from {ip} - it may be trying ids it should not. It has been switched off. Check System -> API -> Security before switching it back on.',
        'refusals_body' => 'API key "{name}" has been refused {n} times in 10 minutes, from {ip} - it may be trying ids it should not.',
        'refusals_limit_body' => 'API key "{name}" has been refused {n} times in 10 minutes, from {ip} - it may be trying ids it should not. It will be switched off at {limit}.',
        'downloads' => 'API key switched off - too many downloads',
        'downloads_body' => 'API key "{name}" tried to download more than {what} of documents in an hour, from {ip}. It has been switched off. Check System -> API -> Security before switching it back on.',
        'download_limit_body' => 'API key "{name}" reached its download limit ({what} in an hour), from {ip}. Further downloads are refused until the hour has passed.',
        'download_alert_body' => 'API key "{name}" has downloaded {files} documents ({amount}) in the last hour, from {ip}. It will be stopped at {max_files} files or {max_amount}.',
        'location' => 'Files storage location changed',
        'location_body' => 'Files are now stored in {next} (were in {current}).',
        'queued' => 'Stored files being copied there in the background: {queued}. Until each is, it is read from the old place.',
        'partial_move' => 'Files storage move: finished files cleared',
        'move' => 'Files storage move finished',
        'move_body' => 'Moving Files from {from}: {outcome}.',
        'unfinished' => 'Files still to copy: {count}.',
        'old_copies_removed' => 'the old copies were removed',
        'finished_kept_old_copies' => 'the old copies were kept',
        'ended_same_location_nothing_deleted' => 'the old and new places turned out to be one, so nothing was deleted',
        'stock' => '{count} left (reorder at {level})',
        'stock_store' => '{count} left in {store} (reorder at {level})',
        'outdated' => 'Reported as outdated: {comment}',
        'unhelpful' => 'Not helpful: {comment}',
        'resolved_one' => 'Resolved. Your open ticket {refs} is linked to it.',
        'resolved' => 'Resolved. {count} of your open tickets are linked to it: {refs}.',
        'accepted' => 'Accepted - it is now in everyone\'s Team list. Your own copy is still in Mine.',
        'declined' => 'Declined.',
        'step' => 'Step {n} of {total}',
        'reminder' => 'Reminder. {step}',
        'approved' => 'Fully approved',
        'returned' => 'Returned for corrections',
        'rejected' => 'Rejected',
        'add' => 'Could not add {name} to {service}',
        'remove' => 'Could not remove {name} from {service}',
        'failed' => 'An access change failed: {service}',
        'access' => 'Access services',
        'collector' => 'Hyper-V collector stopped reporting: {name}',
        'cluster' => 'Cluster storage could not be read: {cluster} ({name})',
        'missing' => 'No report for {duration} (expected every {minutes} min). Check the scheduled task that runs Invoke-HyperVInventory.ps1.',
        'hour' => '1 hour',
        'hours' => '{n} hours',
        'minutes' => 'over {n} min',
        'failing' => '{error} Failing since {since} UTC, {count} report(s) in a row.',
    ],
];
