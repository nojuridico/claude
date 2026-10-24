# Gestão de Notificações — Plano de Implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development
> (recommended) ou superpowers:executing-plans para implementar tarefa a tarefa.
> Passos usam checkboxes (`- [ ]`).

**Goal:** Completar o módulo de notificação extrajudicial: sincronização de status
GreenSign, permissões, avisos internos, anexos, responsável, leituras derivadas,
exportações e consertos — lacunas L1–L8 da spec.

**Architecture:** Serviço de sincronização único chamado pelas três portas que atualizam
o envio AR; habilidades novas gateando o controller existente; avisos via tabela
`notificacoes` com coluna de vínculo nova; derivados como accessors no model. Nada de
tabela nova além de uma coluna em `notificacoes`.

**Tech Stack:** Laravel 12 (backend/), React 19 + Vite (frontend/), MySQL (testes via
`backend/testar.sh`), dompdf, ZipArchive.

**Spec:** `docs/superpowers/specs/2026-08-30-gestao-de-notificacoes.md` — em conflito, a
spec manda.

## Global Constraints

- Testes SEMPRE em foreground via `backend/testar.sh <arquivo>` e depois
  `backend/testar.sh` (suíte inteira); um comando por vez; nunca em background.
- Nunca `php artisan config:cache`. Nunca credencial/`api_key`/`client_secret` em log,
  teste, resposta ou commit.
- `NotificacaoExtrajudicialEvento` é append-only (trava no model): nunca update/delete;
  correção = evento novo.
- `status_tecnico` só transiciona para frente: enviada/reenviada → entregue → aberta;
  `com_erro` a qualquer momento a partir de enviada/reenviada; encerrada não muda.
- Prazos em dias corridos.
- Habilidades: `.visualizar` = ler; `.editar` = retorno/cumprimento/anexos;
  `.gerenciar` = store/reenviar/encerrar/responsável. Owner sempre pode.
- Front: tokens `--primary: #0A05A1`, radius 0.625rem; reutilizar componentes das
  próprias telas do módulo.
- Commits pequenos em pt-BR (`feat(notif-extra): ...` / `fix(notif-extra): ...`).

---

## Tarefa 1: Sincronização GreenSign → notificação (L1)

**Files:**
- Create: `backend/app/Services/NotificacaoExtrajudicialSyncService.php`
- Modify: `backend/app/Console/Commands/SincronizarStatusArDigital.php` (após
  `sincronizarEnvio`), `backend/app/Http/Controllers/Empresa/GreenSignController.php`
  (`atualizarStatus` e `baixarLaudo`, após atualizarem o envio)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/SincronizacaoTest.php`

**Interfaces:**
- Consumes: `DocumentoArDigitalEnvio->destinatarios` (array de
  `{nome, email, status: enviado|entregue|visualizado|erro, entregue_em, visualizado_em, laudo_url}`),
  `NotificacaoExtrajudicial` (constantes de status, `registrarEvento()`,
  `estaEncerrada()`), `DocumentoArDigitalEnvio::notificacaoExtrajudicial()` — atenção:
  o vínculo real é 1 envio → N notificações (uma por destinatário); use
  `NotificacaoExtrajudicial::where('ar_digital_envio_id', $envio->id)`.
- Produces: `NotificacaoExtrajudicialSyncService::sincronizar(DocumentoArDigitalEnvio $envio): void`
  — Tarefa 3 pendura avisos nos mesmos pontos de transição via callback opcional
  `sincronizar($envio, ?callable $aoTransicionar = null)`; o callable recebe
  `(NotificacaoExtrajudicial $n, string $evento)` com
  `$evento ∈ {entrega_confirmada, abertura_confirmada, erro_envio, prazo_iniciado}`.

- [ ] **Passo 1: teste que falha** — casos mínimos (factories/fixtures diretos no
  banco, padrão dos testes existentes de `Ia/`):

```php
public function test_entrega_persiste_status_e_evento(): void
{
    [$envio, $n] = $this->criarEnvioComNotificacao(regra: 'contado_envio', destStatus: 'entregue');

    NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

    $n->refresh();
    $this->assertSame('entregue', $n->status_tecnico);
    $this->assertNotNull($n->status_tecnico_atualizado_em);
    $this->assertSame(1, $n->eventos()->where('tipo_evento', 'entrega_confirmada')->count());
}

