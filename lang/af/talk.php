<?php
/**
 * FreeITSM — talk strings (af).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php af
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Praat',
    'button' => 'Praat - vra FreeITSM',
    'intro' => 'Vra oor enigiets waarna jy omsien - jou tou, wat op die punt is om die SLA te oortree, \'n kaartjie, wat op jou goedkeuring wag, projekte, veranderinge, wie aan diens is. Praat of tik.',
    'readonly' => 'Praat kan net lees - dit kan niks verander nie. Antwoorde kom uit wat jy in FreeITSM kan sien.',
    'greeting' => 'Hallo {name} - wat wil jy weet?',
    'placeholder' => 'Vra \'n vraag…',
    'send' => 'Stuur',
    'speak' => 'Spreek',
    'stop' => 'Stop',
    'listening' => 'Luister…',
    'thinking' => 'Kontroleer…',
    'clear' => 'Wis',
    'read_aloud' => 'Lees antwoorde hardop',
    'hands_free' => 'Handvry: luister weer na elke antwoord',
    'checked' => 'Nagegaan: {tools}',
    'open_ticket' => 'Maak {number} oop',
    'no_speech' => 'Hierdie blaaier kan nie spraak in teks verander nie - tik eerder. Chrome, Edge en Safari kan.',
    'speech_note' => 'Jou blaaier verander wat jy sê in teks. In Chrome en Edge word die klank daarvoor na Google of Microsoft gestuur; niks wat jy sê, word deur FreeITSM gehou nie.',
    'mic_blocked' => 'Die blaaier mag nie die mikrofoon gebruik nie. Laat dit toe in die adresbalk, en probeer dan weer.',
    'error' => 'Iets het verkeerd geloop - probeer weer.',
    'not_on' => 'Praat is nie vir jou aangeskakel nie. \'n Administrateur skakel dit aan onder Stelsel -> Praat.',
    'call' => 'Bel',
    'hang_up' => 'Beëindig',
    'call_hint' => 'Druk die foon om \'n lewendige gesprek te begin - praat dan net. Jy kan dit onderbreek.',
    'call_connecting' => 'Koppel tans…',
    'call_on' => 'Gekoppel - praat net. Druk die foon weer om af te lui.',
    'call_checking' => 'Soek dit op…',
    'call_dropped' => 'Die oproep het geëindig.',
    'call_limit' => 'Vandag se lewendige minute is op - die oproep het geëindig. Tik werk steeds.',
    'live_note' => 'Lewendige stem: terwyl \'n oproep oop is, gaan die klank van die gesprek na OpenAI. FreeITSM hou geen opname of transkripsie nie.',
    'example1' => 'Wat is in my tou?',
    'example2' => 'Is iets op die punt om die SLA te oortree?',
    'example3' => 'Wat wag op my goedkeuring?',
    'example4' => 'Watter projekte is van koers af?',
    'tool' => [
        'my_tickets' => 'jou kaartjies',
        'sla_watch' => 'SLA\'s',
        'ticket_summary' => 'die kaartjie',
        'my_approvals' => 'jou goedkeurings',
        'open_incidents' => 'oop voorvalle',
        'ticket_spike' => 'kaartjievolumes',
        'related_tickets' => 'verwante kaartjies',
        'on_call' => 'wie aan diens is',
        'service_status' => 'diensstatus',
        'recent_changes' => 'onlangse veranderinge',
        'asset_lookup' => 'bates',
        'impact_of' => 'die CMDB',
        'known_errors' => 'bekende foute',
        'supplier_contact' => 'verskaffers',
        'morning_checks' => 'oggendtoetse',
        'search_knowledge' => 'Kennis',
        'read_article' => 'die artikel',
        'list_projects' => 'projekte',
        'project_overview' => 'die projek',
        'project_raid' => 'die RAID-logboek',
        'project_budget' => 'die begroting',
        'project_tasks' => 'projektake',
        'project_dates' => 'projekdatums',
    ],
];
