# IA nativa com medição e créditos — spec, plano e critérios de aceitação

Data: 2026-08-28 · Status: decisões fechadas — aguardando ok para implementar
Etapa 3, item 5. Independente dos itens 4 e 6, e o maior dos três: é o único que mexe em
faturamento.

## Objetivo

1. IA nativa nas contas, incluindo **chat**, que hoje não existe para a empresa.
2. Medição de uso **por usuário**.
3. Cota de créditos por plano, com bloqueio ao esgotar e venda de pacote avulso.

## Estado atual (verificado)

### O que já roda

`AiService` é chamado em **20 pontos**, todos via OpenAI — a primeira versão desta spec
contou 9, porque só olhou os dois `AiController`. Levantamento completo ao escrever o plano:

| Contexto | Ações |
|---|---|
| Empresa (`Empresa\AiController`) | `gerarModelo`, `sugerirClausula`, `melhorar`, `sugerirFuncaoPartes` |
| Empresa (outros controllers) | `CertidaoController::analisarAnexoComIa` e `analisarArquivoComIa`, `DocumentoController::analisarUploadComIa` e `sugerirObrigacoesIa`, `ModeloController::analisarMetadadosIa` |
| Admin (`Admin\AiController`) | `gerarModelo`, `avaliar`, `tirarDuvida`, `sugerirClausula`, `melhorar` |
| Admin (outros) | `ModeloAdminController::analisarMetadadosIa` |
| Ping de configuração | `Empresa\AiConfigController::testar`, `Admin\AiConfigController::testar` — não são uso do produto |

As análises de arquivo (`analisarDocumento`) mandam o PDF/imagem inteiro ao modelo e são
as chamadas **mais caras** do sistema; ficaram fora da primeira contagem e precisam entrar
no catálogo de créditos com peso próprio.

**Não existe chat para a empresa.** `tirarDuvida` só existe no admin. O painel "Assistente
IA" do dashboard oferece apenas gerar modelo.

### Configuração

`ai_configs`: `empresa_id`, `provider`, `model`, `api_key`, `api_url`, `max_tokens`,
`temperature`. Dez linhas em produção:

| Escopo | Linhas | Situação |
|---|---|---|
| Empresas 2, 7, 9, 10, 42, 46 | 6 | Ativas, chave própria, `gpt-4o` |
| Empresa 1 | 1 | `ativo = 0` |
| Global (`empresa_id NULL`) | 3 | Servem o admin |
| Empresas 44 e 48 | 0 | Sem configuração alguma |

`AiConfig::ativaPara($empresaId)` filtra por `empresa_id` **exato — não há fallback para a
global**. Empresa sem linha própria não tem IA alguma: recebe "Nenhuma configuração de IA
ativa para esta empresa". Ou seja, das 9 empresas, **6 têm IA e as demais não têm nada**.

As 3 linhas globais são redundantes entre si: `ativaPara(null)` faz `first()`, então na
prática só a de menor id é usada.

### Os dois fatos que definem o trabalho

**1. O `usage` é descartado.** `gerarTexto()` devolve `string`:

```php
$data = $response->json();
return $data['choices'][0]['message']['content'] ?? '';
```

A OpenAI manda `usage` com `prompt_tokens`, `completion_tokens` e `total_tokens` na mesma
resposta. O dado que sustenta toda a cobrança já chega e é jogado fora nessa linha.

**2. Gemini é código morto.** O construtor lança exceção se `provider !== 'openai'`, então
`callGemini` e `callGeminiWithFile` nunca executam.

### O que já existe para apoiar

- Precedente de cota com excedente nos planos: `limite_envelopes_greensign` e
  `valor_excedente_envelope`.
- `stripe/stripe-php ^20.1` instalado. **Cashier não** está.
- `empresas.stripe_customer_id` e `assinaturas.stripe_subscription_id` preenchidos.
- `max_tokens = 4096` por configuração — já é um teto por chamada.

## Decisões tomadas

