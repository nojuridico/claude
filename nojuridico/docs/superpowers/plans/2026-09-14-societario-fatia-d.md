# Fatia D — Consulta transversal com IA · Plano de Implementação

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Passos usam checkbox (`- [ ]`).

**Goal:** O chat da plataforma passa a responder perguntas sobre o conteúdo que o usuário
tem direito de ver, citando a fonte e distinguindo dado validado de minuta.

**Architecture:** Consulta síncrona, dentro da requisição. Toda leitura passa por uma
camada única que aplica empresa → habilidade → sigilo. Recuperação antes do prompt, uma
chamada de IA por turno, sem índice.

**Tech Stack:** Laravel 12 (`backend/`), React 19 (`frontend/`), OpenAI via `IaExecutor`.

**Spec:** `docs/superpowers/specs/2026-09-14-societario-fatia-d.md` — em conflito, a spec
manda. Pesquisa: `docs/superpowers/pesquisa/2026-09-14-fatia-d-chat.md`.

## Global Constraints

- Testes SEMPRE em foreground via `backend/testar.sh <arquivo>` e, ao final,
  `backend/testar.sh` inteira. Um comando por vez. **Segundo plano não devolve resultado
  e trava o agente** — aconteceu três vezes na Fatia C.
- Nunca `php artisan config:cache`. Nunca `api_key` em log, teste, resposta ou commit.
- `git add` nominal; nada de `-A`.
- A consulta **nunca** roda em fila, job ou console: `PastaSigilosaScope` se desliga sem
  `request()->user()` e sem `empresa_id`, e ali o sigilo deixaria de valer.
- O chat **não** acessa model diretamente. Só pela camada da Tarefa 2.
- Toda chamada passa por `IaExecutor::executar` — medida sempre, debitada só na
  origem `plataforma`.
- Commits pequenos em pt-BR.

---

## Tarefa 1: O gate que falta no chat

**Files:** Modify `backend/app/Http/Controllers/Empresa/IaChatController.php`,
`backend/database/seeders/HabilidadeSeeder.php`, `backend/config/permissoes.php`,
`backend/app/Services/PermissaoService.php`.
Test: `backend/tests/Feature/Ia/ChatPermissaoTest.php`.

`IaChatController` não checa habilidade nenhuma. Hoje é inofensivo — o chat é um LLM sem
acesso a dado. Deixa de ser no instante em que a Tarefa 3 liga o contexto: seria a porta
dos fundos para todo o resto.

- [ ] Habilidade `ia.usar` no seeder **e** no `config/permissoes.php`, fora de
  `ainda_nao_aplicadas` (passa a ser checada agora).
- [ ] `'ia' => 'ia'` em `PermissaoService::MAPA_MODULO_PLANO` — **prefixo não mapeado é
  negado em silêncio**, armadilha recorrente deste projeto. Ampliar `CatalogoDeModulosTest`.
- [ ] Migration aditiva inserindo a habilidade (o deploy roda `migrate`, nunca seed; sem
  ela o chat fica só para o owner, em silêncio — precedente: `2026_09_08_100000`).
- [ ] Gate em **todos** os métodos do controller.
- [ ] Teste: sem a habilidade → 403 em cada rota; com → não-403; owner passa; empresa sem
  o módulo `ia` no plano → 403.
- [ ] Commit `feat(ia): habilidade e gate do chat`.

## Tarefa 2: A camada de consulta autorizada

**Files:** Create `backend/app/Services/Ia/ConsultaAutorizadaService.php`,
`backend/app/Services/Ia/Fontes/` (uma classe por fonte).
Test: `backend/tests/Feature/Ia/ConsultaAutorizadaTest.php`.

**É o coração da fatia.** Um chat que lê muitas fontes num fluxo só vaza quando alguém
esquece um gate. Aqui o esquecimento não vaza: fonte não declarada simplesmente não existe
para o chat.