public function test_visualizado_vira_aberta_e_nao_volta(): void      // aberta → sync com 'entregue' não regride
public function test_erro_no_destinatario_vira_com_erro(): void
public function test_backfill_data_limite_contado_entrega(): void
{
    // prazo_dias=10, entregue_em=2026-09-01 → data_limite=2026-09-11 + evento prazo_iniciado
    // segundo sync: data_limite intacta, evento não duplica
}
public function test_backfill_contado_abertura_usa_visualizado_em(): void
public function test_encerrada_nao_e_tocada(): void
public function test_idempotente_sem_evento_duplicado(): void
public function test_casamento_por_email_e_case_insensitive(): void
```

- [ ] **Passo 2: rodar e ver falhar** — `backend/testar.sh tests/Feature/NotificacaoExtrajudicial/SincronizacaoTest.php`

- [ ] **Passo 3: implementar o serviço**

```php
class NotificacaoExtrajudicialSyncService
{
    private const ORDEM = ['gerada' => 0, 'com_erro' => 0, 'enviada' => 1, 'reenviada' => 1, 'entregue' => 2, 'aberta' => 3];

    public static function sincronizar(DocumentoArDigitalEnvio $envio, ?callable $aoTransicionar = null): void
    {
        $porEmail = collect($envio->destinatarios ?? [])
            ->keyBy(fn ($d) => mb_strtolower(trim($d['email'] ?? '')));

        $notificacoes = NotificacaoExtrajudicial::where('ar_digital_envio_id', $envio->id)->get();

        foreach ($notificacoes as $n) {
            if ($n->estaEncerrada()) { continue; }
            $dest = $porEmail->get(mb_strtolower(trim($n->destinatario_email ?? '')));
            if (! $dest) { continue; }

            $novo = match ($dest['status'] ?? null) {
                'entregue' => NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
                'visualizado' => NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA,
                'erro' => NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO,
                default => null,
            };
            // com_erro so a partir de enviada/reenviada; entregue/aberta so para frente
            // (comparar via self::ORDEM; erro nao rebaixa entregue/aberta)
            // ... transicao + status_tecnico_atualizado_em + registrarEvento(tipo, null, descricao)
            // backfill: regra contado_entrega usa $dest['entregue_em']; contado_abertura usa
            // $dest['visualizado_em']; so quando data_limite === null e prazo_dias !== null:
            //   $n->data_limite = Carbon::parse($marco)->addDays($n->prazo_dias)->toDateString();
            //   registrarEvento('prazo_iniciado', null, "Prazo iniciado em {$marco}...")
            // $aoTransicionar && $aoTransicionar($n, $evento) em cada transicao real
        }
    }
}
```

  A idempotência vem da comparação: só grava evento quando o status efetivamente mudou
  (ou quando `data_limite` acabou de ser preenchida).

- [ ] **Passo 4: ligar as três portas** — em `SincronizarStatusArDigital::handle` logo
  após `$service->sincronizarEnvio($envio)`; em `GreenSignController::atualizarStatus` e
  `baixarLaudo` após persistirem `destinatarios`. Sempre
  `NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh())`.

- [ ] **Passo 5: rodar o teste (verde), depois a suíte inteira, commitar**
  `feat(notif-extra): sincroniza status e prazo da notificacao com o envio GreenSign`

## Tarefa 2: Permissões (L2)

**Files:**
- Modify: `backend/database/seeders/HabilidadeSeeder.php`,
  `backend/app/Services/PermissaoService.php:26-33` (MAPA_MODULO_PLANO),
  `backend/app/Http/Controllers/Empresa/NotificacaoExtrajudicialController.php` (todos os
  métodos), `backend/app/Http/Controllers/Empresa/GreenSignController.php` (`baixarLaudo`)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/PermissoesTest.php`; ampliar
  `backend/tests/Feature/CatalogoDeModulosTest.php`

