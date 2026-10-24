# Pastas sigilosas e perfil de acesso — spec, plano e critérios de aceitação

Data: 2026-08-27 · Status: decisões fechadas — aguardando seu ok para implementar
Depende de: `2026-08-27-revisao-permissoes.md` (fases 1–3)

## Objetivo

1. Pastas restritas a grupos e/ou pessoas dentro de *Meus Documentos*.
2. Perfil de usuário que **gera** documentos a partir de modelos, mas não **edita** modelos.

## Estado atual (verificado)

- `pastas`: `id`, `empresa_id`, `pasta_pai_id` (nullable, auto-relacionada), `nome`, `cor`.
  Não há nenhum conceito de acesso.
- `documentos.pasta_id` é nullable com `nullOnDelete` — documento pode estar solto na raiz.
- **`Documento::` aparece 102 vezes em 15 arquivos.** Listagem, busca, dashboard,
  estatísticas, vínculos, contratos, obrigações, assinatura, exportação.
- Habilidades de modelo hoje: `modelos.visualizar`, `modelos.editar`, `modelos.excluir` e
  `modelos.criar` (esta última quebrada — ver spec de permissões, item E). **Não existe
  separação entre usar um modelo e editá-lo.**

## Decisões tomadas

| Questão | Decisão |
|---|---|
| Granularidade da restrição | Por grupo **e** por usuário, com herança para subpastas |
| Modelagem do perfil "só gera" | Grupo pré-configurado (dado), editável pelo cliente |

## Design

### 1. Por que filtro por consulta não serve

Com 102 pontos de consulta, corrigir chamada por chamada garante que alguma escape — e o
vazamento não aparece na tela óbvia, aparece num contador de dashboard ou numa exportação.
A restrição precisa valer por padrão.

**`Documento` recebe um global scope** (`PastaSigilosaScope`) que exclui documentos em
pasta restrita à qual o usuário não tem acesso. Global scope se aplica a toda query
Eloquent do model, então listagem, agregados e vínculos ficam cobertos sem tocar nos 102
pontos.

`Pasta` recebe scope equivalente, para a árvore de pastas não exibir o que o usuário não
pode abrir.

**Comportamento por contexto:**
- Requisição HTTP com usuário autenticado → filtra.
- Console (comandos agendados, digest) → não filtra. São processos do sistema, não de um
  titular; o digest precisa enxergar tudo para alertar vencimento.
- Requisição HTTP **sem** usuário → filtra tudo (fecha). Rotas públicas que precisem de
  documento (callback do OnlyOffice) usam o token próprio previsto na spec de permissões,
  e a leitura passa pelo escape hatch explícito.

Escape hatch nomeado, para os poucos casos legítimos:

```php
Documento::semFiltroDePasta()->where(...)   // withoutGlobalScope(PastaSigilosaScope::class)
```

Toda chamada ao escape hatch precisa de comentário justificando. Um teste conta as
ocorrências e falha se aumentarem sem alteração deliberada.

### 2. Modelo de dados

```
pastas
  + sigilosa            boolean default false

pasta_acessos
  id
  pasta_id    FK pastas cascadeOnDelete
  grupo_id    FK grupos nullable cascadeOnDelete
  user_id     FK users  nullable cascadeOnDelete
  timestamps
  unique (pasta_id, grupo_id, user_id)
```

Exatamente um entre `grupo_id` e `user_id` preenchido — validado na aplicação e por índice
único parcial onde o MySQL permitir.

### 3. Regra de acesso

Para uma pasta P, encontra-se o **ancestral restrito mais próximo** (a própria P, ou a
primeira ascendente com `sigilosa = true`). Se não houver, a pasta é aberta.

Havendo, o usuário acessa se:
- é owner da empresa; **ou**
- tem um `pasta_acessos` com o seu `user_id`; **ou**
- tem um `pasta_acessos` com o `grupo_id` do seu vínculo naquela empresa.

