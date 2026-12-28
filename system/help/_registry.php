<?php
/**
 * System help — the topic registry.
 *
 * One entry per help page, keyed by slug. The slug matches the System area's
 * url in system/includes/areas.php (minus the trailing slash), which is also
 * the help page's filename: 'db-verify' => db-verify.php => the help for the
 * db-verify/ area.
 *
 * The registry owns:
 *   hero      — the page's H1 (English: System help is English-only, see _init.php)
 *   sub       — the hero standfirst
 *   sections  — the page's sections, in order. These drive BOTH the on-page
 *               sidebar nav (via _top.php, so a page never restates them) and
 *               the search index on index.php, which can deep-link to a section.
 *   terms     — extra English search synonyms, for words a person would type
 *               that appear in neither the title, the description nor a section.
 *
 * The card's icon, title and description are NOT repeated here — they come from
 * getSystemAreas() (translated), so a card and its help page cannot drift apart.
 * helpCards() joins the two; an area with no registry entry is simply not
 * offered a card, which is what stops the landing page linking to a help page
 * that does not exist.
 *
 * ADDING A HELP PAGE: add the entry here, then create <slug>.php which sets
 * $helpSlug and requires _top.php / _bottom.php. Nothing else to wire up — the
 * card, the search index and the sidebar all follow from this entry.
 *
 * @wiki Help-Page-House-Style
 */

/**
 * Every System help page, keyed by the slug of its System area, with its hero,
 * standfirst, sections (sidebar and search deep links) and extra search terms.
 *
 * @return array<string,array<string,mixed>> Help topics, keyed by slug. */
