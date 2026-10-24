# Módulo Societário — Fatia C: IA documental e conferência

Data: 2026-09-08 · Status: proposta — aguardando ok
Fonte: `Projeto_Modulo_Societario_NoJuridico (1).docx`, §12, §13, §14, §16, §17, §22 e os
critérios §26. Base: Fatias A e B em staging (`9699c6f`).

**Fora desta fatia, por tamanho:** o chat transversal (§12.1 — a IA respondendo sobre
todos os módulos) vira a **Fatia D**, com spec própria. É outro problema (busca com
permissão sobre a plataforma inteira, ferramentas de consulta, citação de fonte), e
misturá-lo aqui atrasaria a entrega documental que o cliente pediu primeiro.

## Princípio herdado (§15, §22)

Nada que a IA produz altera a posição societária. Ela **propõe**; a validação humana do
ato registrado é que aplica — o caminho da Fatia A, sem exceção. Toda geração declara qual
versão usou como base, e a rastreabilidade instrução → base → minuta → registro fica
gravada.

## Tarefa 0 — Modelo híbrido de IA (pré-requisito)

Decisão do usuário (08/09): a empresa poderá usar **chave própria** ou **plano de créditos
da NoJurídico**. A implementação atual faz o oposto — consolida numa chave única e desativa
as chaves das empresas. Como esta fatia acrescenta ações de IA, o modelo é corrigido antes:

- `AiConfig` volta a resolver por empresa: config própria ativa vence; a da plataforma é
  uma escolha explícita, não um sequestro. Nova coluna `empresas.ia_origem` enum
  (`propria`, `plataforma`), default `propria` quando existe config própria ativa.
- A migration `2026_08_29_120002` deixa de desativar chaves: passa a apenas registrar a
  origem de cada empresa (quem não tem config própria nasce `plataforma`).
- `IaExecutor` **mede sempre**; só debita crédito e só bloqueia por cota quando
  `ia_origem = plataforma`. Chave própria: medição sem débito e sem bloqueio.
- A tela Configurações → IA da empresa volta a existir e é onde se escolhe a origem.
- Painel de consumo mostra uso e custo nos dois casos; saldo e pacotes só na plataforma.

## O que a fatia entrega

### C1 — Nova Alteração com IA (§12, §13)

Ação "Nova Alteração com IA" na ficha da sociedade e no ato em rascunho.

**Entrada**: tipo de alteração (os mesmos de `alteracoes_societarias`), instrução em
linguagem natural, e — automático — a versão vigente como documento-base, os dados
estruturados atuais (sociedade, quadro, administração, capital) e os últimos atos.

**Saída, em uma chamada**: a IA devolve JSON com duas partes:
1. `alteracoes`: lista no **mesmo contrato de `dados_depois` da Fatia A**, por tipo. É o
   que alimenta a tela de revisão e, depois, a validação.
2. `minuta_html`: o texto da alteração contratual preservando as disposições não alteradas
   (consolidação quando pedida na instrução).

Nada é gravado antes da revisão humana. Ao aprovar: cria (ou usa) o ato em `rascunho`,
grava as `AlteracaoSocietaria` com `origem = 'ia'`, converte a minuta em DOCX e a vincula
como `papel = minuta`, `origem = 'ia'`. O ato guarda `versao_base_id` (já existe) e a
instrução original em `ato_geracoes_ia` (tabela nova: ato, ação, instrução, modelo,
versão-base, `ia_consumo_id`, resposta crua, usuário, data).

**Guardas (§22)**: a IA nunca recebe permissão de escrita; campo que ela não souber volta
como pendência explícita, nunca inventado; o `AlteracaoRequest` da Fatia A valida o que ela
propôs exatamente como valida o que o humano digita — mesma porta, mesma regra.

### C2 — Revisão comparativa (§13)

Tela antes de gerar: tabela **Campo · Atual · Proposto**, montada das `alteracoes`
propostas contra a posição vigente, mais o texto da minuta com as cláusulas alteradas
destacadas. Ações: Voltar, Editar instruções, Regenerar (nova chamada, versão anterior
preservada), Aprovar minuta, Gerar Word.

### C3 — Conferência do documento registrado (§14)