Notas deliberadas:
- **Sigilo só aperta, nunca afrouxa.** Subpasta de sigilosa é sigilosa, e o acesso exige
  liberação em **todos** os ancestrais sigilosos, não apenas no mais próximo. Uma subpasta
  pode declarar sigilo próprio para restringir ainda mais; não pode liberar quem um
  ancestral fechou.

  *(A redação anterior — "pode acrescentar pessoas, nunca liberar quem o ancestral bloqueou"
  — era contraditória: como o ancestral sigiloso bloqueia todos fora da sua lista,
  acrescentar alguém na subpasta seria justamente liberar quem ele bloqueou. A ambiguidade só
  apareceu ao escrever o teste, e foi resolvida pela leitura segura.)*
- **Quem cria entra na lista de acesso.** Não como regra implícita, mas como uma linha real
  em `pasta_acessos`. Assim a pessoa não perde acesso à própria pasta no instante em que a
  marca como sigilosa, o nome dela aparece na tela de acesso, e o owner continua podendo
  **removê-la** depois — a decisão de restringir segue sendo de quem administra.

  *(A versão anterior desta spec dizia que o criador não ganhava acesso, com o argumento de
  que "bastaria criar a pasta para furar o sigilo". O argumento não se sustenta: criar uma
  pasta nova e vazia não dá acesso a nada de terceiros, e criar subpasta dentro de árvore
  sigilosa já exige acesso àquela árvore. Na prática a regra só produzia o absurdo de perder
  acesso à própria pasta.)*

- **O owner da empresa é o único curinga**, sem precisar de linha na lista.
- A profundidade de pastas é rasa; a subida por ancestrais é feita com uma consulta só,
  carregando `id → pasta_pai_id, sigilosa` da empresa e resolvendo em memória, com cache
  por requisição.

### 4. Documento fora de pasta

`pasta_id` nulo = raiz = sem restrição. Mover documento **para** pasta sigilosa restringe;
mover **para fora** libera. A tela avisa ao mover em qualquer das direções.

### 5. Quem administra o sigilo

Marcar pasta como sigilosa e editar a lista de acesso exige `arquivos.editar` **e** ser
owner ou já ter acesso àquela pasta. Sem isso, um usuário sem acesso poderia se
autoconceder.

### 6. Perfil "gera documentos, não edita modelos"

Nova habilidade **`modelos.usar`**: gerar documento a partir de modelo, sem abrir o modelo
para edição. Separada de `modelos.editar`.

- `POST empresa/documentos/gerar-*` passa a exigir `modelos.usar`.
- `modelos/{id}/onlyoffice-config` (edição do modelo) exige `modelos.editar`.
- `modelos.visualizar` continua sendo apenas listar.

Grupo pré-configurado **"Gera documentos"**, criado por seeder em cada empresa e livre para
edição pelo cliente:

| Habilidade | Incluída |
|---|---|
| `arquivos.visualizar`, `arquivos.cadastrar` | sim |
| `modelos.visualizar`, `modelos.usar` | sim |
| `partes.visualizar` | sim |
| `modelos.editar`, `modelos.excluir` | **não** |
| `arquivos.excluir` | **não** |

Como é dado e não código, a empresa ajusta pela tela de grupos sem depender de deploy.

### 7. Sigilo no digest e nos alertas

Decisão: **o sigilo vale também para o aviso.** Não basta tarjar o título — uma linha
dizendo "documento restrito vence em 3 dias" já revela que existe documento sigiloso e
qual o prazo dele, e isso é metadado tão sigiloso quanto o nome.

Regra:

1. O comando de alerta continua varrendo **todos** os documentos (usa o escape hatch; sem
   isso deixaria de detectar vencimento).
2. A montagem do digest é feita **por destinatário**: cada item só entra no e-mail de quem
   tem acesso à pasta daquele documento.
3. Quem ficaria sem item nenhum não recebe e-mail — em vez de receber um resumo vazio.
4. **Fallback contra alerta órfão:** se nenhum usuário com `notificacoes.receber` tiver
   acesso à pasta, o aviso vai para quem está na lista de acesso da pasta (mesmo sem a
   habilidade de notificação) e, não havendo ninguém, para o owner. Sem isso, marcar uma
   pasta como sigilosa silenciaria alertas de vencimento — o pior tipo de falha, porque é
   invisível até a obrigação vencer.