| Questão | Decisão |
|---|---|
| Quem paga o provedor | **NoJurídico fornece e cobra** |
| Unidade que o cliente compra | **Créditos por ação** |
| Ao esgotar a cota | **Bloqueia e oferece pacote avulso** |
| As 6 chaves próprias | **Migram todas para a cota** |

Descartados: tokens como unidade de venda (não diz nada para um advogado, e o mesmo
documento custa diferente a cada vez), gerações sem contar token (risco de margem em
cliente pesado), e excedente cobrado depois (assume risco de inadimplência sobre custo já
gasto com o provedor).

## Design

### a) `gerarTexto()` passa a devolver o consumo

É a mudança que destrava tudo o mais.

```php
final class RespostaIA
{
    public function __construct(
        public readonly string $texto,
        public readonly int $tokensEntrada,
        public readonly int $tokensSaida,
        public readonly string $modelo,
    ) {}
}
```

`gerarTexto()` e `analisarDocumento()` passam a devolver `RespostaIA`. Os 9 chamadores
passam a ler `->texto`. É refatoração mecânica, mas toca todos os pontos de IA de uma vez —
por isso é fase própria, com a suíte verde antes de qualquer coisa nova.

Se o provedor não devolver `usage` (erro de rede parcial, resposta truncada), os tokens
vêm zerados e o consumo é registrado como **estimado**, nunca ignorado — ver "Falha de
medição" nos riscos.

### b) Ledger: `ia_consumos`

| Coluna | |
|---|---|
| `empresa_id`, `user_id` | Quem consumiu. `user_id` é o que atende "medição por usuário" |
| `acao` | `gerar_modelo`, `sugerir_clausula`, `melhorar`, `sugerir_funcao_partes`, `chat`, `avaliar` |
| `tokens_entrada`, `tokens_saida` | O que o provedor reportou |
| `creditos` | Debitado (positivo) ou creditado (negativo, na compra de pacote) |
| `modelo` | `gpt-4o`, para conciliar custo quando o modelo mudar |
| `custo_centavos` | Custo estimado para a NoJurídico, para medir margem |
| `medicao` | `provedor` ou `estimada` |
| `ciclo_inicio` | Data de início do ciclo a que o consumo pertence |

**Linha imutável.** Nunca é atualizada nem apagada — é o extrato que sustenta a fatura e a
conversa com um cliente que discorda do consumo.

Índice em `(empresa_id, ciclo_inicio)` para o saldo, e em `(empresa_id, user_id, ciclo_inicio)`
para o relatório por pessoa.

### c) Catálogo de créditos

Em `config/ia.php`, versionado em código — não em banco. Mudança de preço é decisão de
produto que merece passar por revisão e ficar no histórico do git:

```php
'creditos_por_acao' => [
    'gerar_modelo'           => 5,
    'analisar_arquivo'       => 5,   // certidão/documento: manda o arquivo inteiro ao modelo
    'avaliar'                => 3,
    'sugerir_obrigacoes'     => 2,
    'analisar_metadados'     => 2,
    'sugerir_clausula'       => 1,
    'melhorar'               => 1,
    'sugerir_funcao_partes'  => 1,
    'chat'                   => 1,
],
```

`planos.creditos_ia_mensais` (int, nullable). Nulo = plano sem IA.

O valor de cada ação é gravado no ledger no momento do consumo. Mudar a tabela depois não
reescreve o passado.

### d) Saldo e ciclo

Saldo **calculado**, não guardado: `creditos_ia_mensais` menos a soma de `creditos` do
ciclo corrente. Um saldo materializado exige transação em todo consumo e diverge do extrato
no primeiro bug; a soma sobre um índice é barata e nunca mente.

**O ciclo casa com `assinaturas.data_inicio`**, não com mês-calendário. Quem assina dia 20
não pode receber cota cheia por 10 dias. `ciclo_inicio` é o aniversário mensal mais recente
da data de início.

### e) Bloqueio e pacote avulso

Antes de cada chamada: se `saldo < custo da ação`, o endpoint devolve **402** com

```json
{ "message": "Seus créditos de IA acabaram.", "codigo": "creditos_esgotados",
  "saldo": 0, "custo_da_acao": 5, "renova_em": "2026-09-20" }
```

