# Módulo Societário — Fatia C — Plano de Implementação

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Implementadores: **Opus**. Passos usam checkboxes (`- [ ]`).

**Goal:** Gerar alteração contratual por IA a partir da última versão registrada, revisar
antes de gerar, conferir o documento registrado contra a minuta e gerar atas a partir das
obrigações — com o modelo de IA híbrido (chave própria ou créditos) corrigido antes.

**Architecture:** A IA **propõe**, nunca aplica: devolve alterações no mesmo contrato de
`dados_depois` da Fatia A, que passam pelo mesmo `AlteracaoRequest` do cadastro manual e só
viram posição societária pela validação humana. Duas ações novas no catálogo de IA, ambas
por `IaExecutor`. Dois registros de trilha: `ato_geracoes_ia` e `ato_conferencias`.

**Tech Stack:** Laravel 12, React 19 + Vite, MySQL (`backend/testar.sh`), PhpWord (extração
de DOCX, padrão já usado em `analisar_arquivo`), OpenAI via `AiService`.

**Spec:** `docs/superpowers/specs/2026-09-08-societario-fatia-c.md` — em conflito, a spec
manda. Fatias A e B: specs de 2026-09-02 e 2026-09-03.

## Global Constraints

- Testes em foreground via `backend/testar.sh <arquivo>` e depois a suíte inteira; um
  comando por vez; um implementador de backend por vez. **Worktree: `.claude/worktrees/staging`.**
- Nunca `php artisan config:cache`; nunca `api_key` em log, teste, resposta ou commit.
- **Nenhuma ação de IA escreve posição societária.** Participação, administração, capital e
  versão só mudam por `AtoValidacaoService` (Fatia A).
- O que a IA propõe entra por `AlteracaoRequest` — proposta inválida vira 422, não vira
  registro. `origem = 'ia'` nas alterações que vierem dela.
- Toda chamada de IA passa por `IaExecutor::executar` e grava o `ia_consumo_id` na trilha.
- Trilhas append-only; nada é apagado ao regenerar (versão anterior da minuta permanece).
- Habilidades: gerar/regenerar/aprovar = `societario.gerar_documentos`; conferir =
  `societario.editar`. Escopo por empresa (404 alheio); `whereNumber` nos parâmetros novos.
- Migrations `2026_09_08_1xxxxx`. Commits pt-BR (`feat(societario): ...`).

---

## Tarefa 1: Modelo híbrido de IA (pré-requisito)

**Files:**
- Create: `backend/database/migrations/2026_09_08_100000_add_ia_origem_to_empresas.php`,
  `backend/database/migrations/2026_09_08_100001_reverter_desativacao_de_chaves_de_empresa.php`
- Modify: `backend/app/Models/AiConfig.php`, `backend/app/Services/AiService.php`,
  `backend/app/Services/Ia/IaExecutor.php`, `backend/app/Services/Ia/IaCreditoService.php`
  (só o que decide débito), `backend/app/Http/Controllers/Empresa/AiConfigController.php`,
  `backend/app/Http/Controllers/Empresa/IaConsumoController.php`,
  `frontend/src/Empresa/components/EmpresaLayout.tsx` (entrada Configurações → IA volta),
  `frontend/src/Empresa/pages/...` (tela de escolha da origem)
- Test: `backend/tests/Feature/Ia/ModeloHibridoTest.php`

**Interfaces — Produces:** `Empresa::iaOrigem(): string` (`propria`|`plataforma`);
`AiConfig::paraEmpresa(?int $empresaId): ?self` — config própria ativa quando
`ia_origem = propria`, senão a da plataforma; `IaExecutor::executar` inalterado na
assinatura, mas só debita/bloqueia quando a origem for `plataforma`.

- [ ] **Passo 1: teste que falha** — empresa com chave própria: consome IA sem débito, sem
  bloqueio, com linha em `ia_consumos` (medição); empresa `plataforma`: debita e bloqueia
  ao esgotar; trocar a origem muda o comportamento na chamada seguinte; empresa sem
  nenhuma config e origem `plataforma` usa a chave da plataforma.
- [ ] **Passo 2: rodar e ver falhar.**
- [ ] **Passo 3: implementar.** Migration 1: `empresas.ia_origem` enum default `plataforma`,
  e no `up()` marca `propria` para toda empresa que tenha `ai_configs` própria (mesmo
  desativada pela migration `120002`). Migration 2: reativa as configs que a `120002`
  desativou (ela gravou o estado anterior? se não gravou, reative as que têm `api_key`
  preenchida e empresa com `ia_origem = propria` — documente a decisão no relatório).
  `IaExecutor`: `$origem = Empresa::find($empresaId)?->ia_origem`; se `propria`, pula
  `cotaDoPlano`/`saldo`/`registrar(débito)` mas mantém `registrar(medição)` com
  `creditos = 0`.
