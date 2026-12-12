<?php
/**
 * FreeITSM — access strings (es).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php es
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Acceso',
    'nav' => [
        'services' => 'Servicios',
        'help' => 'Ayuda',
    ],
    'service' => [
        'back' => 'Todos los servicios',
        'edit' => 'Editar',
        'tab_members' => 'Miembros',
        'tab_changes' => 'Cambios',
        'tab_history' => 'Quién lo tuvo antes',
        'tab_details' => 'Detalles',
        'new_title' => 'Nuevo servicio de acceso',
        'search_members' => 'Buscar miembros',
        'filter_state' => 'Mostrar',
        'state_all' => 'Todos',
        'state_active' => 'Tiene acceso',
        'state_pending' => 'Añadiéndose o quitándose',
        'state_failed' => 'Fallido',
        'no_match' => 'Nadie coincide con la búsqueda.',
        'no_history' => 'Todavía nadie ha tenido este acceso y lo ha perdido.',
        'not_found' => 'Este servicio de acceso no existe o no puedes verlo.',
    ],
    'help' => [
        'guide' => 'Guía',
        'hero_heading' => 'Acceso',
        'hero_sub' => 'Quién tiene acceso a qué - los servicios de acceso que se pueden dar a las personas, sus responsables, los grupos del directorio que hay detrás y un registro de cada cambio.',
        'overview' => [
            'nav' => 'Visión general',
            'title' => 'Para qué sirve el módulo Acceso',
            'intro' => 'Un solo lugar para el acceso que tienen las personas, quién decide sobre él y cómo ha cambiado.',
            'p1' => 'Un **servicio de acceso** es algo a lo que las personas pueden tener acceso - "Carpeta de Finanzas", "SAP - solo lectura", "Acceso remoto" - con un **responsable**, un **suplente** opcional y los **grupos** del directorio cuyos miembros lo tienen.',
            'p2' => 'FreeITSM lleva el registro: quién tiene cada servicio, desde cuándo, por qué, y cada cambio que hizo o intentó. Aprobar una solicitud del catálogo que da un servicio añade a la persona a sus grupos - en Entra ID, en Active Directory, mediante un flujo de trabajo o como una tarea hecha a mano.',
        ],
        'moved' => [
            'nav' => 'Movido desde Formularios',
            'title' => 'Movido aquí desde Formularios -> Ajustes',
            'intro' => 'Los servicios de acceso eran antes una pestaña de Formularios -> Ajustes. No se perdió nada con el traslado.',
            'p1' => 'Los servicios, sus miembros, su historial y cada cambio están exactamente como estaban: el módulo Acceso lee los mismos registros. Los enlaces y marcadores antiguos a la pestaña de ajustes de Formularios redirigen aquí.',
            'p2' => 'Los elementos del catálogo siguen indicando qué servicio dan, en el diseñador de formularios, como antes. Quien podía gestionar los servicios de acceso antes sigue pudiendo: su rol recibió el permiso Acceso al ejecutarse la Verificación de base de datos.',
        ],
        'services' => [
            'nav' => 'Configurar un servicio',
            'title' => 'Configurar un servicio',
            'intro' => 'Primero los servicios, luego los elementos del catálogo que los dan.',
            'p1' => '**Nuevo** abre el editor: un nombre y una descripción, el **responsable** (una persona o un equipo) y un **suplente** opcional, y uno o más **grupos**. Una persona tiene el servicio solo cuando está en todos los grupos indicados.',
            'p2' => 'Cada grupo indica cómo se cambia: **Entra ID** o **Active Directory** (FreeITSM cambia el grupo por sí mismo, una vez que un administrador ha activado la escritura en el directorio), **Flujo de trabajo** (otro sistema lo hace e informa del resultado) o **A mano** (una tarea para tu equipo).',
            'p3' => '**Renunciar al acceso** decide qué ocurre cuando alguien pide dejar el servicio en el portal: de inmediato, con la aprobación del responsable o con los pasos propios de un elemento del catálogo. **Mantener al menos** impide que un servicio se quede con demasiados pocos miembros.',
            'p4' => 'Para dar un servicio a partir de una solicitud, abre el elemento del catálogo en el diseñador de formularios y elígelo en **Dar acceso a**. El responsable puede ser uno de los pasos de aprobación del elemento.',
        ],
        'members' => [
            'nav' => 'La página de un servicio',
            'title' => 'La página de un servicio: miembros, cambios e historial',
            'intro' => 'Haz clic en el nombre de un servicio, en el icono de personas o en su número de miembros.',
            'p1' => 'Cada servicio tiene su propia página: su responsable y su suplente, sus grupos y los elementos del catálogo que lo dan, y después pestañas. **Miembros** muestra quién lo tiene, desde cuándo y por qué - busca en la lista, o muestra solo a quienes se están añadiendo o quitando, o cuyo cambio ha fallado. **Añadir** da acceso a alguien al instante; **Quitar** pregunta el motivo y saca a la persona de todos los grupos.',
            'p2' => '**Cambios** muestra cada cambio que FreeITSM ha hecho o intentado, con lo que ocurrió. Un cambio fallido se puede reintentar, marcar como hecho de otra forma o cancelar. **Quién lo tuvo antes** conserva para siempre a los miembros anteriores. **Editar** y **Eliminar** están en la parte superior de la página.',
            'p3' => 'Un fallo nunca pasa en silencio: aparece en los cambios del servicio, en la campana de todos los que gestionan servicios de acceso y en Watchtower. La campana y Watchtower abren la página del servicio.',
        ],
        'directory' => [
            'nav' => 'Comparado con el directorio',
            'title' => 'Comparado con el directorio',
            'intro' => 'Después de cada importación de Entra ID.',
            'p1' => 'Cada servicio cuyos grupos vienen de Entra ID se compara con el directorio: alguien del grupo a quien FreeITSM no añadió aparece como **Encontrado en el directorio**; alguien que FreeITSM registró y que ya no está en el grupo aparece como **Quitado en el directorio**.',
            'p2' => 'Los grupos que se cambian mediante un flujo de trabajo o a mano no se pueden comparar, así que para ellos el registro de FreeITSM es lo único que hay.',
        ],
        'portal' => [
            'nav' => 'En el portal',
            'title' => 'En el portal: Mi acceso y Mis servicios',
            'intro' => 'Las personas gestionan su propio acceso, y los responsables el de sus servicios, sin una cuenta de analista.',
            'p1' => '**Mi acceso** muestra lo que se le ha dado a alguien y le permite renunciar a ello como indique el servicio.',
            'p2' => '**Mis servicios** permite a un responsable, suplente o miembro del equipo responsable ver los miembros de cada servicio, aprobar o rechazar las solicitudes que esperan su decisión, y añadir o quitar personas.',
        ],
        'permissions' => [
            'nav' => 'Quién puede hacer qué',
            'title' => 'Quién puede hacer qué',
            'intro' => 'Lo deciden dos cosas.',
            'p1' => '**El módulo Acceso** (Sistema -> Módulos) permite a un analista abrirlo. **Gestionar los servicios de acceso y quién los tiene** (Sistema -> Roles, en Acceso) le permite ver y cambiar los servicios y sus miembros - muestra quién tiene acceso a qué, por eso es un permiso propio.',
            'p2' => 'Elegir un servicio para un elemento del catálogo forma parte del diseño de un formulario, en el módulo Formularios.',
        ],
        'next' => [
            'nav' => 'Próximamente',
            'title' => 'Próximamente: revisiones de acceso',
            'intro' => 'Cada cierto tiempo, cada responsable confirma quién sigue necesitando acceso.',
            'p1' => 'Las revisiones de acceso pedirán al responsable de cada servicio, según un calendario, que mantenga o quite a cada persona - con un registro permanente para los auditores, y las bajas hechas por la vía normal.',
        ],
    ],
];
