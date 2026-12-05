<?php
/**
 * FreeITSM — talk strings (nn).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nn
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Prat',
    'button' => 'Prat - spør FreeITSM',
    'intro' => 'Spør om alt du har ansvar for - køen din, kva som snart bryt SLA, ei sak, kva som ventar på godkjenninga di, prosjekt, endringar, kven som har beredskap. Snakk eller skriv.',
    'readonly' => 'Prat kan berre lese - det kan ikkje endre noko. Svara kjem frå det du kan sjå i FreeITSM.',
    'greeting' => 'Hei {name} - kva vil du vite?',
    'placeholder' => 'Still eit spørsmål…',
    'send' => 'Send',
    'speak' => 'Snakk',
    'stop' => 'Stopp',
    'listening' => 'Lyttar…',
    'thinking' => 'Sjekkar…',
    'clear' => 'Tøm',
    'read_aloud' => 'Les svara høgt',
    'hands_free' => 'Handfri: lytt igjen etter kvart svar',
    'checked' => 'Sjekka: {tools}',
    'open_ticket' => 'Opne {number}',
    'no_speech' => 'Denne nettlesaren kan ikkje gjere tale om til tekst - skriv i staden. Chrome, Edge og Safari kan.',
    'speech_note' => 'Nettlesaren din gjer det du seier om til tekst. I Chrome og Edge blir lyden send til Google eller Microsoft for å gjere det; ingenting du seier blir lagra av FreeITSM.',
    'mic_blocked' => 'Nettlesaren har ikkje lov til å bruke mikrofonen. Tillat det i adressefeltet, og prøv igjen.',
    'error' => 'Noko gjekk gale - prøv igjen.',
    'not_on' => 'Prat er ikkje slått på for deg. Ein administrator slår det på under System -> Prat.',
    'call' => 'Ring',
    'hang_up' => 'Avslutt',
    'call_hint' => 'Trykk på telefonen for å starte ein live-samtale - så er det berre å snakke. Du kan avbryte.',
    'call_connecting' => 'Koplar til…',
    'call_on' => 'Tilkopla - berre snakk. Trykk på telefonen igjen for å leggje på.',
    'call_checking' => 'Slår det opp…',
    'call_dropped' => 'Anropet vart avslutta.',
    'call_limit' => 'Live-minutta for i dag er brukte opp - anropet er avslutta. Skriving fungerer framleis.',
    'live_note' => 'Live-stemme: medan eit anrop er ope, går lyden av samtalen til OpenAI. FreeITSM lagrar ikkje opptak eller utskrift.',
    'example1' => 'Kva ligg i køen min?',
    'example2' => 'Er noko i ferd med å bryte SLA?',
    'example3' => 'Kva ventar på godkjenninga mi?',
    'example4' => 'Kva prosjekt er ute av kurs?',
    'tool' => [
        'my_tickets' => 'sakene dine',
        'sla_watch' => 'SLA-ar',
        'ticket_summary' => 'saka',
        'my_approvals' => 'godkjenningane dine',
        'open_incidents' => 'opne hendingar',
        'ticket_spike' => 'saksvolum',
        'related_tickets' => 'relaterte saker',
        'on_call' => 'kven som har beredskap',
        'service_status' => 'tenestestatus',
        'recent_changes' => 'nylege endringar',
        'asset_lookup' => 'ressursar',
        'impact_of' => 'CMDB-en',
        'known_errors' => 'kjende feil',
        'supplier_contact' => 'leverandørar',
        'morning_checks' => 'morgonkontrollar',
        'search_knowledge' => 'Kunnskap',
        'read_article' => 'artikkelen',
        'list_projects' => 'prosjekt',
        'project_overview' => 'prosjektet',
        'project_raid' => 'RAID-loggen',
        'project_budget' => 'budsjettet',
        'project_tasks' => 'prosjektoppgåver',
        'project_dates' => 'prosjektdatoar',
    ],
];
