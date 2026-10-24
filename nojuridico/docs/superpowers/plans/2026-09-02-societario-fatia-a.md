# Módulo Societário — Fatia A — Plano de Implementação

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Implementadores: modelo **Opus** (decisão do usuário). Passos usam checkboxes (`- [ ]`).

**Goal:** Entregar o "livro societário" base: sociedades (como Partes PJ), participações e
administração temporais, pessoas com papéis derivados, atos com workflow de 8 estados,
documentos por papel (minuta/assinado/registrado), versões societárias e a validação que
aplica alterações estruturadas.

**Architecture:** 7 tabelas novas + 1 trilha append-only, todas por `empresa_id`; nenhuma
coluna nova em `partes`. Serviços: `AtoWorkflowService` (transições com guardas),
`AtoValidacaoService` (aplica alterações numa transação e promove versão), `PapeisService`
(papéis derivados). Front: 5 páginas novas sob o menu SOCIETÁRIO usando `Tabs` da UI e
um componente `Timeline` novo e reutilizável.

**Tech Stack:** Laravel 12 (backend/), React 19 + Vite (frontend/), MySQL (testes via
`backend/testar.sh`), `xlsx` client-side para exportação.

**Spec:** `docs/superpowers/specs/2026-09-02-societario-fatia-a.md` — em conflito, a spec
manda. Fonte primária: docx do cliente (§§ citados na spec).

## Global Constraints

- Testes SEMPRE em foreground via `backend/testar.sh <arquivo>` e depois
  `backend/testar.sh` (suíte inteira); um comando por vez; nunca em background. Um
  implementador de backend por vez.
- Nunca `php artisan config:cache`. Nunca segredo em log/teste/commit.
- Fonte oficial da posição societária = último ato **registrado e validado**. Nenhum
  fluxo altera participação/administração/versão vigente fora de `AtoValidacaoService`
  (exceto o cadastro manual explícito da fatia A, que grava `ato_origem_id = null`).
- Registros temporais nunca são editados depois de encerrados nem deletados; histórico é
  imutável; ato `concluido` não é cancelado nem excluído.
- Toda tabela nova tem `empresa_id`, escopo por empresa em toda query (404 para id alheio),
  trait `Auditable` (`backend/app/Traits/Auditable.php`) nos models.
- Habilidades: `societario.visualizar/cadastrar/editar/excluir` (gerados pelo seeder) +
  `societario.gerar_documentos`, `societario.aprovar_minutas`,
  `societario.validar_registros` (manuais no seeder). Prefixo mapeado em
  `PermissaoService::MAPA_MODULO_PLANO['societario'] = 'societario'`.
- Front: tokens `--primary: #0A05A1`, radius 0.625rem; `Tabs` de
  `frontend/src/components/ui/tabs.tsx`; padrão de página = `ArquivosPage`/`PageHeader`.
- Migrations com prefixo `2026_09_02_2xxxxx`. Commits pequenos em pt-BR
  (`feat(societario): ...`), backend e front separados.

---

## Tarefa 1: Fundação — módulo, migrations, models, permissões

**Files:**
- Create: `backend/database/migrations/2026_09_02_200000_create_sociedades_table.php`,
  `..._200001_create_participacoes_societarias_table.php`,
  `..._200002_create_administracoes_societarias_table.php`,
  `..._200003_create_atos_societarios_table.php`,
  `..._200004_create_versoes_societarias_table.php`,
  `..._200005_create_ato_documentos_table.php`,
  `..._200006_create_alteracoes_societarias_table.php`,
  `..._200007_create_ato_eventos_table.php`;
  models `backend/app/Models/Societario/{Sociedade,ParticipacaoSocietaria,AdministracaoSocietaria,AtoSocietario,VersaoSocietaria,AtoDocumento,AlteracaoSocietaria,AtoEvento}.php`
- Modify: `backend/app/Models/Plano.php:11-21` (`MODULOS_DISPONIVEIS` += `'societario'`),
  `backend/app/Services/PermissaoService.php:26-33` (mapa),
  `backend/database/seeders/HabilidadeSeeder.php:12-45` (módulo + 3 extras),
  `frontend/src/Admin/pages/PlanoFormPage.tsx:38-40` (item `{ id: 'societario', label: 'Societário' }`),
  `backend/app/Models/Parte.php` (relações `sociedade()`, `participacoes()`, `administracoes()`)
