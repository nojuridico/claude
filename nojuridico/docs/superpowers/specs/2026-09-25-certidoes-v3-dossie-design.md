# Certidões v3 — dossiê de regularidade por empresa

Data: 25/09/2026. Evolui a v2 (`2026-09-24-certidoes-v2-design.md`), que continua valendo (titular = Parte,
TitularResolver, IA sem inventar CNPJ, vencimento estimado, visualizador, backfill). O dono do produto achou
a v2 tímida: "quero algo profissional de verdade, que resolva todos os problemas do cliente".

## O trabalho real do cliente

O Gustavo (escritório) cuida das certidões de **várias empresas de um grupo** (Espírito Santo Holding e SPEs;
Dois Continentes e WU2 Brooklin/Cerro Corá). A estagiária emite ~20 certidões de uma vez; ele sobe em lote,
confere e manda **para cada empresa** um relatório da situação. Ele precisa responder, por empresa:
1. **Está regular?** Quais certidões estão válidas, vencendo, vencidas — e quais são **positivas** (têm
   apontamento/débito).
2. **O que falta?** Quais certidões exigidas ainda não foram emitidas.
3. **O que renovar?** O que vence nos próximos dias (hoje: tudo expira em ~30 dias).
4. **Mandar ao cliente** um relatório profissional **com as certidões** anexadas.
A lista plana de certidões (v1/v2) não responde nenhuma dessas perguntas sem trabalho manual.

## Conceitos novos

### C1. Tipos de certidão (catálogo)
A `certidao_categorias` já existente vira o **catálogo de tipos** (mesma tabela, sem quebrar nada):
novas colunas `validade_padrao_dias` (int, null = usa config, 30), `exigida` (bool — entra no dossiê como
"obrigatória"), `esfera` (`federal|estadual|municipal|trabalhista|judicial|cadastral|outra`), `ordem` (int),
`palavras_chave` (json, para classificar nome→tipo sem IA) e `descricao` (texto curto).

Catálogo padrão (semeado por empresa quando ela não tem nenhum tipo; comando + migration de dados para as
empresas que já usam certidões). Nomes curtos, profissionais:

| Tipo | Esfera | Exigida | Validade padrão |
|---|---|---|---|
| CND Federal (Receita Federal/PGFN) | federal | sim | 180 |
| CRF — Regularidade do FGTS | federal | sim | 30 |
| CNDT — Débitos Trabalhistas | trabalhista | sim | 180 |
| CND Estadual — Débitos Tributários | estadual | sim | 30 |
| Dívida Ativa Estadual | estadual | sim | 30 |
| CND Municipal — Tributos Mobiliários | municipal | sim | 30 |
| CND Municipal — Tributos Imobiliários | municipal | não | 30 |
| Distribuição Cível — 1º grau (TJ) | judicial | sim | 30 |
| Distribuição Cível — 2º grau (TJ) | judicial | não | 30 |
| Distribuição Federal (TRF) | judicial | sim | 30 |
| Falências e Recuperações | judicial | sim | 30 |
| Protestos | judicial | não | 30 |
| Certidão Simplificada (Junta Comercial) | cadastral | sim | 30 |
| Certidão Específica (Junta Comercial) | cadastral | não | 30 |
| Comprovante de Inscrição CNPJ | cadastral | não | 30 |

Validades são padrão editável — a data declarada no documento sempre vence; sem data: `validade_padrao_dias`
do tipo; sem tipo: 30 (regra do escritório). `vencimento_estimado` continua marcando o caso sem data.
Palavras-chave iniciais derivadas dos nomes reais de prod (ex.: "Regularidade do FGTS", "Débitos
Trabalhistas", "Dívida Ativa", "Distribuições Cíveis" + "Segundo Grau", "Simplificada", "Específica",
"Inscrição e de Situação Cadastral", "Tributos Mobiliários", "Tributos Federais").

### C2. Resultado da certidão
`certidoes.resultado`: `negativa` | `positiva` | `positiva_efeito_negativa` | `indeterminado` (default).
A IA extrai; o usuário confirma. Legado: `possui_apontamentos_pendencias = true` → `positiva`, senão
`negativa` quando há arquivo, senão `indeterminado`. "Positiva com efeito de negativa" conta como regular.

