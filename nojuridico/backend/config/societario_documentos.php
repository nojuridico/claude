<?php

/*
|--------------------------------------------------------------------------
| Catalogo de documentos societarios (§16.2 da spec da fatia C)
|--------------------------------------------------------------------------
|
| Uma fonte so para os documentos que a geracao com IA sabe produzir. C1
| ("Nova Alteracao com IA") e C4 ("Gerar documentos" a partir da obrigacao)
| leem daqui -- acrescentar um tipo novo de documento e acrescentar uma
| entrada NESTE arquivo, sem tocar em servico de IA nem em controller.
|
| Cada entrada tem:
|
|   rotulo             Como o documento se chama na tela, em pt-BR.
|   tipo_ato           Uma constante de AtoSocietario::TIPOS -- e o tipo com
|                      que o ato nasce quando a geracao e aprovada. Apontar
|                      para um valor que nao existe la e um bug que so
|                      apareceria na hora de gerar; ha teste guardando isso
|                      (ContextoSocietarioTest).
|   campos_deliberacao O que a IA NAO pode inventar: os dados da deliberacao
|                      em si (resultado da votacao, destinacao do lucro,
|                      valores, datas). Sociedade, socios, capital e
|                      administracao NAO entram aqui -- eles vem prontos do
|                      ContextoSocietarioService. Cada campo tem `nome`,
|                      `rotulo`, `tipo` e `obrigatorio`; `selecao` traz
|                      tambem `opcoes`. Os tipos validos estao em
|                      ContextoSocietarioService::TIPOS_DE_CAMPO.
|   prompt_base        A instrucao especifica deste documento. Nao repete as
|                      regras gerais (nao inventar dado, preservar clausulas
|                      nao alteradas, devolver JSON) -- essas pertencem ao
|                      servico de geracao, que e quem monta o prompt final.
|
| ## Por que 12 entradas para os "11 tipos" do §16.2
|
| A frase da spec lista "aumento e reducao de capital" como UM item. Sao dois
| documentos diferentes, com deliberacoes diferentes e -- o que decide -- duas
| constantes diferentes em AtoSocietario (`aumento_capital` e
| `reducao_capital`). Como cada entrada aponta para exatamente um `tipo_ato`,
| fundi-las obrigaria a escolher uma constante errada para metade dos casos.
| Ficaram separadas: 11 itens da spec, 12 entradas.
|
| Mais de uma entrada PODE compartilhar o mesmo `tipo_ato` -- o catalogo e mais
| fino que a lista de tipos de ato. `contrato_consolidado` e uma alteracao
| contratual consolidada; `termo_posse` e `carta_renuncia` sao os dois lados da
| movimentacao de administrador. Ver as preocupacoes no relatorio da tarefa.
|
*/