- Test: `backend/tests/Feature/Societario/FundacaoTest.php`; ampliar
  `backend/tests/Feature/CatalogoDeModulosTest.php`

**Interfaces:**
- Produces: as 8 tabelas exatamente como a spec (colunas, enums, FKs, índices);
  `Sociedade::parte()`, `::participacoes()`, `::administracoes()`, `::atos()`, `::versoes()`,
  `::versaoVigente(): ?VersaoSocietaria`; scopes `vigentes()`/`historico()` em participações e
  administrações (`status`); `AtoSocietario::STATUS_*` (9 constantes na ordem da spec) e
  `TIPOS` (16); `AtoEvento::registrar(AtoSocietario $ato, ?User $u, string $tipo, ?string $de, ?string $para, ?string $descricao, ?array $dados): self`
  com trava append-only no `booted()` (padrão `NotificacaoExtrajudicialEvento`);
  numeração `ATO-{ano}-{seq:04d}` por empresa no `creating` (padrão `Procuracao::boot`,
  `backend/app/Models/Procuracao.php:40-50`) e `ordem` = `max(ordem)+1` na sociedade.

- [ ] **Passo 1: teste que falha** — `FundacaoTest`: migrations sobem; `Sociedade::create`
  com `parte_id` de Parte PJ; unique de `parte_id`; `AtoSocietario::create` gera `numero`
  `ATO-2026-0001` e `0002`; `ordem` 1,2 por sociedade; `AtoEvento` não aceita update/delete
  (LogicException); `Plano::MODULOS_DISPONIVEIS` contém `societario`; seeder cria as 7
  habilidades; `CatalogoDeModulosTest` afirma prefixo `societario` → módulo `societario`.
- [ ] **Passo 2: falhar. Passo 3: implementar** migrations (enums como `string` com
  validação no model/Request — padrão da casa em `notificacoes_extrajudiciais`, ou `enum`
  MySQL; escolha string + constantes), models com `$fillable`, casts (`dados_antes/depois`
  json, datas), `Auditable`, relações. `Sociedade` accessor `capital_a_integralizar`.
- [ ] **Passo 4: verde + suíte + commit** `feat(societario): fundacao do modulo (tabelas, models, plano e habilidades)`

## Tarefa 2: Sociedades — CRUD, ficha, visão geral

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/SociedadeController.php`,
  `backend/app/Http/Requests/Empresa/Societario/SociedadeRequest.php`,
  `backend/app/Services/Societario/SociedadeService.php`
- Modify: `backend/routes/api.php` (grupo `empresa` linha 262: sub-prefixo `societario`)
- Test: `backend/tests/Feature/Societario/SociedadeTest.php`

**Interfaces:**
- Consumes: T1.
- Produces: rotas `GET societario/visao-geral`, `GET|POST societario/sociedades`,
  `GET|PUT|DELETE societario/sociedades/{sociedade}`, `GET societario/sociedades/{sociedade}/ficha`.
  `SociedadeService::criar(int $empresaId, array $dados, User $u): Sociedade` — resolve
  Parte por CNPJ (`Parte::where('empresa_id')->where('tipo','pj')->where('documento', $cnpjSoDigitos)`)
  ou cria com `razao_social` obrigatória; `::indicadores(int $empresaId): array`
  `{sociedades, socios, administradores, atos_em_andamento}` (sócios/administradores =
  Partes distintas com registro vigente).

- [ ] Passos TDD cobrindo critérios 1 (gates por rota com `negarSemPermissao`), 3, 5
  (busca por nome de sócio/administrador via `whereHas` nas relações vigentes), DELETE
  com atos → 422 `possui_atos` (usar inativar), ficha devolve dados da Parte + sociedade +
  sócios/admins vigentes + último ato + versão vigente; index paginado com filtros
  `status`, `busca`. Commit `feat(societario): sociedades (crud, ficha, visao geral)`.

## Tarefa 3: Participações e administração (temporais) + posição na data

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/{ParticipacaoController,AdministracaoController}.php`,
  `backend/app/Services/Societario/QuadroService.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/QuadroTest.php`

