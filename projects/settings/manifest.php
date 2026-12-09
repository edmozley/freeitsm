<?php
/**
 * Projects - settings manifest (3.2.0).
 *
 * THE single declaration of this module's settings tabs, and therefore of its
 * capabilities. The tab bar, the tick-boxes on System -> Roles and their
 * descriptions are all derived from this file. See includes/capabilities.php.
 *
 * ⚠️ NO 'setting_keys' ON ANY TAB, deliberately. Every setting is saved through
 * api/projects/settings.php, which validates the value and checks the SAME
 * capability as the tab (the Domains pattern) - declaring the keys here would
 * let the generic settings writer store them unvalidated.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'projects',
    'label'  => 'Projects',

    'umbrella' => [
        'cap'       => capKey(Cap::PROJECTS_MANAGE),
        'grant'     => 'Manage everything in Projects settings, and change or delete any project',
        'sensitive' => true,
    ],

    'tabs' => [
        [
            'id'        => 'general',
            'cap'       => capKey(Cap::PROJECTS_GENERAL),
            'label_key' => 'projects.settings.tab_general',
            'grant'     => 'Decide who may create and change projects, and the default way of running one',
            'sensitive' => true,   // these ARE the module's permission rules
        ],
        [
            'id'        => 'health',
            'cap'       => capKey(Cap::PROJECTS_HEALTH),
            'label_key' => 'projects.settings.tab_health',
            'grant'     => 'Tune when a project shows as at risk or off track',
        ],
        [
            'id'        => 'roles',
            'cap'       => capKey(Cap::PROJECTS_ROLES),
            'label_key' => 'projects.settings.tab_roles',
            'grant'     => 'Maintain the list of project roles',
        ],
        [
            'id'        => 'raid',
            'cap'       => capKey(Cap::PROJECTS_RAID),
            'label_key' => 'projects.settings.tab_raid',
            'grant'     => 'Maintain the risk scales used in the RAID log',
        ],
        [
            'id'        => 'templates',
            'cap'       => capKey(Cap::PROJECTS_TEMPLATES),
            'label_key' => 'projects.settings.tab_templates',
            'grant'     => 'Save projects as templates, and choose which templates are offered for new projects',
        ],
        [
            'id'        => 'budget',
            'cap'       => capKey(Cap::PROJECTS_BUDGET),
            'label_key' => 'projects.settings.tab_budget',
            'grant'     => 'Set the budget currency, how labour is costed, and the hourly rates - including each analyst\'s',
            'sensitive' => true,   // per-analyst rates are close to pay
        ],
        [
            'id'        => 'numbering',
            'cap'       => capKey(Cap::PROJECTS_NUMBERING),
            'label_key' => 'projects.settings.tab_numbering',
            'grant'     => 'Design project numbers in your own format, and keep the lists they are built from',
        ],
        [
            'id'        => 'ai',
            'cap'       => capKey(Cap::PROJECTS_AI),
            'label_key' => 'projects.settings.tab_ai',
            'grant'     => 'Choose the AI provider, model and key the AI project manager uses',
            'sensitive' => true,   // an API key that spends the organisation's money
            // The ONE tab with setting_keys: these are written by the shared AI
            // settings endpoint (api/system/ai/), which authorises a namespace by
            // the tab that owns its keys - and validates them itself.
            'setting_keys' => ['projects_ai_provider', 'projects_ai_model', 'projects_ai_api_key', 'projects_ai_verify_ssl'],
        ],
    ],
];
