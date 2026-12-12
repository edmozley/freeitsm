<?php
/**
 * FreeITSM — access strings (nl).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nl
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Toegang',
    'nav' => [
        'services' => 'Diensten',
        'help' => 'Help',
    ],
    'service' => [
        'back' => 'Alle diensten',
        'edit' => 'Bewerken',
        'tab_members' => 'Leden',
        'tab_changes' => 'Wijzigingen',
        'tab_history' => 'Wie het eerder had',
        'tab_details' => 'Details',
        'new_title' => 'Nieuwe toegangsdienst',
        'search_members' => 'Leden zoeken',
        'filter_state' => 'Tonen',
        'state_all' => 'Iedereen',
        'state_active' => 'Heeft toegang',
        'state_pending' => 'Wordt toegevoegd of verwijderd',
        'state_failed' => 'Mislukt',
        'no_match' => 'Niemand voldoet aan de zoekopdracht.',
        'no_history' => 'Nog niemand heeft deze toegang gehad en weer verloren.',
        'not_found' => 'Deze toegangsdienst bestaat niet, of je kunt hem niet zien.',
    ],
    'help' => [
        'guide' => 'Gids',
        'hero_heading' => 'Toegang',
        'hero_sub' => 'Wie toegang heeft tot wat - de toegangsdiensten die mensen kunnen krijgen, hun eigenaars, de directorygroepen erachter en een overzicht van elke wijziging.',
        'overview' => [
            'nav' => 'Overzicht',
            'title' => 'Waar de module Toegang voor is',
            'intro' => 'Eén plek voor de toegang die mensen hebben, wie erover beslist en hoe die veranderde.',
            'p1' => 'Een **toegangsdienst** is iets waar mensen toegang toe kunnen hebben - "Share Financiën", "SAP - alleen lezen", "Toegang op afstand" - met een **eigenaar**, een optionele **plaatsvervanger** en de **groepen** in de directory waarvan de leden die toegang hebben.',
            'p2' => 'FreeITSM houdt het bij: wie elke dienst heeft, sinds wanneer, waarom, en elke wijziging die het heeft gemaakt of geprobeerd. Als je een catalogusaanvraag goedkeurt die een dienst geeft, wordt de persoon aan de groepen ervan toegevoegd - in Entra ID, in Active Directory, via een workflow of als taak die met de hand wordt uitgevoerd.',
        ],
        'moved' => [
            'nav' => 'Verhuisd uit Formulieren',
            'title' => 'Hierheen verhuisd uit Formulieren -> Instellingen',
            'intro' => 'Toegangsdiensten waren vroeger een tabblad op Formulieren -> Instellingen. Bij de verhuizing is niets verloren gegaan.',
            'p1' => 'De diensten, hun leden, hun geschiedenis en elke wijziging zijn precies zoals ze waren: de module Toegang leest dezelfde gegevens. Oude links en bladwijzers naar het tabblad in de instellingen van Formulieren sturen je hierheen door.',
            'p2' => 'Catalogusitems geven nog steeds in de formulierontwerper aan welke dienst ze geven, net als eerst. Wie eerder toegangsdiensten kon beheren, kan dat nog steeds: hun rol heeft de machtiging voor Toegang gekregen toen Databaseverificatie werd uitgevoerd.',
        ],
        'services' => [
            'nav' => 'Een dienst instellen',
            'title' => 'Een dienst instellen',
            'intro' => 'Eerst de diensten, daarna de catalogusitems die ze geven.',
            'p1' => '**Nieuw** opent de editor: een naam en beschrijving, de **eigenaar** (een persoon of een team) en een optionele **plaatsvervanger**, en een of meer **groepen**. Iemand heeft de dienst alleen als hij of zij in elke genoemde groep zit.',
            'p2' => 'Bij elke groep staat hoe die wordt gewijzigd: **Entra ID** of **Active Directory** (FreeITSM wijzigt de groep zelf, zodra een beheerder schrijven naar directory heeft aangezet), **Workflow** (een ander systeem doet het en meldt het resultaat terug) of **Met de hand** (een taak voor je team).',
            'p3' => '**Opgeven** bepaalt wat er gebeurt als iemand op het portaal vraagt om eruit te gaan: meteen, na goedkeuring door de eigenaar, of via de eigen stappen van een catalogusitem. **Minstens houden** voorkomt dat een dienst met te weinig leden overblijft.',
            'p4' => 'Om een dienst via een aanvraag te geven, open je het catalogusitem in de formulierontwerper en kies je de dienst onder **Toegang geven tot**. De eigenaar kan een van de goedkeuringsstappen van het item zijn.',
        ],
        'members' => [
            'nav' => 'De pagina van een dienst',
            'title' => 'De pagina van een dienst: leden, wijzigingen en geschiedenis',
            'intro' => 'Klik op de naam van een dienst, het personenpictogram of het aantal leden.',
            'p1' => 'Elke dienst heeft een eigen pagina: de eigenaar en plaatsvervanger, de groepen en de catalogusitems die de dienst geven, en daaronder tabbladen. **Leden** toont wie de dienst heeft, sinds wanneer en waarom - doorzoek de lijst, of toon alleen wie wordt toegevoegd of verwijderd, of wiens wijziging is mislukt. **Toevoegen** geeft iemand meteen toegang; **Verwijderen** vraagt waarom en haalt de persoon uit elke groep.',
            'p2' => '**Wijzigingen** toont elke wijziging die FreeITSM heeft gemaakt of geprobeerd, met wat er gebeurde. Een mislukte wijziging kun je opnieuw proberen, markeren als op een andere manier gedaan, of annuleren. **Wie het eerder had** bewaart eerdere leden voorgoed. **Bewerken** en **Verwijderen** staan bovenaan de pagina.',
            'p3' => 'Een fout blijft nooit stil: die verschijnt bij de wijzigingen van de dienst, op de bel voor iedereen die toegangsdiensten beheert, en in Watchtower. De bel en Watchtower openen de pagina van de dienst.',
        ],
        'directory' => [
            'nav' => 'Vergeleken met de directory',
            'title' => 'Vergeleken met de directory',
            'intro' => 'Na elke import uit Entra ID.',
            'p1' => 'Elke dienst waarvan de groepen uit Entra ID komen, wordt vergeleken met de directory: iemand in de groep die FreeITSM niet heeft toegevoegd, verschijnt als **Gevonden in de directory**; iemand die FreeITSM heeft vastgelegd en niet meer in de groep zit, verschijnt als **Verwijderd in de directory**.',
            'p2' => 'Groepen die door een workflow of met de hand worden gewijzigd, kunnen niet worden vergeleken, dus daarvoor is het overzicht van FreeITSM het enige wat er is.',
        ],
        'portal' => [
            'nav' => 'Op het portaal',
            'title' => 'Op het portaal: Mijn toegang en Mijn diensten',
            'intro' => 'Mensen beheren hun eigen toegang, en eigenaars hun diensten, zonder analistenaccount.',
            'p1' => '**Mijn toegang** toont wat iemand heeft gekregen en laat hem of haar het opgeven op de manier die de dienst voorschrijft.',
            'p2' => '**Mijn diensten** laat een eigenaar, plaatsvervanger of lid van het eigenaarsteam de leden van elke dienst zien, aanvragen die op hen wachten goedkeuren of afwijzen, en mensen toevoegen of verwijderen.',
        ],
        'permissions' => [
            'nav' => 'Wie wat mag',
            'title' => 'Wie wat mag',
            'intro' => 'Twee dingen bepalen het.',
            'p1' => '**De module Toegang** (Systeem -> Modules) laat een analist hem openen. **Toegangsdiensten beheren en wie ze heeft** (Systeem -> Rollen, onder Toegang) laat hem diensten en hun leden zien en wijzigen - die laat zien wie toegang heeft tot wat, dus het is een eigen machtiging.',
            'p2' => 'Een dienst kiezen voor een catalogusitem hoort bij het ontwerpen van een formulier, in de module Formulieren.',
        ],
        'next' => [
            'nav' => 'Binnenkort',
            'title' => 'Binnenkort: toegangsreviews',
            'intro' => 'Af en toe bevestigt elke eigenaar wie nog toegang nodig heeft.',
            'p1' => 'Toegangsreviews vragen de eigenaar van elke dienst volgens een schema om elke persoon te houden of te verwijderen - met een blijvend overzicht voor auditors, en verwijderingen die via de normale weg worden uitgevoerd.',
        ],
    ],
];
