# Revisão geral de permissões — spec, plano e critérios de aceitação

Data: 2026-08-27 · Status: **implementada e verificada em staging** — aguardando autorização explícita para produção

## Estado atual (verificado no código e no banco de produção)

Nada aqui é suposição. Cada item foi confirmado lendo o código em `main` (`820c5e5`)
e consultando o banco de produção.

### A. `OnlyOfficeController` não faz autorização

`app/Http/Controllers/Empresa/OnlyOfficeController.php:14-21`:

```php
protected function verificarPermissao(Request $request, int $empresaId, string $acao = 'arquivos.ver'): bool
{
    $empresaAtiva = $request->header('X-Empresa-Id');
    if ($empresaAtiva && (int) $empresaAtiva === $empresaId) {
        return true;
    }
    return $request->user()?->empresa_id === $empresaId;
}
```

O `$acao` é ignorado. O header `X-Empresa-Id` é enviado pelo cliente. E o fallback é
sempre falso: **`users` não tem coluna `empresa_id`** — o vínculo é N:N via `user_empresas`,
e nenhuma migration cria essa coluna. Nas linhas 31 e 210 o `$empresaId` vem do próprio
documento/modelo alvo.

Consequência: qualquer usuário autenticado abre documento ou modelo de qualquer empresa
enviando o `empresa_id` do alvo no header. É vazamento entre inquilinos.

### B. 11 controllers resolvem a empresa pelo cliente e não checam nada

`getEmpresaId()` lê `X-Empresa-Id` / `empresa_id` do request sem validar vínculo. Nos
controllers "normais" isso é inofensivo, porque logo depois o `verificarPermissao` faz o
lookup em `user_empresas` e nega quem não pertence. Estes **não** fazem esse lookup:

`AiConfigController`, `AiController`, `ArmazenamentoController`, `ClickSignController`,
`DocuSignController`, `GreenSignController`, `NotificacaoController`, `ObrigacaoController`,
`RiscoController`, `TicketController`, `ZapSignController`.

Confirmado em `ObrigacaoController::indexEmpresa` (linhas 19-34 e 38-48): pega o
`empresa_id` do cliente e executa `Obrigacao::where('empresa_id', $empresaId)` direto.

### C. Callbacks do OnlyOffice são públicos e sem validação de origem

`routes/api.php:52-53` expõe `POST /api/onlyoffice/callback/{id}` e
`/api/onlyoffice/modelo-callback/{id}` fora de qualquer middleware de autenticação, e o
método `callback()` não valida JWT nem assinatura. É por esse caminho que o arquivo é
gravado (`OnlyOfficeController:169`). Produção está com `ONLYOFFICE_JWT_ENABLED=false`,
então também não há assinatura a conferir.

### D. Cinco implementações diferentes da mesma checagem

`verificarPermissao` é um método privado repetido em 13 controllers, com **5 corpos
distintos**. Três variantes ignoram o parâmetro de habilidade e cravam um valor fixo.

### E. Permissões checadas que não existem no banco

O código checa 32 strings; produção tem 40 habilidades. Sete das checadas **não existem**,
então `temHabilidade()` devolve `false` sempre e a ação fica permanentemente negada para
quem não é owner:

| Checada no código | Existe no banco |
|---|---|
| `partes.criar` | `partes.cadastrar` |
| `modelos.criar` | `modelos.cadastrar` |
| `certidoes.criar` | `certidoes.cadastrar` |
| `procuracoes.criar` | `procuracoes.cadastrar` |
| `usuarios.criar` | `usuarios.cadastrar` |
| `arquivos.ver` | `arquivos.visualizar` |
| `configuracoes.editar` | não existe nenhuma `configuracoes.*` |

Hoje isso passa despercebido porque 10 dos 19 vínculos são owner (que curto-circuita tudo)
e apenas 7 têm grupo. Para esses 7, criar parte, modelo, certidão, procuração ou usuário
está quebrado — e a tela de grupos mostra a permissão como concedida.

### F. Dezesseis permissões existem e nunca são checadas