**Interfaces:**
- Produces: `QuadroService::somaVigente(Sociedade): float`, `::fecha(Sociedade): bool`
  (tolerância 0,01), `::posicaoNaData(Sociedade, Carbon $data): array{participacoes, administracoes}`
  (registros com `data_inicio <= data` e (`data_fim IS NULL` ou `data_fim > data`));
  `::encerrar(ParticipacaoSocietaria|AdministracaoSocietaria $r, Carbon $dataFim, ?AtoSocietario $ato): void`.
  Rotas: `GET|POST sociedades/{s}/participacoes` (`?historico=1`), `PUT|DELETE participacoes/{p}`
  (DELETE só sem `ato_origem_id` e vigente — registro criado manualmente por engano),
  `POST participacoes/{p}/encerrar {data_fim}`; idem `administracoes`;
  `GET sociedades/{s}/posicao?data=`. Respostas de listagem trazem `soma_percentual` e `quadro_fecha`.

- [ ] Passos TDD: critérios 7, 8 (PUT em encerrada → 422 `registro_encerrado`; campos
  `data_inicio`/`ato_origem_id` imutáveis mesmo em vigente), 9, e "sociedade como sócia"
  (critério 4: `socio_parte_id` = `parte_id` de outra Sociedade da mesma empresa, com
  bloqueio de autoparticipação → 422). Commit `feat(societario): quadro societario e administracao temporais`.

## Tarefa 4: Atos — CRUD, workflow, documentos

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/{AtoController,AtoDocumentoController}.php`,
  `backend/app/Services/Societario/AtoWorkflowService.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/AtoTest.php`

**Interfaces:**
- Produces: `AtoWorkflowService::transicionar(AtoSocietario $ato, string $para, User $u, ?string $motivo): AtoSocietario`
  — permite próximo/anterior na ordem `STATUS_ORDEM`, nunca para `concluido` (só T5),
  guardas: `registrado` exige `data_registro` e `documentos()->where('papel','registrado')->exists()`;
  `aguardando_assinatura` exige habilidade `societario.aprovar_minutas` (checada no controller);
  `::cancelar(AtoSocietario, User, string $motivo)` — recusa `concluido`; grava `AtoEvento`
  em toda transição. Rotas: `GET|POST sociedades/{s}/atos`, `GET|PUT atos/{a}`,
  `POST atos/{a}/transicao {para, motivo?}`, `POST atos/{a}/cancelar {motivo}`,
  `POST atos/{a}/documentos` (multipart `papel` ∈ assinado|registrado|anexo, `arquivo`
  ≤ 25 MB pdf/docx/jpg/png; grava em disco da empresa `societario/{sociedade}/{ato}/`,
  `hash_sha256` = `hash_file('sha256')`, `versao` = max+1 do papel),
  `POST atos/{a}/minuta {documento_id}` (vincula um Documento existente da empresa como
  `papel = minuta`, `origem = gerado`) — a geração a partir de modelo usa o fluxo
  existente do módulo Documentos e depois vincula; `GET atos/{a}/documentos/{d}/download`,
  `DELETE atos/{a}/documentos/{d}` (só `anexo`). `PUT atos/{a}` bloqueado em `concluido`/`cancelado`.

- [ ] Passos TDD: critérios 10, 11, 12, 13, 14, 20 (eventos). Commit
  `feat(societario): atos com workflow, documentos por papel e trilha`.

## Tarefa 5: Alterações estruturadas + validação do registro + versões (núcleo §15)

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/{AlteracaoController,VersaoController}.php`,
  `backend/app/Services/Societario/AtoValidacaoService.php`
- Modify: `backend/routes/api.php`, `AtoController` (rota `validar`)
- Test: `backend/tests/Feature/Societario/ValidacaoTest.php`

**Interfaces:**
- Consumes: `QuadroService`, `AtoWorkflowService`, `AtoEvento::registrar`.
- Produces: `AtoValidacaoService::validar(AtoSocietario $ato, User $u): VersaoSocietaria|null`:

