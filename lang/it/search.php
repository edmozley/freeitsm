<?php
/**
 * FreeITSM — search strings (it).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php it
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Ricerca',
    'heading' => 'Cerca ovunque',
    'placeholder' => 'Cerca ticket, attività, cambiamenti, conoscenza…',
    'search' => 'Cerca',
    'hint' => 'in: after: before: company: · Ctrl-K funziona ovunque',
    'hint_single' => 'in: after: before: · Ctrl-K funziona ovunque',
    'help' => 'Aiuto',
    'all' => 'Tutto ({n})',
    'all_groups' => 'Tutto',
    'group_count' => '{group} ({n})',
    'see_all' => 'Vedi tutto ({n})',
    'more' => 'Altro',
    'after_chip' => 'Dopo il {date}',
    'before_chip' => 'Prima del {date}',
    'company_chip' => 'Azienda',
    'after_pick' => 'Dopo',
    'before_pick' => 'Prima',
    'company_named' => 'Azienda: {name}',
    'remove' => 'Rimuovi',
    'groups' => [
        'tickets' => 'Ticket',
        'tasks' => 'Attività',
        'changes' => 'Cambiamenti',
        'problems' => 'Problemi',
        'contracts' => 'Contratti',
        'projects' => 'Progetti',
        'knowledge' => 'Conoscenza',
        'documents' => 'Documenti',
    ],
    'created' => 'Creato il {date}',
    'internal_note' => 'Nota interna',
    'searching' => 'Ricerca in corso…',
    'none' => 'Nessun risultato. Prova con meno parole o con parole diverse, oppure rimuovi un filtro.',
    'type_something' => 'Scrivi qualcosa da cercare.',
    'not_ready' => 'L\'indice di ricerca non è ancora disponibile. Chiedi a un amministratore di controllare Sistema → Ricerca.',
    'not_ready_admin' => 'L\'indice di ricerca non è ancora disponibile. Esegui la Verifica database, poi ricostruiscilo in Sistema → Ricerca.',
    'rebuild_needed' => 'Attività, cambiamenti, problemi, contratti e progetti creati prima dell\'attivazione della ricerca globale non vengono trovati finché l\'indice non viene ricostruito in Sistema → Ricerca.',
    'too_short' => '"{words}" è troppo corto per la ricerca. Le parole devono avere almeno {n} lettere.',
    'no_usable_terms' => 'Aggiungi almeno una parola da cercare: i filtri da soli non eseguono la ricerca.',
    'unknown_module' => '"{name}" non è un ambito in cui puoi cercare; è stato ignorato.',
    'bad_date' => '"{value}" non è una data; usa YYYY-MM-DD. È stato ignorato.',
    'company_not_found' => 'Nessuna azienda a cui hai accesso ha questo nome.',
    'failed' => 'Non è stato possibile eseguire la ricerca. Riprova.',
    'pick_group' => 'Cerca in…',
    'pick_company' => 'Azienda…',
    'pick_date' => 'Scegli una data',
];