**Interfaces:**
- Consumes: `negarSemPermissao($request, 'habilidade')` (padrão do GreenSignController),
  `PermissaoService::MAPA_MODULO_PLANO`.
- Produces: habilidades `notificacoes_extrajudiciais.visualizar|editar|gerenciar` — as
  Tarefas 4, 5 e 7 gateiam rotas novas com elas.

- [ ] **Passo 1: teste que falha** — matriz: usuário de grupo sem a habilidade → 403 em
  cada rota (index, dashboard, show / retorno, cumprimento / store, reenviar, encerrar);
  com a habilidade → não-403; owner sem grupo → passa em tudo. Ampliar
  `CatalogoDeModulosTest` afirmando que o prefixo `notificacoes_extrajudiciais` resolve
  para o módulo `greensign` (armadilha da negação silenciosa).
- [ ] **Passo 2: rodar e ver falhar.**
- [ ] **Passo 3: implementar** — seeder: 3 linhas `['nome' => 'notificacoes_extrajudiciais.visualizar']`
  etc.; mapa: `'notificacoes_extrajudiciais' => 'greensign',`; gates:
  `$this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')` em
  index/dashboard/show, `.editar` em registrarRetorno/registrarCumprimento, `.gerenciar`
  em store/reenviar/encerrar. `baixarLaudo` do GreenSignController ganha
  `'arquivos.visualizar'` (consistência com os vizinhos). Rodar o seeder na migration?
  Não — habilidade nova entra por seeder idempotente já existente; o deploy roda
  `db:seed --class=HabilidadeSeeder` (registrar no passo de staging da Tarefa 8).
- [ ] **Passo 4: verde + suíte + commit** `feat(notif-extra): habilidades e gates do modulo`

## Tarefa 3: Avisos internos no sino (L3)

**Files:**
- Create: `backend/database/migrations/2026_08_30_110000_add_notificacao_extrajudicial_to_notificacoes.php`,
  `backend/app/Services/NotificacaoExtrajudicialAvisoService.php`,
  `backend/app/Console/Commands/AlertarPrazosNotificacaoExtrajudicial.php`
