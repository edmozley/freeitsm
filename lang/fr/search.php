<?php
/**
 * FreeITSM — search strings (fr).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php fr
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Recherche',
    'heading' => 'Tout rechercher',
    'placeholder' => 'Rechercher dans les tickets, tâches, changements, connaissances…',
    'search' => 'Rechercher',
    'hint' => 'in: after: before: company: · Ctrl-K fonctionne partout',
    'hint_single' => 'in: after: before: · Ctrl-K fonctionne partout',
    'help' => 'Aide',
    'all' => 'Tout ({n})',
    'all_groups' => 'Tout',
    'group_count' => '{group} ({n})',
    'see_all' => 'Tout voir ({n})',
    'more' => 'Plus',
    'after_chip' => 'Après le {date}',
    'before_chip' => 'Avant le {date}',
    'company_chip' => 'Entreprise',
    'after_pick' => 'Après',
    'before_pick' => 'Avant',
    'company_named' => 'Entreprise : {name}',
    'remove' => 'Retirer',
    'groups' => [
        'tickets' => 'Tickets',
        'tasks' => 'Tâches',
        'changes' => 'Changements',
        'problems' => 'Problèmes',
        'contracts' => 'Contrats',
        'projects' => 'Projets',
        'knowledge' => 'Connaissances',
        'documents' => 'Documents',
    ],
    'created' => 'Créé le {date}',
    'internal_note' => 'Note interne',
    'searching' => 'Recherche…',
    'none' => 'Aucun résultat. Essayez moins de mots ou d\'autres mots, ou retirez un filtre.',
    'type_something' => 'Saisissez quelque chose à rechercher.',
    'not_ready' => 'L\'index de recherche n\'est pas encore disponible. Demandez à un administrateur de consulter Système → Recherche.',
    'not_ready_admin' => 'L\'index de recherche n\'est pas encore disponible. Exécutez la Vérification de la base de données, puis reconstruisez-le dans Système → Recherche.',
    'rebuild_needed' => 'Les tâches, changements, problèmes, contrats et projets créés avant l\'activation de la recherche globale ne sont trouvés qu\'après la reconstruction de l\'index dans Système → Recherche.',
    'too_short' => '« {words} » est trop court pour être recherché. Les mots doivent comporter au moins {n} lettres.',
    'no_usable_terms' => 'Ajoutez au moins un mot à rechercher : les filtres seuls ne lancent pas de recherche.',
    'unknown_module' => '« {name} » ne fait pas partie de ce que vous pouvez rechercher ; il a été ignoré.',
    'bad_date' => '« {value} » n\'est pas une date ; utilisez YYYY-MM-DD. Elle a été ignorée.',
    'company_not_found' => 'Aucune entreprise à laquelle vous avez accès ne porte ce nom.',
    'failed' => 'La recherche n\'a pas pu être lancée. Réessayez.',
    'pick_group' => 'Rechercher dans…',
    'pick_company' => 'Entreprise…',
    'pick_date' => 'Choisir une date',
];
