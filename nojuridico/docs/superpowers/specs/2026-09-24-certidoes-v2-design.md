# Certidões v2 — titular estruturado, lote confiável e visualização

Data: 24/09/2026. Origem: `solicitacoes-cliente/24` (3 áudios + 2 vídeos do Gustavo, 22/09).
Decisões inferidas por nós a pedido do dono do produto ("infira pelo que ele disse").

## O problema, nas palavras e nos dados do cliente

1. **Relatório por empresa não fecha.** A certidão guarda "a quem se refere" em
   `certidoes.nome_envolvidos`, texto livre. O filtro "Envolvido" é `LIKE` nesse texto.
   Em prod, a mesma empresa aparece como `ESPIRITO SANTO … SPE LTDA CNPJ 12.081.176/0001-02`,
   `… CNPJ 12.081.176/0000-00`, `… LTDA` sem CNPJ, só `CNPJ 47.792.810/0001-91`, etc. No vídeo, a empresa
   tem 10 certidões e o filtro mostra 8.
2. **A IA junta nomes.** O prompt manda concatenar todos os envolvidos com ` | ` (empresa + holding +
   sócios PF). O cliente apaga à mão e "deixa só a primeira".
3. **A IA inventa final de CNPJ.** Certidões federais trazem só a raiz (8 dígitos); a IA completa com
   `/0000-00` ou `/0001-00`, que são CNPJs inválidos.
4. **Vencimento digitado à mão.** Regra do escritório: certidão sem validade vence **30 dias após a emissão**.
5. **Não dá para ver a certidão no sistema.** Só existe o link "Baixar".
6. **Lote de 20 vira uma zona.** Tudo "Sem categoria", nome = nome do arquivo, revisão longa sem ver o PDF.
7. Próximo passo do cliente: "robozinho" que emite certidões. Fora deste escopo; o titular estruturado
   (parte com CNPJ/CPF) é exatamente a entrada que o robô vai precisar.

## Decisões

### D1. Titular = Parte
- `certidoes.parte_id` (FK `partes`, nullable, `nullOnDelete`) = **o titular** da certidão. Um só.
- `nome_envolvidos` continua existindo como **"texto lido do documento"** (bruto, só leitura na UI,
  para auditoria). Nunca mais é usado para filtrar.
- Por que Partes: já é o cadastro de pessoas/empresas do cliente, com `tipo` (pf/pj) e `documento`; não
  existe outro cadastro de empresas do cliente (não há "grupo econômico").

### D2. Identificação pelo documento, não pelo nome
Serviço único `App\Services\Certidoes\TitularResolver`:
- Normaliza documento para dígitos.
- **CNPJ com 14 dígitos e dígito verificador válido** → usa o CNPJ completo. **DV inválido** (ex.:
  `/0000-00`, `/0001-00`) → descarta o sufixo e usa só a **raiz** (8 primeiros dígitos).
- **CPF** → 11 dígitos com DV válido; inválido = sem documento.
- Casamento com partes **da mesma empresa**:
  1. PJ: CNPJ completo igual; senão, mesma **raiz** (preferir matriz `0001`, depois o menor id).
  2. PF: CPF igual.
  3. Sem documento: nome normalizado (sem acento, maiúsculas, sem pontuação, sem `LTDA/EIRELI/S.A./ME/EPP`
     no fim, espaços colapsados) igual ao `razao_social` ou `nome_fantasia` normalizado de uma parte.
  4. Nada casou → sem titular (a UI oferece criar).
- `resolver(empresaId, nome, documento): ResultadoTitular { parte?: Parte, documentoNormalizado?: string,
  tipo: 'pf'|'pj'|null, nomeLimpo: string, criterio: 'cnpj'|'raiz_cnpj'|'cpf'|'nome'|null }`.
- `criarParte(empresaId, ResultadoTitular): Parte`: cria a Parte com `tipo`, `documento` formatado
  (CNPJ completo `00.000.000/0000-00`, só raiz `00.000.000`, CPF `000.000.000-00`), `razao_social` (PJ) ou
  nome (PF, no campo que o model de Parte usa para PF), `ativo=true`, status de cadastro "completo"/o
  equivalente usado no cadastro manual. **Não dispara e-mail nem notificação** (ParteCadastradaMail é
  do cadastro externo).

### D3. IA extrai um titular, sem inventar
Prompt único (hoje duplicado em `analisarAnexoComIa` e `analisarArquivoComIa`) extraído para
`App\Services\Certidoes\ExtracaoCertidaoIa`. Pede JSON:
```json
{
  "nome": "nome canônico da certidão (ex.: Certidão Negativa de Débitos Trabalhistas)",
  "orgao_emissor": "…",
  "titular": {"nome": "…", "tipo": "pj|pf", "documento": "só os dígitos que APARECEM no documento, sem completar"},
  "outros_envolvidos": ["…"],
  "categoria_sugerida": "uma das categorias existentes da empresa, ou um nome curto novo",
  "data_emissao": "YYYY-MM-DD|null",
  "data_vencimento": "YYYY-MM-DD|null (só se a certidão declarar validade/vencimento)",
  "possui_apontamentos": true|false,
  "apontamentos": [{"nome": "…", "descricao_apontamento": "…", "gravidade": "leve|medio|grave"}]
}
```
- Titular = a pessoa/empresa **a quem a certidão se refere** (requerido, contribuinte, pesquisado), nunca
  sócio listado, advogado ou órgão. Quando há vários, o **primeiro/principal**.