- Modify: `backend/app/Models/Notificacao.php` (fillable + deep_link),
  `backend/app/Console/Commands/SincronizarStatusArDigital.php` e
  `backend/app/Http/Controllers/Empresa/GreenSignController.php` (passar o callback),
  `backend/app/Http/Controllers/Empresa/NotificacaoExtrajudicialController.php`
  (disparos em retorno/cumprimento), `backend/routes/console.php` (agendamento diário)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/AvisosTest.php`

**Interfaces:**
- Consumes: `sincronizar($envio, ?callable)` da Tarefa 1; `Notificacao::create([...])`
  (padrão de `AlertarObrigacoesVencendo`); `alertas_config` (json em `empresas`).
- Produces: `NotificacaoExtrajudicialAvisoService::avisar(NotificacaoExtrajudicial $n, string $tipo, string $titulo, string $mensagem, ?int $apenasUserId = null): void`
  — resolve destinatários (responsável + equipe, dedupe; fallback `created_by`;
  `$apenasUserId` para "responsável atribuído"), grava um `Notificacao` por destinatário
  com `notificacao_extrajudicial_id`, `tipo`, `titulo`, `mensagem`, `lida => false`.
  Tipos: `notif_extra_entregue|aberta|erro|prazo|retorno|cumprimento|responsavel`.
  Tarefa 5 usa com `$apenasUserId`.

- [ ] **Passo 1: teste que falha** — deep_link resolve para
  `/notificacoes-extrajudiciais/{id}`; sync com entrega → 1 aviso por membro
  (responsável + 2 de equipe = 3), sem duplicar em novo sync; retorno registrado avisa;
  comando de prazos: `data_limite` em 5/3/1/hoje/ontem gera cada aviso uma vez
  (`dias_antes_vencimento` = 5/3/1/0/-1, dedupe por par notificação+dias);
  `alertas_config['notificacoes_extrajudiciais']['dias'] = [2]` usa 2 no lugar de 5/3/1
  (0 e -1 são sempre obrigatórios, como nas obrigações).
- [ ] **Passo 2: rodar e ver falhar.**
- [ ] **Passo 3: implementar** — migration:
  `$table->foreignId('notificacao_extrajudicial_id')->nullable()->constrained('notificacoes_extrajudiciais')->nullOnDelete();`
  em `notificacoes`. `Notificacao::getDeepLinkAttribute`: branch antes do fallback:
  `if ($this->notificacao_extrajudicial_id) return "/notificacoes-extrajudiciais/{$this->notificacao_extrajudicial_id}";`
  Comando (assinatura `notificacoes-extrajudiciais:alertar-prazos`): varre não encerradas
  com `data_limite NOT NULL`, calcula `diasAte = hoje->diffInDays(data_limite, false)`,
  dispara para `diasAte ∈ limiares ∪ {0}` e para `diasAte < 0` uma única vez (`-1`).
  Agendar `daily()` em `routes/console.php` junto dos alertas existentes. Disparos no
  controller: dentro de `registrarRetorno` (após evento) e `registrarCumprimento`
  (apenas `parcial` e `nao_cumprido`).
- [ ] **Passo 4: verde + suíte + commit** `feat(notif-extra): avisos internos com deep link e alerta de prazos`

## Tarefa 4: Anexos (L4)

**Files:**
- Modify: `backend/app/Http/Controllers/Empresa/NotificacaoExtrajudicialController.php`
  (3 métodos novos), `backend/routes/api.php:421-428` (3 rotas),
  `frontend/src/Empresa/pages/DetalhesNotificacaoExtrajudicialPage.tsx` (aba Documentos)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/AnexosTest.php`

**Interfaces:**
- Consumes: `NotificacaoExtrajudicialAnexo` (model + constantes de tipo já existentes),
  habilidades da Tarefa 2, `Storage` disk usado pelos documentos da empresa (copiar o
  padrão de caminho de `AdocaoModeloService::copiarArquivo` — `empresa_{id}/...`).
- Produces: rotas `POST notificacoes-extrajudiciais/{notificacao}/anexos` (gate
  `.editar`; valida `tipo` in constantes, `titulo` max 150, `arquivo` file, max 20480 KB,
  mimes `pdf,jpg,jpeg,png,webp,docx,xlsx`), `GET .../anexos/{anexo}/download`
  (`.visualizar`), `DELETE .../anexos/{anexo}` (`.editar`).

- [ ] **Passo 1: teste que falha** — upload de `evidencia_cumprimento` cria linha com
  `empresa_id` certo + evento `anexo_adicionado`; download devolve o arquivo; empresa B
  → 404 no download do anexo de A (escopo por empresa do contexto); delete remove
  arquivo do disco e grava `anexo_removido` com título em `dados_antes`; tipo fora da
  lista → 422.
- [ ] **Passo 2: falhar. Passo 3: implementar** (upload com `put` conferido — gravar
  linha só depois do `put` retornar true, padrão OnlyOffice da casa; nome
  `notif_{id}_{time}_{uniqid}.{ext}`). **Passo 4: UI** — aba Documentos: botão
  "Anexar arquivo" (select de tipo + título + file), lista com badge do tipo, download e
  lixeira condicionada à habilidade (o payload do `show` já devolve as habilidades do
  usuário? Se não, condicione pelos códigos de erro — siga o padrão que a tela já usa
  para esconder ações). `npm run build` verde.
- [ ] **Passo 5: verde + suíte + commit** `feat(notif-extra): anexos com trilha de auditoria`

## Tarefa 5: Responsável pós-criação (L5)

