# Fatia D — chat transversal com IA: pesquisa (o mapa, não a spec)

Data: 2026-09-14 · Tipo: pesquisa (leitura apenas, nenhum código escrito)
Worktree: `.claude/worktrees/staging` · Fonte do cliente:
`/Users/hyago/Documents/nojuridico/Projeto_Modulo_Societario_NoJuridico (1).docx`

Este documento levanta **o que o cliente pediu**, **o que já existe e pode ser
reaproveitado**, **onde estão as armadilhas de vazamento** e **quais decisões ficam para
quem escreve a spec**. Não propõe arquitetura.

---

## 1. O que o cliente efetivamente pediu (§12.1)

### 1.1 Nota sobre a numeração do docx

O documento tem **dois §12.1**. O primeiro (`12.1 Fluxo`) é o fluxo da geração de alteração
contratual — já é a Fatia C. O segundo, mais adiante, entre o §12.2 e o §13, é o que
interessa aqui:

> **12.1. Consulta a dados com a IA (todos os módulos)**

Não é um erro de leitura nosso: são duas seções com o mesmo número no arquivo original.
A Fatia C já se referia a "§12.1 — a IA respondendo sobre todos os módulos"
(`docs/superpowers/specs/2026-09-08-societario-fatia-c.md:7-10`), então a convenção do
projeto já aponta para a segunda.

### 1.2 Citação literal, na íntegra

> **12.1. Consulta a dados com a IA (todos os módulos)**
>
> O chat de IA já disponível no NoJurídico deverá atuar como uma camada transversal de
> consulta sobre todo o conteúdo autorizado da plataforma, e não apenas sobre documentos
> societários.
>
> Ao receber uma pergunta, a IA deverá localizar e analisar os documentos, dados
> estruturados, versões vigentes e registros relacionados disponíveis no ambiente do
> usuário, priorizando fontes validadas e mais recentes.
>
> Exemplos de consultas:
>
> - "Pela empresa X, quem possui poderes para assinar este contrato?"
> - "Pela empresa X, qual é o percentual de quotas de determinada pessoa?"
> - "Quando devo aprovar as contas desta sociedade?"
> - "Existe alguma aprovação societária necessária para esta operação?"
> - "O que este contrato prevê sobre prazo, rescisão ou obrigação de determinada parte?"
>
> **Escopo de consulta.** A IA deverá poder analisar, conforme as permissões do usuário:
>
> - documentos societários, incluindo contratos sociais, alterações, estatutos, atas,
>   procurações e documentos registrados;
> - contratos, notificações, documentos gerados, arquivos anexados e demais conteúdos
>   armazenados na plataforma;
> - dados estruturados dos módulos, como sociedades, pessoas, participações,
>   administradores, atos, obrigações, prazos e responsáveis.
>
> **Regras de resposta.** A resposta deverá indicar os documentos, registros e cláusulas
> utilizados como base, diferenciar dados oficialmente validados de minutas ou documentos
> pendentes e sinalizar quando não houver informação suficiente ou quando for necessária
> revisão jurídica humana. A IA não deverá inventar informações, poderes, percentuais ou
> obrigações ausentes.
>
> Essa capacidade deverá ser reaproveitável em todos os módulos do NoJurídico, permitindo
> que o mesmo chat consulte, de forma contextual, tudo o que estiver disponível e autorizado
> na plataforma.

*(Extraído com `python-docx` do arquivo original; texto corrido, sem tabelas nesta seção.)*

### 1.3 O que está escrito vs. o que seria inferência nossa

**Está escrito, textualmente:**

| # | Exigência literal |
|---|---|
| E1 | É **o chat que já existe** ("o chat de IA já disponível no NoJurídico"), transformado em camada transversal — não um chat novo |
| E2 | Escopo = **todo o conteúdo autorizado da plataforma**, não só o societário |
| E3 | A IA **localiza e analisa** documentos, dados estruturados, versões vigentes e registros relacionados |
| E4 | **Prioriza fontes validadas e mais recentes** |
| E5 | O acesso é **"conforme as permissões do usuário"** — dito explicitamente, uma vez, na abertura do "Escopo de consulta" |
| E6 | Três famílias de conteúdo: (a) documentos societários; (b) contratos/notificações/documentos gerados/anexos/"demais conteúdos armazenados"; (c) dados estruturados dos módulos |
| E7 | A resposta **indica os documentos, registros e cláusulas** usados como base |
| E8 | A resposta **diferencia validado de minuta/pendente** |
| E9 | A resposta **sinaliza informação insuficiente** e **quando é necessária revisão jurídica humana** |
| E10 | **Não inventar** informações, poderes, percentuais ou obrigações ausentes |
| E11 | A capacidade é **reaproveitável em todos os módulos** ("o mesmo chat") |
| E12 | Cinco perguntas-exemplo que servem como critério de aceitação natural |

**Não está escrito — seria inferência/decisão nossa:**

- Nenhuma palavra sobre **como** localizar (busca direta, ferramentas/function calling,
  embeddings, índice). "Localizar e analisar" é resultado, não mecanismo.
- Nenhuma palavra sobre **latência, custo, crédito ou cota** para esta funcionalidade.
- Nenhuma palavra sobre **pastas sigilosas** — o cliente diz "conforme as permissões do
  usuário" e para por aí; que sigilo de pasta seja uma permissão é leitura nossa (defensável,
  mas nossa).
- Nenhuma palavra sobre **cross-empresa**: o exemplo "Pela empresa X" sugere que "empresa"
  ali é a **sociedade/parte** (a empresa-cliente do usuário), não o tenant. Em nenhum
  momento ele pede que o chat atravesse tenants — mas também não proíbe explicitamente.
  Tratar o tenant como fronteira dura é inferência (e obviamente correta).
