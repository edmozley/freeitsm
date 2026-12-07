<?php
/**
 * FreeITSM — search strings (pt-BR).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pt-BR
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Pesquisar',
    'heading' => 'Pesquisar em tudo',
    'placeholder' => 'Pesquisar tickets, tarefas, mudanças, conhecimento…',
    'search' => 'Pesquisar',
    'hint' => 'in: after: before: company: · Ctrl-K funciona em qualquer lugar',
    'hint_single' => 'in: after: before: · Ctrl-K funciona em qualquer lugar',
    'help' => 'Ajuda',
    'all' => 'Tudo ({n})',
    'all_groups' => 'Tudo',
    'group_count' => '{group} ({n})',
    'see_all' => 'Ver tudo ({n})',
    'more' => 'Mais',
    'after_chip' => 'Depois de {date}',
    'before_chip' => 'Antes de {date}',
    'company_chip' => 'Empresa',
    'after_pick' => 'Depois',
    'before_pick' => 'Antes',
    'company_named' => 'Empresa: {name}',
    'remove' => 'Remover',
    'groups' => [
        'tickets' => 'Tickets',
        'tasks' => 'Tarefas',
        'changes' => 'Mudanças',
        'problems' => 'Problemas',
        'contracts' => 'Contratos',
        'projects' => 'Projetos',
        'knowledge' => 'Conhecimento',
        'documents' => 'Documentos',
    ],
    'created' => 'Criado em {date}',
    'internal_note' => 'Nota interna',
    'searching' => 'Pesquisando…',
    'none' => 'Nada encontrado. Tente menos palavras ou palavras diferentes, ou remova um filtro.',
    'type_something' => 'Digite algo para pesquisar.',
    'not_ready' => 'O índice de pesquisa ainda não está disponível. Peça a um administrador para verificar Sistema → Pesquisar.',
    'not_ready_admin' => 'O índice de pesquisa ainda não está disponível. Execute a Verificação do Banco de Dados e depois reconstrua-o em Sistema → Pesquisar.',
    'rebuild_needed' => 'Tarefas, mudanças, problemas, contratos e projetos criados antes de a pesquisa global ser ativada só são encontrados depois que o índice for reconstruído em Sistema → Pesquisar.',
    'too_short' => '"{words}" é curto demais para pesquisar. As palavras precisam de pelo menos {n} letras.',
    'no_usable_terms' => 'Adicione pelo menos uma palavra para pesquisar: filtros sozinhos não pesquisam.',
    'unknown_module' => '"{name}" não é algo em que você possa pesquisar; foi ignorado.',
    'bad_date' => '"{value}" não é uma data; use YYYY-MM-DD. Foi ignorado.',
    'company_not_found' => 'Nenhuma empresa à qual você tem acesso tem esse nome.',
    'failed' => 'Não foi possível fazer a pesquisa. Tente novamente.',
    'pick_group' => 'Pesquisar em…',
    'pick_company' => 'Empresa…',
    'pick_date' => 'Escolha uma data',
];
