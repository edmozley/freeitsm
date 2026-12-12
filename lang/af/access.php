<?php
/**
 * FreeITSM — access strings (af).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php af
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Toegang',
    'nav' => [
        'services' => 'Dienste',
        'help' => 'Hulp',
    ],
    'service' => [
        'back' => 'Alle dienste',
        'edit' => 'Wysig',
        'tab_members' => 'Lede',
        'tab_changes' => 'Veranderinge',
        'tab_history' => 'Wie het dit voorheen gehad',
        'tab_details' => 'Besonderhede',
        'new_title' => 'Nuwe toegangsdiens',
        'search_members' => 'Soek lede',
        'filter_state' => 'Wys',
        'state_all' => 'Almal',
        'state_active' => 'Het toegang',
        'state_pending' => 'Word bygevoeg of verwyder',
        'state_failed' => 'Misluk',
        'no_match' => 'Niemand pas by die soektog nie.',
        'no_history' => 'Niemand het nog hierdie toegang gehad en dit verloor nie.',
        'not_found' => 'Hierdie toegangsdiens bestaan nie, of jy kan dit nie sien nie.',
    ],
    'help' => [
        'guide' => 'Gids',
        'hero_heading' => 'Toegang',
        'hero_sub' => 'Wie het toegang tot wat - die toegangsdienste wat mense kan kry, hul eienaars, die gidsgroepe daaragter, en \'n rekord van elke verandering.',
        'overview' => [
            'nav' => 'Oorsig',
            'title' => 'Waarvoor die Toegang-module is',
            'intro' => 'Een plek vir die toegang wat mense het, wie daaroor besluit, en hoe dit verander het.',
            'p1' => '\'n **Toegangsdiens** is iets waartoe mense toegang kan hê - "Finansies-deling", "SAP - slegs lees", "Afstandtoegang" - met \'n **eienaar**, \'n opsionele **plaasvervanger**, en die gids-**groepe** wie se lede dit het.',
            'p2' => 'FreeITSM hou die rekord: wie elke diens het, sedert wanneer, hoekom, en elke verandering wat dit gemaak of probeer het. Wanneer \'n katalogusversoek wat \'n diens gee goedgekeur word, word die persoon by sy groepe gevoeg - in Entra ID, Active Directory, deur \'n werkvloei, of as \'n taak wat met die hand gedoen word.',
        ],
        'moved' => [
            'nav' => 'Verskuif uit Vorms',
            'title' => 'Hierheen verskuif uit Vorms -> Instellings',
            'intro' => 'Toegangsdienste was voorheen \'n oortjie op Vorms -> Instellings. Niks het in die skuif verlore gegaan nie.',
            'p1' => 'Die dienste, hul lede, hul geskiedenis en elke verandering is presies soos dit was: die Toegang-module lees dieselfde rekords. Ou skakels en boekmerke na die Vorms-instellingsoortjie stuur hierheen aan.',
            'p2' => 'Katalogusitems sê steeds in die vormontwerper watter diens hulle gee, soos voorheen. Enigiemand wat voorheen toegangsdienste kon bestuur, kan dit steeds doen: hul rol het die Toegang-toestemming gekry toe Databasisverifikasie geloop het.',
        ],
        'services' => [
            'nav' => '\'n Diens opstel',
            'title' => '\'n Diens opstel',
            'intro' => 'Eers dienste, dan die katalogusitems wat hulle gee.',
            'p1' => '**Nuwe** maak die redigeerder oop: \'n naam en beskrywing, die **eienaar** (\'n persoon of \'n span) en \'n opsionele **plaasvervanger**, en een of meer **groepe**. \'n Persoon het die diens net wanneer hy of sy in elke gelyste groep is.',
            'p2' => 'Elke groep sê hoe dit verander word: **Entra ID** of **Active Directory** (FreeITSM verander die groep self, sodra \'n administrateur gidsveranderinge aangeskakel het), **Werkvloei** (\'n ander stelsel doen dit en rapporteer terug), of **Met die hand** (\'n taak vir jou span).',
            'p3' => '**Dit opgee** besluit wat gebeur wanneer iemand op die portaal vra om die diens te verlaat: dadelik, die eienaar keur goed, of deur \'n katalogusitem se eie stappe. **Hou ten minste** keer dat \'n diens met te min lede gelaat word.',
            'p4' => 'Om \'n diens uit \'n versoek te gee, maak die katalogusitem in die vormontwerper oop en kies dit onder **Gee toegang tot**. Die eienaar kan een van die item se goedkeuringstappe wees.',
        ],
        'members' => [
            'nav' => '\'n Diens se bladsy',
            'title' => '\'n Diens se bladsy: lede, veranderinge en geskiedenis',
            'intro' => 'Klik op \'n diens se naam, die mense-ikoon of sy aantal lede.',
            'p1' => 'Elke diens het sy eie bladsy: sy eienaar en plaasvervanger, sy groepe en die katalogusitems wat dit gee, dan oortjies. **Lede** lys wie dit het, sedert wanneer en hoekom - soek daarin, of wys net dié wat bygevoeg of verwyder word, of wie se verandering misluk het. **Voeg by** gee iemand dadelik toegang; **Verwyder** vra hoekom en haal die persoon uit elke groep.',
            'p2' => '**Veranderinge** lys elke verandering wat FreeITSM gemaak of probeer het, met wat gebeur het. \'n Mislukte verandering kan weer probeer word, gemerk word as op \'n ander manier gedoen, of gekanselleer word. **Wie het dit voorheen gehad** hou vorige lede vir altyd. **Wysig** en **Skrap** is bo-aan die bladsy.',
            'p3' => '\'n Mislukking is nooit stil nie: dit wys in die diens se veranderinge, op die klokkie vir almal wat toegangsdienste bestuur, en op Watchtower. Die klokkie en Watchtower maak die diens se bladsy oop.',
        ],
        'directory' => [
            'nav' => 'Vergelyk met die gids',
            'title' => 'Vergelyk met die gids',
            'intro' => 'Na elke Entra ID-invoer.',
            'p1' => 'Elke diens waarvan die groepe uit Entra ID kom, word met die gids vergelyk: iemand in die groep wat FreeITSM nie bygevoeg het nie, wys as **In die gids gevind**; iemand wat FreeITSM aangeteken het en wat nie meer in die groep is nie, wys as **In die gids verwyder**.',
            'p2' => 'Groepe wat deur \'n werkvloei of met die hand verander word, kan nie vergelyk word nie, dus is FreeITSM se rekord al wat daar vir hulle is.',
        ],
        'portal' => [
            'nav' => 'Op die portaal',
            'title' => 'Op die portaal: My toegang en Dienste wat ek besit',
            'intro' => 'Mense bestuur hul eie toegang, en eienaars hulle s\'n, sonder \'n ontlederrekening.',
            'p1' => '**My toegang** wys wat iemand gegee is, en laat hulle dit opgee soos die diens bepaal.',
            'p2' => '**Dienste wat ek besit** laat \'n eienaar, plaasvervanger of lid van die eienaarspan elke diens se lede sien, versoeke wat op hulle wag goedkeur of afkeur, en mense byvoeg of verwyder.',
        ],
        'permissions' => [
            'nav' => 'Wie kan wat doen',
            'title' => 'Wie kan wat doen',
            'intro' => 'Twee dinge besluit dit.',
            'p1' => '**Die Toegang-module** (Stelsel -> Modules) laat \'n ontleder dit oopmaak. **Bestuur toegangsdienste en wie dit het** (Stelsel -> Rolle, onder Toegang) laat hulle dienste en hul lede sien en verander - dit wys wie toegang tot wat het, dus is dit \'n eie toestemming.',
            'p2' => 'Om \'n diens vir \'n katalogusitem te kies, is deel van die ontwerp van \'n vorm, in die Vorms-module.',
        ],
        'next' => [
            'nav' => 'Wat volgende kom',
            'title' => 'Wat volgende kom: toegangshersienings',
            'intro' => 'Elke nou en dan bevestig elke eienaar wie nog toegang nodig het.',
            'p1' => 'Toegangshersienings sal elke diens se eienaar volgens \'n skedule vra om elke persoon te hou of te verwyder - met \'n permanente rekord vir ouditeure, en verwyderings wat langs die normale weg uitgevoer word.',
        ],
    ],
];