**Files:**
- Modify: controller (método `atribuirResponsavel`), `backend/routes/api.php`
  (`PUT notificacoes-extrajudiciais/{notificacao}/responsavel`),
  `DetalhesNotificacaoExtrajudicialPage.tsx` (botão + modal no resumo)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/ResponsavelTest.php`

**Interfaces:**
- Consumes: `NotificacaoExtrajudicialAvisoService::avisar(..., apenasUserId:)` (T3);
  gate `.gerenciar` (T2).
- Produces: evento `responsavel_atribuido` com
  `dados_antes: {responsavel_id: X}` / `dados_depois: {responsavel_id: Y}` — o label já
  existe no front (`EVENTO_LABEL`) e passa a ser real.

- [ ] Passos TDD: atribuir grava responsável + evento antes/depois + aviso só ao novo
  responsável; `responsavel_id: null` remove (evento com depois null, sem aviso);
  usuário sem vínculo ativo com a empresa → 422; sem `.gerenciar` → 403. Front: modal
  com select de usuários ativos da empresa (endpoint de usuários já existe — o modal de
  envio em `ArquivosPage` já lista responsáveis; copie a fonte de dados). Commit
  `feat(notif-extra): atribuir responsavel com auditoria e aviso`.

## Tarefa 6: Derivados — resultado consolidado e retorno no prazo (L6)

**Files:**
- Modify: `backend/app/Models/NotificacaoExtrajudicial.php` (2 accessors), controller
  (`index`/`show`/`dashboard` expõem; `index` aceita filtro `resultado`),
  as 3 páginas do módulo (badge/coluna/filtro)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/ResultadoConsolidadoTest.php`

**Interfaces:**
- Produces: `getResultadoAttribute(): string` —
  `cumprida|cumprimento_parcial|providencia_necessaria|retorno_em_analise|aguardando_retorno`
  (ordem da tabela 6.3 da spec: cumprimento decide primeiro, depois retorno);
  `getRetornoNoPrazoAttribute(): ?bool` — null sem `data_limite` ou sem retorno;
  `retorno_registrado_em->toDateString() <= data_limite` senão.

- [ ] Passos TDD: os 5 casos da tabela 6.3; retorno em cima do limite = no prazo; filtro
  `?resultado=aguardando_retorno` no index; dashboard usa maior limiar configurado da
  empresa no "vencendo em breve" (default 5 — trocar o `addDays(5)` fixo de
  `NotificacaoExtrajudicialController.php:229` pela leitura do `alertas_config`, mesma
  fonte da T3). Front: badge de `resultado` no Controle e Detalhes (mapa de cor:
  cumprida=verde, parcial=âmbar, providência=vermelho, análise=azul, aguardando=cinza),
  filtro por resultado no lugar do filtro cru de cumprimento (o parâmetro antigo
  permanece aceito no backend). Commit `feat(notif-extra): resultado consolidado e retorno no prazo`.

## Tarefa 7: Controle — ordenação, busca por assunto, PDF e lote (L7)

> Atualização (pptx Ajustes Finais, S25): além do PDF, botão **Exportar XLSX** no
> Controle — gerado no cliente com a lib `xlsx` (padrão do "Exportar Gestão" de
> ArquivosPage), alimentado por um endpoint `index` sem paginação (reuse o de
> exportar-pdf com `formato=json`); mesmas colunas do PDF.

**Files:**
- Modify: controller (`index` ordenação+busca; métodos `exportarPdf`, `downloadLote`),
  `backend/routes/api.php` (2 rotas), `ControleNotificacoesExtrajudiciaisPage.tsx`
  (cabeçalhos clicáveis, checkboxes, botões reais no lugar dos `toast.info`)
