<?php
/**
 * Feature Bingo cards - Major incidents. See includes/feature_bingo.php for the format.
 * Added 25 Dec 2026 with the New-Module-Checklist pass (stage 1 shipped as a preview in 7.7.0).
 */

return [
    [
        'id'       => 'major-incidents.declarers',
        'module'   => 'major-incidents',
        'tier'     => 'essential',
        'category' => 'governance',
        'title'    => 'Who may declare a major incident',
        'what'     => 'The Declare major incidents permission given through a role - to the service desk leads or duty managers who may call one - not left to administrators alone.',
        'why'      => 'When the email is down at 2am the person on duty must be able to declare at once, and everyone else must know a major incident only exists because someone with the authority said so.',
        'done'     => 'At least one role grants Declare major incidents.',
        'link'     => 'system/roles/',
        'check'    => ['sql', "SELECT COUNT(*) FROM rbac_role_capabilities WHERE capability_key = 'major_incidents.declare' AND is_demo = 0", 1],
    ],
    [
        'id'       => 'major-incidents.first_declared',
        'module'   => 'major-incidents',
        'tier'     => 'recommended',
        'category' => 'getting-started',
        'title'    => 'A major incident declared',
        'what'     => 'A major incident declared on a ticket - Declare on the ticket, or Declare in the module - with its criteria, a manager and a meeting link, run on one timeline and resolved or stood down.',
        'why'      => 'One manager, named roles and one timeline is what keeps a big outage calm - and the record afterwards says who did what and how long it took.',
        'done'     => 'At least one real (not demo) major incident has been declared.',
        'link'     => 'major-incidents/',
        'check'    => ['rows', 'major_incidents', 'is_demo = 0'],
    ],
    [
        'id'       => 'major-incidents.roles_given',
        'module'   => 'major-incidents',
        'tier'     => 'recommended',
        'category' => 'organisation',
        'title'    => 'Roles given out',
        'what'     => 'Roles besides the manager - Communications lead, Technical lead, your own - given to people on a major incident, so each knows their job and the bell tells them.',
        'why'      => 'A manager who also writes the updates and fixes the fault does none of them well. Naming who does what is half of running a major incident.',
        'done'     => 'At least one major incident has a role other than the manager held by someone.',
        'link'     => 'major-incidents/settings/?tab=roles',
        'check'    => ['sql', "SELECT COUNT(*) FROM major_incident_role_holders h JOIN major_incident_roles r ON r.id = h.role_id WHERE r.is_manager = 0 AND h.is_demo = 0", 1],
    ],
    [
        'id'       => 'major-incidents.workflow',
        'module'   => 'major-incidents',
        'tier'     => 'extra',
        'category' => 'productivity',
        'title'    => 'A workflow when one is declared or ends',
        'what'     => 'A workflow on Major incident declared, resolved or stood down - post to the Teams or Slack channel, text the duty manager, open a Service Status incident, email the leadership team.',
        'why'      => 'The first five minutes of a major incident are always the same steps. A workflow does them the moment someone declares, so nobody has to remember them under pressure.',
        'done'     => 'At least one active workflow starts on a major incident trigger.',
        'link'     => 'workflow/',
        'check'    => ['rows', 'workflows', "is_active = 1 AND is_demo = 0 AND trigger_event LIKE 'major_incident.%'"],
    ],
];
