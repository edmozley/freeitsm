<?php
/**
 * FreeITSM — talk strings (it).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php it
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Dialogo',
    'button' => 'Dialogo - chiedi a FreeITSM',
    'intro' => 'Chiedi di tutto ciò di cui ti occupi - la tua coda, cosa sta per violare lo SLA, un ticket, cosa attende la tua approvazione, progetti, modifiche, chi è reperibile. Parla o scrivi.',
    'readonly' => 'Dialogo può solo leggere - non può modificare nulla. Le risposte vengono da ciò che puoi vedere in FreeITSM.',
    'greeting' => 'Ciao {name} - cosa vuoi sapere?',
    'placeholder' => 'Fai una domanda…',
    'send' => 'Invia',
    'speak' => 'Parla',
    'stop' => 'Ferma',
    'listening' => 'In ascolto…',
    'thinking' => 'Verifica in corso…',
    'clear' => 'Cancella',
    'read_aloud' => 'Leggi le risposte ad alta voce',
    'hands_free' => 'Vivavoce: ascolta di nuovo dopo ogni risposta',
    'checked' => 'Consultato: {tools}',
    'open_ticket' => 'Apri {number}',
    'no_speech' => 'Questo browser non sa trasformare la voce in testo - scrivi invece. Chrome, Edge e Safari ci riescono.',
    'speech_note' => 'Il tuo browser trasforma ciò che dici in testo. In Chrome ed Edge l\'audio viene inviato a Google o Microsoft per farlo; FreeITSM non conserva nulla di ciò che dici.',
    'mic_blocked' => 'Il browser non ha il permesso di usare il microfono. Consentilo nella barra degli indirizzi, poi riprova.',
    'error' => 'Qualcosa è andato storto - riprova.',
    'not_on' => 'Dialogo non è attivo per te. Un amministratore lo attiva in Sistema -> Dialogo.',
    'example1' => 'Cosa c\'è nella mia coda?',
    'example2' => 'Qualcosa sta per violare lo SLA?',
    'example3' => 'Cosa attende la mia approvazione?',
    'example4' => 'Quali progetti sono fuori strada?',
    'tool' => [
        'my_tickets' => 'i tuoi ticket',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'il ticket',
        'my_approvals' => 'le tue approvazioni',
        'open_incidents' => 'incidenti aperti',
        'ticket_spike' => 'volumi di ticket',
        'related_tickets' => 'ticket correlati',
        'on_call' => 'chi è reperibile',
        'service_status' => 'stato dei servizi',
        'recent_changes' => 'modifiche recenti',
        'asset_lookup' => 'asset',
        'impact_of' => 'la CMDB',
        'known_errors' => 'errori noti',
        'supplier_contact' => 'fornitori',
        'morning_checks' => 'controlli mattutini',
        'search_knowledge' => 'Conoscenza',
        'list_projects' => 'progetti',
        'project_overview' => 'il progetto',
        'project_raid' => 'il registro RAID',
        'project_budget' => 'il budget',
        'project_tasks' => 'attività del progetto',
        'project_dates' => 'date del progetto',
    ],
];
