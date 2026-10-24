<?php

/**
 * Catalogo canonico de permissoes.
 *
 * Fonte unica de verdade. A tabela `habilidades` e sincronizada com esta lista
 * por migration, e um teste garante que toda string checada no codigo esta
 * aqui.
 *
 * Por que isto existe: o codigo checava `partes.criar` enquanto o banco so
 * tinha `partes.cadastrar`. Como `temHabilidade()` compara por nome, a
 * permissao nunca podia ser concedida — a acao ficava negada para sempre a
 * quem nao fosse owner, enquanto a tela de grupos exibia a caixa marcada.
 * Eram 7 casos assim. O verbo oficial e `cadastrar`, que e o que ja esta nos
 * grupos reais dos clientes.
 */
return [

    // Acoes padrao de um modulo CRUD.
    'acoes_padrao' => ['visualizar', 'cadastrar', 'editar', 'excluir'],

    /**
     * modulo => ['label' => exibicao, 'acoes' => [...]]
     */
    'modulos' => [
        'arquivos' => ['label' => 'Documentos', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        // `usar` = gerar documento a partir do modelo. Separada de `editar`
        // para existir o perfil que produz documento sem poder alterar o
        // modelo de onde ele sai.
        'modelos' => ['label' => 'Modelos', 'acoes' => ['visualizar', 'usar', 'cadastrar', 'editar', 'excluir']],
        'partes' => ['label' => 'Partes', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'contratos' => ['label' => 'Contratos', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'procuracoes' => ['label' => 'Procurações', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'certidoes' => ['label' => 'Certidões', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        // Risco e dado DERIVADO: RiscoController so le (score, detalhes,
        // alertas). A escrita acontece pelo documento (arquivos.editar) ou
        // pela configuracao de alertas (configuracoes.editar) — nao ha acao
        // de criar ou excluir risco a que cadastrar/editar/excluir pudessem
        // corresponder. As linhas antigas seguem no banco, inofensivas.
        'riscos' => ['label' => 'Riscos', 'acoes' => ['visualizar']],
        'usuarios' => ['label' => 'Usuários', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'grupos' => ['label' => 'Grupos', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'ai_config' => ['label' => 'Configuração de IA', 'acoes' => ['visualizar', 'cadastrar', 'editar', 'excluir']],
        'configuracoes' => ['label' => 'Configurações da empresa', 'acoes' => ['editar']],
        // Separada de notificacoes.receber de proposito: da para querer o
        // aviso imediato de obrigacao sem querer o resumo diario, e vice-versa.
        'obrigacoes' => ['label' => 'Obrigações', 'acoes' => ['receber_aviso']],
        'notificacoes' => ['label' => 'Notificações', 'acoes' => ['receber']],
        // Notificacao extrajudicial: o modulo vendido chama `greensign` (o AR
        // digital que a transporta), por isso o prefixo esta mapeado em
        // PermissaoService::MAPA_MODULO_PLANO. Tres niveis, nao o CRUD padrao:
        // `visualizar` le (controle, dashboard, detalhes, downloads),
        // `editar` registra o que o destinatario respondeu (retorno,
        // cumprimento, anexos) e `gerenciar` mexe no que sai da empresa e no
        // que encerra o caso (enviar, reenviar, encerrar, atribuir
        // responsavel) — quem acompanha nao necessariamente dispara.
        'notificacoes_extrajudiciais' => ['label' => 'Notificações Extrajudiciais', 'acoes' => [
            'visualizar', 'editar', 'gerenciar',
        ]],
        // Alem do CRUD, quatro acoes proprias: `gerar_documentos` (minuta por
        // IA, fatia C), `aprovar_minutas` (transicao para
        // aguardando_assinatura), `validar_registros` (a acao que muda a
        // posicao societaria oficial -- por isso separada de `editar`) e
        // `gerenciar` (as REGRAS da sociedade, fatia B: quem mexe nelas decide
        // o que o motor vai cobrar de todo mundo, o que e mais do que editar
        // uma obrigacao).
        'societario' => ['label' => 'Societário', 'acoes' => [
            'visualizar', 'cadastrar', 'editar', 'excluir',
            'gerar_documentos', 'aprovar_minutas', 'validar_registros', 'gerenciar',
        ]],
    ],

    /**
     * Permissoes que existem no catalogo mas ainda nao sao checadas em lugar
     * nenhum. Sao caixas de selecao sem efeito. A Fase 4 da spec liga cada uma
     * ao seu controller; esta lista precisa encolher ate ficar vazia.
     *
     * O teste de coerencia falha se algo NOVO ficar decorativo sem entrar aqui
     * de proposito.
     */
    'ainda_nao_aplicadas' => [
        // A Fase 4 ligou ai_config.*, grupos.* e riscos.* aos seus controllers.
        // Se algo voltar a ficar decorativo, precisa entrar aqui de proposito —
        // o teste de coerencia falha caso contrario.
        //
        // Societario: o catalogo entrou na tarefa 1 (fundacao) para o modulo ja
        // nascer vendavel e com as habilidades no banco, antes dos controllers
        // que as checam existirem. A tarefa 2 (SociedadeController) ligou
        // visualizar/cadastrar/editar/excluir; a tarefa 4 ligou
        // `aprovar_minutas` (a transicao do ato para `aguardando_assinatura`);
        // a tarefa 5 ligou `validar_registros` (`POST atos/{id}/validar`); a
        // tarefa 3 da fatia C ligou `gerar_documentos`
        // (`GeracaoIaController` -- propor/aprovar/regenerar). Lista vazia:
        // nao ha mais habilidade decorativa do modulo.
    ],
];
