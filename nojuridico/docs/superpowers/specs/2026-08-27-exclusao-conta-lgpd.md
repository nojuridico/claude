# Exclusão de conta (LGPD) — spec, plano e critérios de aceitação

Data: 2026-08-27 · Status: **implementado e verificado em staging** (2026-08-28) — produção pendente de confirmação

## Objetivo

Fluxo em que o próprio usuário exclui sua conta, com anonimização e tratamento dos dados
vinculados.

## Estado atual (verificado)

Não existe nada: sem `SoftDeletes`, sem anonimização, sem endpoint de exclusão, sem
registro de solicitação. `grep -rn "anonimiz\|excluirConta\|LGPD" app/` não retorna nada.

### O que um delete real destruiria

FKs apontando para `users`, por comportamento:

**`ON DELETE CASCADE` — apagados junto com o usuário:**

| Tabela | O que se perde |
|---|---|
| `timesheet_entries`, `demandas` (`usuario_id`) | **Horas lançadas e faturáveis** |
| `tickets` (2 FKs) | Histórico de suporte da empresa |
| `user_empresas` | Vínculo com a empresa |
| `notificacoes` | Notificações do usuário |
| `admin_impersonate_tokens`, `email_verificacoes` | Dados transitórios (irrelevantes) |

**`ON DELETE SET NULL` — preservados, mas com autoria apagada:**

`documentos.created_by`, `modelos.created_by`, `documento_historico.user_id`,
`activity_logs.user_id`, `modelos_admin.created_by`, `modelo_admin_categorias.created_by`.

Ou seja, apagar a linha destrói registro de horas que a empresa precisa para faturar e
apaga quem redigiu um documento jurídico — informação que a empresa tem obrigação de
manter e que não é dado pessoal do titular no sentido que a LGPD manda eliminar.

## Decisão tomada

| Questão | Decisão |
|---|---|
| Registro e histórico do usuário | **Anonimizar e manter vínculos** |

A LGPD (art. 16) admite conservação para cumprimento de obrigação legal e para exercício
regular de direitos. Anonimizar atende o titular — o dado deixa de identificá-lo — sem
destruir prova de autoria de ato jurídico nem o histórico operacional da empresa. Dado
anonimizado sai do escopo da lei (art. 12).

## Design

### 1. O que é anonimizado

Em `users`, na própria linha:

| Campo | Depois |
|---|---|
| `name` | `Usuário removido` |
| `email` | `removido+<uuid>@anonimizado.invalid` (único, `users.email` é unique) |
| `password` | hash aleatório e descartado |
| `google_id`, `avatar` | `null` |
| `ativo` | `false` |
| `email_verified_at` | `null` |
| `anonimizado_em` | `now()` (coluna nova) |

Todos os tokens Sanctum do usuário são revogados.

### 2. O que é mantido, e por quê

| Dado | Tratamento | Razão |
|---|---|---|
| `documentos`, `modelos` (`created_by`) | Mantém o vínculo, agora apontando para linha anônima | Autoria de ato jurídico; o documento é da empresa |
| `activity_logs` | Mantém | Trilha de auditoria; exercício regular de direitos |
| `timesheet_entries`, `demandas` | Mantém | Registro financeiro da empresa |
| `tickets` | Mantém, autor anônimo | Histórico de atendimento |
| `user_empresas` | Mantém, vínculo inativo | Sem ele, documento fica órfão de contexto |
| `notificacoes` | **Apagadas** | São do titular, sem valor para a empresa |
| `email_verificacoes` | **Apagadas** | Transitório |

`activity_logs.ip_address` e `user_agent` **são** dado pessoal: as linhas do usuário
excluído têm esses dois campos zerados, preservando ação e data.

### 3. Fora de escopo, e isso precisa ficar claro

`partes` guarda o volume maior de dado pessoal do sistema (CPF/CNPJ, RG/CNH, endereço,
representante legal, documentos anexados) — mas de **terceiros**, contrapartes dos
contratos da empresa. Não são dados do usuário que está excluindo a própria conta, e a
empresa é a controladora deles. Pedido de titular de `parte` é outro fluxo, não coberto
aqui.

### 4. Fluxo

1. Configurações → "Excluir minha conta". Tela lista o que será anonimizado e o que a
   empresa mantém, sem eufemismo.
2. Confirmação em duas etapas: senha atual **e** código de 6 dígitos enviado por e-mail
   (mesma mecânica de `EmailVerificacaoService`, com tipo próprio).
   Conta criada via Google, sem senha: só o código.
