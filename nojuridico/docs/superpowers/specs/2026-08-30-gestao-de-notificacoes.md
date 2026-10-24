# Gestão de Notificações — completar o módulo de notificação extrajudicial

Data: 2026-08-30 · Status: decisões fechadas — aguardando ok para implementar
Fonte: `Orientacoes_Implementacao_Gestao_de_Notificacoes_NoJuridico.docx` (26/08/2026).

## Contexto: o que já existe (não reescrever)

O módulo foi parcialmente implementado em duas levas (commits 49e1e5e e f4712f2..aac0f7d):

- **Dados**: `notificacoes_extrajudiciais` (referência `NTF-AAAA-NNN` por contador com lock,
  status técnico/retorno/cumprimento, prazo com 4 regras, responsável, equipe N:N),
  `notificacao_extrajudicial_eventos` (trilha append-only com trava em runtime),
  `notificacao_extrajudicial_anexos` (tabela e model existem, **sem rota que os popule**).
- **Envio**: ação única "Enviar notificação" no menu do documento (`ArquivosPage.tsx`),
  modal com tipo, providência, prazo, responsável e equipe;
  `NotificacaoExtrajudicialController::store` envia pela GreenSign e cria 1 registro por
  destinatário, vinculado ao `DocumentoArDigitalEnvio`. Campos tipo/providência/parte são
  opcionais (migration 2026_08_30_100000) — todo envio GreenSign é uma notificação.
- **Telas**: Dashboard (indicadores, funil, prazos, "Ações necessárias"), Controle
  (busca, filtros, paginação) e Detalhes (linha do tempo, laudo, retorno, cumprimento,
  reenvio, encerramento). A tela antiga "Notificações Digitais" foi aposentada.

**Decisões já tomadas com o usuário (30/08):** esta sessão assume todo o restante;
prazos em **dias corridos**; permissões por **habilidades novas**
`notificacoes_extrajudiciais.*`.

## Lacunas que esta spec fecha

Numeração usada pelo plano. Ordenadas por dependência.

### L1 — Sincronização GreenSign → notificação (o coração)

Hoje `status_tecnico` nunca chega a `entregue`/`aberta` no banco (as telas calculam ao
vivo cruzando o array `destinatarios` do envio) e `data_limite` de prazo
`contado_entrega`/`contado_abertura` nunca é calculada. Consequência visível: o filtro de
status técnico do Controle **nunca encontra** "Entregue"/"Aberta".

**Design**: serviço novo `App\Services\NotificacaoExtrajudicialSyncService` com um único
método público `sincronizar(DocumentoArDigitalEnvio $envio): void`, chamado nos três
pontos que atualizam o envio: `SincronizarStatusArDigital` (cron),
`GreenSignController::atualizarStatus` e `GreenSignController::baixarLaudo`. Para cada
`NotificacaoExtrajudicial` vinculada ao envio (casada por `destinatario_email`, comparação
case-insensitive):

- transiciona `status_tecnico` **só para frente** (`enviada → entregue → aberta`;
  `com_erro` quando o destinatário falhou; `reenviada` conta como `enviada` na ordem),
  gravando `status_tecnico_atualizado_em` e um evento automático na trilha
  (`entrega_confirmada`, `abertura_confirmada`, `erro_envio`) com `user_id = null`;
- faz o backfill de `data_limite` quando a regra é `contado_entrega`/`contado_abertura` e
  o marco ocorreu: `data_limite = (entregue_em|visualizado_em) + prazo_dias` em dias
  corridos, gravada uma única vez (não recalcula se já preenchida), com evento
  `prazo_iniciado` registrando a data calculada;
- notificações encerradas não são tocadas.

Idempotente: rodar duas vezes com o mesmo estado do envio não gera evento duplicado
(compara antes de gravar).

### L2 — Permissões

`NotificacaoExtrajudicialController` não checa habilidade nenhuma — qualquer usuário
ativo da empresa registra cumprimento, reenvia e encerra.

**Design**: três habilidades novas no `HabilidadeSeeder` (formato `['nome' => ...]`):

| Habilidade | Libera |
|---|---|
| `notificacoes_extrajudiciais.visualizar` | index, dashboard, show, download de anexos/laudo |
| `notificacoes_extrajudiciais.editar` | registrar retorno, registrar cumprimento, anexar arquivos |
| `notificacoes_extrajudiciais.gerenciar` | enviar (store), reenviar, encerrar, atribuir responsável |

Prefixo mapeado em `PermissaoService::MAPA_MODULO_PLANO`:
`'notificacoes_extrajudiciais' => 'greensign'` (armadilha conhecida: prefixo não mapeado
é negado em silêncio — o teste de catálogo deve cobrir). Owner sempre pode (regra padrão
do `PermissaoService`). Gate via `negarSemPermissao()` em **todos** os métodos do
controller, e também em `GreenSignController::baixarLaudo`, hoje sem checagem
(inconsistência com os demais métodos do próprio arquivo).

