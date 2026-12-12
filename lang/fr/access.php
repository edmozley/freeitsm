<?php
/**
 * FreeITSM — access strings (fr).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php fr
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Accès',
    'nav' => [
        'services' => 'Services',
        'help' => 'Aide',
    ],
    'service' => [
        'back' => 'Tous les services',
        'edit' => 'Modifier',
        'tab_members' => 'Membres',
        'tab_changes' => 'Modifications',
        'tab_history' => 'Qui l\'avait avant',
        'tab_details' => 'Détails',
        'new_title' => 'Nouveau service d\'accès',
        'search_members' => 'Rechercher des membres',
        'filter_state' => 'Afficher',
        'state_all' => 'Tout le monde',
        'state_active' => 'A l\'accès',
        'state_pending' => 'En cours d\'ajout ou de retrait',
        'state_failed' => 'Échec',
        'no_match' => 'Personne ne correspond à la recherche.',
        'no_history' => 'Personne n\'a encore eu cet accès puis ne l\'a perdu.',
        'not_found' => 'Ce service d\'accès n\'existe pas, ou vous ne pouvez pas le voir.',
    ],
    'help' => [
        'guide' => 'Guide',
        'hero_heading' => 'Accès',
        'hero_sub' => 'Qui a accès à quoi - les services d\'accès que l\'on peut donner aux personnes, leurs propriétaires, les groupes de l\'annuaire qui les portent, et un historique de chaque modification.',
        'overview' => [
            'nav' => 'Vue d\'ensemble',
            'title' => 'À quoi sert le module Accès',
            'intro' => 'Un seul endroit pour les accès des personnes, qui en décide et comment ils ont évolué.',
            'p1' => 'Un **service d\'accès** est quelque chose auquel les personnes peuvent avoir accès - « Partage Finance », « SAP - lecture seule », « Accès à distance » - avec un **propriétaire**, un **suppléant** facultatif et les **groupes** de l\'annuaire dont les membres y ont accès.',
            'p2' => 'FreeITSM tient l\'historique : qui a chaque service, depuis quand, pourquoi, et chaque modification qu\'il a faite ou tentée. Approuver une demande du catalogue qui donne un service ajoute la personne à ses groupes - dans Entra ID, dans Active Directory, par un workflow ou par une tâche faite à la main.',
        ],
        'moved' => [
            'nav' => 'Déplacé depuis Formulaires',
            'title' => 'Déplacé ici depuis Formulaires -> Paramètres',
            'intro' => 'Les services d\'accès étaient auparavant un onglet de Formulaires -> Paramètres. Rien n\'a été perdu lors du déplacement.',
            'p1' => 'Les services, leurs membres, leur historique et chaque modification sont exactement comme avant : le module Accès lit les mêmes enregistrements. Les anciens liens et favoris vers l\'onglet des paramètres de Formulaires redirigent ici.',
            'p2' => 'Les éléments du catalogue indiquent toujours, dans le concepteur de formulaires, quel service ils donnent, comme avant. Toute personne qui pouvait gérer les services d\'accès avant le peut toujours : son rôle a reçu l\'autorisation Accès lors de l\'exécution de la Vérification de la base de données.',
        ],
        'services' => [
            'nav' => 'Configurer un service',
            'title' => 'Configurer un service',
            'intro' => 'D\'abord les services, puis les éléments du catalogue qui les donnent.',
            'p1' => '**Nouveau** ouvre l\'éditeur : un nom et une description, le **propriétaire** (une personne ou une équipe) et un **suppléant** facultatif, et un ou plusieurs **groupes**. Une personne n\'a le service que si elle fait partie de tous les groupes indiqués.',
            'p2' => 'Chaque groupe indique comment il est modifié : **Entra ID** ou **Active Directory** (FreeITSM modifie le groupe lui-même, une fois qu\'un administrateur a activé les écritures dans l\'annuaire), **Workflow** (un autre système s\'en charge et rend compte du résultat) ou **À la main** (une tâche pour votre équipe).',
            'p3' => '**Renoncer à l\'accès** détermine ce qui se passe quand quelqu\'un demande à quitter le service sur le portail : immédiatement, avec l\'approbation du propriétaire, ou par les étapes propres à un élément du catalogue. **Garder au moins** empêche qu\'un service se retrouve avec trop peu de membres.',
            'p4' => 'Pour donner un service à partir d\'une demande, ouvrez l\'élément du catalogue dans le concepteur de formulaires et choisissez-le sous **Donner accès à**. Le propriétaire peut être l\'une des étapes d\'approbation de l\'élément.',
        ],
        'members' => [
            'nav' => 'La page d\'un service',
            'title' => 'La page d\'un service : membres, modifications et historique',
            'intro' => 'Cliquez sur le nom d\'un service, l\'icône des personnes ou son nombre de membres.',
            'p1' => 'Chaque service a sa propre page : son propriétaire et son suppléant, ses groupes et les éléments du catalogue qui le donnent, puis des onglets. **Membres** indique qui l\'a, depuis quand et pourquoi - vous pouvez y rechercher, ou n\'afficher que les personnes en cours d\'ajout ou de retrait, ou dont la modification a échoué. **Ajouter** donne l\'accès à quelqu\'un immédiatement ; **Retirer** demande pourquoi et retire la personne de tous les groupes.',
            'p2' => '**Modifications** liste chaque modification que FreeITSM a faite ou tentée, avec ce qui s\'est passé. Une modification en échec peut être retentée, marquée comme faite autrement, ou annulée. **Qui l\'avait avant** conserve les anciens membres pour toujours. **Modifier** et **Supprimer** se trouvent en haut de la page.',
            'p3' => 'Un échec n\'est jamais silencieux : il apparaît dans les modifications du service, sur la cloche de toutes les personnes qui gèrent les services d\'accès, et dans Watchtower. La cloche et Watchtower ouvrent la page du service.',
        ],
        'directory' => [
            'nav' => 'Comparé à l\'annuaire',
            'title' => 'Comparé à l\'annuaire',
            'intro' => 'Après chaque import Entra ID.',
            'p1' => 'Chaque service dont les groupes viennent d\'Entra ID est comparé à l\'annuaire : une personne du groupe que FreeITSM n\'a pas ajoutée apparaît comme **Trouvé dans l\'annuaire** ; une personne enregistrée par FreeITSM qui n\'est plus dans le groupe apparaît comme **Retiré dans l\'annuaire**.',
            'p2' => 'Les groupes modifiés par un workflow ou à la main ne peuvent pas être comparés : pour eux, l\'historique de FreeITSM est la seule source.',
        ],
        'portal' => [
            'nav' => 'Sur le portail',
            'title' => 'Sur le portail : Mes accès et Mes services',
            'intro' => 'Chacun gère ses propres accès, et les propriétaires ceux de leurs services, sans compte analyste.',
            'p1' => '**Mes accès** montre ce qui a été donné à une personne et lui permet d\'y renoncer de la manière prévue par le service.',
            'p2' => '**Mes services** permet à un propriétaire, un suppléant ou un membre de l\'équipe propriétaire de voir les membres de chaque service, d\'approuver ou de refuser les demandes qui l\'attendent, et d\'ajouter ou de retirer des personnes.',
        ],
        'permissions' => [
            'nav' => 'Qui peut faire quoi',
            'title' => 'Qui peut faire quoi',
            'intro' => 'Deux éléments en décident.',
            'p1' => '**Le module Accès** (Système -> Modules) permet à un analyste de l\'ouvrir. **Gérer les services d\'accès et qui y a accès** (Système -> Rôles, sous Accès) lui permet de voir et de modifier les services et leurs membres - cela montre qui a accès à quoi, c\'est donc une autorisation à part entière.',
            'p2' => 'Choisir un service pour un élément du catalogue fait partie de la conception d\'un formulaire, dans le module Formulaires.',
        ],
        'next' => [
            'nav' => 'À venir',
            'title' => 'À venir : revues des accès',
            'intro' => 'Régulièrement, chaque propriétaire confirme qui a encore besoin de l\'accès.',
            'p1' => 'Les revues des accès demanderont au propriétaire de chaque service, selon un calendrier, de garder ou de retirer chaque personne - avec un historique permanent pour les auditeurs, et des retraits effectués par la voie habituelle.',
        ],
    ],
];
