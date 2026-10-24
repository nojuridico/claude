# Indicador financeiro nos documentos — spec, plano e critérios de aceitação

Data: 2026-08-28 · Status: decisões fechadas — aguardando ok para implementar
Etapa 3, item 6. Independente dos itens 4 e 5.

## Objetivo

Campo financeiro no documento e visão no dashboard, com marcação de em aberto/concluído.
Responder "quanto tenho a receber" sem virar sistema financeiro.

## Estado atual (verificado)

`documentos` **já tem** os campos financeiros:

| Coluna | Tipo | Situação |
|---|---|---|
| `valor_contrato` | `decimal(15,2)` | Existe, exposto no front (`ContratoFormPage`, `ArquivosPage`, `DashboardPage`) |
| `prazo_meses` | `int` | Existe |
| `indice_reajuste` | `varchar(50)` | Existe |
| `data_vencimento` | `date` | Existe, já usada pelos alertas |

**Nenhum dos 142 documentos de produção tem `valor_contrato` preenchido.** O campo existe
e aparece na interface, mas ninguém usa. Isso é o fato mais importante desta spec: o
problema não é falta de campo, é falta de motivo para preencher.

Não existe nada de liquidação: nenhuma coluna diz se o dinheiro entrou.

## Decisão tomada

| Questão | Decisão |
|---|---|
| O que é "em aberto/concluído" | **Um valor + status de liquidação** |

Descartado: parcelas por documento (vira módulo financeiro, não indicador) e derivar o
status do ciclo do documento (confunde o ciclo do contrato com o ciclo do dinheiro —
contrato assinado e não pago apareceria em aberto pelo motivo errado).

## Design

### Colunas novas em `documentos`

| Coluna | Tipo | Significado |
|---|---|---|
| `financeiro_direcao` | `enum('a_receber','a_pagar')` nullable | Nulo = documento sem efeito financeiro. É o padrão: a maioria dos documentos não é dinheiro |
| `financeiro_status` | `enum('em_aberto','concluido')` nullable | Só faz sentido com direção preenchida |
| `financeiro_liquidado_em` | `date` nullable | Data da baixa |

`valor_contrato` **não é duplicado**. Ele passa a ser o valor financeiro do documento —
uma verdade só, no lugar onde já está e já aparece na tela.

**Invariante:** direção nula ⇒ status e data nulos. Direção preenchida ⇒ status
obrigatório. Status `concluido` ⇒ `financeiro_liquidado_em` obrigatório. Validado no
request e garantido por teste; não por constraint de banco, porque MySQL 8 sem CHECK
confiável no schema atual.

### Vencido

Não é coluna. É derivado: `financeiro_status = 'em_aberto'` **e** `data_vencimento < hoje`.
Gravar "vencido" criaria um estado que precisa de job para virar sozinho — e job que
esquece de rodar mente na tela.

### Dashboard

Bloco novo em `GET /empresa/documentos/estatisticas` (endpoint que já existe):

```
financeiro: {
  a_receber_em_aberto:  { total: decimal, documentos: int },
  a_pagar_em_aberto:    { total: decimal, documentos: int },
  liquidado_no_ciclo:   { total: decimal, documentos: int },
  vencido_sem_baixa:    { total: decimal, documentos: int },
}
```

`liquidado_no_ciclo` usa o mês corrente. Os quatro números respeitam o escopo de pastas
sigilosas automaticamente, porque `Documento` carrega o scope global — documento em pasta
que a pessoa não alcança não entra na soma dela. **Isso precisa de teste**: uma soma que
vaza valor de pasta sigilosa é o mesmo vazamento do título, em forma de número.

### O bloco só aparece quando há o que mostrar

Se a empresa não tem nenhum documento com `financeiro_direcao` preenchida, o bloco não é
renderizado. Sem isso, todas as 9 empresas de produção ganhariam um painel de quatro zeros
no dia do deploy — que não ensina nada e sugere que o sistema está quebrado.