- Create: `backend/resources/views/pdf/notificacoes-extrajudiciais.blade.php`
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/ControleTest.php`

**Interfaces:**
- Consumes: dompdf (`Barryvdh\DomPDF\Facade\Pdf`, já usado por `DocumentoPdfService` —
  confira o wrapper da casa antes de usar a facade direto), `DocumentoPdfService`
  (documento→PDF), `ZipArchive`.
- Produces: `GET notificacoes-extrajudiciais/exportar-pdf` (mesmos filtros do index,
  máx. 500 linhas, gate `.visualizar`) → `application/pdf`;
  `POST notificacoes-extrajudiciais/download-lote` (`ids[]` máx. 50, `.visualizar`) →
  ZIP com `NTF-2026-028/documento.pdf` + `NTF-2026-028/laudo.pdf` quando houver.

- [ ] Passos TDD: ordenar por `data_limite` asc/desc muda a primeira linha; `ordenar`
  fora da whitelist (`referencia|created_at|data_limite|destinatario_nome|status_tecnico`)
  → ignora e usa default; busca por trecho do assunto (join
  `documento_ar_digital_envios.assunto`) encontra; exportar-pdf responde
  `application/pdf` respeitando filtro; download-lote devolve zip com as entradas
  esperadas (use `ZipArchive::open` no teste sobre o response salvo), id de outra
  empresa na lista → ignorado (não vaza). Atenção: exportar-pdf e download-lote são as
  rotas SEM `{notificacao}`, registre-as ANTES de
  `GET notificacoes-extrajudiciais/{notificacao}` (rota em `routes/api.php:424`) para o
  parâmetro não capturá-las. Front: setinhas de ordenação nos 5 cabeçalhos, coluna de
  checkbox + "selecionar página", botões disparam download real (blob). Commit
  `feat(notif-extra): ordenacao, busca por assunto, exportacao PDF e download em lote`.

## Tarefa 8: Consertos, revisão no modal e verificação (L8)

> Item delegado do plano Ajustes Finais (S24.1): no Dashboard de Notificações
> (`DashboardNotificacoesExtrajudiciaisPage.tsx`), os chips Todos/Dentro do prazo/
> Vencendo/Esgotados e os cards de indicador não são clicáveis — devem aplicar o
> filtro correspondente (navegando para o Controle com o filtro, como os cards de
> ArquivosPage fazem). Entra nesta tarefa como correção com verificação em staging.

**Files:**
- Modify: controller (`store` em transação; `reenviar` revalida),
  `frontend/src/Empresa/pages/ArquivosPage.tsx` (passo de revisão no modal, ~linha
  4794+), `DetalhesNotificacaoExtrajudicialPage.tsx` (remover label morto
  `prazo_alterado`)
- Test: `backend/tests/Feature/NotificacaoExtrajudicial/EnvioTest.php` (ampliar/criar)

**Interfaces:**
- Consumes: tudo das tarefas anteriores.

- [ ] **Backend TDD**: `store` com 2 destinatários e falha simulada na criação do 2º
  (ex.: mock/exception em `NotificacaoExtrajudicialContador`) → zero registro no banco
  (embrulhar criação em `DB::transaction`; o envio GreenSign em si fica FORA da
  transação — e-mail disparado não tem rollback; a transação cobre só a persistência);
  `reenviar` com `destinatario_email` vazio/ inválido → 422 sem chamar o serviço.
- [ ] **Modal**: estado `etapa: 'formulario' | 'revisao'`; "Continuar" valida e mostra
  resumo (destinatários, tipo, providência, regra de prazo com data limite calculada
  quando `data_fixa`/`contado_envio`, anexos, responsável, equipe); "Voltar" e
  "Confirmar envio" (este chama o `enviarArDigital` atual). `npm run build` verde.
- [ ] **Suíte inteira + commit** `fix(notif-extra): envio transacional, revisao no modal e revalidacao de reenvio`
- [ ] **Verificação em staging (coordenador, não o implementador):** push → deploy;
  `php artisan db:seed --class=HabilidadeSeeder` no staging (habilidades novas);
  smoke: enviar notificação de teste, forçar `atualizarStatus`, conferir status/prazo/
  aviso no sino, upload de anexo, exportar PDF. Backup do banco antes do deploy.
  Produção só com confirmação explícita.

---

## Ordem e dependências

T1 → T2 → T3 (usa T1 e T2) → T4, T5, T6 (independentes entre si, todas usam T2; T5 usa
T3) → T7 → T8. Backend: uma tarefa por vez no sandbox de testes.
