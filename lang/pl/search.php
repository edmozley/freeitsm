<?php
/**
 * FreeITSM — search strings (pl).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Wyszukiwanie',
    'heading' => 'Szukaj wszędzie',
    'placeholder' => 'Szukaj w zgłoszeniach, zadaniach, zmianach, wiedzy…',
    'search' => 'Szukaj',
    'hint' => 'in: after: before: company: · Ctrl-K działa wszędzie',
    'hint_single' => 'in: after: before: · Ctrl-K działa wszędzie',
    'help' => 'Pomoc',
    'all' => 'Wszystko ({n})',
    'all_groups' => 'Wszystko',
    'group_count' => '{group} ({n})',
    'see_all' => 'Zobacz wszystko ({n})',
    'more' => 'Więcej',
    'after_chip' => 'Po {date}',
    'before_chip' => 'Przed {date}',
    'company_chip' => 'Firma',
    'after_pick' => 'Po',
    'before_pick' => 'Przed',
    'company_named' => 'Firma: {name}',
    'remove' => 'Usuń',
    'groups' => [
        'tickets' => 'Zgłoszenia',
        'tasks' => 'Zadania',
        'changes' => 'Zmiany',
        'problems' => 'Problemy',
        'contracts' => 'Kontrakty',
        'projects' => 'Projekty',
        'knowledge' => 'Wiedza',
        'documents' => 'Dokumenty',
    ],
    'created' => 'Utworzono {date}',
    'internal_note' => 'Notatka wewnętrzna',
    'searching' => 'Wyszukiwanie…',
    'none' => 'Brak wyników. Spróbuj mniej słów lub innych słów albo usuń filtr.',
    'type_something' => 'Wpisz, czego szukasz.',
    'not_ready' => 'Indeks wyszukiwania nie jest jeszcze dostępny. Poproś administratora o sprawdzenie System → Wyszukiwanie.',
    'not_ready_admin' => 'Indeks wyszukiwania nie jest jeszcze dostępny. Uruchom Weryfikację bazy danych, a następnie przebuduj go w System → Wyszukiwanie.',
    'rebuild_needed' => 'Zadania, zmiany, problemy, kontrakty i projekty utworzone przed włączeniem wyszukiwania globalnego nie są znajdowane, dopóki indeks nie zostanie przebudowany w System → Wyszukiwanie.',
    'too_short' => '"{words}" jest za krótkie do wyszukania. Minimalna liczba liter w słowie: {n}.',
    'no_usable_terms' => 'Dodaj co najmniej jedno słowo do wyszukania: same filtry nie wyszukują.',
    'unknown_module' => '"{name}" nie jest miejscem, w którym możesz szukać; zostało pominięte.',
    'bad_date' => '"{value}" nie jest datą; użyj formatu YYYY-MM-DD. Zostało pominięte.',
    'company_not_found' => 'Żadna firma, do której masz dostęp, nie nazywa się tak.',
    'failed' => 'Nie udało się przeprowadzić wyszukiwania. Spróbuj ponownie.',
    'pick_group' => 'Szukaj w…',
    'pick_company' => 'Firma…',
    'pick_date' => 'Wybierz datę',
];
