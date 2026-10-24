# Entrega 2026-08-28 — pastas sigilosas e exclusão de conta (LGPD)

**Produção:** `d781403` · **Anterior:** `e50a47b` · 50 arquivos, 15 commits
**Backup pré-deploy:** `/root/backups/pre-deploy/prod-antes-itens-7-8-20260828-043137.sql.gz`
(íntegro: 59/59 tabelas, marcador `Dump completed`)

Specs de origem: [`pastas-sigilosas`](../superpowers/specs/2026-08-27-pastas-sigilosas.md) ·
[`exclusao-conta-lgpd`](../superpowers/specs/2026-08-27-exclusao-conta-lgpd.md)

---

## 1. Pastas sigilosas

Pasta marcada como sigilosa some, com seus documentos, para quem não está na lista de
acesso. O sigilo **só aperta**: subpasta de sigilosa é sigilosa, e pode acrescentar
pessoas, nunca liberar quem o ancestral bloqueou. O owner é o único curinga.

| Peça | Papel |
|---|---|
| `pastas.sigilosa` + tabela `pasta_acessos` | marcação e lista de acesso (por grupo ou por usuário) |
| `PastaAcessoService` | decide o acesso subindo a árvore de ancestrais; detecta ciclo em `pasta_pai_id` |
| `PastaSigilosaScope` + `RespeitaPastaSigilosa` | escopo global em `Pasta` e `Documento` |
| `PastaController` | marcar/desmarcar sigilo e gerir a lista de acesso |
| `ArquivosPage.tsx` | cadeado na árvore, menu de sigilo, modal de acessos |

**Quem cria a pasta entra na lista de acesso** — como linha real em `pasta_acessos`, não
como regra implícita. Assim a pessoa não perde acesso à própria pasta no instante em que a
marca como sigilosa, o nome dela aparece na tela, e o owner ainda pode removê-la depois.

**O escape hatch está travado em zero.** `semFiltroDePasta()` é o único jeito de ler
documento sigiloso ignorando o filtro; `EscapeHatchTest` conta as ocorrências e falha o
build se o número mudar sem decisão. Onde foi preciso *decidir* sobre dado sigiloso sem
*exibir* (`NotificacaoSigiloService`, `ObrigacaoEmailService`), a leitura é por query
builder cru — o escopo esconderia justamente a linha necessária para decidir.

### Detalhes que custaram caro

- `whereNotIn` **descarta NULL**. Sem o `whereNull(...) OR whereNotIn(...)` explícito, todo
  documento na raiz (`pasta_id` nulo) sumiria para qualquer pessoa com uma pasta bloqueada.
- O escopo não pode se apoiar em `app()->runningInConsole()`: dentro do PHPUnit ele
  retorna **true**, então o filtro nunca rodava nos testes. A chave passou a ser a presença
  de usuário autenticado.

## 2. Usar modelo ≠ editar modelo

Gerar documento exigia só `arquivos.cadastrar`, então quem produzia documento também podia
reescrever o modelo de onde ele saía. Agora `modelos.usar` é habilidade própria, exigida na
geração junto com `arquivos.cadastrar`; o editor de modelo continua atrás de
`modelos.editar`.

**A migration faz backfill.** `modelos.usar` é concedida a todo grupo que já tem
`arquivos.cadastrar`. Sem isso, a habilidade nova travaria a geração para todos os grupos
de uma vez — a mesma armadilha que `riscos.*` já tinha tido.

**Grupo preset "Gera documentos"**, um por empresa, nasce vazio: é um atalho disponível,
não uma mudança de acesso. A definição mora em `GruposPadraoService` e é aplicada pela
migration (empresas existentes) e pelo `EmpresaObserver` (empresas novas) — antes nenhuma
empresa nova recebia grupo nenhum, então o preset só existiria para quem já estava no banco.

No front, `ProtectedRoute` ganhou a prop `habilidade` para `/arquivos/gerar`, e o botão
"Gerar Documento" saiu de dentro do bloco de upload, que exigia só `arquivos.cadastrar`.