function getHelpTopics() {
    return [
        'encryption' => [
            'hero' => 'Encryption',
            'sub'  => 'Generate and look after the AES-256-GCM key that encrypts the sensitive credentials FreeITSM stores — vCenter logins, AI API keys and mailbox OAuth secrets.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'status',   'label' => 'Key status'],
                ['id' => 'setup',    'label' => 'Generating a key'],
                ['id' => 'whats',    'label' => "What's encrypted"],
                ['id' => 'backup',   'label' => 'Backups & recovery'],
            ],
            'terms' => 'aes key secret credentials at rest cipher rotate backup restore disaster recovery manifest what to back up veeam restic snapshot',
        ],
        'docker' => [
            'hero' => 'Docker',
            'sub'  => 'Turn on HTTPS for FreeITSM running in its Docker image, with a certificate for the name your people type - no certificate knowledge needed.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'why',      'label' => 'Why not Let\'s Encrypt'],
                ['id' => 'steps',    'label' => 'Turning HTTPS on'],
                ['id' => 'changes',  'label' => 'Changing the name or IP'],
                ['id' => 'proxy',    'label' => 'Behind a reverse proxy'],
                ['id' => 'testsys',  'label' => 'A test system'],   // GH #632
                ['id' => 'trouble',  'label' => 'Troubleshooting'],
            ],
            'terms' => 'https ssl tls certificate cert padlock not secure warning container compose 443 8443 dns hosts file root authority ca group policy intune reverse proxy load balancer cloudflare tunnel x-forwarded-for cf-connecting-ip trusted_proxies real ip client address remoteip',
        ],
        'analysts' => [
            'hero' => 'Analysts',
            'sub'  => 'Create the people who work in FreeITSM, decide who is an administrator, control which companies and modules each of them can reach, put them into teams and reset their passwords.',
            'sections' => [
                ['id' => 'overview',  'label' => 'Overview'],
                ['id' => 'list',      'label' => 'Finding people in the list'],
                ['id' => 'adding',    'label' => 'Adding an analyst'],
                ['id' => 'admin',     'label' => 'Administrators'],
                ['id' => 'signin',    'label' => 'Sign-in method'],
                ['id' => 'access',    'label' => 'Company & module access'],
                ['id' => 'teams',     'label' => 'Teams & departments'],
                ['id' => 'passwords', 'label' => 'Resetting a password'],
                ['id' => 'leavers',   'label' => 'Leavers'],
            ],
            'terms' => 'user staff agent account technician add person joiner leaver disable deactivate admin rights permissions anonymise anonymize gdpr forget erasure delete analyst reassign remove'
                     . ' group by company team tabs tree jump pages pagination filter search sort per page default view'
                     . " can't see tickets cannot see tickets no tickets empty queue locked out of system",
        ],
        'teams' => [
            'hero' => 'Teams',
            'sub'  => 'Group analysts into teams — service desk, infrastructure, applications — then use the team to grant the whole group the departments, companies and modules they need in one place instead of person by person.',
            'sections' => [
                ['id' => 'overview',    'label' => 'Overview'],
                ['id' => 'creating',    'label' => 'Creating a team'],
                ['id' => 'departments', 'label' => 'Departments'],
                ['id' => 'members',     'label' => 'Members'],
                ['id' => 'companies',   'label' => 'Company access'],
                ['id' => 'modules',     'label' => 'Module access'],
                ['id' => 'signin',      'label' => 'Sign-in method'],
                ['id' => 'deleting',    'label' => 'Deleting a team'],
            ],
            'terms' => 'group squad service desk membership queue visibility sso single sign-on login method follow team default'
                     . " can't see tickets cannot see tickets no tickets empty queue missing departments",
        ],
        'roles' => [
            'hero' => 'Roles',
            'sub'  => 'Let someone who is not a System administrator manage a specific module\'s settings — a training lead who runs the LMS, say — without handing them the whole System module. A role grants settings capabilities; you assign it to analysts or whole teams.',
            'sections' => [
                ['id' => 'overview',      'label' => 'What roles are for'],
                ['id' => 'two-layers',    'label' => 'Access vs administration'],
                ['id' => 'everyday',      'label' => 'Everyday work'],
                ['id' => 'creating',      'label' => 'Creating a role'],
                ['id' => 'assigning',     'label' => 'Assigning it'],
                ['id' => 'admins',        'label' => 'Administrators'],
                ['id' => 'notes',         'label' => 'Good to know'],
            ],
            'terms' => 'rbac role based access control permissions capabilities delegate grant manage settings lms manager who can change settings deny by default privilege',
        ],
        'modules' => [
            'hero' => 'Modules',
            'sub'  => 'Control which modules each analyst can open, by ticking the ones they need in a per-analyst access matrix.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'matrix',   'label' => 'The access matrix'],
                ['id' => 'effect',   'label' => 'What analysts see'],
                ['id' => 'read-only', 'label' => 'Read only'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'permissions hide show waffle licence enable disable feature read only reviewer auditor view only',
        ],
        'db-verify' => [
            'hero' => 'Database verification',
            'sub'  => 'Check that every table, column, key and index FreeITSM expects is present — and create anything that is missing — without touching your existing data.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'checks',   'label' => 'What it checks'],
                ['id' => 'running',  'label' => 'Running a check'],
                ['id' => 'results',  'label' => 'Reading the results'],
                ['id' => 'pending',  'label' => 'Pending rows & Fix'],
            ],
            'terms' => 'schema migration upgrade after update missing table column sql repair',
        ],
        // Added with the screen in 2.0.0; it shipped without one.
        'contributors' => [
            'hero' => 'Contributors',
            'sub'  => 'Thank-you cards for the people who have made a substantial contribution to FreeITSM - what they built, and when. The same on every install, because it is part of what FreeITSM is rather than something each site curates.',
            'sections' => [
                ['id' => 'overview',     'label' => 'Overview'],
                ['id' => 'cards',        'label' => 'Reading a card'],
                ['id' => 'adding',       'label' => 'Adding someone'],
                ['id' => 'contributing', 'label' => 'Want to be on it?'],
            ],
            'terms' => 'thanks credit acknowledgement community pull request volunteer author contribute github',
        ],
        'links' => [   // GH #591
            'hero' => 'Links',
            'sub'  => 'Put the other tools your team uses - password manager, tenant portals, remote access, monitoring - in the app launcher and Ctrl+K, and the ones everyone needs on the self-service portal.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'adding',   'label' => 'Adding a link'],
                ['id' => 'groups',   'label' => 'Groups'],
                ['id' => 'who',      'label' => 'Who sees a link'],
                ['id' => 'portal',   'label' => 'On the portal'],
                ['id' => 'mine',     'label' => 'Links of your own'],
                ['id' => 'editors',  'label' => 'Group editors and history'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'links bookmarks shortcuts launcher waffle tools password manager portal remote access monitoring icon ctrl+k command palette group self-service location department payroll hr my links personal own editor editors history audit preferences',
        ],
        'colours' => [
            'hero' => 'Module colours',
            'sub'  => 'Give each module its own colour so its icon and headers stand out at a glance across FreeITSM.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'change',   'label' => 'Changing a colour'],
                ['id' => 'reset',    'label' => 'Resetting to default'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'colors theme accent palette icon look',
        ],
        'branding' => [
            'hero' => 'Branding',
            'sub'  => 'Set your organisation logo and the default header/footer text that appears on branded output — diagrams and exported documents.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'name',     'label' => 'System name'],
                ['id' => 'back-link', 'label' => 'Link back to your site'],
                ['id' => 'logo',     'label' => 'Logo'],
                ['id' => 'slots',    'label' => 'Header & footer text'],
                ['id' => 'tokens',   'label' => 'Tokens'],
                ['id' => 'screens',  'label' => 'The three branded screens'],
                ['id' => 'files',    'label' => 'Files desktop logo'],
                ['id' => 'save',     'label' => 'Saving & resetting'],
            ],
            'terms' => 'logo brand company name system name service desk page title browser tab bookmark letterhead export pdf watermark login screen background image portal home wallpaper sign-in files desktop corner welcome heading headline what would you like to do',
        ],
        // Security overview (6.6.0): every way in from outside, read only.
        'security-overview' => [
            'hero' => 'Security overview',
            'sub'  => 'Every way someone outside can reach this FreeITSM - signing in, the portal, apps and keys, links that work without signing in, and services that call in - on one page, with what protects each one and where its activity is recorded. Nothing on the page changes a setting.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'reading',  'label' => 'Reading a row'],
                ['id' => 'amber',    'label' => 'Worth a second look'],
                ['id' => 'bans',     'label' => 'Banned right now'],
                ['id' => 'logs',     'label' => 'Where activity is logged'],
            ],
            'terms' => 'security overview attack surface ways in entry points exposure external public audit review hardening mfa lockout ip ban api keys mcp oauth portal login survey links calendar feeds webhooks web chat agents',
        ],
        'security' => [
            'hero' => 'Security',
            'sub'  => 'Harden local sign-in with trusted-device, password-expiry, account-lockout and IP-ban controls - for analysts and the self-service portal. These settings only affect FreeITSM passwords — people who sign in through an identity provider are governed by that provider instead.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'selfreg',  'label' => 'Portal sign-up'],   // 5.12.0
                ['id' => 'trusted',  'label' => 'Trusted device'],
                ['id' => 'keep',     'label' => 'Keep me signed in'],
                ['id' => 'password', 'label' => 'Password expiry'],
                ['id' => 'lockout',  'label' => 'Account lockout'],
                ['id' => 'ipban',    'label' => 'IP ban'],
                ['id' => 'attachments', 'label' => 'Attachments'],
            ],
            'terms' => 'brute force locked out failed attempts hardening rotation ban blocked attachment size limit upload mb php remember me stay signed in logged out session timeout'
                     . ' self registration register sign up signup portal account approve approval pending declined domain allowed domains stranger rate limit',
        ],
        // A step-by-step guide, not a System area: no landing card, reached from
        // the provider dialog's Groups and teams tab and from the Authentication help.
        'sso-groups' => [
            'hero' => 'Setting up groups and teams from single sign-on',
            'sub'  => 'A step-by-step guide, with a checklist to tick off as you go: make your identity provider send its groups, then use them in FreeITSM to decide who can be an analyst, who is an administrator and which teams people are in.',
            'sections' => [
                ['id' => 'overview', 'label' => 'How it works'],
                ['id' => 'before',   'label' => 'Before you start'],
                ['id' => 'provider', 'label' => 'In your identity provider'],
                ['id' => 'freeitsm', 'label' => 'In FreeITSM'],
                ['id' => 'test',     'label' => 'Test it'],
                ['id' => 'trouble',  'label' => 'If it does not work'],
            ],
            'terms' => 'claims groups roles entra azure ad microsoft okta keycloak object id checklist guide setup step by step analyst group administrator group teams',
        ],
        'sso' => [
            'hero' => 'Authentication',
            'sub'  => 'Choose how people sign in: single sign-on through an identity provider (Microsoft Entra, Google, Okta, Keycloak or any OpenID Connect provider), or against your LDAP / Active Directory. Local passwords keep working as a fallback. A Microsoft Entra ID provider can also import people, groups and membership through Microsoft Graph, and a CardDAV address book lives here too, as a source of contact details rather than a way to sign in.',
            'sections' => [
                ['id' => 'overview',   'label' => 'Overview'],
                ['id' => 'which',      'label' => 'Single or multi-company?'],
                ['id' => 'single',     'label' => 'Single-company setup'],
                ['id' => 'multi',      'label' => 'Multi-company (MSP) setup'],
                ['id' => 'jit-rules',  'label' => 'Auto-create rules'],
                ['id' => 'profile-sync','label' => 'Profile sync'],
                ['id' => 'passwords',   'label' => 'Changing a password'],
                ['id' => 'sso-groups', 'label' => 'Groups from the identity provider'],
                ['id' => 'portal-domains','label' => 'Portal: route by email domain'],
                ['id' => 'ldap',       'label' => 'LDAP / Active Directory'],
                ['id' => 'ldap-setup', 'label' => 'Setting up a directory'],
                ['id' => 'ldap-groups','label' => 'Controlling access by group'],
                ['id' => 'ldap-faq',   'label' => 'LDAP troubleshooting'],
                ['id' => 'carddav',        'label' => 'CardDAV address books'],
                ['id' => 'carddav-setup',  'label' => 'Connecting an address book'],
                ['id' => 'carddav-scope',  'label' => 'Choosing which contacts'],
                ['id' => 'carddav-fields', 'label' => 'What gets imported'],
                ['id' => 'carddav-write',  'label' => 'Sending changes back'],
                ['id' => 'carddav-diagnostics', 'label' => 'Checking it is working'],
                ['id' => 'carddav-safety', 'label' => 'Safety, leavers & scheduling'],
                ['id' => 'carddav-faq',    'label' => 'CardDAV troubleshooting'],
                ['id' => 'entra',          'label' => 'Importing from Entra ID'],
                ['id' => 'entra-setup',    'label' => 'Connecting to Microsoft Graph'],
                ['id' => 'entra-scope',    'label' => 'Choosing people and groups'],
                ['id' => 'entra-fields',   'label' => 'What Entra imports'],
                ['id' => 'entra-schedule', 'label' => 'Entra safety & scheduling'],
                ['id' => 'entra-faq',      'label' => 'Entra troubleshooting'],
                ['id' => 'directory-maintenance', 'label' => 'Looking after imported people'],
                ['id' => 'experience', 'label' => 'What people see'],
                ['id' => 'breakglass', 'label' => 'Break-glass & safety'],
                ['id' => 'faq',        'label' => 'Troubleshooting'],
            ],
            // ⚠️ TWO search haystacks reach this page and both need a new
            // feature's words: this string, and the landing card's
            // `sso_keywords` in lang/en/system.php. Fixing one leaves the
            // feature half-findable — see #1645.
            'terms' => 'oidc openid connect saml entra azure ad google okta keycloak login federation directory writes group membership access services'
                     . ' ldap active directory domain controller dc bind base dn service account samba openldap'
                     . ' freeipa 389 memberof samaccountname objectguid starttls ldaps nested groups'
                     . " no such object cannot log in can't sign in invalid credentials directory"
                     . ' carddav card dav addressbook address book vcard vcf contacts contact sync import people'
                     . ' baikal sabredav sabre nextcloud owncloud radicale thunderbird apple contacts groups'
                     . ' categories tags kind group member digest basic phone number job title department office'
                     . ' write back writeback two-way two way send changes back update the address book'
                     . ' read-only permission privilege etag conflict changed since'
                     . ' microsoft graph directory sync import users import groups group membership members'
                     . ' user.read.all groupmember.read.all application permissions admin consent client secret'
                     . ' tenant id object id guests external users aadsts7000215 aadsts7000222 scheduled task cron'
                     . ' field mapping attribute mapping extensionattribute extension attribute onpremisesextensionattributes employeeorgdata division city'
                     . ' add to address book new contact create card not in address book link person'
                     . ' log logging troubleshoot diagnose health check drift compare d015 d016'
                     . ' email domain domains route redirect straight to microsoft 365 m365 portal first sign-in hide button email only'
                     . ' jit just-in-time auto-create auto create provision analyst portal fallback profile sync job title department claims'
                     . ' not writing failed unreachable server response refused',
        ],
        'api' => [
            'hero' => 'API',
            'sub'  => 'FreeITSM has a REST API so other systems — monitoring tools, scripts, portals, RMM platforms — can create and work tickets programmatically. You create keys here in System, decide exactly what each key may do, and test everything from the built-in documentation page.',
            'sections' => [
                ['id' => 'overview',    'label' => 'Overview'],
                ['id' => 'keys',        'label' => 'Creating keys'],
                ['id' => 'permissions', 'label' => 'Permissions'],
                ['id' => 'companies',   'label' => 'Company scope'],
                ['id' => 'using',       'label' => 'Using the API'],
                ['id' => 'docs',        'label' => 'Docs & testing'],
                ['id' => 'mcp',         'label' => 'AI assistants (MCP)'],
                ['id' => 'mcp-signin',  'label' => 'MCP sign-in'],
                ['id' => 'restrict',    'label' => 'Where and when'],
                ['id' => 'threats',     'label' => 'Threat protection'],
                ['id' => 'activity',    'label' => 'Activity log'],
                ['id' => 'safety',      'label' => 'Good practice'],
            ],
            'terms' => 'rest json integration token bearer key endpoint curl script automation'
                     . ' threat protection security stolen key leaked download limit documents download alert suspend switched off'
                     . ' allowed ip address addresses range allow list whitelist hours office hours time window new address probing enumeration guessing brute force blocked',
        ],
        'webhooks' => [
            'hero' => 'Webhooks',
            'sub'  => 'Push events out of FreeITSM to Slack, Teams, Discord or any URL. You build a webhook as an action inside a workflow — this page is the control room that shows whether they are actually being delivered.',
            'sections' => [
                ['id' => 'overview',  'label' => 'Overview'],
                ['id' => 'building',  'label' => 'Building a webhook'],
                ['id' => 'worker',    'label' => 'The delivery worker'],
                ['id' => 'log',       'label' => 'The delivery log'],
                ['id' => 'replay',    'label' => 'Replaying a delivery'],
                ['id' => 'retention', 'label' => 'Payload retention'],
                ['id' => 'security',  'label' => 'Signing & encryption'],
                ['id' => 'trouble',   'label' => 'Troubleshooting'],
            ],
            'terms' => 'slack teams discord outgoing http post notify integration hmac signature retry dead letter cron queue not sending',
        ],
        'preferences' => [
            'hero' => 'Preferences',
            'sub'  => 'Your own personal settings — interface language, where toasts pop up, what reaches the notification bell (and whether it shows on your desktop or emails you about tasks), how left-hand panels behave, a few display and task options and your work calendar. Each choice is saved to your account and follows you to any browser you sign in from.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'language', 'label' => 'Interface language'],
                ['id' => 'module-sections', 'label' => 'Coming back to a module'],   // GH #376
                ['id' => 'record-previews', 'label' => 'Record previews'],   // #459
                ['id' => 'module-order', 'label' => 'Module order'],
                ['id' => 'settings-view', 'label' => 'Settings: Tabs or One page'],   // GH #399
                ['id' => 'money',    'label' => 'Money'],
                ['id' => 'toasts',   'label' => 'Toasts'],
                ['id' => 'bell',     'label' => 'Notification bell'],
                ['id' => 'panels',   'label' => 'Left panels'],
                ['id' => 'display',  'label' => 'Display options'],
                ['id' => 'tasks',    'label' => 'Tasks'],
                ['id' => 'workcal',  'label' => 'My work calendar'],
                ['id' => 'links',    'label' => 'Links'],   // discussion #599
            ],
            'terms' => 'my settings personal language locale translate toast popup dark mode timezone'
                     . ' my work calendar outlook caldav nextcloud icloud subscribe link which calendar sign in to my calendar'
                     . ' search panel closing close when i click away click outside escape dismiss search window search popup'
                     . ' record preview hover mouse over badge info icon popup card peek'
                     . ' notification bell chime sound desktop notifications windows notification edge push popup'
                     . ' email when a task is assigned task assigned email subtasks board hide completed subtasks opening a task'
                     . ' settings tabs one page index search settings why is this here explain bell who did it company at sign-in remember company'
                     . ' watchtower refresh wall screen change list labels coloured plain text',
        ],
        'demo-data' => [
            'hero' => 'Demo data',
            'sub'  => 'Fill a fresh FreeITSM with realistic sample data — analysts, tickets, assets, software, a CMDB and more — so you can evaluate every module without typing in your own records. Import each module on its own, and remove it again just as easily.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'whats',    'label' => "What's included"],
                ['id' => 'how',      'label' => 'How to import'],
                ['id' => 'cli',      'label' => 'From the command line'],
                ['id' => 'remove',   'label' => 'Removing demo data'],
                ['id' => 'tips',     'label' => 'Tips & gotchas'],
            ],
            'terms' => 'sample test evaluation trial seed fake example populate command line cli script unattended deploy hosting docker',
        ],
        'debug-tools' => [
            'hero' => 'Debug tools',
            'sub'  => 'A catalogue of self-contained diagnostics that probe a failing flow and return a plain-text report you can copy straight back to support.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'how',      'label' => 'How to run one'],
                ['id' => 'tools',    'label' => 'The diagnostics'],
                ['id' => 'safety',   'label' => 'When to use them'],
            ],
            'terms' => 'diagnostics troubleshoot broken not working support report logs test',
        ],
        'companies' => [
            'hero' => 'Companies',
            'sub'  => 'Run several separate client companies from one FreeITSM install — keeping each one\'s people, tickets and inbound email apart — or just one, invisibly, if that\'s all you need.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'adding',   'label' => 'Adding companies'],
                ['id' => 'logo',     'label' => 'Company logo'],
                ['id' => 'email',    'label' => 'Routing inbound email'],
                ['id' => 'senders',  'label' => 'Personal & free email'],
                ['id' => 'summary',  'label' => 'How email reaches a company'],
                ['id' => 'references', 'label' => 'Outside reference, tax ID and ERP sync'],
                ['id' => 'support',  'label' => 'One company supporting another'],
                ['id' => 'acts-for', 'label' => 'One person, several companies'],   // GH #398
                ['id' => 'lists',    'label' => 'Many companies: searching the lists'],   // GH #358
            ],
            'terms' => 'tenant msp client customer search box dropdown long list thousands switch company'
                     . ' msp client customer multi-tenancy separate organisation domain logo files desktop'
                     . ' external reference erp crm sync upsert api tax id vat afm search'
                     . ' supports support provider outsourced raise with wrong company warning looks like dismiss',
        ],
        // Locations (GH #311).
        'locations' => [
            'hero' => 'Locations',
            'sub'  => 'Your organisation\'s sites, buildings, floors and rooms as one tree, for each company - the list that assets and forms pick from.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What a location is here'],
                ['id' => 'tree',      'label' => 'Building the tree'],
                ['id' => 'companies', 'label' => 'Companies and shared locations'],
                ['id' => 'used',      'label' => 'Where locations are used'],
                ['id' => 'assets',    'label' => 'The same list in Assets'],
            ],
            'terms' => 'location locations site sites building buildings floor floors room rooms office offices campus branch data centre datacenter people person ticket tickets contract contracts project projects requester in use'
                     . ' hierarchy tree parent child sub-location shared every company form forms lookup portal asset assets moved where',
        ],
        // Cost centres (GH #160).
        'cost-centres' => [
            'hero' => 'Cost Centres',
            'sub'  => 'Keep your finance department\'s cost centres in FreeITSM, for each company - by hand, from a spreadsheet, or kept in step with your accounting system through the API.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What a cost centre is here'],
                ['id' => 'codes',     'label' => 'Codes and leading zeros'],
                ['id' => 'hierarchy', 'label' => 'Building a hierarchy'],
                ['id' => 'inactive',  'label' => 'Inactive or delete?'],
                ['id' => 'charging',  'label' => 'Charging assets, contracts and people'],
                ['id' => 'owner',     'label' => 'An owner and a deputy'],   // GH #160 Part B
                ['id' => 'observers', 'label' => 'Observers'],               // 7.1
                ['id' => 'billing',   'label' => 'Billing details (Bill to)'],   // GH #614
                ['id' => 'import',    'label' => 'Importing and exporting'],
                ['id' => 'api',       'label' => 'Syncing from your finance system'],
            ],
            'terms' => 'cost center centers nominal code codes finance accounting erp sap datev sage xero budget charge code'
                     . ' kostenstelle excel xlsx csv import export spreadsheet leading zero zeros 0010 hierarchy parent child'
                     . ' inactive retire sync nightly rest api charge charged asset assets contract contracts person people user users'
                     . ' owner deputy substitute responsible budget holder verantwortlicher stellvertreter people group team approve approval'
                     . ' billing bill to invoice address site location purchase order po rechnungsadresse',
        ],
        // Chart of accounts (GH #282).
        'accounts' => [
            'hero' => 'Chart of Accounts',
            'sub'  => 'Keep your finance department\'s accounts in FreeITSM, for each company - each an expense, fixed asset, payroll or income - by hand, from a spreadsheet, or kept in step with your finance system through the API.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What an account is here'],
                ['id' => 'kinds',     'label' => 'The kind of account'],
                ['id' => 'codes',     'label' => 'Codes and leading zeros'],
                ['id' => 'hierarchy', 'label' => 'Building a hierarchy'],
                ['id' => 'inactive',  'label' => 'Inactive or delete?'],
                ['id' => 'import',    'label' => 'Importing and exporting'],
                ['id' => 'catalogue', 'label' => 'A second catalogue'],   // 6.4.0
                ['id' => 'api',       'label' => 'Syncing from your finance system'],
            ],
            'terms' => 'chart of accounts account accounts code codes general ledger gl nominal ledger expense opex capex fixed asset capitalise capitalize'
                     . ' payroll salaries income revenue finance accounting erp sap datev sage xero konto kontenplan sachkonto kontoart'
                     . ' excel xlsx csv import export spreadsheet leading zero hierarchy parent child inactive retire sync nightly rest api kind type'
                     . ' second catalogue public budget codes lender mapping map maps to not mapped reported under',
        ],
        // Photo Album - just for fun.
        'photo-album' => [
            'hero' => 'Photo Album',
            'sub'  => 'Take your picture with the webcam and turn it into ASCII art - live, in your browser, with no AI involved.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What it does'],
                ['id' => 'camera',   'label' => 'Taking a picture'],
                ['id' => 'styles',   'label' => 'Styles and screens'],
                ['id' => 'adjust',   'label' => 'Getting a good likeness'],
                ['id' => 'album',    'label' => 'Your album and privacy'],
            ],
            'terms' => 'photo album picture webcam camera selfie ascii art braille text art fun green screen amber colour'
                     . ' dithering contrast brightness sharpen upload copy download png txt https secure camera blocked',
        ],
        'help-assistant' => [
            'hero' => 'Help assistant',
            'sub'  => 'A help icon on every page that finds the right part of the help for a question - and it works with no AI at all.',
            'sections' => [
                ['id' => 'overview',    'label' => 'What it is'],
                ['id' => 'no-ai',       'label' => 'It works without AI'],
                ['id' => 'turning-on',  'label' => 'Turning it on'],
                ['id' => 'using',       'label' => 'Using it'],
                ['id' => 'permissions', 'label' => 'What it shows'],
                ['id' => 'index',       'label' => 'The help index'],
                ['id' => 'unanswered',  'label' => 'Unanswered questions'],
                ['id' => 'meaning',     'label' => 'Matching by meaning'],
                ['id' => 'answers',     'label' => 'Written answers'],
                ['id' => 'coming',      'label' => 'What each step adds'],
            ],
            'terms' => 'help assistant chat chatbot bot ai question ask how do i learn search help find'
                     . ' rebuild index embedding key no ai key needed per analyst who has it',
        ],
        // Talk (voice assistant stage 2).
        'talk' => [
            'hero' => 'Talk',
            'sub'  => 'Ask FreeITSM anything you look after, by voice or by typing - read-only, as the person asking.',
            'sections' => [
                ['id' => 'overview',   'label' => 'What it is'],
                ['id' => 'ask',        'label' => 'What you can ask'],
                ['id' => 'leaves',     'label' => 'What leaves the server'],
                ['id' => 'turning-on', 'label' => 'Turning it on'],
                ['id' => 'live',       'label' => 'OpenAI live voice'],
                ['id' => 'defences',   'label' => 'Text written by outsiders'],
            ],
            'terms' => 'talk voice speak speech microphone hands free car assistant ai ask question queue sla breach approval read aloud changes problems contracts renewals warranty lease calendar checklist knowledge review cmdb morning checks uptime mcp tools watchtower domains certificates workflow training lms report packs files diagram engineering wiki',
        ],
        'status-portal' => [
            'hero' => 'Service status on the portal',
            'sub'  => 'Whether the people who raise tickets also see the incidents behind an outage, and the updates your team has marked as external — and how much history to show them.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What this adds'],
                ['id' => 'before',   'label' => 'Read before switching on'],
                ['id' => 'history',  'label' => 'How much history'],
                ['id' => 'using',    'label' => 'Living with it'],
            ],
            'terms' => 'status page outage incident public transparency customers end users deflection'
                     . ' external update resolved uptime downtime service health portal'
                     . ' customers can see incidents should i turn this on',
        ],
        'portal-designer' => [
            'hero' => 'Portal home page',
            'sub'  => 'Arrange the page people land on in the self-service portal - sections, columns and blocks - with a design for each company if you need one.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What this page does'],
                ['id' => 'sections',  'label' => 'Sections and columns'],
                ['id' => 'blocks',    'label' => 'Blocks'],
                ['id' => 'looks',     'label' => 'Looks and templates'],
                ['id' => 'style',     'label' => 'Style'],
                ['id' => 'menu',      'label' => 'Menu'],
                ['id' => 'companies', 'label' => 'A design for each company'],
            ],
            'terms' => 'self-service portal home page dashboard designer layout arrange drag drop blocks widgets'
                     . ' sections columns two thirds one third cards classic template look heading rename terminology'
                     . ' company per company multi-company brand style colour scheme header background cards corners shadows font buttons footer sticky',
        ],
        'portal-profile' => [
            'hero' => 'Portal profile',
            'sub'  => 'Which of their own contact details people may change in the self-service portal, and whether a customer from your address book may change theirs there too.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What this decides'],
                ['id' => 'fields',    'label' => 'What people may change'],
                ['id' => 'directory', 'label' => 'Directories and address books'],
            ],
            'terms' => 'self-service portal my account profile own details contact details job title office location'
                     . ' phone mobile department employee id manager email edit read-only greyed out'
                     . ' gdpr article 16 rectification carddav address book write back customers update themselves',
        ],
        'feature-bingo' => [
            'hero' => 'Feature Bingo',
            'sub'  => 'One card for everything FreeITSM can do, a star for each one set up here, and an explainer of why the rest are worth a look.',
            'sections' => [
                ['id' => 'overview',   'label' => 'What it is'],
                ['id' => 'cards',      'label' => 'Reading a card'],
                ['id' => 'not-for-us', 'label' => 'Not for us'],
                ['id' => 'developers', 'label' => 'For developers: adding a card'],
            ],
            'terms' => 'feature bingo features stars setup checklist getting started adoption what can it do'
                     . ' not for us dismiss tier essential recommended extra category explore configured',
        ],
        // Portal managers (discussion #62).
        'managers' => [
            'hero' => 'Managers',
            'sub'  => 'Let people in the self-service portal see the tickets of the people they manage - from your directory\'s reporting line, from lines you set up, or both - and decide what they see of a confidential ticket.',
            'sections' => [
                ['id' => 'overview',     'label' => 'What a manager is'],
                ['id' => 'sources',      'label' => 'Where managers come from'],
                ['id' => 'rules',        'label' => 'The rules that always apply'],
                ['id' => 'confidential', 'label' => 'Confidential tickets'],
                ['id' => 'views',        'label' => 'Who has looked'],
                ['id' => 'list',         'label' => 'The list of managers'],
                ['id' => 'settings',     'label' => 'The settings'],
                ['id' => 'before',       'label' => 'Before you switch on'],
            ],
            'terms' => 'manager line manager head of department team tickets reports direct reports reporting line'
                     . ' active directory manager attribute management lines exclusion exclude department renamed'
                     . ' people group everyone confidential stub hidden who has seen viewed privacy grievance'
                     . ' leavers left reply close portal self-service see other people\'s tickets oversight'
                     . ' notify notification email bell alert new ticket tell manager',
        ],
        'search' => [
            'hero' => 'Search',
            'sub'  => 'What the search index holds, why a particular document or short word is not being found, when a rebuild is actually needed, and switching on Global Search.',
            'sections' => [
                ['id' => 'overview',    'label' => 'What this page is for'],
                ['id' => 'index',       'label' => 'What the index holds'],
                ['id' => 'min-word',    'label' => 'Short words'],
                ['id' => 'attachments', 'label' => 'Attachments'],
                ['id' => 'rebuild',     'label' => 'Rebuilding'],
                ['id' => 'global-admin', 'label' => 'Global Search'],
            ],
            'terms' => 'search index fulltext full text rebuild reindex not found cannot find missing'
                     . ' attachment pdf scanned ocr tika extract ft_min_word_len innodb_ft_min_token_size'
                     . ' three letter acronym vpn dns sql short words ignored stale drifted'
                     . " search returns nothing can't find a ticket search not working"
                     . ' global search everywhere all modules switch on enable search box home page',
        ],
        'calendar-sync' => [
            'hero' => 'Calendar sync',
            'sub'  => 'Put analysts\' scheduled tickets into the calendars they already use - Outlook or any CalDAV server - optionally let changes made there come back, and decide whether they may publish a subscription link.',
            'sections' => [
                ['id' => 'overview',   'label' => 'Two different things'],
                ['id' => 'permission', 'label' => 'The permission'],
                ['id' => 'caldav',     'label' => 'CalDAV servers'],
                ['id' => 'connection', 'label' => 'A Microsoft 365 connection'],
                ['id' => 'people',     'label' => 'Who syncs where'],
                ['id' => 'inbound',    'label' => 'Changes in the calendar'],
                ['id' => 'feeds',      'label' => 'Subscription links'],
            ],
            'terms' => 'calendar sync outlook exchange graph microsoft 365 m365 azure app registration'
                     . ' calendars.readwrite application permission admin consent application access policy'
                     . ' ical ics subscribe feed secret link google apple thunderbird two way'
                     . ' cron calendar_sync_pull webhook notification url graph_notify client secret expired'
                     . ' appointments scheduled work tasks unschedule deleted appointment'
                     . ' multiple connections several both microsoft and caldav which calendar'
                     . ' caldav webdav dav nextcloud baikal radicale sogo icloud fastmail sabredav sabre/dav'
                     . ' app password digest basic sign-in own calendar per analyst switch provider',
        ],
        'ai' => [
            'hero' => 'AI thinking',
            'sub'  => 'Whether each AI feature may use a model\'s extended thinking. It is off by default because, measured on this install, off was eight times faster and the better answer.',
            'sections' => [
                ['id' => 'overview',    'label' => 'What it is'],
                ['id' => 'evidence',    'label' => 'Why off is the default'],
                ['id' => 'per-feature', 'label' => 'One switch per feature'],
                ['id' => 'providers',   'label' => 'Which providers'],
                ['id' => 'own-model',   'label' => 'Your own model server'],
            ],
            'terms' => 'ai thinking extended thinking reasoning model openrouter anthropic openai claude gpt'
                     . ' ollama lm studio vllm localai local model self-hosted on premises openai-compatible custom endpoint base url air-gapped'
                     . ' slow expensive tokens budget cost summarise summarize draft extract'
                     . ' no effect no api key why is the ai slow ai answers are bad',
        ],
        'browser-extension' => [
            'hero' => 'Browser extension',
            'sub'  => 'Who may connect the Watchtower browser extension, how each person connects their own, and what happens to the old shared keys.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What it is'],
                ['id' => 'who',      'label' => 'Who may connect'],
                ['id' => 'connect',  'label' => 'Connecting a browser'],
                ['id' => 'old-keys', 'label' => 'Old shared keys'],
                ['id' => 'remove',   'label' => 'Removing a browser'],
            ],
            'terms' => 'browser extension chrome edge watchtower toolbar popup badge connect allow api key software settings shared key inventory agent stopped working',
        ],
        'ai-tools' => [
            'hero' => 'AI tools',
            'sub'  => 'Which ready-made questions Talk and Warbot may answer through your AI provider. Sensitive ones - personal details, ticket text - start off.',
            'sections' => [
                ['id' => 'overview',  'label' => 'What a tool is'],
                ['id' => 'choosing',  'label' => 'Choosing the tools'],
                ['id' => 'sensitive', 'label' => 'Sensitive tools'],
                ['id' => 'warbot',    'label' => 'Warbot and channels'],
                ['id' => 'mcp',       'label' => 'Why MCP is not here'],
            ],
            'terms' => 'ai tools talk warbot mcp provider openai anthropic privacy gdpr personal data people details phone email'
                     . ' sensitive allow block untick switch off tool list what does the ai see war room channel',
        ],
        'ai-activity' => [
            'hero' => 'AI activity',
            'sub'  => 'Every call FreeITSM makes to an AI provider - what was asked, by which feature, for whom, and what it used. Prompts are kept only if you choose.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What is recorded'],
                ['id' => 'reading',  'label' => 'Reading the log'],
                ['id' => 'prompts',  'label' => 'Keeping prompts and responses'],
                ['id' => 'siem',     'label' => 'Sending it to a SIEM'],
                ['id' => 'keep',     'label' => 'How long it is kept'],
            ],
            'terms' => 'ai activity log audit usage tokens cost provider model prompt response retention keep gdpr personal data'
                     . ' siem sentinel splunk wazuh json lines compliance eu ai act auditor who used ai failed calls',
        ],
        'integrations' => [
            'hero' => 'Integrations',
            'sub'  => 'Connections to the systems FreeITSM talks to — Jira and Azure DevOps for bugs, Slack for intake, and Apache Tika for reading documents.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What lives here'],
                ['id' => 'trackers', 'label' => 'Jira & Azure DevOps'],
                ['id' => 'slack',    'label' => 'Slack'],
                ['id' => 'tika',     'label' => 'Apache Tika'],
            ],
            'terms' => 'integration jira azure devops ado work item issue tracker bug escalate developer'
                     . ' api token personal access token pat project key mapping resolved status'
                     . ' slack channel thread message to ticket intake'
                     . ' tika document reading pdf ocr scanned searchable attachment text extraction',
        ],
        'currencies' => [
            'hero' => 'Currencies',
            'sub'  => 'Every currency in use in the world is available wherever FreeITSM records money. This page sets which ones come first, which one new records start in, and how amounts are written; any analyst can choose their own format in Preferences.',
            'sections' => [
                ['id' => 'overview',   'label' => 'What this sets'],
                ['id' => 'favourites', 'label' => 'Favourites and the default'],
                ['id' => 'format',     'label' => 'How amounts are written'],
                ['id' => 'exceptions', 'label' => 'Exceptions'],
                ['id' => 'per-person', 'label' => 'When somebody wants their own'],
                ['id' => 'unknown',    'label' => 'Codes that are not recognised'],
            ],
            'terms' => 'currency currencies money cost price value amount gbp usd eur idr rupiah pound dollar euro'
                     . ' symbol code decimal places thousands separator comma dot space indian lakh crore'
                     . ' favourite favourites default iso 4217 format exception preferences retired'
                     . ' contracts licences domains leases projects',
        ],
        // Discussion #545.
        'profile-photos' => [
            'hero' => 'Profile photos',
            'sub'  => 'Photos of people and analysts beside their names - where they come from, the one rule between a hand-set photo and a directory one, and who may change them.',
            'sections' => [
                ['id' => 'overview', 'label' => 'What this does'],
                ['id' => 'settings', 'label' => 'The two ticks'],
                ['id' => 'sources',  'label' => 'Where photos come from'],
                ['id' => 'picture',  'label' => 'What picture works'],
                ['id' => 'who',      'label' => 'Who may change a photo'],
                ['id' => 'leavers',  'label' => 'When someone leaves'],
            ],
            'terms' => 'profile photo picture avatar headshot face image initials people analysts requester'
                     . ' microsoft 365 entra graph active directory ldap thumbnailphoto jpegphoto import sync'
                     . ' upload remove preferences rest api hr privacy gdpr leaver anonymise',
        ],
        'date-formats' => [
            'hero' => 'Date and time formats',
            'sub'  => 'How dates and times are written across FreeITSM. This is the default for everyone; any analyst can choose a different one for themselves in Preferences.',
            'sections' => [
                ['id' => 'overview',   'label' => 'What this sets'],
                ['id' => 'choices',    'label' => 'The choices'],
                ['id' => 'scope',      'label' => 'What it does not change'],
                ['id' => 'per-person', 'label' => 'When somebody wants their own'],
                ['id' => 'typing',     'label' => 'Typing a date'],
            ],
            'terms' => 'date format time format 24 hour 12 hour am pm ddmmyyyy mmddyyyy iso 8601 date picker calendar first day of the week monday sunday typing'
                     . ' dd/mm/yyyy mm/dd/yyyy yyyy-mm-dd european american british locale regional'
                     . ' month name timezone preferences per analyst default',
        ],
        'topology' => [
            'hero' => 'Topology',
            'sub'  => 'A read-only map of how your install actually fits together — every company with its mailboxes, domains, sign-in providers and analysts underneath it. The fastest way to answer "is this set up the way I think it is?"',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'reading',  'label' => 'Reading the tree'],
                ['id' => 'company',  'label' => "What's under a company"],
                ['id' => 'global',   'label' => 'Global & shared'],
                ['id' => 'using',    'label' => 'What to check for'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'map overview tree structure relationships diagram graph audit review who has access mailbox domain',
        ],
        'storage-usage' => [
            'hero' => 'Storage usage',
            'sub'  => 'Every folder FreeITSM keeps files in - attachments, documents, Files, learning content and the rest - where it is on the server, how many files it holds and how much space they take. Nothing on the page changes anything.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'columns',  'label' => 'Reading the table'],
                ['id' => 'backups',  'label' => 'Backups and Docker'],
            ],
            'terms' => 'storage disk space folder folders path where uploads attachments size usage full backup volume docker s3 move relocate',
        ],
        'maintenance' => [
            'hero' => 'Maintenance',
            'sub'  => 'Data gets left behind: a department is deleted and its tickets keep pointing at it. Maintenance gathers the tools that find it and put it right, and says on each one how much it has found.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'tools',    'label' => 'The tools'],
                ['id' => 'counts',   'label' => 'The counts'],
            ],
            'terms' => 'cleanup clean up tidy orphaned orphans left behind stale broken repair fix housekeeping',
        ],
        'intune-user-mismatch' => [
            'hero' => 'Assets whose Intune user differs',
            'sub'  => 'A laptop handed on in Intune is not handed on here by itself. This lists the assets held by one person here while Intune names another, so somebody can decide - or Intune can be left to follow its own changes.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'why',      'label' => 'Why they differ'],
                ['id' => 'fixing',   'label' => 'Settling them'],
            ],
            'terms' => 'intune primary user holder mismatch differs handed on reassigned laptop custody follow entra',
        ],
        'intune-left-out' => [
            'hero' => 'Assets whose Intune device is left out',
            'sub'  => 'The Intune import can bring in only company-owned devices. A device imported before that the filter now leaves out is kept, not deleted - and its asset is listed here to check.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'filter',   'label' => 'The filter'],
                ['id' => 'before',   'label' => 'Devices imported before'],
            ],
            'terms' => 'intune filter left out excluded personal byod company owned owner device to be checked',
        ],
        'custom-fields' => [
            'hero' => 'Custom fields',
            'sub'  => 'Make up the fields your companies and people need - an account manager, a support tier, a badge number - and fill them in on the company and the person, or through the REST API.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'kinds',    'label' => 'Kinds of field'],
                ['id' => 'people',   'label' => 'People and companies'],
                ['id' => 'api',      'label' => 'The REST API'],
            ],
            'terms' => 'custom fields field extra attributes company companies people person erp crm api required dropdown',
        ],
        'translations' => [
            'hero' => 'Translations',
            'sub'  => 'Fill the gaps in a language yourself: download the strings it is missing, translate them anywhere, upload them back - checked and used straight away.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'steps',    'label' => 'Download, translate, upload'],
                ['id' => 'manage',   'label' => 'Export and Remove'],
            ],
            'terms' => 'translations translate language languages locale i18n missing strings upload download export',
        ],
        'delete-records' => [
            'hero' => 'Delete records',
            'sub'  => 'Remove an asset or a person made by mistake or in testing - after seeing everything that depends on it - into a bin you can restore from.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'retire',   'label' => 'Retire, or delete'],
                ['id' => 'bin',      'label' => 'The bin, and Restore'],
            ],
            'terms' => 'delete remove record mistake test data cleanup asset person people user imported bin restore retire dependencies purge',
        ],
        'files-held' => [
            'hero' => 'Deleted folders kept',
            'sub'  => 'The Files recycle bin only deletes a folder for good when whoever deleted it could have deleted all of it. The rest are kept, past their date, and listed here with what to do.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'why',      'label' => 'Why a folder is kept'],
                ['id' => 'resolve',  'label' => 'Resolving one'],
            ],
            'terms' => 'files recycle bin deleted folder kept held retention purge permanently subfolder permission restore',
        ],
        'locations-in-use' => [
            'hero' => 'Locations in use',
            'sub'  => 'Assets, people, tickets, contracts and projects can each have a location. A location something points at cannot be deleted - this is where you move them all to another one first, or clear it.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'moving',   'label' => 'Moving or clearing'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'location delete refused in use move clear people tickets contracts projects site office room',
        ],
        'orphaned-tickets' => [
            'hero' => 'Orphaned tickets',
            'sub'  => 'Delete a department and its tickets do not vanish — they keep pointing at a department that no longer exists, which hides them from every queue. This page finds those tickets and puts them back somewhere real.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'cause',    'label' => 'How tickets get orphaned'],
                ['id' => 'reading',  'label' => 'Reading the list'],
                ['id' => 'fixing',   'label' => 'Reassigning tickets'],
                ['id' => 'bulk',     'label' => 'Fixing them in bulk'],
                ['id' => 'notes',    'label' => 'Good to know'],
            ],
            'terms' => 'missing lost hidden stuck invisible disappeared deleted department cannot find ticket reassign fix broken',
        ],
        'directory-maintenance' => [
            'hero' => 'Imported people',
            'sub'  => 'People imported from a directory sometimes need a decision: their source was deleted, it no longer brings them in, or they should never have been imported. This page lists them, for every kind of source.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'orphans',  'label' => 'Source deleted'],
                ['id' => 'stale',    'label' => 'No longer brought in'],
                ['id' => 'remove',   'label' => 'Remove imported people'],
                ['id' => 'whatif',   'label' => 'What if: the full effect first'],
            ],
            'terms' => 'orphaned people users imported directory ldap carddav entra source deleted removed missing stale leavers undo import remove cleanup maintenance'
                     . ' preview what if report pdf before deleting',
        ],
        'emailed-reports' => [
            'hero' => 'Emailed reports',
            'sub'  => 'When somebody emails themselves a report - the "what if" before deleting a directory source, for one - this decides what the email carries: the report in the body, the PDF attached, a download link, or any mix.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'ways',     'label' => 'The three ways'],
                ['id' => 'choosing', 'label' => 'Which to choose'],
                ['id' => 'links',    'label' => 'Download links'],
                ['id' => 'activity', 'label' => 'Revoking and activity'],
            ],
            'terms' => 'email report pdf attachment attach download link links revoke expire expiry send mail inbox body'
                     . ' not internet facing internal network intranet audit who downloaded 3 mb too large',
        ],
        'email-routing-test' => [
            'hero' => 'Email routing test',
            'sub'  => 'A safe dry-run tool: type in a sender address (and pick a mailbox) and see which company an inbound email would land in — and exactly which rule decided it. Nothing is created or sent.',
            'sections' => [
                ['id' => 'overview', 'label' => 'Overview'],
                ['id' => 'use',      'label' => 'Running a test'],
                ['id' => 'trace',    'label' => 'Reading the trace'],
                ['id' => 'single',   'label' => 'Single-company installs'],
            ],
            'terms' => 'wrong company inbound mail dry run simulate which tenant sender domain rule',
        ],
    ];
}