- A lista de categorias existentes da empresa vai no prompt.
- O backend passa o titular pelo `TitularResolver` e devolve o resultado já casado (ver API).
- `nome_envolvidos` gravado = titular + outros envolvidos juntados com ` | ` (registro bruto).

### D4. Vencimento padrão de 30 dias
- `config/certidoes.php`: `validade_padrao_dias` = 30.
- Coluna `certidoes.vencimento_estimado` (bool, default false).
- No `store`/`update`: se `data_vencimento` vier vazio e `data_emissao` preenchida → vencimento =
  emissão + 30 dias e `vencimento_estimado = true`. Se o usuário informar a data → `false`.
- A UI mostra "estimado: 30 dias após a emissão" ao lado da data.

### D5. Filtro, lista e relatório por titular
- `GET certidoes?parte_id=…` (e `parte_id=sem_titular`) substitui o filtro por texto na UI. O parâmetro
  antigo `envolvido` continua funcionando (não quebrar links), mas sai da tela.
- `GET certidoes/titulares`: partes da empresa que têm certidões, com contagem, + contagem "sem titular".
  Substitui `certidoes/envolvidos` na tela (o endpoint antigo fica).
- Lista mostra coluna **Titular** (nome + documento formatado); sem titular = aviso discreto "Sem titular".
- Relatório PDF aceita `parte_id` e mostra o titular no cabeçalho quando filtrado.

### D6. Visualizar a certidão no sistema
- `GET certidoes/{id}/arquivo`: devolve o PDF/imagem **inline** (`Content-Disposition: inline`),
  autenticado e escopado à empresa (mesmo padrão de permissão do `show`).
- UI: botão "Visualizar" (ícone de olho) na linha da lista e no formulário → painel lateral (Sheet)
  com o PDF em `<iframe>`/`<object>` a partir de um blob buscado com o token; imagens em `<img>`.
  Botão "Baixar" continua.

### D7. Lote que dá para revisar
- Análise em paralelo limitada (3 por vez) com progresso por arquivo e possibilidade de continuar com os
  que deram certo.
- Revisão em **duas colunas**: à esquerda os campos, à direita o PDF do arquivo (blob local, sem upload
  extra). Um item por vez com navegação "anterior/próximo" + lista lateral compacta com status
  (ok / precisa de atenção). "Precisa de atenção" = sem titular, sem data de emissão ou categoria vazia.
- Titular: seletor de partes (busca), já preenchido pelo casamento. Sem casamento e com nome lido →
  opção "Criar parte: NOME (documento)" pré-marcada; ao salvar, a parte é criada (endpoint abaixo).
- Categoria já vem sugerida; "Aplicar a todas" para categoria e titular.
- Nome da certidão = `nome` da IA (nunca o nome do arquivo).

### D8. Organizar o que já existe (backfill)
Comando `php artisan certidoes:vincular-titulares {--empresa=} {--dry-run} {--criar-partes}`:
- Para cada certidão sem `parte_id`: pega o **primeiro** segmento de `nome_envolvidos` (antes de ` | `),
  separa nome e documento (`CNPJ …`/`CPF …`), passa pelo `TitularResolver`; casou → vincula; não casou e
  `--criar-partes` → cria a parte (uma por documento/nome normalizado, reaproveitada entre certidões) e
  vincula; senão, deixa sem titular.
- Certidão sem vencimento e com emissão → aplica D4.
- Idempotente. Imprime resumo por empresa (vinculadas por critério, partes criadas, sem titular).
- Não é migration: roda por comando, primeiro em staging, depois em prod com backup.

## API (contrato entre backend e frontend)

| Método | Rota (prefixo `/api/empresa`) | O quê |
|---|---|---|
| GET | `certidoes?parte_id={id|sem_titular}&…filtros atuais` | lista; cada item traz `parte_id`, `titular: {id, nome, documento, tipo} | null`, `vencimento_estimado` |
| GET | `certidoes/titulares` | `{ titulares: [{id, nome, documento, tipo, total}], sem_titular: n }` |
| GET | `certidoes/{id}/arquivo` | arquivo inline |
| POST | `certidoes`, PUT `certidoes/{id}` | aceitam `parte_id` (validado: parte da mesma empresa) e `data_vencimento` opcional (D4) |
| POST | `certidoes/analisar-ia` (já existe, arquivo solto) e `certidoes/{id}/analisar-ia` | resposta passa a incluir `titular: {nome, tipo, documento, parte_id|null, criterio|null}`, `outros_envolvidos`, `categoria_sugerida`, `categoria_id|null` (casada por nome com as existentes), `vencimento_estimado` |
| POST | `certidoes/titulares` | cria parte a partir do titular lido: body `{nome, tipo, documento}` → reaproveita se já existir (resolver) → `{parte: {id, nome, documento, tipo}, criada: bool}` |

Confira os nomes exatos das rotas atuais em `backend/routes/api.php` (bloco certidões) e mantenha-os.

## Fora do escopo
Robô de emissão; positiva/negativa como campo; mudança no alerta de vencimento (continua igual, agora
também para vencimentos estimados).

## Testes
- `TitularResolver`: DV válido/ inválido, raiz, CPF, nome normalizado, isolamento por empresa, matriz vs filial.
- Backfill com os padrões reais de prod (os textos da seção "problema").
- D4 no store/update. Filtro por `parte_id` e `sem_titular`. `titulares` com contagem. `arquivo` inline e
  bloqueado para outra empresa. Criação de parte sem e-mail (Mail::fake).
- Frontend: typecheck e build.