```php
public function validar(AtoSocietario $ato, User $u): ?VersaoSocietaria
{
    $this->assertPreCondicoes($ato); // status registrado, doc registrado, sociedade ativa
    return DB::transaction(function () use ($ato, $u) {
        $sociedade = $ato->sociedade()->lockForUpdate()->first();
        $data = $ato->data_registro;
        foreach (self::ORDEM_APLICACAO as $tipo) {
            foreach ($ato->alteracoes()->where('tipo', $tipo)->get() as $alt) {
                $alt->dados_antes ??= $this->snapshot($sociedade, $tipo);
                $this->aplicar($sociedade, $alt, $ato, $data); // encerra vigentes + cria novos
                $alt->aplicada_em = now(); $alt->save();
            }
        }
        if (! $this->quadro->fecha($sociedade->fresh())) {
            throw new QuadroNaoFechaException($this->quadro->somaVigente($sociedade));
        }
        $versao = null;
        if (in_array($ato->tipo_ato, self::TIPOS_QUE_VERSIONAM, true)) {
            VersaoSocietaria::where('sociedade_id', $sociedade->id)->where('situacao', 'vigente')
                ->update(['situacao' => 'historica', 'vigente_ate' => $data]);
            $versao = VersaoSocietaria::create([... 'numero' => $proximo, 'situacao' => 'vigente', 'vigente_desde' => $data ...]);
            $ato->versao_resultante_id = $versao->id;
        }
        $ato->forceFill(['status' => 'concluido', 'validado_por' => $u->id, 'validado_em' => now()])->save();
        AtoEvento::registrar($ato, $u, 'validado', 'registrado', 'concluido', null, ['versao' => $versao?->numero]);
        return $versao;
    });
}
```

  `ORDEM_APLICACAO = [razao_social, nome_fantasia, endereco, objeto_social, capital, quadro_societario, administracao]`;
  `TIPOS_QUE_VERSIONAM = [constituicao, alteracao_contratual, transformacao, incorporacao, fusao, cisao]`.
  `aplicar()` por tipo conforme o contrato de `dados_depois` da spec: quadro/administração
  encerram TODOS os vigentes (`QuadroService::encerrar` com `ato_encerramento_id`) e
  criam a lista completa com `ato_origem_id = ato`, `data_inicio = data`; endereço/razão/
  fantasia atualizam a Parte da sociedade; capital atualiza a sociedade; `outro` não
  aplica. `QuadroNaoFechaException` → 422 `{"erro":"quadro_nao_fecha","soma":...}` no
  handler (`bootstrap/app.php`, padrão de `CreditosIaEsgotadosException`).
  Rotas: `GET|POST atos/{a}/alteracoes`, `PUT|DELETE alteracoes/{alt}` (bloqueio após
  `aplicada_em`), `POST atos/{a}/validar` (habilidade `validar_registros`),
  `GET sociedades/{s}/versoes`, `GET versoes/{v}`.

- [ ] Passos TDD: critérios 15, 16 (incl. rollback total quando quadro ≠ 100% — asserte
  que participações antigas continuam vigentes e não existe versão nova), 17, 18, 19
  (validar dois atos em sequência: sempre 1 vigente; tentar validar ato com
  `versao_base_id` diferente da vigente atual → 422 `versao_base_desatualizada`), 20.
  Commit `feat(societario): validacao do ato registrado aplica alteracoes e promove versao`.

## Tarefa 6: Pessoas — papéis derivados e ficha cruzada

**Files:**
- Create: `backend/app/Http/Controllers/Empresa/Societario/PessoaController.php`,
  `backend/app/Services/Societario/PapeisService.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Societario/PessoaTest.php`

**Interfaces:**
- Produces: `PapeisService::papeis(Parte $p): array` — subconjunto de
  `['socio','administrador','diretor','conselheiro','representante','procurador']` a partir de:
  participações vigentes (sócio), administrações vigentes por cargo (administrador/
  diretor(_presidente)/conselheiro/presidente_conselho→conselheiro), `representante_legal_nome`
  preenchido na própria Parte PJ (representante), `Procuracao::where('outorgado_id')->where('ativo')`
  (procurador). Rotas: `GET societario/pessoas` (Partes da empresa com `papeis`,
  `qtd_sociedades`, busca, filtro por papel), `GET societario/pessoas/{parte}` (ficha:
  sociedades com percentual vigente, cargos vigentes, atos relacionados via
  `ato_origem_id`/`ato_nomeacao_id`, histórico de participações encerradas).

- [ ] Passos TDD: critério 6 e 4 (sociedade aparece como pessoa PJ com papel sócio
  quando participa de outra). Commit `feat(societario): pessoas com papeis derivados e ficha cruzada`.

## Tarefa 7: Front — menu, Visão Geral, Sociedades, Ficha

**Files:**
- Create: `frontend/src/Empresa/pages/Societario/{VisaoGeralPage,SociedadesPage,SociedadeFichaPage}.tsx`,
  `frontend/src/Empresa/services/societarioApi.ts` (funções tipadas por rota),
  `frontend/src/Empresa/components/Societario/{SociedadeForm,ParticipacaoForm,AdministracaoForm}.tsx`
