<?php
/**
 * Access module (Access-Module-Design). The access services screen itself keeps its
 * forms.svc.* strings (lang/<locale>/forms.php) - it moved here from Forms -> Settings
 * unchanged, and those are translated in every language already.
 */
return [
    'title' => 'Access',

    'nav' => [
        'services' => 'Services',
        'help'     => 'Help',
    ],

    // One service on its own page (access/service.php).
    'service' => [
        'back'           => 'All services',
        'edit'           => 'Edit',
        'tab_members'    => 'Members',
        'tab_changes'    => 'Changes',
        'tab_history'    => 'Who had it before',
        'tab_details'    => 'Details',
        'new_title'      => 'New access service',
        'search_members' => 'Search members',
        'filter_state'   => 'Show',
        'state_all'      => 'Everyone',
        'state_active'   => 'Has access',
        'state_pending'  => 'Being added or removed',
        'state_failed'   => 'Failed',
        'no_match'       => 'Nobody matches the search.',
        'no_history'     => 'Nobody has had this access and lost it yet.',
        'not_found'      => 'This access service does not exist, or you cannot see it.',
    ],

    'help' => [
        'guide'       => 'Guide',
        'hero_heading' => 'Access',
        'hero_sub'     => 'Who has access to what - the access services people can be given, their owners, the directory groups behind them, and a record of every change.',

        'overview' => [
            'nav'   => 'Overview',
            'title' => 'What the Access module is for',
            'intro' => 'One place for the access people have, who decides it, and how it changed.',
            'p1'    => 'An **access service** is something people can have access to - "Finance share", "SAP - read only", "Remote access" - with an **owner**, an optional **deputy**, and the directory **groups** whose members have it.',
            'p2'    => 'FreeITSM keeps the record: who has each service, since when, why, and every change it made or tried. Approving a catalogue request that gives a service adds the person to its groups - in Entra ID, Active Directory, through a workflow, or as a task done by hand.',
        ],
        'moved' => [
            'nav'   => 'Moved from Forms',
            'title' => 'Moved here from Forms -> Settings',
            'intro' => 'Access services used to be a tab on Forms -> Settings. Nothing was lost in the move.',
            'p1'    => 'The services, their members, their history and every change are exactly as they were: the Access module reads the same records. Old links and bookmarks to the Forms settings tab forward here.',
            'p2'    => 'Catalogue items still say which service they give, in the form designer, as before. Anyone who could manage access services before still can: their role was given the Access permission when Database Verification ran.',
        ],
        'services' => [
            'nav'   => 'Setting up a service',
            'title' => 'Setting up a service',
            'intro' => 'Services, then the catalogue items that give them.',
            'p1'    => '**New** opens the editor: a name and description, the **owner** (a person or a team) and an optional **deputy**, and one or more **groups**. A person has the service only when they are in every group listed.',
            'p2'    => 'Each group says how it is changed: **Entra ID** or **Active Directory** (FreeITSM changes the group itself, once an administrator has turned on directory writes), **Workflow** (another system does it and reports back), or **By hand** (a task for your team).',
            'p3'    => '**Giving it up** decides what happens when someone asks to leave on the portal: straight away, the owner approves, or through a catalogue item\'s own steps. **Keep at least** stops a service being left with too few members.',
            'p4'    => 'To give a service from a request, open the catalogue item in the form designer and choose it under **Give access to**. The owner can be one of the item\'s approval steps.',
        ],
        'members' => [
            'nav'   => 'A service\'s page',
            'title' => 'A service\'s page: members, changes and history',
            'intro' => 'Click a service\'s name, the people icon or its members count.',
            'p1'    => 'Each service has its own page: its owner and deputy, its groups and the catalogue items that give it, then tabs. **Members** lists who has it, since when and why - search it, or show only those being added or removed, or whose change failed. **Add** gives someone access straight away; **Remove** asks why and takes them out of every group.',
            'p2'    => '**Changes** lists every change FreeITSM made or tried, with what happened. A failed change can be tried again, marked as done another way, or cancelled. **Who had it before** keeps past members for good. **Edit** and **Delete** are at the top of the page.',
            'p3'    => 'A failure is never silent: it shows in the service\'s changes, on the bell for everyone who manages access services, and on Watchtower. The bell and Watchtower open the service\'s page.',
        ],
        'directory' => [
            'nav'   => 'Compared with the directory',
            'title' => 'Compared with the directory',
            'intro' => 'After every Entra ID import.',
            'p1'    => 'Each service whose groups come from Entra ID is compared with the directory: someone in the group whom FreeITSM did not add shows as **Found in the directory**; someone FreeITSM recorded who is no longer in the group shows as **Removed in the directory**.',
            'p2'    => 'Groups changed by a workflow or by hand cannot be compared, so FreeITSM\'s record is all there is for those.',
        ],
        'portal' => [
            'nav'   => 'On the portal',
            'title' => 'On the portal: My access and Services I own',
            'intro' => 'People manage their own access, and owners theirs, without an analyst account.',
            'p1'    => '**My access** shows what someone has been given, and lets them give it up the way the service says.',
            'p2'    => '**Services I own** lets an owner, deputy or member of the owning team see each service\'s members, approve or reject requests waiting for them, and add or remove people.',
        ],
        'permissions' => [
            'nav'   => 'Who can do what',
            'title' => 'Who can do what',
            'intro' => 'Two things decide it.',
            'p1'    => '**The Access module** (System -> Modules) lets an analyst open it. **Manage access services and who has them** (System -> Roles, under Access) lets them see and change services and their members - it shows who has access to what, so it is its own permission.',
            'p2'    => 'Choosing a service for a catalogue item is part of designing a form, in the Forms module.',
        ],
        'next' => [
            'nav'   => 'Coming next',
            'title' => 'Coming next: access reviews',
            'intro' => 'Every so often, each owner confirms who still needs access.',
            'p1'    => 'Access reviews will ask each service\'s owner, on a schedule, to keep or remove each person - with a permanent record for auditors, and removals carried out through the normal path.',
        ],
    ],
];
