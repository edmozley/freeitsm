<?php
/**
 * FreeITSM — talk strings (nl).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Praat',
    'button' => 'Praat - vraag het FreeITSM',
    'intro' => 'Vraag naar alles waar je voor zorgt - je wachtrij, wat een SLA dreigt te overschrijden, een ticket, wat op je goedkeuring wacht, projecten, wijzigingen, wie bereikbaarheidsdienst heeft. Spreek of typ.',
    'readonly' => 'Praat kan alleen lezen - het kan niets wijzigen. Antwoorden komen uit wat jij in FreeITSM kunt zien.',
    'greeting' => 'Hoi {name} - wat wil je weten?',
    'placeholder' => 'Stel een vraag…',
    'send' => 'Verzenden',
    'speak' => 'Spreken',
    'stop' => 'Stoppen',
    'listening' => 'Luisteren…',
    'thinking' => 'Controleren…',
    'clear' => 'Wissen',
    'read_aloud' => 'Antwoorden voorlezen',
    'hands_free' => 'Handsfree: na elk antwoord opnieuw luisteren',
    'checked' => 'Gecontroleerd: {tools}',
    'open_ticket' => '{number} openen',
    'no_speech' => 'Deze browser kan spraak niet omzetten in tekst - typ in plaats daarvan. Chrome, Edge en Safari kunnen het wel.',
    'speech_note' => 'Je browser zet wat je zegt om in tekst. In Chrome en Edge wordt het geluid daarvoor naar Google of Microsoft gestuurd; niets van wat je zegt wordt door FreeITSM bewaard.',
    'mic_blocked' => 'De browser mag de microfoon niet gebruiken. Sta het toe in de adresbalk en probeer het opnieuw.',
    'error' => 'Er ging iets mis - probeer het opnieuw.',
    'not_on' => 'Praat staat voor jou niet aan. Een beheerder zet het aan onder Systeem -> Praat.',
    'call' => 'Bellen',
    'hang_up' => 'Ophangen',
    'call_hint' => 'Druk op de telefoon om een live gesprek te starten - en praat dan gewoon. Je kunt het onderbreken.',
    'call_connecting' => 'Verbinden…',
    'call_on' => 'Verbonden - praat gewoon. Druk nogmaals op de telefoon om op te hangen.',
    'call_checking' => 'Even opzoeken…',
    'call_dropped' => 'Het gesprek is beëindigd.',
    'call_limit' => 'De live-minuten van vandaag zijn op - het gesprek is beëindigd. Typen werkt nog steeds.',
    'live_note' => 'Live-stem: zolang een oproep open is, gaat het geluid van het gesprek naar OpenAI. FreeITSM bewaart geen opname of transcript.',
    'example1' => 'Wat staat er in mijn wachtrij?',
    'example2' => 'Dreigt er iets een SLA te overschrijden?',
    'example3' => 'Wat wacht op mijn goedkeuring?',
    'example4' => 'Welke projecten lopen uit de koers?',
    'tool' => [
        'my_tickets' => 'je tickets',
        'sla_watch' => 'SLA\'s',
        'ticket_summary' => 'het ticket',
        'my_approvals' => 'je goedkeuringen',
        'open_incidents' => 'open incidenten',
        'ticket_spike' => 'ticketvolumes',
        'related_tickets' => 'gerelateerde tickets',
        'on_call' => 'wie bereikbaarheidsdienst heeft',
        'service_status' => 'servicestatus',
        'recent_changes' => 'recente wijzigingen',
        'asset_lookup' => 'assets',
        'impact_of' => 'de CMDB',
        'known_errors' => 'bekende fouten',
        'supplier_contact' => 'leveranciers',
        'morning_checks' => 'ochtendchecks',
        'search_knowledge' => 'Kennis',
        'read_article' => 'het artikel',
        'list_projects' => 'projecten',
        'project_overview' => 'het project',
        'project_raid' => 'het RAID-logboek',
        'project_budget' => 'het budget',
        'project_tasks' => 'projecttaken',
        'project_dates' => 'projectdatums',
    ],
];
