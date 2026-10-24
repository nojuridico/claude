<?php

return [
    /*
     * Quanto cada acao custa em creditos.
     *
     * Versionado em codigo, nao em banco: mudanca de preco e decisao de produto
     * que merece revisao e historico no git. O valor vigente e gravado no
     * ledger no momento do consumo, entao mexer aqui nao reescreve o passado.
     */
    'creditos_por_acao' => [
        'gerar_modelo' => 5,
        // Certidao/documento: manda o arquivo inteiro ao modelo. E a chamada
        // mais cara do sistema e ficou fora da primeira contagem da spec.
        'analisar_arquivo' => 5,
        // Fatia C, C1/C4: propoe alteracao ou ata a partir de instrucao em
        // linguagem natural, com o contrato vigente inteiro no prompt (as
        // vezes o arquivo inteiro, quando a extracao local falha). Mesmo
        // custo de `analisar_arquivo` -- e do mesmo porte.
        'societario_gerar_alteracao' => 5,
        // Fatia C, C3: compara o texto do documento registrado com a minuta
        // aprovada e aponta divergencias. Mesmo porte de `societario_gerar_
        // alteracao` -- as vezes tambem manda arquivo inteiro ao modelo (o
        // registrado escaneado, o caso comum de junta comercial).
        'societario_conferir_registro' => 5,
        'avaliar' => 3,
        'sugerir_obrigacoes' => 2,
        'analisar_metadados' => 2,
        'sugerir_clausula' => 1,
        'melhorar' => 1,
        'sugerir_funcao_partes' => 1,
        'chat' => 1,
        // Chat nativo QUANDO o usuario/empresa tem acesso a pelo menos uma
        // ferramenta de consulta (function calling fechado, ver
        // app/Services/Ia/Ferramentas): custa o dobro de `chat` porque pode
        // levar ATE `AiService::MAX_RODADAS_FERRAMENTAS + 1` idas ao modelo
        // em vez de uma -- ate 3 rodadas oferecendo as ferramentas (cada uma
        // pode voltar pedindo uma consulta, que este servico executa e
        // devolve numa rodada seguinte) e, so se a ultima ainda pedir
        // ferramenta, mais UMA ida final forcada sem ferramentas (ver
        // AiService::conversarComFerramentas -- o desenho antigo, de no
        // maximo DUAS idas, causou o defeito de um "vou confirmar" sem
        // resposta quando o modelo precisava buscar E DEPOIS ler um
        // documento, e so tinha orcamento pra pedir uma ferramenta uma vez).
        // O preco e fixo por conversa (nao varia com quantas rodadas o
        // modelo de fato usou nesta mensagem): cobrar dinamicamente exigiria
        // decidir o preco DEPOIS de ja ter gasto com o provedor, o que fura
        // a garantia do IaExecutor de checar credito ANTES de gastar (ver
        // seu docblock).
        //
        // Conferido que 2 creditos AINDA cobre o pior caso das 4 idas (Luna,
        // gpt-5.6-luna, USD 0,20/1,20 por milhao de tokens entrada/saida --
        // ver custo_centavos_por_milhao abaixo): o teto de caracteres de
        // ferramenta por troca (AiService::ORCAMENTO_CARACTERES_FERRAMENTAS,
        // 600.000 caracteres ~ 150.000 tokens) e reenviado por inteiro a
        // cada rodada seguinte, então o pior caso teorico (historico da
        // janela de chat no maximo + as 3 rodadas de ferramenta cada uma no
        // teto individual) fica perto de ~470.000 tokens de ENTRADA
        // acumulados nas 4 idas (41.500 + 91.500 + 141.500 + 191.500,
        // crescendo pela metade do orcamento por rodada) e poucos milhares
        // de tokens de SAIDA (as chamadas de ferramenta em si sao pequenas;
        // so a resposta final tem porte, limitada por ai_configs.max_tokens
        // -- esta acao nao tem entrada em max_tokens_por_acao). Isso da
        // custo estimado de ~47 centavos de entrada (470.000/1.000.000 x 100)
        // + ~3 centavos de saida = ~50 centavos NO PIOR CASO, contra uma
        // receita de 2 creditos x ~85-98 centavos/credito (pacotes p50/p200)
        // = 170-196 centavos -- margem larga mesmo no pior caso, entao o
        // preco NAO muda.
        'chat_com_ferramentas' => 2,
        // OCR de INGESTAO (extracao de texto de documento escaneado, comando
        // agendado `documentos:extrair-textos`, nunca a requisicao do
        // usuario): custo de plataforma, nao do cliente. Ninguem pediu essa
        // chamada especifica -- ela roda pra todo documento sem texto, entao
        // cobrar credito por ela cobraria por algo que a pessoa nao disparou.
        // ZERO credito, mas passa pelo IaExecutor igual a qualquer acao: o
        // ledger registra tokens/custo_centavos (ver `IaExecutor::executar`)
        // para a NoJuridico medir a propria margem, so sem debitar ninguem.
        'ocr_documento' => 0,
        // Perguntar a UM documento (contexto = o texto dele todo, ver spec
        // "IA que le e busca em documentos"): no Luna, mesmo um documento de
        // centenas de paginas custa uma fracao de centavo -- nao ha por que
        // variar o preco com o tamanho, 1 credito fixo cobre a chamada mais
        // cara do caso comum com folga.
        'perguntar_documento' => 1,
    ],

    // Acao sem entrada acima. Nao pode ser 0: acao nova sairia de graca.
    'credito_padrao' => 1,

    /*
     * Teto de tokens da RESPOSTA, por acao -- enviado como
     * `max_completion_tokens` (ver `AiService::parametrosDeGeracao`).
     *
     * `ai_configs.max_tokens` e uma coluna so para o sistema inteiro, e as
     * acoes nao tem o mesmo porte: classificar metadados cabe em 256 tokens,
     * redigir uma alteracao contratual com o contrato reproduzido por inteiro
     * (mais ainda se a deliberacao pediu consolidar) nao cabe em 4096 --
     * a resposta volta cortada no meio de uma clausula, e o que chega ao
     * usuario e "JSON invalido" (ver `AiService::extrairTruncamento`).
     *
     * Subir a coluna global resolveria a minuta encarecendo e alentecendo
     * TODA chamada curta do sistema, entao o limite mora aqui, junto do custo
     * em creditos: a acao declara o piso que ela precisa e quem nao declara
     * segue com o valor da config. E PISO, nao teto: `AiService` usa o MAIOR
     * entre este numero e o da config, para que subir a config continue
     * valendo e nenhuma acao passe a caber em menos do que cabia antes.
     *
     * Modelo Luna (gpt-5.6-luna): teto de saida 128.000 tokens, e RACIOCINIO
     * conta DENTRO desse mesmo orcamento (`usage.completion_tokens_details.
     * reasoning_tokens`, ver `RespostaIA::$tokensRaciocinio`) -- diferente do
     * gpt-4o, que nao tinha essa fatia. Os pisos abaixo eram calibrados so
     * para o TEXTO da resposta, sob o teto de 16.384 do gpt-4o; mantidos como
     * estavam, o raciocinio (nivel `medium` nestas duas acoes, ver
     * `reasoning_effort_por_acao` abaixo) comeria do mesmo orcamento e a
     * minuta sairia truncada com MENOS margem do que antes, nao mais.
     * Criterio da recalibracao: piso de texto original x3 -- folga generosa
     * para o raciocinio sem se aproximar do teto de 128.000 (ficando bem
     * abaixo evita tambem que uma resposta anormalmente longa custe uma
     * fortuna em tokens de saida, que no Luna sao o item mais caro).
     */
    'max_tokens_por_acao' => [
        // Alteracao/ata societaria: reproduz o contrato vigente inteiro e,
        // quando a deliberacao pede "consolidar", ainda acrescenta o contrato
        // social consolidado ao final -- a maior saida do sistema. 16.000 (o
        // piso pre-Luna) x3.
        'societario_gerar_alteracao' => 48000,
        // Conferencia: cita trechos dos dois documentos em cada divergencia;
        // menor que a geracao, bem maior que uma resposta de classificacao.
        // 8.000 (o piso pre-Luna) x3.
        'societario_conferir_registro' => 24000,
        // Perguntar a UM documento (spec "IA que le e busca em documentos",
        // fatia C): a resposta e um JSON com texto corrido + uma lista de
        // citacoes, cada uma com um trecho LITERAL do documento (que pode
        // ser um paragrafo inteiro) e a pagina. Perguntas que pedem "ache
        // toda clausula de X" podem gerar varias citacoes na mesma resposta.
        // Nao e da mesma familia dos dois societarios acima (nao reproduz o
        // documento inteiro de volta), mas tambem nao cabe no default de
        // 4096 sem risco de truncar no meio de uma citacao longa -- 16.000
        // fica entre o piso curto (classificacao) e o piso dos societarios,
        // com folga generosa para o raciocinio (nivel `medium`, ver
        // `reasoning_effort_por_acao` abaixo) sem se aproximar do teto de
        // 128.000 do Luna.
        'perguntar_documento' => 16000,
    ],

    /*
     * Esforco de raciocinio (`reasoning_effort`) por acao, so para modelos de
     * raciocinio (ver `AiService::ehModeloDeRaciocinio` -- gpt-4o e afins
     * ignoram esta chave, nao aceitam o parametro). Ausente = `low`.
     *
     * `low` para a maioria: chat, sugestoes, OCR de ingestao, classificacao
     * de metadados -- volume alto, e o custo de um raciocinio raso errar
     * pouco (o usuario confere/edita a sugestao, o OCR tem o texto fonte
     * para conferencia manual se sair estranho). `medium` SO para as duas
     * acoes societarias que redigem ou conferem documento juridico com
     * efeito registral -- o custo de um erro ali (uma clausula mal redigida
     * indo a registro, uma divergencia real que passa batido na conferencia)
     * e ordens de grandeza maior que o custo extra de tokens de raciocinio.
     */
    'reasoning_effort_por_acao' => [
        'societario_gerar_alteracao' => 'medium',
        'societario_conferir_registro' => 'medium',
        // Perguntar a UM documento (spec "IA que le e busca em documentos"):
        // `medium`, nao `low`, apesar do documento inteiro ja estar no
        // contexto -- exatamente PORQUE ele esta todo la. "Essa clausula
        // existe?" com raciocinio raso tende a responder a partir do que
        // mais se destacou na leitura (padrao de atencao superficial), nao
        // de uma varredura de verdade do texto; um "nao consta" raso e a
        // pior alucinacao possivel aqui, porque o produto inteiro desta
        // fatia existe pra vender confianca nessa frase (ver a verificacao
        // de citacao em VerificacaoCitacaoService, que so cobre citacao
        // inventada -- nao cobre uma AUSENCIA real que o modelo deixou de
        // notar). Mesmo nivel das duas acoes societarias: custo de um erro
        // de leitura contratual e ordens de grandeza maior que o custo
        // extra de tokens de raciocinio.
        'perguntar_documento' => 'medium',
    ],

    /*
     * Custo estimado para a NoJuridico, em centavos por milhao de tokens.
     * Serve para medir margem, nunca para cobrar do cliente — o cliente paga
     * creditos. Conferir contra a tabela de precos da OpenAI ao trocar de
     * modelo.
     *
     * gpt-6-luna (desde 23/09/2026), tabela oficial em USD/milhao -- entrada
     * 0,10, entrada em cache 0,01, saida 0,50 -- convertida na MESMA
     * convencao que este arquivo ja usava (gpt-4o USD 2,50/10,00 virava
     * 1250/5000 centavos aqui: 500 centavos por dolar, cambio de ~R$5/US$):
     * 0,10 x 500 = 50; 0,50 x 500 = 250; 0,01 x 500 = 5. Antes, no
     * gpt-5.6-luna (0,20/1,20/0,02), era 100/600/10.
     *
     * Nao modelado aqui (custo real um pouco acima do medido):
     *  - escrita de cache, USD 0,125/milhao;
     *  - contexto longo: requisicao com mais de 272 mil tokens de entrada
     *    custa 2x na entrada/cache e 1,5x na saida, na requisicao inteira.
     *    O loop de ferramentas limita o texto lido a 600 mil caracteres
     *    (~150 mil tokens), entao so uma pergunta a um documento enorme
     *    chega perto disso.
     */
    'custo_centavos_por_milhao' => [
        'entrada' => 50,
        'saida' => 250,
        // So se aplica a tokens de entrada que o provedor marcou como cache
        // (`usage.prompt_tokens_details.cached_tokens`, ver
        // `RespostaIA::$tokensCacheEntrada`) -- sem essa informacao,
        // `IaCreditoService::custoEmCentavos` cai no preco de `entrada`
        // cheio, retrocompativel com resposta sem esse campo.
        'cache_entrada' => 5,
    ],

    // Pacotes avulsos, comprados quando a cota acaba.
    'pacotes' => [
        'p50' => ['creditos' => 50, 'preco_centavos' => 4900, 'nome' => '50 créditos'],
        'p200' => ['creditos' => 200, 'preco_centavos' => 16900, 'nome' => '200 créditos'],
    ],

    /*
     * Venda do pacote avulso acima. Desativada por padrao a partir de
     * 20/09: `/api/webhooks/stripe/ia` e um endpoint NOVO, separado do
     * webhook antigo, e precisa estar cadastrado no painel do Stripe antes
     * do deploy -- sem isso o cliente paga o pacote e nao recebe credito,
     * sem erro visivel para ele nem para o admin (ver docs/DEPLOY.md).
     * Reative via env (IA_PACOTES_VENDA_ATIVA=true) SO DEPOIS de cadastrar
     * esse webhook em producao -- assim reativar e mudar o .env do
     * servidor, sem precisar de novo deploy.
     */
    'venda_pacote_ativa' => env('IA_PACOTES_VENDA_ATIVA', false),

    'chat' => [
        // Quantas mensagens recentes da conversa vao no contexto mandado ao
        // modelo. Conversa mais longa que isso manda so a janela final —
        // nem tudo, pra nao estourar tokens/custo a cada mensagem nova.
        'janela_mensagens' => 20,
    ],
];
