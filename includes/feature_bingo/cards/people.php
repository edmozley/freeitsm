<?php
/**
 * Feature Bingo cards - People (#153 step 2). See includes/feature_bingo.php for the format.
 *
 * People is a view over Users, so there is nothing to switch on: these cards
 * light when the details its pages are built from have been filled in.
 */

return [
    [
        'id'       => 'people.companies',
        'module'   => 'people',
        'tier'     => 'recommended',
        'category' => 'organisation',
        'title'    => 'People grouped by company',
        'what'     => 'Each person in Users belongs to a company, so People -> Companies shows a card per company with its people, open tickets and equipment.',
        'why'      => 'One page per customer or department shows everything about them at once, instead of searching each module in turn.',
        'done'     => 'At least five people belong to a company.',
        'link'     => 'people/companies.php',
        'check'    => ['rows', 'users', 'tenant_id IS NOT NULL', 5],
    ],
    [
        'id'       => 'people.managers',
        'module'   => 'people',
        'tier'     => 'extra',
        'category' => 'organisation',
        'title'    => 'Who reports to whom',
        'what'     => 'A manager recorded against people - by hand in Users or filled in by directory sync - shown on each person\'s page and drawn as an organisation chart under People -> Organisation (4.8.0, PR #242), with the gaps: leavers who still manage people, and people with no manager.',
        'why'      => 'You can see who to chase about an approval or a leaver, everybody under a director, and where the directory\'s reporting lines have gone stale.',
        'done'     => 'At least one person has a manager.',
        'link'     => 'people/org.php',
        'check'    => ['rows', 'users', 'manager_id IS NOT NULL'],
    ],
    [
        'id'       => 'people.job_details',
        'module'   => 'people',
        'tier'     => 'extra',
        'category' => 'organisation',
        'title'    => 'Job titles and departments',
        'what'     => 'Job title and department filled in for your people, by hand or by directory sync (LDAP, Entra or SSO profile sync).',
        'why'      => 'A person\'s page and the People list tell you who someone is at a glance, not just their email address.',
        'done'     => 'At least five people have a job title or a department.',
        'link'     => 'people/',
        'check'    => ['rows', 'users', "(job_title IS NOT NULL AND job_title <> '') OR (department IS NOT NULL AND department <> '')", 5],
    ],
    [
        'id'       => 'people.acts_for',   // GH #398, @pappas81
        'module'   => 'people',
        'tier'     => 'extra',
        'category' => 'organisation',
        'title'    => 'One person, several companies',
        'what'     => 'A person keeps their own company and can be given others they may raise requests for; on the portal they choose which company each request is for.',
        'why'      => 'Group accounts teams and shared services raise requests for many companies without being copied into each one - and every ticket still belongs to exactly one company.',
        'done'     => 'Somebody may raise requests for another company.',
        'link'     => 'people/',
        'check'    => ['rows', 'user_acts_for'],
    ],
    // Discussion #545 (@Shadowtech87, @chris18890).
    [
        'id'       => 'people.profile_photos',
        'module'   => 'people',
        'tier'     => 'extra',
        'category' => 'organisation',
        'title'    => 'Faces beside the names',
        'what'     => 'Profile photos shown on the person page, the ticket requester, the Analysts list and the header - uploaded, set by analysts themselves, sent by an HR system over the API, or brought in from Microsoft 365 or Active Directory.',
        'why'      => 'On a large service desk a face is quicker to place than a name, and a new analyst learns who is who sooner.',
        'done'     => 'Profile photos are switched on and at least five people or analysts have one.',
        'link'     => 'system/profile-photos/',
        'check'    => ['all', [['setting', 'people_photos_show', 'eq', '1'], ['rows', 'person_photos', 'is_demo = 0', 5]]],
    ],
];
