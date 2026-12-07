<?php
/**
 * FreeITSM — search strings (af).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php af
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Soek',
    'heading' => 'Soek oral',
    'placeholder' => 'Soek kaartjies, take, veranderinge, kennis…',
    'search' => 'Soek',
    'hint' => 'in: after: before: company: · Ctrl-K werk oral',
    'hint_single' => 'in: after: before: · Ctrl-K werk oral',
    'help' => 'Hulp',
    'all' => 'Alles ({n})',
    'all_groups' => 'Alles',
    'group_count' => '{group} ({n})',
    'see_all' => 'Sien alles ({n})',
    'more' => 'Meer',
    'after_chip' => 'Na {date}',
    'before_chip' => 'Voor {date}',
    'company_chip' => 'Maatskappy',
    'after_pick' => 'Na',
    'before_pick' => 'Voor',
    'company_named' => 'Maatskappy: {name}',
    'remove' => 'Verwyder',
    'groups' => [
        'tickets' => 'Kaartjies',
        'tasks' => 'Take',
        'changes' => 'Veranderinge',
        'problems' => 'Probleme',
        'contracts' => 'Kontrakte',
        'projects' => 'Projekte',
        'knowledge' => 'Kennis',
        'documents' => 'Dokumente',
    ],
    'created' => 'Geskep op {date}',
    'internal_note' => 'Interne nota',
    'searching' => 'Soek tans…',
    'none' => 'Niks het ooreengestem nie. Probeer minder of ander woorde, of verwyder \'n filter.',
    'type_something' => 'Tik iets om na te soek.',
    'not_ready' => 'Die soekindeks is nog nie beskikbaar nie. Vra \'n administrateur om na Stelsel → Soek te kyk.',
    'not_ready_admin' => 'Die soekindeks is nog nie beskikbaar nie. Voer Databasisverifikasie uit en herbou dit dan in Stelsel → Soek.',
    'rebuild_needed' => 'Take, veranderinge, probleme, kontrakte en projekte wat geskep is voordat Globale soek aangeskakel is, word eers gevind wanneer die indeks in Stelsel → Soek herbou is.',
    'too_short' => '"{words}" is te kort om na te soek. Woorde moet minstens {n} letters hê.',
    'no_usable_terms' => 'Voeg minstens een woord by om na te soek: filters op hul eie soek nie.',
    'unknown_module' => '"{name}" is nie iets waarin jy kan soek nie; dit is geïgnoreer.',
    'bad_date' => '"{value}" is nie \'n datum nie; gebruik YYYY-MM-DD. Dit is geïgnoreer.',
    'company_not_found' => 'Geen maatskappy waartoe jy toegang het, heet so nie.',
    'failed' => 'Die soektog kon nie uitgevoer word nie. Probeer weer.',
    'pick_group' => 'Soek in…',
    'pick_company' => 'Maatskappy…',
    'pick_date' => 'Kies \'n datum',
];
