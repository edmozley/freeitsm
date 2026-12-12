<?php
/**
 * FreeITSM — access strings (it).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php it
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Accessi',
    'nav' => [
        'services' => 'Servizi',
        'help' => 'Aiuto',
    ],
    'service' => [
        'back' => 'Tutti i servizi',
        'edit' => 'Modifica',
        'tab_members' => 'Membri',
        'tab_changes' => 'Modifiche',
        'tab_history' => 'Chi ce l\'aveva prima',
        'tab_details' => 'Dettagli',
        'new_title' => 'Nuovo servizio di accesso',
        'search_members' => 'Cerca membri',
        'filter_state' => 'Mostra',
        'state_all' => 'Tutti',
        'state_active' => 'Ha accesso',
        'state_pending' => 'In aggiunta o rimozione',
        'state_failed' => 'Non riuscito',
        'no_match' => 'Nessuno corrisponde alla ricerca.',
        'no_history' => 'Nessuno ha ancora avuto questo accesso e poi l\'ha perso.',
        'not_found' => 'Questo servizio di accesso non esiste, oppure non puoi vederlo.',
    ],
    'help' => [
        'guide' => 'Guida',
        'hero_heading' => 'Accessi',
        'hero_sub' => 'Chi ha accesso a cosa - i servizi di accesso che si possono concedere alle persone, i loro proprietari, i gruppi della directory che ci stanno dietro e la registrazione di ogni modifica.',
        'overview' => [
            'nav' => 'Panoramica',
            'title' => 'A cosa serve il modulo Accessi',
            'intro' => 'Un unico posto per gli accessi delle persone, per chi li decide e per come sono cambiati.',
            'p1' => 'Un **servizio di accesso** è qualcosa a cui le persone possono avere accesso - "Cartella condivisa Finanza", "SAP - sola lettura", "Accesso remoto" - con un **proprietario**, un **vice** facoltativo e i **gruppi** della directory i cui membri ne hanno l\'accesso.',
            'p2' => 'FreeITSM tiene la registrazione: chi ha ogni servizio, da quando, perché, e ogni modifica che ha fatto o tentato. Approvare una richiesta di catalogo che concede un servizio aggiunge la persona ai suoi gruppi - in Entra ID, in Active Directory, tramite un workflow o come attività svolta a mano.',
        ],
        'moved' => [
            'nav' => 'Spostato da Moduli',
            'title' => 'Spostato qui da Moduli -> Impostazioni',
            'intro' => 'I servizi di accesso erano una scheda di Moduli -> Impostazioni. Con lo spostamento non si è perso nulla.',
            'p1' => 'I servizi, i loro membri, la loro cronologia e ogni modifica sono esattamente come prima: il modulo Accessi legge gli stessi dati. I vecchi link e segnalibri alla scheda delle impostazioni di Moduli rimandano qui.',
            'p2' => 'Gli elementi del catalogo indicano ancora quale servizio concedono, nel designer del modulo, come prima. Chi prima poteva gestire i servizi di accesso può ancora farlo: al suo ruolo è stato dato il permesso Accessi quando è stata eseguita la Verifica database.',
        ],
        'services' => [
            'nav' => 'Configurare un servizio',
            'title' => 'Configurare un servizio',
            'intro' => 'Prima i servizi, poi gli elementi del catalogo che li concedono.',
            'p1' => '**Nuovo** apre l\'editor: un nome e una descrizione, il **proprietario** (una persona o un team) e un **vice** facoltativo, e uno o più **gruppi**. Una persona ha il servizio solo quando è in tutti i gruppi elencati.',
            'p2' => 'Ogni gruppo indica come viene modificato: **Entra ID** o **Active Directory** (FreeITSM modifica il gruppo da solo, dopo che un amministratore ha attivato le scritture nella directory), **Workflow** (lo fa un altro sistema, che poi riporta l\'esito) o **A mano** (un\'attività per il tuo team).',
            'p3' => '**Rinunciare all\'accesso** decide cosa succede quando qualcuno chiede di lasciare il servizio sul portale: subito, con l\'approvazione del proprietario o con i passaggi di un elemento del catalogo. **Mantieni almeno** evita che un servizio resti con troppo pochi membri.',
            'p4' => 'Per concedere un servizio da una richiesta, apri l\'elemento del catalogo nel designer del modulo e sceglilo in **Concedi accesso a**. Il proprietario può essere uno dei passaggi di approvazione dell\'elemento.',
        ],
        'members' => [
            'nav' => 'La pagina di un servizio',
            'title' => 'La pagina di un servizio: membri, modifiche e cronologia',
            'intro' => 'Fai clic sul nome di un servizio, sull\'icona delle persone o sul numero dei suoi membri.',
            'p1' => 'Ogni servizio ha la sua pagina: il proprietario e il vice, i gruppi e gli elementi del catalogo che lo concedono, poi le schede. **Membri** elenca chi ce l\'ha, da quando e perché - puoi cercare nell\'elenco, o mostrare solo chi è in aggiunta o rimozione, o la cui modifica non è riuscita. **Aggiungi** concede subito l\'accesso a qualcuno; **Rimuovi** chiede il motivo e toglie la persona da ogni gruppo.',
            'p2' => '**Modifiche** elenca ogni modifica che FreeITSM ha fatto o tentato, con l\'esito. Una modifica non riuscita può essere ritentata, segnata come fatta in un altro modo o annullata. **Chi ce l\'aveva prima** conserva per sempre i membri precedenti. **Modifica** ed **Elimina** sono in cima alla pagina.',
            'p3' => 'Un errore non passa mai in silenzio: compare nelle modifiche del servizio, sulla campanella di tutti coloro che gestiscono i servizi di accesso e in Watchtower. La campanella e Watchtower aprono la pagina del servizio.',
        ],
        'directory' => [
            'nav' => 'Confronto con la directory',
            'title' => 'Confronto con la directory',
            'intro' => 'Dopo ogni importazione da Entra ID.',
            'p1' => 'Ogni servizio i cui gruppi provengono da Entra ID viene confrontato con la directory: chi è nel gruppo senza che FreeITSM ce l\'abbia aggiunto compare come **Trovato nella directory**; chi FreeITSM ha registrato ma non è più nel gruppo compare come **Rimosso nella directory**.',
            'p2' => 'I gruppi modificati da un workflow o a mano non si possono confrontare, quindi per quelli conta solo la registrazione di FreeITSM.',
        ],
        'portal' => [
            'nav' => 'Sul portale',
            'title' => 'Sul portale: Il mio accesso e I miei servizi',
            'intro' => 'Le persone gestiscono il proprio accesso, e i proprietari i propri servizi, senza un account da analista.',
            'p1' => '**Il mio accesso** mostra cosa è stato concesso a una persona e le permette di rinunciarvi nel modo previsto dal servizio.',
            'p2' => '**I miei servizi** permette a un proprietario, a un vice o a un membro del team proprietario di vedere i membri di ogni servizio, approvare o rifiutare le richieste in attesa e aggiungere o rimuovere persone.',
        ],
        'permissions' => [
            'nav' => 'Chi può fare cosa',
            'title' => 'Chi può fare cosa',
            'intro' => 'Lo decidono due cose.',
            'p1' => '**Il modulo Accessi** (Sistema -> Moduli) permette a un analista di aprirlo. **Gestire i servizi di accesso e chi li ha** (Sistema -> Ruoli, sotto Accessi) gli permette di vedere e modificare i servizi e i loro membri - mostra chi ha accesso a cosa, per questo è un permesso a sé.',
            'p2' => 'Scegliere un servizio per un elemento del catalogo fa parte della progettazione di un modulo, nel modulo Moduli.',
        ],
        'next' => [
            'nav' => 'In arrivo',
            'title' => 'In arrivo: revisioni degli accessi',
            'intro' => 'Periodicamente, ogni proprietario conferma chi ha ancora bisogno dell\'accesso.',
            'p1' => 'Le revisioni degli accessi chiederanno al proprietario di ogni servizio, secondo una pianificazione, di mantenere o rimuovere ogni persona - con una registrazione permanente per i revisori contabili e le rimozioni eseguite tramite il percorso normale.',
        ],
    ],
];
