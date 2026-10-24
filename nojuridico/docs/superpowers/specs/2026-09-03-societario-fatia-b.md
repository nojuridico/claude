# Módulo Societário — Fatia B: Obrigações, Regras e Organograma

Data: 2026-09-03 · Status: aprovada em chat — pronta para plano
Fonte: `Projeto_Modulo_Societario_NoJuridico (1).docx`, fases 3–4 (§8.4–8.6, §9, §10) e
critérios do MVP (§25) correspondentes. Base: Fatia A (spec `2026-09-02-societario-fatia-a.md`,
em staging em 6904a93).

## Decisões fechadas (03/09)

1. Obrigações societárias em **tabela própria** (`obrigacoes_societarias`), não na
   `obrigacoes` do módulo Documentos (que não tem recorrência, checklist nem responsável).
2. Alertas **no sino** (padrão: coluna de vínculo em `notificacoes` + deep link) e no
   **digest diário de e-mail já existente**; nenhum e-mail novo.
3. Organograma com **@xyflow/react** (dependência nova no front) e cálculo de participação
   indireta **no servidor**.
4. Permissões reutilizam `societario.*`: obrigações/checklist = `.editar`; regras =
   `.gerenciar`; leitura = `.visualizar`.
5. Fora desta fatia: "próximas ações recomendadas", relatório PDF, IA (fatia C).

## Modelo de dados

Todas as tabelas com `empresa_id`, `timestamps`, models com `Auditable` (exceto a trilha).
Prefixo de migrations: `2026_09_03_1xxxxx`.

### `regras_societarias` (1:1 com sociedade — §9)

| Coluna | Tipo | Default |
|---|---|---|
| sociedade_id | FK unique cascade | |
| aprovacao_contas_obrigatoria | bool | true |
| prazo_aprovacao_contas_meses | tinyint 1..12 | 4 |
| possui_conselho | bool | false |
| periodicidade_conselho | enum `mensal`,`bimestral`,`trimestral`,`semestral`,`anual` nullable | `trimestral` |
| mandato_administradores_anos | tinyint 1..10 nullable | null = indeterminado |
| alertas_dias | json (array de int) | `[90,60,30,15,5]` |
| gerar_demonstracoes_financeiras | bool | true (mesma competência da aprovação, 30 dias antes) |
| horizonte_meses | tinyint 3..24 | 12 |

O exercício social vem de `sociedades.exercicio_inicio/fim` (fatia A).

### `obrigacoes_societarias` (§8.5, §20.4)

| Coluna | Tipo |
|---|---|
| sociedade_id | FK cascade |
| tipo | enum `aprovacao_contas`, `ago_reuniao_socios`, `assembleia`, `reuniao_conselho`, `renovacao_mandato`, `integralizacao_capital`, `arquivamento_ato`, `demonstracoes_financeiras`, `personalizada` |
| titulo | string 200 |
| descricao | text nullable |
| data_limite | date |
| responsavel_id | FK users nullable |
| status | enum `pendente`, `em_andamento`, `concluida`, `cancelada` |
| recorrencia | enum `nenhuma`, `mensal`, `bimestral`, `trimestral`, `semestral`, `anual` default `nenhuma` |
| competencia | string 7 (`AAAA` ou `AAAA-MM`) nullable — chave de idempotência do motor |
| regra_origem_id | FK regras_societarias nullable nullOnDelete |
| administracao_id | FK administracoes_societarias nullable nullOnDelete (renovação de mandato) |
| ato_id | FK atos_societarios nullable nullOnDelete (ato que a cumpriu) |
| concluida_em / concluida_por | trilha |
| cancelada_em / cancelada_por / motivo_cancelamento | trilha |
| alertas_dias | json nullable — override da regra |
| origem | enum `manual`, `regra` |

Unique parcial garantido em serviço: `(sociedade_id, tipo, competencia)` para `origem = regra`
(também índice único no banco com `competencia` NOT NULL nesses casos — o motor sempre
preenche `competencia`).

**Criticidade** é derivada, não coluna: `vencida` (data_limite < hoje e não concluída),
`critica` (≤ 5 dias), `atencao` (≤ 30), `normal`; concluída/cancelada → `nenhuma`.

### `obrigacao_checklist_itens`

`obrigacao_id` FK cascade, `ordem`, `descricao` (200), `concluido` bool, `concluido_por`
FK users nullable, `concluido_em` nullable. Templates por tipo em
`config/societario.php` (`checklists`), ex. `aprovacao_contas`: receber demonstrações;
receber balanço; revisar documentos; gerar minuta; aprovar pelos sócios; assinar ata;
arquivar/registrar; anexar documento final. Aplicados na criação (manual ou pelo motor);
o usuário pode adicionar/remover/reordenar itens enquanto a obrigação não está concluída.

