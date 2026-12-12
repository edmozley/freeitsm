<?php
/**
 * FreeITSM — access strings (nb).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nb
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Tilgang',
    'nav' => [
        'services' => 'Tjenester',
        'help' => 'Hjelp',
    ],
    'service' => [
        'back' => 'Alle tjenester',
        'edit' => 'Rediger',
        'tab_members' => 'Medlemmer',
        'tab_changes' => 'Endringer',
        'tab_history' => 'Hvem som hadde den før',
        'tab_details' => 'Detaljer',
        'new_title' => 'Ny tilgangstjeneste',
        'search_members' => 'Søk i medlemmer',
        'filter_state' => 'Vis',
        'state_all' => 'Alle',
        'state_active' => 'Har tilgang',
        'state_pending' => 'Legges til eller fjernes',
        'state_failed' => 'Mislyktes',
        'no_match' => 'Ingen samsvarer med søket.',
        'no_history' => 'Ingen har hatt denne tilgangen og mistet den ennå.',
        'not_found' => 'Denne tilgangstjenesten finnes ikke, eller du kan ikke se den.',
    ],
    'help' => [
        'guide' => 'Veiledning',
        'hero_heading' => 'Tilgang',
        'hero_sub' => 'Hvem som har tilgang til hva - tilgangstjenestene folk kan få, eierne deres, kataloggruppene bak dem og en oversikt over hver endring.',
        'overview' => [
            'nav' => 'Oversikt',
            'title' => 'Hva Tilgang-modulen er til',
            'intro' => 'Ett sted for tilgangen folk har, hvem som bestemmer over den, og hvordan den har endret seg.',
            'p1' => 'En **tilgangstjeneste** er noe folk kan ha tilgang til - "Økonomi-share", "SAP - bare lesing", "Fjerntilgang" - med en **eier**, en valgfri **stedfortreder** og **gruppene** i katalogen der medlemmene har tilgangen.',
            'p2' => 'FreeITSM fører oversikten: hvem som har hver tjeneste, siden når, hvorfor, og hver endring den har gjort eller prøvd. Når du godkjenner en katalogbestilling som gir en tjeneste, legges personen til i gruppene - i Entra ID, i Active Directory, gjennom en arbeidsflyt eller som en oppgave som gjøres for hånd.',
        ],
        'moved' => [
            'nav' => 'Flyttet fra Skjemaer',
            'title' => 'Flyttet hit fra Skjemaer -> Innstillinger',
            'intro' => 'Tilgangstjenester var tidligere en fane under Skjemaer -> Innstillinger. Ingenting gikk tapt i flyttingen.',
            'p1' => 'Tjenestene, medlemmene, historikken og hver endring er nøyaktig som før: Tilgang-modulen leser de samme dataene. Gamle lenker og bokmerker til fanen i innstillingene for Skjemaer sender deg hit.',
            'p2' => 'Katalogelementer viser fortsatt hvilken tjeneste de gir, i skjemadesigneren, som før. Alle som kunne administrere tilgangstjenester før, kan det fortsatt: rollen deres fikk Tilgang-tillatelsen da Verifiser database ble kjørt.',
        ],
        'services' => [
            'nav' => 'Sette opp en tjeneste',
            'title' => 'Sette opp en tjeneste',
            'intro' => 'Tjenestene først, deretter katalogelementene som gir dem.',
            'p1' => '**Ny** åpner redigeringsvinduet: et navn og en beskrivelse, **eieren** (en person eller et team) og en valgfri **stedfortreder**, og én eller flere **grupper**. En person har tjenesten bare når vedkommende er med i alle gruppene som er oppført.',
            'p2' => 'Hver gruppe angir hvordan den endres: **Entra ID** eller **Active Directory** (FreeITSM endrer gruppen selv, når en administrator har slått på katalogendringer), **Arbeidsflyt** (et annet system gjør det og melder tilbake) eller **For hånd** (en oppgave for teamet ditt).',
            'p3' => '**Si fra seg tilgangen** avgjør hva som skjer når noen ber om å gå ut på portalen: med en gang, eieren godkjenner, eller gjennom et katalogelements egne trinn. **Behold minst** hindrer at en tjeneste blir stående med for få medlemmer.',
            'p4' => 'For å gi en tjeneste fra en bestilling åpner du katalogelementet i skjemadesigneren og velger tjenesten under **Gi tilgang til**. Eieren kan være et av godkjenningstrinnene til elementet.',
        ],
        'members' => [
            'nav' => 'Siden til en tjeneste',
            'title' => 'Siden til en tjeneste: medlemmer, endringer og historikk',
            'intro' => 'Klikk på navnet til en tjeneste, personikonet eller antallet medlemmer.',
            'p1' => 'Hver tjeneste har sin egen side: eieren og stedfortrederen, gruppene og katalogelementene som gir den, og deretter faner. **Medlemmer** viser hvem som har den, siden når og hvorfor - søk i listen, eller vis bare dem som legges til eller fjernes, eller der endringen mislyktes. **Legg til** gir noen tilgang med en gang; **Fjern** spør hvorfor og tar personen ut av alle gruppene.',
            'p2' => '**Endringer** viser hver endring FreeITSM har gjort eller prøvd, og hva som skjedde. En mislykket endring kan prøves på nytt, merkes som gjort på en annen måte eller avbrytes. **Hvem som hadde den før** tar vare på tidligere medlemmer for godt. **Rediger** og **Slett** finner du øverst på siden.',
            'p3' => 'En feil er aldri stille: den vises i endringene til tjenesten, på varselklokken for alle som administrerer tilgangstjenester, og i Watchtower. Varselklokken og Watchtower åpner siden til tjenesten.',
        ],
        'directory' => [
            'nav' => 'Sammenlignet med katalogen',
            'title' => 'Sammenlignet med katalogen',
            'intro' => 'Etter hver import fra Entra ID.',
            'p1' => 'Hver tjeneste med grupper fra Entra ID sammenlignes med katalogen: en person i gruppen som FreeITSM ikke la til, vises som **Funnet i katalogen**; en person FreeITSM har registrert som ikke lenger er i gruppen, vises som **Fjernet i katalogen**.',
            'p2' => 'Grupper som endres av en arbeidsflyt eller for hånd, kan ikke sammenlignes, så for dem er FreeITSMs oversikt alt som finnes.',
        ],
        'portal' => [
            'nav' => 'På portalen',
            'title' => 'På portalen: Min tilgang og Tjenester jeg eier',
            'intro' => 'Folk styrer sin egen tilgang, og eierne sine tjenester, uten en analytikerkonto.',
            'p1' => '**Min tilgang** viser hva en person har fått, og lar vedkommende si fra seg tilgangen slik tjenesten angir.',
            'p2' => '**Tjenester jeg eier** lar en eier, stedfortreder eller et medlem av eierteamet se medlemmene i hver tjeneste, godkjenne eller avvise bestillinger som venter på dem, og legge til eller fjerne personer.',
        ],
        'permissions' => [
            'nav' => 'Hvem kan gjøre hva',
            'title' => 'Hvem kan gjøre hva',
            'intro' => 'To ting avgjør det.',
            'p1' => '**Tilgang-modulen** (System -> Moduler) lar en analytiker åpne den. **Administrere tilgangstjenester og hvem som har dem** (System -> Roller, under Tilgang) lar vedkommende se og endre tjenester og medlemmene deres - den viser hvem som har tilgang til hva, så den er en egen tillatelse.',
            'p2' => 'Å velge en tjeneste for et katalogelement er en del av å utforme et skjema, i Skjemaer-modulen.',
        ],
        'next' => [
            'nav' => 'Kommer snart',
            'title' => 'Kommer snart: tilgangsgjennomganger',
            'intro' => 'Med jevne mellomrom bekrefter hver eier hvem som fortsatt trenger tilgang.',
            'p1' => 'Tilgangsgjennomganger vil be eieren av hver tjeneste, etter en tidsplan, om å beholde eller fjerne hver person - med en varig oversikt for revisorer, og fjerninger som gjennomføres på vanlig måte.',
        ],
    ],
];