3. Verificação de bloqueio (item 5).
4. Execução em transação: anonimiza, apaga o que é do titular, revoga tokens, registra.
5. E-mail de confirmação ao endereço original **antes** da anonimização, e aviso aos owners
   das empresas do usuário.
6. Sessão encerrada.

### 5. Quando a exclusão é bloqueada

Se o usuário for **único owner** de empresa que tenha assinatura ativa ou outros usuários,
a exclusão é recusada com instrução para transferir a titularidade antes. Excluir aqui
deixaria a empresa sem administrador, com assinatura correndo e ninguém para cancelar.

### 6. Registro da solicitação

```
exclusoes_conta
  id
  user_id        FK users nullOnDelete
  solicitado_em  timestamp
  executado_em   timestamp nullable
  ip_address     string nullable
  origem         string        (ex.: autoatendimento)
  timestamps
```

É a prova de atendimento ao titular. Guarda o `user_id`, não o e-mail — o e-mail some na
anonimização, e guardá-lo aqui recriaria o dado que se acabou de eliminar.

### 7. Visibilidade para o admin

`/admin/usuarios` passa a marcar contas anônimas e a permitir filtrá-las, para não
parecerem cadastro corrompido. Elas nunca reaparecem em seletor de usuário nem recebem
e-mail.

### 8. Reversibilidade

**Não há.** A anonimização é definitiva por definição — se fosse reversível, não seria
anonimização. Por isso a confirmação em duas etapas e o bloqueio do item 5. A tela diz isso
com essas palavras.

### 9. Único owner de empresa vazia

Caso não coberto pelo bloqueio do item 5: usuário é o único owner, a empresa não tem outros
usuários e não tem assinatura ativa.

**Decisão (aprovada): a exclusão é permitida.** A empresa é marcada como inativa
(`empresas.ativo = false`) e todo o seu conteúdo — documentos, modelos, partes — é mantido.

O raciocínio: bloquear obrigaria o titular a encerrar a empresa para exercer um direito que
é dele, e apagar a empresa destruiria dado que não é só dele (partes são terceiros,
documentos podem ter efeito jurídico). Inativar atende o titular, para a cobrança e
preserva o que pode ser necessário depois.

A empresa inativada não aparece no seletor de unidades, não recebe alerta e não gera
cobrança. Se algum dia for preciso retomá-la, é decisão administrativa com um owner novo —
fora do escopo deste fluxo.

## Critérios de aceitação

**Anonimização**
1. Após excluir, a linha em `users` existe, com nome e e-mail substituídos e
   `anonimizado_em` preenchido.
2. O e-mail original não aparece em nenhuma tabela — verificado por busca no banco.
3. Login com as credenciais antigas falha; todos os tokens Sanctum foram revogados.
4. O e-mail original fica livre para um novo cadastro.

**Preservação**
5. Documentos e modelos criados pelo usuário continuam existindo, acessíveis à empresa,
   com autoria apontando para a linha anônima.
6. Lançamentos de timesheet e tickets continuam existindo e somando nos relatórios.
7. `activity_logs` do usuário continuam, com `ip_address` e `user_agent` zerados e ação e
   data intactas.
8. Notificações e verificações de e-mail do usuário foram apagadas.

**Fluxo e proteções**
9. Exclusão sem senha correta, ou sem o código do e-mail, é recusada.
10. Conta Google sem senha consegue excluir apenas com o código.
11. Único owner de empresa com assinatura ativa ou outros usuários recebe recusa com
    instrução de transferir titularidade.
12. Owners das empresas do usuário recebem aviso.
12a. Único owner de empresa vazia e sem assinatura ativa **consegue** excluir; a empresa
     fica `ativo = false` e seus documentos, modelos e partes continuam existindo.
12b. A empresa inativada some do seletor de unidades e para de gerar alerta e cobrança.
13. Uma linha em `exclusoes_conta` é criada, com `executado_em` preenchido.
14. A tela informa, antes de confirmar, que a ação é irreversível e o que a empresa mantém.

**Sem regressão**
15. Suíte verde; usuário anonimizado não quebra listagem de usuários, dashboard, relatório
    de horas nem tela de documentos.
16. Usuário anonimizado não aparece em seletor de responsável nem recebe e-mail de digest.

## Plano de implementação

**Fase 1 — Serviço de anonimização**
- Migration: `users.anonimizado_em`, tabela `exclusoes_conta`.
- `AnonimizacaoService::anonimizar(User): void` em transação, e
  `::motivoDeBloqueio(User): ?string` para a regra do item 5, incluindo a inativação de
  empresa vazia prevista no item 9.