### `obrigacao_documentos`

`obrigacao_id`, `documento_id` FK documentos nullable, `ato_documento_id` FK
ato_documentos nullable, `titulo` — vínculo (não upload; upload vive no ato/documentos).

### `obrigacao_eventos` — trilha append-only (padrão `AtoEvento`): criada, status alterado,
checklist item concluído/reaberto, responsável alterado, vinculada a ato, cancelada, concluída.

### `notificacoes` — coluna nova `obrigacao_societaria_id` FK nullable nullOnDelete;
`Notificacao::getDeepLinkAttribute()` → `/societario/obrigacoes/{id}`.

## Motor de obrigações (§9)

`ObrigacaoGeradorService::gerar(Sociedade $s, Carbon $hoje): array` — idempotente:
- **Aprovação de contas** (se obrigatória): para cada exercício cujo fim ∈ [hoje − 12m, hoje + horizonte]: competência = ano do exercício; `data_limite = fim_exercicio + prazo_meses`. Cria se não existir `(sociedade, aprovacao_contas, competencia)`.
- **Demonstrações financeiras** (se habilitado): mesma competência, `data_limite = data_limite da aprovação − 30 dias`.
- **Reunião de conselho** (se possui): competências `AAAA-MM` no passo da periodicidade a partir do início do exercício; `data_limite = último dia do período`.
- **Renovação de mandato**: para cada administração vigente com `data_fim` prevista dentro do horizonte, obrigação `renovacao_mandato` com `administracao_id`, competência `AAAA-MM` do fim, `data_limite = data_fim`.
- Nunca recria obrigação cancelada/concluída da mesma competência; nunca altera existentes (mudança de regra só afeta competências futuras ainda não geradas).
- Comando `societario:gerar-obrigacoes` (diário, `routes/console.php`) roda para todas as sociedades ativas com regra; `RegraController::store/update` chama o gerador na hora.

## Alertas (§7 do docx de notificações + §18)

Comando `societario:alertar-obrigacoes` (diário): para obrigações pendentes/em andamento,
limiares = `alertas_dias` da obrigação ?? da regra ?? `[90,60,30,15,5]`, mais `0` (hoje) e
`-1` (vencida, uma vez). Dedupe por `(obrigacao_societaria_id, dias_antes_vencimento)` como
`AlertarObrigacoesVencendo`. Destinatários: `responsavel_id`; sem responsável, usuários da
empresa com `societario.editar` (via grupo) + owners. Respeita `notificacoes_ativas`.
Tipo `societario_obrigacao`, título com a sociedade e a obrigação, deep link.
`EnviarDigestDiarioNotificacoes` passa a incluir essas notificações (mesma query que já
agrega por tipo — acrescentar o tipo à lista/regra do digest, sem template novo).

## Organograma (§10)

`GET societario/organograma?data=YYYY-MM-DD&raiz=<sociedade_id opcional>` →
```
{ data_referencia, nos: [{id: "s:<sociedade_id>"|"p:<parte_id>", tipo: sociedade|pessoa,
   nome, documento, capital_social?, qtd_socios?, administradores?: [{nome, cargo}],
   pendencias?: {total, criticas}, proxima_obrigacao?: {titulo, data_limite} }],
  arestas: [{de: "p:1"|"s:2", para: "s:3", percentual_direto, quotas}],
  indiretas: [{de, para, percentual}] }
```
`OrganogramaService::montar(int $empresaId, Carbon $data, ?int $raiz)`: nós = sociedades
da empresa (ativas na data) + Partes com participação vigente na data; arestas =
participações vigentes na data (`QuadroService::posicaoNaData`); **indiretas** = produto
dos percentuais ao longo de cada caminho, somando caminhos distintos, com guarda de
ciclo (nó visitado no caminho → ignora aresta) e limite de profundidade 10; percentuais
como string 4 casas. Pendências/próxima obrigação a partir de `obrigacoes_societarias`
na data (para data ≠ hoje, pendências = 0 e próxima_obrigacao = null — histórico de
obrigações não é reconstruído).

## API (grupo `empresa`, prefixo `societario/`, `whereNumber` nos parâmetros)