A tela oferece comprar pacote ou subir de plano. **Só a IA para** — o resto do sistema segue
funcionando.

Pacote avulso: compra pontual via Stripe (`PaymentIntent`, sem assinatura nova), e o crédito
entra no ledger como linha de `creditos` negativo com `acao = 'compra_pacote'`. Pacotes
definidos em `config/ia.php`.

O débito acontece **depois** da resposta do provedor, com o consumo real. Debitar antes
cobraria por chamada que falhou.

### f) Chat nativo

`POST /empresa/ia/chat`, com histórico em `ia_conversas` e `ia_mensagens`, por usuário.
Cada mensagem do assistente consome 1 crédito e gera uma linha no ledger.

O histórico é do usuário, não da empresa: conversa sobre um contrato sigiloso não pode
aparecer para um colega. Segue a mesma regra do sino — quem não alcança não vê.

### g) Chave única

A configuração global (`empresa_id NULL`) vira a configuração da plataforma. As 3 linhas
globais redundantes são consolidadas em uma. As 6 linhas de empresa são **desativadas**, não
apagadas: guardam a chave que o cliente forneceu, e apagar dado de cliente sem pedir não é
nossa decisão.

`AiConfig::ativaPara()` deixa de existir; entra `AiConfig::daPlataforma()`.

### h) Visibilidade

- **Empresa:** consumo do ciclo, saldo, quanto falta para renovar, e a quebra por usuário
  (atrás de `usuarios.visualizar` — ver quem gastou o quê é dado de gestão).
- **Cada usuário:** o próprio consumo, sempre.
- **Admin:** consumo por empresa, custo estimado e margem.

Seguindo a referência do Nexo, a tela da empresa mostra o consumo em linguagem de valor
("12 documentos gerados"), com os créditos ao lado — não tokens.

## Critérios de aceitação

**Medição**
1. Toda ação de IA bem-sucedida grava exatamente uma linha em `ia_consumos`, com
   `empresa_id`, `user_id`, `acao` e os tokens reportados pelo provedor.
2. Chamada que falha (erro do provedor, timeout) **não** grava consumo nem debita crédito.
3. Resposta sem bloco `usage` grava a linha com `medicao = 'estimada'` e tokens estimados,
   nunca zero silencioso.
4. Linha de `ia_consumos` nunca é atualizada nem apagada por nenhum fluxo da aplicação.

**Créditos e saldo**
5. O saldo é `creditos_ia_mensais` menos a soma do ciclo corrente, e bate com a soma feita
   à mão sobre o ledger.
6. O ciclo vira no aniversário mensal de `assinaturas.data_inicio`, não no dia 1º.
7. O custo em créditos gravado é o vigente no momento do consumo; alterar `config/ia.php`
   depois não muda linha antiga.
8. Empresa com `creditos_ia_mensais` nulo não acessa IA nenhuma e recebe mensagem dizendo
   que o plano não inclui.

**Bloqueio**
9. Com saldo menor que o custo da ação, o endpoint devolve 402 com `codigo`,
   `saldo`, `custo_da_acao` e `renova_em`.
10. Bloqueio de IA **não** impede login, documentos, assinatura ou qualquer outro módulo.
11. Ação que custa 5 créditos com saldo 4 é recusada antes de chamar o provedor — nenhum
    custo é gasto com a OpenAI.

**Pacote avulso**
12. Compra concluída lança crédito no ledger e o saldo sobe na hora.
13. Compra não concluída ou recusada não lança crédito.
14. Crédito comprado não expira no fim do ciclo — só a cota do plano renova.

**Chat**
15. Usuário com saldo conversa e recebe resposta; cada resposta debita 1 crédito.
16. Histórico de conversa é visível só para quem conversou.

**Migração**
17. Depois de virar a chave, as 6 empresas que tinham chave própria continuam usando IA,
    agora consumindo créditos do plano.
18. As linhas de `ai_configs` dessas empresas ficam `ativo = false`, com a chave preservada.
19. As 3 empresas que hoje não têm IA funcionando passam a ter, conforme a cota do
    plano: **OLIMPUS** (id 1, configuração desativada), **MARIN** (id 44) e **GRUPO
    ESPIRITO SANTO** (id 48), estas duas sem configuração alguma.