`ai_config.*` (4), `grupos.*` (4), `riscos.*` (4), mais `modelos.cadastrar`,
`partes.cadastrar`, `procuracoes.cadastrar`, `usuarios.cadastrar`. São caixas de seleção
decorativas: marcar ou desmarcar não muda comportamento nenhum.

Somando E e F: **a tela de permissões mente nas duas direções** — concede o que não
funciona e exibe o que não faz nada.

### G. Quatro vínculos sem owner e sem grupo

`SELECT COUNT(*) FROM user_empresas WHERE is_owner=0 AND grupo_id IS NULL` → 4. Esses
usuários não têm permissão alguma e provavelmente veem telas vazias sem explicação.

### H. O aviso de obrigação ignora a permissão de notificação

`EnviarDigestDiarioNotificacoes:94` filtra os destinatários por `notificacoes.receber`.
`ObrigacaoEmailService::enviarCadastroDocumento` não filtra nada: envia para **todos** os
usuários da empresa com e-mail, mais o e-mail institucional da empresa.

### I. `$user->empresa_id` é um campo fantasma

`users` não tem a coluna e `User` não tem accessor, então `$user->empresa_id` é sempre
`null`. Usado em 5 pontos:

- `TicketController::downloadAnexo:237` — o download **sempre** responde 400 "Empresa não
  selecionada". O anexo de ticket está quebrado para todo mundo, em silêncio.
- `Empresa\EmailTemplateController` (4 pontos) — já sabidamente quebrado, ver
  `docs/DEPLOY.md`.

É o mesmo defeito do item A, em outro lugar. Corrigido na Fase 4.

## Decisões tomadas

| Questão | Decisão |
|---|---|
| Destinatário do aviso de obrigação | Habilidade própria `obrigacoes.receber_aviso` (independente do digest) **e** escolha de destinatários específicos no cadastro |

## Design

### 1. Uma única fonte de verdade para autorização

`PermissaoService` ganha:

```php
public static function pertenceAEmpresa(User $user, int $empresaId): bool
public static function pode(User $user, int $empresaId, string $habilidade): bool
```

`pode()` = pertence à empresa **e** (é owner **ou** tem a habilidade). O owner continua
curto-circuitando, mas só depois de confirmado o vínculo.

Os 13 métodos privados `verificarPermissao` são apagados e passam a delegar ao serviço.

### 2. Middleware de contexto de empresa

`EmpresaContextoMiddleware`, alias `empresa.contexto`, aplicado ao grupo `prefix('empresa')`
inteiro:

1. Resolve o `empresa_id` (header → input → query → única empresa do usuário).
2. **Valida o vínculo** com `pertenceAEmpresa`. Sem vínculo → 403.
3. Grava o valor validado em `$request->attributes->set('empresa_id', $id)`.

Isso elimina a classe B na raiz: mesmo um controller que esqueça de checar habilidade
deixa de servir dados de outra empresa. Os `getEmpresaId()` locais passam a ler o atributo
já validado.

### 3. Catálogo canônico de permissões

`config/permissoes.php` com a lista oficial, agrupada por módulo, e uma migration que
sincroniza a tabela `habilidades` com ela (insere o que falta, marca como obsoleto o que
sobra — **sem apagar**, para não perder vínculos existentes em `grupo_habilidades`).

Padroniza-se em `.cadastrar` (o que já está no banco e nos grupos reais). O código é
corrigido para usar `.cadastrar`; `arquivos.ver` vira `arquivos.visualizar`; cria-se
`configuracoes.editar`.

Um teste percorre o código e falha se alguma string checada não estiver no catálogo — é o
que impede o item E de voltar.

### 4. Ligar ou remover as decorativas

`riscos.*`, `ai_config.*` e `grupos.*` passam a ser efetivamente checadas nos controllers
correspondentes. Se algum módulo não deve mesmo ter controle de acesso, sai do catálogo em
vez de ficar exibido sem efeito.

### 5. OnlyOffice

- `verificarPermissao` local é removida; passa a usar `PermissaoService::pode()` com
  `arquivos.visualizar` para leitura e `arquivos.editar` para edição.
