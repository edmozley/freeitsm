<?php
/**
 * People who have made a substantial contribution to FreeITSM.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * 🔑 THIS IS A CODE FILE ON PURPOSE, NOT A DATABASE TABLE.
 *
 * A table would need a migration, a schema entry, an admin screen to edit it,
 * and permissions deciding who may — all so that a list which grows a handful
 * of times a year can be changed without a deploy. It is also not an
 * operator's data: it is part of what FreeITSM *is*, and it should read the
 * same on every install rather than being something each site curates.
 *
 * So: add a person here, commit it, and it ships with the next release.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Each entry:
 *   name     how they asked to be credited — use exactly what they gave you
 *   github   username without the @, or null if they would rather not be linked
 *   date     the contribution, YYYY-MM-DD. Displayed as a month and year.
 *   what     two or three sentences. Say what they actually did and why it
 *            mattered; "helped with the project" credits nobody.
 *
 * ⚠️ Ask before adding someone. A person's name and GitHub handle on a public
 * product page is their decision, not ours — Sandy was asked in #138 and chose
 * how he wanted to be credited.
 *
 * Newest first.
 */

/**
 * Returns the people credited for substantial contributions, newest first.
 *
 * @return array<int,array{name:string,github:?string,date:string,what:string}>
 */
function getContributors(): array
{
    return [
        [
            // As they asked on PR #609 (2026-12-23): "Yes I would love to be on the GitHub contributor
            // list" - credited by their GitHub handle; they gave no other name to use.
            'name'   => 'cyber-nexus-75',
            'github' => 'cyber-nexus-75',
            'date'   => '2026-12-23',
            'what'   => 'A security review of FreeITSM, checked finding by finding against the latest code, '
                      . 'sent as a pull request with the fixes (#609): an LMS lesson that could run script for '
                      . 'whoever opened it (advisory GHSA-rjwp-grcp-q4hf), database dumps and backups the web '
                      . 'server would hand out, a Docker image whose code the web server could rewrite, and a '
                      . 'sign-out page that failed. Shipped in 7.6.0.',
        ],
        [
            // As they asked on #578 (2026-12-18), answering the offer in advisory GHSA-wvg2-6j79-h353:
            // "please credit us as an organisation: BWS Consulting Group GmbH. No individual names, please."
            'name'   => 'BWS Consulting Group GmbH',
            'github' => 'BWS-Support',
            'date'   => '2026-12-14',
            'what'   => 'Reported four security problems privately, each with the detail needed to fix it: password-reset '
                      . 'links, links in emails, SCORM uploads and webhooks. All four were fixed in 6.6.1 and published '
                      . 'as advisory GHSA-wvg2-6j79-h353. Since then, carefully worked feature requests from running '
                      . 'FreeITSM for real - licence seats from an Entra group, working on a task without leaving the '
                      . 'page, and read-only access for auditors.',
        ],
        [
            // As they asked on PR #537 (2026-12-07): "just @cloudcogsio is fine".
            'name'   => 'cloudcogsio',
            'github' => 'cloudcogsio',
            'date'   => '2026-12-07',
            // 14 merged pull requests, Nov-Dec 2026 (#318 to #538) - Ed, 9 Dec 2026: the
            // entry named only two of them. #543, #550 and #555 since (17 Dec 2026) - no count, it goes stale.
            'what'   => 'A steady run of merged pull requests since November 2026. Every corner and spacing value in the app '
                      . 'moved onto the theme tokens without moving a pixel, with a guard that keeps it so (#555), '
                      . 'after Projects\' colours and corners (#550). Global Search (#537, #538): one search across '
                      . 'tickets, tasks, changes, problems, contracts, projects, knowledge and documents, every '
                      . 'permission judged on the record as it is searched, with previews, REST and MCP. Most of '
                      . 'Files as it is today: S3-compatible storage (#318, #528), the recycle bin (#353, #431) and '
                      . 'Make available offline (#488). Also ticket participants and automatic replies recognised on '
                      . 'inbound mail (#440), moving a change to another company (#406), a task\'s company and '
                      . 'history in the REST API (#372, #457), and fixes to the notification bell, the task window '
                      . 'and home-page branding (#455, #526, #527) - each designed first, tested with positive '
                      . 'controls, and honest about what it left open.',
        ],
        [
            // Public GitHub handle, as on their own PR (#331, 2026-11-14).
            'name'   => 'nebev',
            'github' => 'nebev',
            'date'   => '2026-11-14',
            'what'   => 'Priorities and SLA calendars per company (PR #331, 5.3.0): each client can have its '
                      . 'own priorities, SLA targets and business hours beside the shared ones, with every '
                      . 'priority picker and every channel that opens a ticket following the ticket\'s company - '
                      . 'a first contribution that came with screenshots of every screen, 56 tests and a '
                      . 'clear note of each decision made.',
        ],
        [
            // Public GitHub handle only; asked in the #194 reply how they would like
            // to be credited - change this if they say otherwise.
            'name'   => 'Dr4inder',
            'github' => 'Dr4inder',
            'date'   => '2026-11-11',
            'what'   => 'Three pull requests for the REST API, built against an agreed design and each with '
                      . 'its own tests: custom asset fields on create and update (PR #195), evidence '
                      . 'attachments on a change with a key that can do nothing else (PR #196), and inventory '
                      . 'reports from other tools that never touch another source\'s rows (PR #197, 3.12.0), '
                      . 'the German translation brought to 100% (PR #579), a tidier Contracts sidebar (PR #575), '
                      . 'and a fix for long forms cut off inside a task\'s Work view, with a browser test '
                      . 'that fails on the old code (PR #198, 3.13.0). '
                      . 'Before that, careful reviews of approvals and evidence, repeating tasks, task '
                      . 'evidence and background job health (#180-#182, #190) that each found a real '
                      . 'problem - and wrote a reproduction for it. Then six for 5.0.0 (PRs #289-#300): '
                      . 'Back from a full-screen ticket that keeps your layout and your draft, Hyper-V VMs '
                      . 'reporting their guest OS, CMDB relationships that read correctly in every language, '
                      . 'Impact and Risk impact told apart on a change, two preferences templates had left '
                      . 'out, and software columns that say what they count. And Cluster Shared Volumes on '
                      . 'Assets -> Servers (PR #351, 5.4.0): the Hyper-V collector reads each cluster\'s '
                      . 'shared storage once, with every failure case - a failed read, a partial one, an old '
                      . 'collector - worked out before a line was written and tested with synthetic reports. '
                      . 'Then nine pull requests for Knowledge at once (PRs #461-#492): folder counts that '
                      . 'include subfolders, a folder panel you can resize, Delete on the right-click menu, '
                      . 'Esc for every dialog, and empty folders that can be deleted while their recycled '
                      . 'articles keep their place and permissions - each with its own browser test. '
                      . 'And eight for 6.0.0 (PRs #511-#532): a change that announces its outage on Service '
                      . 'Status, a known error\'s workaround on its tickets, Zabbix alerts that stay on the '
                      . 'problem\'s ticket after it is closed or merged, an inventory agent that sends real '
                      . 'hardware - measured from 333 devices down to 31 - and links in CMDB properties.',
        ],
        [
            // Public GitHub handle - they confirmed it on #235 (2026-11-02).
            'name'   => 'vsc55',
            'github' => 'vsc55',
            'date'   => '2026-11-11',
            'what'   => 'Brought Microsoft Entra ID to FreeITSM as a people source (PR #235): people, groups, '
                      . 'nested membership and reporting lines read through Microsoft Graph, so a new starter '
                      . 'exists before they first sign in, with a careful design for matching two different '
                      . 'names for one person. Also the design for a built-in scheduler, one line for every '
                      . 'background job (#233), and four follow-ups that each came with their own tests '
                      . '(PRs #237-#240): directory groups in People, imported people protected from being '
                      . 'deleted and recreated, each directory page saying when the scheduler imports it, '
                      . 'and the import script moved in with the other scheduled tasks. And the organisation '
                      . 'chart in People (PR #242): who reports to whom as a tree or a chart you can export, '
                      . 'with its follow-up (PR #265) counting everybody under each manager. Then System '
                      . '-> Maintenance (PR #291, 5.0.0): one place for the tools that find data left behind, '
                      . 'each card saying how much it has found. And assets that reach their Intune primary '
                      . 'user whichever of the two syncs runs first (PR #334, 5.3.0). And one rule for every '
                      . 'directory source - a person is kept up to date by LDAP, an address book or Entra only '
                      . 'while that source exists - with Imported people in System -> Maintenance to decide '
                      . 'about the people a source left behind, and a full "what if" before a source or an '
                      . 'import is undone (PR #264, 5.3.0). And six more in 5.3.0: every primary user an '
                      . 'Intune device has had, with assets that follow a handover - only ever a holder '
                      . 'Intune put there - and a list of the ones whose Intune user differs (PR #338); a type '
                      . 'for each Intune asset from what its device is (PR #339); the asset list grouped by '
                      . 'type (PR #340); both Intune syncs running on their own as scheduled jobs (PR #344); '
                      . 'Run now on Background jobs, with who ran what for the audit (PR #345); and the '
                      . 'System cards by topic, with a heading per group, or A-Z (PR #347). Then Microsoft 365 '
                      . 'in System -> Integrations (PR #352, 5.4.0): Entra ID and Intune together, Intune set '
                      . 'up there in two halves - its connection, and what it imports - with the asset managers '
                      . 'who set it up before still able to, and everything else that talks to Microsoft 365 '
                      . 'listed beside them. And two more in 5.4.0: the catalogue as a shop (PR #349, the first '
                      . 'of four parts of #348) - each item with a picture, one line and a price, every request '
                      . 'keeping the price it was made at, Your requests listing every request, and the requester '
                      . 'able to cancel one still waiting for approval, with the reason; and every folder '
                      . 'FreeITSM stores files in on its own Docker volume (PR #350), so a rebuild no longer '
                      . 'deletes attachments, recordings, course content, logos, form pictures or label fonts.',
        ],
        [
            // Name and company as Ed was given them (October 2026). The package
            // he sent also held six modules, not taken yet - add them here if
            // they are.
            'name'   => 'Carl Steynvaard (Open Resilience)',
            'github' => null,
            'date'   => '2026-10-24',
            'what'   => 'The Zabbix, 3CX and Microsoft Teams alert integrations: monitoring problems open incidents '
                      . 'by themselves, linked to the server in the CMDB; the phone system shows who is calling and '
                      . 'keeps every call on the caller\'s ticket; and service desk alerts reach Teams channels as '
                      . 'cards - all built and run in production, and offered to the project along with six '
                      . 'modules of his own.',
        ],
        [
            // Public GitHub name; asked in the PR #159 reply how they would like
            // to be credited - change this if they say otherwise.
            'name'   => 'Andrew Turbay',
            'github' => 'turbay-a',
            'date'   => '2026-09-30',
            'what'   => 'Brought Telegram to FreeITSM as a full messaging channel (PR #159): the bot '
                      . 'connection, matching a chat to the right person by the phone number they share, '
                      . 'bot replies in each customer\'s own language, and sending pictures and documents '
                      . 'over Telegram and WhatsApp alike - with every new string translated into thirteen '
                      . 'languages. Then Microsoft Teams and Mattermost channels, and asking chat customers '
                      . 'for their rating with buttons in the chat itself (PR #166, 3.1.0). Then the '
                      . 'Servers list from Proxmox VE and VMware Cloud Director, several servers of each, '
                      . 'read-only and careful never to delete what a failed read could not see (PR #167, 3.1.0).',
        ],
        [
            'name'   => 'Santhosh Srinivasan (Sandy)',
            'github' => 'srinivasansanthosh',
            'date'   => '2026-09-14',
            'what'   => 'Designed and built the entire Checklists & SOPs module — reusable procedure '
                      . 'templates, mandatory-step gating, analyst input capture and workflow '
                      . 'integration — and offered it to the project unprompted. It is the first '
                      . 'whole module FreeITSM has received from the community, and it started with '
                      . 'a careful argument about why neither Knowledge nor Tasks solved the problem. '
                      . 'Since then: separate auto-create and profile-sync settings for single '
                      . 'sign-on (2.10.0), and asset reconciliation by serial number, automatic '
                      . 'asset tags and configurable physical labels (3.1.0).',
        ],
        [
            'name'   => 'Abdul Aziz',
            'github' => 'abdulaziz-git',
            'date'   => '2026-06-20',
            'what'   => 'FreeITSM\'s first external contribution. Fixed Google mailbox OAuth setup '
                      . 'more thoroughly than the original patch did — the encrypted token columns '
                      . 'were too small and were silently truncating — and added per-provider '
                      . 'callback validation with a redirect-URI the setup screen fills in for you.',
        ],
        [
            'name'   => 'chris18890',
            'github' => 'chris18890',
            'date'   => '2026-07-22',
            'what'   => 'Raised two issues that turned into real work: defaulting TLS certificate '
                      . 'verification to on, and a demo dataset with realistic roles and permissions '
                      . 'rather than everyone being an administrator. Both shipped in full.',
        ],
    ];
}
