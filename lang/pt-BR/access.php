<?php
/**
 * FreeITSM — access strings (pt-BR).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php pt-BR
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Acesso',
    'nav' => [
        'services' => 'Serviços',
        'help' => 'Ajuda',
    ],
    'service' => [
        'back' => 'Todos os serviços',
        'edit' => 'Editar',
        'tab_members' => 'Membros',
        'tab_changes' => 'Alterações',
        'tab_history' => 'Quem tinha antes',
        'tab_details' => 'Detalhes',
        'new_title' => 'Novo serviço de acesso',
        'search_members' => 'Pesquisar membros',
        'filter_state' => 'Mostrar',
        'state_all' => 'Todos',
        'state_active' => 'Tem acesso',
        'state_pending' => 'Sendo adicionado ou removido',
        'state_failed' => 'Falhou',
        'no_match' => 'Ninguém corresponde à pesquisa.',
        'no_history' => 'Ainda ninguém teve este acesso e o perdeu.',
        'not_found' => 'Este serviço de acesso não existe ou você não pode vê-lo.',
    ],
    'help' => [
        'guide' => 'Guia',
        'hero_heading' => 'Acesso',
        'hero_sub' => 'Quem tem acesso a quê - os serviços de acesso que as pessoas podem receber, seus responsáveis, os grupos do diretório por trás deles e um registro de cada alteração.',
        'overview' => [
            'nav' => 'Visão geral',
            'title' => 'Para que serve o módulo Acesso',
            'intro' => 'Um só lugar para o acesso que as pessoas têm, quem decide sobre ele e como ele mudou.',
            'p1' => 'Um **serviço de acesso** é algo a que as pessoas podem ter acesso - "Pasta do Financeiro", "SAP - somente leitura", "Acesso remoto" - com um **responsável**, um **substituto** opcional e os **grupos** do diretório cujos membros têm esse acesso.',
            'p2' => 'O FreeITSM mantém o registro: quem tem cada serviço, desde quando, por quê, e cada alteração que fez ou tentou fazer. Aprovar uma solicitação do catálogo que concede um serviço adiciona a pessoa aos grupos dele - no Entra ID, no Active Directory, por um workflow ou como uma tarefa feita manualmente.',
        ],
        'moved' => [
            'nav' => 'Saiu de Formulários',
            'title' => 'Movido para cá de Formulários -> Configurações',
            'intro' => 'Os serviços de acesso eram uma aba em Formulários -> Configurações. Nada se perdeu na mudança.',
            'p1' => 'Os serviços, seus membros, seu histórico e cada alteração estão exatamente como estavam: o módulo Acesso lê os mesmos registros. Links e favoritos antigos para a aba de configurações de Formulários redirecionam para cá.',
            'p2' => 'Os itens do catálogo continuam dizendo qual serviço concedem, no designer de formulários, como antes. Quem já podia gerenciar serviços de acesso continua podendo: a função dessa pessoa recebeu a permissão Acesso quando a Verificação do banco de dados foi executada.',
        ],
        'services' => [
            'nav' => 'Configurar um serviço',
            'title' => 'Configurar um serviço',
            'intro' => 'Primeiro os serviços, depois os itens do catálogo que os concedem.',
            'p1' => '**Novo** abre o editor: nome e descrição, o **responsável** (uma pessoa ou uma equipe) e um **substituto** opcional, e um ou mais **grupos**. Uma pessoa só tem o serviço quando está em todos os grupos listados.',
            'p2' => 'Cada grupo diz como é alterado: **Entra ID** ou **Active Directory** (o próprio FreeITSM altera o grupo, depois que um administrador ativa a gravação no diretório), **Workflow** (outro sistema faz a alteração e informa o resultado) ou **Manualmente** (uma tarefa para sua equipe).',
            'p3' => '**Abrir mão do acesso** define o que acontece quando alguém pede para sair pelo portal: na hora, com aprovação do responsável ou pelas etapas próprias de um item do catálogo. **Manter pelo menos** impede que um serviço fique com membros de menos.',
            'p4' => 'Para que uma solicitação conceda um serviço, abra o item do catálogo no designer de formulários e escolha o serviço em **Conceder acesso a**. O responsável pode ser uma das etapas de aprovação do item.',
        ],
        'members' => [
            'nav' => 'A página de um serviço',
            'title' => 'A página de um serviço: membros, alterações e histórico',
            'intro' => 'Clique no nome de um serviço, no ícone de pessoas ou no número de membros.',
            'p1' => 'Cada serviço tem sua própria página: o responsável e o substituto, os grupos e os itens do catálogo que o concedem e, em seguida, abas. **Membros** lista quem tem o serviço, desde quando e por quê - pesquise na lista ou mostre apenas quem está sendo adicionado ou removido, ou cuja alteração falhou. **Adicionar** dá acesso a alguém na hora; **Remover** pergunta o motivo e tira a pessoa de todos os grupos.',
            'p2' => '**Alterações** lista cada alteração que o FreeITSM fez ou tentou, com o que aconteceu. Uma alteração que falhou pode ser tentada de novo, marcada como feita de outra forma ou cancelada. **Quem tinha antes** guarda os membros anteriores para sempre. **Editar** e **Excluir** ficam no topo da página.',
            'p3' => 'Uma falha nunca passa em silêncio: ela aparece nas alterações do serviço, no sino de todos que gerenciam serviços de acesso e no Watchtower. O sino e o Watchtower abrem a página do serviço.',
        ],
        'directory' => [
            'nav' => 'Comparado com o diretório',
            'title' => 'Comparado com o diretório',
            'intro' => 'Após cada importação do Entra ID.',
            'p1' => 'Cada serviço cujos grupos vêm do Entra ID é comparado com o diretório: alguém no grupo que o FreeITSM não adicionou aparece como **Encontrado no diretório**; alguém registrado pelo FreeITSM que não está mais no grupo aparece como **Removido no diretório**.',
            'p2' => 'Grupos alterados por um workflow ou manualmente não podem ser comparados, então para eles o registro do FreeITSM é tudo o que existe.',
        ],
        'portal' => [
            'nav' => 'No portal',
            'title' => 'No portal: Meus acessos e Meus serviços',
            'intro' => 'As pessoas gerenciam o próprio acesso, e os responsáveis os seus serviços, sem conta de analista.',
            'p1' => '**Meus acessos** mostra o que a pessoa recebeu e permite que ela abra mão do acesso da forma que o serviço define.',
            'p2' => '**Meus serviços** permite que um responsável, substituto ou membro da equipe responsável veja os membros de cada serviço, aprove ou rejeite solicitações que aguardam por ele e adicione ou remova pessoas.',
        ],
        'permissions' => [
            'nav' => 'Quem pode fazer o quê',
            'title' => 'Quem pode fazer o quê',
            'intro' => 'Duas coisas decidem.',
            'p1' => '**O módulo Acesso** (Sistema -> Módulos) permite que um analista o abra. **Gerenciar serviços de acesso e quem os tem** (Sistema -> Funções, em Acesso) permite ver e alterar serviços e seus membros - mostra quem tem acesso a quê, por isso é uma permissão própria.',
            'p2' => 'Escolher um serviço para um item do catálogo faz parte de criar um formulário, no módulo Formulários.',
        ],
        'next' => [
            'nav' => 'Em breve',
            'title' => 'Em breve: revisões de acesso',
            'intro' => 'De tempos em tempos, cada responsável confirma quem ainda precisa de acesso.',
            'p1' => 'As revisões de acesso vão pedir ao responsável de cada serviço, segundo uma agenda, que mantenha ou remova cada pessoa - com um registro permanente para auditores e remoções feitas pelo caminho normal.',
        ],
    ],
];