### Onde se preenche

1. **Formulário do documento** — direção, valor e vencimento juntos, numa seção
   "Financeiro" recolhida por padrão.
2. **Ação rápida "Dar baixa"** no menu do documento e na lista: marca `concluido` com a
   data de hoje, editável. É a ação que vai ser usada toda semana; enterrá-la dentro do
   formulário de edição garante que ninguém dá baixa.

### Permissão

Reusa `arquivos.editar`. Não cria habilidade nova: quem pode editar o documento pode dizer
que ele foi pago. Uma habilidade `financeiro.*` separada só faria sentido com um perfil
financeiro distinto do jurídico, que não existe hoje — e criar habilidade sem grupo que a
tenha reproduz a armadilha documentada em `DEPLOY.md`.

## Critérios de aceitação

**Campo**
1. Documento salvo com direção, valor e vencimento persiste os três; reabrir a tela mostra
   o que foi gravado.
2. Direção nula com status preenchido é recusado com mensagem em português.
3. Status `concluido` sem data de liquidação é recusado.
4. Documento sem direção continua salvando normalmente — o financeiro é opcional e não
   quebra o fluxo de quem não usa.

**Baixa**
5. "Dar baixa" muda o status para `concluido` e grava a data de hoje.
6. A baixa aparece no histórico do documento (`documento_historico`), com autor e data.
7. Quem não tem `arquivos.editar` não vê a ação e recebe 403 se chamar o endpoint direto.

**Dashboard**
8. Os quatro números batem com uma consulta SQL feita à mão sobre os mesmos documentos.
9. Documento em pasta sigilosa **não entra** na soma de quem não alcança a pasta.
10. Documento vencido e em aberto aparece em `vencido_sem_baixa` **e** em
    `a_receber_em_aberto` — são recortes, não categorias exclusivas. A tela precisa deixar
    isso claro.
11. Empresa sem nenhum documento com direção não recebe o bloco na resposta.

**Sem regressão**
12. Suíte verde. Os 142 documentos existentes continuam abrindo, listando e baixando, com
    os três campos novos nulos.

## Plano de implementação

**Fase 1 — Banco e modelo**
- Migration com as três colunas, todas nullable. Sem backfill: nulo é o estado correto
  para documento que não é dinheiro.
- `Documento`: fillable, casts, e um accessor `financeiro_vencido` derivado.
- Testes dos critérios 1–4.

**Fase 2 — Endpoints**
- Validação da invariante no `store` e no `update` de `DocumentoController`.
- `POST documentos/{id}/baixa-financeira`, atrás de `arquivos.editar`, registrando no
  histórico.
- Testes 5–7.

**Fase 3 — Dashboard**
- Bloco `financeiro` em `estatisticas`, com o corte por sigilo herdado do scope.
- Testes 8–11, incluindo o de vazamento por pasta sigilosa.

**Fase 4 — Interface**
- Seção "Financeiro" recolhida no formulário do documento.
- Ação "Dar baixa" no menu do documento e na lista.
- Cartões no dashboard, escondidos quando o bloco vem vazio.

**Fase 5 — Verificação**
- Suíte; roteiro em staging; produção conforme `docs/DEPLOY.md`.

## Riscos

**O campo continua vazio.** É o risco real: o `valor_contrato` já existe há meses e tem
zero uso. Três campos novos não mudam isso sozinhos. A ação "Dar baixa" visível na lista e
o bloco que só aparece quando há dado são as duas apostas para quebrar o ciclo; se em um
mês de produção o preenchimento continuar em zero, o problema é de fluxo de trabalho, não
de software, e vale conversar com os clientes antes de investir mais aqui.

**Soma que vaza sigilo.** O scope global protege, mas uma consulta futura escrita com query
builder cru — como as que `NotificacaoSigiloService` precisou usar — passaria por cima. O
critério 9 existe para travar isso agora; qualquer agregação nova precisa do mesmo teste.