- Nenhuma palavra sobre **formato da citação** (link clicável? id? nome do arquivo? trecho?).
- Nenhuma palavra sobre **quais módulos entram primeiro** — ele pede todos.
- "prazos e responsáveis" aparece na lista de dados estruturados, mas o docx não distingue
  obrigação contratual (módulo Contratos) de obrigação societária (Fatia B). São duas
  tabelas diferentes no nosso banco.
- O docx **não** diz que o chat pode escrever/agir. Tudo que ele pede é consulta. Qualquer
  ação (criar obrigação, gerar documento) seria escopo inventado.

---

## 2. O que já existe de chat/IA conversacional

### 2.1 `IaChatController` — existe, é simples, e é a base certa

`backend/app/Http/Controllers/Empresa/IaChatController.php` (203 linhas).

Quatro rotas, registradas em `backend/routes/api.php:383-386`, dentro do grupo
`['auth:sanctum', 'empresa.contexto']` com prefixo `empresa` (`routes/api.php:269`):

| Rota | Método | O que faz |
|---|---|---|
| `GET empresa/ia/conversas` | `index` (`:39-52`) | Conversas **do usuário autenticado** naquela empresa |
| `POST empresa/ia/conversas` | `store` (`:57-71`) | Cria conversa vazia |
| `GET empresa/ia/conversas/{id}/mensagens` | `mensagens` (`:78-92`) | Mensagens; filtra por `user_id` **antes** do `findOrFail`, então conversa alheia é 404 |
| `POST empresa/ia/conversas/{id}/mensagens` | `enviarMensagem` (`:103-202`) | O turno de conversa |

O que ele guarda — migration `database/migrations/2026_08_29_130000_create_ia_conversas_e_mensagens.php`:

- `ia_conversas`: `empresa_id`, `user_id` (ambos `cascadeOnDelete`), `titulo` (primeiras 60
  chars da 1ª mensagem), timestamps, índice `(user_id, empresa_id, updated_at)`.
- `ia_mensagens`: `conversa_id`, `papel` enum `usuario|assistente`, `conteudo` (`text`),
  `ia_consumo_id` nullable (`nullOnDelete`), timestamps.

**Não há nenhuma coluna de citação/fonte/contexto.** Uma mensagem é texto puro.

Como o turno funciona hoje (`IaChatController.php:118-141`):

1. Lê **todas** as mensagens já gravadas da conversa;
2. mapeia `usuario→user` / `assistente→assistant`, empurra a nova no fim;
3. `->slice(-$janela)` com `janela = config('ia.chat.janela_mensagens', 20)` (`:120`);
4. chama `IaExecutor::executar($empresaId, $user, 'chat', fn($s) => $s->conversar(...))`.

System prompt atual, hardcoded (`:24-25`):

> "Você é o assistente de IA da NoJurídico. Responda de forma clara, objetiva e em português
> do Brasil, sobre temas jurídicos e de gestão de contratos."

Ou seja: **hoje o chat não vê dado nenhum da plataforma.** É um LLM genérico com histórico.
Isso é exatamente a lacuna que o §12.1 aponta.

Gravação: a mensagem do usuário só é persistida **depois** que o executor volta com sucesso
(`:97-101`, `:155-186`), dentro de uma transação. Sem saldo → nada é gravado. Falha do
provedor → nada é gravado.

**Dois detalhes que valem registro:**

- `IaChatController.php:171-175` recupera o consumo com
  `IaConsumo::where(empresa)->where(user)->where('acao','chat')->latest('id')->first()` —
  exatamente o padrão que `RespostaIA::$consumoId` (`app/Services/Ia/RespostaIA.php:14-30`)
  foi criado para substituir, porque quebra com duas chamadas concorrentes do mesmo
  usuário/ação. A Fatia C já usa o campo novo (`GeracaoDocumentoIaService`); o chat ainda não.
- **`IaChatController` não checa habilidade nenhuma.** Não usa `AutorizaAcaoDaEmpresa`, não
  chama `PermissaoService::pode`. O único portão é `empresa.contexto` (pertence à empresa) e,
  lá dentro do executor, `planoTemModulo($empresaId, 'ia')` (`IaExecutor.php:65`). Hoje isso
  é inofensivo porque o chat não lê dado; na Fatia D passa a ser o ponto mais perigoso do
  sistema. Ver §4.

### 2.2 O front — o "shell transversal" já está montado

`frontend/src/Empresa/components/AiAssistantPanel.tsx` (917 linhas), montado globalmente em
`frontend/src/Empresa/components/EmpresaLayout.tsx:501`. É um painel flutuante presente em
**todas** as páginas da área de empresa, com modo "Conversar" (que fala com
`ia/conversas/...`) e ferramentas contextuais (gerar modelo, cláusula, melhorar) quando
recebe `AiDocumentContext` — hoje só a `ModeloFormPage` passa contexto
(`ModeloFormPage.tsx:1998`).

Ou seja: **o "mesmo chat em todos os módulos" (E11) já está fisicamente em todas as telas.**
O que falta é o chat saber onde o usuário está e o que ele pode ler.

Tratamento de 402 (créditos esgotados) já padronizado em `frontend/src/Empresa/lib/iaErros.ts`.

### 2.3 Chat do Admin (não confundir)

`routes/api.php:226` → `Admin\AiController::tirarDuvida` (`app/Http/Controllers/Admin/AiController.php:174`),
que usa `IaExecutor::executar(null, $user, 'chat', ...)` (`:201`). É uso interno, sem empresa,
sem histórico persistido. Não é base para nada aqui.

---

## 3. O funil de IA — como uma funcionalidade de chat entra nele

### 3.1 `IaExecutor::executar` — ponto único, e há teste que garante isso

`backend/app/Services/Ia/IaExecutor.php:39-141`. Assinatura:

```php
IaExecutor::executar(?int $empresaId, ?User $usuario, string $acao, callable $chamada): RespostaIA
```

