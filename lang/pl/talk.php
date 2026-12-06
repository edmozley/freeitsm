<?php
/**
 * FreeITSM — talk strings (pl).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Rozmowa',
    'button' => 'Rozmowa - zapytaj FreeITSM',
    'intro' => 'Pytaj o wszystko, czym się zajmujesz - Twoja kolejka, co zaraz przekroczy SLA, zgłoszenie, co czeka na Twoje zatwierdzenie, projekty, zmiany, kto ma dyżur. Mów lub pisz.',
    'readonly' => 'Rozmowa może tylko czytać - nie może niczego zmienić. Odpowiedzi pochodzą z tego, co widzisz w FreeITSM.',
    'greeting' => 'Cześć, {name} - czego chcesz się dowiedzieć?',
    'placeholder' => 'Zadaj pytanie…',
    'send' => 'Wyślij',
    'speak' => 'Mów',
    'stop' => 'Zatrzymaj',
    'listening' => 'Słucham…',
    'thinking' => 'Sprawdzam…',
    'clear' => 'Wyczyść',
    'read_aloud' => 'Czytaj odpowiedzi na głos',
    'hands_free' => 'Bez użycia rąk: słuchaj ponownie po każdej odpowiedzi',
    'checked' => 'Sprawdzono: {tools}',
    'open_ticket' => 'Otwórz {number}',
    'no_speech' => 'Ta przeglądarka nie potrafi zamieniać mowy na tekst - pisz zamiast tego. Potrafią to Chrome, Edge i Safari.',
    'speech_note' => 'Twoja przeglądarka zamienia to, co mówisz, na tekst. W Chrome i Edge dźwięk jest w tym celu wysyłany do Google lub Microsoft; FreeITSM nie przechowuje niczego, co mówisz.',
    'mic_blocked' => 'Przeglądarka nie ma zgody na użycie mikrofonu. Zezwól na to na pasku adresu i spróbuj ponownie.',
    'error' => 'Coś poszło nie tak - spróbuj ponownie.',
    'not_on' => 'Funkcja Rozmowa nie jest dla Ciebie włączona. Administrator włącza ją w System -> Rozmowa.',
    'call' => 'Zadzwoń',
    'hang_up' => 'Rozłącz',
    'call_hint' => 'Naciśnij telefon, aby rozpocząć konwersację na żywo - potem po prostu mów. Możesz przerywać.',
    'call_connecting' => 'Łączenie…',
    'call_on' => 'Połączono - po prostu mów. Naciśnij telefon ponownie, aby się rozłączyć.',
    'call_checking' => 'Sprawdzam to…',
    'call_dropped' => 'Połączenie zakończone.',
    'call_limit' => 'Dzisiejsze minuty na żywo zostały wykorzystane - połączenie zakończone. Pisanie nadal działa.',
    'live_note' => 'Głos na żywo: gdy połączenie jest otwarte, dźwięk konwersacji trafia do OpenAI. FreeITSM nie przechowuje nagrania ani transkrypcji.',
    'example1' => 'Co jest w mojej kolejce?',
    'example2' => 'Czy coś zaraz przekroczy SLA?',
    'example3' => 'Co czeka na moje zatwierdzenie?',
    'example4' => 'Które projekty zboczyły z kursu?',
    'tool' => [
        'my_tickets' => 'Twoje zgłoszenia',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'zgłoszenie',
        'my_approvals' => 'Twoje zatwierdzenia',
        'open_incidents' => 'otwarte incydenty',
        'ticket_spike' => 'liczba zgłoszeń',
        'related_tickets' => 'powiązane zgłoszenia',
        'on_call' => 'kto ma dyżur',
        'service_status' => 'status usług',
        'recent_changes' => 'ostatnie zmiany',
        'asset_lookup' => 'zasoby',
        'impact_of' => 'CMDB',
        'known_errors' => 'znane błędy',
        'supplier_contact' => 'dostawcy',
        'morning_checks' => 'poranne kontrole',
        'search_knowledge' => 'Wiedza',
        'read_article' => 'artykuł',
        'list_projects' => 'projekty',
        'project_overview' => 'projekt',
        'project_raid' => 'rejestr RAID',
        'project_budget' => 'budżet',
        'project_tasks' => 'zadania projektu',
        'project_dates' => 'daty projektu',
    ],
];