return [

    'alteracao_contratual' => [
        'rotulo' => 'Alteração contratual',
        'tipo_ato' => 'alteracao_contratual',
        'campos_deliberacao' => [
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'local_deliberacao', 'rotulo' => 'Local da deliberação', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'consolidar', 'rotulo' => 'Consolidar o contrato social ao final', 'tipo' => 'booleano', 'obrigatorio' => false],
            ['nome' => 'observacoes', 'rotulo' => 'Observações da deliberação', 'tipo' => 'texto_longo', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija uma ALTERAÇÃO CONTRATUAL da sociedade. Altere apenas as cláusulas '
            .'atingidas pela instrução e reproduza integralmente, com a mesma redação e a mesma '
            .'numeração, todas as demais disposições do contrato vigente. Abra com o preâmbulo '
            .'qualificando a sociedade e todos os sócios, siga com as cláusulas alteradas na ordem '
            .'do contrato e encerre com o fecho de assinaturas. Se a consolidação foi pedida, '
            .'acrescente ao final o contrato social consolidado completo.',
    ],

    'contrato_consolidado' => [
        'rotulo' => 'Contrato social consolidado',
        'tipo_ato' => 'alteracao_contratual',
        'campos_deliberacao' => [
            ['nome' => 'data_consolidacao', 'rotulo' => 'Data da consolidação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'local_assinatura', 'rotulo' => 'Local de assinatura', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'observacoes', 'rotulo' => 'Observações', 'tipo' => 'texto_longo', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija o CONTRATO SOCIAL CONSOLIDADO da sociedade: um texto único e '
            .'autossuficiente, com a redação atual de todas as cláusulas em vigor, numeradas de '
            .'forma contínua. Não descreva alterações nem cite atos anteriores no corpo das '
            .'cláusulas; o consolidado retrata a sociedade como ela é hoje. Preserve as cláusulas '
            .'vigentes que a base traz e não crie disposições novas.',
    ],

    'ata_reuniao_socios' => [
        'rotulo' => 'Ata de reunião de sócios',
        'tipo_ato' => 'ata_reuniao',
        'campos_deliberacao' => [
            ['nome' => 'data_reuniao', 'rotulo' => 'Data da reunião', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'hora_reuniao', 'rotulo' => 'Hora de instalação', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'local_reuniao', 'rotulo' => 'Local da reunião', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'ordem_do_dia', 'rotulo' => 'Ordem do dia', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'deliberacoes', 'rotulo' => 'Deliberações tomadas', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'presidente_mesa', 'rotulo' => 'Presidente da mesa', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'secretario_mesa', 'rotulo' => 'Secretário da mesa', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'quorum_presente', 'rotulo' => 'Quórum presente (% do capital)', 'tipo' => 'percentual', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a ATA DE REUNIÃO DE SÓCIOS. Estrutura: data, hora e local; '
            .'convocação e presença (com o percentual do capital representado); composição da mesa; '
            .'ordem do dia; deliberações, uma a uma, com o resultado da votação de cada uma; '
            .'encerramento e assinaturas. Registre apenas o que foi deliberado — a ata narra a '
            .'reunião, não altera o contrato social.',
    ],

    'ata_assembleia' => [
        'rotulo' => 'Ata de assembleia',
        'tipo_ato' => 'assembleia',
        'campos_deliberacao' => [
            ['nome' => 'data_assembleia', 'rotulo' => 'Data da assembleia', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'hora_assembleia', 'rotulo' => 'Hora de instalação', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'local_assembleia', 'rotulo' => 'Local da assembleia', 'tipo' => 'texto', 'obrigatorio' => true],
            [
                'nome' => 'especie',
                'rotulo' => 'Espécie da assembleia',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'ordinaria' => 'Ordinária',
                    'extraordinaria' => 'Extraordinária',
                    'ordinaria_e_extraordinaria' => 'Ordinária e extraordinária',
                ],
            ],
            ['nome' => 'convocacao', 'rotulo' => 'Forma de convocação', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'ordem_do_dia', 'rotulo' => 'Ordem do dia', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'deliberacoes', 'rotulo' => 'Deliberações tomadas', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'presidente_mesa', 'rotulo' => 'Presidente da mesa', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'secretario_mesa', 'rotulo' => 'Secretário da mesa', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'quorum_presente', 'rotulo' => 'Quórum presente (% do capital)', 'tipo' => 'percentual', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a ATA DE ASSEMBLEIA da sociedade, na espécie informada. '
            .'Estrutura: data, hora e local; convocação e publicações, quando houver; presença e '
            .'quórum de instalação; composição da mesa; ordem do dia; deliberações com o resultado '
            .'da votação de cada item, registrando votos contrários e abstenções quando informados; '
            .'encerramento, lavratura e assinaturas.',
    ],

    'aprovacao_contas' => [
        'rotulo' => 'Ata de aprovação de contas',
        'tipo_ato' => 'aprovacao_contas',
        'campos_deliberacao' => [
            ['nome' => 'exercicio_social', 'rotulo' => 'Exercício social apreciado', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'local_deliberacao', 'rotulo' => 'Local da deliberação', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'resultado_exercicio', 'rotulo' => 'Resultado do exercício (lucro ou prejuízo)', 'tipo' => 'moeda', 'obrigatorio' => true],
            [
                'nome' => 'resultado_votacao',
                'rotulo' => 'Resultado da votação',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'aprovadas' => 'Contas aprovadas',
                    'aprovadas_com_ressalvas' => 'Contas aprovadas com ressalvas',
                    'rejeitadas' => 'Contas rejeitadas',
                ],
            ],
            ['nome' => 'ressalvas', 'rotulo' => 'Ressalvas e votos contrários', 'tipo' => 'texto_longo', 'obrigatorio' => false],
            ['nome' => 'destinacao_resultado', 'rotulo' => 'Destinação do resultado', 'tipo' => 'texto_longo', 'obrigatorio' => true],
        ],
        'prompt_base' => 'Redija a ATA DE APROVAÇÃO DE CONTAS do exercício informado. Registre a '
            .'apreciação das demonstrações financeiras e do balanço patrimonial, o resultado do '
            .'exercício, a deliberação sobre as contas da administração com o resultado da votação '
            .'(incluindo ressalvas, votos contrários e abstenções quando informados) e a destinação '
            .'do resultado. Não afirme que as contas foram aprovadas se o resultado informado disser '
            .'outra coisa.',
    ],

    'distribuicao_lucros' => [
        'rotulo' => 'Ata de distribuição de lucros',
        'tipo_ato' => 'distribuicao_lucros',
        'campos_deliberacao' => [
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'exercicio_referencia', 'rotulo' => 'Exercício ou período de referência', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'valor_total', 'rotulo' => 'Valor total a distribuir', 'tipo' => 'moeda', 'obrigatorio' => true],
            [
                'nome' => 'criterio_rateio',
                'rotulo' => 'Critério de rateio',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'proporcional' => 'Proporcional à participação de cada sócio',
                    'desproporcional' => 'Desproporcional (valores informados por sócio)',
                ],
            ],
            ['nome' => 'rateio_por_socio', 'rotulo' => 'Valores por sócio (se desproporcional)', 'tipo' => 'texto_longo', 'obrigatorio' => false],
            ['nome' => 'forma_pagamento', 'rotulo' => 'Forma e prazo de pagamento', 'tipo' => 'texto', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a ATA DE DISTRIBUIÇÃO DE LUCROS. Registre o período de referência, '
            .'o valor total deliberado, o critério de rateio e o valor cabível a cada sócio, além da '
            .'forma e do prazo de pagamento. No rateio proporcional, calcule o valor de cada sócio '
            .'pelo percentual vigente do quadro societário fornecido; no desproporcional, use '
            .'exatamente os valores informados e não os redistribua.',
    ],

    'aumento_capital' => [
        'rotulo' => 'Aumento de capital social',
        'tipo_ato' => 'aumento_capital',
        'campos_deliberacao' => [
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'valor_aumento', 'rotulo' => 'Valor do aumento', 'tipo' => 'moeda', 'obrigatorio' => true],
            ['nome' => 'capital_final', 'rotulo' => 'Capital social após o aumento', 'tipo' => 'moeda', 'obrigatorio' => true],
            [
                'nome' => 'forma_integralizacao',
                'rotulo' => 'Forma de integralização',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'dinheiro' => 'Em moeda corrente',
                    'bens' => 'Em bens',
                    'creditos' => 'Em créditos contra a sociedade',
                    'lucros_ou_reservas' => 'Com lucros ou reservas',
                ],
            ],
            ['nome' => 'subscricao_por_socio', 'rotulo' => 'Subscrição por sócio', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'prazo_integralizacao', 'rotulo' => 'Prazo de integralização', 'tipo' => 'texto', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a alteração contratual de AUMENTO DO CAPITAL SOCIAL. Indique o '
            .'capital anterior, o valor do aumento, o capital final, a forma de integralização e a '
            .'subscrição de cada sócio, com a nova quantidade de quotas e o novo percentual de cada '
            .'um. Reescreva a cláusula do capital social por inteiro e mantenha as demais cláusulas '
            .'inalteradas. O quadro societário resultante deve fechar em 100%.',
    ],

    'reducao_capital' => [
        'rotulo' => 'Redução de capital social',
        'tipo_ato' => 'reducao_capital',
        'campos_deliberacao' => [
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'valor_reducao', 'rotulo' => 'Valor da redução', 'tipo' => 'moeda', 'obrigatorio' => true],
            ['nome' => 'capital_final', 'rotulo' => 'Capital social após a redução', 'tipo' => 'moeda', 'obrigatorio' => true],
            [
                'nome' => 'motivo',
                'rotulo' => 'Motivo da redução',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'perdas_irreparaveis' => 'Perdas irreparáveis',
                    'excessivo' => 'Capital excessivo em relação ao objeto',
                ],
            ],
            ['nome' => 'reducao_por_socio', 'rotulo' => 'Redução por sócio', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'forma_restituicao', 'rotulo' => 'Forma de restituição aos sócios', 'tipo' => 'texto_longo', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a alteração contratual de REDUÇÃO DO CAPITAL SOCIAL. Indique o '
            .'capital anterior, o valor e o motivo da redução, o capital final e como a redução '
            .'atinge cada sócio, com a nova quantidade de quotas e o novo percentual de cada um. '
            .'Quando o motivo for capital excessivo, registre a restituição aos sócios e a ressalva '
            .'sobre a oposição de credores quirografários. Reescreva a cláusula do capital social '
            .'por inteiro e mantenha as demais inalteradas.',
    ],

    'cessao_quotas' => [
        'rotulo' => 'Cessão de quotas',
        'tipo_ato' => 'cessao_quotas',
        'campos_deliberacao' => [
            ['nome' => 'data_cessao', 'rotulo' => 'Data da cessão', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'cedente', 'rotulo' => 'Cedente', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'cessionario', 'rotulo' => 'Cessionário', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'quantidade_quotas', 'rotulo' => 'Quantidade de quotas cedidas', 'tipo' => 'numero', 'obrigatorio' => true],
            ['nome' => 'percentual_cedido', 'rotulo' => 'Percentual cedido', 'tipo' => 'percentual', 'obrigatorio' => true],
            ['nome' => 'valor_cessao', 'rotulo' => 'Valor da cessão', 'tipo' => 'moeda', 'obrigatorio' => false],
            ['nome' => 'forma_pagamento', 'rotulo' => 'Forma e prazo de pagamento', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'anuencia_conjuge', 'rotulo' => 'Há anuência de cônjuge a registrar', 'tipo' => 'booleano', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a alteração contratual de CESSÃO E TRANSFERÊNCIA DE QUOTAS. '
            .'Qualifique cedente e cessionário, registre a quantidade de quotas cedidas, o preço e a '
            .'forma de pagamento, a anuência dos demais sócios e — quando houver — a do cônjuge do '
            .'cedente. Registre a quitação recíproca e a assunção das obrigações pelo cessionário, e '
            .'reescreva a cláusula do capital social com o quadro societário resultante, que deve '
            .'fechar em 100%.',
    ],

    'nomeacao_destituicao' => [
        'rotulo' => 'Nomeação ou destituição de administrador',
        'tipo_ato' => 'nomeacao_destituicao',
        'campos_deliberacao' => [
            ['nome' => 'data_deliberacao', 'rotulo' => 'Data da deliberação', 'tipo' => 'data', 'obrigatorio' => true],
            [
                'nome' => 'operacao',
                'rotulo' => 'Operação',
                'tipo' => 'selecao',
                'obrigatorio' => true,
                'opcoes' => [
                    'nomeacao' => 'Nomeação',
                    'destituicao' => 'Destituição',
                    'nomeacao_e_destituicao' => 'Nomeação e destituição',
                ],
            ],
            ['nome' => 'nomeados', 'rotulo' => 'Nomeados (nome, qualificação e cargo)', 'tipo' => 'texto_longo', 'obrigatorio' => false],
            ['nome' => 'destituidos', 'rotulo' => 'Destituídos (nome e cargo)', 'tipo' => 'texto_longo', 'obrigatorio' => false],
            ['nome' => 'prazo_mandato', 'rotulo' => 'Prazo do mandato', 'tipo' => 'texto', 'obrigatorio' => false],
            [
                'nome' => 'forma_representacao',
                'rotulo' => 'Forma de representação',
                'tipo' => 'selecao',
                'obrigatorio' => false,
                'opcoes' => [
                    'isolada' => 'Isolada',
                    'conjunta' => 'Conjunta',
                    'conjunta_com_procurador' => 'Conjunta com procurador',
                    'outra' => 'Outra',
                ],
            ],
        ],
        'prompt_base' => 'Redija o documento de NOMEAÇÃO E/OU DESTITUIÇÃO DE ADMINISTRADOR. '
            .'Qualifique cada pessoa nomeada, indique o cargo, o prazo do mandato e a forma de '
            .'representação da sociedade; para as destituições, registre a data de efeito e a '
            .'quitação de contas quando cabível. Inclua a declaração de desimpedimento dos nomeados '
            .'e reescreva a cláusula da administração com a composição resultante.',
    ],

    'termo_posse' => [
        'rotulo' => 'Termo de posse',
        'tipo_ato' => 'nomeacao_destituicao',
        'campos_deliberacao' => [
            ['nome' => 'data_posse', 'rotulo' => 'Data da posse', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'empossado', 'rotulo' => 'Empossado (nome e qualificação)', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'cargo', 'rotulo' => 'Cargo', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'ato_de_nomeacao', 'rotulo' => 'Ato que o nomeou', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'prazo_mandato', 'rotulo' => 'Prazo do mandato', 'tipo' => 'texto', 'obrigatorio' => false],
            ['nome' => 'declaracao_desimpedimento', 'rotulo' => 'Incluir declaração de desimpedimento', 'tipo' => 'booleano', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija o TERMO DE POSSE do administrador. Identifique a sociedade e o '
            .'empossado, cite o ato que o nomeou, o cargo, o prazo do mandato e a data em que a '
            .'posse é tomada. Inclua a declaração de desimpedimento (de que não está condenado a '
            .'pena que vede o acesso a cargo de administração) quando pedida, e encerre com a '
            .'assinatura do empossado.',
    ],

    'carta_renuncia' => [
        'rotulo' => 'Carta de renúncia',
        'tipo_ato' => 'nomeacao_destituicao',
        'campos_deliberacao' => [
            ['nome' => 'data_renuncia', 'rotulo' => 'Data da carta', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'renunciante', 'rotulo' => 'Renunciante (nome e qualificação)', 'tipo' => 'texto_longo', 'obrigatorio' => true],
            ['nome' => 'cargo', 'rotulo' => 'Cargo do qual renuncia', 'tipo' => 'texto', 'obrigatorio' => true],
            ['nome' => 'data_efeito', 'rotulo' => 'Data de efeito da renúncia', 'tipo' => 'data', 'obrigatorio' => true],
            ['nome' => 'motivo', 'rotulo' => 'Motivo declarado', 'tipo' => 'texto_longo', 'obrigatorio' => false],
        ],
        'prompt_base' => 'Redija a CARTA DE RENÚNCIA ao cargo de administrador, endereçada à '
            .'sociedade e aos demais sócios. Identifique o renunciante e o cargo, declare a renúncia '
            .'e a data em que ela passa a produzir efeitos, peça o arquivamento no órgão de registro '
            .'e registre a colocação à disposição para a prestação de contas do período. Só informe '
            .'motivo se ele tiver sido declarado.',
    ],

];
