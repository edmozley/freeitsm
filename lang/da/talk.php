<?php
/**
 * FreeITSM — talk strings (da).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php da
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Samtale',
    'button' => 'Samtale - spørg FreeITSM',
    'intro' => 'Spørg om alt, du har ansvar for - din kø, hvad der er ved at bryde SLA, en sag, hvad der venter på din godkendelse, projekter, ændringer, hvem der har vagten. Tal eller skriv.',
    'readonly' => 'Samtale kan kun læse - den kan ikke ændre noget. Svarene kommer fra det, du kan se i FreeITSM.',
    'greeting' => 'Hej {name} - hvad vil du gerne vide?',
    'placeholder' => 'Stil et spørgsmål…',
    'send' => 'Send',
    'speak' => 'Tal',
    'stop' => 'Stop',
    'listening' => 'Lytter…',
    'thinking' => 'Tjekker…',
    'clear' => 'Ryd',
    'read_aloud' => 'Læs svar højt',
    'hands_free' => 'Håndfri: lyt igen efter hvert svar',
    'checked' => 'Tjekket: {tools}',
    'open_ticket' => 'Åbn {number}',
    'no_speech' => 'Denne browser kan ikke omsætte tale til tekst - skriv i stedet. Chrome, Edge og Safari kan.',
    'speech_note' => 'Din browser omsætter det, du siger, til tekst. I Chrome og Edge sendes lyden til Google eller Microsoft for at gøre det; FreeITSM gemmer intet af det, du siger.',
    'mic_blocked' => 'Browseren har ikke lov til at bruge mikrofonen. Tillad det i adresselinjen, og prøv igen.',
    'error' => 'Noget gik galt - prøv igen.',
    'not_on' => 'Samtale er ikke slået til for dig. En administrator slår den til under System -> Samtale.',
    'call' => 'Ring',
    'hang_up' => 'Afslut',
    'call_hint' => 'Tryk på telefonen for at starte en live-samtale - og tal så bare. Du kan afbryde den.',
    'call_connecting' => 'Forbinder…',
    'call_on' => 'Forbundet - tal bare. Tryk på telefonen igen for at lægge på.',
    'call_checking' => 'Slår det op…',
    'call_dropped' => 'Opkaldet er afsluttet.',
    'call_limit' => 'Dagens live-minutter er brugt - opkaldet er afsluttet. Skrivning virker stadig.',
    'live_note' => 'Live-stemme: mens et opkald er åbent, går lyden af samtalen til OpenAI. FreeITSM gemmer ingen optagelse eller udskrift.',
    'example1' => 'Hvad ligger i min kø?',
    'example2' => 'Er der noget, der er ved at bryde SLA?',
    'example3' => 'Hvad venter på min godkendelse?',
    'example4' => 'Hvilke projekter er kørt af sporet?',
    'tool' => [
        'my_tickets' => 'dine sager',
        'sla_watch' => 'SLA\'er',
        'ticket_summary' => 'sagen',
        'my_approvals' => 'dine godkendelser',
        'open_incidents' => 'åbne hændelser',
        'ticket_spike' => 'sagsmængder',
        'related_tickets' => 'relaterede sager',
        'on_call' => 'hvem der har vagten',
        'service_status' => 'servicestatus',
        'recent_changes' => 'seneste ændringer',
        'asset_lookup' => 'aktiver',
        'impact_of' => 'CMDB\'en',
        'known_errors' => 'kendte fejl',
        'supplier_contact' => 'leverandører',
        'morning_checks' => 'morgentjek',
        'search_knowledge' => 'Viden',
        'read_article' => 'artiklen',
        'list_projects' => 'projekter',
        'project_overview' => 'projektet',
        'project_raid' => 'RAID-loggen',
        'project_budget' => 'budgettet',
        'project_tasks' => 'projektopgaver',
        'project_dates' => 'projektdatoer',
    ],
];
