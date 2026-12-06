<?php
/**
 * FreeITSM — talk strings (pt-BR).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pt-BR
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Conversa',
    'button' => 'Conversa - pergunte ao FreeITSM',
    'intro' => 'Pergunte sobre qualquer coisa de que você cuida - sua fila, o que está prestes a violar o SLA, um ticket, o que aguarda sua aprovação, projetos, mudanças, quem está de plantão. Fale ou digite.',
    'readonly' => 'A Conversa só pode ler - não pode alterar nada. As respostas vêm do que você pode ver no FreeITSM.',
    'greeting' => 'Olá, {name} - o que você gostaria de saber?',
    'placeholder' => 'Faça uma pergunta…',
    'send' => 'Enviar',
    'speak' => 'Falar',
    'stop' => 'Parar',
    'listening' => 'Ouvindo…',
    'thinking' => 'Verificando…',
    'clear' => 'Limpar',
    'read_aloud' => 'Ler as respostas em voz alta',
    'hands_free' => 'Mãos livres: ouvir de novo após cada resposta',
    'checked' => 'Verificado: {tools}',
    'open_ticket' => 'Abrir {number}',
    'no_speech' => 'Este navegador não consegue transformar fala em texto - digite. Chrome, Edge e Safari conseguem.',
    'speech_note' => 'Seu navegador transforma o que você diz em texto. No Chrome e no Edge, o som é enviado ao Google ou à Microsoft para isso; nada do que você diz é guardado pelo FreeITSM.',
    'mic_blocked' => 'O navegador não tem permissão para usar o microfone. Permita na barra de endereços e tente de novo.',
    'error' => 'Algo deu errado - tente de novo.',
    'not_on' => 'A Conversa não está ligada para você. Um administrador a liga em Sistema -> Conversa.',
    'call' => 'Ligar',
    'hang_up' => 'Desligar',
    'call_hint' => 'Toque no telefone para iniciar um diálogo ao vivo - depois é só falar. Você pode interromper.',
    'call_connecting' => 'Conectando…',
    'call_on' => 'Conectado - é só falar. Toque no telefone de novo para desligar.',
    'call_checking' => 'Buscando isso…',
    'call_dropped' => 'A chamada terminou.',
    'call_limit' => 'Os minutos ao vivo de hoje acabaram - a chamada foi encerrada. Digitar continua funcionando.',
    'live_note' => 'Voz ao vivo: enquanto uma chamada estiver aberta, o som do diálogo vai para a OpenAI. O FreeITSM não guarda gravação nem transcrição.',
    'example1' => 'O que está na minha fila?',
    'example2' => 'Algo está prestes a violar o SLA?',
    'example3' => 'O que está aguardando minha aprovação?',
    'example4' => 'Quais projetos estão fora do rumo?',
    'tool' => [
        'my_tickets' => 'seus tickets',
        'sla_watch' => 'SLAs',
        'ticket_summary' => 'o ticket',
        'my_approvals' => 'suas aprovações',
        'open_incidents' => 'incidentes abertos',
        'ticket_spike' => 'volumes de tickets',
        'related_tickets' => 'tickets relacionados',
        'on_call' => 'quem está de plantão',
        'service_status' => 'status dos serviços',
        'recent_changes' => 'mudanças recentes',
        'asset_lookup' => 'ativos',
        'impact_of' => 'a CMDB',
        'known_errors' => 'erros conhecidos',
        'supplier_contact' => 'fornecedores',
        'morning_checks' => 'verificações matinais',
        'search_knowledge' => 'Conhecimento',
        'read_article' => 'o artigo',
        'list_projects' => 'projetos',
        'project_overview' => 'o projeto',
        'project_raid' => 'o registro RAID',
        'project_budget' => 'o orçamento',
        'project_tasks' => 'tarefas do projeto',
        'project_dates' => 'datas do projeto',
    ],
];
