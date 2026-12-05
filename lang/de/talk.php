<?php
/**
 * FreeITSM — talk strings (de).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php de
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Gespräch',
    'button' => 'Gespräch - FreeITSM fragen',
    'intro' => 'Fragen Sie nach allem, wofür Sie zuständig sind - Ihre Warteschlange, was kurz vor der Verletzung steht, ein Ticket, was auf Ihre Genehmigung wartet, Projekte, Änderungen, wer Bereitschaft hat. Sprechen oder tippen Sie.',
    'readonly' => 'Gespräch kann nur lesen - es kann nichts ändern. Die Antworten stammen aus dem, was Sie in FreeITSM sehen können.',
    'greeting' => 'Hallo {name} - was möchten Sie wissen?',
    'placeholder' => 'Stellen Sie eine Frage…',
    'send' => 'Senden',
    'speak' => 'Sprechen',
    'stop' => 'Stopp',
    'listening' => 'Hört zu…',
    'thinking' => 'Wird geprüft…',
    'clear' => 'Leeren',
    'read_aloud' => 'Antworten vorlesen',
    'hands_free' => 'Freihändig: nach jeder Antwort wieder zuhören',
    'checked' => 'Geprüft: {tools}',
    'open_ticket' => '{number} öffnen',
    'no_speech' => 'Dieser Browser kann Sprache nicht in Text umwandeln - tippen Sie stattdessen. Chrome, Edge und Safari können es.',
    'speech_note' => 'Ihr Browser wandelt das Gesagte in Text um. In Chrome und Edge wird der Ton dafür an Google oder Microsoft gesendet; FreeITSM speichert nichts von dem, was Sie sagen.',
    'mic_blocked' => 'Der Browser darf das Mikrofon nicht verwenden. Erlauben Sie es in der Adressleiste und versuchen Sie es dann erneut.',
    'error' => 'Etwas ist schiefgelaufen - versuchen Sie es erneut.',
    'not_on' => 'Gespräch ist für Sie nicht eingeschaltet. Ein Administrator schaltet es unter System -> Gespräch ein.',
    'call' => 'Anrufen',
    'hang_up' => 'Auflegen',
    'call_hint' => 'Drücken Sie auf das Telefon, um eine Live-Unterhaltung zu starten - dann einfach sprechen. Sie können unterbrechen.',
    'call_connecting' => 'Verbindung wird hergestellt…',
    'call_on' => 'Verbunden - einfach sprechen. Drücken Sie erneut auf das Telefon, um aufzulegen.',
    'call_checking' => 'Wird nachgeschlagen…',
    'call_dropped' => 'Der Anruf wurde beendet.',
    'call_limit' => 'Die Live-Minuten für heute sind aufgebraucht - der Anruf wurde beendet. Tippen funktioniert weiterhin.',
    'live_note' => 'Live-Stimme: Solange ein Anruf offen ist, geht der Ton der Unterhaltung an OpenAI. FreeITSM speichert keine Aufnahme und kein Transkript.',
    'example1' => 'Was ist in meiner Warteschlange?',
    'example2' => 'Droht eine SLA-Verletzung?',
    'example3' => 'Was wartet auf meine Genehmigung?',
    'example4' => 'Welche Projekte laufen aus dem Ruder?',
    'tool' => [
        'my_tickets' => 'Ihre Tickets',
        'sla_watch' => 'SLAs',
        'ticket_summary' => 'das Ticket',
        'my_approvals' => 'Ihre Genehmigungen',
        'open_incidents' => 'offene Störungen',
        'ticket_spike' => 'Ticketaufkommen',
        'related_tickets' => 'verwandte Tickets',
        'on_call' => 'wer Bereitschaft hat',
        'service_status' => 'Servicestatus',
        'recent_changes' => 'letzte Änderungen',
        'asset_lookup' => 'Assets',
        'impact_of' => 'die CMDB',
        'known_errors' => 'bekannte Fehler',
        'supplier_contact' => 'Lieferanten',
        'morning_checks' => 'Morgenchecks',
        'search_knowledge' => 'Wissen',
        'read_article' => 'der Artikel',
        'list_projects' => 'Projekte',
        'project_overview' => 'das Projekt',
        'project_raid' => 'das RAID-Log',
        'project_budget' => 'das Budget',
        'project_tasks' => 'Projektaufgaben',
        'project_dates' => 'Projekttermine',
    ],
];
