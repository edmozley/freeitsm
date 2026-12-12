<?php
/**
 * FreeITSM — access strings (pl).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Dostęp',
    'nav' => [
        'services' => 'Usługi',
        'help' => 'Pomoc',
    ],
    'service' => [
        'back' => 'Wszystkie usługi',
        'edit' => 'Edytuj',
        'tab_members' => 'Członkowie',
        'tab_changes' => 'Zmiany',
        'tab_history' => 'Kto miał go wcześniej',
        'tab_details' => 'Szczegóły',
        'new_title' => 'Nowa usługa dostępu',
        'search_members' => 'Szukaj członków',
        'filter_state' => 'Pokaż',
        'state_all' => 'Wszyscy',
        'state_active' => 'Ma dostęp',
        'state_pending' => 'Dodawani lub usuwani',
        'state_failed' => 'Błąd',
        'no_match' => 'Nikt nie pasuje do wyszukiwania.',
        'no_history' => 'Jeszcze nikt nie stracił tego dostępu.',
        'not_found' => 'Ta usługa dostępu nie istnieje albo nie możesz jej zobaczyć.',
    ],
    'help' => [
        'guide' => 'Przewodnik',
        'hero_heading' => 'Dostęp',
        'hero_sub' => 'Kto ma dostęp do czego - usługi dostępu, które można komuś dać, ich właściciele, grupy katalogowe za nimi i zapis każdej zmiany.',
        'overview' => [
            'nav' => 'Przegląd',
            'title' => 'Do czego służy moduł Dostęp',
            'intro' => 'Jedno miejsce na dostęp, który ludzie mają, na to, kto o nim decyduje, i na to, jak się zmieniał.',
            'p1' => '**Usługa dostępu** to coś, do czego ludzie mogą mieć dostęp - "Udział finansowy", "SAP - tylko odczyt", "Dostęp zdalny" - z **właścicielem**, opcjonalnym **zastępcą** i **grupami** w katalogu, których członkowie ten dostęp mają.',
            'p2' => 'FreeITSM prowadzi zapis: kto ma każdą usługę, od kiedy, dlaczego, oraz każdą zmianę, którą wprowadził lub próbował wprowadzić. Zatwierdzenie wniosku z katalogu, który daje usługę, dodaje osobę do jej grup - w Entra ID, w Active Directory, przez przepływ pracy albo jako zadanie wykonywane ręcznie.',
        ],
        'moved' => [
            'nav' => 'Przeniesione z Formularzy',
            'title' => 'Przeniesione tutaj z Formularze -> Ustawienia',
            'intro' => 'Usługi dostępu były wcześniej kartą w Formularze -> Ustawienia. Podczas przenosin nic nie zginęło.',
            'p1' => 'Usługi, ich członkowie, ich historia i każda zmiana są dokładnie takie jak wcześniej: moduł Dostęp czyta te same rekordy. Stare linki i zakładki do karty ustawień Formularzy przekierowują tutaj.',
            'p2' => 'Pozycje katalogu nadal określają w projektancie formularzy, jaką usługę dają, tak jak wcześniej. Każdy, kto wcześniej mógł zarządzać usługami dostępu, nadal może: jego rola otrzymała uprawnienie Dostęp podczas uruchomienia Weryfikacji bazy danych.',
        ],
        'services' => [
            'nav' => 'Konfiguracja usługi',
            'title' => 'Konfiguracja usługi',
            'intro' => 'Najpierw usługi, potem pozycje katalogu, które je dają.',
            'p1' => '**Nowa** otwiera edytor: nazwa i opis, **właściciel** (osoba lub zespół) i opcjonalny **zastępca** oraz jedna lub więcej **grup**. Osoba ma usługę tylko wtedy, gdy jest w każdej z wymienionych grup.',
            'p2' => 'Każda grupa określa, jak jest zmieniana: **Entra ID** lub **Active Directory** (FreeITSM sam zmienia grupę, gdy administrator włączy zapis w katalogu), **Przepływ pracy** (robi to inny system i zgłasza wynik) albo **Ręcznie** (zadanie dla Twojego zespołu).',
            'p3' => '**Rezygnacja z dostępu** decyduje, co się dzieje, gdy ktoś poprosi w portalu o odejście z usługi: od razu, po zatwierdzeniu przez właściciela albo przez własne kroki pozycji katalogu. **Zachowaj co najmniej** nie pozwala, by usługa została ze zbyt małą liczbą członków.',
            'p4' => 'Aby wniosek dawał usługę, otwórz pozycję katalogu w projektancie formularzy i wybierz usługę w polu **Daj dostęp do**. Właściciel może być jednym z kroków zatwierdzania tej pozycji.',
        ],
        'members' => [
            'nav' => 'Strona usługi',
            'title' => 'Strona usługi: członkowie, zmiany i historia',
            'intro' => 'Kliknij nazwę usługi, ikonę osób albo liczbę jej członków.',
            'p1' => 'Każda usługa ma własną stronę: jej właściciela i zastępcę, grupy i pozycje katalogu, które ją dają, a pod nimi karty. **Członkowie** pokazuje, kto ją ma, od kiedy i dlaczego - możesz przeszukać listę albo pokazać tylko osoby dodawane lub usuwane albo te, których zmiana się nie powiodła. **Dodaj** od razu daje komuś dostęp; **Usuń** pyta o powód i wyjmuje osobę ze wszystkich grup.',
            'p2' => '**Zmiany** pokazuje każdą zmianę, którą FreeITSM wprowadził lub próbował wprowadzić, wraz z wynikiem. Nieudaną zmianę można ponowić, oznaczyć jako wykonaną w inny sposób albo anulować. **Kto miał go wcześniej** zachowuje dawnych członków na zawsze. **Edytuj** i **Usuń** są u góry strony.',
            'p3' => 'Błąd nigdy nie przechodzi bez echa: widać go w zmianach usługi, pod dzwonkiem u każdego, kto zarządza usługami dostępu, oraz w Watchtower. Dzwonek i Watchtower otwierają stronę usługi.',
        ],
        'directory' => [
            'nav' => 'Porównanie z katalogiem',
            'title' => 'Porównanie z katalogiem',
            'intro' => 'Po każdym imporcie z Entra ID.',
            'p1' => 'Każda usługa, której grupy pochodzą z Entra ID, jest porównywana z katalogiem: osoba w grupie, której FreeITSM nie dodał, jest pokazywana jako **Znaleziony w katalogu**; osoba zapisana przez FreeITSM, której nie ma już w grupie, jest pokazywana jako **Usunięty w katalogu**.',
            'p2' => 'Grup zmienianych przez przepływ pracy lub ręcznie nie da się porównać, więc dla nich jedynym źródłem jest zapis FreeITSM.',
        ],
        'portal' => [
            'nav' => 'W portalu',
            'title' => 'W portalu: Mój dostęp i Moje usługi',
            'intro' => 'Ludzie zarządzają własnym dostępem, a właściciele swoimi usługami, bez konta analityka.',
            'p1' => '**Mój dostęp** pokazuje, co ktoś otrzymał, i pozwala z tego zrezygnować w sposób określony przez usługę.',
            'p2' => '**Moje usługi** pozwala właścicielowi, zastępcy lub członkowi zespołu-właściciela zobaczyć członków każdej usługi, zatwierdzać lub odrzucać czekające na nich wnioski oraz dodawać i usuwać osoby.',
        ],
        'permissions' => [
            'nav' => 'Kto może co robić',
            'title' => 'Kto może co robić',
            'intro' => 'Decydują o tym dwie rzeczy.',
            'p1' => '**Moduł Dostęp** (System -> Moduły) pozwala analitykowi go otworzyć. **Zarządzanie usługami dostępu i tym, kto je ma** (System -> Role, w sekcji Dostęp) pozwala oglądać i zmieniać usługi oraz ich członków - pokazuje, kto ma dostęp do czego, dlatego jest osobnym uprawnieniem.',
            'p2' => 'Wybór usługi dla pozycji katalogu jest częścią projektowania formularza, w module Formularze.',
        ],
        'next' => [
            'nav' => 'Wkrótce',
            'title' => 'Wkrótce: przeglądy dostępu',
            'intro' => 'Co jakiś czas każdy właściciel potwierdza, kto nadal potrzebuje dostępu.',
            'p1' => 'Przeglądy dostępu będą według harmonogramu prosić właściciela każdej usługi o zachowanie lub usunięcie każdej osoby - z trwałym zapisem dla audytorów i usunięciami przeprowadzanymi zwykłą drogą.',
        ],
    ],
];