/**
 * One topic by slug, or null. Slug comes from the page ($helpSlug) or the URL.
 *
 * @param mixed $slug  the help page slug, e.g. 'sso-groups'; unknown slugs give null
 * @return array<string,mixed>|null
 */
function getHelpTopic($slug) {
    $topics = getHelpTopics();
    return $topics[$slug] ?? null;
}

/**
 * The help cards for the landing page: every System area that HAS a help page,
 * in the same order as the System landing page itself.
 *
 * Joining on the area registry (rather than restating icons/titles here) means
 * a card's title, description and icon always match the area it documents, and
 * an area with no help page yet is skipped rather than linked to a 404.
 *
 * @param bool $multiTenant Whether a 2nd company exists (gates 'multitenant' areas).
 * @return array<int,array<string,mixed>> Cards with a resolved title/desc/keywords/sections.
 */
function helpCards($multiTenant = false) {
    $topics = getHelpTopics();
    $cards  = [];

    // A catalogue's tools (Maintenance, GH #263) have no System card of their own
    // any more, but keep their help card - straight after the catalogue's.
    $areas = [];
    foreach (getSystemAreas() as $area) {
        $areas[] = $area;
        if (($area['tools'] ?? '') === 'maintenance') {
            require_once __DIR__ . '/../maintenance/includes/tools.php';
            foreach (getMaintenanceTools() as $tool) $areas[] = $tool;
        }
    }

    foreach ($areas as $area) {
        if (($area['requires'] ?? '') === 'multitenant' && !$multiTenant) continue;

        $slug = rtrim($area['url'], '/');
        if (!isset($topics[$slug])) continue;   // no help page written yet — no card

        $topic   = $topics[$slug];
        $cards[] = [
            'slug'     => $slug,
            'href'     => $slug . '.php',
            'icon'     => $area['icon'],
            'title'    => t($area['title']),
            'desc'     => t($area['desc']),
            'keywords' => systemAreaKeywords($area),
            'sub'      => $topic['sub'],
            'sections' => $topic['sections'],
            'terms'    => $topic['terms'] ?? '',
        ];
    }

    return $cards;
}