O mesmo vale para as notificações in-app (`Notificacao::create`): criadas por destinatário,
seguindo a mesma regra.

## Critérios de aceitação

**Restrição de pasta**
1. Usuário sem acesso a pasta sigilosa não vê seus documentos em: listagem de *Meus
   Documentos*, busca, contadores do dashboard, `documentos/stats`, exportação e listas de
   documentos vinculados.
2. O mesmo usuário recebe 404/403 ao acessar o documento por ID direto, e ao pedir
   `onlyoffice-config` dele.
3. A pasta sigilosa não aparece na árvore de pastas desse usuário.
4. Usuário liberado **por grupo** vê normalmente.
5. Usuário liberado **por pessoa** vê normalmente.
6. Owner vê sempre.
7. Subpasta de sigilosa herda a restrição, mesmo sem `sigilosa` própria.
8. Subpasta sigilosa dentro de outra exige liberação nas duas; liberar só na subpasta **não** basta.
9. Quem criou a pasta e não está na lista **não** vê.
10. Documento movido para pasta sigilosa some para quem não tem acesso; movido para fora,
    reaparece.

**Robustez do filtro**
11. Teste garante que os contadores do dashboard batem com a listagem para um usuário
    restrito (é onde o vazamento costuma passar).
12. Sem usuário autenticado em contexto HTTP, a query não devolve documento algum.
13. Comandos de console continuam enxergando tudo (digest de vencimento não pode deixar de
    alertar por causa de sigilo).
14. Número de usos do escape hatch é fixo e verificado por teste.

**Sigilo no digest**
15a. Usuário com `notificacoes.receber` e **sem** acesso à pasta não recebe, no digest nem
     na notificação in-app, o título, o prazo ou qualquer sinal de que o documento existe.
15b. Usuário com acesso à pasta recebe normalmente.
15c. Quem ficaria com digest vazio não recebe e-mail.
15d. Obrigação em pasta sigilosa sem nenhum usuário com `notificacoes.receber` na lista de
     acesso dispara o fallback: avisa quem tem acesso e, na ausência, o owner.
15e. O comando continua detectando vencimento de documento sigiloso — o filtro é do envio,
     não da varredura.

**Perfil de geração**
15. Usuário no grupo "Gera documentos" gera documento a partir de modelo com sucesso.
16. O mesmo usuário recebe 403 ao tentar editar modelo, e a ação não aparece na interface.
17. O mesmo usuário não consegue excluir modelo nem documento.
18. Owner e grupos com `modelos.editar` seguem editando normalmente.

**Sem regressão**
19. Suíte verde; nenhuma empresa sem pasta sigilosa muda de comportamento.
20. Verificado em staging com os três perfis antes de produção.

## Plano de implementação

**Fase 1 — Dados e regra**
- Migration: `pastas.sigilosa`, tabela `pasta_acessos`.
- `PastaAcessoService::podeAcessarPasta(User, Pasta): bool` e
  `::pastasBloqueadasPara(User, int $empresaId): array<int>`, com a subida por ancestrais
  em uma consulta e cache por requisição.
- Testes cobrindo os critérios 4 a 9, direto no serviço, antes de qualquer scope.

**Fase 2 — Global scope**
- `PastaSigilosaScope` em `Documento` e `Pasta`, com o comportamento por contexto do item 1.
- Escape hatch `semFiltroDePasta()` + teste que conta ocorrências.
- Testes dos critérios 1, 2, 3, 11, 12 e 13.

**Fase 3 — Administração do sigilo**
- Endpoints de marcar/desmarcar sigilo e gerenciar a lista.
- Regra do item 5 (quem pode administrar).
- Aviso ao mover documento entre pasta aberta e sigilosa.

**Fase 4 — Interface**
- Indicador de pasta sigilosa na árvore de *Meus Documentos*.
- Painel de acesso: buscar grupo ou pessoa, adicionar, remover.
- Estado vazio explicando que sigilosa sem ninguém liberado fica visível só para o owner.