### L3 — Avisos internos (sino)

Nenhum evento do módulo dispara aviso hoje, e o model `Notificacao` não tem vínculo com
notificação extrajudicial (cai no fallback que manda o usuário para `/dashboard`).

**Design**:
- Migration: coluna `notificacao_extrajudicial_id` (FK nullable, `nullOnDelete`) em
  `notificacoes`; branch novo em `Notificacao::getDeepLinkAttribute()` →
  `/notificacoes-extrajudiciais/{id}` (rota da tela de Detalhes).
- Destinatários de todo aviso: responsável + equipe (deduplicados; se ambos vazios, o
  criador da notificação). Respeita `notificacoes_ativas` do vínculo e a habilidade
  `notificacoes.receber` como os avisos existentes.
- Disparos síncronos (nos endpoints): retorno recebido, cumprimento parcial,
  descumprimento (`nao_cumprido`), responsável atribuído (avisa o novo responsável).
- Disparos do sync (L1): entrega confirmada, notificação aberta, erro no envio.
- Comando novo `notificacoes-extrajudiciais:alertar-prazos` (agendado diário no
  `routes/console.php` junto dos alertas existentes): para notificações não encerradas
  com `data_limite`, gera aviso em 5/3/1 dias antes, no dia (`vence hoje`) e no primeiro
  dia após (`esgotado`). Limiares default `[5, 3, 1]`, configuráveis por empresa em
  `alertas_config['notificacoes_extrajudiciais']['dias']` (mesmo padrão das obrigações).
  Dedupe pelo par (notificação, `dias_antes_vencimento`), como
  `AlertarObrigacoesVencendo`.
- Todo aviso carrega tipo próprio (`notif_extra_*`), título com a referência
  (`NTF-2026-028`), prioridade implícita no texto e deep link.

### L4 — Anexos

**Design**: rotas novas no grupo empresa —
`POST notificacoes-extrajudiciais/{notificacao}/anexos` (multipart: `tipo` dentre os já
definidos no model — `resposta_recebida|cronograma|evidencia_cumprimento|comprovante|foto|outro`
—, `titulo`, `arquivo` até 20 MB, mimes: pdf, imagens, docx/xlsx),
`GET .../anexos/{anexo}/download` e `DELETE .../anexos/{anexo}`. Upload grava no disco da
empresa (mesmo padrão de caminho dos documentos), registra evento `anexo_adicionado`;
excluir um anexo é permitido (`.editar`) mas gera evento `anexo_removido` com o título no
`dados_antes` — o arquivo some, a trilha fica. Aba Documentos dos Detalhes ganha botão de
upload e lista com download/exclusão por permissão.

### L5 — Responsável pós-criação

**Design**: `PUT notificacoes-extrajudiciais/{notificacao}/responsavel`
(`responsavel_id` nullable — permite remover; valida vínculo ativo com a empresa), gate
`.gerenciar`, evento `responsavel_atribuido` com antes/depois, aviso interno ao novo
responsável (L3). Botão na tela de Detalhes ao lado do resumo.

### L6 — Leituras derivadas

- **Retorno no prazo/fora do prazo**: derivado, sem coluna —
  `retorno_registrado_em <= data_limite` (fora quando maior; indefinido sem
  `data_limite`). Exposto no show/index e exibido nos Detalhes e no Controle.
- **Status consolidado** (tabela 6.3 do docx), accessor `resultado` no model:

| Condição (nesta ordem) | `resultado` |
|---|---|
| `status_cumprimento = integral` | `cumprida` |
| `status_cumprimento = parcial` | `cumprimento_parcial` |
| `status_cumprimento = nao_cumprido` | `providencia_necessaria` |
| `status_retorno = recebido` | `retorno_em_analise` |
| senão | `aguardando_retorno` |

  Exposto nas três telas; o Controle ganha filtro por `resultado` (substitui o filtro cru
  de cumprimento na UI; o parâmetro antigo continua aceito no backend).
- **"Vence em breve" com limiares**: o Dashboard passa a usar o maior limiar configurado
  da empresa (default 5) em vez do 5 fixo — mesma fonte de config do L3.

### L7 — Controle: ordenação, busca, exportação

- Ordenação por coluna: parâmetro `ordenar` com whitelist
  (`referencia|created_at|data_limite|destinatario_nome|status_tecnico`) + `direcao`;
  cabeçalhos clicáveis.
- Busca passa a cobrir o assunto do e-mail (join com `documento_ar_digital_envios`),
  honrando o placeholder que já promete isso.
