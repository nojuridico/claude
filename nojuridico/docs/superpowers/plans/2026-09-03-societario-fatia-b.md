# Módulo Societário — Fatia B — Plano de Implementação

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Implementadores: modelo **Opus**. Passos usam checkboxes (`- [ ]`).

**Goal:** Obrigações societárias com regras, recorrência, checklists e alertas, e o
organograma com participação indireta e data de referência — fases 3–4 do documento do
cliente, sobre a Fatia A.

**Architecture:** 5 tabelas novas + 1 trilha + 1 coluna em `notificacoes`;
`ObrigacaoGeradorService` (motor idempotente por competência) e `OrganogramaService`
(grafo + indiretas) como serviços puros testáveis; dois comandos agendados; digest de
e-mail existente estendido; front com calendário próprio e React Flow.

**Tech Stack:** Laravel 12, React 19 + Vite, MySQL (`backend/testar.sh`), `@xyflow/react`
+ `@dagrejs/dagre` (novas, versões estáveis pinadas).

**Spec:** `docs/superpowers/specs/2026-09-03-societario-fatia-b.md` — em conflito, a spec manda.
Fatia A: `docs/superpowers/specs/2026-09-02-societario-fatia-a.md` (contratos consumidos).

## Global Constraints

- Testes em foreground via `backend/testar.sh <arquivo>` e depois `backend/testar.sh`
  (suíte inteira); um comando por vez; um implementador de backend por vez.
- Nunca `php artisan config:cache`; nunca segredo em log/teste/commit.
- Escopo por `empresa_id` em toda query (404 alheio); `whereNumber` nos parâmetros novos
  (grupo `societario/` já tem a lista — acrescentar `obrigacao`, `item`, `regra`).
- Habilidades: leitura `societario.visualizar`; obrigações/checklist/documentos
  `societario.editar`; regras `societario.gerenciar`. Nada novo em `ainda_nao_aplicadas`.
- Trilhas append-only; conclusão/cancelamento preservam histórico; nada é deletado exceto
  item de checklist e vínculo de documento (antes da conclusão).
- Motor idempotente por `(sociedade_id, tipo, competencia)`; nunca altera obrigação
  existente; nunca recria cancelada/concluída.
- Front: tokens `--primary #0A05A1`, radius 0.625rem; `Tabs`, `Timeline` (fatia A),
  `societarioApi.ts` estendido (sem duplicar `empresaAtivaId`).
- Migrations `2026_09_03_1xxxxx`. Commits pt-BR (`feat(societario): ...` /
  `feat(societario-front): ...`).

---

## Tarefa 1: Fundação B — migrations, models, templates, deep link

**Files:**
- Create: `backend/database/migrations/2026_09_03_100000_create_regras_societarias_table.php`,
  `..._100001_create_obrigacoes_societarias_table.php`, `..._100002_create_obrigacao_checklist_itens_table.php`,
  `..._100003_create_obrigacao_documentos_table.php`, `..._100004_create_obrigacao_eventos_table.php`,
  `..._100005_add_obrigacao_societaria_to_notificacoes.php`;
  models `backend/app/Models/Societario/{RegraSocietaria,ObrigacaoSocietaria,ObrigacaoChecklistItem,ObrigacaoDocumento,ObrigacaoEvento}.php`;
  `backend/config/societario.php` (`checklists` por tipo, `alertas_padrao` = [90,60,30,15,5], `horizonte_padrao` 12)
- Modify: `backend/app/Models/Notificacao.php` (fillable + deep link `/societario/obrigacoes/{id}` antes do fallback),
  `backend/app/Models/Societario/Sociedade.php` (`regra()`, `obrigacoes()`),
  `backend/app/Models/Societario/AdministracaoSocietaria.php` (`obrigacoesRenovacao()`)
- Test: `backend/tests/Feature/Societario/FundacaoBTest.php`

**Interfaces — Produces:** colunas/enums/FKs exatamente como a spec; constantes
`ObrigacaoSocietaria::TIPOS`, `STATUS_*`, `RECORRENCIAS`; accessor
`getCriticidadeAttribute(): string` (`vencida|critica|atencao|normal|nenhuma`) com
`Carbon::today()` — testável via `Carbon::setTestNow`; `ObrigacaoEvento::registrar(ObrigacaoSocietaria $o, ?User $u, string $tipo, ?string $descricao, ?array $dados): self`
append-only; `RegraSocietaria::alertasEfetivos(): array`; `ObrigacaoSocietaria::alertasEfetivos(): array`
(override ?? regra ?? config); scope `abertas()` (pendente|em_andamento);
`config('societario.checklists')` com o template de `aprovacao_contas` (8 itens da spec)
e templates curtos para os demais tipos; `personalizada` = [].