### C3. Vigente × substituída (renovação)
Por titular + tipo existe **uma certidão vigente**; ao salvar outra do mesmo titular e tipo com emissão mais
recente, a anterior vira `substituida_por_id` (histórico preservado, fora dos totais). Coluna
`substituida_por_id` (FK certidoes, nullOnDelete). Nada é apagado. Backfill aplica a regra no legado.

### C4. Situação (calculada, nunca gravada)
Para cada certidão vigente: `vencida` (venc < hoje), `vencendo` (venc ≤ hoje + 15 dias — config
`certidoes.janela_vencendo_dias`), `valida`. Para cada tipo exigido sem certidão vigente: `faltando`.
Positiva (resultado `positiva`) é um alerta independente da validade.
**Regularidade da empresa** (só tipos exigidos contam; `positiva_efeito_negativa` conta como regular):
- `irregular`: alguma exigida `vencida` ou `faltando`, ou qualquer vigente com resultado `positiva`;
- `atencao`: não é irregular, mas alguma exigida está `vencendo`;
- `regular`: todas as exigidas `valida` e nenhuma positiva.
Percentual = exigidas `valida` ou `vencendo` / total de exigidas.

## Experiência (frontend)

Inspiração: painéis de compliance/fiscal (Linear/Stripe dashboard) — denso, calmo, status por cor + texto
(nunca só cor), tabelas limpas, zero "cara de CRUD".

### T1. Painel de certidões (nova home do módulo, substitui a grade de pastas)
- Faixa de indicadores do grupo: empresas regulares/atenção/irregulares, certidões vencendo em 15 dias,
  vencidas, faltando, positivas.
- **Lista de empresas** (uma linha por titular): nome + CNPJ, selo de regularidade, barra "8 de 10 em dia",
  chips de pendências ("2 vencendo", "1 faltando", "1 positiva"), próxima data de vencimento, ação "Abrir
  dossiê". Ordenada por gravidade (irregular primeiro). Busca.
- Alternador **Matriz**: tabela empresas × tipos exigidos, cada célula um marcador de status (válida,
  vencendo com dias, vencida, faltando, positiva) com tooltip e clique abrindo a certidão. É a visão que o
  escritório imprime/mostra em reunião.
- "Sem titular" aparece como pendência de organização (link para resolver), não como empresa.
- Lista plana (todas as certidões, filtros atuais) continua disponível como "Todas as certidões".

### T2. Dossiê da empresa (`/certidoes/empresa/:parteId`)
- Cabeçalho: nome, CNPJ (copiável), selo de regularidade grande, % em dia, data da certidão mais antiga a
  vencer. Ações: **Gerar relatório** (PDF), **Baixar dossiê** (PDF único: relatório + todas as certidões
  vigentes anexadas, na ordem do catálogo), **Adicionar certidões** (lote já com este titular).
- **Checklist por esfera** (Federal, Trabalhista, Estadual, Municipal, Judicial, Cadastral): uma linha por
  tipo — status, emissão, validade (com "estimado"), resultado, órgão, ações (visualizar, renovar =
  subir nova, histórico). Tipos exigidos sem certidão aparecem como "Faltando" com ação "Adicionar".
- Tipos não exigidos só aparecem se houver certidão.
- Histórico por tipo (substituídas), colapsado.
- Apontamentos das positivas destacados no topo ("Pendências a resolver").

### T3. Entrada em lote (reescrita da revisão)
Fluxo em 3 passos com indicador: **Enviar → Conferir → Concluído**.
- Conferir = **tabela única** com todos os arquivos (TanStack Table): arquivo, tipo (select do catálogo),
  titular (seletor), emissão, validade (+ estimado), resultado, alerta por linha (sem titular, sem tipo,
  "vai substituir a vigente de 12/09", "duplicada no lote", "positiva"). Edição inline. Seleção múltipla +
  "Aplicar titular/tipo às selecionadas". Clique na linha abre o **painel lateral** com o PDF (pdf.js ou
  iframe) e os demais campos (órgão, apontamentos, texto lido).
