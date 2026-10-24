# Ajustes Finais — Plano de Correções

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Fonte: comentários do `Ajustes Finais-No.pptx` (28 comentários, 22 slides), cada um
> conferido contra o screenshot do slide. Referência de slide (S1..S25) em cada item.

**Goal:** Fechar os 28 apontamentos de revisão do cliente: bugs de assinatura,
ajustes de Documentos, UI/menus, e integrações com os planos já existentes.

**Spec:** este arquivo é autocontido (fix-pack). Itens que pertencem ao plano
`2026-08-30-gestao-de-notificacoes.md` são delegados a ele, não duplicados.

## Global Constraints

- Testes em foreground via `backend/testar.sh`; nunca `config:cache`; nunca segredo em
  log/teste/commit. Staging antes de produção; produção só com confirmação explícita.
- Front: tokens `--primary: #0A05A1`, radius 0.625rem.
- Commits pequenos em pt-BR.

## Decisões assumidas (registradas, reversíveis)

1. **Assistente de IA no menu (S3):** o cliente perguntou "colocar dentro de
   Configurações?". Recomendação adotada: **não** — é ferramenta de uso diário, não
   configuração (a config de IA nem existe mais para a empresa). Fica no menu, mas
   desce para depois de DOCUMENTOS, agrupado com NOTIFICAÇÕES (S3 também pede
   Notificações abaixo de Documentos). Ordem final do menu empresa:
   DASHBOARD · PARTES · PROCURAÇÕES · CERTIDÕES · DOCUMENTOS · NOTIFICAÇÕES ·
   ASSISTENTE DE IA · EQUIPE · INTEGRAÇÕES · CONFIGURAÇÕES.
2. **Operação do contrato (S7):** o cliente aceita só capitalização pela IA, mas o
   cadastro prévio é o que ele pediu primeiro. Adotado: tabela
   `operacao_categorias` por empresa (CRUD em Configurações), campo Operação vira
   select com opção "outra" (texto livre capitalizado). IA continua preenchendo.
3. **Perfil "Operador" (S12):** o subtipo de usuário admin `advogado` é renomeado
   apenas no RÓTULO da interface para "Operador" (valor no banco permanece, evita
   migração de dado em produção).

## Tarefa 1: Variáveis de assinatura não são campos (S19, S20, S21, S23)

O cluster mais grave — quatro sintomas de uma causa: variáveis `{{ASSINATURA_*}}`
tratadas como variáveis comuns, e nomes com espaço (`{{ASSINATURA _PARTE_2}}`)
escapando da normalização.

- **S19**: no passo "3. Dados" do gerar documento, `ASSINATURA CONJUGE PARTE 2..10`
  aparecem como inputs obrigatórios. Corrigir: variável cujo nome normalizado
  (trim + colapsar espaços/underscores) casa com `ASSINATURA(_CONJUGE)?_PARTE_\d+`
  é âncora de assinatura: **não** vira input no passo Dados, **não** entra na
  validação de obrigatórios.
- **S20**: editor acusa "variável não preenchida: {{ASSINATURA _PARTE_2}}" — mesma
  normalização aplicada à validação do editor (variáveis de assinatura nunca contam
  como pendentes).
- **S21**: no DocuSign, a âncora da parte 2 não foi substituída porque o texto no
  docx é `{{ASSINATURA _PARTE_2}}` (espaço). A busca de âncora (fix ab74f4d, por
  papel da parte) passa a tolerar espaços/variações de underscore no nome da âncora.
- **S23**: documento com campos `ASSINATURA_CONJUGE_PARTE_N` gera envelope **sem** o
  cônjuge na lista de signatários. Corrigir: ao montar os signatários do envio
  (modal "Enviar para Assinatura Digital"), incluir automaticamente os cônjuges das
  partes cujo modelo tem âncora de cônjuge (nome/e-mail vindos do cadastro da parte;
  sem e-mail → aviso pedindo complemento, não envio silencioso sem o cônjuge).
