<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Limiares de alerta (dias antes do vencimento)
    |--------------------------------------------------------------------------
    |
    | Ultimo degrau da cascata `obrigacao->alertas_dias ?? regra->alertas_dias ??
    | este padrao`. Fica aqui, e nao como DEFAULT de coluna, porque mudar o
    | padrao nao pode exigir migration nem backfill das linhas antigas.
    | Ver ObrigacaoSocietaria::alertasEfetivos() e RegraSocietaria::alertasEfetivos().
    |
    */

    'alertas_padrao' => [90, 60, 30, 15, 5],

    /*
    |--------------------------------------------------------------------------
    | Horizonte do motor de obrigacoes (meses)
    |--------------------------------------------------------------------------
    |
    | Quantos meses para a frente `ObrigacaoGeradorService` gera competencias
    | quando a regra da sociedade nao diz outra coisa (`horizonte_meses`).
    |
    */

    'horizonte_padrao' => 12,

    /*
    |--------------------------------------------------------------------------
    | Templates de checklist por tipo de obrigacao
    |--------------------------------------------------------------------------
    |
    | Aplicados na criacao da obrigacao (manual ou pelo motor) e copiados para
    | `obrigacao_checklist_itens` na ordem em que aparecem aqui. A partir dai a
    | lista pertence a obrigacao: mudar este arquivo NAO mexe em checklist ja
    | criado -- o que ja estava em andamento nao pode mudar de regra no meio.
    |
    | Cada descricao cabe em `descricao` (string 200). `personalizada` nasce
    | vazia de proposito: quem cria uma obrigacao livre define os proprios passos.
    |
    */

    'checklists' => [

        'aprovacao_contas' => [
            'Receber as demonstracoes financeiras do contador',
            'Receber o balanco patrimonial do exercicio',
            'Revisar os documentos contabeis',
            'Gerar a minuta da ata de aprovacao de contas',
            'Aprovar as contas pelos socios',
            'Colher as assinaturas da ata',
            'Arquivar/registrar a ata na junta comercial',
            'Anexar o documento final registrado a obrigacao',
        ],

        'ago_reuniao_socios' => [
            'Convocar os socios no prazo do contrato social',
            'Preparar a pauta e os documentos de apoio',
            'Realizar a reuniao e lavrar a ata',
            'Colher as assinaturas e arquivar a ata',
        ],

        'assembleia' => [
            'Publicar/enviar o edital de convocacao',
            'Preparar a pauta e os documentos de apoio',
            'Realizar a assembleia e lavrar a ata',
            'Registrar a ata no orgao competente',
        ],

        'reuniao_conselho' => [
            'Convocar os conselheiros e enviar a pauta',
            'Realizar a reuniao do conselho',
            'Lavrar e arquivar a ata da reuniao',
        ],

        'renovacao_mandato' => [
            'Conferir a data de termino do mandato vigente',
            'Deliberar a reconducao ou a nova nomeacao',
            'Lavrar o ato de nomeacao/reconducao',
            'Registrar o ato e atualizar a administracao',
        ],

        'integralizacao_capital' => [
            'Conferir o saldo de capital a integralizar',
            'Receber os valores ou bens dos socios',
            'Formalizar a integralizacao em ato societario',
            'Atualizar o capital integralizado da sociedade',
        ],

        'arquivamento_ato' => [
            'Conferir as assinaturas do ato',
            'Protocolar o ato no orgao de registro',
            'Acompanhar a exigencia/deferimento do protocolo',
            'Anexar a via registrada ao ato',
        ],

        'demonstracoes_financeiras' => [
            'Solicitar as demonstracoes ao contador',
            'Revisar balanco e demonstracao de resultado',
            'Aprovar internamente as demonstracoes',
        ],

        'personalizada' => [],

    ],

];
