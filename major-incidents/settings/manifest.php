<?php
/**
 * Major incidents - settings manifest (wiki Major-Incidents-Design).
 *
 * THE single declaration of this module's settings tabs and everyday permissions. The tab
 * bar, the tick-boxes on System -> Roles and their descriptions are all derived from this
 * file. See includes/capabilities.php.
 *
 * NO 'setting_keys' on any tab (the Purchase orders pattern): every setting is saved through
 * api/major-incidents/settings.php, which validates it and checks the SAME capability as the tab.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'major-incidents',
    'label'  => 'Major incidents',

    'umbrella' => [
        'cap'       => capKey(Cap::MAJOR_INCIDENTS_MANAGE),
        'grant'     => 'Manage everything in Major incidents',
        'sensitive' => true,   // includes declaring a major incident
    ],

    'tabs' => [
        [
            'id'        => 'general',
            'cap'       => capKey(Cap::MAJOR_INCIDENTS_GENERAL),
            'label_key' => 'major-incidents.settings.tab_general',
            'grant'     => 'Change how major incidents work: the child tickets on Resolve, the update interval, the stakeholders, whether a review is required',
        ],
        [
            'id'        => 'playbooks',
            'cap'       => capKey(Cap::MAJOR_INCIDENTS_PLAYBOOKS),
            'label_key' => 'major-incidents.settings.tab_playbooks',
            'grant'     => 'Design the major incident playbooks: stages, checklists, steps on declare and on each stage',
        ],
        [
            'id'        => 'review',
            'cap'       => capKey(Cap::MAJOR_INCIDENTS_REVIEW),
            'label_key' => 'major-incidents.settings.tab_review',
            'grant'     => 'Maintain the questions every post-incident review asks',
        ],
        [
            'id'        => 'criteria',
            'cap'       => capKey(Cap::MAJOR_INCIDENTS_CRITERIA),
            'label_key' => 'major-incidents.settings.tab_criteria',
            'grant'     => 'Maintain the criteria that make an incident a major incident',
        ],
        [
            'id'        => 'roles',
            'cap'       => capKey(Cap::MAJOR_INCIDENTS_ROLES),
            'label_key' => 'major-incidents.settings.tab_roles',
            'grant'     => 'Maintain the roles people hold during a major incident',
        ],
    ],

    'actions' => [
        // Q2 (24 Dec 2026): declaring is a permission. Sensitive - it calls everyone in.
        ['cap' => capKey(Cap::MAJOR_INCIDENTS_DECLARE), 'grant' => 'Declare major incidents and run any of them (a major incident\'s own manager can always run it)', 'sensitive' => true],
    ],
];
