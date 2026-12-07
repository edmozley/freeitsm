<?php
/**
 * English (en) — Global Search strings (search/index.php, assets/js/global-search.js,
 * assets/js/search-box.js).
 *
 * Source-of-truth locale. Other locales may omit keys; they fall back to these.
 */
return [
    'title'       => 'Search',
    'heading'     => 'Search everything',
    'placeholder' => 'Search tickets, tasks, changes, knowledge…',
    'search'      => 'Search',
    'hint'        => 'in: after: before: company: · Ctrl-K works anywhere',
    'hint_single' => 'in: after: before: · Ctrl-K works anywhere',   // one company: no company:
    'help'        => 'Help',

    // Chips and groups
    'all'           => 'All ({n})',
    'all_groups'    => 'All',
    'group_count'   => '{group} ({n})',
    'see_all'       => 'See all ({n})',
    'more'          => 'More',
    'after_chip'    => 'After {date}',
    'before_chip'   => 'Before {date}',
    'company_chip'  => 'Company',
    'after_pick'    => 'After',
    'before_pick'   => 'Before',
    'company_named' => 'Company: {name}',
    'remove'        => 'Remove',
    'groups' => [
        'tickets'   => 'Tickets',
        'tasks'     => 'Tasks',
        'changes'   => 'Changes',
        'problems'  => 'Problems',
        'contracts' => 'Contracts',
        'projects'  => 'Projects',
        'knowledge' => 'Knowledge',
        'documents' => 'Documents',
    ],

    // Rows
    'created'       => 'Created {date}',
    'internal_note' => 'Internal note',

    // States
    'searching'         => 'Searching…',
    'none'              => 'Nothing matched. Try fewer or different words, or remove a filter.',
    'type_something'    => 'Type something to search for.',
    'not_ready'         => 'The search index is not available yet. Ask an administrator to look at System → Search.',
    'not_ready_admin'   => 'The search index is not available yet. Run Database Verification, then rebuild it in System → Search.',
    'rebuild_needed'    => 'Tasks, changes, problems, contracts and projects created before Global Search was switched on are not found until the index is rebuilt in System → Search.',
    'too_short'         => '"{words}" is too short to search. Words need at least {n} letters.',
    'no_usable_terms'   => 'Add at least one word to search for: filters on their own do not search.',
    'unknown_module'    => '"{name}" is not something you can search in; it was ignored.',
    'bad_date'          => '"{value}" is not a date; use YYYY-MM-DD. It was ignored.',
    'company_not_found' => 'No company you can access is called that.',
    'failed'            => 'The search could not be run. Try again.',

    // Pickers
    'pick_group'   => 'Search in…',
    'pick_company' => 'Company…',
    'pick_date'    => 'Choose a date',
];
