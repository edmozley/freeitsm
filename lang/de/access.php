<?php
/**
 * FreeITSM — access strings (de).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php de
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Zugriff',
    'nav' => [
        'services' => 'Dienste',
        'help' => 'Hilfe',
    ],
    'service' => [
        'back' => 'Alle Dienste',
        'edit' => 'Bearbeiten',
        'tab_members' => 'Mitglieder',
        'tab_changes' => 'Änderungen',
        'tab_history' => 'Wer ihn vorher hatte',
        'tab_details' => 'Details',
        'new_title' => 'Neuer Zugriffsdienst',
        'search_members' => 'Mitglieder suchen',
        'filter_state' => 'Anzeigen',
        'state_all' => 'Alle',
        'state_active' => 'Hat Zugriff',
        'state_pending' => 'Wird hinzugefügt oder entfernt',
        'state_failed' => 'Fehlgeschlagen',
        'no_match' => 'Niemand entspricht der Suche.',
        'no_history' => 'Bisher hat niemand diesen Zugriff gehabt und wieder verloren.',
        'not_found' => 'Dieser Zugriffsdienst existiert nicht, oder Sie können ihn nicht sehen.',
    ],
    'help' => [
        'guide' => 'Leitfaden',
        'hero_heading' => 'Zugriff',
        'hero_sub' => 'Wer worauf Zugriff hat - die Zugriffsdienste, die Personen erhalten können, ihre Verantwortlichen, die Verzeichnisgruppen dahinter und eine Aufzeichnung jeder Änderung.',
        'overview' => [
            'nav' => 'Überblick',
            'title' => 'Wofür das Modul Zugriff da ist',
            'intro' => 'Ein Ort für den Zugriff, den Personen haben, wer darüber entscheidet und wie er sich verändert hat.',
            'p1' => 'Ein **Zugriffsdienst** ist etwas, worauf Personen Zugriff haben können - "Finanz-Freigabe", "SAP - nur Lesen", "Fernzugriff" - mit **Verantwortlichen**, einer optionalen **Stellvertretung** und den Verzeichnis-**Gruppen**, deren Mitglieder den Zugriff haben.',
            'p2' => 'FreeITSM führt die Aufzeichnung: wer jeden Dienst hat, seit wann, warum, und jede Änderung, die es vorgenommen oder versucht hat. Wird eine Katalog-Anfrage genehmigt, die einen Dienst gewährt, wird die Person zu seinen Gruppen hinzugefügt - in Entra ID, in Active Directory, über einen Workflow oder als Aufgabe, die von Hand erledigt wird.',
        ],
        'moved' => [
            'nav' => 'Aus Formulare verschoben',
            'title' => 'Hierher verschoben aus Formulare -> Einstellungen',
            'intro' => 'Zugriffsdienste waren früher ein Reiter unter Formulare -> Einstellungen. Beim Umzug ist nichts verloren gegangen.',
            'p1' => 'Die Dienste, ihre Mitglieder, ihre Historie und jede Änderung sind genau wie vorher: Das Modul Zugriff liest dieselben Datensätze. Alte Links und Lesezeichen auf den Einstellungsreiter von Formulare leiten hierher weiter.',
            'p2' => 'Katalogeinträge geben wie bisher im Formular-Editor an, welchen Dienst sie gewähren. Wer Zugriffsdienste bisher verwalten konnte, kann es weiterhin: Die Rolle hat die Berechtigung Zugriff erhalten, als die Datenbankprüfung lief.',
        ],
        'services' => [
            'nav' => 'Einen Dienst einrichten',
            'title' => 'Einen Dienst einrichten',
            'intro' => 'Erst die Dienste, dann die Katalogeinträge, die sie gewähren.',
            'p1' => '**Neu** öffnet den Editor: ein Name und eine Beschreibung, die **Verantwortlichen** (eine Person oder ein Team) und eine optionale **Stellvertretung** sowie eine oder mehrere **Gruppen**. Eine Person hat den Dienst nur, wenn sie in jeder aufgeführten Gruppe ist.',
            'p2' => 'Jede Gruppe legt fest, wie sie geändert wird: **Entra ID** oder **Active Directory** (FreeITSM ändert die Gruppe selbst, sobald eine Administratorin oder ein Administrator Verzeichnisänderungen eingeschaltet hat), **Workflow** (ein anderes System erledigt es und meldet zurück) oder **Von Hand** (eine Aufgabe für Ihr Team).',
            'p3' => '**Zugriff aufgeben** legt fest, was passiert, wenn jemand im Portal den Dienst verlassen möchte: sofort, die Verantwortlichen genehmigen, oder über die eigenen Schritte eines Katalogeintrags. **Mindestens behalten** verhindert, dass ein Dienst mit zu wenigen Mitgliedern zurückbleibt.',
            'p4' => 'Um einen Dienst über eine Anfrage zu gewähren, öffnen Sie den Katalogeintrag im Formular-Editor und wählen ihn unter **Zugriff gewähren auf**. Die Verantwortlichen können einer der Genehmigungsschritte des Eintrags sein.',
        ],
        'members' => [
            'nav' => 'Die Seite eines Dienstes',
            'title' => 'Die Seite eines Dienstes: Mitglieder, Änderungen und Historie',
            'intro' => 'Klicken Sie auf den Namen eines Dienstes, das Personen-Symbol oder die Anzahl seiner Mitglieder.',
            'p1' => 'Jeder Dienst hat eine eigene Seite: seine Verantwortlichen und die Stellvertretung, seine Gruppen und die Katalogeinträge, die ihn gewähren, darunter Reiter. **Mitglieder** listet auf, wer ihn hat, seit wann und warum - durchsuchen Sie die Liste oder zeigen Sie nur diejenigen an, die gerade hinzugefügt oder entfernt werden oder deren Änderung fehlgeschlagen ist. **Hinzufügen** gewährt jemandem sofort Zugriff; **Entfernen** fragt nach dem Grund und nimmt die Person aus jeder Gruppe heraus.',
            'p2' => '**Änderungen** listet jede Änderung auf, die FreeITSM vorgenommen oder versucht hat, und was dabei passiert ist. Eine fehlgeschlagene Änderung kann erneut versucht, als auf anderem Weg erledigt markiert oder abgebrochen werden. **Wer ihn vorher hatte** bewahrt frühere Mitglieder dauerhaft auf. **Bearbeiten** und **Löschen** befinden sich oben auf der Seite.',
            'p3' => 'Ein Fehler bleibt nie unbemerkt: Er erscheint in den Änderungen des Dienstes, an der Glocke für alle, die Zugriffsdienste verwalten, und in Watchtower. Die Glocke und Watchtower öffnen die Seite des Dienstes.',
        ],
        'directory' => [
            'nav' => 'Abgleich mit dem Verzeichnis',
            'title' => 'Abgleich mit dem Verzeichnis',
            'intro' => 'Nach jedem Entra ID-Import.',
            'p1' => 'Jeder Dienst, dessen Gruppen aus Entra ID stammen, wird mit dem Verzeichnis abgeglichen: Wer in der Gruppe ist, aber nicht von FreeITSM hinzugefügt wurde, erscheint als **Im Verzeichnis gefunden**; wer bei FreeITSM erfasst ist, aber nicht mehr in der Gruppe ist, erscheint als **Im Verzeichnis entfernt**.',
            'p2' => 'Gruppen, die über einen Workflow oder von Hand geändert werden, lassen sich nicht abgleichen, daher ist für sie die Aufzeichnung von FreeITSM alles, was es gibt.',
        ],
        'portal' => [
            'nav' => 'Im Portal',
            'title' => 'Im Portal: Mein Zugriff und Meine Dienste',
            'intro' => 'Personen verwalten ihren eigenen Zugriff und Verantwortliche ihre Dienste, ohne ein Agentenkonto.',
            'p1' => '**Mein Zugriff** zeigt, was jemand erhalten hat, und lässt die Person es so aufgeben, wie der Dienst es vorsieht.',
            'p2' => '**Meine Dienste** lässt Verantwortliche, die Stellvertretung oder Mitglieder des verantwortlichen Teams die Mitglieder jedes Dienstes sehen, auf sie wartende Anfragen genehmigen oder ablehnen und Personen hinzufügen oder entfernen.',
        ],
        'permissions' => [
            'nav' => 'Wer was darf',
            'title' => 'Wer was darf',
            'intro' => 'Zwei Dinge entscheiden darüber.',
            'p1' => '**Das Modul Zugriff** (System -> Module) erlaubt einem Agenten, es zu öffnen. **Zugriffsdienste verwalten und wer sie hat** (System -> Rollen, unter Zugriff) erlaubt es, Dienste und ihre Mitglieder zu sehen und zu ändern - es zeigt, wer worauf Zugriff hat, und ist daher eine eigene Berechtigung.',
            'p2' => 'Einen Dienst für einen Katalogeintrag auszuwählen gehört zum Entwerfen eines Formulars, im Modul Formulare.',
        ],
        'next' => [
            'nav' => 'Demnächst',
            'title' => 'Demnächst: Zugriffsüberprüfungen',
            'intro' => 'In regelmäßigen Abständen bestätigen alle Verantwortlichen, wer den Zugriff noch braucht.',
            'p1' => 'Zugriffsüberprüfungen werden die Verantwortlichen jedes Dienstes nach Zeitplan bitten, jede Person zu behalten oder zu entfernen - mit einer dauerhaften Aufzeichnung für die Prüfung und Entfernungen auf dem normalen Weg.',
        ],
    ],
];
