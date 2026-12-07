<?php
/**
 * FreeITSM — search strings (da).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php da
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Søgning',
    'heading' => 'Søg i alt',
    'placeholder' => 'Søg i sager, opgaver, ændringer, viden…',
    'search' => 'Søg',
    'hint' => 'in: after: before: company: · Ctrl-K virker overalt',
    'hint_single' => 'in: after: before: · Ctrl-K virker overalt',
    'help' => 'Hjælp',
    'all' => 'Alle ({n})',
    'all_groups' => 'Alle',
    'group_count' => '{group} ({n})',
    'see_all' => 'Se alle ({n})',
    'more' => 'Mere',
    'after_chip' => 'Efter {date}',
    'before_chip' => 'Før {date}',
    'company_chip' => 'Virksomhed',
    'after_pick' => 'Efter',
    'before_pick' => 'Før',
    'company_named' => 'Virksomhed: {name}',
    'remove' => 'Fjern',
    'groups' => [
        'tickets' => 'Sager',
        'tasks' => 'Opgaver',
        'changes' => 'Ændringer',
        'problems' => 'Problemer',
        'contracts' => 'Kontrakter',
        'projects' => 'Projekter',
        'knowledge' => 'Viden',
        'documents' => 'Dokumenter',
    ],
    'created' => 'Oprettet {date}',
    'internal_note' => 'Intern note',
    'searching' => 'Søger…',
    'none' => 'Intet matchede. Prøv færre eller andre ord, eller fjern et filter.',
    'type_something' => 'Skriv noget at søge efter.',
    'not_ready' => 'Søgeindekset er ikke tilgængeligt endnu. Bed en administrator om at se på System → Søgning.',
    'not_ready_admin' => 'Søgeindekset er ikke tilgængeligt endnu. Kør Databasekontrol, og genopbyg det derefter under System → Søgning.',
    'rebuild_needed' => 'Opgaver, ændringer, problemer, kontrakter og projekter, der blev oprettet før Global søgning blev slået til, findes først, når indekset er genopbygget under System → Søgning.',
    'too_short' => '"{words}" er for kort til at søge på. Ord skal have mindst {n} bogstaver.',
    'no_usable_terms' => 'Tilføj mindst ét ord at søge efter: filtre alene søger ikke.',
    'unknown_module' => '"{name}" er ikke noget, du kan søge i; det blev ignoreret.',
    'bad_date' => '"{value}" er ikke en dato; brug YYYY-MM-DD. Den blev ignoreret.',
    'company_not_found' => 'Ingen virksomhed, du har adgang til, hedder det.',
    'failed' => 'Søgningen kunne ikke udføres. Prøv igen.',
    'pick_group' => 'Søg i…',
    'pick_company' => 'Virksomhed…',
    'pick_date' => 'Vælg en dato',
];
