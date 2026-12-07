<?php
/**
 * FreeITSM — search strings (es).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php es
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Buscar',
    'heading' => 'Buscar en todo',
    'placeholder' => 'Buscar tickets, tareas, cambios, conocimiento…',
    'search' => 'Buscar',
    'hint' => 'in: after: before: company: · Ctrl-K funciona en cualquier lugar',
    'hint_single' => 'in: after: before: · Ctrl-K funciona en cualquier lugar',
    'help' => 'Ayuda',
    'all' => 'Todo ({n})',
    'all_groups' => 'Todo',
    'group_count' => '{group} ({n})',
    'see_all' => 'Ver todo ({n})',
    'more' => 'Más',
    'after_chip' => 'Después del {date}',
    'before_chip' => 'Antes del {date}',
    'company_chip' => 'Empresa',
    'after_pick' => 'Después',
    'before_pick' => 'Antes',
    'company_named' => 'Empresa: {name}',
    'remove' => 'Quitar',
    'groups' => [
        'tickets' => 'Tickets',
        'tasks' => 'Tareas',
        'changes' => 'Cambios',
        'problems' => 'Problemas',
        'contracts' => 'Contratos',
        'projects' => 'Proyectos',
        'knowledge' => 'Conocimiento',
        'documents' => 'Documentos',
    ],
    'created' => 'Creado el {date}',
    'internal_note' => 'Nota interna',
    'searching' => 'Buscando…',
    'none' => 'No hay coincidencias. Pruebe con menos palabras o con otras, o quite un filtro.',
    'type_something' => 'Escriba algo que buscar.',
    'not_ready' => 'El índice de búsqueda aún no está disponible. Pida a un administrador que revise Sistema → Buscar.',
    'not_ready_admin' => 'El índice de búsqueda aún no está disponible. Ejecute la Verificación de base de datos y luego reconstrúyalo en Sistema → Buscar.',
    'rebuild_needed' => 'Las tareas, cambios, problemas, contratos y proyectos creados antes de activar la búsqueda global no se encuentran hasta que se reconstruya el índice en Sistema → Buscar.',
    'too_short' => '"{words}" es demasiado corto para buscar. Las palabras necesitan al menos {n} letras.',
    'no_usable_terms' => 'Añada al menos una palabra que buscar: los filtros por sí solos no buscan.',
    'unknown_module' => '"{name}" no es algo en lo que pueda buscar; se ha ignorado.',
    'bad_date' => '"{value}" no es una fecha; use YYYY-MM-DD. Se ha ignorado.',
    'company_not_found' => 'Ninguna empresa a la que tenga acceso se llama así.',
    'failed' => 'No se pudo realizar la búsqueda. Inténtelo de nuevo.',
    'pick_group' => 'Buscar en…',
    'pick_company' => 'Empresa…',
    'pick_date' => 'Elija una fecha',
];