- Testes: normalização (com/sem espaço, case), passo Dados sem inputs de assinatura,
  editor sem falso "pendente", montagem de signatários com cônjuge.

## Tarefa 2: Ciclo de vida do documento (S1.2, S8, S2, S15)

- **S8 — bloquear exclusão em assinatura**: `DocumentoController::destroy` recusa
  (422 `envelope_ativo`, mensagem "Cancele o envelope de assinatura antes de
  excluir") quando o documento tem envelope de assinatura ativo (ClickSign/DocuSign/
  ZapSign — checar pelo status `enviado_assinatura` E envelope não cancelado). Front
  esconde "Excluir documento" nesse estado e mostra tooltip. Teste por provedor.
- **S1.2 — metadados editáveis pós-assinatura**: hoje o bloco "Dados do contrato"
  bloqueia edição quando assinado. Liberar edição de metadados que NÃO tocam o
  arquivo (título, descrição, operação, vencimento, flags de risco, financeiro) em
  qualquer status; conteúdo do documento continua travado (decisão de 29/08 do
  financeiro: assinado mantém trava de conteúdo, baixa financeira funciona).
- **S2 — filtro "Com risco" morto**: na Gestão de Documentos, o chip/card COM RISCO
  não aplica filtro. Investigar o mapeamento do chip (provável parâmetro que o
  backend não reconhece — sintoma igual ao filtro de status da notificação) e
  cobrir com teste de request.
- **S15 — Exportar Gestão exporta só a página atual**: o XLSX é gerado no cliente a
  partir da lista paginada. Corrigir: buscar TODAS as linhas com os filtros atuais
  (endpoint com `per_page` alto ou laço de páginas) antes de montar o XLSX; indicador
  de progresso. Teste manual em staging com >1 página (73 docs no print).

## Tarefa 3: Menu de ações do documento (S1.1)

Reorganizar o dropdown AÇÕES de `ArquivosPage.tsx` (detalhe do documento) para a
ordem pedida, com separadores:

1. Ver documento (pré-visualizar; assinado quando existir — o item some se não)
2. Ver assinaturas
3. Enviar AR digital
--- separador ---
4. Baixar → submenu: PDF · DOCX (editável) · Documento assinado
5. Mover para pasta
6. Vincular documento
--- separador ---
7. Excluir documento (vermelho; oculto em assinatura — Tarefa 2/S8)

Itens que hoje existem e não estão na lista do cliente (Atualizar status, Editar
conteúdo/OnlyOffice, Substituir arquivo, Dar baixa) permanecem: Atualizar status e
Ver assinaturas ficam juntos; edição/substituição entram entre 2 e 3; Dar baixa fica
na seção do meio. O agrupamento pedido é o esqueleto; nada é removido sem ordem.

## Tarefa 4: Operação com categorias (S7) — decisão 2

- Migration `operacao_categorias` (`id, empresa_id FK, nome, timestamps`,
  unique(empresa_id, nome)); CRUD mínimo em Configurações (padrão das categorias de
  certidão que já existem: `Empresa\CertidaoCategoriaController`).
- Campo Operação (detalhe do documento e passo Dados) vira combobox: categorias da
  empresa + "Outra..." (texto livre, capitalizado ao salvar). IA (`analisar_metadados`)
  segue preenchendo; valor fora da lista só capitaliza.
- Teste: CRUD escopado por empresa; documento aceita categoria e texto livre.

## Tarefa 5: Menu lateral e UI global (S3, S11, S12, S6.2)

- **S3**: menu empresa na ordem da Decisão 1 (`EmpresaLayout.tsx`); balão "Ajuda"
  desalinhado no dashboard — corrigir posição/z-index do `HelpFloatingButton`.
