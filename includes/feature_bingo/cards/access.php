<?php
/**
 * Feature Bingo cards - Access (Access-Module-Design): access services, and later access
 * reviews. The first three were Forms cards until access services moved to this module;
 * TRAP: their ids keep the forms. prefix, because a card someone dismissed is stored by
 * id - renaming them would bring every dismissed card back. See includes/feature_bingo.php
 * for the format.
 */
return [
    [
        // GH #505: an approved request adds the person to a directory group.
        'id'       => 'forms.access_services',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Give access on approval',
        'what'     => 'An access service (Access -> Services) with an owner and the group that gives it, chosen in a catalogue item\'s Give access to - so approving a request adds the person to the group, in Entra ID or as a task for your team.',
        'why'      => 'Maintaining group membership by hand is a large share of a service desk\'s day. Now the approval does it, and there is a record of who has which access, since when and why.',
        'done'     => 'Somebody has been given access through an access service.',
        'link'     => 'access/',
        'check'    => ['rows', 'access_grants', "source IN ('request', 'analyst', 'owner')"],
    ],
    [
        // GH #505 stage 2: on-premises AD groups (also those synced to Entra), and any other system.
        'id'       => 'forms.access_ad_workflow',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Access in Active Directory or any system',
        'what'     => 'An access service changes its group in on-premises Active Directory (groups imported from the LDAP connection, membership changed over LDAPS), or in any other system through a workflow that reports back over REST.',
        'why'      => 'Groups synced from AD cannot be changed in Entra, and many organisations keep access in Okta, Google or their own tools - the approval now reaches them too, with the same record.',
        'done'     => 'An access service changes a group in Active Directory or through a workflow.',
        'link'     => 'access/help.php#services',
        'check'    => ['rows', 'access_service_groups', "method IN ('ldap', 'workflow')"],
    ],
    [
        // GH #505 stage 3: the portal's My access and Services I own.
        'id'       => 'forms.access_portal',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'People and owners manage access on the portal',
        'what'     => 'My access shows people what they have and lets them give it up; Services I own lets owners see members, approve requests and add or remove people - with Keep at least and an optional second approval.',
        'why'      => 'Access is managed by the people who answer for it, without a service desk ticket - and every change is still recorded and made in the directory.',
        'done'     => 'Somebody has given up access, or an owner has changed a service, on the portal.',
        'link'     => 'access/help.php#portal',
        'check'    => ['any', [['rows', 'access_requests'], ['rows', 'access_grants', "source = 'owner' OR removal_source IN ('owner', 'request')"]]],
    ],
    [
        // Access-Module-Design stage 2: owners confirm, person by person, who still needs access.
        'id'       => 'access.reviews',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Access reviews',
        'what'     => 'Access -> Reviews asks each service\'s owner, on a schedule or when you start one, to confirm person by person who still needs the access - Keep or Remove - on the portal\'s Services I own, with leavers and movers flagged.',
        'why'      => 'Access piles up as people move and leave. A review takes it away again, and every decision is kept, with who made it and when, for the auditor who asks.',
        'done'     => 'Somebody has kept or removed a person in an access review.',
        'link'     => 'access/reviews.php',
        'check'    => ['rows', 'access_review_decisions', "decision <> 'pending' AND is_demo = 0"],
    ],
    [
        // Access-Module-Design stage 3: someone left and still has access.
        'id'       => 'access.leavers',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Take access away from leavers',
        'what'     => 'Access -> Leavers lists everyone whose account is no longer active but who still has access, and Remove takes all of it away at once - each through its service\'s usual way.',
        'why'      => 'A leaver who still has access is the finding auditors raise most. Now it is one list and one button, and Watchtower shows when there is anyone on it.',
        'done'     => 'Somebody has removed a leaver\'s access from Access -> Leavers.',
        'link'     => 'access/leavers.php',
        'check'    => ['rows', 'access_grants', "removal_source = 'analyst' AND removed_reason IS NOT NULL AND user_id IN (SELECT id FROM users WHERE is_active = 0)"],
    ],
    [
        // Access-Module-Design stage 3: privileged (high-sensitivity) services.
        'id'       => 'access.privileged',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Mark privileged access',
        'what'     => 'Set a service\'s Sensitivity to High on its Details - administrator rights, payroll - and its reviews always need a reason to keep someone, Watchtower tells you when someone is given it, and a Report Pack lists who holds it.',
        'why'      => 'Not all access matters equally. Privileged access is what an auditor asks about first, so it gets the closest look.',
        'done'     => 'An access service is marked high sensitivity.',
        'link'     => 'access/help.php#privileged',
        'check'    => ['rows', 'access_services', "sensitivity = 'high' AND is_demo = 0"],
    ],
    [
        // Access-Module-Design stage 4: access that ends by itself.
        'id'       => 'access.limited_time',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Access for a limited time',
        'what'     => 'Give access until a date - the Until box beside Add, or a service\'s Access lasts - and FreeITSM reminds the owner beforehand and removes it on the day.',
        'why'      => 'Contractors and projects end; their access usually does not. Now it does, by itself, with the owner able to extend it.',
        'done'     => 'Somebody has been given access with an end date.',
        'link'     => 'access/help.php#limited',
        'check'    => ['rows', 'access_grants', "expires_at IS NOT NULL AND is_demo = 0"],
    ],
    [
        // Access-Module-Design stage 4: a policy accepted before the access is given.
        'id'       => 'access.policy_first',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'A policy before access',
        'what'     => 'A service names an LMS policy on its Details - acceptable use before remote access - and the access waits until the person has accepted it.',
        'why'      => 'Nobody gets the access without having agreed to the rules for it, and the acceptance is on record for the auditor.',
        'done'     => 'An access service needs a policy accepted first.',
        'link'     => 'access/help.php#policy_first',
        'check'    => ['rows', 'access_services', "policy_course_id IS NOT NULL AND is_demo = 0"],
    ],
    [
        // GH #572: a catalogue item gives the access to the person chosen in a People question.
        'id'       => 'access.request_for_someone',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'customer',
        'title'    => 'Access asked for someone else',
        'what'     => 'A head of department asks on the portal for a member of staff: the item\'s To names its People question, and approval gives the access to that person - checked when it is asked, never decided by either of them.',
        'why'      => 'The person who knows the access is needed asks; the person who needs it gets it; and the record says both.',
        'done'     => 'An access request has been made for somebody else.',
        'link'     => 'access/help.php#services',
        'check'    => ['rows', 'form_submissions', "access_recipient_user_id IS NOT NULL AND is_demo = 0"],
    ],
    [
        // GH #574: the business people who authorise access, approve-only.
        'id'       => 'access.approvers',
        'module'   => 'access',
        'tier'     => 'extra',
        'category' => 'automation',
        'title'    => 'Access approvers',
        'what'     => 'A service names the people who authorise access to it - a board, a data owner - and an approval step lets any one of them decide on the portal, seeing the request and nothing else.',
        'why'      => 'The business decides who gets in; IT does the work. Neither can do the other\'s part.',
        'done'     => 'An access service has its access approvers.',
        'link'     => 'access/help.php#services',
        'check'    => ['rows', 'access_service_approvers', "is_demo = 0"],
    ],
];
