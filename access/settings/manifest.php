<?php
/**
 * Access - settings manifest (Access-Module-Design).
 *
 * The Access module holds access services: something people can have access to, its
 * owner, and the directory groups that give it (GH #505). They lived on Forms -> Settings
 * until this module; the data did not move, only the screens and this permission.
 *
 * Its capability is not really about a settings tab, like the LMS: managing services and
 * seeing who has what is the module's main page, behind ACCESS_SERVICES. Declared here so
 * that every capability comes from one place and the Roles picker lists it under Access.
 * Access reviews (stage 2 of the design) add their own tab and settings here.
 *
 * TRAP: ACCESS_SERVICES replaced 'forms.access_services'. accessModuleUpgrade() (run by
 * Database Verification, once) copies it to every role that held the old key or the Forms
 * umbrella - without that, those people would lose access services on upgrade.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'access',
    'label'  => 'Access',

    'umbrella' => [
        'cap'       => capKey(Cap::ACCESS_MANAGE),
        'grant'     => 'Manage everything in Access',
        // It shows who has access to what across the company, and changes directory groups.
        'sensitive' => true,
    ],

    'tabs' => [
        [
            // Access services: their owners, the groups that give them, and adding or
            // removing people. It changes who is in a directory group, and its failures
            // are told to whoever holds it.
            'id'           => 'services',
            'cap'          => capKey(Cap::ACCESS_SERVICES),
            'label_key'    => 'access.nav.services',
            'grant'        => 'Manage access services and who has them',
            'setting_keys' => [],
        ],
        [
            // Access reviews (stage 2): when they start, who reviews, what a decision may do,
            // reminders. AccessReviewsService::DEFAULTS lists the keys and their defaults.
            'id'           => 'reviews',
            'cap'          => capKey(Cap::ACCESS_SERVICES),
            'label_key'    => 'access.settings.tab_reviews',
            'grant'        => 'Manage access services and who has them',
            'setting_keys' => ['access_reviews_enabled', 'access_review_schedule_mode', 'access_review_all_months', 'access_review_days',
                               'access_review_remind_before', 'access_review_chase_every', 'access_review_manager', 'access_review_manager_days',
                               'access_review_keep_all', 'access_review_removal', 'access_review_fallback', 'access_review_reason_keep',
                               'access_review_analysts_decide', 'access_review_rules'],
        ],
        [
            // Privileged access (stage 3): a new service's sensitivity, and stricter reviews for high.
            'id'           => 'privileged',
            'cap'          => capKey(Cap::ACCESS_SERVICES),
            'label_key'    => 'access.settings.sec_privileged',
            'grant'        => 'Manage access services and who has them',
            'setting_keys' => ['access_new_sensitivity', 'access_high_reason_keep', 'access_high_no_keep_all'],
        ],
        [
            // Access for a limited time (stage 4): the reminder before access ends.
            'id'           => 'expiry',
            'cap'          => capKey(Cap::ACCESS_SERVICES),
            'label_key'    => 'access.settings.tab_expiry',
            'grant'        => 'Manage access services and who has them',
            'setting_keys' => ['access_expiry_remind_days', 'access_expiry_tell_person'],
        ],
        [
            // Every change to these settings (the Access audit trail) - nothing to set.
            'id'           => 'history',
            'cap'          => capKey(Cap::ACCESS_SERVICES),
            'label_key'    => 'access.settings.sec_history',
            'grant'        => 'Manage access services and who has them',
            'setting_keys' => [],
        ],
    ],

    // GH #566: separation of duties. Everyday work rather than a settings tab, and only
    // ever ADDING a power: "Manage access services and who has them" still means all four,
    // so no role changes on upgrade. Each "high" one includes low and medium.
    'actions' => [
        ['cap' => capKey(Cap::ACCESS_CONFIGURE),      'grant' => 'Set up low and medium access services (and see who has them)'],
        ['cap' => capKey(Cap::ACCESS_CONFIGURE_HIGH), 'grant' => 'Set up access services of every sensitivity, including high (privileged)', 'sensitive' => true],
        ['cap' => capKey(Cap::ACCESS_MEMBERS),        'grant' => 'Add and remove people on low and medium access services'],
        ['cap' => capKey(Cap::ACCESS_MEMBERS_HIGH),   'grant' => 'Add and remove people on access services of every sensitivity, including high (privileged)', 'sensitive' => true],
    ],
];
