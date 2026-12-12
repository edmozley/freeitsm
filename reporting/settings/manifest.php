<?php
/**
 * Reporting — permissions manifest.
 *
 * Reporting -> Settings (reporting/settings/index.php, 6.3.0) has one section, Background
 * jobs, gated by jobHealthMayConfigure() - the second permission below plus reaching every
 * company - so this manifest declares no tabs, only the two everyday-work permissions for
 * background job health (#182). They live here, not in System, because Background jobs is
 * in Reporting -> Logs, beside the logs it belongs with. See includes/job_health.php.
 *
 * Both ALWAYS apply ('restrict' => null): administrators hold them, everyone else is
 * given them through System -> Roles. A permission that started unrestricted would
 * show every analyst with Reporting the names of the install's directories, servers
 * and tracker connections - which is why the issue agreed a separate permission.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'reporting',
    'label'  => 'Reporting',

    'tabs' => [],

    'actions' => [
        [
            'cap'      => capKey(Cap::REPORTING_JOB_HEALTH),
            'grant'    => 'View background job health (Reporting -> Logs -> Background jobs, and the Watchtower card)',
            'restrict' => null,
        ],
        [
            'cap'       => capKey(Cap::REPORTING_JOB_SETTINGS),
            'grant'     => 'Change what background jobs are expected to do - their intervals, and marking one "not used here"',
            'sensitive' => true,
            'restrict'  => null,
        ],
        [
            // MCP sign-in (MCP-OAuth-Design, Ed 12 Dec 2026: only people given this permission,
            // least privilege). Here because MCP belongs to no one module and Reporting holds
            // FreeITSM's AI. A connected app never sees more than the person may see.
            'cap'       => capKey(Cap::REPORTING_MCP_CONNECT),
            'grant'     => 'Connect AI apps to FreeITSM by signing in (MCP sign-in) - an app sees only what this person may see',
            'sensitive' => true,
            'restrict'  => null,
        ],
    ],
];
