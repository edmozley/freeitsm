<?php
/**
 * FreeITSM — talk strings (es).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php es
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Conversar',
    'button' => 'Conversar - preguntar a FreeITSM',
    'intro' => 'Pregunte por cualquier cosa de la que se ocupe: su cola, lo que está a punto de incumplir el SLA, un ticket, lo que espera su aprobación, proyectos, cambios, quién está de guardia. Hable o escriba.',
    'readonly' => 'Conversar solo puede leer: no puede cambiar nada. Las respuestas salen de lo que usted puede ver en FreeITSM.',
    'greeting' => 'Hola, {name}. ¿Qué quiere saber?',
    'placeholder' => 'Haga una pregunta…',
    'send' => 'Enviar',
    'speak' => 'Hablar',
    'stop' => 'Detener',
    'listening' => 'Escuchando…',
    'thinking' => 'Comprobando…',
    'clear' => 'Borrar',
    'read_aloud' => 'Leer las respuestas en voz alta',
    'hands_free' => 'Manos libres: volver a escuchar después de cada respuesta',
    'checked' => 'Consultado: {tools}',
    'open_ticket' => 'Abrir {number}',
    'no_speech' => 'Este navegador no puede convertir la voz en texto; escriba en su lugar. Chrome, Edge y Safari sí pueden.',
    'speech_note' => 'Su navegador convierte lo que dice en texto. En Chrome y Edge el sonido se envía a Google o Microsoft para ello; FreeITSM no guarda nada de lo que dice.',
    'mic_blocked' => 'El navegador no tiene permiso para usar el micrófono. Permítalo en la barra de direcciones y vuelva a intentarlo.',
    'error' => 'Algo ha fallado. Inténtelo de nuevo.',
    'not_on' => 'Conversar no está activado para usted. Un administrador lo activa en Sistema -> Conversar.',
    'call' => 'Llamar',
    'hang_up' => 'Colgar',
    'call_hint' => 'Pulse el teléfono para iniciar una conversación en directo - y luego simplemente hable. Puede interrumpirla.',
    'call_connecting' => 'Conectando…',
    'call_on' => 'Conectado - simplemente hable. Pulse el teléfono de nuevo para colgar.',
    'call_checking' => 'Consultándolo…',
    'call_dropped' => 'La llamada ha terminado.',
    'call_limit' => 'Los minutos en directo de hoy se han agotado - la llamada ha terminado. Escribir sigue funcionando.',
    'live_note' => 'Voz en directo: mientras haya una llamada abierta, el sonido de la conversación va a OpenAI. FreeITSM no guarda ninguna grabación ni transcripción.',
    'example1' => '¿Qué hay en mi cola?',
    'example2' => '¿Hay algo a punto de incumplir el SLA?',
    'example3' => '¿Qué espera mi aprobación?',
    'example4' => '¿Qué proyectos van mal?',
    'tool' => [
        'my_tickets' => 'sus tickets',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'el ticket',
        'my_approvals' => 'sus aprobaciones',
        'open_incidents' => 'incidencias abiertas',
        'ticket_spike' => 'volumen de tickets',
        'related_tickets' => 'tickets relacionados',
        'on_call' => 'quién está de guardia',
        'service_status' => 'estado de los servicios',
        'recent_changes' => 'cambios recientes',
        'asset_lookup' => 'activos',
        'impact_of' => 'la CMDB',
        'known_errors' => 'errores conocidos',
        'supplier_contact' => 'proveedores',
        'morning_checks' => 'comprobaciones matutinas',
        'search_knowledge' => 'Conocimiento',
        'read_article' => 'el artículo',
        'list_projects' => 'proyectos',
        'project_overview' => 'el proyecto',
        'project_raid' => 'el registro RAID',
        'project_budget' => 'el presupuesto',
        'project_tasks' => 'tareas del proyecto',
        'project_dates' => 'fechas del proyecto',
    ],
];
