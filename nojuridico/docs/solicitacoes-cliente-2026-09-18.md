# Solicitações do cliente — rodada 18/09/2026

Fontes: `Ajustes-09.26.pptx` (12 comentários nativos + slides 7/8/14), 5 áudios (17/09 e 18/09), 2 prints.
Autor dos comentários: Gustavo Nojosa | Nojosa Advocacia.

Prazo pedido no áudio de 18/09 22:30: **produção até segunda-feira (21/09)**, para a estagiária começar
a trabalhar nas minutas dos modelos.

---

## A. Documentos / Modelos

| # | Origem | Pedido |
|---|--------|--------|
| A1 | Coment. slide 1 + áudio 22:30 | **Pré-visualizar modelo não funciona** na Biblioteca de Modelos. Cliente precisa ver o modelo antes de ativar. O fundo da página e o título ainda estão no layout antigo. |
| A2 | Coment. slide 2 | Barra azul de seleção em Meus Documentos ("2 selecionados") está ruim visualmente — melhorar. |
| A3 | Coment. slide 3 + slide 7 | **Obrigações com prazo indeterminado**: não obrigar data de validade. |
| A4 | Coment. slide 4 + slide 7 + áudio 22:28 | **TAGS (prioridade especial do cliente)**: substituir "Categorias de Operação" por tags e permitir tags em Meus Documentos, Notificações, Procurações — "em quase todos os itens, se possível". |
| A5 | Coment. slide 5 | Pastas (Gestão de Documentos): tags personalizáveis, filtros e **minimizar 100% as pastas**. |
| A6 | Coment. slide 6 | Novos tipos de campo no formulário de geração: balões de ajuda, tabelas coladas, dropdown, múltipla seleção, checkbox, radio, percentual e **campo calculado** (ex.: preço × % de comissão). |
| A7 | Slide 7 | Verificar se **assinaturas e ARs digitais** estão atualizando automaticamente. |
| A8 | Slide 7 | Como está sendo feita a **administração dos planos de IA**? |
| A9 | Slide 7 | **Exportar Gestão de Documentos em XLS traz só a primeira página** — corrigir. |
| A10 | Slide 7 | **Notificações indo para todos os usuários**, mesmo em perfis sem a opção marcada — corrigir. |

## B. Societário (liberar em produção após os ajustes básicos)

Áudio 22:29: liberar o módulo em produção **por empresa** (igual aos demais módulos, modular), para
começarem a cadastrar CASA8 e Dois Continentes. Ajustes surgidos em teste vêm depois.

| # | Origem | Pedido |
|---|--------|--------|
| B1 | Coment. slide 9 | Sócios/administração só permitem **incluir e encerrar** — falta edição ampla. |
| B2 | Coment. slide 10 | A minuta do ato é **documento externo** (modelo Word simples), não gerado internamente — ajustar. |
| B3 | Coment. slide 11 | Obrigações societárias: ajustar layout de tela. |
| B4 | Coment. slide 12 | Organograma: ajustar layout, **percentuais ilegíveis/pouco espaçados** e permitir **imprimir** (órgãos públicos exigem). |
| B5 | Coment. slide 13 | Criar **visualização rápida do documento registrado** (Atos). |

## C. IA

| # | Origem | Pedido |
|---|--------|--------|
| C1 | Coment. slide 15 + áudio 22:29 | Item da proposta: a IA consultar **informações internas da plataforma** — documentos, prazos, contratos sociais. Cliente não conseguiu testar; não sabe se está pronto. |

## D. Geral

| # | Origem | Pedido |
|---|--------|--------|
| D1 | Áudio 22:30 | **Balão de ajuda flutuante fica na frente do conteúdo.** Voltar ao canto e ganhar botão para minimizar / ficar bem pequeno ou invisível. |

---

## Já resolvido na rodada anterior (18/09)

- Certidões: filtros passaram a valer no servidor, filtro por envolvido, relatório PDF respeitando
  filtros, coluna de emissão, envolvidos sem truncamento, ordenação corrigida (`f5de41d`).
  Atendia os áudios de 17/09.