- [ ] TDD (migrations sobem; criticidade nos 5 casos com `setTestNow`; evento append-only;
  deep link; unique `(sociedade_id, tipo, competencia)` viola com origem regra) → implementar →
  suíte → commit `feat(societario): fundacao das obrigacoes societarias (tabelas, models, templates)`.

## Tarefa 2: Obrigações — CRUD, checklist, status, conclusão, documentos

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/{ObrigacaoController,ObrigacaoChecklistController,ObrigacaoDocumentoController}.php`,
  `backend/app/Http/Requests/Empresa/Societario/ObrigacaoRequest.php`,
  `backend/app/Services/Societario/ObrigacaoService.php`
- Modify: `backend/routes/api.php` (sub-grupo `societario/`, `whereNumber` += obrigacao, item)
- Test: `backend/tests/Feature/Societario/ObrigacaoTest.php`

**Interfaces — Produces:** `ObrigacaoService::criar(Sociedade, array, User, string $origem='manual'): ObrigacaoSocietaria`
(aplica template do checklist por tipo; evento `criada`); `::concluir(ObrigacaoSocietaria, User, ?AtoSocietario $ato, bool $forcar, ?string $motivo)`
(422 `checklist_pendente` sem forcar; `ato_de_outra_sociedade`; evento `concluida`);
`::cancelar(..., string $motivo)`; `::alterarStatus(..., 'em_andamento'|'pendente')`;
`::atribuirResponsavel(..., ?int)`; rotas da tabela da spec (obrigacoes empresa-inteira com
filtros + `?calendario=AAAA-MM` → `{dias: {"2027-04-30": [...]}}`; por sociedade; CRUD;
status/concluir/cancelar/responsavel; checklist add/edit/remove/toggle/ordem; documentos
vincular/desvincular). Respostas trazem `criticidade`, `checklist: {total, concluidos}`,
`responsavel: {id, nome}`, `sociedade: {id, razao_social}`.

- [ ] TDD critérios 6, 7, 8, 9, 10 + gates + 404 alheio → commit
  `feat(societario): obrigacoes societarias com checklist, status e documentos`.

## Tarefa 3: Regras + motor de geração

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/RegraController.php`,
  `backend/app/Http/Requests/Empresa/Societario/RegraRequest.php`,
  `backend/app/Services/Societario/ObrigacaoGeradorService.php`,
  `backend/app/Console/Commands/GerarObrigacoesSocietarias.php` (`societario:gerar-obrigacoes`)
- Modify: `backend/routes/api.php`, `backend/routes/console.php` (`dailyAt('06:30')`)
- Test: `backend/tests/Feature/Societario/GeradorObrigacoesTest.php`

**Interfaces — Produces:** `ObrigacaoGeradorService::gerar(Sociedade $s, Carbon $hoje): Collection` (criadas),
`::previa(Sociedade $s, Carbon $hoje): array` (competências que seriam criadas, sem gravar —
para a tela de Regras). Regras exatas da seção "Motor" da spec: aprovação de contas,
demonstrações (−30 dias), conselho por periodicidade, renovação de mandato por
administração vigente com `data_fim` no horizonte; idempotência por competência; ignora
canceladas/concluídas; usa `ObrigacaoService::criar(..., origem: 'regra')` para herdar
checklist e evento. Rotas `GET/PUT sociedades/{s}/regras` (PUT upsert + gera),
`POST sociedades/{s}/regras/gerar`, `GET sociedades/{s}/regras/previa`.

- [ ] TDD critérios 1–5 (com `Carbon::setTestNow`) + comando roda para todas as sociedades
  ativas com regra + gate `.gerenciar` → commit
  `feat(societario): regras societarias e motor de geracao de obrigacoes`.

## Tarefa 4: Alertas + digest + Visão Geral

**Files:**
- Create: `backend/app/Console/Commands/AlertarObrigacoesSocietarias.php` (`societario:alertar-obrigacoes`, `dailyAt('07:30')`),
  `backend/app/Services/Societario/ObrigacaoAvisoService.php`
- Modify: `backend/app/Console/Commands/EnviarDigestDiarioNotificacoes.php` (incluir tipo `societario_obrigacao` — ver ~linha 188 onde os tipos são classificados por módulo do plano: `societario`),
  `backend/app/Http/Controllers/Empresa/Societario/SociedadeController.php::visaoGeral` (+ `obrigacoes_pendentes`, `pendencias_criticas`, `proximas_obrigacoes`),
  `backend/routes/console.php`
- Test: `backend/tests/Feature/Societario/AlertasObrigacoesTest.php`

**Interfaces — Produces:** `ObrigacaoAvisoService::destinatarios(ObrigacaoSocietaria): Collection<User>`
(responsável; senão usuários com `societario.editar` via grupo + owners; filtra
`notificacoes_ativas`); `::avisar(ObrigacaoSocietaria, int $diasAntes, string $titulo, string $mensagem)`
grava `Notificacao` com `obrigacao_societaria_id`, `tipo = societario_obrigacao`,
`dias_antes_vencimento`, dedupe por par. Comando: limiares `alertasEfetivos()` ∪ {0, −1}.