**Sem regressão**
20. Suíte verde. Os **20 pontos** de chamada de IA continuam funcionando com a assinatura nova de
    `gerarTexto()`/`analisarDocumento()`.
21. Nenhum uso de IA acontece sem passar pelo ledger — teste que varre os chamadores de
    `AiService` e falha se algum não registrar consumo.

## Plano de implementação

**Fase 1 — `RespostaIA`**
- `gerarTexto()` e `analisarDocumento()` devolvem `RespostaIA`; os 9 chamadores atualizados.
- Nada de novo comportamento. Suíte verde antes de seguir.
- Testes 20.

**Fase 2 — Ledger**
- Migrations: `ia_consumos`, `planos.creditos_ia_mensais`.
- `IaConsumoService`: `registrar()`, `saldo()`, `cicloAtual()`.
- Testes 1–7 no serviço, antes de existir rota que os acione.

**Fase 3 — Débito e bloqueio**
- Verificação antes da chamada e registro depois, num único ponto por onde as 9 ações
  passam — não espalhado por controller.
- Renderer de 402 em `bootstrap/app.php`, junto dos outros já em pt-BR.
- Testes 8–11, 21.

**Fase 4 — Chave única**
- Consolidação das 3 configurações globais em uma; `daPlataforma()`.
- Migration desativando as 6 de empresa, preservando a chave.
- Testes 17–19.

**Fase 5 — Pacote avulso**
- `PaymentIntent` no Stripe, webhook de confirmação, crédito no ledger.
- Testes 12–14.

**Fase 6 — Chat nativo**
- `ia_conversas`, `ia_mensagens`, endpoint e painel.
- Testes 15–16.

**Fase 7 — Visibilidade**
- Painel de consumo para empresa, usuário e admin.

**Fase 8 — Verificação**
- Suíte; roteiro em staging com cota pequena para exercitar o bloqueio de verdade;
  produção conforme `docs/DEPLOY.md`.

## Riscos

**Falha de medição é prejuízo silencioso.** Se o `usage` não vier e a linha for gravada com
zero, a NoJurídico paga a OpenAI e não debita ninguém. Daí `medicao = 'estimada'`: o
consumo entra com estimativa por tamanho de texto e fica marcado para conferência. Um
relatório de linhas estimadas por ciclo deve ser olhado nos primeiros meses — se a
proporção for alta, o problema é de integração, não de cobrança.

**Definir a cota no escuro.** Ninguém sabe hoje quanto as 6 empresas consomem, porque nunca
foi medido. Definir `creditos_ia_mensais` antes de ter um mês de ledger é chute, e chute
apertado trava cliente que usava à vontade. **Mitigação: as fases 1–2 podem subir para
produção sozinhas** — elas só medem, não bloqueiam. Um ciclo de dado real antes de ligar a
fase 3 transforma o chute em decisão.

**Cobrar por trabalho perdido.** Débito depois da resposta protege contra falha do
provedor, mas não contra o cliente que gera um modelo e o descarta. É custo real e é
justo cobrar — mas precisa estar claro na tela **antes** do clique, não depois.

**Chave única concentra risco.** Uma chave para todos os clientes: se vazar, vaza para
todos, e um cliente com uso anômalo consome o limite da conta OpenAI inteira. Mitigações:
limite de gasto na própria conta OpenAI, e a cota por empresa, que já é o teto natural.

**Stripe sem Cashier.** A compra de pacote é `PaymentIntent` cru mais webhook. É menos
código que adotar o Cashier agora, mas exige tratar idempotência do webhook à mão — crédito
lançado duas vezes por reentrega do Stripe é o erro clássico. O critério 12 precisa cobrir
reentrega.

**`prazo_meses` e `indice_reajuste` não têm relação com isto.** Registrado porque os dois
campos financeiros do item 6 estão no mesmo documento e a confusão é fácil: a cota de IA é
da empresa e do ciclo da assinatura, não do contrato.