## Respostas às duas verificações que o cliente pediu (slide 7)

### A7 — "Verificar se assinaturas e ARs digitais estão atualizando automaticamente"

**Atualiza sozinho: parcialmente.**

- ClickSign e ZapSign têm webhook funcional (`routes/api.php:45-49`) **e** polling
  (`assinaturas:sincronizar-status`, a cada 15 min, `routes/console.php:39`).
- DocuSign tem o controller de webhook no código, mas o **DocuSign Connect nunca foi configurado
  do lado do provedor** — comentário do próprio time em `routes/console.php:36`. Hoje DocuSign
  depende 100% do polling, com defasagem de até 15 min.
- AR digital (GreenSign) atualiza só por polling, de hora em hora
  (`ar-digital:sincronizar-status`, `routes/console.php:42`). Não há webhook de AR.
- Os 10 commands existentes estão todos agendados — nenhum órfão.
- **Risco de infra, não de código:** `docs/DEPLOY.md` documenta o cron do backup, mas **não há
  nenhuma menção ao cron `* * * * * php artisan schedule:run`**, que é o que dispara tudo isso.
  Sem ele no servidor, nada roda sozinho por mais correto que esteja o `console.php`.
  **Conferir no servidor antes de responder ao cliente.**
- O polling processa no máximo 100 pendências por execução por provedor, sem monitoria.

### A8 — "Como está sendo feita a administração dos planos de IA?"

**Existe administração: parcial.**

- Medição num ponto único (`Services/Ia/IaExecutor::executar`), com ledger imutável em
  `ia_consumos`. Débito é **por empresa**, custo por ação vindo de `IaCatalogo`.
- O admin configura: preço global por ação e pacotes avulsos (`admin/ia/catalogo`) e a cota
  mensal **do plano** (`planos.creditos_ia_mensais`). Relatório de consumo por empresa é
  **somente leitura** (`admin/ia/consumo`).
- **Lacuna principal:** não existe tela nem endpoint para ajustar crédito/cota de **uma empresa
  específica**, nem para conceder crédito de cortesia. A única entrada fora da cota do plano é
  compra via Stripe. Hoje isso só se resolve trocando o plano da empresa ou mexendo no banco.
- Créditos esgotados devolvem HTTP 402 e a tela mostra banner com saldo, custo e data de
  renovação; nada é gravado nessa hora.

## O deploy de produção é uma promoção de release, não um deploy

Medido em 19/09 contra o remoto:

- `deploy.sh` (produção) faz `git pull origin main`. **`origin/main` está parado em 28/08**
  (só recebeu um commit de assets em 19/09).
- `deploy-staging.sh` faz `git pull origin worktree-dashboards-migration` — é daí que sai o staging,
  e é essa a linha onde o produto é desenvolvido.
- Distância entre as duas: **254 commits** e **47 migrations**.

Consequências práticas:

1. O que o cliente viu em **produção** (o print de "Exportar Gestão", por exemplo) é código de
   agosto. A correção do XLS é de **31/08** e está no staging, **não** em produção — a reclamação
   dele está certa para produção e desatualizada para staging.
2. "Liberar o societário em produção até segunda" significa promover 254 commits e rodar 47
   migrations — entre elas as de notificações extrajudiciais, créditos de IA e o societário inteiro.
   Isso é uma release com janela, backup e plano de rollback, não um `git pull`.
3. Antes de responder ao cliente item a item, vale separar o que é "bug" do que é
   "ainda não está em produção".

## Pendência levantada e não decidida

- **Procurações têm os mesmos defeitos das certidões** (relatório ignora filtros, recorte em JS, e os
  cards do topo contam só a página atual — números errados). Ficou fora do escopo anterior.
- Em certidões não existe estado "esperando" por apontamento; o cliente falou em "qual tá esperando".
  Modelar isso exige um estado por apontamento — pergunta em aberto para o cliente.