**Interfaces — Produces:**
`ConsultaAutorizadaService::buscar(User $u, int $empresaId, array $termos, array $fontes): array`
— devolve `[{fonte, id, titulo, trecho, estado, link}]`, onde `estado` é `validado` ou
`minuta_ou_pendente` (§12.1 exige a distinção).
Cada fonte declara: chave, habilidade exigida, model, e como extrair título/trecho/estado.

- [ ] **Passo 1: teste que falha** — usuário sem a habilidade da fonte recebe zero
  resultado daquela fonte; documento em pasta sigilosa bloqueada não aparece; registro de
  outra empresa não aparece; fonte **não declarada** é inalcançável mesmo passando a chave.
- [ ] **Passo 2: rodar e ver falhar.**
- [ ] **Passo 3: implementar.** Ordem obrigatória por fonte: empresa → habilidade → sigilo.
  Fontes desta fatia: sociedades, atos societários, obrigações societárias, documentos,
  partes, notificações extrajudiciais. **Nada além disso** — fonte nova é tarefa nova.
- [ ] **Passo 4: teste do D2** — um teste que varre as fontes declaradas e falha se alguma
  não aplicar as três checagens. É a rede que protege quem acrescentar fonte depois.
- [ ] Commit `feat(ia): camada de consulta autorizada por fonte`.

## Tarefa 3: A consulta no chat

**Files:** Modify `IaChatController`, `backend/config/ia.php` (ação
`ia_consulta_transversal`). Create `backend/app/Services/Ia/ConsultaTransversalService.php`.
Test: `backend/tests/Feature/Ia/ConsultaTransversalTest.php`.

- [ ] Ação nova no catálogo, precificada acima do `chat` genérico (que é 1), e **teto duro
  de contexto**: a margem do crédito inverte por volta de 78 mil tokens de entrada — sem
  teto, pergunta sobre empresa grande custa mais do que cobra.
- [ ] Recuperação **antes** do prompt: identifica o que a pergunta nomeia, consulta pela
  camada da Tarefa 2, monta o contexto. **Uma chamada de IA por turno** — `AiService` não
  suporta *tools*, e estendê-lo para tool-calling tornaria o custo imprevisível.
- [ ] O prompt exige: citar a fonte de cada afirmação; declarar estado (validado × minuta);
  dizer "não sei" em vez de preencher; recusar varredura ampla.
- [ ] Contexto acima do teto é cortado por regra explícita e a **resposta avisa** que foi
  recortada — resposta parcial apresentada como completa é o pior resultado possível.
- [ ] Teste: resposta cita fonte; item traz estado; sem dado suficiente responde que não
  sabe; pergunta de varredura ampla é recusada com explicação; contexto estourado avisa.
- [ ] Commit `feat(ia): consulta transversal com citacao de fonte`.

## Tarefa 4: Front — fontes e estado na resposta

**Files:** Modify `frontend/src/Empresa/components/AiAssistantPanel.tsx`, `iaApi.ts`.

- [ ] Cada resposta mostra as fontes usadas, com link para o registro e o estado
  (validado × minuta). Fonte sem link é fonte que ninguém confere.
- [ ] O aviso de contexto recortado e o "não sei" aparecem como parte da resposta, não como
  erro — são respostas legítimas.
- [ ] `npm run build` verde. Commit `feat(ia): painel do chat mostra fontes e estado`.

## Tarefa 5: Verificação em staging (coordenador)

**Não é do implementador.** Push → deploy → migration → e o roteiro que importa:
criar um usuário **sem** a habilidade de um módulo e perguntar sobre aquele módulo;
bloquear uma pasta sigilosa e perguntar sobre um documento dela; perguntar sobre sociedade
de outra empresa. Nenhum dos três pode devolver dado. Depois: conferir citação, estado e a
recusa de varredura ampla. Produção só com confirmação explícita.

## Ordem e dependências

T1 → T2 → T3 (usa T1 e T2) → T4 → T5. Backend: uma tarefa por vez no sandbox.