**Fase 5 — `modelos.usar` e grupo pré-configurado**
- Habilidade no catálogo; exigência nas rotas de geração; `modelos.editar` na edição.
- Seeder do grupo "Gera documentos" (idempotente, não sobrescreve grupo já editado).
- Testes 15 a 18.

**Fase 6 — Sigilo no digest**
- `EnviarDigestDiarioNotificacoes` e `AlertarObrigacoesVencendo` passam a montar por
  destinatário, com a regra do item 7 e o fallback.
- Testes 15a a 15e.

**Fase 7 — Verificação**
- Suíte; roteiro manual em staging com owner, usuário liberado e usuário bloqueado,
  incluindo o disparo de um digest real; depois produção via `docs/DEPLOY.md`.

## Riscos

**Global scope é poderoso e silencioso.** Se a regra tiver defeito, some documento legítimo
e o usuário não recebe erro — apenas não vê. Mitigação: os testes da Fase 1 validam a regra
isoladamente, antes de ela virar scope; e o critério 11 compara agregado com listagem.

**Console sem filtro, com a montagem do digest filtrada por destinatário.** O comando
continua enxergando tudo (senão deixaria de detectar vencimento), mas o conteúdo enviado a
cada pessoa é filtrado — ver "Sigilo no digest". O risco residual passa a ser o do
roteamento: obrigação em pasta sigilosa cujo grupo de acesso não inclua ninguém com
`notificacoes.receber` cai no fallback do owner. Se o owner ignorar, o alerta se perde.

**Migration é aditiva e reversível.** Nenhuma pasta nasce sigilosa; comportamento anterior
preservado até alguém marcar a primeira.

## Avisos e notificações

A notificação de obrigação repete o título do documento na mensagem
(`"{descricao}\n\n{tipoVinculo}: {nomeVinculo}\n..."`). Sem tratamento, o sino, o
digest diário e o e-mail de cadastro seriam a porta dos fundos do sigilo: a pasta
esconde o documento, e o aviso conta o nome dele mesmo assim.

Só obrigações têm vínculo com documento — e portanto com pasta. Certidões,
procurações e tickets não moram em pasta e passam sempre.

Decisões:

- **O digest passou a montar a lista por usuário, não por empresa.** Antes um único
  `$itens` era enviado a todo mundo. Quem fica com a lista vazia depois do filtro
  simplesmente não recebe o e-mail do dia.
- **No sino, esconder é 404, não 403.** Confirmar que a notificação existe já seria
  vazar que algo se passa naquela pasta. Vale para `marcar lida` e `excluir`.
- **As ações em massa só alcançam o que o usuário enxerga.** "Marcar todas como lidas"
  e "limpar" operam sobre os ids visíveis; notificação de pasta sigilosa alheia fica
  intacta, em vez de ser apagada por quem nem podia vê-la.
- **No e-mail de cadastro, o sigilo corta depois da habilidade.** Quem quer o aviso
  mas não alcança a pasta não recebe.
- **Fallback só quando foi o sigilo que zerou a lista.** Se havia gente com
  `obrigacoes.receber_aviso` e todos foram cortados pela pasta, o aviso cai para quem
  alcança a pasta — senão a obrigação passaria despercebida. Se ninguém tinha a
  habilidade, o silêncio é a escolha da empresa e continua valendo; o sigilo não pode
  criar um envio que antes não existia.
- **Destinatários extras não passam pelo filtro.** São endereços digitados à mão, para
  aquela obrigação, por alguém que já tinha acesso ao documento. É compartilhamento
  deliberado — o equivalente a encaminhar o e-mail —, não um vazamento do sistema.
- **Decidir não é exibir.** `NotificacaoSigiloService` e `ObrigacaoEmailService` leem
  `documentos.pasta_id` por query builder cru, e não pelo model: o scope global de
  sigilo esconderia justamente a linha necessária para decidir. O escape hatch
  `semFiltroDePasta()` segue em zero usos.
