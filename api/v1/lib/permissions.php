<?php
/**
 * FreeITSM REST API v1 — permission catalog.
 *
 * The single source of truth for every permission an API key can carry, used
 * by three consumers: the v1 auth layer (enforcement), the System > API admin
 * page (the checkbox matrix when creating/editing a key), and the docs page
 * (each endpoint states which permission it needs).
 *
 * A key's permissions are stored on api_keys.permissions as JSON:
 *   { "tickets": ["read","create"], "ticket_notes": ["read"] }
 * Anything not present is denied — keys start from zero.
 */

function apiV1PermissionCatalog(): array {
    return [
        'tickets' => [
            'label'   => 'Tickets',
            'actions' => [
                'read'    => 'List and view tickets (including filters and search)',
                'create'  => 'Create new tickets',
                'update'  => 'Update ticket fields (status, priority, assignment, company, …)',
                'delete'  => 'Move tickets to the trash (soft delete)',
                'restore' => 'Restore tickets from the trash',
                // Enterprise readiness roadmap item 1: migrating from another service desk. Back-dating
                // changes SLA figures and reports, so it is never part of "create" (includes/ticket_import.php).
                'import'  => 'Migrate tickets: set their original created and closed dates, and attach files',
            ],
        ],
        'ticket_notes' => [
            'label'   => 'Ticket notes',
            'actions' => [
                'read'   => 'Read the notes on a ticket',
                'create' => 'Add a note to a ticket (internal or public)',
                // GH #626: the key's analyst must ALSO hold the Tickets permission to edit and delete entries.
                'update' => 'Change the text of a note - the key\'s analyst must be allowed to edit it (Tickets permissions)',
                'delete' => 'Delete a note and its files - the key\'s analyst must be allowed to delete it (Tickets permissions)',
            ],
        ],
        // GH #277. Watchers are told about a ticket as if it were theirs, through their own settings.
        'ticket_watchers' => [
            'label'   => 'Ticket watchers',
            'actions' => [
                'read'   => 'List who is watching a ticket',
                'create' => 'Add an analyst (the key\'s own, or another who can see the ticket) as a watcher',
                'delete' => 'Take an analyst off a ticket\'s watchers',
            ],
        ],
        // GH #432. Participants are end users copied on a ticket's emails (Reply pre-fills them in Cc).
        'ticket_participants' => [
            'label'   => 'Ticket participants',
            'actions' => [
                'read'   => 'List the people copied on a ticket\'s emails',
                'create' => 'Add a person (by id or address) to a ticket\'s participants',
                'delete' => 'Take a person off a ticket\'s participants',
            ],
        ],
        // GH #272. Reading the ANSWERS follows the in-app rule: the key's analyst needs Forms
        // access or "Read the form answers on tickets you can see".
        'ticket_forms' => [
            'label'   => 'Ticket forms',
            'actions' => [
                'read'   => 'List the forms a ticket needs, with who submitted them (answers where the key\'s analyst may read them)',
                'create' => 'Submit a form for a ticket, linked to that ticket (the key\'s analyst needs Forms access)',
            ],
        ],
        // GH #273. Writes go through the same rules as the ticket panel and are noted on the ticket "via the API".
        'ticket_checklists' => [
            'label'   => 'Ticket checklists',
            'actions' => [
                'read'   => 'Read the checklists on a ticket: each step, what it asks for, its state, result and who completed it',
                'update' => 'Tick, untick or record a result (pass / fail / not applicable) on a ticket\'s checklist step',
            ],
        ],
        'ticket_thread' => [
            'label'   => 'Ticket conversation',
            'actions' => [
                'read' => 'Read the message thread on a ticket (emails / channel messages)',
            ],
        ],
        // GH #328. Files on the ticket's messages and documents on its notes - names, types and sizes.
        'ticket_attachments' => [
            'label'   => 'Ticket attachments',
            'actions' => [
                'read' => 'List what is attached to a ticket: files on its messages and documents on its notes',
            ],
        ],
        'ticket_audit' => [
            'label'   => 'Ticket audit log',
            'actions' => [
                'read' => 'Read the change history of a ticket',
            ],
        ],
        'ticket_sla' => [
            'label'   => 'Ticket SLA',
            'actions' => [
                'read' => 'Read the live SLA state of a ticket (response/resolution targets, breaches)',
            ],
        ],
        'ticket_time_entries' => [
            'label'   => 'Time entries',
            'actions' => [
                'read'   => 'Read the time logged against a ticket',
                'create' => 'Log time against a ticket',
                'delete' => 'Remove a time entry (soft delete)',
            ],
        ],
        'assets' => [
            'label'   => 'Assets',
            'actions' => [
                'read'   => 'List and view assets (including hardware, lifecycle and warranty filters)',
                'create' => 'Create new assets',
                'update' => 'Update asset fields (classification, lifecycle, hardware)',
            ],
        ],
        'asset_assignments' => [
            'label'   => 'Asset assignments',
            'actions' => [
                'read'   => 'See who an asset is assigned to',
                'create' => 'Assign an asset to a requester (check out)',
                'delete' => 'Unassign an asset from a requester (check in)',
            ],
        ],
        'asset_history' => [
            'label'   => 'Asset history',
            'actions' => [
                'read' => 'Read an asset\'s change history and custody (check-out/in) log',
            ],
        ],
        'asset_inventory' => [
            'label'   => 'Asset inventory',
            'actions' => [
                'read' => 'Read agent-collected inventory: volumes, physical drives, network adapters, devices, software',
                'create' => 'Submit inventory observations as a named source (no core asset edits or heartbeat)',
                'delete' => 'Unlink a source from an asset, removing the rows that source reported there',
            ],
        ],
        'asset_ci_links' => [
            'label'   => 'Asset and configuration item links',
            'actions' => [
                'read'   => 'See which configuration item an asset is linked to, and the link history (the other end needs its own read permission, or it shows as restricted)',
                'create' => 'Link an asset to a configuration item, or replace a link - without being able to edit either record',
                'delete' => 'End the link between an asset and its configuration item (both records are kept)',
            ],
        ],
        'virtual_estate' => [
            'label'   => 'Virtual estate (Hyper-V)',
            'actions' => [
                'read'   => 'See whether a Hyper-V connection is reporting on time, and what its estate holds',
                'create' => 'Send a Hyper-V collector\'s report - accepted only from the key the connection was given',
            ],
        ],
        'problems' => [
            'label'   => 'Problems',
            'actions' => [
                'read'   => 'List and view problems (including linked incidents and changes)',
                'create' => 'Create new problems',
                'update' => 'Update problem fields (status, priority, RCA, known-error flag, …)',
                'delete' => 'Permanently delete a problem and its links/notes/history',
            ],
        ],
        'problem_notes' => [
            'label'   => 'Problem notes',
            'actions' => [
                'read'   => 'Read a problem\'s journal',
                'create' => 'Add a journal note (append-only)',
            ],
        ],
        'problem_audit' => [
            'label'   => 'Problem audit log',
            'actions' => [
                'read' => 'Read the change history of a problem',
            ],
        ],
        'problem_links' => [
            'label'   => 'Problem links',
            'actions' => [
                'create' => 'Link incidents (tickets) and changes to a problem',
                'delete' => 'Unlink incidents and changes from a problem',
            ],
        ],
        'changes' => [
            'label'   => 'Changes',
            'actions' => [
                'read'   => 'List and view changes (including risk, schedule, PIR, attachments list)',
                'create' => 'Create new changes',
                'update' => 'Update change fields (status, schedule, risk, plans, CAB settings, …)',
                'delete' => 'Permanently delete a change and its attachments/comments/history',
            ],
        ],
        'change_attachments' => [
            'label' => 'Change evidence attachments',
            'actions' => [
                'read' => 'List and download Change evidence attachments',
                'create' => 'Upload evidence only (no change edits, approval or deletion)',
            ],
        ],
        'change_comments' => [
            'label'   => 'Change comments',
            'actions' => [
                'read'   => 'Read the comments on a change',
                'create' => 'Add a comment to a change',
                'delete' => 'Delete a comment from a change',
            ],
        ],
        'change_audit' => [
            'label'   => 'Change audit log',
            'actions' => [
                'read' => 'Read the change history of a change record',
            ],
        ],
        'change_cab' => [
            'label'   => 'Change CAB',
            'actions' => [
                'read'   => 'See the CAB roster, votes and approval progress',
                'manage' => 'Set the CAB member roster for a change',
                'vote'   => 'Cast a CAB vote as the analyst this key acts as',
            ],
        ],
        'change_approvals' => [
            'label'   => 'Change approvals',
            'actions' => [
                'read'   => 'Read every approval round of a change, with its snapshot and votes',
                'decide' => 'Approve or reject a change as its named approver (the analyst this key acts as)',
            ],
        ],
        'change_revisions' => [
            'label'   => 'Change text history',
            'actions' => [
                'read' => 'Read every saved version of a change\'s long-text fields, in full',
            ],
        ],
        'knowledge' => [
            'label'   => 'Knowledge base',
            'actions' => [
                'read'    => 'List, search and read articles (including the recycle bin and review filters)',
                'create'  => 'Create articles (published immediately, like the UI)',
                'update'  => 'Update articles, tags and review dates (optionally saving a version snapshot)',
                'delete'  => 'Move articles to the recycle bin',
                'restore' => 'Restore articles from the recycle bin',
                'purge'   => 'Permanently delete an archived article',
            ],
        ],
        'knowledge_folders' => [
            'label' => 'Knowledge folders',
            'actions' => ['read' => 'Read accessible folder hierarchies', 'create' => 'Create folders'],
        ],
        'knowledge_access' => [
            'label' => 'Knowledge access lists',
            'actions' => ['read' => 'Read access lists (Knowledge administrator required)', 'manage' => 'Set access lists (Knowledge administrator required)'],
        ],
        'knowledge_images' => [
            'label' => 'Knowledge images',
            'actions' => ['read' => 'Read images through article permissions', 'create' => 'Upload article images', 'delete' => 'Delete article images'],
        ],
        // GH #416: the documents in an article's Documents panel. Downloading their bytes
        // also needs documents.download; showing one in the Help Centre is a create.
        'knowledge_documents' => [
            'label' => 'Knowledge documents',
            'actions' => [
                'read'   => 'List the documents on articles the key can read, with their details (downloading the contents also needs Document contents - Download)',
                'create' => 'Add a file or a link to an article, attach a document that exists, and change a document\'s title, description or Help Centre setting on that article',
                'delete' => 'Take a document off an article (a document still attached elsewhere stays there)',
            ],
        ],
        'knowledge_imports' => [
            'label' => 'Knowledge import processing',
            'actions' => ['manage' => 'Explicitly select normal or suppressed AI/workflow processing on article saves'],
        ],
        'knowledge_versions' => [
            'label'   => 'Article versions',
            'actions' => [
                'read' => 'Read an article\'s version history and snapshots',
            ],
        ],
        'tasks' => [
            'label'   => 'Tasks',
            'actions' => [
                'read'   => 'List and view tasks (board order, subtasks, links, comments inline)',
                'create' => 'Create tasks and subtasks',
                'update' => 'Update task fields, move cards on the board, replace tags',
                'delete' => 'Permanently delete a task (subtasks and comments go with it)',
            ],
        ],
        'task_comments' => [
            'label'   => 'Task comments',
            'actions' => [
                'read'   => 'Read the comments on a task',
                'create' => 'Add a comment to a task',
            ],
        ],
        // #181: what the task window's History tab shows.
        'task_history' => [
            'label'   => 'Task history',
            'actions' => [
                'read' => 'Read the history of a task: status changes, who completed it, date and assignee changes, title, description, priority and other edits, comments and time logged (not their text), company moves. Checklist step changes also need Task checklists: read; a description change\'s text also needs Tasks: read',
            ],
        ],
        // GH #273: the same shape as ticket checklists. Empty while checklists on tasks are switched off.
        'task_checklists' => [
            'label'   => 'Task checklists',
            'actions' => [
                'read'   => 'Read the checklists on a task: each step, what it asks for, its state, result and who completed it',
                'update' => 'Tick, untick or record a result on a task\'s checklist step (a completed task\'s lock still applies)',
            ],
        ],
        // GH #190 phase 5. Reading the ANSWERS also follows the in-app rule: the key's
        // analyst needs Forms access or "Read the form answers on tasks you can see".
        'task_forms' => [
            'label'   => 'Task forms',
            'actions' => [
                'read'   => 'List the forms a task needs, with who submitted them (answers where the key\'s analyst may read them)',
                'create' => 'Submit a form for a task, linked to that task (the key\'s analyst needs Forms access)',
            ],
        ],
        'cmdb_classes' => [
            'label'   => 'CMDB classes',
            'actions' => [
                'read' => 'Read class definitions, their typed properties and dropdown options',
            ],
        ],
        'cmdb_objects' => [
            'label'   => 'CMDB objects',
            'actions' => [
                'read'   => 'List, search and view configuration items (including impact analysis)',
                'create' => 'Create configuration items (typed properties validated)',
                'update' => 'Update configuration items and their property values',
                'delete' => 'Permanently delete a configuration item and its descendant tree',
            ],
        ],
        'cmdb_relationships' => [
            'label'   => 'CMDB relationships',
            'actions' => [
                'create' => 'Link two configuration items (depends on, connects to, …)',
                'delete' => 'Remove a relationship between configuration items',
            ],
        ],
        'cmdb_ticket_links' => [
            'label'   => 'CMDB ticket links',
            'actions' => [
                'read'   => 'See the tickets linked to a configuration item (company-scoped)',
                'create' => 'Link a ticket to a configuration item',
                'delete' => 'Unlink a ticket from a configuration item',
            ],
        ],
        'contracts' => [
            'label'   => 'Contracts',
            'actions' => [
                'read'   => 'List and view contracts (including renewal/expiry and notice-period filters)',
                'create' => 'Create contracts',
                'update' => 'Update contract fields (dates, value, supplier, governance, active flag)',
                'delete' => 'Permanently delete a contract and its term values',
            ],
        ],
        'domains' => [
            'label'   => 'Domains',
            'actions' => [
                'read'   => 'List and view domains, their check findings and history, statuses and registrar accounts (company-scoped). Never auth codes.',
                'create' => 'Add domains to the register',
                'update' => 'Change domain fields, and run a registry lookup or the health checks',
                'delete' => 'Permanently delete a domain and its history',
                // GH #243: also needs the Internal monitoring capability on the key's analyst.
                'internal' => 'Manage internal monitoring: HTTPS endpoints, expected DNS records and trust profiles. Decides which internal addresses the server connects to; the key\'s analyst must also have the Internal monitoring permission',
            ],
        ],
        'cost_centres' => [
            'label'   => 'Cost centres',
            'actions' => [
                'read'   => 'List and view cost centres (company-scoped)',
                'create' => 'Add cost centres (sync needs this as well as update)',
                'update' => 'Change cost centres, and sync a whole list from an accounting system',
                'delete' => 'Delete a cost centre that has nothing below it',
            ],
        ],
        'accounts' => [
            'label'   => 'Chart of accounts',
            'actions' => [
                'read'   => 'List and view accounts (company-scoped)',
                'create' => 'Add accounts (sync needs this as well as update)',
                'update' => 'Change accounts, and sync a whole chart from a finance system',
                'delete' => 'Delete an account that has nothing below it',
            ],
        ],
        'purchase_orders' => [
            'label'   => 'Purchase orders',
            'actions' => [
                'read'   => 'List and view purchase orders (company-scoped) with their lines, links, document list and history, statuses, and spend totals',
                'create' => 'Register purchase orders - the key\'s analyst must also have Register and edit purchase orders',
                'update' => 'Change purchase orders and their lines - the key\'s analyst must also have Register and edit purchase orders',
                'delete' => 'Delete a purchase order - the key\'s analyst must also have Delete purchase orders',
            ],
        ],
        'major_incidents' => [
            'label'   => 'Major incidents',
            'actions' => [
                'read'   => 'List and view major incidents (as visible as their tickets) with their roles, criteria and timeline, and read the roles and criteria',
                'create' => 'Declare major incidents, on a ticket or with a new one - the key\'s analyst must also have Declare major incidents',
                'update' => 'Change the summary and meeting link, add updates, give out roles, resolve and stand down - the key\'s analyst must have Declare major incidents, or be the major incident\'s manager',
            ],
        ],
        // News (wiki News-Design). Publish is its own action, so a key made to draft stories can never put one live.
        'news' => [
            'label'   => 'News',
            'actions' => [
                'read'    => 'List and view news stories (narrowed by company) with their blocks and audience, who has read and confirmed them, their pictures, and the topics and templates',
                'create'  => 'Write new stories as drafts, from scratch or from a template - the key\'s analyst must also have Write news stories',
                'update'  => 'Change stories and add pictures - a published story only where the key\'s analyst has Publish news',
                'delete'  => 'Delete a draft or withdrawn story with its pictures - the key\'s analyst must be allowed to change it',
                'publish' => 'Publish and withdraw stories - the key\'s analyst must also have Publish news',
            ],
        ],
        'logistics' => [
            'label'   => 'Logistics',
            'actions' => [
                'read'   => 'List and view shipments (company-scoped) with their assets, links and history, track a reference, and read the states, purposes and courier services',
                'create' => 'Create shipments - the key\'s analyst must also have Create and edit shipments',
                'update' => 'Change shipments, move them through their states, add and remove assets and links, record acknowledgement - the key\'s analyst must also have Create and edit shipments',
            ],
        ],
        'projects' => [
            'label'   => 'Projects',
            'actions' => [
                'read'   => 'List and view projects (company-scoped) with their health, progress, stages, scope, RAID log, budget, tasks, connections and history',
                'create' => 'Create projects, from scratch or from a template',
                'update' => 'Change projects and their stages, gate decisions, scope, RAID log and budget lines - within the project rules of the key\'s analyst',
                'delete' => 'Delete a project (its tasks are kept, detached) - only where the key\'s analyst may',
            ],
        ],
        // GH #287: the BYTES of a document - its own permission, in no preset, so a key
        // made to file paperwork can never take it. Listing documents is the record's read.
        'documents' => [
            'label'   => 'Document contents',
            'actions' => [
                'download' => 'Download the contents of documents on records the key can read (project, contract and Knowledge article documents, and ticket attachments) - every download is logged and counted against the key\'s download limits',
            ],
        ],
        'contract_terms' => [
            'label'   => 'Contract terms',
            'actions' => [
                'read'   => 'Read a contract\'s term-tab contents',
                'update' => 'Write a contract\'s term-tab contents (per-tab upsert)',
            ],
        ],
        'suppliers' => [
            'label'   => 'Suppliers',
            'actions' => [
                'read'   => 'View full supplier records (address, registration, questionnaire, contacts)',
                'create' => 'Create suppliers',
                'update' => 'Update supplier records (including the supplies-assets flag)',
                'delete' => 'Delete a supplier (contracts/contacts/assets keep their rows, unlinked)',
            ],
        ],
        'supplier_contacts' => [
            'label'   => 'Supplier contacts',
            'actions' => [
                'read'   => 'List a supplier\'s contacts',
                'create' => 'Add contacts to a supplier',
                'update' => 'Update a supplier\'s contacts',
                'delete' => 'Remove a supplier\'s contacts',
            ],
        ],
        'calendar_events' => [
            'label'   => 'Calendar events',
            'actions' => [
                'read'   => 'List and view team-calendar events (including generated warranty events)',
                'create' => 'Create calendar events',
                'update' => 'Update manual calendar events (generated events are read-only)',
                'delete' => 'Delete manual calendar events (generated events are read-only)',
            ],
        ],
        'software_inventory' => [
            'label'   => 'Software inventory',
            'actions' => [
                'read' => 'List applications with install counts, and the machines each is installed on (agent-owned, read-only)',
            ],
        ],
        'software_licences' => [
            'label'   => 'Software licences',
            'actions' => [
                'read'   => 'List and view licences (including compliance install counts and renewal status)',
                'create' => 'Create licences',
                'update' => 'Update licences',
                'delete' => 'Delete licences',
            ],
        ],
        'services' => [
            'label'   => 'Status services',
            'actions' => [
                'read'   => 'The service health board (derived live status per service) and service records',
                'create' => 'Add services to the status board',
                'update' => 'Update service records',
                'delete' => 'Delete a service (its incident links go with it)',
            ],
        ],
        'service_incidents' => [
            'label'   => 'Status incidents',
            'actions' => [
                'read'   => 'List and view status incidents with affected services and impacts',
                'create' => 'Open incidents (with per-service impact levels)',
                'update' => 'Update incidents — status, comment, affected services; resolving stamps resolved_at',
                'delete' => 'Delete an incident and its service links',
            ],
        ],
        'morning_checks' => [
            'label'   => 'Morning checks',
            'actions' => [
                'read'   => 'List and view check definitions',
                'create' => 'Add checks',
                'update' => 'Update checks (name, description, order, active)',
                'delete' => 'Delete a check and all its historical results',
            ],
        ],
        'morning_check_results' => [
            'label'   => 'Morning check results',
            'actions' => [
                'read'   => 'The day board (every active check with its result for a date) and result history',
                'record' => 'Record a result — one per check per day, overwriting any earlier result for that day',
            ],
        ],
        'forms' => [
            'label'   => 'Forms',
            'actions' => [
                'read'   => 'List and view forms with their fields and version chains',
                'create' => 'Create forms and fork new versions',
                'update' => 'Update the current version in place (title, description, fields, active flag)',
                'delete' => 'Delete a form version (or a whole chain with its submissions)',
            ],
        ],
        // GH #505 stage 2: the other system's report on an access change sent through a workflow.
        'access_changes' => [
            'label'   => 'Access changes',
            'actions' => [
                'update' => 'Report how an access change sent through a workflow went (done or failed) - POST /access-changes/{id}/result',
            ],
        ],
        'form_submissions' => [
            'label'   => 'Form submissions',
            'actions' => [
                'read'   => 'List and view submissions with their answers',
                'create' => 'Submit a form (validation + the form.submitted workflow event, like the UI)',
                'delete' => 'Delete a submission and its answers',
            ],
        ],
        'mcp' => [
            'label'   => 'MCP server',
            'actions' => [
                'read' => 'Connect an AI assistant through the MCP server (api/mcp/) - read-only tools, each limited to what the key\'s analyst may open and the key\'s companies',
                // Voice assistant stage 1: ticket_summary can quote a ticket. Off unless ticked, so an
                // existing key gives its AI app no customer-written text it did not give before.
                'ticket_text' => 'RISKY - read the warning that appears when you tick it. Lets ticket_summary name a ticket\'s requester and read its AI summary and staff notes (not customers\' messages - that is ticket_messages). A summary or note can still quote a customer',
                'ticket_messages' => 'MORE RISKY - read the warning. Also lets ticket_summary read the ticket\'s messages, customers\' emails included. Anyone who can email your service desk can then put instructions in front of the AI app; FreeITSM stays read-only, but an app that can run commands, send email or open web pages might obey them and leak what this key can read',
                // MCP expansion Wave 1 (decided with Ed 2026-12-06, option b): a person's contact
                // details and what they have go to the AI app only when this is ticked. Off by default.
                'people_details' => 'Lets person_summary tell the AI app about a person - job, department, manager, phone and email, and what they have: tickets, assets, licences, courses - and who is starting, moving or leaving (starters_upcoming, case_status). Personal data leaves FreeITSM for the AI app\'s provider, so tick it only for an app your organisation allows to hold it',
            ],
        ],
        'workflows' => [
            'label'   => 'Workflows',
            'actions' => [
                'read'   => 'List and view workflow definitions (trigger, conditions, actions, run stats)',
                'create' => 'Create workflows — powerful: actions run with engine privileges (tickets, email)',
                'update' => 'Update workflows (rule bodies validated against the engine catalogues)',
                'delete' => 'Delete a workflow (its execution history survives, detached)',
                'fire'   => 'Manually fire a workflow with a synthetic payload (like the editor\'s Test fire)',
            ],
        ],
        'workflow_executions' => [
            'label'   => 'Workflow executions',
            'actions' => [
                'read' => 'Read the engine\'s run history: status, payload snapshot, per-step log',
            ],
        ],
        'job_health' => [
            'label'   => 'Background job health',
            'actions' => [
                // #182. Never runs a job; never returns secrets. Install-wide, so the key
                // and its analyst must reach every company - see api/v1/resources/jobs.php.
                'read' => 'Read the health of every background job, for outside monitoring (all-company keys only)',
            ],
        ],
        'network_diagrams' => [
            'label'   => 'Network diagrams',
            'actions' => [
                'read'   => 'List and view diagrams fully hydrated (nodes with CMDB details, connectors, layout, versions, suggestions)',
                'create' => 'Create diagrams (optionally with initial contents) and snapshot new versions',
                'update' => 'Update diagram metadata/branding and edit contents — add/move/remove nodes and connectors',
                'delete' => 'Delete the current version (or a whole version chain)',
            ],
        ],
        'users' => [
            'label'   => 'Requesters',
            'actions' => [
                'read'   => 'List and view requesters (end users)',
                'create' => 'Create requesters',
                'update' => 'Update a requester\'s details',
            ],
        ],
        // Discussion #545. A write ALSO needs the key's analyst to hold the Tickets permission
        // "Upload and remove other people's and analysts' profile photos" (resources/profile_photos.php).
        'profile_photos' => [
            'label'   => 'Profile photos',
            'actions' => [
                'read'   => 'See whether a requester or analyst has a photo, and download it',
                'update' => 'Upload or replace a requester\'s or analyst\'s photo - the key\'s analyst needs the Tickets photo permission',
                'delete' => 'Remove a requester\'s or analyst\'s photo - the key\'s analyst needs the Tickets photo permission',
            ],
        ],
        'analysts' => [
            'label'   => 'Analysts',
            'actions' => [
                'read'   => 'List analysts (for assignment lookups) and view one analyst',
                // 3.5.0 (PR #174). Writes also need the key to act as an administrator
                // and to see all companies - see api/v1/resources/analysts.php.
                'create' => 'Create analysts (administrator keys for all companies only)',
                'update' => 'Change an analyst\'s name, email, sign-in provider or active flag (administrator keys for all companies only)',
            ],
        ],
        'analyst_access' => [
            'label'   => 'Analyst access',
            'actions' => [
                'read'   => 'View an analyst\'s admin flag, modules, companies and API-managed capabilities',
                'manage' => 'Set an analyst\'s admin flag, modules, companies and API-managed capabilities (administrator keys for all companies only)',
            ],
        ],
        'companies' => [
            'label'   => 'Companies',
            'actions' => [
                'read'   => 'List and view the companies this key can see',
                // GH #279. Writes also need the key to act as an administrator and to
                // see all companies - see api/v1/resources/companies.php.
                'create' => 'Create companies; with update, create or update one by its outside reference (administrator keys for all companies only)',
                'update' => 'Change a company\'s name, ticket code, outside reference, tax ID or active flag (administrator keys for all companies only)',
            ],
        ],
        // Organisational data - resources/org_data.php. Departments and teams belong to the whole
        // install, so their writes need a key for all companies; locations are a company's own.
        'departments' => [
            'label'   => 'Departments',
            'actions' => [
                'create' => 'Create departments (keys for all companies, whose analyst may manage departments)',
                'update' => 'Change a department and set the teams that work it (keys for all companies, whose analyst may manage departments)',
            ],
        ],
        'teams' => [
            'label'   => 'Teams',
            'actions' => [
                'create' => 'Create teams (administrator keys for all companies only)',
                'update' => 'Change a team\'s name, description, order or active flag (administrator keys for all companies only)',
            ],
        ],
        'asset_locations' => [
            'label'   => 'Locations',
            'actions' => [
                'create' => 'Create locations in the key\'s companies (shared ones: keys for all companies)',
                'update' => 'Change a location\'s name, parent, order or shared flag in the key\'s companies',
            ],
        ],
        'reference' => [
            'label'   => 'Reference data',
            'actions' => [
                'read' => 'Read lookups: ticket statuses/priorities/types/origins, departments, teams, asset types/statuses/locations, suppliers (lite list), problem statuses/priorities, change statuses/types/priorities/impacts/categories, knowledge tags, task statuses/priorities/tags, CMDB relationship types, contract statuses/term tabs, payment schedules, supplier types/statuses, calendar categories, service incident statuses / impact levels, morning-check statuses, workflow triggers/actions catalogues, CMDB icon catalogue',
            ],
        ],
    ];
}

/**
 * Validate + normalise a raw permissions structure (from the admin UI or a
 * stored JSON blob) against the catalog. Unknown resources/actions are
 * dropped; the result is always ['resource' => ['action', ...]].
 *
 * @param mixed $raw  untrusted permissions map, ['resource' => ['action', ...]]; anything not an array gives []
 */
function apiV1NormalisePermissions($raw): array {
    if (!is_array($raw)) {
        return [];
    }
    $catalog = apiV1PermissionCatalog();
    $clean = [];
    foreach ($raw as $resource => $actions) {
        if (!isset($catalog[$resource]) || !is_array($actions)) {
            continue;
        }
        $valid = array_values(array_intersect(
            array_map('strval', $actions),
            array_keys($catalog[$resource]['actions'])
        ));
        if ($valid) {
            $clean[$resource] = $valid;
        }
    }
    return $clean;
}