Sequência (e a ordem importa):

1. `$cobraCredito = $empresaId !== null && Empresa::iaOrigemDe($empresaId) === IA_PLATAFORMA` (`:45-46`);
2. `$custo = IaCreditoService::custoDaAcao($acao)` (`:49`);
3. **Direito ao módulo**: `PermissaoService::planoTemModulo($empresaId, 'ia')` — vale para as
   duas origens; sem `ia` no plano, 402 com `planoSemIa: true` (`:65-67`);
4. só se `cobraCredito`: cota nula → recusa (`:78-80`); saldo < custo → recusa (`:85-91`);
5. `AiService::paraEmpresa($empresaId)` (`:95`) — **só aqui** o provedor é instanciado;
6. executa o callable (`:99`);
7. registra o consumo (`:107-137`), com `origem` em `propria|cota|compra` e
   `$resposta->consumoId` preenchido. Falha de INSERT é logada, nunca descarta a resposta paga.

O teste `tests/Feature/Ia/MedicaoDasAcoesTest.php:161-197` varre **todo `app/`** procurando
`AiService::paraEmpresa|paraAdmin|new AiService(` e falha se aparecer fora do executor
(exceções: os dois `AiConfigController`, o próprio `AiService` e o `IaExecutor`).
**Qualquer serviço novo de busca/contexto da Fatia D que chame IA cai nessa varredura.**

### 3.2 Ação nova no catálogo `config/ia.php`

`backend/config/ia.php` (60 linhas). Estado atual de `creditos_por_acao` (`:11-33`):

| ação | créditos |
|---|---|
| `gerar_modelo` | 5 |
| `analisar_arquivo` | 5 |
| `societario_gerar_alteracao` | 5 |
| `societario_conferir_registro` | 5 |
| `avaliar` | 3 |
| `sugerir_obrigacoes` | 2 |
| `analisar_metadados` | 2 |
| `sugerir_clausula` | 1 |
| `melhorar` | 1 |
| `sugerir_funcao_partes` | 1 |
| **`chat`** | **1** |

`credito_padrao = 1` (`:36`), com piso `max(1, ...)` em `IaCatalogo::creditoPadrao()`
(`app/Services/Ia/IaCatalogo.php:42-57`) — ação sem entrada **nunca** sai de graça, mas
sai por 1 crédito silenciosamente.

Mecânica de acrescentar ação: basta adicionar a chave em `config/ia.php`. `IaCatalogo`
(`:59-70`, `:107-139`) monta o catálogo a partir do default e só aplica override do Admin
por cima; o comentário de cabeçalho (`:18-21`) diz explicitamente que "uma ação nova
adicionada em config/ia.php aparece sozinha, sem precisar de migração". A tela Admin
(`Admin/IaCatalogoController.php:33`, `frontend/src/Admin/pages/IaCatalogoPage.tsx`) já
tem rótulo para `chat` ("Chat com o assistente") — rótulo de ação nova precisa ser
acrescentado lá senão aparece cru.

**Decisão a tomar:** o chat com dados continua sendo `chat` (1 crédito) ou vira ação nova
(ex.: `chat_consulta`) com preço próprio? Ver §7.

### 3.3 Conversa longa: cada turno é uma chamada, e o histórico já infla o custo

Sim — **cada turno é uma chamada ao provedor e uma linha no ledger.** Não há batelada,
streaming nem cache.

O histórico entra no prompt: `IaChatController.php:126-133` monta todas as mensagens e
recorta os últimos `janela_mensagens = 20` (`config/ia.php:54-59`). O comentário do config é
honesto sobre o porquê: *"nem tudo, pra não estourar tokens/custo a cada mensagem nova"*.

Mas o **preço é por ação, não por token**: `IaCreditoService::registrar`
(`app/Services/Ia/IaCreditoService.php:134-149`) grava `creditos => custoDaAcao($acao)` —
um valor fixo — e `custo_centavos` calculado dos tokens reais só como telemetria de margem.
`config/ia.php:43-46` define `custo_centavos_por_milhao = ['entrada' => 1250, 'saida' => 5000]`.

Conta de margem que a spec vai precisar:

- Pacote avulso `p50` = 50 créditos por R$ 49,00 (`config/ia.php:50`) ⇒ **R$ 0,98 por crédito**.
- Entrada a 1250 centavos/milhão ⇒ **R$ 12,50 por milhão de tokens de entrada**.
- Ponto de virada: `0,98 / 12,50 = 0,0784 M` ⇒ **~78.400 tokens de entrada por turno**
  fazem o custo do provedor empatar com a receita de 1 crédito — ignorando a saída.

Para calibrar: o contexto societário da Fatia C tem teto de 12.000 caracteres de texto-base
(`ContextoSocietarioService::LIMITE_TEXTO`, `app/Services/Societario/ContextoSocietarioService.php:48`)
≈ 3.000 tokens ≈ 3,75 centavos. Dá folga enorme. Mas **um chat que despeje "os documentos
relacionados" sem teto chega em 78k tokens com facilidade** — cinco contratos inteiros já
passam disso. Com histórico de 20 mensagens carregando contexto repetido a cada turno, mais
rápido ainda.

Três coisas que hoje **não existem** e que a spec vai ter de decidir se cria:

- **teto de tokens de contexto por turno** (a Fatia C tem teto por documento, não por turno);
- **não-reenvio de contexto**: hoje o histórico é reenviado inteiro; se cada turno anexar
  contexto novo ao texto da mensagem, o turno N carrega o contexto dos turnos 1..N-1 de graça
  para o modelo e pago por nós;