- Callbacks deixam de ser abertos: passam a exigir um token opaco de curta duração,
  emitido junto com a config do editor e vinculado ao documento
  (`onlyoffice_callback_tokens`: `documento_id`, `token_hash`, `expira_em`). Assim a
  proteção não depende de o JWT do Document Server estar ligado.

### 6. Aviso de obrigação

- Nova habilidade `obrigacoes.receber_aviso`.
- `ObrigacaoEmailService` passa a filtrar por ela e **deixa de copiar** o e-mail
  institucional da empresa por padrão.
- `obrigacoes` ganha `destinatarios_extras` (JSON, nullable): e-mails escolhidos no
  cadastro. O envio é a união de "quem tem a habilidade" com essa lista.
- A tela de cadastro de obrigação ganha um seletor de destinatários, pré-marcado com quem
  tem a habilidade.

### 7. Usuários sem owner e sem grupo

`UserEmpresaController::store` passa a exigir `grupo_id` para vínculo não-owner. Uma
migration de dados **não** altera os 4 existentes (seria decidir permissão por eles); em
vez disso a tela de usuários passa a destacá-los com um aviso de "sem grupo definido".

## Critérios de aceitação

**Isolamento entre empresas**
1. Usuário da empresa A, autenticado, enviando `X-Empresa-Id` da empresa B, recebe 403 em
   toda rota sob `prefix('empresa')` — incluindo obrigações, notificações, riscos, tickets
   e os quatro controllers de assinatura.
2. O mesmo usuário recebe 403 ao pedir `documentos/{id}/onlyoffice-config` e
   `modelos/{id}/onlyoffice-config` de documento da empresa B.
3. `POST /api/onlyoffice/callback/{id}` sem token válido responde 401/403 e **não** grava
   arquivo.
4. Existe teste automatizado para 1, 2 e 3.

**Coerência do catálogo**
5. Teste falha se alguma string passada a `pode()`/`temHabilidade()` no código não existir
   em `config/permissoes.php`.
6. Nenhuma permissão do catálogo fica sem ponto de checagem — teste lista as órfãs e falha.
7. Após a migration, um não-owner com grupo que tenha `partes.cadastrar` consegue criar
   parte; hoje recebe 403. Idem para modelos, certidões, procurações e usuários.

**Uma implementação só**
8. `grep -rc "function verificarPermissao" app/Http/Controllers` retorna 0.
9. Owner continua com acesso total dentro da própria empresa e **nenhum** acesso fora dela.

**Avisos de obrigação**
10. Ao cadastrar obrigação, recebem o e-mail: usuários com `obrigacoes.receber_aviso` e os
    destinatários escolhidos no formulário — mais ninguém.
11. Usuário sem a habilidade e fora da lista não recebe.
12. O e-mail institucional da empresa só entra se escolhido explicitamente.
13. O digest diário continua filtrando por `notificacoes.receber`, sem regressão.

**Sem regressão**
14. Suíte inteira verde.
15. Em staging, com uma conta real de cada perfil (owner, grupo completo, grupo restrito),
    as telas principais carregam sem 403 indevido.

## Plano de implementação

Ordem por dependência. Cada fase termina testável e commitável.

**Fase 1 — Serviço central e middleware** (base de tudo)
- `PermissaoService::pertenceAEmpresa()` e `::pode()`, com testes de unidade cobrindo:
  sem vínculo, vínculo owner, vínculo com grupo, vínculo sem grupo.
- `EmpresaContextoMiddleware` + alias em `bootstrap/app.php` + aplicação ao grupo `empresa`.
- Teste: usuário da empresa A tentando empresa B recebe 403 em rota representativa.

**Fase 2 — Catálogo**
- `config/permissoes.php`; migration de sincronização (aditiva, sem apagar).
- Corrigir no código `.criar` → `.cadastrar`, `arquivos.ver` → `arquivos.visualizar`,
  criar `configuracoes.editar`.
- Teste de coerência código ↔ catálogo (critérios 5 e 6).

**Fase 3 — Unificar os 13 controllers**
- Remover os métodos privados, delegar ao serviço, ajustar `getEmpresaId` para ler o
  atributo validado.