- [ ] **Passo 4: front** — Configurações → IA volta ao menu; tela mostra a origem atual,
  permite trocar, e explica o efeito ("com a sua chave, a NoJurídico não cobra créditos").
- [ ] **Passo 5: verde + suíte + build + commit** `feat(ia): modelo hibrido — chave propria ou creditos da plataforma`

## Tarefa 2: Catálogo de documentos + contexto societário

**Files:**
- Create: `backend/config/societario_documentos.php`,
  `backend/app/Services/Societario/ContextoSocietarioService.php`
- Test: `backend/tests/Feature/Societario/ContextoSocietarioTest.php`

**Interfaces — Produces:** `ContextoSocietarioService::paraSociedade(Sociedade $s): array`
— `{sociedade: {razao_social, cnpj, nire, tipo, endereco, objeto, capital...}, quadro: [...],
administracao: [...], versao_vigente: {numero, ato, data}, ultimos_atos: [...]}`, tudo já
formatado em pt-BR e pronto para virar prompt; `::textoDaVersaoVigente(Sociedade): ?string`
— extrai o texto do documento `registrado` do ato da versão vigente (PDF via
`analisarDocumento`, DOCX via PhpWord como em `analisar_arquivo`, truncando em 12000
caracteres como o padrão da casa). `config('societario_documentos')` com os 11 tipos do
§16.2: `rotulo`, `tipo_ato`, `campos_deliberacao` (nome, rótulo, tipo, obrigatório),
`prompt_base`.

- [ ] TDD: contexto traz só vigentes e a versão certa; sociedade sem versão devolve
  `versao_vigente = null`; extração de DOCX e de PDF; catálogo com os 11 tipos e o
  `tipo_ato` de cada um batendo com as constantes de `AtoSocietario`. Commit
  `feat(societario): catalogo de documentos e contexto para geracao`.

## Tarefa 3: Geração de alteração com IA

**Files:**
- Create: `backend/database/migrations/2026_09_08_100002_create_ato_geracoes_ia_table.php`,
  `backend/app/Models/Societario/AtoGeracaoIa.php`,
  `backend/app/Services/Societario/GeracaoDocumentoIaService.php`,
  `backend/app/Http/Controllers/Empresa/Societario/GeracaoIaController.php`
- Modify: `backend/config/ia.php` (ação `societario_gerar_alteracao`, 5 créditos),
  `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/GeracaoIaTest.php`

**Interfaces — Produces:**
`GeracaoDocumentoIaService::propor(Sociedade $s, string $tipoAlteracao, string $instrucao, User $u): array`
→ `{geracao_id, alteracoes: [...], minuta_html, pendencias: [...], versao_base: {...}}`.
Chama `IaExecutor::executar($empresaId, $u, 'societario_gerar_alteracao', fn($ai) => ...)`.
O prompt exige resposta **em JSON** com esse formato; o serviço valida o JSON contra o
contrato de `dados_depois` da Fatia A **antes** de devolver (JSON inválido → 422
`resposta_ia_invalida`, com a geração gravada mesmo assim para auditoria).
Rotas: `POST societario/sociedades/{s}/geracoes` (propor),
`GET societario/geracoes/{g}` (reler), `POST societario/geracoes/{g}/aprovar`
(cria/usa ato, grava alterações com `origem='ia'`, converte minuta em DOCX e vincula como
`papel=minuta, origem=ia`), `POST societario/geracoes/{g}/regenerar` (nova chamada com
instrução ajustada; a anterior permanece).

- [ ] TDD (com `Http::fake` da OpenAI devolvendo JSON fixo): critérios 4, 5, 7, 8, 9 —
  sociedade sem versão vigente → 422 `sem_versao_vigente`; alterações passam por
  `AlteracaoRequest` (proposta inválida → 422 e nenhum registro); aprovar cria ato em
  rascunho com `versao_base_id`, alterações `origem=ia` e minuta vinculada; regenerar
  preserva a anterior; `ato_geracoes_ia` guarda instrução, modelo, versão-base e
  `ia_consumo_id`. Commit `feat(societario): geracao de alteracao contratual por IA`.

## Tarefa 4: Conferência registrado × minuta

**Files:**
- Create: `backend/database/migrations/2026_09_08_100003_create_ato_conferencias_table.php`,
  `backend/app/Models/Societario/AtoConferencia.php`,
  `backend/app/Services/Societario/ConferenciaRegistroService.php`
- Modify: `backend/config/ia.php` (`societario_conferir_registro`, 5),
  `backend/app/Http/Controllers/Empresa/Societario/AtoController.php` (ação + `show` devolve a última conferência), `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/ConferenciaTest.php`