/**
 * The text a card is matched against when someone searches. Lower-cased and
 * flattened so the caller can do a single substring test: title, description,
 * the area's own keyword synonyms, this page's standfirst, its section labels
 * and any extra search terms.
 *
 * @param array $card  one card from helpCards() (title, desc, keywords, sub, terms, sections)
 */
function helpCardHaystack(array $card) {
    $parts = [
        $card['title'], $card['desc'], $card['keywords'],
        $card['sub'], $card['terms'],
    ];
    foreach ($card['sections'] as $s) $parts[] = $s['label'];

    return strtolower(strip_tags(implode(' ', $parts)));
}

/**
 * System areas that still have no help page — the gap this registry exists to
 * make visible. Shown as a quiet footnote on the landing page rather than
 * hidden, so a new area doesn't quietly ship undocumented.
 *
 * @param mixed $multiTenant  true when a second company exists, so 'multitenant' areas count too
 * @return array<int,string> Area titles (translated).
 */
function helpTopicsMissing($multiTenant = false) {
    $topics  = getHelpTopics();
    $missing = [];

    foreach (getSystemAreas() as $area) {
        if (($area['requires'] ?? '') === 'multitenant' && !$multiTenant) continue;
        if (!isset($topics[rtrim($area['url'], '/')])) $missing[] = t($area['title']);
    }

    return $missing;
}
