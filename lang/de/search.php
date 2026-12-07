<?php
/**
 * FreeITSM — search strings (de).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php de
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Suche',
    'heading' => 'Alles durchsuchen',
    'placeholder' => 'Tickets, Aufgaben, Änderungen, Wissen durchsuchen…',
    'search' => 'Suchen',
    'hint' => 'in: after: before: company: · Ctrl-K funktioniert überall',
    'hint_single' => 'in: after: before: · Ctrl-K funktioniert überall',
    'help' => 'Hilfe',
    'all' => 'Alle ({n})',
    'all_groups' => 'Alle',
    'group_count' => '{group} ({n})',
    'see_all' => 'Alle anzeigen ({n})',
    'more' => 'Mehr',
    'after_chip' => 'Nach {date}',
    'before_chip' => 'Vor {date}',
    'company_chip' => 'Unternehmen',
    'after_pick' => 'Nach',
    'before_pick' => 'Vor',
    'company_named' => 'Unternehmen: {name}',
    'remove' => 'Entfernen',
    'groups' => [
        'tickets' => 'Tickets',
        'tasks' => 'Aufgaben',
        'changes' => 'Änderungen',
        'problems' => 'Probleme',
        'contracts' => 'Verträge',
        'projects' => 'Projekte',
        'knowledge' => 'Wissen',
        'documents' => 'Dokumente',
    ],
    'created' => 'Erstellt am {date}',
    'internal_note' => 'Interne Notiz',
    'searching' => 'Suche läuft…',
    'none' => 'Keine Treffer. Versuchen Sie weniger oder andere Wörter, oder entfernen Sie einen Filter.',
    'type_something' => 'Geben Sie einen Suchbegriff ein.',
    'not_ready' => 'Der Suchindex ist noch nicht verfügbar. Bitten Sie einen Administrator, sich System → Suche anzusehen.',
    'not_ready_admin' => 'Der Suchindex ist noch nicht verfügbar. Führen Sie die Datenbankprüfung aus und bauen Sie ihn dann unter System → Suche neu auf.',
    'rebuild_needed' => 'Aufgaben, Änderungen, Probleme, Verträge und Projekte, die vor dem Einschalten der globalen Suche erstellt wurden, werden erst gefunden, wenn der Index unter System → Suche neu aufgebaut wurde.',
    'too_short' => '"{words}" ist zu kurz für die Suche. Wörter brauchen mindestens {n} Buchstaben.',
    'no_usable_terms' => 'Geben Sie mindestens ein Suchwort ein: Filter allein suchen nicht.',
    'unknown_module' => '"{name}" kann nicht durchsucht werden; es wurde ignoriert.',
    'bad_date' => '"{value}" ist kein Datum; verwenden Sie YYYY-MM-DD. Es wurde ignoriert.',
    'company_not_found' => 'Kein Unternehmen, auf das Sie Zugriff haben, heißt so.',
    'failed' => 'Die Suche konnte nicht ausgeführt werden. Versuchen Sie es erneut.',
    'pick_group' => 'Suchen in…',
    'pick_company' => 'Unternehmen…',
    'pick_date' => 'Datum wählen',
];
