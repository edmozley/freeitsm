<?php
/**
 * FreeITSM — talk strings (nb).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nb
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Prat',
    'button' => 'Prat - spør FreeITSM',
    'intro' => 'Spør om alt du har ansvar for - køen din, hva som snart bryter SLA, en sak, hva som venter på godkjenningen din, prosjekter, endringer, hvem som har beredskap. Snakk eller skriv.',
    'readonly' => 'Prat kan bare lese - det kan ikke endre noe. Svarene kommer fra det du kan se i FreeITSM.',
    'greeting' => 'Hei {name} - hva vil du vite?',
    'placeholder' => 'Still et spørsmål…',
    'send' => 'Send',
    'speak' => 'Snakk',
    'stop' => 'Stopp',
    'listening' => 'Lytter…',
    'thinking' => 'Sjekker…',
    'clear' => 'Tøm',
    'read_aloud' => 'Les svarene høyt',
    'hands_free' => 'Håndfri: lytt igjen etter hvert svar',
    'checked' => 'Sjekket: {tools}',
    'open_ticket' => 'Åpne {number}',
    'no_speech' => 'Denne nettleseren kan ikke gjøre tale om til tekst - skriv i stedet. Chrome, Edge og Safari kan.',
    'speech_note' => 'Nettleseren din gjør det du sier om til tekst. I Chrome og Edge sendes lyden til Google eller Microsoft for å gjøre det; ingenting du sier lagres av FreeITSM.',
    'mic_blocked' => 'Nettleseren har ikke lov til å bruke mikrofonen. Tillat det i adressefeltet, og prøv igjen.',
    'error' => 'Noe gikk galt - prøv igjen.',
    'not_on' => 'Prat er ikke slått på for deg. En administrator slår det på under System -> Prat.',
    'call' => 'Ring',
    'hang_up' => 'Avslutt',
    'call_hint' => 'Trykk på telefonen for å starte en live-samtale - så er det bare å snakke. Du kan avbryte.',
    'call_connecting' => 'Kobler til…',
    'call_on' => 'Tilkoblet - bare snakk. Trykk på telefonen igjen for å legge på.',
    'call_checking' => 'Slår det opp…',
    'call_dropped' => 'Anropet ble avsluttet.',
    'call_limit' => 'Dagens live-minutter er brukt opp - anropet er avsluttet. Skriving fungerer fortsatt.',
    'live_note' => 'Live-stemme: mens et anrop er åpent, går lyden av samtalen til OpenAI. FreeITSM lagrer ingen opptak eller utskrift.',
    'example1' => 'Hva ligger i køen min?',
    'example2' => 'Er noe i ferd med å bryte SLA?',
    'example3' => 'Hva venter på godkjenningen min?',
    'example4' => 'Hvilke prosjekter er ute av kurs?',
    'tool' => [
        'my_tickets' => 'sakene dine',
        'sla_watch' => 'SLA-er',
        'ticket_summary' => 'saken',
        'my_approvals' => 'godkjenningene dine',
        'open_incidents' => 'åpne hendelser',
        'ticket_spike' => 'saksvolumer',
        'related_tickets' => 'relaterte saker',
        'on_call' => 'hvem som har beredskap',
        'service_status' => 'tjenestestatus',
        'recent_changes' => 'nylige endringer',
        'asset_lookup' => 'utstyr',
        'impact_of' => 'CMDB-en',
        'known_errors' => 'kjente feil',
        'supplier_contact' => 'leverandører',
        'morning_checks' => 'morgenkontroller',
        'search_knowledge' => 'Kunnskap',
        'read_article' => 'artikkelen',
        'list_projects' => 'prosjekter',
        'project_overview' => 'prosjektet',
        'project_raid' => 'RAID-loggen',
        'project_budget' => 'budsjettet',
        'project_tasks' => 'prosjektoppgaver',
        'project_dates' => 'prosjektdatoer',
    ],
];