Depois de anexar o documento `registrado` no ato, ação "Conferir com a minuta": a IA
compara o texto registrado com a minuta aprovada e devolve
`divergencias_texto` (trechos relevantes, ignorando formatação) e
`divergencias_estruturadas` (campo a campo: endereço, capital, sócios, administração,
objeto, razão social) apontando o que o registrado diz e o que a base estruturada diz.
Resultado gravado em `ato_conferencias` (ato, resumo, divergências JSON, `ia_consumo_id`,
usuário, data) e exibido para decisão humana. **A conferência não bloqueia nem autoriza a
validação** — informa. Se houver divergência estruturada, a tela de validação mostra o
aviso junto do botão.

### C4 — Atas a partir da obrigação (§17)

Na obrigação societária (Fatia B), ação "Gerar documentos": o motor monta o documento do
tipo correspondente (aprovação de contas, AGO, reunião de conselho…) já preenchido com
sociedade, CNPJ, endereço, sócios, percentuais, capital, administradores e exercício,
pedindo **apenas os dados da deliberação** (resultado da votação, destinação do lucro,
ressalvas). Gera o ato + minuta pelo mesmo caminho do C1 e vincula à obrigação
(`obrigacoes_societarias.ato_id`, que já existe). Concluir o ato oferece concluir a
obrigação.

### C5 — Catálogo de documentos societários (§16)

`config/societario_documentos.php` com os tipos do §16.2 (alteração contratual, contrato
consolidado, ata de reunião de sócios, ata de assembleia, aprovação de contas,
distribuição de lucros, aumento e redução de capital, cessão de quotas,
nomeação/destituição, termo de posse, carta de renúncia), cada um com: rótulo, tipo de ato
correspondente, campos de deliberação exigidos e o prompt-base. É o que C1 e C4 consomem —
uma fonte só, editável sem tocar em código de IA.

## Ações novas no catálogo de IA

| Ação | Créditos | Uso |
|---|---|---|
| `societario_gerar_alteracao` | 5 | C1 e C4 |
| `societario_conferir_registro` | 5 | C3 |

Ambas passam por `IaExecutor` (mede sempre; debita só na origem plataforma, pela Tarefa 0).

## Critérios de aceitação

**Modelo híbrido (T0)**
1. Empresa com chave própria ativa continua usando a própria chave após a migração, sem bloqueio por cota e sem débito de crédito — e o consumo aparece medido.
2. Empresa sem chave própria nasce `plataforma`, debita crédito e é bloqueada ao esgotar.
3. A tela Configurações → IA permite trocar a origem, e a troca vale na chamada seguinte.

**Geração (C1, C2)**
4. "Nova Alteração com IA" usa a **versão vigente** como base e recusa começar se a sociedade não tiver versão validada, explicando o porquê.
5. Instrução de mudança de endereço produz `alteracoes` do tipo `endereco` no contrato exato da Fatia A e uma minuta que preserva as demais cláusulas.
6. A revisão mostra Campo/Atual/Proposto e permite regenerar; a versão anterior da minuta não é apagada.
7. Aprovar cria ato em rascunho com `versao_base_id`, alterações com `origem = 'ia'` e a minuta vinculada como documento de papel `minuta`.
8. O que a IA propõe passa pelo mesmo `AlteracaoRequest` do cadastro manual: proposta inválida vira 422, não vira registro.
9. `ato_geracoes_ia` guarda instrução, modelo, versão-base e o consumo de IA correspondente.

**Conferência (C3)**
10. Com minuta e registrado anexados, a conferência devolve divergências de texto e de campos estruturados, e grava o resultado.
11. Conferência não altera status nem versão; a validação continua sendo ato humano.
12. Divergência estruturada aparece como aviso na tela de validação.

**Atas por obrigação (C4)**
13. "Gerar documentos" numa obrigação de aprovação de contas pede só os dados da deliberação e cria ato + minuta vinculados à obrigação.
14. Concluir esse ato oferece concluir a obrigação, com trilha nos dois lados.

**Transversais**
15. Toda geração e conferência registra qual versão foi base (§22) e é rastreável até o consumo de IA.
16. Nenhuma ação de IA altera participação, administração, capital ou versão — só a validação humana da Fatia A.
17. Rotas novas com gate (`societario.gerar_documentos` para gerar, `societario.editar` para conferir) e escopo por empresa; suíte verde.