- **S6.2**: menu admin "BANCO DE MODELOS" → "BIBLIOTECA DE MODELOS" (rótulo).
- **S11**: menu admin "TIMESHEET" → "GESTÃO DE HORAS" (rótulo; a página já se chama
  Gestão de Horas).
- **S12**: rótulo do subtipo `advogado` → "Operador" em `Admin` (form Novo/Editar
  Usuário e onde mais o rótulo aparecer — grep por "Advogado" no front admin).

## Tarefa 6: Biblioteca de Modelos (S4, S5, S6.1)

- **S4**: `BibliotecaPage.tsx` — aplicar padrão visual novo (fontes/fundo iguais às
  demais páginas; hoje destoa), consertar "Pré-visualizar" (não abre nada — provável
  rota/modal não ligado) e alinhar o badge "Já está nos seus modelos" (quebra o grid
  do card).
- **S5**: botão flutuante "Ajuda" cobre a paginação ("Próximo") — reposicionar/afastar
  o rodapé da lista.
- **S6.1 (pergunta do cliente "os indicadores funcionam?")**: responder na entrega:
  no admin dashboard, "Atividade no sistema" funciona (ações/dia) e "Acessos à
  landing page" é placeholder documentado (sem instrumentação). Nenhum código, só
  resposta — a menos que peçam a instrumentação (fora deste pacote).

## Tarefa 7: Seleção em lote e visualizador (S9, S22)

- **S9**: a barra azul de seleção repete ações do topo. Redesenhar para uma barra
  compacta única (contagem + Baixar + Enviar para Assinatura + X), colada ao rodapé
  sem cobrir a tabela, e remover a duplicidade com os botões do topo quando a
  seleção está ativa (o topo esconde "Selecionar"/"Exportar" durante a seleção).
- **S22**: a tela do app aparece DENTRO do passo 5 (Editor) — iframe recursivo: o
  iframe do OnlyOffice carregou o SPA (fallback de rota quando a URL do editor
  falha/expira). Corrigir: (a) diagnosticar a URL gerada no gerar-documento passo 5;
  (b) quando o OnlyOffice não responde, mostrar erro claro no lugar do iframe
  (nunca renderizar o app dentro dele — sandbox/`X-Frame-Options` na rota do SPA).

## Tarefa 8: Itens delegados e respostas (S10, S16, S24, S25, S14)

- **S24.1 (dashboard de notificações, botões não clicáveis)**: os chips
  Todos/Dentro do prazo/Vencendo/Esgotados e os cards não filtram → entra como
  correção na Tarefa 8 do plano de Gestão de Notificações (verificação final).
- **S24.2 (aviso interno de abertura/entrega/visualização)**: já é a Lacuna 3 do
  plano de Gestão de Notificações — nada a fazer aqui.
- **S25 (Relatório PDF + Excel no Controle)**: a Lacuna 7 daquele plano ganha
  **XLSX além do PDF** (preferência do cliente; xlsx já é dependência do front).
  Atualizar o plano de notificações (L7: "exportação PDF **e XLSX**").
- **S10 (como administrar créditos de IA)**: resposta na entrega: Admin → Planos →
  campo "Créditos de IA mensais" (cota por plano) + Admin → Consumo de IA (uso e
  custo por empresa); pacotes avulsos em config/ia.php. Sem código.
- **S16 (melhorias na IA de geração de modelos)**: proposta adicional — fora deste
  pacote; abrir conversa de escopo à parte.
- **S14 (form público de cadastro de parte)**: reduzir escala dos blocos (título,
  abas e inputs hoje gigantes), garantindo que profissão/nacionalidade permanecem na
  etapa própria. Ajuste visual, sem mudança de campos.

## Ordem sugerida

T1 (assinaturas — mais grave, produção) → T2 (ciclo de vida) → T3+T4 (documento) →
T5+T6 (menus/biblioteca) → T7 → T8 (delegações e respostas). Tudo em staging;
produção só com confirmação.