- [ ] TDD critérios 11, 12, 13 (digest: teste que o comando de digest inclui o tipo — siga
  o padrão dos testes existentes do digest) + visão geral → commit
  `feat(societario): alertas de obrigacoes no sino e no digest`.

## Tarefa 5: Organograma (backend)

**Files:**
- Create: `backend/app/Services/Societario/OrganogramaService.php`,
  `backend/app/Http/Controllers/Empresa/Societario/OrganogramaController.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/OrganogramaTest.php`

**Interfaces — Produces:** `OrganogramaService::montar(int $empresaId, Carbon $data, ?int $raiz): array{data_referencia, nos, arestas, indiretas}`
(formato exato da spec); `::indiretas(array $arestas): array` — DFS por caminho com guarda de
ciclo (nó já no caminho → ignora), profundidade ≤ 10, soma de caminhos distintos, produto de
percentuais/100 com `bcmul`/`round(…, 4)`; usa `QuadroService::posicaoNaData` por sociedade
para as arestas na data; pendências/próxima obrigação só quando `data == hoje`.

- [ ] TDD critérios 14, 15, 16 + gate + `raiz` alheia → 404 → commit
  `feat(societario): organograma com participacao indireta e data de referencia`.

## Tarefa 6: Front — Obrigações, Regras, Visão Geral

**Files:**
- Create: `frontend/src/Empresa/pages/Societario/{ObrigacoesPage,ObrigacaoDetalhePage}.tsx`,
  `frontend/src/Empresa/components/Societario/{ObrigacaoForm,ChecklistEditor,CalendarioMensal,RegrasForm}.tsx`
- Modify: `societarioApi.ts` (tipos + funções das rotas novas), `AtosPage.tsx` (vira "Atos e Obrigações" com `Tabs` Atos | Obrigações — ou rota irmã `/societario/obrigacoes` com a mesma casca; documente), `SociedadeFichaPage.tsx` (abas Obrigações e Regras ativas), `VisaoGeralPage.tsx` (cards e bloco "Próximas obrigações"), `EmpresaApp.tsx`
- Test: `npm run build`

- [ ] Lista com filtros + badge de criticidade (vencida vermelho, crítica laranja, atenção
  âmbar, normal cinza) + `CalendarioMensal` (grade 7×6 própria, `?calendario=AAAA-MM`,
  clique no dia filtra); detalhe com checklist inline (toggle, adicionar, remover,
  reordenar por setas), documentos vinculados, ações (iniciar, concluir — modal com aviso de
  itens pendentes e opção "forçar" com motivo; escolher ato da sociedade), cancelar com
  motivo, responsável, `Timeline`; `RegrasForm` na ficha com prévia (`regras/previa`) e
  "Gerar agora"; Visão Geral. Commits por tela.

## Tarefa 7: Front — Organograma

**Files:**
- Create: `frontend/src/Empresa/pages/Societario/OrganogramaPage.tsx`,
  `frontend/src/Empresa/components/Societario/{OrganogramaCanvas,CardSociedadeNode,CardPessoaNode}.tsx`
- Modify: `frontend/package.json` (`@xyflow/react`, `@dagrejs/dagre` — versões estáveis atuais, pinadas), `EmpresaLayout.tsx` (item ORGANOGRAMA), `EmpresaApp.tsx`, `societarioApi.ts`
- Test: `npm run build`

- [ ] `OrganogramaCanvas`: nós custom (card §10.2 para sociedade; card compacto para
  pessoa), arestas com rótulo `percentual_direto`; layout dagre top-down; 5 visões
  (`estrutura` = só nós/arestas; `participacoes` = + rótulos de indiretas em tooltip/painel
  lateral por nó; `administracao` = cards mostram administradores; `obrigacoes` = próxima
  obrigação; `pendencias` = badge de pendências com cor); seletor de data; clique → ficha;
  `raiz` opcional via select; estados loading/vazio ("Cadastre participações para ver o
  organograma"). Respeitar `prefers-reduced-motion`. Commit único.

## Tarefa 8: Verificação em staging (coordenador)

- [ ] Push → deploy; conferir migrations 1000xx; smoke via API: regra → gerar → obrigações
  com competências certas; checklist; concluir com ato; alertar (rodar comando
  manualmente em staging e conferir `notificacoes`); organograma com sociedade sócia de
  outra (indireta). Validação visual das telas pelo usuário. Produção só com confirmação.

---

## Ordem e dependências

T1 → T2 → T3 → T4 → T5 (backend serial). T6 pode começar após T3 (usa T2/T3/T4 — a parte
de Visão Geral espera T4). T7 após T5. T8 ao final.