- Testes dos critérios 1, 2, 5, 6, 7, 8, 11, 12a e 12b — direto no serviço, antes de
  qualquer rota.

**Fase 2 — Confirmação e endpoints**
- `POST /api/conta/exclusao/solicitar` → valida senha (quando houver) e envia o código.
- `POST /api/conta/exclusao/confirmar` → valida o código, chama o serviço, revoga tokens.
- Ambos com `throttle` (mesma abordagem do rate limit de login) — é rota destrutiva.
- Novo tipo de template de e-mail: código de exclusão, confirmação e aviso ao owner.
- Testes 3, 9, 10, 12, 13.

**Fase 3 — Efeitos no restante do sistema**
- Excluir anonimizados de seletores, do digest e de listagens de destinatário.
- Marcação e filtro em `/admin/usuarios`.
- Testes 15 e 16.

**Fase 4 — Interface**
- Seção em Configurações, com a lista do que acontece, dupla confirmação e aviso de
  irreversibilidade.
- Estado de bloqueio explicando como transferir titularidade.

**Fase 5 — Verificação**
- Suíte; roteiro em staging com conta comum, conta Google e conta owner; depois produção
  via `docs/DEPLOY.md`.

## Riscos

**Irreversível por natureza.** Erro no serviço não tem desfazer via aplicação — só restore
de backup, que traria junto tudo o que aconteceu depois. Mitigação: Fase 1 testada
isoladamente antes de existir rota que a acione, e a rota só aparece na Fase 2.

**`users.email` é unique.** Se dois usuários forem anonimizados, o placeholder precisa ser
único por usuário — daí o UUID. Um placeholder fixo quebraria a segunda exclusão com erro
de constraint no meio da transação.

**Sequestro de conta vira exclusão.** Quem tomar a sessão de alguém poderia excluir a
conta. Por isso senha **e** código por e-mail: o atacante precisaria também da caixa de
e-mail. Se você preferir uma janela de arrependimento, dá para anonimizar em definitivo só
após alguns dias — não foi o que você escolheu, e fica registrado como alternativa.

**Anonimizar não apaga backup.** Os backups diários retêm 7 dias e conterão o dado original
nesse período. É retenção legítima e limitada, mas precisa constar na política de
privacidade para o usuário não ser informado de forma incorreta.

---

## O que mudou durante a implementação

- **O código de confirmação mora na própria linha de `exclusoes_conta`**, como hash, com
  `codigo_expira_em` e `tentativas`. A spec previa "mesma mecânica de
  `EmailVerificacaoService`, com tipo próprio"; usar a tabela do pedido evitou uma tabela a
  mais e deixou a coisa no lugar certo — é o pedido que está pendente de confirmação. Cinco
  erros queimam o pedido. Expiração: 15 minutos.

- **`solicitar` e `confirmar` têm baldes de throttle separados.** Com um só, o pedido
  consumia uma das vagas e o 429 chegava antes da quinta tentativa, deixando a queima do
  código inalcançável — o limite frouxo mascarando o rígido. Descoberto pelo teste que
  conta as cinco tentativas.

- **O pedido é apagado quando o código não consegue sair.** Responder "não conseguimos
  enviar" e deixar um código válido no banco descrevia errado o que aconteceu. Aparecido na
  verificação em staging, onde o SMTP não entrega para os endereços de teste.

- **O bloqueio de único responsável é reavaliado no `confirmar`.** Entre pedir e confirmar,
  alguém pode ter entrado na empresa ou uma assinatura pode ter sido criada.

- **`assinaturas.data_fim` é NOT NULL.** A regra de "assinatura ativa" é `ativo = true` e
  `data_fim >= hoje`; não existe assinatura sem término, então o ramo `whereNull` que a
  primeira versão tinha era código morto.

- **Critério 12b, com precisão.** `/me` já marca `bloqueada` para toda empresa inativa, e é
  esse o mecanismo testado. A empresa também some do seletor de quem quer que seja, mas por
  construção: ela só pôde ser inativada porque não tinha outros usuários, e o único que
  tinha está anonimizado e sem login.

- **Na listagem da empresa a linha anonimizada continua aparecendo**, marcada. Sumir com ela
  esconderia o vínculo histórico. Em `/admin/usuarios` há filtro `?anonimizado=0|1`.

- **Achado fora do escopo, corrigido junto:** `planoPermiteHabilidade` negava
  `notificacoes.*`, `configuracoes.*`, `obrigacoes.*` e `ai_config.*` para todo não-owner,
  porque o prefixo dessas habilidades não corresponde a nenhum módulo vendável. Ver
  `CatalogoDeModulosTest`.
