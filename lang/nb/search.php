<?php
/**
 * FreeITSM — search strings (nb).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nb
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Søk',
    'heading' => 'Søk i alt',
    'placeholder' => 'Søk i saker, oppgaver, endringer, kunnskap…',
    'search' => 'Søk',
    'hint' => 'in: after: before: company: · Ctrl-K virker overalt',
    'hint_single' => 'in: after: before: · Ctrl-K virker overalt',
    'help' => 'Hjelp',
    'all' => 'Alle ({n})',
    'all_groups' => 'Alle',
    'group_count' => '{group} ({n})',
    'see_all' => 'Se alle ({n})',
    'more' => 'Mer',
    'after_chip' => 'Etter {date}',
    'before_chip' => 'Før {date}',
    'company_chip' => 'Selskap',
    'after_pick' => 'Etter',
    'before_pick' => 'Før',
    'company_named' => 'Selskap: {name}',
    'remove' => 'Fjern',
    'groups' => [
        'tickets' => 'Saker',
        'tasks' => 'Oppgaver',
        'changes' => 'Endringer',
        'problems' => 'Problemer',
        'contracts' => 'Kontrakter',
        'projects' => 'Prosjekter',
        'knowledge' => 'Kunnskap',
        'documents' => 'Dokumenter',
    ],
    'created' => 'Opprettet {date}',
    'internal_note' => 'Internt notat',
    'searching' => 'Søker…',
    'none' => 'Ingen treff. Prøv færre eller andre ord, eller fjern et filter.',
    'type_something' => 'Skriv noe å søke etter.',
    'not_ready' => 'Søkeindeksen er ikke tilgjengelig ennå. Be en administrator se på System → Søk.',
    'not_ready_admin' => 'Søkeindeksen er ikke tilgjengelig ennå. Kjør Databaseverifisering, og bygg den deretter på nytt under System → Søk.',
    'rebuild_needed' => 'Oppgaver, endringer, problemer, kontrakter og prosjekter som ble opprettet før Globalt søk ble slått på, blir ikke funnet før indeksen er bygget på nytt under System → Søk.',
    'too_short' => '"{words}" er for kort til å søke på. Ord må ha minst {n} bokstaver.',
    'no_usable_terms' => 'Legg til minst ett ord å søke etter: filtre alene søker ikke.',
    'unknown_module' => '"{name}" er ikke noe du kan søke i; det ble ignorert.',
    'bad_date' => '"{value}" er ikke en dato; bruk YYYY-MM-DD. Den ble ignorert.',
    'company_not_found' => 'Ingen selskaper du har tilgang til, heter det.',
    'failed' => 'Søket kunne ikke kjøres. Prøv igjen.',
    'pick_group' => 'Søk i…',
    'pick_company' => 'Selskap…',
    'pick_date' => 'Velg en dato',
];