## 3. Avisos e notificações respeitam o sigilo

A notificação de obrigação repete o título do documento na mensagem. Sem tratamento, o
sino, o digest diário e o e-mail de cadastro seriam a porta dos fundos do sigilo.

Só obrigações têm vínculo com documento — e portanto com pasta. Certidões, procurações e
tickets não moram em pasta e passam sempre.

- **O digest passou a montar a lista por usuário**, não por empresa. Antes um único
  `$itens` ia igual para todo mundo. Quem fica com lista vazia não recebe o e-mail do dia.
- **No sino, esconder é 404, não 403** — confirmar que a notificação existe já seria vazar.
  Vale para `marcar lida` e `excluir`.
- **As ações em massa só alcançam o que o usuário enxerga.** "Marcar todas" e "limpar"
  operam sobre os ids visíveis, para não apagarem notificação de pasta sigilosa alheia.
- **No e-mail de cadastro, o sigilo corta depois da habilidade**, com um fallback estreito:
  só quando havia gente com `obrigacoes.receber_aviso` e a pasta cortou todos, o aviso cai
  para quem alcança a pasta. Se ninguém tinha a habilidade, o silêncio é escolha da empresa
  e continua valendo — o sigilo não pode criar um envio que antes não existia.
- **Destinatários extras não passam pelo filtro.** São endereços digitados à mão, para
  aquela obrigação, por alguém que já tinha acesso: compartilhamento deliberado, o
  equivalente a encaminhar o e-mail.

## 4. Exclusão de conta pelo titular (LGPD)

A conta é **anonimizada, não apagada**. As FKs de `users` são `ON DELETE CASCADE` em
`timesheet_entries`, `demandas` e `tickets` — um delete real levaria junto horas faturáveis
da empresa — e `ON DELETE SET NULL` em `documentos.created_by`, o que apagaria a autoria de
ato jurídico. A LGPD admite a conservação (art. 16) e tira o dado anonimizado do seu escopo
(art. 12).

| Sai | Fica |
|---|---|
| nome, e-mail, senha, avatar, `google_id` | documentos e modelos, com autoria na linha anônima |
| notificações e verificações de e-mail | horas lançadas, demandas e tickets |
| `ip_address` e `user_agent` em `activity_logs` | a ação e a data em `activity_logs` |
| todos os tokens Sanctum | vínculo com a empresa, inativo |

O e-mail anônimo leva UUID porque `users.email` é unique: um placeholder fixo quebraria a
segunda exclusão no meio da transação. O log de conclusão guarda só o **domínio** do e-mail
original — registrar o endereço recriaria o dado que se acabou de eliminar.

**Confirmação em duas etapas:** senha **e** código de 6 dígitos por e-mail. Só a sessão não
basta, senão quem sequestrasse o acesso de alguém poderia apagar a conta. Conta criada pelo
Google não tem senha — para ela o código é o único segundo fator possível, e é o que vale.

O código mora na própria linha de `exclusoes_conta`, como hash, com `codigo_expira_em`
(15 min) e `tentativas`. Cinco erros queimam o pedido. O bloqueio de único responsável é
reavaliado no `confirmar`: entre pedir e confirmar, alguém pode ter entrado na empresa ou
uma assinatura pode ter sido criada.

**Bloqueio:** único responsável por empresa com assinatura ativa ou com outros usuários é
recusado, com instrução para transferir a titularidade. Empresa **vazia e sem assinatura**
não bloqueia — é inativada (`empresas.ativo = false`) e seus documentos, modelos e partes
continuam existindo. Partes são dados de terceiros, dos quais a empresa é controladora;
apagá-las seria decidir por quem não pediu nada.

Três templates de e-mail novos, no estilo dos existentes: código, conclusão e aviso ao
responsável. O de conclusão diz que **as cópias de segurança retêm 7 dias**, para o titular
não ser informado de forma incorreta.

### Ordem que importa

