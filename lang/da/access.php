<?php
/**
 * FreeITSM — access strings (da).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php da
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Adgang',
    'nav' => [
        'services' => 'Tjenester',
        'help' => 'Hjælp',
    ],
    'service' => [
        'back' => 'Alle tjenester',
        'edit' => 'Redigér',
        'tab_members' => 'Medlemmer',
        'tab_changes' => 'Ændringer',
        'tab_history' => 'Hvem havde den før',
        'tab_details' => 'Detaljer',
        'new_title' => 'Ny adgangstjeneste',
        'search_members' => 'Søg i medlemmer',
        'filter_state' => 'Vis',
        'state_all' => 'Alle',
        'state_active' => 'Har adgang',
        'state_pending' => 'Tilføjes eller fjernes',
        'state_failed' => 'Mislykkedes',
        'no_match' => 'Ingen matcher søgningen.',
        'no_history' => 'Ingen har haft denne adgang og mistet den endnu.',
        'not_found' => 'Denne adgangstjeneste findes ikke, eller du kan ikke se den.',
    ],
    'help' => [
        'guide' => 'Guide',
        'hero_heading' => 'Adgang',
        'hero_sub' => 'Hvem har adgang til hvad - de adgangstjenester, folk kan få, deres ejere, katalog-grupperne bag dem og en registrering af hver ændring.',
        'overview' => [
            'nav' => 'Oversigt',
            'title' => 'Hvad Adgang-modulet er til',
            'intro' => 'Ét sted for den adgang, folk har, hvem der bestemmer over den, og hvordan den har ændret sig.',
            'p1' => 'En **adgangstjeneste** er noget, folk kan have adgang til - "Økonomi-share", "SAP - kun læse", "Fjernadgang" - med en **ejer**, en valgfri **stedfortræder** og de katalog-**grupper**, hvis medlemmer har den.',
            'p2' => 'FreeITSM fører registreringen: hvem der har hver tjeneste, siden hvornår, hvorfor, og hver ændring, det har foretaget eller forsøgt. Når en katalog-anmodning, der giver en tjeneste, godkendes, tilføjes personen til dens grupper - i Entra ID, Active Directory, via en arbejdsgang eller som en opgave, der udføres manuelt.',
        ],
        'moved' => [
            'nav' => 'Flyttet fra Formularer',
            'title' => 'Flyttet hertil fra Formularer -> Indstillinger',
            'intro' => 'Adgangstjenester var tidligere en fane under Formularer -> Indstillinger. Intet gik tabt ved flytningen.',
            'p1' => 'Tjenesterne, deres medlemmer, deres historik og hver ændring er præcis som før: Adgang-modulet læser de samme registreringer. Gamle links og bogmærker til fanen i Formularers indstillinger sender videre hertil.',
            'p2' => 'Katalogvarer angiver stadig, hvilken tjeneste de giver, i formulardesigneren, som før. Alle, der kunne administrere adgangstjenester før, kan det stadig: deres rolle fik Adgang-tilladelsen, da Databasekontrol blev kørt.',
        ],
        'services' => [
            'nav' => 'Opsætning af en tjeneste',
            'title' => 'Opsætning af en tjeneste',
            'intro' => 'Først tjenester, derefter de katalogvarer, der giver dem.',
            'p1' => '**Ny** åbner editoren: et navn og en beskrivelse, **ejeren** (en person eller et team) og en valgfri **stedfortræder** samt en eller flere **grupper**. En person har kun tjenesten, når vedkommende er med i alle de anførte grupper.',
            'p2' => 'Hver gruppe angiver, hvordan den ændres: **Entra ID** eller **Active Directory** (FreeITSM ændrer selv gruppen, når en administrator har slået skrivning til kataloget til), **Arbejdsgang** (et andet system gør det og melder tilbage) eller **Manuelt** (en opgave til dit team).',
            'p3' => '**Opgive adgangen** bestemmer, hvad der sker, når nogen beder om at forlade tjenesten på portalen: med det samme, ejeren godkender, eller gennem en katalogvares egne trin. **Behold mindst** forhindrer, at en tjeneste står tilbage med for få medlemmer.',
            'p4' => 'For at give en tjeneste via en anmodning skal du åbne katalogvaren i formulardesigneren og vælge den under **Giv adgang til**. Ejeren kan være et af varens godkendelsestrin.',
        ],
        'members' => [
            'nav' => 'En tjenestes side',
            'title' => 'En tjenestes side: medlemmer, ændringer og historik',
            'intro' => 'Klik på en tjenestes navn, personikonet eller dens antal medlemmer.',
            'p1' => 'Hver tjeneste har sin egen side: dens ejer og stedfortræder, dens grupper og de katalogvarer, der giver den, og derefter faner. **Medlemmer** viser, hvem der har den, siden hvornår og hvorfor - søg i listen, eller vis kun dem, der er ved at blive tilføjet eller fjernet, eller hvis ændring mislykkedes. **Tilføj** giver en person adgang med det samme; **Fjern** spørger hvorfor og tager personen ud af alle grupper.',
            'p2' => '**Ændringer** viser hver ændring, FreeITSM har foretaget eller forsøgt, og hvad der skete. En mislykket ændring kan forsøges igen, markeres som udført på anden vis eller annulleres. **Hvem havde den før** gemmer tidligere medlemmer for altid. **Redigér** og **Slet** findes øverst på siden.',
            'p3' => 'En fejl er aldrig tavs: den vises i tjenestens ændringer, på klokken for alle, der administrerer adgangstjenester, og i Watchtower. Klokken og Watchtower åbner tjenestens side.',
        ],
        'directory' => [
            'nav' => 'Sammenlignet med kataloget',
            'title' => 'Sammenlignet med kataloget',
            'intro' => 'Efter hver Entra ID-import.',
            'p1' => 'Hver tjeneste, hvis grupper kommer fra Entra ID, sammenlignes med kataloget: en person i gruppen, som FreeITSM ikke tilføjede, vises som **Fundet i kataloget**; en person, FreeITSM har registreret, og som ikke længere er i gruppen, vises som **Fjernet i kataloget**.',
            'p2' => 'Grupper, der ændres af en arbejdsgang eller manuelt, kan ikke sammenlignes, så for dem er FreeITSM\'s registrering alt, der findes.',
        ],
        'portal' => [
            'nav' => 'På portalen',
            'title' => 'På portalen: Min adgang og Tjenester jeg ejer',
            'intro' => 'Folk administrerer deres egen adgang, og ejere deres tjenester, uden en medarbejderkonto.',
            'p1' => '**Min adgang** viser, hvad en person har fået, og lader vedkommende opgive det på den måde, tjenesten angiver.',
            'p2' => '**Tjenester jeg ejer** lader en ejer, stedfortræder eller et medlem af det ejende team se hver tjenestes medlemmer, godkende eller afvise anmodninger, der venter på dem, og tilføje eller fjerne personer.',
        ],
        'permissions' => [
            'nav' => 'Hvem kan hvad',
            'title' => 'Hvem kan hvad',
            'intro' => 'To ting afgør det.',
            'p1' => '**Adgang-modulet** (System -> Moduler) lader en medarbejder åbne det. **Administrer adgangstjenester og hvem der har dem** (System -> Roller, under Adgang) lader vedkommende se og ændre tjenester og deres medlemmer - den viser, hvem der har adgang til hvad, så den er sin egen tilladelse.',
            'p2' => 'At vælge en tjeneste til en katalogvare er en del af at designe en formular, i Formularer-modulet.',
        ],
        'next' => [
            'nav' => 'Kommer snart',
            'title' => 'Kommer snart: adgangsgennemgange',
            'intro' => 'Med jævne mellemrum bekræfter hver ejer, hvem der stadig har brug for adgang.',
            'p1' => 'Adgangsgennemgange vil efter en tidsplan bede hver tjenestes ejer om at beholde eller fjerne hver person - med en permanent registrering til revisorer, og fjernelser udført ad den normale vej.',
        ],
    ],
];
