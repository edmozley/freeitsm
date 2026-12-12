<?php
/**
 * FreeITSM — access strings (nn).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php nn
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Tilgang',
    'nav' => [
        'services' => 'Tenester',
        'help' => 'Hjelp',
    ],
    'service' => [
        'back' => 'Alle tenester',
        'edit' => 'Rediger',
        'tab_members' => 'Medlemmer',
        'tab_changes' => 'Endringar',
        'tab_history' => 'Kven som hadde det før',
        'tab_details' => 'Detaljar',
        'new_title' => 'Ny tilgangsteneste',
        'search_members' => 'Søk i medlemmer',
        'filter_state' => 'Vis',
        'state_all' => 'Alle',
        'state_active' => 'Har tilgang',
        'state_pending' => 'Blir lagd til eller fjerna',
        'state_failed' => 'Feila',
        'no_match' => 'Ingen samsvarer med søket.',
        'no_history' => 'Ingen har hatt og mista denne tilgangen enno.',
        'not_found' => 'Denne tilgangstenesta finst ikkje, eller du kan ikkje sjå henne.',
    ],
    'help' => [
        'guide' => 'Rettleiing',
        'hero_heading' => 'Tilgang',
        'hero_sub' => 'Kven som har tilgang til kva - tilgangstenestene folk kan få, eigarane deira, kataloggruppene bak dei og ein logg over kvar endring.',
        'overview' => [
            'nav' => 'Oversikt',
            'title' => 'Kva Tilgang-modulen er til',
            'intro' => 'Ein stad for tilgangen folk har, kven som avgjer han, og korleis han har endra seg.',
            'p1' => 'Ei **tilgangsteneste** er noko folk kan ha tilgang til - "Finansområde", "SAP - berre lesing", "Fjerntilgang" - med ein **eigar**, ein valfri **stedfortredar** og dei **gruppene** i katalogen der medlemmene har tilgangen.',
            'p2' => 'FreeITSM held oversikta: kven som har kvar teneste, sidan når, kvifor, og kvar endring systemet gjorde eller prøvde. Når ei katalogbestilling som gir ei teneste blir godkjend, blir personen lagd til i gruppene - i Entra ID, Active Directory, gjennom ein arbeidsflyt eller som ei oppgåve gjord for hand.',
        ],
        'moved' => [
            'nav' => 'Flytta frå Skjema',
            'title' => 'Flytta hit frå Skjema -> Innstillingar',
            'intro' => 'Tilgangstenester var tidlegare ei fane under Skjema -> Innstillingar. Ingenting gjekk tapt i flyttinga.',
            'p1' => 'Tenestene, medlemmene, historikken og kvar endring er nøyaktig som før: Tilgang-modulen les dei same registreringane. Gamle lenkjer og bokmerke til innstillingsfana i Skjema blir sende vidare hit.',
            'p2' => 'Katalogelement seier framleis kva teneste dei gir, i skjemadesignaren, som før. Alle som kunne administrere tilgangstenester før, kan framleis: rolla deira fekk Tilgang-løyvet då Databaseverifisering vart køyrd.',
        ],
        'services' => [
            'nav' => 'Setje opp ei teneste',
            'title' => 'Setje opp ei teneste',
            'intro' => 'Først tenestene, så katalogelementa som gir dei.',
            'p1' => '**Ny** opnar redigeringsvindauget: namn og skildring, **eigar** (ein person eller eit team) og ein valfri **stedfortredar**, og ei eller fleire **grupper**. Ein person har tenesta berre når han eller ho er i alle gruppene som er lista opp.',
            'p2' => 'Kvar gruppe seier korleis ho blir endra: **Entra ID** eller **Active Directory** (FreeITSM endrar sjølve gruppa når ein administrator har slått på skriving til katalogen), **Arbeidsflyt** (eit anna system gjer det og rapporterer tilbake) eller **For hand** (ei oppgåve for teamet ditt).',
            'p3' => '**Seie frå seg tilgangen** avgjer kva som skjer når nokon ber om å gå ut på portalen: med ein gong, eigaren godkjenner, eller gjennom dei eigne stega til eit katalogelement. **Behald minst** hindrar at ei teneste blir ståande med for få medlemmer.',
            'p4' => 'For å gi ei teneste frå ei bestilling, opne katalogelementet i skjemadesignaren og vel tenesta under **Gi tilgang til**. Eigaren kan vere eitt av godkjenningsstega til elementet.',
        ],
        'members' => [
            'nav' => 'Sida til ei teneste',
            'title' => 'Sida til ei teneste: medlemmer, endringar og historikk',
            'intro' => 'Klikk på namnet til ei teneste, personikonet eller talet på medlemmer.',
            'p1' => 'Kvar teneste har si eiga side: eigaren og stedfortredaren, gruppene og katalogelementa som gir tenesta, og så faner. **Medlemmer** viser kven som har tenesta, sidan når og kvifor - søk i lista, eller vis berre dei som blir lagde til eller fjerna, eller der endringa feila. **Legg til** gir nokon tilgang med ein gong; **Fjern** spør kvifor og tek personen ut av alle gruppene.',
            'p2' => '**Endringar** viser kvar endring FreeITSM har gjort eller prøvd, og kva som skjedde. Ei endring som feila, kan prøvast på nytt, merkjast som gjord på ein annan måte eller avbrytast. **Kven som hadde det før** tek vare på tidlegare medlemmer for godt. **Rediger** og **Slett** finn du øvst på sida.',
            'p3' => 'Ein feil er aldri stille: han blir vist i endringane til tenesta, på klokka for alle som administrerer tilgangstenester, og i Watchtower. Klokka og Watchtower opnar sida til tenesta.',
        ],
        'directory' => [
            'nav' => 'Samanlikna med katalogen',
            'title' => 'Samanlikna med katalogen',
            'intro' => 'Etter kvar Entra ID-import.',
            'p1' => 'Kvar teneste med grupper frå Entra ID blir samanlikna med katalogen: nokon i gruppa som FreeITSM ikkje la til, blir vist som **Funne i katalogen**; nokon FreeITSM har registrert som ikkje lenger er i gruppa, blir vist som **Fjerna i katalogen**.',
            'p2' => 'Grupper som blir endra av ein arbeidsflyt eller for hand, kan ikkje samanliknast, så for dei er registreringa i FreeITSM alt som finst.',
        ],
        'portal' => [
            'nav' => 'På portalen',
            'title' => 'På portalen: Tilgangen min og Tenester eg eig',
            'intro' => 'Folk styrer sin eigen tilgang, og eigarane tilgangen til sine tenester, utan analytikarkonto.',
            'p1' => '**Tilgangen min** viser kva nokon har fått, og lèt dei seie frå seg tilgangen slik tenesta seier.',
            'p2' => '**Tenester eg eig** lèt ein eigar, ein stedfortredar eller eit medlem av teamet som eig tenesta, sjå medlemmene i kvar teneste, godkjenne eller avvise bestillingar som ventar på dei, og leggje til eller fjerne personar.',
        ],
        'permissions' => [
            'nav' => 'Kven kan gjere kva',
            'title' => 'Kven kan gjere kva',
            'intro' => 'To ting avgjer det.',
            'p1' => '**Tilgang-modulen** (System -> Modular) lèt ein analytikar opne han. **Administrer tilgangstenester og kven som har dei** (System -> Roller, under Tilgang) lèt dei sjå og endre tenester og medlemmene deira - det viser kven som har tilgang til kva, så det er eit eige løyve.',
            'p2' => 'Å velje ei teneste for eit katalogelement er ein del av å utforme eit skjema, i Skjema-modulen.',
        ],
        'next' => [
            'nav' => 'Kjem snart',
            'title' => 'Kjem snart: tilgangsgjennomgangar',
            'intro' => 'Med jamne mellomrom stadfestar kvar eigar kven som framleis treng tilgang.',
            'p1' => 'Tilgangsgjennomgangar vil be eigaren av kvar teneste, etter ein fast plan, om å behalde eller fjerne kvar person - med ein permanent logg for revisorar, og fjerningar som blir gjennomførte på vanleg måte.',
        ],
    ],
];
