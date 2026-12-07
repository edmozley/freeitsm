<?php
/**
 * FreeITSM — search strings (nl).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Zoeken',
    'heading' => 'Alles doorzoeken',
    'placeholder' => 'Zoek in tickets, taken, wijzigingen, kennis…',
    'search' => 'Zoeken',
    'hint' => 'in: after: before: company: · Ctrl-K werkt overal',
    'hint_single' => 'in: after: before: · Ctrl-K werkt overal',
    'help' => 'Help',
    'all' => 'Alles ({n})',
    'all_groups' => 'Alles',
    'group_count' => '{group} ({n})',
    'see_all' => 'Alles bekijken ({n})',
    'more' => 'Meer',
    'after_chip' => 'Na {date}',
    'before_chip' => 'Voor {date}',
    'company_chip' => 'Bedrijf',
    'after_pick' => 'Na',
    'before_pick' => 'Voor',
    'company_named' => 'Bedrijf: {name}',
    'remove' => 'Verwijderen',
    'groups' => [
        'tickets' => 'Tickets',
        'tasks' => 'Taken',
        'changes' => 'Wijzigingen',
        'problems' => 'Problemen',
        'contracts' => 'Contracten',
        'projects' => 'Projecten',
        'knowledge' => 'Kennis',
        'documents' => 'Documenten',
    ],
    'created' => 'Aangemaakt op {date}',
    'internal_note' => 'Interne notitie',
    'searching' => 'Bezig met zoeken…',
    'none' => 'Niets gevonden. Probeer minder of andere woorden, of verwijder een filter.',
    'type_something' => 'Typ iets om op te zoeken.',
    'not_ready' => 'De zoekindex is nog niet beschikbaar. Vraag een beheerder om naar Systeem → Zoeken te kijken.',
    'not_ready_admin' => 'De zoekindex is nog niet beschikbaar. Voer Databaseverificatie uit en bouw hem daarna opnieuw op in Systeem → Zoeken.',
    'rebuild_needed' => 'Taken, wijzigingen, problemen, contracten en projecten die zijn aangemaakt voordat Globaal zoeken werd ingeschakeld, worden pas gevonden als de index opnieuw is opgebouwd in Systeem → Zoeken.',
    'too_short' => '"{words}" is te kort om op te zoeken. Woorden moeten minstens {n} letters hebben.',
    'no_usable_terms' => 'Voeg minstens één zoekwoord toe: filters alleen zoeken niet.',
    'unknown_module' => '"{name}" is niet iets waarin je kunt zoeken; het is genegeerd.',
    'bad_date' => '"{value}" is geen datum; gebruik YYYY-MM-DD. Het is genegeerd.',
    'company_not_found' => 'Geen bedrijf waar je toegang toe hebt heeft die naam.',
    'failed' => 'De zoekopdracht kon niet worden uitgevoerd. Probeer het opnieuw.',
    'pick_group' => 'Zoeken in…',
    'pick_company' => 'Bedrijf…',
    'pick_date' => 'Kies een datum',
];
