<?php
/**
 * FreeITSM — talk strings (fr).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php fr
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Dialogue',
    'button' => 'Dialogue - interroger FreeITSM',
    'intro' => 'Posez une question sur tout ce dont vous vous occupez - votre file d\'attente, ce qui est sur le point de dépasser son SLA, un ticket, ce qui attend votre approbation, les projets, les changements, qui est d\'astreinte. Parlez ou tapez.',
    'readonly' => 'Dialogue ne peut que lire - il ne peut rien modifier. Les réponses viennent de ce que vous pouvez voir dans FreeITSM.',
    'greeting' => 'Bonjour {name} - que voulez-vous savoir ?',
    'placeholder' => 'Posez une question…',
    'send' => 'Envoyer',
    'speak' => 'Parler',
    'stop' => 'Arrêter',
    'listening' => 'À l\'écoute…',
    'thinking' => 'Vérification…',
    'clear' => 'Effacer',
    'read_aloud' => 'Lire les réponses à voix haute',
    'hands_free' => 'Mains libres : écouter à nouveau après chaque réponse',
    'checked' => 'Consulté : {tools}',
    'open_ticket' => 'Ouvrir {number}',
    'no_speech' => 'Ce navigateur ne peut pas transformer la parole en texte - tapez plutôt. Chrome, Edge et Safari le peuvent.',
    'speech_note' => 'Votre navigateur transforme ce que vous dites en texte. Dans Chrome et Edge, le son est envoyé à Google ou Microsoft pour cela ; FreeITSM ne conserve rien de ce que vous dites.',
    'mic_blocked' => 'Le navigateur n\'est pas autorisé à utiliser le micro. Autorisez-le dans la barre d\'adresse, puis réessayez.',
    'error' => 'Un problème est survenu - réessayez.',
    'not_on' => 'Dialogue n\'est pas activé pour vous. Un administrateur l\'active sous Système -> Dialogue.',
    'call' => 'Appeler',
    'hang_up' => 'Raccrocher',
    'call_hint' => 'Appuyez sur le téléphone pour lancer une conversation en direct - puis parlez simplement. Vous pouvez l\'interrompre.',
    'call_connecting' => 'Connexion…',
    'call_on' => 'Connecté - parlez simplement. Appuyez à nouveau sur le téléphone pour raccrocher.',
    'call_checking' => 'Recherche en cours…',
    'call_dropped' => 'L\'appel est terminé.',
    'call_limit' => 'Les minutes en direct du jour sont épuisées - l\'appel est terminé. La saisie fonctionne toujours.',
    'live_note' => 'Voix en direct : tant qu\'un appel est ouvert, le son de la conversation part chez OpenAI. FreeITSM ne conserve aucun enregistrement ni transcription.',
    'example1' => 'Qu\'y a-t-il dans ma file d\'attente ?',
    'example2' => 'Un SLA est-il sur le point d\'être dépassé ?',
    'example3' => 'Qu\'est-ce qui attend mon approbation ?',
    'example4' => 'Quels projets dérapent ?',
    'tool' => [
        'my_tickets' => 'vos tickets',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'le ticket',
        'my_approvals' => 'vos approbations',
        'open_incidents' => 'incidents ouverts',
        'ticket_spike' => 'volumes de tickets',
        'related_tickets' => 'tickets liés',
        'on_call' => 'qui est d\'astreinte',
        'service_status' => 'état des services',
        'recent_changes' => 'changements récents',
        'asset_lookup' => 'actifs',
        'impact_of' => 'la CMDB',
        'known_errors' => 'erreurs connues',
        'supplier_contact' => 'fournisseurs',
        'morning_checks' => 'vérifications du matin',
        'search_knowledge' => 'Connaissances',
        'read_article' => 'l\'article',
        'list_projects' => 'projets',
        'project_overview' => 'le projet',
        'project_raid' => 'le registre RAID',
        'project_budget' => 'le budget',
        'project_tasks' => 'tâches du projet',
        'project_dates' => 'dates du projet',
    ],
];