1. Aviso ao titular sai **antes** da anonimização — depois o endereço não existe mais.
2. Anonimização em transação.
3. Aviso aos responsáveis, pulando os que já estão anonimizados.

Falha no envio de qualquer aviso **não** desfaz a exclusão: é o que o titular pediu.

## 5. Correção fora do escopo: habilidades presas atrás de módulo inexistente

`PermissaoService::planoPermiteHabilidade` nega a habilidade quando o módulo dela não está
no plano da empresa, e o módulo é deduzido do **prefixo do nome**. Qualquer prefixo que não
seja um módulo vendável de `Plano::MODULOS_DISPONIVEIS` ficava negado para todo não-owner —
em silêncio, sem erro e sem log.

Quatro prefixos estavam nessa situação em produção:

| Prefixo | Efeito | Correção |
|---|---|---|
| `notificacoes` | **o sino ficava vazio para todas as empresas**, owners inclusive | virou módulo básico |
| `configuracoes` | configuração da empresa só para owner | virou módulo básico |
| `obrigacoes` | `obrigacoes.receber_aviso` nascia inalcançável | mapeado para `contratos` |
| `ai_config` | o front já mapeava para `ia`; o back não | mapeado para `ia` |

`riscos` **não** entra aqui: é vendável de verdade e está em `MODULOS_DISPONIVEIS`. Nenhum
plano de produção o inclui, mas isso é decisão comercial, não defeito.

`CatalogoDeModulosTest` transforma a armadilha em falha de build: todo módulo do catálogo
precisa ser básico, mapeado ou vendável.

> Descoberto ao verificar a fase 6 em staging: as notificações voltavam `[]` até para o
> owner, e a causa não era o filtro de sigilo recém-escrito.

---

## O que mudou nos dados de produção

Conferido após o deploy:

- **Backfill:** todo grupo com `arquivos.cadastrar` recebeu `modelos.usar`. Nenhum grupo
  ficou com um sem o outro. `Visualizadores` (NOJURIDICO OPERACOES), que não gera, ficou
  intocado.
- **Grupo preset:** criado nas 9 empresas, **com zero usuários** dentro.
- **Pastas:** 28 no total, **nenhuma sigilosa** — a marcação é opt-in.
- **Sino:** de **0 para 11 usuários** em 9 empresas, efeito da correção do item 5.
- **`exclusoes_conta`** vazia; nenhuma conta anonimizada.

## Verificação

| Checagem | Resultado |
|---|---|
| Suíte | 190 testes / 466 asserções verdes |
| Migrations | 3 aplicadas |
| `bootstrap/cache/config.php` | ausente (ver `DEPLOY.md`) |
| Documentos de um owner real | 11 de 11 — o escopo não escondeu nada |
| `onlyoffice-config` | HTTP 200 |
| `/conta/exclusao/situacao` | responde; regra de bloqueio confere |
| nginx | zero 5xx desde o deploy |
| `laravel.log` | zero exceptions |

Roteiro completo executado em staging antes de produção: conta comum e conta Google
excluídas de ponta a ponta, com varredura de **todas as colunas de texto do banco**
confirmando que o e-mail original não sobrou em lugar nenhum.

## Pendências e observações

- **Backups ficam no mesmo disco da produção.** Se a VPS morrer, morrem juntos. Falta cópia
  fora da máquina.
- **OLIMPUS SOLUCOES EMPRESARIAIS não tem nenhum usuário** em `user_empresas`, e acumula 13
  notificações sem destinatário desde 2026-07-12. Anterior a esta entrega.
- Produção segue com `APP_ENV=local` e `APP_DEBUG=true`.
- Durante a verificação, rodar `notificacoes:enviar-digest-diario` à mão **enviou 3 e-mails
  reais** (notificação legítima que sairia às 08:00; ficou marcada como enviada, sem
  duplicar). Para conferir o comando sem enviar, use um usuário de teste ou `Mail::fake()`
  em tinker — o comando não tem modo dry-run.