- **function calling / tools**: `AiService` **não tem**. Os métodos são `gerarTexto`
  (`AiService.php:77`), `conversar` (`:93`) e `analisarDocumento` (`:160`); o POST em
  `callOpenAIChat` (`:344-389`) manda só `model/messages/temperature/max_tokens` — sem
  `tools`, sem `tool_choice`, sem laço de tool-call. Um chat com ferramentas de consulta
  exige método novo no `AiService` **e** um laço de múltiplas chamadas por turno — o que
  multiplica o custo real por turno enquanto o ledger continua cobrando 1 crédito.

---

## 4. O problema central: busca com permissão

### 4.1 Como o sistema decide hoje o que um usuário vê

São **quatro camadas independentes**, e nenhuma delas é aplicada por padrão nas consultas.

**(a) Tenant — `EmpresaContextoMiddleware`**
`app/Http/Middleware/EmpresaContextoMiddleware.php:26-56`. Resolve o candidato a
`empresa_id` (header `X-Empresa-Id`, depois body/query — `:62-80`), valida com
`PermissaoService::pertenceAEmpresa` e só então grava em
`$request->attributes->set('empresa_id', ...)`. O comentário (`:12-22`) é explícito: antes
disso, 11 controllers liam o header sem conferir vínculo e serviam dado de outra empresa.

**Mas o `empresa_id` não escopa query nenhuma sozinho.** Não existe global scope de empresa:
`app/Models/Scopes/` contém **um único arquivo**, `PastaSigilosaScope.php`. Os 60 models
dependem de cada controller escrever `->where('empresa_id', $this->getEmpresaId($request))`
à mão (padrão em `app/Http/Controllers/Empresa/Societario/Concerns/AtoDaEmpresa.php:27-40`).

**(b) Habilidade — `PermissaoService::pode`**
`app/Services/PermissaoService.php:84-95`:

```php
$vinculo = self::vinculoAtivo($user, $empresaId);
if (!$vinculo) return false;
if ($vinculo->is_owner) return true;      // owner curto-circuita TUDO
return self::temHabilidade($user, $empresaId, $habilidade);
```

O owner pula inclusive a checagem de módulo do plano — decisão consciente, documentada em
`:76-83`. As habilidades vêm do **grupo** do vínculo (`getHabilidades`, `:102-157`); usuário
sem grupo tem lista vazia.

Uso nos controllers: trait `AutorizaAcaoDaEmpresa::negarSemPermissao`
(`app/Http/Controllers/Concerns/AutorizaAcaoDaEmpresa.php:21-41`).

**(c) Módulo do plano — `MAPA_MODULO_PLANO`**
`PermissaoService.php:26-41`. Traduz prefixo de habilidade → módulo vendido:

| prefixo | módulo no plano |
|---|---|
| `arquivos` | `contratos` |
| `modelos` | `contratos` |
| `obrigacoes` | `contratos` |
| `ai_config` | `ia` |
| `societario` | `societario` |
| `notificacoes_extrajudiciais` | `greensign` |

`MODULOS_BASICOS = ['grupos','usuarios','notificacoes','configuracoes']` (`:17`) passam sem
checagem. `planoTemModulo` (`:178-189`) e `planoPermiteHabilidade` (`:203-221`) têm a mesma
válvula: **lista de módulos vazia libera tudo** (`if (empty($modulos)) return true;`) — é
retrocompatibilidade com planos antigos, e é uma porta aberta que uma ferramenta de consulta
herda de graça.

O comentário de `MAPA_MODULO_PLANO` (`:20-25`) avisa: faltar ali é silencioso e caro —
a habilidade é negada para todo não-owner, sem erro. `tests/.../CatalogoDeModulosTest`
existe por causa disso.

Módulos vendáveis: `Plano::MODULOS_DISPONIVEIS` (`app/Models/Plano.php:11-22`) =
certidoes, procuracoes, riscos, partes, contratos, clicksign, greensign, tickets, ia, societario.

**(d) Pasta sigilosa — o único filtro que é aplicado por padrão**

Spec: `docs/superpowers/specs/2026-08-27-pastas-sigilosas.md`.
Implementação: `app/Models/Scopes/PastaSigilosaScope.php`, trait
`app/Models/Concerns/RespeitaPastaSigilosa.php` (usado por `Documento.php:13` e `Pasta.php:12`),
regra em `app/Services/PastaAcessoService.php` (`podeAcessar`, `podeAcessarPastaId:53-60`,
`pastasBloqueadasPara:62+`).

A justificativa do global scope (`PastaSigilosaScope.php:10-17`) vale palavra por palavra
para a Fatia D: *"`Documento::` aparece em uma centena de lugares... filtrar consulta a
consulta garantiria que alguma escapasse, e o vazamento apareceria justamente onde ninguém
olha, como um contador."*

Escape hatch: `Documento::semFiltroDePasta()` (`RespeitaPastaSigilosa.php:20-23`), com
`tests/Feature/PastasSigilosas/EscapeHatchTest.php:14` fixando `USOS_ESPERADOS = 0` — hoje
**zero usos em `app/`**. Qualquer uso novo quebra o teste de propósito.

E a lição derivada já aprendida: `app/Services/NotificacaoSigiloService.php:9-17` existe
porque *a notificação carregava o título do documento na mensagem* e vazava o sigilo no sino,
no digest e no e-mail. O método `pastaPorObrigacao` (`:56-68`) usa **query builder cru**, de
propósito, porque o próprio scope esconderia as linhas necessárias para decidir. Esse é
exatamente o tipo de vazamento indireto que um chat produz naturalmente.

### 4.2 Quais módulos teriam dado consultável e quais habilidades gateiam cada um

Levantado varrendo os controllers de `app/Http/Controllers/Empresa/**`:

| Domínio consultável | Tabelas principais | Habilidade que gateia hoje | Módulo do plano |
|---|---|---|---|
| Documentos / contratos / arquivos | `documentos` (+`documento_partes`, `documento_vinculos`, `documento_valores`, `documento_historicos`, `documento_assinaturas`), `pastas` | `arquivos.visualizar` (`DocumentoController`, `PastaController`, `OperacaoCategoriaController`, `ArmazenamentoController`) | `contratos` |
| Obrigações contratuais | `obrigacoes` | `arquivos.visualizar` (`ObrigacaoController:66`) | `contratos` (via mapa) |
| Modelos / biblioteca de minutas | `modelos`, `modelo_campos`, `modelos_admin` | `modelos.visualizar` / `modelos.cadastrar` | `contratos` |
| Partes (PF/PJ) | `partes` | `partes.visualizar` | `partes` |
| Procurações | `procuracoes` | `procuracoes.visualizar` | `procuracoes` |
| Certidões e apontamentos | `certidoes`, `certidao_apontamentos`, `certidao_categorias` | `certidoes.visualizar` | `certidoes` |
| Riscos | derivado (`RiscoService`) | `riscos.visualizar` | `riscos` |
| Notificações extrajudiciais | `notificacoes_extrajudiciais` (+ `_anexos`, `_eventos`, `_contadores`) | `notificacoes_extrajudiciais.visualizar` | **`greensign`** |
| Notificações internas (sino/digest) | `notificacoes` | `notificacoes.receber` | básico (sempre liberado) |
| Societário — sociedades, quadro, administração, atos, versões, alterações, organograma, pessoas, catálogo | `sociedades`, `participacoes_societarias`, `administracoes_societarias`, `atos_societarios`, `ato_documentos`, `ato_eventos`, `versoes_societarias`, `alteracoes_societarias`, `ato_conferencias`, `ato_geracoes_ia` | `societario.visualizar` | `societario` |
| Societário — obrigações/agenda | `obrigacoes_societarias`, `obrigacao_checklist_itens`, `obrigacao_documentos`, `obrigacao_eventos` | `societario.visualizar` (leitura), `societario.editar` / `societario.gerenciar` para mexer | `societario` |
| Societário — regras | `regras_societarias` | `societario.visualizar` / `societario.gerenciar` | `societario` |
| Usuários e grupos | `users`, `user_empresas`, `grupos` | `usuarios.visualizar`, `grupos.visualizar` | básico |
| Consumo de IA | `ia_consumos` | `ai_config.visualizar` (empresa) / `usuarios.visualizar` | `ia` |
| Tickets / timesheet / demandas | `tickets`, `ticket_mensagens`, `timesheet_entries`, `demandas` | (sem gate mapeado no varrimento) | `tickets` |

Catálogo de habilidades: `database/seeders/HabilidadeSeeder.php` — CRUD `visualizar|cadastrar|editar|excluir`
para 11 módulos (`:12-40`), mais `notificacoes.receber` (`:43-46`), quatro extras do societário
(`:58-63`: `gerar_documentos`, `aprovar_minutas`, `validar_registros`, `gerenciar`) e três da
notificação extrajudicial (`:79-83`: `visualizar`, `editar`, `gerenciar`).

Total de tabelas com `empresa_id`: **48** (varredura das migrations `create`).

As cinco perguntas-exemplo do cliente, mapeadas:

| Pergunta | Onde está a resposta | Gate |
|---|---|---|
| "quem possui poderes para assinar este contrato?" | `AdministracaoSocietaria` (`poderes`, `forma_representacao`, `restricoes`) + `Procuracao` — já consolidado em `app/Services/Societario/PapeisService.php:77-165` | atravessa `societario.visualizar` **e** `procuracoes.visualizar` |
| "qual é o percentual de quotas de X?" | `ParticipacaoSocietaria` vigente — `ContextoSocietarioService::quadroVigente` (`:191-214`) | `societario.visualizar` |
| "quando devo aprovar as contas desta sociedade?" | `RegraSocietaria` + `ObrigacaoSocietaria` (Fatia B) | `societario.visualizar` |
| "existe alguma aprovação societária necessária para esta operação?" | `regras_societarias` + catálogo de documentos (`config/societario_documentos.php`) | `societario.visualizar` |
| "o que este contrato prevê sobre prazo/rescisão/obrigação?" | `documentos.conteudo_html` ou o arquivo em disco | `arquivos.visualizar` **+ pasta sigilosa** |

Note a primeira linha: **uma única pergunta do cliente atravessa dois módulos com
habilidades e módulos de plano diferentes.** Não existe hoje nenhum lugar no código que
combine dois gates numa resposta só.

### 4.3 O risco concreto: por onde um chat mal construído vazaria

Sete vetores, com o lugar exato onde o erro é fácil.

**R1 — Contexto montado antes (ou fora) da checagem.**
O precedente da casa monta contexto **sem checar nada**:
`ContextoSocietarioService::paraSociedade` (`app/Services/Societario/ContextoSocietarioService.php:148-158`)
recebe uma `Sociedade` já autorizada pelo controller (`GeracaoIaController.php:40` →
`AtoDaEmpresa::acharSociedade:27-32`) e lê tudo. É correto **porque o controller fez o gate
antes**. Um serviço de contexto da Fatia D que siga o mesmo desenho — "recebo o id, leio
tudo" — vaza no primeiro chamador que esquecer o gate. E o chamador aqui não é um controller
com uma habilidade fixa: é um chat que decide em runtime o que buscar.

**R2 — `PastaSigilosaScope` desliga sozinho fora da requisição HTTP.**
`PastaSigilosaScope.php:20-45`:

```php
$request = request();
$user = $request?->user();
if (!$user) { return; }                                  // :37-39  → NÃO FILTRA
$empresaId = $request->attributes->get('empresa_id');
if (!$empresaId) { return; }                             // :43-45  → NÃO FILTRA
```

Duas portas abertas para a Fatia D:

- **Job de fila.** `QUEUE_CONNECTION=database` (`.env.example:40`) e já existe
  `app/Jobs/ExportarEmpresaJob.php`. Se o turno do chat virar assíncrono (streaming,
  resposta demorada, laço de tool-calls), o job roda **sem `request()->user()`** e o scope
  **não filtra nada** — silenciosamente. Nenhum teste pega isso, porque a decisão é
  deliberadamente "sem usuário = processo do sistema, enxerga tudo".