**Interfaces — Produces:**
`ConferenciaRegistroService::conferir(AtoSocietario $ato, User $u): AtoConferencia` —
extrai o texto dos documentos `minuta` (maior versão) e `registrado` (maior versão), manda
os dois à IA pedindo JSON `{resumo, divergencias_texto: [{trecho_minuta, trecho_registrado, comentario}], divergencias_estruturadas: [{campo, valor_registrado, valor_base, comentario}]}`;
grava e devolve. Rota `POST societario/atos/{a}/conferir` (`societario.editar`), 422
`documentos_ausentes` sem os dois papéis.

- [ ] TDD: critérios 10, 11, 12 — conferência grava e não muda status/versão; sem minuta ou
  sem registrado → 422; `AtoController::show` devolve `ultima_conferencia` para a tela de
  validação avisar. Commit `feat(societario): conferencia do registrado contra a minuta`.

## Tarefa 5: Atas a partir da obrigação

**Files:**
- Modify: `backend/app/Services/Societario/GeracaoDocumentoIaService.php` (método novo),
  `backend/app/Http/Controllers/Empresa/Societario/ObrigacaoController.php`,
  `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/GeracaoPorObrigacaoTest.php`

**Interfaces — Produces:**
`GeracaoDocumentoIaService::paraObrigacao(ObrigacaoSocietaria $o, array $deliberacao, User $u): array`
— escolhe o tipo de documento pelo `tipo` da obrigação (mapa em
`config/societario_documentos.php`), monta o contexto da sociedade, exige os
`campos_deliberacao` do catálogo (faltando → 422 `deliberacao_incompleta` nomeando os
campos), e segue o mesmo caminho da T3. Rotas:
`GET societario/obrigacoes/{o}/documentos-disponiveis` (tipo + campos exigidos),
`POST societario/obrigacoes/{o}/gerar-documentos`. Ao aprovar, o ato criado é vinculado em
`obrigacoes_societarias.ato_id`; concluir o ato devolve na resposta que a obrigação pode ser
concluída (a conclusão continua explícita).

- [ ] TDD: critérios 13, 14. Commit `feat(societario): geracao de atas a partir da obrigacao`.

## Tarefa 6: Front — Nova Alteração com IA e revisão comparativa

**Files:**
- Create: `frontend/src/Empresa/pages/Societario/NovaAlteracaoIaPage.tsx`,
  `frontend/src/Empresa/components/Societario/{InstrucaoIaForm,RevisaoComparativa,MinutaPreview}.tsx`
- Modify: `societarioApi.ts`, `SociedadeFichaPage.tsx` (botão), `AtoDetalhePage.tsx` (botão no rascunho), `EmpresaApp.tsx`

- [ ] Fluxo em três passos numa página: instrução (tipo + texto livre + aviso de qual
  versão será a base) → **revisão** (tabela Campo · Atual · Proposto + prévia da minuta com
  as cláusulas alteradas destacadas + lista de pendências que a IA não soube preencher) →
  ações Voltar, Editar instruções, Regenerar, Aprovar e gerar Word. Erros 422 com o texto
  do backend; `sem_versao_vigente` explica que é preciso validar um ato antes. Botão só com
  `societario.gerar_documentos`. `npm run build` verde. Commits por etapa.

## Tarefa 7: Front — conferência e atas por obrigação

**Files:**
- Create: `frontend/src/Empresa/components/Societario/{ConferenciaPainel,GerarDocumentosModal}.tsx`
- Modify: `AtoDetalhePage.tsx` (ação "Conferir com a minuta" + painel de divergências +
  aviso no `ValidarAtoModal`), `ObrigacaoDetalhePage.tsx` (ação "Gerar documentos"),
  `societarioApi.ts`

- [ ] Painel de conferência com as duas listas (texto e campos), cada divergência mostrando
  o que o registrado diz e o que a base estruturada tem; o `ValidarAtoModal` ganha o aviso
  quando houver divergência estruturada — sem bloquear, porque a decisão é humana. Modal de
  "Gerar documentos" pedindo só os campos de deliberação do catálogo. `npm run build` verde.

## Tarefa 8: Verificação em staging (coordenador)

- [ ] Push → deploy; conferir migrations `2026_09_08_*`; roteiro: empresa com chave própria
  usa a própria (sem débito) e empresa da plataforma debita; gerar alteração de endereço a
  partir da versão vigente, revisar, aprovar, ver o ato criado com a minuta; anexar um
  "registrado" divergente e conferir; gerar ata a partir de uma obrigação de aprovação de
  contas. Produção só com confirmação explícita.

---

## Ordem e dependências

T1 → T2 → T3 → T4 → T5 (backend, serial). T6 depois da T3; T7 depois da T5. T8 ao final.