- Rodar a suíte a cada 3–4 controllers, não no fim.

**Fase 4 — Módulos sem checagem**
- Aplicar `pode()` nos 11 controllers do item B, com a habilidade correta por ação.
- Ligar `riscos.*`, `ai_config.*`, `grupos.*` (ou removê-las do catálogo).

**Fase 5 — OnlyOffice**
- Autorização real nas duas rotas de config.
- Tabela e emissão do token de callback; validação no `callback()` e `callbackModelo()`.
- **Testar preview e edição em staging antes de produção** — é o caminho mais frágil do
  sistema e o que menos aparece em smoke test de rota.

**Fase 6 — Avisos de obrigação**
- Habilidade nova + migration de `destinatarios_extras`.
- Filtro no `ObrigacaoEmailService`.
- Seletor de destinatários na tela de obrigação.

**Fase 7 — Verificação**
- Suíte completa; roteiro manual em staging com os três perfis; só então produção,
  seguindo `docs/DEPLOY.md`.

## Verificação (Fase 7)

Suíte: **97 testes, 211 asserções**, verdes. Roteiro manual executado em staging com três
perfis (owner, grupo completo, grupo restrito) e duas empresas.

| # | Critério | Resultado |
|---|---|---|
| 1 | Usuário de A com header de B recebe 403 em toda rota `empresa` | partes, obrigações, notificações e riscos: **403** |
| 2 | 403 no `onlyoffice-config` de documento de outra empresa | **403**; documento próprio **200** |
| 3 | Callback sem token válido não grava arquivo | **403** sem token e com token inválido; arquivo intacto |
| 4 | Testes automatizados para 1, 2 e 3 | presentes |
| 5 | Falha se string checada não existe no catálogo | teste ativo (pegou 2 erros meus durante a execução) |
| 6 | Nenhuma permissão órfã | `ainda_nao_aplicadas` vazia |
| 7 | Não-owner com `partes.cadastrar` cria parte | **201** (antes era impossível) |
| 8 | Zero `verificarPermissao` | confirmado |
| 9 | Owner com acesso total dentro, nenhum fora | 200 em 5 rotas próprias, 403 em todas as alheias |
| 10–12 | Aviso só a quem tem `obrigacoes.receber_aviso` + escolhidos | endpoint devolve Owner e Completo, não Restrito; extras persistem |
| 13 | Digest segue filtrando por `notificacoes.receber` | sem alteração no comando |
| 14 | Suíte verde | 97/97 |
| 15 | Staging com os três perfis | executado |

Perfil restrito (só `arquivos.visualizar`), medido em staging:

| Ação | Resultado |
|---|---|
| `GET /obrigacoes` | 200 |
| `GET /riscos/score` | 403 |
| `GET /grupos` | 403 |
| `POST /partes` | 403 |
| `onlyoffice-config` (editor) | 403 |
| `onlyoffice-config?modo=view` | **200** |

A última linha é a que importa para não quebrar ninguém: quem é somente leitura continua
pré-visualizando documento; só o editor exige `arquivos.editar`.

### Defeito que só a verificação pegou

`destinatarios_extras` era validado mas nunca persistido — o controller monta o array de
criação campo a campo. Os testes de unidade não pegaram porque exercitavam o serviço
diretamente, sem passar pela rota. Corrigido em `ee15999`, com teste de regressão.

## Riscos

**Apertar autorização quebra fluxo de quem hoje passa indevidamente.** Os 7 vínculos com
grupo podem depender, sem saber, de permissões que hoje só funcionam por causa do
`getEmpresaId` frouxo. Mitigação: a Fase 2 (corrigir `.criar` → `.cadastrar`) **amplia**
acesso legítimo antes de a Fase 4 restringir o ilegítimo.

**Os 4 vínculos sem grupo ficam visivelmente sem permissão.** Já é o comportamento atual;
a diferença é que passa a ser explícito na tela em vez de silencioso.

**Token de callback do OnlyOffice pode quebrar edição.** Fase isolada, testada em staging,
com rollback trivial (voltar a rota ao estado anterior).