- **Chamada sem `empresa_id` nos attributes.** Qualquer caminho que não passe pelo
  `empresa.contexto` (um comando artisan de reindexação, um preview, um seeder de índice)
  lê documento sigiloso por padrão.

**R3 — Os 11 models que apontam para `documento_id` e NÃO carregam o scope.**
Só `Documento` e `Pasta` usam a trait. Estes não:

```
app/Models/Obrigacao.php
app/Models/Notificacao.php
app/Models/NotificacaoExtrajudicial.php
app/Models/DocumentoParte.php
app/Models/DocumentoVinculo.php
app/Models/DocumentoValor.php
app/Models/DocumentoHistorico.php
app/Models/DocumentoAssinatura.php
app/Models/DocumentoArDigitalEnvio.php
app/Models/Societario/AtoDocumento.php
app/Models/Societario/ObrigacaoDocumento.php
```

Exemplo vivo em `app/Http/Controllers/Empresa/ObrigacaoController.php:75-76`:

```php
Obrigacao::where('empresa_id', $empresaId)->with('documento:id,titulo')
```

O eager load de `documento` passa pelo scope (vem null para pasta bloqueada), mas
`obrigacao.descricao` — que costuma nomear o caso — **vem inteira**. Uma ferramenta de
consulta que leia `obrigacoes` diretamente para responder "quais prazos eu tenho?" recita
descrições de obrigações presas a documentos sigilosos. Foi exatamente esse mecanismo que
obrigou a criar `NotificacaoSigiloService`.

**R4 — Serviços derivados que atravessam módulos sem gate.**
`PapeisService::mapa` (`app/Services/Societario/PapeisService.php:101-153`) responde "quem é
procurador" lendo `Procuracao` (`:140`, via `outorgadosDeProcuracaoAtiva:244`). Quem chama é
`Societario/PessoaController`, gateado só por `societario.visualizar`. Ou seja: **já hoje**
um usuário com societário e sem `procuracoes.visualizar` recebe o chip "procurador"
derivado de procurações que ele não pode abrir. Num chat, esse mesmo serviço vira "quem tem
poderes para assinar" — a pergunta nº 1 do cliente — e a resposta em texto livre é muito
mais reveladora que um chip.

**R5 — O endpoint do chat não tem gate nenhum.**
`IaChatController` não usa `AutorizaAcaoDaEmpresa`. `enviarMensagem` (`:103`) só exige
pertencer à empresa e o plano ter `ia` (`IaExecutor.php:65`). Se o contexto for anexado
dentro desse método, **toda habilidade do sistema é contornada por construção** — não por
bug, por ausência de código. Este é o ponto mais fácil de errar de todo o levantamento:
o arquivo já existe, "é só acrescentar o contexto antes do `IaExecutor::executar`".

**R6 — Cross-empresa por um id vindo da conversa.**
Não há global scope de empresa. `IaConversa` guarda `empresa_id`, mas nada garante que uma
ferramenta de consulta filtre por ele: o padrão da casa é `->where('empresa_id', ...)` escrito
à mão em cada consulta (`AtoDaEmpresa.php:29,37`). Se um id de sociedade/documento chegar ao
lado servidor vindo do texto da pergunta, do histórico da conversa ou de uma "tool call" do
modelo, e a consulta esquecer o `where`, a resposta cita processo de outra empresa. O
`EmpresaContextoMiddleware` **não protege disso** — ele valida qual empresa é o contexto, não
escopa as queries.
Agravante: `PapeisService::filtrar` (`:168+`) documenta que `Procuracao` **já aceita hoje
um outorgado de outra empresa**, porque `ProcuracaoController` valida só `exists:partes,id`.
Existe dado cruzado no banco.

**R7 — Índice/embedding construído fora do contexto do usuário.**
Se a spec optar por indexação, o índice é construído por um processo sem usuário → R2 se
aplica de novo, e desta vez o vazamento é **persistente**: o texto do documento sigiloso fica
guardado num artefato que não tem `pasta_id` nem herda o scope. Qualquer busca semântica
posterior recupera o trecho, mesmo que a linha original estivesse escondida. Pior: quando a
pasta muda de sigilo, ou um acesso é removido (`pasta_acessos`), o índice não sabe — o sigilo
"só aperta, nunca afrouxa" da spec de pastas (`2026-08-27-pastas-sigilosas.md`, §3) não tem
como valer sobre um vetor já gravado sem reindexação.

**Onde o erro é fácil de cometer, em uma linha cada:**

| Arquivo:linha | Armadilha |
|---|---|
| `IaChatController.php:118-141` | anexar contexto aqui = zero checagem de habilidade |
| `PastaSigilosaScope.php:37-39` | sem `request()->user()` o filtro simplesmente não roda |
| `PastaSigilosaScope.php:43-45` | sem `empresa_id` nos attributes idem |
| `PermissaoService.php:88-90` | owner curto-circuita antes até da checagem de plano |
| `PermissaoService.php:182-184` e `:213-215` | plano com `modulos` vazio libera tudo |
| `ContextoSocietarioService.php:148` | recebe objeto já autorizado; não valida nada |
|  `PapeisService.php:140` | lê `Procuracao` sob gate de `societario.visualizar` |
| `ObrigacaoController.php:75` | `Obrigacao` sem scope; só o `documento` relacionado filtra |
| `RespeitaPastaSigilosa.php:20-23` | o escape hatch, hoje com 0 usos e teste travando em 0 |

---

## 5. Citação de fonte — o que existe hoje

O cliente pede (E7/E8) que a resposta indique documentos, registros e cláusulas, e que
**diferencie validado de minuta/pendente**. O que já existe:

**5.1 A distinção validado × minuta já é modelada — e é o princípio da Fatia A.**
Tabela 0 do docx: *"A fonte oficial da situação societária não será a última minuta
produzida, mas o último ato efetivamente registrado e validado."* No código:

- `versoes_societarias` com `validada_em`, `vigente_desde`, `numero`, `rotulo`;
  `ContextoSocietarioService::versaoVigente` (`:250-281`) devolve **null** quando não há
  versão validada, e o comentário de cabeçalho (`:38-43`) trata esse null como *informação*
  ("não há base"), não como ausência de resposta.
- `AtoSocietario::status` com 9 estados (`rascunho` → `concluido` + `cancelado`), rótulos em
  `ContextoSocietarioService:106-116`. `ultimosAtos` (`:286-306`) **exclui cancelado** de
  propósito, "porque listá-lo sugeriria à IA um histórico que não existe".
- `Documento::status` enum `rascunho|em_revisao|enviado_assinatura|assinado|em_execucao|finalizado|rescindido`
  (`2026_01_24_010001_create_documentos_table.php:22-30`).

Ou seja: **E8 é atendível com o que existe.** Os estados estão no banco e já há precedente
de decidir o que entra no contexto por causa deles.

**5.2 Rastreabilidade de uma geração de IA — o melhor precedente de "de onde veio".**
`database/migrations/2026_09_08_130001_create_ato_geracoes_ia_table.php`:

- `versao_base_id` **obrigatório** (`:41`) — "toda geração declara qual versão usou como base
  (§22). Sem versão vigente a geração nem começa";
- `base_documental` (`:55`) — de onde saiu o texto: `texto_extraido`, `documento_enviado`,
  `somente_estruturado` (constantes em `AtoGeracaoIa`; escolha em
  `GeracaoDocumentoIaService.php:103-105`);
- `ia_consumo_id` (`:63`) — amarra a linha à chamada exata de IA;
- `resposta_crua` (`:57`) guardada mesmo quando inválida, porque o crédito foi debitado;
- `regenerada_de_id` (`:69`) append-only.

Isso é **exatamente a forma da citação que o §12.1 pede**, só que aplicada a uma geração e
não a uma resposta de chat. O molde existe; falta o equivalente para `ia_mensagens`, que
hoje não tem campo nenhum de proveniência (`2026_08_29_130000...php:26-38`).

**5.3 O que NÃO existe:**

- Nenhuma tabela/coluna ligando uma mensagem de chat a fontes.
- Nenhum conceito de **cláusula** como entidade. O docx pede "cláusulas utilizadas como base";
  no banco existe `documentos.conteudo_html` (longText, `2026_04_17_000537_...`) e o arquivo
  em disco. Não há segmentação, numeração de cláusula, nem offsets. Citar "a cláusula 7.2"
  hoje só é possível pedindo ao modelo que transcreva — e transcrição de modelo é justamente
  o que E10 proíbe inventar.
- Nenhum deep-link canônico "abrir este registro" reutilizável pelo back-end (as rotas do
  front existem, mas não há um `urlDe($registro)` no servidor).
- `AtoConferencia` (`ato_conferencias`, Fatia C) compara registrado × minuta e aponta
  divergências — é o precedente mais próximo de "apontar trecho", vale olhar
  `app/Services/Societario/ConferenciaRegistroService.php` ao redigir a spec.

---

## 6. Custo e tamanho — o que dá para afirmar e o que não

### 6.1 Não consegui medir o volume real

Registro honesto, como pedido:

- Não há `.env` no worktree `staging` (`backend/.env` não existe; só `.env.example`).
- O `.env` do checkout principal aponta para `mysql://127.0.0.1:3306/saas_advogados`, mas
  **não há servidor MySQL escutando nessa porta nesta máquina** (`Connection refused`) e não
  há cliente `mysql` instalado.
- O banco de staging vive na VPS `76.13.175.17` (`deploy-staging.sh:3`, `docs/DEPLOY.md:93`);
  `ssh root@76.13.175.17` responde `Permission denied (publickey,password)` com as chaves
  desta máquina.

**Então os números de linhas por empresa continuam em aberto e precisam ser medidos antes de
fechar a decisão de indexação.** As consultas que resolvem isso, para rodar na VPS:

```sql
SELECT empresa_id, COUNT(*) FROM documentos GROUP BY empresa_id ORDER BY 2 DESC LIMIT 10;
SELECT empresa_id, COUNT(*) FROM partes GROUP BY empresa_id ORDER BY 2 DESC LIMIT 10;
SELECT empresa_id, COUNT(*) FROM atos_societarios GROUP BY empresa_id ORDER BY 2 DESC LIMIT 10;
SELECT empresa_id, COUNT(*) FROM notificacoes GROUP BY empresa_id ORDER BY 2 DESC LIMIT 10;
SELECT empresa_id, COUNT(*) FROM obrigacoes GROUP BY empresa_id ORDER BY 2 DESC LIMIT 10;
-- e o que decide indexação de texto:
SELECT COUNT(*) AS com_html, AVG(CHAR_LENGTH(conteudo_html)) AS media_chars,
       SUM(CHAR_LENGTH(conteudo_html)) AS total_chars
  FROM documentos WHERE conteudo_html IS NOT NULL AND conteudo_html <> '';
SELECT COUNT(*) FROM documentos WHERE arquivo_path IS NOT NULL;  -- só arquivo, sem texto no banco
```

### 6.2 O que dá para afirmar sem medir