- **Exportação PDF e XLSX** da listagem filtrada (cliente prefere Excel — pptx "Ajustes
  Finais" S25; o XLSX é gerado no cliente com a lib `xlsx` já usada em ArquivosPage, a
  partir do mesmo endpoint de dados sem paginação): endpoint
  `GET notificacoes-extrajudiciais/exportar-pdf` (mesmos filtros do index, sem paginação,
  teto de 500 linhas) renderizando via dompdf (já no projeto) uma tabela com as colunas do
  Controle + data de geração e filtros aplicados no cabeçalho.
- **Download em lote**: `POST notificacoes-extrajudiciais/download-lote` com ids
  selecionados (teto 50) devolve um ZIP (`ZipArchive`, nativo) contendo, por notificação,
  o PDF do documento notificado (via `DocumentoPdfService`) e o laudo GreenSign quando
  existir. Checkboxes de seleção na tabela do Controle.

### L8 — Consertos e acabamento

- `store()` do controller: criação das notificações + eventos dentro de
  `DB::transaction` (hoje um erro no meio do loop de destinatários deixa metade
  persistida).
- Passo de **revisão** no modal de envio: etapa final com resumo (destinatários, tipo,
  providência, prazo calculado, anexos) antes do botão "Confirmar envio" — o docx pede
  revisão e confirmação explícitas.
- Reenvio revalida o destinatário (e-mail ainda presente/válido) antes de disparar.
- Rótulos mortos deixam de ser mortos: `prazo_alterado` sai do front (não existe edição
  de prazo) e `responsavel_atribuido` passa a ser produzido de fato (L5).

## Fora de escopo (mantido do docx)

Editor novo de documentos; reestruturação de modelos/variáveis; e-mail como canal dos
avisos internos; decisão automática de cumprimento; customização por cliente. Além disso:
edição de prazo pós-envio (correção é reenviar ou encerrar e reenviar — trilha limpa) e
webhook GreenSign (a API não oferece; o polling por cron permanece).

## Critérios de aceitação

**Sincronização (L1)**
1. Envio marcado entregue na GreenSign → `status_tecnico = entregue` persistido, evento
   `entrega_confirmada` na trilha, pelas três portas (cron, atualização manual, laudo).
2. Visualizado → `aberta`; destinatário com falha → `com_erro` + evento `erro_envio`.
3. Status nunca anda para trás (aberta não volta a entregue) e notificação encerrada não
   é alterada.
4. Prazo `contado_entrega` com `prazo_dias = 10`: entrega em 01/09 → `data_limite`
   11/09, evento `prazo_iniciado`; novo sync não recalcula nem duplica evento.
5. Filtro do Controle por `entregue`/`aberta` devolve as notificações certas.
6. Sync é idempotente: duas execuções seguidas, zero evento novo na segunda.

**Permissões (L2)**
7. Usuário sem `notificacoes_extrajudiciais.visualizar` recebe 403 no index/dashboard/
   show/download; sem `.editar`, 403 em retorno/cumprimento/anexos; sem `.gerenciar`,
   403 em store/reenviar/encerrar/responsável. Owner passa em tudo.
8. `CatalogoDeModulosTest` cobre o prefixo novo (não cai na negação silenciosa).
9. `GreenSignController::baixarLaudo` exige habilidade como os demais métodos.

**Avisos (L3)**
10. Entrega confirmada gera aviso para responsável + equipe com deep link que abre a tela
    de Detalhes da notificação certa.
11. Notificação com `data_limite` em 5/3/1 dias, hoje e esgotada gera os avisos, cada um
    uma única vez (rodar o comando duas vezes não duplica).
12. Empresa com `alertas_config` customizado usa os limiares dela.
13. Retorno registrado, cumprimento parcial e descumprimento geram aviso; atribuição de
    responsável avisa o novo responsável.

**Anexos (L4)**
14. Upload de cada tipo aparece na aba Documentos com badge do tipo, baixável por quem
    tem `.visualizar`; empresa B não alcança anexo da empresa A.
15. Exclusão de anexo remove o arquivo e deixa evento `anexo_removido` na trilha.

**Responsável (L5)**
16. Atribuir/trocar/remover responsável grava evento com antes/depois e avisa o novo.

**Derivados (L6)**
17. `resultado` segue a tabela 6.3 (5 casos testados); Controle filtra por ele.
18. Retorno registrado após `data_limite` aparece como "fora do prazo".

**Controle (L7)**
19. Ordenação por coluna funciona nas 5 colunas da whitelist, asc e desc.
20. Busca por trecho do assunto do e-mail encontra a notificação.
21. Exportar PDF baixa arquivo com as linhas filtradas; download em lote devolve ZIP com
    documento + laudo por notificação selecionada.

**Consertos (L8)**
22. Falha simulada no meio do `store` com 2 destinatários → zero registro persistido.
23. Modal de envio exige passar pela etapa de revisão antes de confirmar.

**Regressão**
24. Suíte verde; envio, telas e ações já existentes continuam funcionando.
