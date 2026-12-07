<?php
/**
 * FreeITSM — search strings (nn).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nn
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Søk',
    'heading' => 'Søk i alt',
    'placeholder' => 'Søk i saker, oppgåver, endringar, kunnskap…',
    'search' => 'Søk',
    'hint' => 'in: after: before: company: · Ctrl-K verkar overalt',
    'hint_single' => 'in: after: before: · Ctrl-K verkar overalt',
    'help' => 'Hjelp',
    'all' => 'Alle ({n})',
    'all_groups' => 'Alle',
    'group_count' => '{group} ({n})',
    'see_all' => 'Sjå alle ({n})',
    'more' => 'Meir',
    'after_chip' => 'Etter {date}',
    'before_chip' => 'Før {date}',
    'company_chip' => 'Selskap',
    'after_pick' => 'Etter',
    'before_pick' => 'Før',
    'company_named' => 'Selskap: {name}',
    'remove' => 'Fjern',
    'groups' => [
        'tickets' => 'Saker',
        'tasks' => 'Oppgåver',
        'changes' => 'Endringar',
        'problems' => 'Problem',
        'contracts' => 'Kontraktar',
        'projects' => 'Prosjekt',
        'knowledge' => 'Kunnskap',
        'documents' => 'Dokument',
    ],
    'created' => 'Oppretta {date}',
    'internal_note' => 'Internt notat',
    'searching' => 'Søkjer…',
    'none' => 'Ingen treff. Prøv færre eller andre ord, eller fjern eit filter.',
    'type_something' => 'Skriv noko å søkje etter.',
    'not_ready' => 'Søkjeindeksen er ikkje tilgjengeleg enno. Be ein administrator sjå på System → Søk.',
    'not_ready_admin' => 'Søkjeindeksen er ikkje tilgjengeleg enno. Køyr DB-verifisering, og bygg han så opp att under System → Søk.',
    'rebuild_needed' => 'Oppgåver, endringar, problem, kontraktar og prosjekt som vart oppretta før Globalt søk vart slått på, blir ikkje funne før indeksen er bygd opp att under System → Søk.',
    'too_short' => '"{words}" er for kort til å søkje på. Ord må ha minst {n} bokstavar.',
    'no_usable_terms' => 'Legg til minst eitt ord å søkje etter: filter åleine søkjer ikkje.',
    'unknown_module' => '"{name}" er ikkje noko du kan søkje i; det vart ignorert.',
    'bad_date' => '"{value}" er ikkje ein dato; bruk YYYY-MM-DD. Han vart ignorert.',
    'company_not_found' => 'Ingen selskap du har tilgang til, heiter det.',
    'failed' => 'Søket kunne ikkje køyrast. Prøv igjen.',
    'pick_group' => 'Søk i…',
    'pick_company' => 'Selskap…',
    'pick_date' => 'Vel ein dato',
];