- Modify: `frontend/src/Empresa/components/EmpresaLayout.tsx` (item SOCIETÁRIO, `moduloPlano: 'societario'`, filhos Visão Geral/Sociedades/Pessoas/Atos), `frontend/src/Empresa/EmpresaApp.tsx` (rotas `/societario`, `/societario/sociedades`, `/societario/sociedades/:id`)

**Interfaces:** consome T2–T3.

- [ ] Visão Geral: 4 `MetricCard`s + 2 cards desabilitados "Obrigações — fatia B";
  tabela de sociedades (capital, sócios, admins, último ato, status) com link para a
  ficha; últimos atos; "+ Nova Sociedade" (modal `SociedadeForm`: CNPJ com busca de
  Parte existente → mostra "vincular a X" ou pede razão social); "Exportar" XLSX
  client-side (padrão `xlsx` de ArquivosPage).
- [ ] Sociedades: tabela §5, busca, filtro status/pendências (pendências = 0 nesta fatia).
- [ ] Ficha: `Tabs` Visão Geral / Sócios / Administração / Atos e Versões / Documentos,
  abas Obrigações e Regras desabilitadas com tooltip "disponível na próxima entrega".
  Sócios/Administração: tabela de vigentes + toggle "mostrar histórico" + botões
  adicionar/encerrar (modal com data_fim) + badge de soma do quadro (verde 100% / âmbar).
  Atos e Versões: linha de versões V1..Vn (componente `Timeline` da T8 — se a T8 ainda
  não existir quando esta rodar, crie `frontend/src/components/ui/timeline.tsx` aqui com
  a API `<Timeline itens={[{titulo, subtitulo?, data, status?: 'ok'|'pendente'|'atual', descricao?}]} />` e a T8 reusa).
  Documentos: lista dos `ato_documentos` por papel com download.
- [ ] `npm run build` verde. Commits por página.

## Tarefa 8: Front — Atos (detalhe/workflow/validação), Pessoas, Timeline; verificação

**Files:**
- Create: `frontend/src/Empresa/pages/Societario/{AtosPage,AtoDetalhePage,PessoasPage,PessoaFichaPage}.tsx`,
  `frontend/src/components/ui/timeline.tsx` (se não criado na T7),
  `frontend/src/Empresa/components/Societario/{AtoWorkflowStepper,AlteracaoForm,ValidarAtoModal}.tsx`
- Modify: `EmpresaApp.tsx` (rotas `/societario/atos`, `/societario/atos/:id`, `/societario/pessoas`, `/societario/pessoas/:parteId`), `SociedadeFichaPage` (botão "+ Novo ato")

**Interfaces:** consome T4–T6.

- [ ] Atos: lista (sociedade, tipo, número, status, datas) com filtros; detalhe com
  `AtoWorkflowStepper` (8 estados; botões avançar/voltar conforme guarda — mensagens de
  422 do backend exibidas; "Aprovar minuta" só com `aprovar_minutas`; cancelar com motivo);
  documentos por papel (upload com progresso; minuta: "Vincular documento existente" +
  "Abrir no editor" → rota do editor de Documentos); alterações estruturadas
  (`AlteracaoForm` por tipo — quadro/administração editam a LISTA COMPLETA resultante
  pré-preenchida com os vigentes); `ValidarAtoModal` (resumo por alteração
  antes→depois, soma do quadro resultante, aviso "isto tornará o ato a versão vigente"),
  `Timeline` dos eventos.
- [ ] Pessoas: lista com chips de papéis e contagem; ficha cruzada.
- [ ] `npm run build` verde; commits por página.
- [ ] **Verificação em staging (coordenador):** push → deploy; `db:seed --class=HabilidadeSeeder`;
  incluir `societario` no plano de staging via admin; roteiro: criar sociedade (CNPJ novo
  e CNPJ de Parte existente), 2 sócios 60/40, 1 administrador, ato de constituição com
  upload de registrado → validar → V1; alteração contratual de quadro 70/30 → validar →
  V2 e histórico preservado; pessoa PJ como sócia; posição na data anterior. Produção só
  com confirmação explícita.

---

## Ordem e dependências

T1 → T2 → T3 → T4 → T5 → T6 (backend, serial) → T7 → T8 (front; T7 pode começar quando
T3 terminar, em paralelo com T4–T6, pois não usa o sandbox de testes).