- Botão salvar só com contagem clara ("Salvar 20 certidões · 3 substituem vigentes").
- Concluído: resumo por empresa com link para cada dossiê.

### T4. Catálogo de tipos (Configurações → Tipos de certidão)
Tela para editar nome, esfera, exigida, validade padrão, ordem, palavras-chave. Substitui a tela atual de
categorias (mesma rota/entrada de menu, título novo).

### T5. Formulário individual
Mesmo formulário da v2, com Tipo (catálogo) no lugar de "Categoria", Resultado, e aviso quando for
substituir a vigente.

## Backend (contrato)

Rotas (prefixo `/api/empresa`, todas escopadas por empresa como as atuais; rotas estáticas antes de
`certidoes/{id}`):

| Método | Rota | Resposta |
|---|---|---|
| GET | `certidoes/painel` | `{ indicadores: {...}, empresas: [{parte: {id,nome,documento,tipo}, regularidade: 'regular'|'atencao'|'irregular', exigidas_total, exigidas_em_dia, vencendo, vencidas, faltando, positivas, proximo_vencimento}], sem_titular: n, tipos_exigidos: [{id,nome,esfera,ordem}] }` |
| GET | `certidoes/matriz` | `{ tipos: [...exigidos], linhas: [{parte, celulas: {<tipo_id>: {situacao, certidao_id|null, data_vencimento|null, dias|null, resultado|null}}}] }` |
| GET | `certidoes/dossie/{parteId}` | `{ parte, regularidade, percentual, esferas: [{esfera, itens: [{tipo, situacao, certidao|null, historico: [certidao...]}]}], pendencias: [{certidao_id, tipo, apontamentos:[...] }] }` |
| GET | `certidoes/dossie/{parteId}/relatorio` | PDF (dompdf) — relatório profissional |
| GET | `certidoes/dossie/{parteId}/pacote` | PDF único: relatório + certidões vigentes (FPDI; imagens convertidas para página) |
| GET/POST/PUT/DELETE | `certidoes/tipos` … | CRUD do catálogo (substitui/estende `categorias`) |
| POST | `certidoes/analisar-arquivo-ia` | + `tipo_id` (classificado no catálogo: IA recebe a lista e devolve o id; fallback palavras-chave), `resultado`, `substituira: {certidao_id, data_emissao}|null` |
| POST/PUT | `certidoes` | aceitam `categoria_id` (tipo) e `resultado`; aplicam C3 e validade C1 |
| GET | `certidoes` | itens trazem `tipo`, `resultado`, `situacao`, `substituida_por_id`; `?vigentes=1` |

Relatório PDF: A4 retrato, cabeçalho com marca do escritório (usar `empresas.logo`/cores se existirem),
empresa titular + CNPJ, data/hora de geração, selo de regularidade, quadro por esfera (tipo, órgão,
emissão, validade, resultado, situação com cor + texto), seção de pendências (apontamentos), rodapé com
paginação e "Gerado pelo NoJurídico". Sem dados de outras empresas.

## Organização do legado
Comando `certidoes:organizar {--empresa=} {--dry-run}`: semeia catálogo se faltar; classifica `categoria_id`
por palavras-chave do nome (sem IA; o que não casar fica sem tipo e aparece como pendência de organização);
define `resultado`; aplica C3 (vigente/substituída). Idempotente. Roda em staging nas empresas importadas
(14 e 15) antes de mostrar.

## Testes
Catálogo e semeadura; classificação por palavras-chave com os nomes reais; C2 legado; C3 substituição (e
não substituir quando a nova é mais antiga); situação/regularidade (faltando, vencendo, vencida, positiva,
positiva com efeito de negativa = regular); painel/matriz/dossiê com isolamento por empresa; relatório e
pacote geram PDF válido (FPDI lê o resultado); rota de pacote com certidão sem arquivo; tipos CRUD.
Frontend: typecheck + build.