| Rota | Habilidade |
|---|---|
| GET/PUT sociedades/{s}/regras | visualizar / gerenciar (PUT cria se não existe e roda o gerador) |
| POST sociedades/{s}/regras/gerar | gerenciar — roda o gerador agora, devolve criadas |
| GET obrigacoes (empresa inteira; filtros sociedade, tipo, status, criticidade, responsavel, periodo; `?calendario=AAAA-MM` devolve por dia) · GET sociedades/{s}/obrigacoes | visualizar |
| POST sociedades/{s}/obrigacoes · GET/PUT obrigacoes/{o} | editar (PUT bloqueado em concluida/cancelada exceto `responsavel_id`) |
| POST obrigacoes/{o}/status {para: em_andamento\|pendente} · POST obrigacoes/{o}/concluir {ato_id?} · POST obrigacoes/{o}/cancelar {motivo} | editar |
| PUT obrigacoes/{o}/responsavel | editar |
| POST/PUT/DELETE obrigacoes/{o}/checklist[/{item}] · POST .../checklist/{item}/toggle · PUT .../checklist/ordem | editar |
| POST/DELETE obrigacoes/{o}/documentos | editar |
| GET organograma | visualizar |
| GET visao-geral (fatia A) passa a devolver `obrigacoes_pendentes`, `pendencias_criticas`, `proximas_obrigacoes` (10) | visualizar |

Concluir: exige todos os itens do checklist concluídos **ou** `forcar: true` com motivo
(evento registra); `ato_id` opcional vincula o ato que cumpriu (deve ser da mesma sociedade).

## Telas

- **Atos e Obrigações → aba Obrigações**: lista (empresa inteira, filtros, badge de
  criticidade, responsável, checklist X/Y) e **calendário mensal** (grade própria, sem lib)
  com pontos por dia; painel lateral/rota `/societario/obrigacoes/{id}` com checklist
  inline (toggle), documentos vinculados, ações (iniciar, concluir com/sem ato, cancelar,
  responsável), `Timeline` de eventos.
- **Ficha da sociedade**: abas **Obrigações** (as da sociedade + "+ Nova") e **Regras**
  (formulário §9 + botão "Gerar obrigações agora" + prévia das próximas competências).
- **Visão Geral**: cards "Obrigações pendentes" e "Pendências críticas" ativos; bloco
  "Próximas obrigações" (vencimento, sociedade, obrigação, responsável, criticidade).
- **Organograma** (`/societario/organograma`, item novo no menu): React Flow com layout
  automático (dagre/elk), 5 visões (estrutura, participações diretas+indiretas,
  administração, obrigações, pendências) alternando o conteúdo dos cards/arestas, seletor
  de data de referência, clique no card abre a ficha.

## Critérios de aceitação

**Regras e motor**
1. Salvar regra (exercício 31/12, prazo 4 meses) cria "Aprovação de Contas 2026" com `data_limite` 2027-04-30 e competência `2026`; rodar o comando de novo não duplica.
2. Demonstrações financeiras nasce 30 dias antes da aprovação, mesma competência.
3. Conselho trimestral gera 4 competências por exercício no horizonte; mudar para semestral só afeta competências ainda não geradas.
4. Administração com `data_fim` no horizonte gera `renovacao_mandato` com `administracao_id`; encerrada ou indeterminada não gera.
5. Obrigação cancelada/concluída de uma competência não é recriada.

**Obrigações e checklist**
6. Criar obrigação de tipo com template aplica os itens do checklist na ordem; `personalizada` nasce sem itens.
7. Concluir com item pendente → 422; com `forcar: true` + motivo conclui e registra evento; com `ato_id` de outra sociedade → 422.
8. PUT em concluída/cancelada → 422 (exceto responsável); cancelar exige motivo; toda ação gera evento com usuário.
9. Criticidade derivada correta nos 4 níveis e `nenhuma` para concluída.
10. Calendário `?calendario=2027-04` devolve as obrigações agrupadas por dia.

**Alertas**
11. Obrigação com `data_limite` em 90/60/30/15/5 dias, hoje e ontem gera um aviso cada, para o responsável, com deep link para `/societario/obrigacoes/{id}`; segunda execução não duplica.
12. Override `alertas_dias` da obrigação prevalece sobre a regra; sem responsável, avisa `societario.editar` + owners.
13. O digest diário inclui avisos `societario_obrigacao`.

**Organograma**
14. A 80% de B, B 70% de C → indireta A→C = `56.0000`; ciclo A→B→A não trava e não infla.
15. Data de referência passada reconstrói arestas pela posição na data (sociedade que ainda não existia não aparece).
16. Card da sociedade traz capital, qtd_socios, administradores, pendências e próxima obrigação; `raiz` restringe ao subgrafo alcançável.

**Permissões e regressão**
17. Rotas novas com gate e escopo por empresa (404 alheio); id não numérico → 404.
18. Suíte verde; fatia A intacta (posição na data, validação, versões).