**Não existe nenhuma infraestrutura de busca.** Varredura por `fulltext`, `FULLTEXT`,
`Scout`, `scout`, `embedding`, `pgvector`, `MATCH (` em `app/`, `database/migrations/` e
`composer.json`: **zero ocorrências**. `composer.json:8-21` tem dompdf, ilovepdf, laravel,
sanctum, socialite, tinker, phpword, fpdf/fpdi, smalot/pdfparser, stripe — nada de busca.
Não há sequer um endpoint de busca global em `routes/api.php`. Índices de `documentos` são
`empresa_id`, `pasta_id`, `status`, `data_vencimento`
(`2026_01_24_010001_create_documentos_table.php:56-60`) — nada textual.

**Onde o texto dos documentos vive, e por que isso decide tudo:**

| Origem | Onde está o texto | Consultável por SQL? |
|---|---|---|
| Documento gerado de modelo | `documentos.conteudo_html` (longText) | sim (`LIKE`, sem índice) |
| Documento enviado (upload) | arquivo em disco, `documentos.arquivo_path` | **não** |
| Ato societário registrado | arquivo (`ato_documentos`) | **não** — extração local via `smalot/pdfparser` em `ContextoSocietarioService::textoDaVersaoVigente` (`:327`) |
| PDF digitalizado (junta comercial) | imagem, sem camada de texto | **não** — a extração devolve null de propósito (`:310-326`), "melhor nada do que texto embaralhado dentro de um contrato" |

Ou seja: **parte relevante do acervo que o cliente quer consultável não tem texto em lugar
nenhum do banco.** Para responder "o que este contrato prevê sobre rescisão?" sobre um PDF
escaneado, o único caminho existente hoje é `AiService::analisarDocumento` (`:160`) mandando
o arquivo inteiro ao modelo — ação `analisar_arquivo`, 5 créditos, a chamada mais cara do
sistema (`config/ia.php:13-15`).

**Ordem de grandeza:**

- **Busca direta (SQL + contexto montado)**: reaproveita `ContextoSocietarioService` como
  molde, não precisa de infra nova, funciona bem quando a pergunta nomeia a entidade
  ("desta sociedade", "este contrato"). Custo: 1 chamada/turno + no máximo o teto de contexto.
- **Indexação (fulltext ou embeddings)**: tabela nova, pipeline de extração (que já é
  parcialmente impossível — PDF escaneado), worker, reindexação em toda escrita, **e** o
  problema de permissão do R7, que é mais caro que o índice em si. É de fato ordem de
  grandeza a mais de trabalho, como você suspeitava — e o gargalo não é o índice, é manter o
  sigilo correto sobre ele.

---

## 7. As decisões que ficam para você

### Decisão 1 — Como a permissão entra na busca: gate no chamador ou filtro por padrão?

Os dois precedentes da casa são opostos e ambos estão certos no seu contexto:

- **Gate no chamador** (`AutorizaAcaoDaEmpresa` + `ContextoSocietarioService` recebendo objeto
  já autorizado): simples, é o padrão de 40+ controllers. Mas cada controller tem **uma**
  habilidade fixa; o chat tem N, escolhidas em runtime.
- **Filtro por padrão** (`PastaSigilosaScope` + `EscapeHatchTest` travado em 0): a spec de
  pastas escolheu isso explicitamente porque 102 pontos de consulta garantiriam que um
  escapasse. O chat tem o mesmo problema, com dois agravantes — o scope existente desliga sem
  `request()->user()` (R2), e ele cobre só `Documento`/`Pasta`, não os 11 models vizinhos (R3).

Subdecisão embutida: se a Fatia D rodar **assíncrona** (fila/streaming), R2 vira certo e não
provável — ou você carrega o usuário explicitamente no contexto de execução em vez de
depender de `request()`, ou o chat fica síncrono.

### Decisão 2 — Busca direta ou indexação

Equivalente a: o chat responde **só sobre o que a pergunta nomeia** (uma sociedade, um
documento aberto na tela, um ato) — caminho barato, reaproveita o molde da Fatia C, e cobre
4 das 5 perguntas-exemplo do cliente — ou responde sobre **o acervo** ("existe algum contrato
que fale em X?"), que é a 5ª pergunta e exige índice.

Três dados que pesam: (a) não existe nenhuma infra de busca hoje; (b) documentos enviados e
PDFs escaneados não têm texto no banco de jeito nenhum; (c) o índice herda o problema de
sigilo de forma persistente (R7), que é o trabalho caro, não o índice. E os números reais de
volume por empresa **ainda não foram medidos** (§6.1) — talvez valha medir antes de decidir.

### Decisão 3 — Custo por turno, e qual ação do catálogo

Hoje `chat` custa 1 crédito fixo (`config/ia.php:32`) e o histórico de 20 mensagens já entra
no prompt a cada turno. Com contexto de dados anexado, o custo real por turno sobe sem que a
receita mude, e a margem inverte por volta de **~78.400 tokens de entrada** (§3.3). E se a
spec usar ferramentas/tool-calling, um turno vira **várias** chamadas ao provedor — e
`AiService` não suporta isso hoje (`callOpenAIChat:344-389` não manda `tools`), então é
método novo no funil, dentro da varredura de `MedicaoDasAcoesTest:161`.

Escolhas concretas: manter `chat` em 1 crédito e pôr teto duro de contexto? Criar
`chat_consulta` com preço próprio (a Fatia C precificou `societario_gerar_alteracao` em 5 por
"mandar o contrato inteiro no prompt" — o mesmo argumento se aplica)? Cobrar por chamada ao
provedor em vez de por turno?

### Decisão 4 (menor, mas precisa de resposta) — a forma da citação

`ato_geracoes_ia` mostra a forma boa: FK obrigatória para a fonte + marcador de "de onde saiu
o texto" + vínculo ao consumo. `ia_mensagens` não tem nada disso. Mas o cliente pede
**cláusula**, e não existe cláusula como entidade no banco — só `conteudo_html` inteiro ou um
arquivo. Citar documento/ato/obrigação é viável hoje; citar cláusula exige decidir se a
citação é estruturada (FK) ou textual (trecho transcrito, com o risco que E10 proíbe).
